<?php

/**
 * @file plugins/generic/arn/ArnPlugin.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnPlugin
 * @brief Aksara Reviewer Network (ARN) for OJS 3.4 and 3.5.
 *
 * OJS 3.4 and later load this namespaced class before they look at index.php,
 * so one plugin folder serves 3.3 (index.php, ArnPlugin.inc.php) and 3.4+
 * (this file and ojs34/). OJS 3.3 never reads this file.
 *
 * The class is declared one of two ways: OJS 3.5 schedules plugin tasks
 * through HasTaskScheduler, an interface 3.4 doesn't have (3.4 uses Acron and
 * scheduledTasks34.xml instead). Everything else is in ojs34/ArnPluginBase.
 */

namespace APP\plugins\generic\arn;

use APP\plugins\generic\arn\ojs34\ArnPluginBase;
use APP\plugins\generic\arn\ojs34\ArnPollTask;
use PKP\plugins\interfaces\HasTaskScheduler;
use PKP\scheduledTask\PKPScheduler;

if (interface_exists(HasTaskScheduler::class)) {
	class ArnPlugin extends ArnPluginBase implements HasTaskScheduler {

		/** Poll ARN's event queue every 15 minutes, for sites ARN's webhooks can't reach. */
		public function registerSchedules(PKPScheduler $scheduler): void {
			$scheduler
				->addSchedule(new ArnPollTask())
				->everyFifteenMinutes()
				->name(ArnPollTask::class)
				->withoutOverlapping();
		}
	}
} else {
	class ArnPlugin extends ArnPluginBase {
	}
}
