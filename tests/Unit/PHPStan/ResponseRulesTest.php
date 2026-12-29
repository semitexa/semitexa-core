<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;
use Semitexa\Core\Application\Console\Command\LintResponsesCommand;
use Semitexa\Core\PHPStan\Rules\DirectResponseConstructionRule;
use Semitexa\Core\PHPStan\Rules\HandlerReturnsResponseRule;

/**
 * The two rules on responses compared with Semitexa\Core\Response, a class that is called HttpResponse now, and reported
 * nothing (tk-response-rules-name-a-class-that-is-gone).
 *
 * @extends RuleTestCase<Rule<covariant \PhpParser\Node>>
 */
final class ResponseRulesTest extends RuleTestCase
{
    /** @var class-string<Rule<covariant \PhpParser\Node>> */
    private static string $rule = HandlerReturnsResponseRule::class;

    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/response-rules-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->project));
    }

    protected function getRule(): Rule
    {
        return new (self::$rule)();
    }

    #[Test]
    public function a_handler_that_returns_an_http_response_is_reported(): void
    {
        self::$rule = HandlerReturnsResponseRule::class;

        self::assertSame(['semitexa.handlerReturnsResponse AnswersByItself.php:12'], $this->reported('src/modules/Shop/src/Application'));
    }

    /** By its class, not by the name it is imported under; and not where the framework answers for itself, or in a test. */
    #[Test]
    public function a_response_built_in_application_code_is_reported(): void
    {
        self::$rule = DirectResponseConstructionRule::class;
        $built = ['semitexa.directResponseConstruction AnswersByItself.php:14', 'semitexa.directResponseConstruction AnswersByItself.php:19'];

        $modules = ['src/modules/Shop/src/Application', 'src/modules/semitexa-shop/src/Pipeline', 'src/modules/semitexa-core/src/Server'];
        // A project in a folder of a package's name, and one that stands inside a package.
        $elsewhere = ['semitexa-core/src/modules/Shop/Application', 'semitexa-core/src/projects/app/src/modules/Shop', 'semitexa-core/src/Http/app/src/modules/Shop', 'packages/auth/src/Pipeline/app/src/modules/Shop'];
        // verify:accept-test-change the five folders that were asked one by one, and three more
        foreach (['packages/shop/src/Application/Handler', ...$modules, ...$elsewhere] as $inside) {
            self::assertSame($built, $this->reported($inside), $inside);
        }
        self::assertSame(array_slice($built, 0, 1), $this->reported('packages/semitexa-core/src/Server'), 'the kernel makes its own');
        self::assertSame(array_slice($built, 0, 1), $this->reported('vendor/semitexa/core/src/Server'), 'also where Composer installed it');
        $workspace = ['packages/shop/src/Pipeline', 'packages/shop/src/Lifecycle/Phase', 'packages/semitexa-core/src/Http', 'src/modules/Shop/tests/Unit', 'packages/shop/tests/Unit'];
        $byThemselves = ['semitexa-core/src/Pipeline', 'modules/semitexa-shop/src/Pipeline', 'semitexa-shop/tests/Unit', 'vendor/semitexa/core/src/Http', 'vendor/semitexa/auth/src/Lifecycle'];
        foreach ([...$workspace, ...$byThemselves] as $outside) {
            self::assertSame([], $this->reported($outside), $outside);
        }
    }

    /** What the framework answers by itself with, file by file, and on Windows. */
    #[Test]
    public function the_files_of_the_framework_that_answer_by_themselves_are_known(): void
    {
        $tenancy = '/w/packages/semitexa-tenancy/src/Application/Service/';
        $known = ['C:\\w\\packages\\shop\\src\\Pipeline\\Guard.php', '/w/semitexa-core/src/Application.php', $tenancy . 'DefaultTenantErrorResponder.php', $tenancy . 'TenantRequiredGuard.php', '/w/vendor/semitexa/tenancy/src/Application/Service/TenantRequiredGuard.php'];
        $others = ['C:\\w\\packages\\shop\\src\\Handler\\Guard.php', '/w/semitexa-core/src/Application/Handler.php', $tenancy . 'Tenants.php', '/w/packages/shop/src/Application/Service/TenantRequiredGuard.php'];

        self::assertSame($known, array_values(array_filter([...$known, ...$others], LintResponsesCommand::standsOutsideTheHandlers(...))));
        self::assertTrue(LintResponsesCommand::isOfTheKernel('C:\\w\\semitexa-core\\src\\Server\\A.php'));
    }

    /** @return list<string> of the three classes, when they are in this directory of a project */
    private function reported(string $directory): array
    {
        $files = [];
        mkdir($this->project . '/' . $directory, 0o777, true);
        foreach (glob(__DIR__ . '/Fixtures/Response/*.php') ?: [] as $file) {
            copy($file, $files[] = $this->project . '/' . $directory . '/' . basename($file));
        }
        self::assertCount(3, $files);
        $reported = array_map(static fn ($error): string => $error->getIdentifier() . ' ' . basename($error->getFile()) . ':' . $error->getLine(), $this->gatherAnalyserErrors($files));
        sort($reported);

        return $reported;
    }
}
