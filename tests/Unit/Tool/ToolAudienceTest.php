<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Tool;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\ToolAudience;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolRegistry;
use Semitexa\Core\Tool\ToolResult;

final class ToolAudienceTest extends TestCase
{
    #[Test]
    public function a_tool_or_an_app_that_says_nothing_is_for_staff(): void
    {
        self::assertSame(ToolAudience::Staff, ToolAudience::of(AudienceFixtureStaffTool::class));
        self::assertSame(ToolAudience::Staff, ToolAudience::of(AudienceFixtureStaffApp::class));
        self::assertSame(ToolAudience::Staff, ToolAudience::of(\stdClass::class), 'a class with neither attribute');
        self::assertSame(ToolAudience::Staff, ToolAudience::of('No\\Such\\ClassAnywhere'));
    }

    #[Test]
    public function members_is_said_on_the_attribute_and_reaches_the_definition(): void
    {
        self::assertSame(ToolAudience::Members, ToolAudience::of(AudienceFixtureMemberTool::class));
        self::assertSame(ToolAudience::Members, ToolAudience::of(AudienceFixtureMemberApp::class));

        $tools = (new ToolRegistry())->fromClasses([AudienceFixtureStaffTool::class, AudienceFixtureMemberTool::class]);
        $byName = [];
        foreach ($tools as $tool) {
            $byName[$tool->name] = $tool->audience;
        }
        self::assertSame(['audience-member' => ToolAudience::Members, 'audience-staff' => ToolAudience::Staff], $byName);
    }

    /** CodeRabbit, core#323: loading a class whose parent is missing throws from class_exists() itself. */
    #[Test]
    public function a_class_that_cannot_be_loaded_is_for_staff(): void
    {
        $broken = __NAMESPACE__ . '\\AudienceFixtureBrokenChild';
        $loader = static function (string $class) use ($broken): void {
            if ($class === $broken) {
                eval('namespace ' . __NAMESPACE__ . '; final class AudienceFixtureBrokenChild extends AudienceFixtureMissingParent {}');
            }
        };
        spl_autoload_register($loader);
        try {
            self::assertSame(ToolAudience::Staff, ToolAudience::of($broken));
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    /** A class carrying two declarations is for members only when both say so. */
    #[Test]
    public function one_staff_declaration_keeps_the_class_with_the_staff(): void
    {
        self::assertSame(ToolAudience::Staff, ToolAudience::of(AudienceFixtureMixed::class));
    }

    #[Test]
    public function operator_only_and_members_cannot_both_be_said(): void
    {
        foreach ([
            static fn (): AsTool => new AsTool(name: 'x', operatorOnly: true, audience: ToolAudience::Members),
            static fn (): AsApp => new AsApp(name: 'x', title: 'X', entry: '/x', operatorOnly: true, audience: ToolAudience::Members),
        ] as $declare) {
            try {
                $declare();
                self::fail('operator-only and members were both accepted');
            } catch (\ValueError $e) {
                self::assertStringContainsString('operator only and for members', $e->getMessage());
            }
        }
    }
}

#[AsTool(name: 'audience-staff')]
final class AudienceFixtureStaffTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult { return ToolResult::text('ok'); }
}

#[AsTool(name: 'audience-member', audience: ToolAudience::Members)]
final class AudienceFixtureMemberTool implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult { return ToolResult::text('ok'); }
}

#[AsApp(name: 'AudienceStaffApp', title: 'Staff app', entry: '/staff')]
final class AudienceFixtureStaffApp
{
}

#[AsApp(name: 'AudienceMemberApp', title: 'Member app', entry: '/member', audience: ToolAudience::Members)]
final class AudienceFixtureMemberApp
{
}

#[AsTool(name: 'audience-mixed', audience: ToolAudience::Members)]
#[AsApp(name: 'AudienceMixed', title: 'Mixed', entry: '/mixed')]
final class AudienceFixtureMixed implements ToolInterface
{
    public function call(array $arguments, ToolCall $call): ToolResult { return ToolResult::text('ok'); }
}
