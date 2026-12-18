<?php

/**
 * @file plugins/generic/arn/ojs34/ArnHandler.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnHandler
 * @brief ARN's webhooks on OJS 3.4/3.5: POST {journal}/arn/pool/webhooks/{ARN journal id}.
 *
 * As ArnHandler.inc.php: a signature that doesn't match, or a timestamp more
 * than 300 seconds off, gets 401 and changes nothing. Otherwise the event goes
 * to ArnEventProcessor, which records its id first, and the answer is 200,
 * also for a duplicate or an event that could not be carried out.
 */

namespace APP\plugins\generic\arn\ojs34;

require_once(dirname(__DIR__) . '/classes/ArnSignature.inc.php');

use APP\handler\Handler;

class ArnHandler extends Handler {

	/** @var ArnPluginBase */
	private $plugin;

	public function __construct($plugin) {
		parent::__construct();
		$this->plugin = $plugin;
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

		$contextId = (int) $context->getId();
		$body = (string) file_get_contents('php://input');
		$valid = \ArnSignature::verify(
			$this->plugin->getSetting($contextId, 'webhookSecret'),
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
		$status = $this->plugin->processor()->handle($contextId, $event);
		return $this->answer(200, ['status' => $status]);
	}

	private function answer(int $status, array $body): string {
		http_response_code($status);
		if (ArnPluginBase::isOjs35()) {
			// 3.5 sends its session cookie after this with the status of Laravel's response
			app()->get(\Illuminate\Http\Response::class)->setStatusCode($status);
		}
		header('Content-Type: application/json');
		header('Cache-Control: no-store');
		return json_encode($body);
	}
}
