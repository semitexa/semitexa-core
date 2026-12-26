<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;
use Semitexa\Core\PHPStan\Rules\PatternInsideLetterRule;

/**
 * Runs PatternInsideLetterRule over real code and checks what it reports.
 *
 * @extends RuleTestCase<PatternInsideLetterRule>
 */
final class PatternInsideLetterRuleTest extends RuleTestCase
{
    private const FIXTURE = __DIR__ . '/Fixtures/PatternsInsideLetters.php';

    protected function getRule(): Rule
    {
        return new PatternInsideLetterRule();
    }

    #[Test]
    public function it_names_the_escape_that_reads_a_letter_in_two(): void
    {
        $said = array_map(
            static fn (\PHPStan\Analyser\Error $error): array => [$error->getLine(), substr($error->getMessage(), 0, 2), $error->getIdentifier()],
            $this->gatherAnalyserErrors([self::FIXTURE]),
        );

        self::assertSame(array_map(static fn (array $one): array => [...$one, 'semitexa.patternInsideLetter'], [
            [14, '\R'], [15, '\R'], [16, '\h'], [17, '\v'], [18, '\H'], [19, '\R'], [20, '\V'], [21, '\R'], [22, '\R'],
            [23, '\h'], [24, '\R'], [25, '\R'], [26, '\R'], [27, '\R'],
            [54, '\R'], [55, '\h'],
        ]), $said);
    }

    /** The reason the rule gives, shown on what PCRE does. */
    #[Test]
    public function the_bytes_it_speaks_of_are_halves_of_letters(): void
    {
        self::assertSame(["Ру\xD1", ' вікна'], preg_split('/\R/', 'Рух вікна'));
        self::assertSame(["\xD0", 'ік'], preg_split('/\h/', 'Рік'));
        self::assertSame(['Рух вікна'], preg_split('/\r\n|\n|\r/', 'Рух вікна'));
        self::assertSame(['Рух вікна'], preg_split('/\R/u', 'Рух вікна'));
    }
}
