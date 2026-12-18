<?php

/**
 * @file plugins/generic/arn/classes/ArnReviewerAssigner.inc.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnReviewerAssigner
 * @brief The only class that calls OJS 3.3's DAOs and services. A port to
 * OJS 3.4/3.5 replaces this class; ArnEventProcessor stays as it is.
 *
 * It does what an editor's "Add Reviewer" does (ReviewerForm and
 * CreateReviewerForm), and what "Unassign Reviewer" does on cancellation
 * (UnassignReviewerForm), without a logged-in user, so it works the same
 * from a webhook, from Acron and from the command line.
 */

require_once(__DIR__ . '/ArnPorts.inc.php');

use Illuminate\Database\Capsule\Manager as Capsule;

// The constants used below, whichever OJS code ran before (webhook, Acron, CLI)
import('lib.pkp.classes.identity.Identity');
import('lib.pkp.classes.security.Role');
import('classes.submission.Submission');
import('lib.pkp.classes.submission.reviewAssignment.ReviewAssignment');
import('lib.pkp.classes.submission.reviewRound.ReviewRound');
import('classes.notification.Notification');
import('lib.pkp.classes.submission.action.EditorAction');
import('lib.pkp.classes.mail.SubmissionMailTemplate');
import('lib.pkp.classes.mail.Mail');
import('lib.pkp.classes.submission.SubmissionFile');
import('lib.pkp.classes.security.AccessKeyManager');
import('lib.pkp.classes.log.SubmissionLog');
import('classes.log.SubmissionEventLogEntry');
import('classes.notification.NotificationManager');

class ArnReviewerAssigner implements ArnAssigner {

	public function assign(int $contextId, string $jobId, int $round, string $externalRef, array $reviewer): string {
		$context = $this->context($contextId);
		if (!ctype_digit($externalRef)) {
			throw new ArnAssignFailed('bad-external-ref');
		}
		$submission = Services::get('submission')->get((int) $externalRef);
		if (!$submission || (int) $submission->getData('contextId') !== $contextId) {
			throw new ArnAssignFailed('no-submission');
		}
		if (in_array((int) $submission->getData('status'), [STATUS_DECLINED, STATUS_PUBLISHED], true)) {
			throw new ArnAssignFailed('submission-closed');
		}
		if ((int) $submission->getData('stageId') !== WORKFLOW_STAGE_ID_EXTERNAL_REVIEW) {
			throw new ArnAssignFailed('not-in-review');
		}
		$reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO'); /* @var $reviewRoundDao ReviewRoundDAO */
		$reviewRound = $reviewRoundDao->getLastReviewRoundBySubmissionId($submission->getId(), WORKFLOW_STAGE_ID_EXTERNAL_REVIEW);
		if (!$reviewRound) {
			throw new ArnAssignFailed('no-review-round');
		}

		$user = $this->reviewerUser($context, $reviewer);
		$reviewAssignmentDao = DAORegistry::getDAO('ReviewAssignmentDAO'); /* @var $reviewAssignmentDao ReviewAssignmentDAO */
		if ($reviewAssignmentDao->reviewerExists($reviewRound->getId(), $user->getId())) {
			return 'already';
		}

		$numWeeks = (int) $context->getData('numWeeksPerReview');
		$reviewDueDate = date('Y-m-d', strtotime('+' . ($numWeeks > 0 ? $numWeeks : 4) . ' week'));
		$numWeeks = (int) $context->getData('numWeeksPerResponse');
		$responseDueDate = date('Y-m-d', strtotime('+' . ($numWeeks > 0 ? $numWeeks : 3) . ' week'));
		$reviewMethod = (int) $context->getData('defaultReviewMode') ?: SUBMISSION_REVIEW_METHOD_DOUBLEANONYMOUS;

		$request = $this->request($context);
		$editorAction = new EditorAction();
		$editorAction->addReviewer($request, $submission, $user->getId(), $reviewRound, $reviewDueDate, $responseDueDate, $reviewMethod);
		$reviewAssignment = $reviewAssignmentDao->getReviewAssignment($reviewRound->getId(), $user->getId());
		if (!$reviewAssignment) {
			// A hook on EditorAction::addReviewer refused it
			throw new ArnAssignFailed('assignment-refused');
		}

		// The section's review form, as ReviewerForm uses by default
		$section = Application::getSectionDAO()->getById($submission->getData('sectionId'), $contextId);
		$reviewFormId = $section ? (int) $section->getReviewFormId() : 0;
		$reviewForm = $reviewFormId ? DAORegistry::getDAO('ReviewFormDAO')->getById($reviewFormId, Application::getContextAssocType(), $contextId) : null;
		$reviewAssignment->setReviewFormId($reviewForm ? $reviewFormId : null);
		$reviewAssignment->setDateNotified(Core::getCurrentDate());
		$reviewAssignment->stampModified();
		$reviewAssignmentDao->updateObject($reviewAssignment);

		// The reviewer sees every file of the round, as ReviewerForm selects by default
		$reviewFilesDao = DAORegistry::getDAO('ReviewFilesDAO'); /* @var $reviewFilesDao ReviewFilesDAO */
		$files = Services::get('submissionFile')->getMany([
			'submissionIds' => [$submission->getId()],
			'reviewRoundIds' => [$reviewRound->getId()],
			'fileStages' => [SUBMISSION_FILE_REVIEW_FILE],
		]);
		foreach ($files as $file) {
			$reviewFilesDao->grant($reviewAssignment->getId(), $file->getId());
		}

		Capsule::table('arn_assignments')->insert([
			'context_id' => $contextId,
			'job_id' => substr($jobId, 0, 64),
			'round' => $round,
			'submission_id' => $submission->getId(),
			'review_assignment_id' => $reviewAssignment->getId(),
			'created_at' => Core::getCurrentDate(),
		]);

		$this->sendRequest($context, $submission, $reviewRound, $reviewAssignment, $user);
		return 'assigned';
	}

	public function cancel(int $contextId, string $jobId): bool {
		$context = $this->context($contextId);
		$rows = Capsule::table('arn_assignments')
			->where('context_id', $contextId)
			->where('job_id', $jobId)
			->whereNull('cancelled_at')
			->get();
		$reviewAssignmentDao = DAORegistry::getDAO('ReviewAssignmentDAO'); /* @var $reviewAssignmentDao ReviewAssignmentDAO */
		$userDao = DAORegistry::getDAO('UserDAO'); /* @var $userDao UserDAO */
		$cancelled = false;
		foreach ($rows as $row) {
			$reviewAssignment = $reviewAssignmentDao->getById($row->review_assignment_id);
			if (!$reviewAssignment || $reviewAssignment->getDateCompleted() || $reviewAssignment->getCancelled() || $reviewAssignment->getDeclined()) {
				// Submitted, or already closed by the editor: leave it
				continue;
			}
			$submission = Services::get('submission')->get($reviewAssignment->getSubmissionId());
			$reviewer = $userDao->getById($reviewAssignment->getReviewerId());
			if ($submission && $reviewer) {
				$this->sendCancel($context, $submission, $reviewer);
			}

			// As UnassignReviewerForm: cancel a confirmed review, delete an unconfirmed one
			if ($reviewAssignment->getDateConfirmed()) {
				$reviewAssignment->setCancelled(true);
				$reviewAssignmentDao->updateObject($reviewAssignment);
			} else {
				$reviewAssignmentDao->deleteById($reviewAssignment->getId());
			}
			DAORegistry::getDAO('NotificationDAO')->deleteByAssoc(
				ASSOC_TYPE_REVIEW_ASSIGNMENT,
				$reviewAssignment->getId(),
				$reviewAssignment->getReviewerId(),
				NOTIFICATION_TYPE_REVIEW_ASSIGNMENT
			);
			if ($submission && $reviewer) {
				SubmissionLog::logEvent($this->request($context), $submission, SUBMISSION_LOG_REVIEW_CLEAR, 'log.review.reviewCleared', [
					'reviewAssignmentId' => $reviewAssignment->getId(),
					'reviewerName' => $reviewer->getFullName(),
					'submissionId' => $submission->getId(),
					'stageId' => $reviewAssignment->getStageId(),
					'round' => $reviewAssignment->getRound(),
				]);
			}
			Capsule::table('arn_assignments')->where('id', $row->id)->update(['cancelled_at' => Core::getCurrentDate()]);
			$cancelled = true;
		}
		return $cancelled;
	}

	public function notifyFailure(int $contextId, array $event, string $reason): void {
		$context = $this->context($contextId);
		$data = is_array($event['data'] ?? null) ? $event['data'] : [];
		$reviewer = is_array($data['reviewer'] ?? null) ? $data['reviewer'] : [];
		$message = __('plugins.generic.arn.failed', [
			'type' => (string) ($event['type'] ?? ''),
			'name' => (string) ($reviewer['name'] ?? ''),
			'submissionId' => (string) ($data['external_ref'] ?? '-'),
			'reason' => __('plugins.generic.arn.reason.' . $reason),
		]);

		$request = $this->request($context);
		$notificationManager = new NotificationManager();
		$managers = Services::get('user')->getMany(['contextId' => $contextId, 'roleIds' => [ROLE_ID_MANAGER]]);
		foreach ($managers as $manager) {
			// A task in the manager's OJS dashboard; the email is sent below,
			// because OJS writes the text only after its own notification email
			$notificationManager->createNotification(
				$request, $manager->getId(), NOTIFICATION_TYPE_WARNING, $contextId,
				ASSOC_TYPE_JOURNAL, $contextId, NOTIFICATION_LEVEL_TASK,
				['contents' => $message], true
			);
			$mail = new Mail();
			$mail->setFrom($context->getData('contactEmail'), $context->getData('contactName'));
			$mail->addRecipient($manager->getEmail(), $manager->getFullName());
			$mail->setSubject(__('plugins.generic.arn.failed.subject'));
			$mail->setBody(htmlspecialchars($message));
			$mail->send();
		}
	}

	/** The OJS user for the reviewer's email, with the Reviewer role here. */
	private function reviewerUser($context, array $reviewer) {
		$userDao = DAORegistry::getDAO('UserDAO'); /* @var $userDao UserDAO */
		$email = $reviewer['email'];
		$user = $userDao->getUserByEmail($email, true);
		if ($user && $user->getDisabled()) {
			throw new ArnAssignFailed('user-disabled');
		}
		if (!$user) {
			$user = $this->createUser($context, $reviewer);
		}

		$roleDao = DAORegistry::getDAO('RoleDAO'); /* @var $roleDao RoleDAO */
		if (!$roleDao->userHasRole($context->getId(), $user->getId(), ROLE_ID_REVIEWER)) {
			$userGroupDao = DAORegistry::getDAO('UserGroupDAO'); /* @var $userGroupDao UserGroupDAO */
			$group = $userGroupDao->getDefaultByRoleId($context->getId(), ROLE_ID_REVIEWER);
			if (!$group) {
				throw new ArnAssignFailed('no-reviewer-group');
			}
			$userGroupDao->assignUserToGroup($user->getId(), $group->getId());
		}
		return $user;
	}

	/** As CreateReviewerForm, with a random password they reset from the request email. */
	private function createUser($context, array $reviewer) {
		$userDao = DAORegistry::getDAO('UserDAO'); /* @var $userDao UserDAO */
		$locale = $context->getPrimaryLocale();
		$name = trim((string) ($reviewer['name'] ?? ''));
		$user = $userDao->newDataObject();
		$user->setGivenName($name !== '' ? $name : $reviewer['email'], $locale);
		$user->setFamilyName('', $locale);
		$user->setEmail($reviewer['email']);
		$orcid = (string) ($reviewer['orcid'] ?? '');
		if (preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/', $orcid)) {
			$user->setOrcid('https://orcid.org/' . $orcid);
		}
		$user->setUsername($this->username($reviewer['email']));
		$user->setInlineHelp(1);

		$auth = DAORegistry::getDAO('AuthSourceDAO')->getDefaultPlugin();
		$user->setAuthId($auth ? $auth->getAuthId() : 0);
		if ($auth) {
			$user->setPassword(Validation::generatePassword());
			$auth->doCreateUser($user);
			$user->setAuthId($auth->authId);
			$user->setPassword(Validation::encryptCredentials($user->getId(), Validation::generatePassword()));
		} else {
			$user->setPassword(Validation::encryptCredentials($user->getUsername(), Validation::generatePassword()));
		}
		$user->setMustChangePassword(true);
		$user->setDateRegistered(Core::getCurrentDate());
		$userDao->insertObject($user);
		return $user;
	}

	/** A free username from the email's local part: lowercase letters and digits. */
	private function username(string $email): string {
		$userDao = DAORegistry::getDAO('UserDAO'); /* @var $userDao UserDAO */
		$base = preg_replace('/[^a-z0-9]/', '', strtolower(strstr($email, '@', true)));
		if (strlen($base) < 3) {
			$base = 'reviewer' . $base;
		}
		$base = substr($base, 0, 24);
		$username = $base;
		for ($i = 2; $userDao->userExistsByUsername($username); $i++) {
			$username = $base . $i;
		}
		return $username;
	}

	/** REVIEW_REQUEST (or its one-click or subsequent-round form), as ReviewerForm and ReviewReminder send it. */
	private function sendRequest($context, $submission, $reviewRound, $reviewAssignment, $reviewer): void {
		$oneClick = (bool) $context->getData('reviewerAccessKeysEnabled');
		$first = $reviewRound->getRound() == 1;
		$key = $oneClick
			? ($first ? 'REVIEW_REQUEST_ONECLICK' : 'REVIEW_REQUEST_ONECLICK_SUBSEQUENT')
			: ($first ? 'REVIEW_REQUEST' : 'REVIEW_REQUEST_SUBSEQUENT');
		$locale = $context->getPrimaryLocale();
		$mail = new SubmissionMailTemplate($submission, $key, $locale, $context, false);
		if (!$mail->isEnabled()) {
			return;
		}

		$request = $this->request($context);
		$dispatcher = Application::get()->getDispatcher();
		$reviewUrlArgs = ['submissionId' => $submission->getId()];
		if ($oneClick) {
			$accessKeyManager = new AccessKeyManager();
			$expiryDays = ((int) $context->getData('numWeeksPerReview') + 4) * 7;
			$accessKey = $accessKeyManager->createKey($context->getId(), $reviewer->getId(), $reviewAssignment->getId(), $expiryDays);
			$reviewUrlArgs += ['reviewId' => $reviewAssignment->getId(), 'key' => $accessKey];
		}

		$dateFormat = $context->getLocalizedDateFormatShort();
		$format = function ($date) use ($dateFormat) {
			// OJS 3.3.0-14 and later ship a strftime replacement for PHP 8.1
			return function_exists('PHP81_BC\\strftime')
				? \PHP81_BC\strftime($dateFormat, strtotime($date))
				: strftime($dateFormat, strtotime($date));
		};
		AppLocale::requireComponents(LOCALE_COMPONENT_PKP_REVIEWER, LOCALE_COMPONENT_PKP_COMMON);
		$mail->setReplyTo(null);
		$mail->setFrom($context->getData('contactEmail'), $context->getData('contactName'));
		$mail->addRecipient($reviewer->getEmail(), $reviewer->getFullName());
		$mail->setSubject($mail->getSubject($locale));
		$mail->setBody($mail->getBody($locale));
		$mail->assignParams([
			'reviewerName' => htmlspecialchars($reviewer->getFullName()),
			'reviewerUserName' => htmlspecialchars($reviewer->getUsername()),
			'reviewDueDate' => $format($reviewAssignment->getDateDue()),
			'responseDueDate' => $format($reviewAssignment->getDateResponseDue()),
			'editorialContactSignature' => htmlspecialchars($context->getData('contactName') . "\n" . $context->getLocalizedName()),
			'signatureFullName' => htmlspecialchars($context->getData('contactName')),
			'passwordResetUrl' => $dispatcher->url($request, ROUTE_PAGE, $context->getPath(), 'login', 'resetPassword', $reviewer->getUsername(), ['confirm' => Validation::generatePasswordResetHash($reviewer->getId())]),
			'submissionReviewUrl' => $dispatcher->url($request, ROUTE_PAGE, $context->getPath(), 'reviewer', 'submission', null, $reviewUrlArgs),
			'messageToReviewer' => __('reviewer.step1.requestBoilerplate'),
			'abstractTermIfEnabled' => htmlspecialchars($submission->getLocalizedAbstract() == '' ? '' : __('common.abstract')),
		]);
		$mail->send();
	}

	/** REVIEW_CANCEL, as UnassignReviewerForm sends it. */
	private function sendCancel($context, $submission, $reviewer): void {
		$locale = $context->getPrimaryLocale();
		$mail = new SubmissionMailTemplate($submission, 'REVIEW_CANCEL', $locale, $context, false);
		if (!$mail->isEnabled()) {
			return;
		}
		$this->request($context);
		$mail->setReplyTo(null);
		$mail->setFrom($context->getData('contactEmail'), $context->getData('contactName'));
		$mail->addRecipient($reviewer->getEmail(), $reviewer->getFullName());
		$mail->setSubject($mail->getSubject($locale));
		$mail->setBody($mail->getBody($locale));
		$mail->assignParams([
			'reviewerName' => htmlspecialchars($reviewer->getFullName()),
			'signatureFullName' => htmlspecialchars($context->getData('contactName')),
		]);
		$mail->send();
	}

	private function context(int $contextId) {
		$context = Application::getContextDAO()->getById($contextId);
		if (!$context) {
			throw new ArnAssignFailed('no-journal');
		}
		return $context;
	}

	/**
	 * The current request, answering for this journal. A webhook already is;
	 * Acron (run after another page) and the command line are not, and
	 * EditorAction reads the journal from the request.
	 */
	private function request($context) {
		$request = Application::get()->getRequest();
		$router = $request->getRouter();
		if (!$router) {
			import('classes.core.PageRouter');
			$router = new PageRouter();
			$router->setApplication(Application::get());
			$router->setDispatcher(Application::get()->getDispatcher());
			$request->setRouter($router);
		}
		$router->_contexts[1] = $context;
		return $request;
	}
}
