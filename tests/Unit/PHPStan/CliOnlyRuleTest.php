<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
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
            '12 injects Renderer, which is #[CliOnly]',
            '15 injects MarkedContract, which is #[CliOnly]',
            '30 draws with imagick',
            '31 draws with imagick',
            '32 draws with imagick',
            '33 starts a process',
            '34 starts a process',
            '35 starts a process',
            '36 calls pcntl_fork(), which the web server does not have',
            '37 uses Renderer, which is #[CliOnly]',
            '38 uses Renderer, which is #[CliOnly]',
            '39 starts a process',
            '40 starts a process',
        ], $this->reported('RendersInARequest'));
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
        foreach (['Renderer', 'ChildOfTheRenderer', 'RenderCommand', 'AsksWhetherThereIsPcntl', 'LeavesTheWorkForAWorker'] as $fixture) {
            self::assertSame([], $this->reported($fixture), $fixture);
        }
    }

    /** @return list<string> */
    private function reported(string $fixture): array
    {
        $class = 'Semitexa\\Core\\Tests\\Unit\\PHPStan\\Fixtures\\CliOnly\\' . $fixture;
        self::assertTrue(class_exists($class), "{$class} is not where it was: this test would check nothing");
        $said = [];
        foreach ($this->gatherAnalyserErrors([__DIR__ . "/Fixtures/CliOnly/{$fixture}.php"]) as $error) {
            self::assertSame('semitexa.cliOnly', $error->getIdentifier());
            $said[] = $error->getLine() . ' ' . strtr($error->getMessage(), [
                $class . ' ' => '',
                'is #[CliOnly] and ' => '',
                ', and a request may build it. Mark the class #[CliOnly] and reach it through a command, a queued listener or a scheduled job.' => '',
            ]);
        }

        return $said;
    }
}
