<?php

/**
 * @file plugins/generic/arn/classes/ArnPollTask.inc.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnPollTask
 * @brief Reads each connected journal's event queue on ARN, for sites ARN's
 * webhooks can't reach, through the same ArnEventProcessor. The cursor is the
 * last event id read, kept as a plugin setting; webhooks never move it.
 *
 * Runs through the Acron plugin, or real cron:
 *   php tools/runScheduledTasks.php plugins/generic/arn/scheduledTasks.xml
 */

import('lib.pkp.classes.scheduledTask.ScheduledTask');

class ArnPollTask extends ScheduledTask {

	public function getName() {
		return 'Reviewer events from Aksara Review';
	}

	protected function executeActions() {
		$plugin = PluginRegistry::getPlugin('generic', 'arnplugin');
		if (!$plugin) {
			PluginRegistry::loadCategory('generic', true);
			$plugin = PluginRegistry::getPlugin('generic', 'arnplugin');
		}
		if (!$plugin) {
			return false;
		}
		$ok = true;
		$contexts = Application::getContextDAO()->getAll(true);
		while ($context = $contexts->next()) {
			$contextId = (int) $context->getId();
			if (!$plugin->getEnabled($contextId) || !$plugin->getSetting($contextId, 'apiKey')) {
				continue;
			}
			try {
				$handled = $plugin->poll($contextId);
				$this->addExecutionLogEntry($context->getPath() . ': ' . $handled . ' event(s) from Aksara Review', SCHEDULED_TASK_MESSAGE_TYPE_NOTICE);
			} catch (ArnClientError $e) {
				$ok = false;
				$this->addExecutionLogEntry($context->getPath() . ': polling Aksara Review failed: ' . $e->code_, SCHEDULED_TASK_MESSAGE_TYPE_WARNING);
			}
		}
		return $ok;
	}
}
