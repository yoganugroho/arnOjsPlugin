<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../plugins/generic/arn/classes/ArnEventProcessor.inc.php';

/** An in-memory arn_events_seen. */
final class FakeEventLog implements ArnEventLog {
	public $rows = [];

	public function claim(int $contextId, string $eventId, string $type): bool {
		$key = $contextId . '/' . $eventId;
		if (isset($this->rows[$key])) {
			return false;
		}
		$this->rows[$key] = ['type' => $type, 'status' => 'processing', 'error' => null];
		return true;
	}

	public function finish(int $contextId, string $eventId, string $status, ?string $error = null): void {
		$this->rows[$contextId . '/' . $eventId]['status'] = $status;
		$this->rows[$contextId . '/' . $eventId]['error'] = $error;
	}
}

/** Records calls; `failWith` makes assign() refuse, `crash` makes it throw. */
final class FakeAssigner implements ArnAssigner {
	public $assigned = [];
	public $cancelled = [];
	public $notified = [];
	public $failWith = null;
	public $crash = false;
	public $hasAssignment = true;

	public function assign(int $contextId, string $jobId, int $round, string $externalRef, array $reviewer): string {
		if ($this->crash) {
			throw new RuntimeException('database gone');
		}
		if ($this->failWith) {
			throw new ArnAssignFailed($this->failWith);
		}
		$this->assigned[] = compact('contextId', 'jobId', 'round', 'externalRef', 'reviewer');
		return 'assigned';
	}

	public function cancel(int $contextId, string $jobId): bool {
		$this->cancelled[] = [$contextId, $jobId];
		return $this->hasAssignment;
	}

	public function notifyFailure(int $contextId, array $event, string $reason): void {
		$this->notified[] = [$contextId, $event['id'], $reason];
	}
}

final class ArnEventProcessorTest extends TestCase {

	private $log;
	private $assigner;
	private $warnings = [];

	protected function setUp(): void {
		$this->log = new FakeEventLog();
		$this->assigner = new FakeAssigner();
	}

	private function processor(): ArnEventProcessor {
		return new ArnEventProcessor($this->log, $this->assigner, function ($m) { $this->warnings[] = $m; });
	}

	private function event(string $type, array $data = [], string $id = 'evt_1'): array {
		return [
			'id' => $id,
			'type' => $type,
			'created_at' => '2026-12-17T10:00:00Z',
			'job_id' => '6f1c2a4e-1b2c-4d5e-8f90-123456789abc',
			'data' => $data,
		];
	}

	private function accepted(array $overrides = []): array {
		return $this->event('job.accepted', array_merge([
			'reviewer' => [
				'reviewer_id' => '0b7e2c1a-9d8f-4e3b-a2c1-0f9e8d7c6b5a',
				'name' => 'Siti Rahma',
				'orcid' => '0000-0002-1825-0097',
				'email' => ' siti@example.ac.id ',
			],
			'external_ref' => '42',
		], $overrides));
	}

	public function testAcceptedAssigns(): void {
		$this->assertSame('done', $this->processor()->handle(7, $this->accepted()));
		$this->assertCount(1, $this->assigner->assigned);
		$call = $this->assigner->assigned[0];
		$this->assertSame(7, $call['contextId']);
		$this->assertSame('6f1c2a4e-1b2c-4d5e-8f90-123456789abc', $call['jobId']);
		$this->assertSame(1, $call['round']);
		$this->assertSame('42', $call['externalRef']);
		$this->assertSame('siti@example.ac.id', $call['reviewer']['email']);
		$this->assertSame('done', $this->log->rows['7/evt_1']['status']);
	}

	public function testFundedPassesRound(): void {
		$event = $this->event('job.funded', $this->accepted(['round' => 3])['data']);
		$this->assertSame('done', $this->processor()->handle(7, $event));
		$this->assertSame(3, $this->assigner->assigned[0]['round']);
	}

	public function testDuplicateIsHandledOnce(): void {
		$processor = $this->processor();
		$this->assertSame('done', $processor->handle(7, $this->accepted()));
		$this->assertSame('duplicate', $processor->handle(7, $this->accepted()));
		$this->assertCount(1, $this->assigner->assigned);
	}

	public function testSameEventIdInAnotherJournalIsNew(): void {
		$processor = $this->processor();
		$processor->handle(7, $this->accepted());
		$this->assertSame('done', $processor->handle(8, $this->accepted()));
		$this->assertCount(2, $this->assigner->assigned);
	}

	public function testMissingExternalRefFailsAndNotifies(): void {
		$this->assertSame('failed', $this->processor()->handle(7, $this->accepted(['external_ref' => null])));
		$this->assertSame([], $this->assigner->assigned);
		$this->assertSame(['failed', 'no-external-ref'], [$this->log->rows['7/evt_1']['status'], $this->log->rows['7/evt_1']['error']]);
		$this->assertSame([[7, 'evt_1', 'no-external-ref']], $this->assigner->notified);
	}

	public function testMissingEmailFails(): void {
		$event = $this->accepted();
		$event['data']['reviewer']['email'] = '';
		$this->assertSame('failed', $this->processor()->handle(7, $event));
		$this->assertSame('no-email', $this->log->rows['7/evt_1']['error']);
		$this->assertSame([], $this->assigner->assigned);
	}

	public function testAssignerRefusalIsRecorded(): void {
		$this->assigner->failWith = 'not-in-review';
		$this->assertSame('failed', $this->processor()->handle(7, $this->accepted()));
		$this->assertSame('not-in-review', $this->log->rows['7/evt_1']['error']);
		$this->assertSame([[7, 'evt_1', 'not-in-review']], $this->assigner->notified);
	}

	public function testFailedEventIsNotRetried(): void {
		$this->assigner->failWith = 'no-submission';
		$processor = $this->processor();
		$processor->handle(7, $this->accepted());
		$this->assigner->failWith = null;
		$this->assertSame('duplicate', $processor->handle(7, $this->accepted()));
		$this->assertSame([], $this->assigner->assigned);
		$this->assertCount(1, $this->assigner->notified);
	}

	public function testUnexpectedErrorIsRecordedWithoutDetails(): void {
		$this->assigner->crash = true;
		$this->assertSame('failed', $this->processor()->handle(7, $this->accepted()));
		$this->assertSame('error', $this->log->rows['7/evt_1']['error']);
		$this->assertStringContainsString('database gone', $this->warnings[0]);
	}

	public function testCancelledCancels(): void {
		$event = $this->event('job.cancelled', ['reason' => 'editor', 'refunded' => true, 'reposted' => false, 'external_ref' => '42']);
		$this->assertSame('done', $this->processor()->handle(7, $event));
		$this->assertSame([[7, '6f1c2a4e-1b2c-4d5e-8f90-123456789abc']], $this->assigner->cancelled);
	}

	public function testCancelledWithoutAssignmentIsNoted(): void {
		$this->assigner->hasAssignment = false;
		$event = $this->event('job.cancelled', ['reason' => 'reviewer_declined', 'refunded' => false, 'reposted' => true]);
		$this->assertSame('noted', $this->processor()->handle(7, $event));
	}

	public function testOtherEventsAreNotedOnly(): void {
		$processor = $this->processor();
		foreach (['job.expired', 'application.received', 'payout.sent', 'dispute.opened'] as $i => $type) {
			$this->assertSame('noted', $processor->handle(7, $this->event($type, [], 'evt_' . $i)));
		}
		$this->assertSame([], $this->assigner->assigned);
		$this->assertSame([], $this->assigner->cancelled);
	}

	public function testUnknownTypeOrNoIdIsIgnoredAndNotRecorded(): void {
		$processor = $this->processor();
		$this->assertSame('ignored', $processor->handle(7, $this->event('job.exploded')));
		$this->assertSame('ignored', $processor->handle(7, ['type' => 'job.accepted']));
		$this->assertSame([], $this->log->rows);
	}
}
