<?php

/**
 * @defgroup plugins_generic_arn ARN Plugin
 */

/**
 * @file plugins/generic/arn/index.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @ingroup plugins_generic_arn
 * @brief Wrapper for the Aksara Reviewer Network plugin.
 */

// OJS 3.4 and 3.5 load APP\plugins\generic\arn\ArnPlugin (ArnPlugin.php) on
// their own, but some of their tools (installPluginVersion.php) still include
// this file. OJS 3.3 has no PKP\plugins namespace.
if (class_exists('PKP\\plugins\\GenericPlugin')) {
	return new \APP\plugins\generic\arn\ArnPlugin();
}

require_once('ArnPlugin.inc.php');

return new ArnPlugin();
