<?php

/**
 * @file plugins/generic/arn/ojs34/ArnReviewerAssigner.php
 *
 * Copyright (c) 2026 Aksara Science
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ArnReviewerAssigner
 * @brief The OJS 3.4/3.5 port of classes/ArnReviewerAssigner.inc.php: the only
 * 3.4+ class that calls OJS's repositories and DAOs. ArnEventProcessor is shared.
 *
 * It does what an editor's "Add Reviewer" does (ReviewerForm, CreateReviewerForm,
 * EditorAction::addReviewer) and what "Unassign Reviewer" does on cancellation
 * (UnassignReviewerForm), without a logged-in user, so it works the same from a
 * webhook, from Acron or OJS 3.5's task runner, and from the command line.
 * EditorAction::addReviewer itself can't be used: on 3.4 and 3.5 it logs and
 * mails as the logged-in user, and fails without one. Its steps are here,
 * logged as a system event (no user).
 *
 * Where 3.4 and 3.5 differ (review assignments, notifications, one-click
 * access), ArnPluginBase::isOjs35() decides.
 */

namespace APP\plugins\generic\arn\ojs34;

require_once(dirname(__DIR__) . '/classes/ArnPorts.inc.php');

use APP\core\Application;
use APP\core\PageRouter;
use APP\facades\Repo;
use APP\notification\Notification;
use APP\notification\NotificationManager;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PKP\core\Core;
use PKP\db\DAORegistry;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\mail\Mailable;
use PKP\mail\mailables\ReviewerRegister;
use PKP\mail\mailables\ReviewerUnassign;
use PKP\mail\mailables\ReviewRequest;
use PKP\mail\mailables\ReviewRequestSubsequent;
use PKP\mail\variables\ReviewAssignmentEmailVariable;
use PKP\plugins\Hook;
use PKP\security\AccessKeyManager;
use PKP\security\Role;
use PKP\security\Validation;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submissionFile\SubmissionFile;

class ArnReviewerAssigner implements \ArnAssigner {

	public function assign(int $contextId, string $jobId, int $round, string $externalRef, array $reviewer): string {
		$context = $this->context($contextId);
		if (!ctype_digit($externalRef)) {
			throw new \ArnAssignFailed('bad-external-ref');
		}
		$submission = Repo::submission()->get((int) $externalRef);
		if (!$submission || (int) $submission->getData('contextId') !== $contextId) {
			throw new \ArnAssignFailed('no-submission');
		}
		if (in_array((int) $submission->getData('status'), [Submission::STATUS_DECLINED, Submission::STATUS_PUBLISHED], true)) {
			throw new \ArnAssignFailed('submission-closed');
		}
		if ((int) $submission->getData('stageId') !== WORKFLOW_STAGE_ID_EXTERNAL_REVIEW) {
			throw new \ArnAssignFailed('not-in-review');
		}
		$reviewRound = DAORegistry::getDAO('ReviewRoundDAO')->getLastReviewRoundBySubmissionId($submission->getId(), WORKFLOW_STAGE_ID_EXTERNAL_REVIEW);
		if (!$reviewRound) {
			throw new \ArnAssignFailed('no-review-round');
		}

		$request = $this->request($context);
		[$user, $password] = $this->reviewerUser($context, $reviewer);
		if ($this->findAssignment($reviewRound->getId(), $user->getId())) {
			return 'already';
		}
		if (Hook::call('EditorAction::addReviewer', [&$submission, $user->getId()])) {
			throw new \ArnAssignFailed('assignment-refused');
		}

		$numWeeks = (int) $context->getData('numWeeksPerReview');
		$reviewDueDate = date('Y-m-d', strtotime('+' . ($numWeeks > 0 ? $numWeeks : 4) . ' week'));
		$numWeeks = (int) $context->getData('numWeeksPerResponse');
		$responseDueDate = date('Y-m-d', strtotime('+' . ($numWeeks > 0 ? $numWeeks : 3) . ' week'));
		$reviewMethod = (int) $context->getData('defaultReviewMode') ?: ReviewAssignment::SUBMISSION_REVIEW_METHOD_DOUBLEANONYMOUS;

		// The section's review form, as ReviewerForm uses by default
		$sectionId = $submission->getCurrentPublication()->getData(Application::getSectionIdPropName());
		$section = $sectionId ? Repo::section()->get((int) $sectionId, $contextId) : null;
		$reviewFormId = $section ? (int) $section->getReviewFormId() : 0;
		$reviewForm = $reviewFormId ? DAORegistry::getDAO('ReviewFormDAO')->getById($reviewFormId, Application::getContextAssocType(), $contextId) : null;

		$reviewAssignment = $this->addAssignment([
			'submissionId' => $submission->getId(),
			'reviewerId' => $user->getId(),
			'dateAssigned' => Core::getCurrentDate(),
			'dateNotified' => Core::getCurrentDate(),
			'dateDue' => $reviewDueDate,
			'dateResponseDue' => $responseDueDate,
			'lastModified' => Core::getCurrentDate(),
			'stageId' => $reviewRound->getStageId(),
			'round' => $reviewRound->getRound(),
			'reviewRoundId' => $reviewRound->getId(),
			'reviewMethod' => $reviewMethod,
			'reviewFormId' => $reviewForm ? $reviewFormId : null,
		]);

		(new NotificationManager())->createNotification(...array_merge(
			ArnPluginBase::isOjs35() ? [] : [$request],
			[
				$user->getId(),
				Notification::NOTIFICATION_TYPE_REVIEW_ASSIGNMENT,
				$contextId,
				Application::ASSOC_TYPE_REVIEW_ASSIGNMENT,
				$reviewAssignment->getId(),
				Notification::NOTIFICATION_LEVEL_TASK,
			]
		));
		$this->log($submission, PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_ASSIGN, 'log.review.reviewerAssigned', [
			'reviewAssignment' => $reviewAssignment->getId(),
			'reviewerName' => $user->getFullName(),
			'submissionId' => $submission->getId(),
			'stageId' => $reviewRound->getStageId(),
			'round' => $reviewRound->getRound(),
		]);

		// The reviewer sees every file of the round, as ReviewerForm selects by default
		$files = Repo::submissionFile()->getCollector()
			->filterBySubmissionIds([$submission->getId()])
			->filterByReviewRoundIds([$reviewRound->getId()])
			->filterByFileStages([SubmissionFile::SUBMISSION_FILE_REVIEW_FILE])
			->getMany();
		$reviewFilesDao = DAORegistry::getDAO('ReviewFilesDAO');
		foreach ($files as $file) {
			$reviewFilesDao->grant($reviewAssignment->getId(), $file->getId());
		}

		DB::table('arn_assignments')->insert([
			'context_id' => $contextId,
			'job_id' => substr($jobId, 0, 64),
			'round' => $round,
			'submission_id' => $submission->getId(),
			'review_assignment_id' => $reviewAssignment->getId(),
			'created_at' => Core::getCurrentDate(),
		]);

		if ($password !== null) {
			$this->sendRegister($context, $user, $password);
		}
		$this->sendRequest($context, $submission, $reviewRound, $reviewAssignment, $user);
		return 'assigned';
	}

	public function cancel(int $contextId, string $jobId): bool {
		$context = $this->context($contextId);
		$rows = DB::table('arn_assignments')
			->where('context_id', $contextId)
			->where('job_id', $jobId)
			->whereNull('cancelled_at')
			->get();
		$cancelled = false;
		foreach ($rows as $row) {
			$reviewAssignment = $this->getAssignment((int) $row->review_assignment_id);
			if (!$reviewAssignment || $reviewAssignment->getDateCompleted() || $reviewAssignment->getCancelled() || $reviewAssignment->getDeclined()) {
				// Submitted, or already closed by the editor: leave it
				continue;
			}
			$submission = Repo::submission()->get($reviewAssignment->getSubmissionId());
			$reviewer = Repo::user()->get($reviewAssignment->getReviewerId(), true);
			if (!$submission || Hook::call('EditorAction::clearReview', [&$submission, $reviewAssignment])) {
				continue;
			}
			if ($reviewer) {
				$this->sendCancel($context, $submission, $reviewAssignment, $reviewer);
			}

			// As UnassignReviewerForm: cancel a confirmed review, delete an unconfirmed one
			$this->closeAssignment($reviewAssignment);
			$submission->stampModified();
			Repo::submission()->dao->update($submission);
			$this->deleteNotification($reviewAssignment);
			$this->log($submission, PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_CLEAR, 'log.review.reviewCleared', [
				'reviewAssignmentId' => $reviewAssignment->getId(),
				'reviewerName' => $reviewer ? $reviewer->getFullName() : '',
				'submissionId' => $submission->getId(),
				'stageId' => $reviewAssignment->getStageId(),
				'round' => $reviewAssignment->getRound(),
			]);
			DB::table('arn_assignments')->where('id', $row->id)->update(['cancelled_at' => Core::getCurrentDate()]);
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
		$managers = Repo::user()->getCollector()
			->filterByContextIds([$contextId])
			->filterByRoleIds([Role::ROLE_ID_MANAGER])
			->getMany();
		foreach ($managers as $manager) {
			// A task in the manager's OJS dashboard, and the same text by email
			$notificationManager->createNotification(...array_merge(
				ArnPluginBase::isOjs35() ? [] : [$request],
				[
					$manager->getId(),
					Notification::NOTIFICATION_TYPE_WARNING,
					$contextId,
					Application::ASSOC_TYPE_JOURNAL,
					$contextId,
					Notification::NOTIFICATION_LEVEL_TASK,
					['contents' => $message],
				]
			));
			$mail = new Mailable();
			$mail->from($context->getData('contactEmail'), $context->getData('contactName'))
				->to($manager->getEmail(), $manager->getFullName())
				->subject(__('plugins.generic.arn.failed.subject'))
				->body(htmlspecialchars($message));
			Mail::send($mail);
		}
	}

	/**
	 * The OJS user for the reviewer's email, with the Reviewer role here.
	 * @return array [user, the new account's password or null]
	 */
	private function reviewerUser($context, array $reviewer): array {
		$email = $reviewer['email'];
		$user = Repo::user()->getByEmail($email, true);
		if ($user && $user->getDisabled()) {
			throw new \ArnAssignFailed('user-disabled');
		}
		$password = null;
		if (!$user) {
			[$user, $password] = $this->createUser($context, $reviewer);
		}

		$roleDao = DAORegistry::getDAO('RoleDAO');
		if (!$roleDao->userHasRole($context->getId(), $user->getId(), Role::ROLE_ID_REVIEWER)) {
			$group = Repo::userGroup()->getByRoleIds([Role::ROLE_ID_REVIEWER], $context->getId(), true)->first();
			if (!$group) {
				throw new \ArnAssignFailed('no-reviewer-group');
			}
			Repo::userGroup()->assignUserToGroup($user->getId(), ArnPluginBase::isOjs35() ? $group->id : $group->getId());
		}
		return [$user, $password];
	}

	/** As CreateReviewerForm: a random password, sent with OJS's reviewer registration email. */
	private function createUser($context, array $reviewer): array {
		$locale = $context->getPrimaryLocale();
		$name = trim((string) ($reviewer['name'] ?? ''));
		$user = Repo::user()->newDataObject();
		$user->setGivenName($name !== '' ? $name : $reviewer['email'], $locale);
		$user->setFamilyName('', $locale);
		$user->setEmail($reviewer['email']);
		$orcid = (string) ($reviewer['orcid'] ?? '');
		if (preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/', $orcid)) {
			$user->setOrcid('https://orcid.org/' . $orcid);
		}
		$user->setInlineHelp(1);
		$user->setUsername($this->username($reviewer['email']));
		$password = Validation::generatePassword();
		$user->setPassword(Validation::encryptCredentials($user->getUsername(), $password));
		$user->setMustChangePassword(true);
		$user->setDateRegistered(Core::getCurrentDate());
		Repo::user()->add($user);
		return [$user, $password];
	}

	/** A free username from the email's local part: lowercase letters and digits. */
	private function username(string $email): string {
		$base = preg_replace('/[^a-z0-9]/', '', strtolower(strstr($email, '@', true)));
		if (strlen($base) < 3) {
			$base = 'reviewer' . $base;
		}
		$base = substr($base, 0, 24);
		$username = $base;
		for ($i = 2; Repo::user()->getByUsername($username, true); $i++) {
			$username = $base . $i;
		}
		return $username;
	}

	/** REVIEWER_REGISTER, as CreateReviewerForm sends it: the new account's username and password. */
	private function sendRegister($context, $user, string $password): void {
		$mailable = new ReviewerRegister($context, $password);
		$mailable->recipients($user);  // one user here, unlike other mailables
		$this->sendTemplate($context, $mailable);
	}

	/**
	 * REVIEW_REQUEST, or REVIEW_REQUEST_SUBSEQUENT after round 1, as
	 * EditorAction::createMail builds it, with the one-click link when the
	 * journal uses them.
	 */
	private function sendRequest($context, $submission, $reviewRound, $reviewAssignment, $reviewer): void {
		$mailable = $reviewRound->getRound() == 1
			? new ReviewRequest($context, $submission, $reviewAssignment)
			: new ReviewRequestSubsequent($context, $submission, $reviewAssignment);

		if ($context->getData('reviewerAccessKeysEnabled')) {
			if (ArnPluginBase::isOjs35()) {
				$invitation = new \PKP\invitation\invitations\reviewerAccess\ReviewerAccessInvite();
				$invitation->initialize($reviewer->getId(), $context->getId(), null, null);
				$invitation->getPayload()->reviewAssignmentId = $reviewAssignment->getId();
				$invitation->updatePayload();
				$invitation->invite();
				$invitation->updateMailableWithUrl($mailable);
			} else {
				$expiryDays = ((int) $context->getData('numWeeksPerReview') + 4) * 7;
				$accessKey = (new AccessKeyManager())->createKey($context->getId(), $reviewer->getId(), $reviewAssignment->getId(), $expiryDays);
				$mailable->buildViewDataUsing(function () use ($context, $reviewAssignment, $accessKey) {
					return [
						ReviewAssignmentEmailVariable::REVIEW_ASSIGNMENT_URL => Application::get()->getDispatcher()->url(
							Application::get()->getRequest(),
							Application::ROUTE_PAGE,
							$context->getData('urlPath'),
							'reviewer',
							'submission',
							null,
							['submissionId' => $reviewAssignment->getSubmissionId(), 'reviewId' => $reviewAssignment->getId(), 'key' => $accessKey]
						),
					];
				});
			}
		}
		$mailable->recipients([$reviewer]);
		$mailable->addData([
			'reviewerName' => htmlspecialchars($reviewer->getFullName()),
			'reviewerUserName' => htmlspecialchars($reviewer->getUsername()),
		]);
		$this->sendTemplate($context, $mailable);
	}

	/** REVIEW_CANCEL, as UnassignReviewerForm sends it. */
	private function sendCancel($context, $submission, $reviewAssignment, $reviewer): void {
		$mailable = new ReviewerUnassign($context, $submission, $reviewAssignment);
		$mailable->recipients([$reviewer]);
		$this->sendTemplate($context, $mailable);
	}

	/**
	 * Send a mailable with its email template. These mailables take a user as
	 * sender, not an address; with no logged-in editor, the sender is the
	 * journal's contact, as an unsaved user, who also signs it ({$signature}).
	 */
	private function sendTemplate($context, Mailable $mailable): void {
		$locale = $context->getPrimaryLocale();
		$template = Repo::emailTemplate()->getByKey($context->getId(), $mailable::getEmailTemplateKey());
		if (!$template) {
			return;
		}
		$contact = Repo::user()->newDataObject();
		$contact->setEmail((string) $context->getData('contactEmail'));
		$contact->setGivenName((string) $context->getData('contactName'), $locale);
		$contact->setFamilyName('', $locale);
		$mailable
			->sender($contact)
			->subject($template->getLocalizedData('subject', $locale))
			->body($template->getLocalizedData('body', $locale));
		Mail::send($mailable);
	}

	/** A submission event, logged as the system's (no user), as OJS logs automated events. */
	private function log($submission, int $eventType, string $message, array $params): void {
		Repo::eventLog()->add(Repo::eventLog()->newDataObject(array_merge([
			'assocType' => Application::ASSOC_TYPE_SUBMISSION,
			'assocId' => $submission->getId(),
			'eventType' => $eventType,
			'userId' => null,
			'message' => $message,
			'isTranslated' => false,
			'dateLogged' => Core::getCurrentDate(),
		], $params)));
	}

	//
	// Review assignments: a DAO in 3.4, a repository in 3.5
	//

	private function findAssignment(int $reviewRoundId, int $reviewerId): ?ReviewAssignment {
		if (ArnPluginBase::isOjs35()) {
			return Repo::reviewAssignment()->getCollector()
				->filterByReviewRoundIds([$reviewRoundId])
				->filterByReviewerIds([$reviewerId])
				->getMany()
				->first();
		}
		return DAORegistry::getDAO('ReviewAssignmentDAO')->getReviewAssignment($reviewRoundId, $reviewerId);
	}

	private function getAssignment(int $id): ?ReviewAssignment {
		return ArnPluginBase::isOjs35()
			? Repo::reviewAssignment()->get($id)
			: DAORegistry::getDAO('ReviewAssignmentDAO')->getById($id);
	}

	private function addAssignment(array $data): ReviewAssignment {
		if (ArnPluginBase::isOjs35()) {
			$data['considered'] = ReviewAssignment::REVIEW_ASSIGNMENT_NEW;
			$id = Repo::reviewAssignment()->add(Repo::reviewAssignment()->newDataObject($data));
			return Repo::reviewAssignment()->get($id);
		}
		$reviewAssignmentDao = DAORegistry::getDAO('ReviewAssignmentDAO');
		$reviewAssignment = $reviewAssignmentDao->newDataObject();
		foreach ($data as $key => $value) {
			$reviewAssignment->setData($key, $value);
		}
		$reviewAssignmentDao->insertObject($reviewAssignment);
		return $reviewAssignment;
	}

	private function closeAssignment(ReviewAssignment $reviewAssignment): void {
		$confirmed = (bool) $reviewAssignment->getDateConfirmed();
		if (ArnPluginBase::isOjs35()) {
			if ($confirmed) {
				Repo::reviewAssignment()->edit($reviewAssignment, ['cancelled' => true, 'dateCancelled' => Core::getCurrentDate()]);
			} else {
				Repo::reviewAssignment()->delete($reviewAssignment);
			}
			return;
		}
		$reviewAssignmentDao = DAORegistry::getDAO('ReviewAssignmentDAO');
		if ($confirmed) {
			$reviewAssignment->setCancelled(true);
			$reviewAssignmentDao->updateObject($reviewAssignment);
		} else {
			$reviewAssignmentDao->deleteById($reviewAssignment->getId());
		}
	}

	private function deleteNotification(ReviewAssignment $reviewAssignment): void {
		if (ArnPluginBase::isOjs35()) {
			Notification::withAssoc(Application::ASSOC_TYPE_REVIEW_ASSIGNMENT, $reviewAssignment->getId())
				->withUserId($reviewAssignment->getReviewerId())
				->withType(Notification::NOTIFICATION_TYPE_REVIEW_ASSIGNMENT)
				->delete();
			return;
		}
		DAORegistry::getDAO('NotificationDAO')->deleteByAssoc(
			Application::ASSOC_TYPE_REVIEW_ASSIGNMENT,
			$reviewAssignment->getId(),
			$reviewAssignment->getReviewerId(),
			Notification::NOTIFICATION_TYPE_REVIEW_ASSIGNMENT
		);
	}

	private function context(int $contextId) {
		$context = Application::getContextDAO()->getById($contextId);
		if (!$context) {
			throw new \ArnAssignFailed('no-journal');
		}
		return $context;
	}

	/**
	 * The current request, answering for this journal. A webhook already is;
	 * Acron, the task runner (run after another page) and the command line are
	 * not, and OJS reads the journal from the request.
	 */
	private function request($context) {
		$request = Application::get()->getRequest();
		$router = $request->getRouter();
		if (!$router) {
			$router = new PageRouter();
			$router->setApplication(Application::get());
			$router->setDispatcher(Application::get()->getDispatcher());
			$request->setRouter($router);
		}
		$router->_context = $context;
		return $request;
	}
}
