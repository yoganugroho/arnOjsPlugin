<?php

/**
 * @file plugins/generic/arn/classes/ArnPorts.inc.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * What ArnEventProcessor needs from OJS. The OJS 3.3 implementations are
 * ArnEventStore (the plugin's own table) and ArnReviewerAssigner (every OJS
 * DAO call); the tests use fakes.
 */

/** Remembers which ARN events were handled. */
interface ArnEventLog {
	/** Record the event; false if it was already recorded for this journal. */
	public function claim(int $contextId, string $eventId, string $type): bool;

	/** Set the outcome: done, noted, ignored or failed (with the reason). */
	public function finish(int $contextId, string $eventId, string $status, ?string $error = null): void;
}

/** Turns a funded or accepted ARN job into an OJS review assignment. */
interface ArnAssigner {
	/**
	 * Find or create the reviewer, give them the Reviewer role, and assign them
	 * in the submission's current external review round, with the request email.
	 * @param array $reviewer {reviewer_id, name, orcid, email}
	 * @return string 'assigned', or 'already' when they are in that round
	 * @throws ArnAssignFailed
	 */
	public function assign(int $contextId, string $jobId, int $round, string $externalRef, array $reviewer): string;

	/** Cancel the plugin's not-yet-submitted assignments for the job. True if any. */
	public function cancel(int $contextId, string $jobId): bool;

	/** Tell the journal managers that an event could not be carried out. */
	public function notifyFailure(int $contextId, array $event, string $reason): void;
}

/** A job that can't be assigned; `reason` is a short code, shown to managers. */
class ArnAssignFailed extends Exception {
	public $reason;

	public function __construct(string $reason) {
		parent::__construct($reason);
		$this->reason = $reason;
	}
}
