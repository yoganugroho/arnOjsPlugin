<?php

/**
 * @file plugins/generic/arn/ojs34/ArnEventStore.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnEventStore
 * @brief The `arn_events_seen` table on OJS 3.4/3.5: one row per ARN event and journal.
 */

namespace APP\plugins\generic\arn\ojs34;

require_once(dirname(__DIR__) . '/classes/ArnPorts.inc.php');

use Illuminate\Support\Facades\DB;
use PKP\core\Core;

class ArnEventStore implements \ArnEventLog {

	public function claim(int $contextId, string $eventId, string $type): bool {
		// The unique (context_id, event_id) key makes a second insert a no-op
		return DB::table('arn_events_seen')->insertOrIgnore([
			'context_id' => $contextId,
			'event_id' => $eventId,
			'type' => substr($type, 0, 40),
			'status' => 'processing',
			'received_at' => Core::getCurrentDate(),
		]) === 1;
	}

	public function finish(int $contextId, string $eventId, string $status, ?string $error = null): void {
		DB::table('arn_events_seen')
			->where('context_id', $contextId)
			->where('event_id', $eventId)
			->update(['status' => $status, 'error' => $error === null ? null : substr($error, 0, 255)]);
	}
}
