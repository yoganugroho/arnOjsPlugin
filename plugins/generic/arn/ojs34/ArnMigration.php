<?php

/**
 * @file plugins/generic/arn/ojs34/ArnMigration.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnMigration
 * @brief The plugin's two tables on OJS 3.4/3.5, as classes/migration/ArnMigration.inc.php
 * creates them on 3.3. A journal that upgrades OJS already has them.
 */

namespace APP\plugins\generic\arn\ojs34;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class ArnMigration extends Migration {

	public function up(): void {
		if (!Schema::hasTable('arn_events_seen')) {
			// Every ARN event handled, so a duplicate is handled once
			Schema::create('arn_events_seen', function (Blueprint $table) {
				$table->bigIncrements('id');
				$table->bigInteger('context_id');
				$table->string('event_id', 64);
				$table->string('type', 40);
				$table->string('status', 16);
				$table->string('error', 255)->nullable();
				$table->datetime('received_at');
				$table->unique(['context_id', 'event_id'], 'arn_events_seen_unique');
			});
		}
		if (!Schema::hasTable('arn_assignments')) {
			// The review assignments this plugin made, by ARN job
			Schema::create('arn_assignments', function (Blueprint $table) {
				$table->bigIncrements('id');
				$table->bigInteger('context_id');
				$table->string('job_id', 64);
				$table->integer('round');
				$table->bigInteger('submission_id');
				$table->bigInteger('review_assignment_id');
				$table->datetime('created_at');
				$table->datetime('cancelled_at')->nullable();
				$table->index(['context_id', 'job_id'], 'arn_assignments_job');
			});
		}
	}

	public function down(): void {
		Schema::dropIfExists('arn_assignments');
		Schema::dropIfExists('arn_events_seen');
	}
}
