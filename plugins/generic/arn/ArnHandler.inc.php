<?php

/**
 * @file plugins/generic/arn/ArnHandler.inc.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnHandler
 * @brief ARN's webhooks: POST {journal}/arn/pool/webhooks/{ARN journal id}.
 *
 * A signature that doesn't match, or a timestamp more than 300 seconds off,
 * gets 401 and changes nothing. Otherwise the event goes to
 * ArnEventProcessor, which records its id first, and the answer is 200, also
 * for a duplicate or an event that could not be carried out.
 */

import('classes.handler.Handler');

class ArnHandler extends Handler {

	/** @var ArnPlugin */
	private static $plugin;

	public static function setPlugin($plugin) {
		self::$plugin = $plugin;
	}

	public function __construct() {
		parent::__construct();
		// ARN must reach journals that require a login to read
		$this->_enforceRestrictedSite = false;
	}

	public function pool($args, $request) {
		$context = $request->getContext();
		if (!$context || ($args[0] ?? '') !== 'webhooks' || count($args) !== 2) {
			return $this->answer(404, ['error' => 'not_found']);
		}
		if (!$request->isPost()) {
			header('Allow: POST');
			return $this->answer(405, ['error' => 'method_not_allowed']);
		}

		$plugin = self::$plugin;
		$contextId = (int) $context->getId();
		$body = (string) file_get_contents('php://input');
		$plugin->import('classes.ArnSignature');
		$valid = ArnSignature::verify(
			$plugin->getSetting($contextId, 'webhookSecret'),
			$_SERVER['HTTP_ARN_TIMESTAMP'] ?? null,
			$body,
			$_SERVER['HTTP_ARN_SIGNATURE'] ?? null,
			time()
		);
		if (!$valid) {
			return $this->answer(401, ['error' => 'bad_signature']);
		}
		$event = json_decode($body, true);
		if (!is_array($event)) {
			return $this->answer(400, ['error' => 'bad_body']);
		}
		$status = $plugin->processor()->handle($contextId, $event);
		return $this->answer(200, ['status' => $status]);
	}

	private function answer(int $status, array $body): string {
		http_response_code($status);
		header('Content-Type: application/json');
		header('Cache-Control: no-store');
		return json_encode($body);
	}
}
