<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan;

use PHPStan\Analyser\Error;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;
use Semitexa\Core\Http\PayloadFactory;
use Semitexa\Core\PHPStan\Rules\NoEvalRule;

/** @extends RuleTestCase<NoEvalRule> */
final class NoEvalRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoEvalRule();
    }

    #[Test]
    public function text_run_as_code_is_reported_wherever_it_stands(): void
    {
        self::assertSame(
            array_map(static fn (int $line): array => [$line, 'semitexa.noEval'], [11, 16, 26, 33, 46]),
            $this->reported(__DIR__ . '/Fixtures/Evals.php'),
        );
    }

    /** Its name is not null but never set, and a read of that is an error: the whole analysis stopped. */
    #[Test]
    public function a_class_without_a_name_is_read_like_any_other(): void
    {
        self::assertSame([[13, 'semitexa.noEval']], $this->reported(__DIR__ . '/Fixtures/EvalsInAClassWithoutAName.php'));
    }

    /** The one place that has it: were it gone from there, the exception should go too. */
    #[Test]
    public function the_factory_of_payloads_is_the_only_exception(): void
    {
        $factory = (string) (new \ReflectionClass(PayloadFactory::class))->getFileName();

        self::assertStringContainsString(' eval(', (string) file_get_contents($factory));
        self::assertSame([], $this->reported($factory));
    }

    /** @return list<array{int|null, string|null}> */
    private function reported(string $file): array
    {
        return array_map(static fn (Error $error): array => [$error->getLine(), $error->getIdentifier()], $this->gatherAnalyserErrors([$file]));
    }
}
