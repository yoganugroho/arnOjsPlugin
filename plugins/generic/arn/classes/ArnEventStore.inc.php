<?php

/**
 * @file plugins/generic/arn/classes/ArnEventStore.inc.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnEventStore
 * @brief The `arn_events_seen` table: one row per ARN event and journal.
 */

require_once(__DIR__ . '/ArnPorts.inc.php');

use Illuminate\Database\Capsule\Manager as Capsule;

class ArnEventStore implements ArnEventLog {

	public function claim(int $contextId, string $eventId, string $type): bool {
		// The unique (context_id, event_id) key makes a second insert a no-op
		return Capsule::table('arn_events_seen')->insertOrIgnore([
			'context_id' => $contextId,
			'event_id' => $eventId,
			'type' => substr($type, 0, 40),
			'status' => 'processing',
			'received_at' => Core::getCurrentDate(),
		]) === 1;
	}

	public function finish(int $contextId, string $eventId, string $status, ?string $error = null): void {
		Capsule::table('arn_events_seen')
			->where('context_id', $contextId)
			->where('event_id', $eventId)
			->update(['status' => $status, 'error' => $error === null ? null : substr($error, 0, 255)]);
	}
}
