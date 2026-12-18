<?php

/**
 * @file plugins/generic/arn/classes/ArnEventProcessor.inc.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnEventProcessor
 * @brief One entry point for ARN events, from webhooks and from polling.
 *
 * The event id is recorded first, so an event delivered twice, or once by
 * webhook and once by polling, is handled once. Then:
 * - `job.funded` / `job.accepted`: the reviewer is assigned in the OJS
 *   submission named by `data.external_ref`. If that fails, the event is marked
 *   failed and the journal managers are told, so they can use the manual path.
 * - `job.cancelled`: the plugin's not-yet-submitted assignment is cancelled.
 * - Everything else is noted only.
 */

require_once(__DIR__ . '/ArnPorts.inc.php');

class ArnEventProcessor {

	const TYPES = [
		'application.received',
		'job.funded',
		'job.accepted',
		'job.expired',
		'job.cancelled',
		'payout.sent',
		'dispute.opened',
	];

	/** @var ArnEventLog */
	private $log;

	/** @var ArnAssigner */
	private $assigner;

	/** @var callable(string): void */
	private $warn;

	public function __construct(ArnEventLog $log, ArnAssigner $assigner, ?callable $warn = null) {
		$this->log = $log;
		$this->assigner = $assigner;
		$this->warn = $warn ?: function (string $message) { error_log($message); };
	}

	/**
	 * Handle one event for the journal.
	 * @return string duplicate, ignored, noted, done or failed
	 */
	public function handle(int $contextId, array $event): string {
		$eventId = substr((string) ($event['id'] ?? ''), 0, 64);
		$type = (string) ($event['type'] ?? '');
		if ($eventId === '' || !in_array($type, self::TYPES, true)) {
			($this->warn)('arn: ignored an event with no id or an unknown type');
			return 'ignored';
		}
		if (!$this->log->claim($contextId, $eventId, $type)) {
			return 'duplicate';
		}

		$data = is_array($event['data'] ?? null) ? $event['data'] : [];
		$jobId = (string) ($event['job_id'] ?? '');
		try {
			switch ($type) {
				case 'job.funded':
				case 'job.accepted':
					$status = $this->assign($contextId, $jobId, $data);
					break;
				case 'job.cancelled':
					$status = $this->assigner->cancel($contextId, $jobId) ? 'done' : 'noted';
					break;
				default:
					$status = 'noted';
			}
		} catch (ArnAssignFailed $e) {
			return $this->fail($contextId, $eventId, $event, $e->reason);
		} catch (Throwable $e) {
			($this->warn)('arn: event ' . $eventId . ' failed: ' . get_class($e) . ': ' . $e->getMessage());
			return $this->fail($contextId, $eventId, $event, 'error');
		}
		$this->log->finish($contextId, $eventId, $status);
		return $status;
	}

	private function assign(int $contextId, string $jobId, array $data): string {
		$ref = trim((string) ($data['external_ref'] ?? ''));
		if ($ref === '') {
			throw new ArnAssignFailed('no-external-ref');
		}
		$reviewer = is_array($data['reviewer'] ?? null) ? $data['reviewer'] : [];
		$email = trim((string) ($reviewer['email'] ?? ''));
		if (strpos($email, '@') === false) {
			// The contract always sends it; never assign a guess
			throw new ArnAssignFailed('no-email');
		}
		$reviewer['email'] = $email;
		$round = (int) ($data['round'] ?? 1);
		$this->assigner->assign($contextId, $jobId, $round > 0 ? $round : 1, $ref, $reviewer);
		return 'done';
	}

	private function fail(int $contextId, string $eventId, array $event, string $reason): string {
		$this->log->finish($contextId, $eventId, 'failed', $reason);
		try {
			$this->assigner->notifyFailure($contextId, $event, $reason);
		} catch (Throwable $e) {
			($this->warn)('arn: could not notify managers of event ' . $eventId . ': ' . get_class($e) . ': ' . $e->getMessage());
		}
		return 'failed';
	}
}
