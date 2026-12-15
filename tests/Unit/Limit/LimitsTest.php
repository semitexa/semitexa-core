<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Limit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Application\Console\Command\LimitKeysCommand;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Limit\AllowEverythingLimits;
use Semitexa\Core\Limit\AsLimitKey;
use Semitexa\Core\Limit\AsUsageMetric;
use Semitexa\Core\Limit\LimitDecision;
use Semitexa\Core\Limit\LimitRequest;
use Semitexa\Core\Limit\LimitsInterface;

final class LimitsTest extends TestCase
{
    #[Test]
    public function the_bundled_answer_allows_everything_and_is_the_contract_s_default(): void
    {
        $decision = (new AllowEverythingLimits())->check(new LimitRequest('u1', 'notes.created', 1000));
        self::assertTrue($decision->allowed);
        self::assertSame('', $decision->reason);

        $declared = (new \ReflectionClass(AllowEverythingLimits::class))->getAttributes(SatisfiesServiceContract::class);
        self::assertCount(1, $declared);
        self::assertSame(LimitsInterface::class, $declared[0]->newInstance()->of);
    }

    #[Test]
    public function a_refusal_says_why(): void
    {
        $refused = LimitDecision::refuse('  You have used your 50 notes this month. ');
        self::assertFalse($refused->allowed);
        self::assertSame('You have used your 50 notes this month.', $refused->reason);

        $this->expectException(\InvalidArgumentException::class);
        LimitDecision::refuse(' ');
    }

    #[Test]
    public function a_request_names_a_declared_shape_of_key_and_a_positive_amount(): void
    {
        foreach (['notes.created', 'mail-sent', 'api_calls', 'a1.b2'] as $key) {
            self::assertSame($key, (new LimitRequest('u1', $key))->key);
        }
        foreach ([['', 1], ['Notes', 1], ['notes..created', 1], ['.notes', 1], ['notes created', 1], [str_repeat('a', 101), 1], ['notes', 0], ['notes', -3]] as [$key, $amount]) {
            try {
                new LimitRequest('u1', $key, $amount);
                self::fail("accepted '{$key}' x {$amount}");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function limits_keys_lists_each_key_once_with_who_declares_it(): void
    {
        $read = LimitKeysCommand::keys([LimitFixtureNotes::class, LimitFixtureExport::class, \stdClass::class, 'No\\Such\\Klass']);

        self::assertSame([], $read['errors']);
        self::assertSame([
            ['key' => 'exports.run', 'summary' => 'Exports an account runs.', 'declared_by' => [LimitFixtureExport::class]],
            ['key' => 'notes.created', 'summary' => 'Notes an account creates.', 'declared_by' => [LimitFixtureNotes::class, LimitFixtureExport::class]],
        ], $read['keys']);
    }

    /** CodeRabbit, core#324: a bad declaration among good ones was skipped, with the rest of its class, and the command passed. */
    #[Test]
    public function a_bad_declaration_is_named_and_the_good_ones_beside_it_are_kept(): void
    {
        $read = LimitKeysCommand::keys([LimitFixtureHalfBad::class]);

        self::assertSame(['notes.created', 'notes.exported'], array_column($read['keys'], 'key'));
        self::assertCount(1, $read['errors']);
        self::assertStringStartsWith(LimitFixtureHalfBad::class . ': ', $read['errors'][0]);
        self::assertStringContainsString("got 'INVALID'", $read['errors'][0]);
    }

    /** Review of core#324's fix: the failure has to reach the exit code, in text and in JSON. */
    #[Test]
    public function limits_keys_fails_on_a_bad_declaration_in_both_forms(): void
    {
        foreach ([[LimitFixtureHalfBad::class], [LimitFixtureNotes::class]] as $classes) {
            $discovery = new class ($classes) extends \Semitexa\Core\Discovery\ClassDiscovery {
                /** @param list<string> $classes */
                public function __construct(private array $classes) {}

                public function findClassesWithAttribute(string $attributeClass): array
                {
                    return $this->classes;
                }
            };
            $command = new LimitKeysCommand();
            (new \ReflectionProperty(LimitKeysCommand::class, 'classDiscovery'))->setValue($command, $discovery);
            $bad = $classes === [LimitFixtureHalfBad::class];

            $text = new \Symfony\Component\Console\Tester\CommandTester($command);
            self::assertSame($bad ? 1 : 0, $text->execute([]));
            self::assertStringContainsString('notes.created', $text->getDisplay());

            $json = new \Symfony\Component\Console\Tester\CommandTester($command);
            self::assertSame($bad ? 1 : 0, $json->execute(['--json' => true]));
            $decoded = json_decode($json->getDisplay(), true);
            self::assertIsArray($decoded);
            self::assertCount($bad ? 1 : 0, is_array($decoded['errors'] ?? null) ? $decoded['errors'] : ['missing', 'errors']);
        }
    }

    /** CodeRabbit, core#324: '$' matched before a final newline. */
    #[Test]
    public function a_key_with_a_trailing_newline_is_refused(): void
    {
        self::assertFalse(AsLimitKey::isValidKey("notes.created\n"));
        self::assertTrue(AsLimitKey::isValidKey('notes.created'));
    }

    /** tk-osbase-limits-and-usage: the list prints every limit key AND usage metric the installed apps declare. */
    #[Test]
    public function limits_keys_lists_the_usage_metrics_beside_the_keys(): void
    {
        $read = LimitKeysCommand::metrics([LimitFixtureNotes::class, LimitFixtureMetrics::class, LimitFixtureBadMetric::class]);

        self::assertSame([
            ['metric' => 'ai.tokens', 'summary' => 'Model tokens an account spent.', 'declared_by' => [LimitFixtureMetrics::class]],
            ['metric' => 'notes.created', 'summary' => 'Notes an account created.', 'declared_by' => [LimitFixtureNotes::class, LimitFixtureMetrics::class]],
        ], $read['metrics']);
        self::assertCount(1, $read['errors']);
        self::assertStringContainsString("got 'Bad Metric'", $read['errors'][0]);

        $discovery = new class extends \Semitexa\Core\Discovery\ClassDiscovery {
            public function __construct() {}

            public function findClassesWithAttribute(string $attributeClass): array
            {
                return $attributeClass === AsUsageMetric::class ? [LimitFixtureMetrics::class] : [LimitFixtureExport::class];
            }
        };
        $command = new LimitKeysCommand();
        (new \ReflectionProperty(LimitKeysCommand::class, 'classDiscovery'))->setValue($command, $discovery);

        $json = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(0, $json->execute(['--json' => true]));
        $decoded = json_decode($json->getDisplay(), true);
        self::assertIsArray($decoded);
        self::assertSame(['exports.run', 'notes.created'], array_column(is_array($decoded['keys'] ?? null) ? $decoded['keys'] : [], 'key'));
        self::assertSame(['ai.tokens', 'notes.created'], array_column(is_array($decoded['metrics'] ?? null) ? $decoded['metrics'] : [], 'metric'));

        $text = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(0, $text->execute([]));
        self::assertStringContainsString("Usage metrics:\nai.tokens  Model tokens an account spent.", $text->getDisplay());
    }

    /** CodeRabbit, core#325: a recorder discovery could not load was missing from the list, and the command passed. */
    #[Test]
    public function limits_keys_fails_when_a_class_could_not_be_loaded_and_keeps_what_it_read(): void
    {
        $discovery = new class extends \Semitexa\Core\Discovery\ClassDiscovery {
            public function __construct() {}

            public function findClassesWithAttribute(string $attributeClass): array
            {
                return $attributeClass === AsUsageMetric::class ? [LimitFixtureMetrics::class] : [LimitFixtureExport::class];
            }

            public function unloadableClasses(): array
            {
                return ['App\\Recorder' => 'Class "App\\Base" not found'];
            }
        };
        $command = new LimitKeysCommand();
        (new \ReflectionProperty(LimitKeysCommand::class, 'classDiscovery'))->setValue($command, $discovery);

        $json = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(1, $json->execute(['--json' => true]));
        $decoded = json_decode($json->getDisplay(), true);
        self::assertIsArray($decoded);
        self::assertSame(['ai.tokens', 'notes.created'], array_column(is_array($decoded['metrics'] ?? null) ? $decoded['metrics'] : [], 'metric'));
        self::assertSame(['App\\Recorder: could not be loaded, so its limit keys and usage metrics are not listed: Class "App\\Base" not found'], $decoded['errors'] ?? null);
    }

    #[Test]
    public function a_badly_named_metric_is_refused_where_it_is_declared(): void
    {
        $this->expectException(\ValueError::class);
        new AsUsageMetric('Notes Created');
    }

    #[Test]
    public function a_badly_named_key_is_refused_where_it_is_declared(): void
    {
        $this->expectException(\ValueError::class);
        new AsLimitKey('Notes Created');
    }
}

#[AsLimitKey('notes.created', summary: 'Notes an account creates.')]
#[AsUsageMetric('notes.created', summary: 'Notes an account created.')]
final class LimitFixtureNotes
{
}

#[AsLimitKey('notes.created')]
#[AsLimitKey('INVALID')]
#[AsLimitKey('notes.exported')]
final class LimitFixtureHalfBad
{
}

#[AsLimitKey('exports.run', summary: 'Exports an account runs.')]
#[AsLimitKey('notes.created')]
final class LimitFixtureExport
{
}

#[AsUsageMetric('ai.tokens', summary: 'Model tokens an account spent.')]
#[AsUsageMetric('notes.created')]
final class LimitFixtureMetrics
{
}

#[AsUsageMetric('Bad Metric')]
final class LimitFixtureBadMetric
{
}
