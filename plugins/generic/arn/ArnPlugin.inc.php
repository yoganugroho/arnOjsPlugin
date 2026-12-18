<?php

/**
 * @file plugins/generic/arn/ArnPlugin.inc.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnPlugin
 * @brief Aksara Reviewer Network (ARN) for OJS 3.3.
 *
 * Editors post and run review jobs on ARN. When a job is funded, or a free job
 * accepted, ARN tells this plugin (a signed webhook, or polling), and the plugin
 * adds the ARN reviewer to the submission's current review round; OJS then
 * sends its normal review request. No money is handled here.
 */

import('lib.pkp.classes.plugins.GenericPlugin');

class ArnPlugin extends GenericPlugin {

	public function register($category, $path, $mainContextId = null) {
		$success = parent::register($category, $path, $mainContextId);
		if (!Config::getVar('general', 'installed') || defined('RUNNING_UPGRADE')) {
			return $success;
		}
		if (!$success) {
			return false;
		}
		// Acron keeps one site-wide task list; ArnPollTask skips journals without the plugin
		HookRegistry::register('AcronPlugin::parseCronTab', [$this, 'parseCronTab']);
		if ($this->getEnabled($mainContextId)) {
			HookRegistry::register('LoadHandler', [$this, 'loadHandler']);
		}
		return true;
	}

	public function getDisplayName() {
		return __('plugins.generic.arn.displayName');
	}

	public function getDescription() {
		return __('plugins.generic.arn.description');
	}

	public function getInstallMigration() {
		$this->import('classes.migration.ArnMigration');
		return new ArnMigration();
	}

	/** Page `arn`, op `pool`: ARN's webhooks, at {journal}/arn/pool/webhooks/{ARN journal id}. */
	public function loadHandler($hookName, $args) {
		$page = $args[0];
		$op = $args[1];
		if ($page !== 'arn' || $op !== 'pool') {
			return false;
		}
		// A machine call: no session, no cookies
		if (!defined('SESSION_DISABLE_INIT')) {
			define('SESSION_DISABLE_INIT', true);
		}
		define('HANDLER_CLASS', 'ArnHandler');
		$this->import('ArnHandler');
		ArnHandler::setPlugin($this);
		return true;
	}

	public function parseCronTab($hookName, $args) {
		$taskFilesPath =& $args[0];
		$taskFilesPath[] = $this->getPluginPath() . DIRECTORY_SEPARATOR . 'scheduledTasks.xml';
		return false;
	}

	/** The processor behind both the webhook and polling. */
	public function processor(): ArnEventProcessor {
		$this->import('classes.ArnEventProcessor');
		$this->import('classes.ArnEventStore');
		$this->import('classes.ArnReviewerAssigner');
		return new ArnEventProcessor(new ArnEventStore(), new ArnReviewerAssigner());
	}

	public function client(int $contextId, ?string $apiUrl = null, ?string $apiKey = null): ArnClient {
		$this->import('classes.ArnClient');
		return new ArnClient(
			$apiUrl ?? (string) $this->getSetting($contextId, 'apiUrl'),
			$apiKey ?? (string) $this->getSetting($contextId, 'apiKey'),
			Application::get()->getHttpClient()
		);
	}

	/**
	 * Read the journal's queue on ARN from its cursor and handle each event.
	 * @return int events read
	 * @throws ArnClientError
	 */
	public function poll(int $contextId): int {
		$client = $this->client($contextId);
		$processor = $this->processor();
		$read = 0;
		do {
			$page = $client->events($this->getSetting($contextId, 'pollCursor') ?: null);
			$events = is_array($page['events'] ?? null) ? $page['events'] : [];
			foreach ($events as $event) {
				$processor->handle($contextId, (array) $event);
				$this->updateSetting($contextId, 'pollCursor', substr((string) ($event['id'] ?? ''), 0, 64), 'string');
				$read++;
			}
		} while ($events && !empty($page['has_more']));
		return $read;
	}

	public function getActions($request, $actionArgs) {
		$actions = parent::getActions($request, $actionArgs);
		if (!$this->getEnabled()) {
			return $actions;
		}
		$router = $request->getRouter();
		import('lib.pkp.classes.linkAction.request.AjaxModal');
		array_unshift($actions, new LinkAction(
			'settings',
			new AjaxModal(
				$router->url($request, null, null, 'manage', null, ['verb' => 'settings', 'plugin' => $this->getName(), 'category' => 'generic']),
				$this->getDisplayName()
			),
			__('manager.plugins.settings'),
			null
		));
		return $actions;
	}

	public function manage($args, $request) {
		$context = $request->getContext();
		if (!$context) {
			return parent::manage($args, $request);
		}
		switch ($request->getUserVar('verb')) {
			case 'settings':
				AppLocale::requireComponents(LOCALE_COMPONENT_APP_COMMON, LOCALE_COMPONENT_PKP_MANAGER);
				$this->import('ArnSettingsForm');
				$form = new ArnSettingsForm($this, (int) $context->getId());
				if ($request->getUserVar('save')) {
					$form->readInputData();
					if ($form->validate()) {
						$form->execute();
						return new JSONMessage(true);
					}
				} else {
					$form->initData();
				}
				return new JSONMessage(true, $form->fetch($request));

			case 'ping':
				// "Test connection": the typed URL and key, or the saved ones
				if (!$request->isPost() || !$request->checkCSRF()) {
					return new JSONMessage(false);
				}
				$contextId = (int) $context->getId();
				$apiUrl = trim((string) $request->getUserVar('apiUrl'));
				$apiKey = trim((string) $request->getUserVar('apiKey'));
				try {
					$ping = $this->client(
						$contextId,
						$apiUrl !== '' ? $apiUrl : null,
						$apiKey !== '' ? $apiKey : null
					)->ping();
					$text = __('plugins.generic.arn.settings.testOk', ['journal' => (string) ($ping['journal_name'] ?? '')]);
				} catch (ArnClientError $e) {
					// Guzzle's message names the URL, never the key
					$error = $e->status ? $e->status . ' ' . $e->code_ : $e->code_ . ': ' . substr($e->getMessage(), 0, 200);
					$text = __('plugins.generic.arn.settings.testFailed', ['error' => $error]);
				}
				return new JSONMessage(true, htmlspecialchars($text));
		}
		return parent::manage($args, $request);
	}
}
