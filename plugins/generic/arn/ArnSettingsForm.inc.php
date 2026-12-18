<?php

/**
 * @file plugins/generic/arn/ArnSettingsForm.inc.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnSettingsForm
 * @brief The journal's ARN connection: API URL, key and webhook secret.
 *
 * The key and the secret are never sent back to the browser: a blank field
 * keeps the saved value.
 */

import('lib.pkp.classes.form.Form');

class ArnSettingsForm extends Form {

	/** @var ArnPlugin */
	private $plugin;

	/** @var int */
	private $contextId;

	public function __construct($plugin, int $contextId) {
		$this->plugin = $plugin;
		$this->contextId = $contextId;
		$plugin->import('classes.ArnClient');
		parent::__construct($plugin->getTemplateResource('settings.tpl'));

		$this->addCheck(new FormValidatorRegExp($this, 'apiUrl', 'required', 'plugins.generic.arn.settings.apiUrlInvalid', '#^https?://[^\s/]+(/\S*)?$#'));
		$this->addCheck(new FormValidatorCustom($this, 'apiKey', 'optional', 'plugins.generic.arn.settings.apiKeyInvalid', function ($value) {
			return $value === '' || strpos($value, 'arnk_') === 0;
		}));
		$this->addCheck(new FormValidatorCustom($this, 'webhookSecret', 'optional', 'plugins.generic.arn.settings.secretInvalid', function ($value) {
			return $value === '' || strpos($value, 'whsec_') === 0;
		}));
		$this->addCheck(new FormValidatorPost($this));
		$this->addCheck(new FormValidatorCSRF($this));
	}

	public function initData() {
		$this->setData('apiUrl', $this->plugin->getSetting($this->contextId, 'apiUrl') ?: ArnClient::DEFAULT_URL);
	}

	public function readInputData() {
		$this->readUserVars(['apiUrl', 'apiKey', 'webhookSecret']);
		foreach (['apiUrl', 'apiKey', 'webhookSecret'] as $name) {
			$this->setData($name, trim((string) $this->getData($name)));
		}
	}

	public function fetch($request, $template = null, $display = false) {
		$context = $request->getContext();
		$templateMgr = TemplateManager::getManager($request);
		$router = $request->getRouter();
		$manage = ['plugin' => $this->plugin->getName(), 'category' => 'generic'];
		$templateMgr->assign([
			'pluginName' => $this->plugin->getName(),
			'arnSaveUrl' => $router->url($request, null, null, 'manage', null, $manage + ['verb' => 'settings', 'save' => true]),
			'arnPingUrl' => $router->url($request, null, null, 'manage', null, $manage + ['verb' => 'ping']),
			'hasApiKey' => (bool) $this->plugin->getSetting($this->contextId, 'apiKey'),
			'hasWebhookSecret' => (bool) $this->plugin->getSetting($this->contextId, 'webhookSecret'),
			// What the journal pastes into ARN; ARN adds /pool/webhooks/{journal id}
			'arnBaseUrl' => $request->getDispatcher()->url($request, ROUTE_PAGE, $context->getPath(), 'arn'),
		]);
		return parent::fetch($request, $template, $display);
	}

	public function execute(...$functionArgs) {
		$this->plugin->updateSetting($this->contextId, 'apiUrl', rtrim($this->getData('apiUrl'), '/'), 'string');
		foreach (['apiKey', 'webhookSecret'] as $name) {
			if ($this->getData($name) !== '') {
				$this->plugin->updateSetting($this->contextId, $name, $this->getData($name), 'string');
			}
		}
		parent::execute(...$functionArgs);
	}
}
