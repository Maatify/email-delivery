<?php

declare(strict_types=1);

namespace Tests\Integration;

use Maatify\EmailDelivery\Queue\DTO\EmailEnqueueRequestDTO;
use Maatify\EmailDelivery\Queue\DTO\EmailQueuePayloadDTO;
use Maatify\EmailDelivery\Queue\PdoEmailQueueWriter;
use Maatify\EmailDelivery\Renderer\TwigEmailRenderer;
use Maatify\EmailDelivery\Worker\EmailQueueWorker;
use Psr\Log\NullLogger;
use Tests\Support\EmailQueueTestFactory as Factory;
use Tests\Support\IsolatedEmailMysqlTestCase;
use Tests\Support\WorkerRecordingTransport;

/** `last_error` holds the last error until the job is sent, then it is cleared; attempts and failures are untouched. */
final class EmailQueueWorkerLastErrorMysqlTest extends IsolatedEmailMysqlTestCase
{
    private WorkerRecordingTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transport = new WorkerRecordingTransport();
        // The column shape consumer schemas use: a NULL write would fail here, so the fix must write ''.
        $this->pdo->exec("ALTER TABLE cd_email_queue MODIFY last_error VARCHAR(128) NOT NULL DEFAULT ''");
    }

    private function worker(): EmailQueueWorker
    {
        return new EmailQueueWorker(
            $this->pdo,
            Factory::crypto(),
            new TwigEmailRenderer(dirname(__DIR__) . '/Fixtures/templates', ['global_app_name' => 'Fixture'], false),
            $this->transport,
            new Factory(),
            new NullLogger()
        );
    }

    private function legacy(): void
    {
        (new PdoEmailQueueWriter($this->pdo, Factory::crypto(), new Factory()))->enqueue(
            'user',
            'legacy',
            'fixture@example.invalid',
            new EmailQueuePayloadDTO(['name' => 'Fixture'], 'welcome', 'en'),
            1
        );
    }

    private function keyed(): void
    {
        Factory::queue($this->pdo)->enqueueOnce(new EmailEnqueueRequestDTO(
            'fixture-last-error',
            'key-1',
            'user',
            '1',
            'fixture@example.invalid',
            new EmailQueuePayloadDTO(['name' => 'Fixture'], 'welcome', 'en'),
            1
        ));
    }

    private function column(string $name): string
    {
        $stmt = $this->pdo->query("SELECT $name FROM cd_email_queue");
        self::assertNotFalse($stmt);
        return self::text($stmt->fetchColumn());
    }

    /** Make the retried row due again without waiting for its backoff. */
    private function dueNow(): void
    {
        $this->pdo->exec('UPDATE cd_email_queue SET retry_after = NULL');
    }

    private function failsOnceThenSends(): void
    {
        $worker = $this->worker();
        $this->transport->failureMessage = 'Could not authenticate';
        $this->transport->fail = true;
        $worker->processBatch();
        self::assertSame('pending', $this->column('status'));
        self::assertSame('1', $this->column('attempts'));
        self::assertSame('smtp_transport_error: Could not authenticate', $this->column('last_error'), 'The retry write keeps the error.');

        $this->transport->fail = false;
        $this->dueNow();
        $worker->processBatch();
        self::assertSame(2, $this->transport->calls);
        self::assertSame('sent', $this->column('status'));
        self::assertSame('', $this->column('last_error'));
        self::assertSame('2', $this->column('attempts'), 'Clearing the error does not touch attempts.');
        self::assertNotSame('', $this->column('sent_at'));
    }

    public function testLegacyJobThatFailedOnceAndThenSentEndsSentWithEmptyLastErrorAndSameAttempts(): void
    {
        $this->legacy();
        $this->failsOnceThenSends();
    }

    public function testKeyedJobThatFailedOnceAndThenSentEndsSentWithEmptyLastErrorAndSameAttempts(): void
    {
        $this->keyed();
        $this->failsOnceThenSends();
    }

    public function testJobThatSendsFirstTimeKeepsAnEmptyLastError(): void
    {
        $this->legacy();
        $this->worker()->processBatch();
        self::assertSame('sent', $this->column('status'));
        self::assertSame('', $this->column('last_error'));
        self::assertSame('1', $this->column('attempts'));
    }

    public function testPermanentFailureKeepsLastError(): void
    {
        $this->legacy();
        $worker = $this->worker();
        $this->transport->fail = true;
        // EmailQueueWorker::MAX_ATTEMPTS is 4 (private): the job is settled failed by its fourth failed attempt.
        for ($attempt = 1; $attempt <= 4; ++$attempt) {
            self::assertSame('pending', $this->column('status'), 'Still retrying before attempt ' . $attempt . '.');
            $this->dueNow();
            $worker->processBatch();
        }
        self::assertSame('failed', $this->column('status'));
        self::assertSame(4, $this->transport->calls);
        self::assertSame('4', $this->column('attempts'));
        self::assertSame('smtp_transport_error: Fixture SMTP failure; no network', $this->column('last_error'));

        // A failed job is final: another batch changes nothing.
        $this->dueNow();
        $worker->processBatch();
        self::assertSame(4, $this->transport->calls);
        self::assertSame('failed', $this->column('status'));
        self::assertSame('4', $this->column('attempts'));
        self::assertSame('smtp_transport_error: Fixture SMTP failure; no network', $this->column('last_error'));
    }
}
