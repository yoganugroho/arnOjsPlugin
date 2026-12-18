<?php
/**
 * Dev seed, run inside the OJS container:
 *   docker compose exec ojs php /dev-tools/seed.php
 *
 * Creates the journal "jua" (admin is its manager), enables the ARN plugin
 * there, and adds one submission in external review round 1 with a review
 * file. Prints the journal and submission ids. Safe to run again: it adds a
 * new submission each time and reuses the journal.
 */

define('SESSION_DISABLE_INIT', true);  // CLI: no session
chdir('/var/www/html');
require '/var/www/html/tools/bootstrap.inc.php';

import('classes.core.PageRouter');
import('lib.pkp.classes.submission.SubmissionFile');
import('lib.pkp.classes.submission.reviewRound.ReviewRound');

$app = Application::get();
$request = $app->getRequest();
$request->setDispatcher($app->getDispatcher());
$router = new PageRouter();
$router->setApplication($app);
$router->setDispatcher($app->getDispatcher());
$request->setRouter($router);
AppLocale::initialize($request);

$admin = DAORegistry::getDAO('UserDAO')->getByUsername('admin');
Registry::set('user', $admin);  // the journal's creator becomes its manager
$contextDao = Application::getContextDAO();
$context = $contextDao->getByPath('jua');
if (!$context) {
	$context = $contextDao->newDataObject();
	$context->setAllData([
		'urlPath' => 'jua',
		'name' => ['en_US' => 'Jurnal Uji ARN'],
		'acronym' => ['en_US' => 'JUA'],
		'primaryLocale' => 'en_US',
		'supportedLocales' => ['en_US', 'id_ID'],
		'supportedFormLocales' => ['en_US', 'id_ID'],
		'supportedSubmissionLocales' => ['en_US'],
		'contactName' => 'JUA Editorial Office',
		'contactEmail' => 'editor@jua.example.org',
		'enabled' => true,
		'seq' => 1,
	]);
	$context = Services::get('context')->add($context, $request);
	echo "created journal jua\n";
}
$contextId = (int) $context->getId();
$router->_contexts[1] = $context;
DAORegistry::getDAO('PluginSettingsDAO')->updateSetting($contextId, 'arnplugin', 'enabled', true, 'bool');

// A submission in external review, round 1
$section = Application::getSectionDAO()->getByContextId($contextId)->next();
$submission = Application::getSubmissionDAO()->newDataObject();
$submission->setAllData([
	'contextId' => $contextId,
	'locale' => 'en_US',
	'sectionId' => $section->getId(),
	'stageId' => WORKFLOW_STAGE_ID_EXTERNAL_REVIEW,
	'status' => STATUS_QUEUED,
	'submissionProgress' => 0,
	'dateSubmitted' => Core::getCurrentDate(),
]);
$submission = Services::get('submission')->add($submission, $request);

$publication = DAORegistry::getDAO('PublicationDAO')->newDataObject();
$publication->setAllData([
	'submissionId' => $submission->getId(),
	'title' => ['en_US' => 'Rice yields under alternate wetting and drying in Central Java (' . date('H:i:s') . ')'],
	'abstract' => ['en_US' => '<p>A two-season field trial of alternate wetting and drying.</p>'],
	'sectionId' => $section->getId(),
	'locale' => 'en_US',
	'version' => 1,
	'status' => STATUS_QUEUED,
]);
$publication = Services::get('publication')->add($publication, $request);
$submission = Services::get('submission')->edit($submission, ['currentPublicationId' => $publication->getId()], $request);

$authorGroup = DAORegistry::getDAO('UserGroupDAO')->getDefaultByRoleId($contextId, ROLE_ID_AUTHOR);
$author = DAORegistry::getDAO('AuthorDAO')->newDataObject();
$author->setAllData([
	'publicationId' => $publication->getId(),
	'givenName' => ['en_US' => 'Budi'],
	'familyName' => ['en_US' => 'Santoso'],
	'email' => 'budi@example.ac.id',
	'country' => 'ID',
	'userGroupId' => $authorGroup->getId(),
	'includeInBrowse' => true,
	'seq' => 0,
]);
Services::get('author')->add($author, $request);
Services::get('publication')->edit($publication, ['primaryContactId' => $author->getId()], $request);

$reviewRound = DAORegistry::getDAO('ReviewRoundDAO')->build($submission->getId(), WORKFLOW_STAGE_ID_EXTERNAL_REVIEW, 1, REVIEW_ROUND_STATUS_PENDING_REVIEWERS);

// A review file, so the reviewer gets access to something
$tmp = tempnam(sys_get_temp_dir(), 'arn');
file_put_contents($tmp, "%PDF-1.4\n% ARN dev manuscript\n");
$dir = Services::get('submissionFile')->getSubmissionDir($contextId, $submission->getId());
$fileId = Services::get('file')->add($tmp, $dir . '/' . uniqid() . '.pdf');
$genre = DAORegistry::getDAO('GenreDAO')->getByKey('SUBMISSION', $contextId);
$submissionFile = DAORegistry::getDAO('SubmissionFileDAO')->newDataObject();
$submissionFile->setAllData([
	'fileId' => $fileId,
	'fileStage' => SUBMISSION_FILE_REVIEW_FILE,
	'submissionId' => $submission->getId(),
	'name' => ['en_US' => 'manuscript.pdf'],
	'genreId' => $genre->getId(),
	'uploaderUserId' => $admin->getId(),
	'assocType' => ASSOC_TYPE_REVIEW_ROUND,
	'assocId' => $reviewRound->getId(),
	'viewable' => false,
]);
Services::get('submissionFile')->add($submissionFile, $request);

echo "journal_id=$contextId submission_id={$submission->getId()} review_round_id={$reviewRound->getId()}\n";
