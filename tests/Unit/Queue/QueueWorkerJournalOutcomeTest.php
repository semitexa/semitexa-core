<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Queue;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Semitexa\Core\Queue\QueueWorker;

/**
 * What the journal is told about one consumed message.
 *
 * Three things went wrong here and each was caught in review of
 * semitexa-core#129: a retried attempt reported success, an operational
 * follow-up line replaced the failure reason, and the truncation reached for
 * mbstring inside a finally block on a host that need not have it.
 */
final class QueueWorkerJournalOutcomeTest extends TestCase
{
    #[Test]
    public function the_first_error_survives_a_later_warning(): void
    {
        $worker = $this->worker();

        $this->log($worker, '❌ Error executing handler: connection refused', 'error');
        $this->log($worker, '⚠️  Message moved to DLQ', 'warning');

        self::assertSame(
            'Error executing handler: connection refused',
            $this->read($worker, 'messageProblem'),
            'the journal must carry the failure reason, not the operational follow-up',
        );
    }

    #[Test]
    public function a_warning_still_records_a_reason_when_nothing_failed_yet(): void
    {
        $worker = $this->worker();

        $this->log($worker, '⚠️  Handler App\\Nope not found', 'warning');

        self::assertSame('Handler App\\Nope not found', $this->read($worker, 'messageProblem'));
    }

    /** A driver's message in its own charset left the record of the failure with no reason. */
    #[Test]
    public function a_reason_that_is_not_utf8_is_still_a_reason(): void
    {
        // verify:accept-test-change the cut moved to Str::clip(): StrTest checks it, on more texts
        $worker = $this->worker();

        $this->log($worker, "❌ Error executing handler: acc\xe8s refus\xe9", 'error');

        self::assertSame("Error executing handler: acc\u{FFFD}s refus\u{FFFD}", $this->read($worker, 'messageProblem'));
    }

    private function worker(): QueueWorker
    {
        $worker = (new \ReflectionClass(QueueWorker::class))->newInstanceWithoutConstructor();
        foreach (['messageProblem' => null, 'messageStatus' => null] as $field => $value) {
            (new ReflectionProperty(QueueWorker::class, $field))->setValue($worker, $value);
        }
        (new ReflectionProperty(QueueWorker::class, 'messageProblemIsError'))->setValue($worker, false);

        return $worker;
    }

    private function log(QueueWorker $worker, string $message, string $level): void
    {
        (new ReflectionMethod(QueueWorker::class, 'log'))->invoke($worker, $message, $level);
    }

    private function read(QueueWorker $worker, string $field): mixed
    {
        return (new ReflectionProperty(QueueWorker::class, $field))->getValue($worker);
    }
}
