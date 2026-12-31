<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Semitexa\Core\PHPStan\Rules\CliOnlyCacheKey;
use Semitexa\Core\PHPStan\Rules\CliOnlyRule;

/**
 * Runs CliOnlyRule over real code. The web server has an image of its own,
 * without imagick and pcntl, and nothing in a class said that it needs them:
 * media decoded every upload with imagick inside its request.
 *
 * @extends RuleTestCase<CliOnlyRule>
 */
final class CliOnlyRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new CliOnlyRule($this->createReflectionProvider(), []);
    }

    public function testAClassARequestMayBuildDoesNoWorkOfACommand(): void
    {
        self::assertSame([
            '16 injects MarkedContract, which is #[CliOnly]',
            '22 injects Renderer, which is #[CliOnly]',
            '25 injects MarkedContract, which is #[CliOnly]',
            '40 draws with imagick',
            '41 draws with imagick',
            '42 draws with imagick',
            '43 starts a process',
            '44 starts a process',
            '45 starts a process',
            '46 calls pcntl_fork(), which the web server does not have',
            '48 calls pcntl_alarm(), which the web server does not have',
            '51 uses Renderer, which is #[CliOnly]',
            '52 uses Renderer, which is #[CliOnly]',
            '53 starts a process',
            '54 starts a process',
        ], $this->reported('RendersInARequest'));
    }

    /** The same work by a name the first list did not have (independent review, semitexa-core#376). */
    public function testTheOtherWaysToAProcessAndToAMarkedClass(): void
    {
        self::assertSame([
            '13 injects FactoryMarkedContract, which is #[CliOnly]',
            '16 injects Renderer, which is #[CliOnly]',
            '26 starts a process',
            '27 starts a process',
            '28 starts a process',
            '29 starts a process',
            '30 uses Renderer, which is #[CliOnly]',
        ], $this->reported('TakesAnotherWay'));
    }

    /** Else a warm cache keeps saying that a contract marked meanwhile is not. */
    public function testAMarkThatComesOrGoesEndsTheResultCache(): void
    {
        $dir = sys_get_temp_dir() . '/cli-only-marks-' . bin2hex(random_bytes(6));
        mkdir($dir . '/vendor', 0o777, true);
        try {
            file_put_contents($dir . '/Contract.php', '<?php interface Contract {}');
            $marks = new CliOnlyCacheKey([$dir]);
            $before = $marks->getHash();
            file_put_contents($dir . '/Contract.php', '<?php interface Contract { public function other(): void; }');
            file_put_contents($dir . '/vendor/Other.php', '<?php #[CliOnly] interface Other {}');
            self::assertSame($before, $marks->getHash(), 'PHPStan sees such changes itself');
            file_put_contents($dir . '/Contract.php', '<?php #[CliOnly] interface Contract {}');
            self::assertNotSame($before, $marked = $marks->getHash());
            file_put_contents($dir . '/Contract.php', '<?php #[\\Semitexa\\Core\\Attribute\\CliOnly] interface Contract {}');
            self::assertSame($marked, $marks->getHash(), 'by its whole name');
            self::assertSame($marks->getHash(), (new CliOnlyCacheKey([$dir . '/Contract.php']))->getHash(), 'a file named by itself');
        } finally {
            unlink($dir . '/Contract.php');
            unlink($dir . '/vendor/Other.php');
            rmdir($dir . '/vendor');
            rmdir($dir);
        }
    }

    /** Else whoever injects the contract gets the marked class, and the rule sees nothing. */
    public function testTheContractOfAMarkedClassIsMarkedToo(): void
    {
        self::assertSame(['10 its contract'], array_map(
            static fn (string $line): string => substr($line, 0, 15),
            $this->reported('RendererOfAnUnmarkedContract'),
        ));
    }

    public function testMarkedClassesCommandsAndGuardedSignalsAreLeftAlone(): void
    {
        foreach (['Renderer', 'ChildOfTheRenderer', 'RenderCommand', 'AsksWhetherThereIsPcntl', 'KeepsTheAnswer', 'AsksForTheExtension', 'LeavesTheWorkForAWorker'] as $fixture) {
            self::assertSame([], $this->reported($fixture), $fixture);
        }
    }

    /** Its body is in no class of its own, and PHPStan reads it only where both files are analysed. */
    public function testATraitIsReadAsPartOfTheClassThatUsesIt(): void
    {
        self::assertContains('11 starts a process', $this->reported('RendersInARequest', 'WaitsForAProcess'));
        self::assertSame([], $this->reported('Renderer', 'WaitsForAProcess'), 'a marked class may');
    }

    /** @return list<string> */
    private function reported(string $fixture, string ...$with): array
    {
        $class = 'Semitexa\\Core\\Tests\\Unit\\PHPStan\\Fixtures\\CliOnly\\' . $fixture;
        self::assertTrue(class_exists($class), "{$class} is not where it was: this test would check nothing");
        $said = [];
        $files = array_map(static fn (string $name): string => __DIR__ . "/Fixtures/CliOnly/{$name}.php", [$fixture, ...array_values($with)]);
        foreach ($this->gatherAnalyserErrors($files) as $error) {
            self::assertSame('semitexa.cliOnly', $error->getIdentifier());
            $said[] = $error->getLine() . ' ' . strtr($error->getMessage(), [
                $class . ' ' => '',
                'is #[CliOnly] and ' => '',
                ', and nothing keeps a request from building it. Mark the class #[CliOnly] and reach it through a command, a queued listener or a scheduled job.' => '',
            ]);
        }

        sort($said, SORT_NATURAL);

        return $said;
    }
}
