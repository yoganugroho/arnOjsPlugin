<?php
/**
 * Dev seed for OJS 3.4 and 3.5 (seed.php is the 3.3 one), run inside the
 * OJS container:
 *   docker compose --profile ojs34 exec -u apache ojs34 php /dev-tools/seed34.php
 *   docker compose --profile ojs35 exec -u www-data ojs35 php /dev-tools/seed34.php
 *
 * Creates the journal "jua" (admin is its manager), enables the ARN plugin
 * there, and adds one submission in external review round 1 with a review
 * file. Prints the journal and submission ids. Safe to run again: it adds a
 * new submission each time and reuses the journal.
 */

require '/var/www/html/tools/bootstrap.php';

use APP\core\Application;
use APP\core\Services;
use APP\facades\Repo;
use APP\submission\Submission;
use PKP\cliTool\CommandLineTool;
use PKP\core\Core;
use PKP\core\DataObject;
use PKP\db\DAORegistry;
use PKP\security\Role;
use PKP\submission\reviewRound\ReviewRound;
use PKP\submissionFile\SubmissionFile;

// Sets the request's router, loads the generic plugins and makes the site
// admin the current user (the journal's creator becomes its manager)
$tool = new CommandLineTool($argv);
$admin = $tool->user;
$request = Application::get()->getRequest();

$contextDao = Application::getContextDAO();
$context = $contextDao->getByPath('jua');
if (!$context) {
	$context = $contextDao->newDataObject();
	$context->setAllData([
		'urlPath' => 'jua',
		'name' => ['en' => 'Jurnal Uji ARN'],
		'acronym' => ['en' => 'JUA'],
		'primaryLocale' => 'en',
		'supportedLocales' => ['en', 'id'],
		'supportedFormLocales' => ['en', 'id'],
		'supportedSubmissionLocales' => ['en'],
		'supportedDefaultSubmissionLocale' => 'en',  // 3.5
		'contactName' => 'JUA Editorial Office',
		'contactEmail' => 'editor@jua.example.org',
		'enabled' => true,
		'seq' => 1,
	]);
	$context = Services::get('context')->add($context, $request);
	echo "created journal jua\n";
}
$contextId = (int) $context->getId();
DAORegistry::getDAO('PluginSettingsDAO')->updateSetting($contextId, 'arnplugin', 'enabled', true, 'bool');

// A submission in external review, round 1
$section = Repo::section()->getCollector()->filterByContextIds([$contextId])->getMany()->first();
$submission = Repo::submission()->newDataObject([
	'contextId' => $contextId,
	'locale' => 'en',
	'stageId' => WORKFLOW_STAGE_ID_EXTERNAL_REVIEW,
	'status' => Submission::STATUS_QUEUED,
	'submissionProgress' => '',  // submitted
	'dateSubmitted' => Core::getCurrentDate(),
]);
$publication = Repo::publication()->newDataObject([
	'title' => ['en' => 'Rice yields under alternate wetting and drying in Central Java (' . date('H:i:s') . ')'],
	'abstract' => ['en' => '<p>A two-season field trial of alternate wetting and drying.</p>'],
	'sectionId' => $section->getId(),
	'locale' => 'en',
]);
$submissionId = Repo::submission()->add($submission, $publication, $context);
$submission = Repo::submission()->get($submissionId);
$publication = $submission->getCurrentPublication();

$authorGroup = Repo::userGroup()->getByRoleIds([Role::ROLE_ID_AUTHOR], $contextId, true)->first();
$author = Repo::author()->newDataObject([
	'publicationId' => $publication->getId(),
	'givenName' => ['en' => 'Budi'],
	'familyName' => ['en' => 'Santoso'],
	'email' => 'budi@example.ac.id',
	'country' => 'ID',
	// 3.4: a DataObject; 3.5: an Eloquent model
	'userGroupId' => $authorGroup instanceof DataObject ? $authorGroup->getId() : $authorGroup->getKey(),
	'includeInBrowse' => true,
	'seq' => 0,
]);
$authorId = Repo::author()->add($author);
Repo::publication()->edit($publication, ['primaryContactId' => $authorId]);

$reviewRound = DAORegistry::getDAO('ReviewRoundDAO')->build($submissionId, WORKFLOW_STAGE_ID_EXTERNAL_REVIEW, 1, ReviewRound::REVIEW_ROUND_STATUS_PENDING_REVIEWERS);

// A review file, so the reviewer gets access to something
$tmp = tempnam(sys_get_temp_dir(), 'arn');
file_put_contents($tmp, "%PDF-1.4\n% ARN dev manuscript\n");
$dir = Repo::submissionFile()->getSubmissionDir($contextId, $submissionId);
$fileId = Services::get('file')->add($tmp, $dir . '/' . uniqid() . '.pdf');
$genre = DAORegistry::getDAO('GenreDAO')->getByKey('SUBMISSION', $contextId);
$submissionFile = Repo::submissionFile()->newDataObject([
	'fileId' => $fileId,
	'fileStage' => SubmissionFile::SUBMISSION_FILE_REVIEW_FILE,
	'submissionId' => $submissionId,
	'name' => ['en' => 'manuscript.pdf'],
	'genreId' => $genre->getId(),
	'uploaderUserId' => $admin->getId(),
	'assocType' => Application::ASSOC_TYPE_REVIEW_ROUND,
	'assocId' => $reviewRound->getId(),
	'viewable' => false,
]);
Repo::submissionFile()->add($submissionFile);

echo "journal_id=$contextId submission_id=$submissionId review_round_id={$reviewRound->getId()}\n";
