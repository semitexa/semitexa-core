<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Tool;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\PartOfApp;

/** tk-app-access-core-contract: which app a class or a route belongs to. */
final class AppCatalogTest extends TestCase
{
    private function catalog(): AppCatalog
    {
        $catalog = new AppCatalog();
        $apps = new \ReflectionProperty(AppCatalog::class, 'apps');
        $apps->setValue($catalog, AppCatalog::fromClasses([CatalogNotesApp::class, CatalogNotesArchiveApp::class, CatalogLockedApp::class]));

        return $catalog;
    }

    #[Test]
    public function apps_are_listed_by_name_the_not_allowed_ones_too(): void
    {
        $apps = $this->catalog()->apps();

        self::assertSame(['locked', 'notes', 'notes-archive'], array_keys($apps));
        self::assertSame(CatalogNotesApp::class, $apps['notes']['class']);
        self::assertFalse($apps['locked']['app']->resolvedAllowed);
    }

    #[Test]
    public function a_second_app_of_one_name_is_left_out(): void
    {
        $apps = AppCatalog::fromClasses([CatalogNotesTwinApp::class, CatalogNotesApp::class]);

        self::assertSame(['notes' => CatalogNotesApp::class], array_map(static fn (array $entry): string => $entry['class'], $apps));
    }

    #[Test]
    public function a_class_belongs_to_the_app_it_is_or_names(): void
    {
        $catalog = $this->catalog();

        self::assertSame('notes', $catalog->appOf(CatalogNotesApp::class));
        self::assertSame('notes', $catalog->appOf(CatalogNotesSavePayload::class, '/os/notes/save'));
        self::assertNull($catalog->appOf(CatalogShellPayload::class));
    }

    #[Test]
    public function a_route_belongs_to_the_app_whose_entry_path_it_is_under_the_longest_first(): void
    {
        $catalog = $this->catalog();

        self::assertSame(
            ['notes', 'notes', 'notes-archive', 'notes-archive', null, null],
            [
                $catalog->appOf(CatalogShellPayload::class, '/os/app/notes'),
                $catalog->appOf(CatalogShellPayload::class, '/os/app/notes/page/1'),
                $catalog->appOf(CatalogShellPayload::class, '/os/app/notes/archive'),
                $catalog->appOf(CatalogShellPayload::class, '/os/app/notes/archive/2025'),
                $catalog->appOf(CatalogShellPayload::class, '/os/app/notesx'),
                $catalog->appOf(CatalogShellPayload::class, '/os/shell'),
            ],
        );
    }

    #[Test]
    public function a_part_that_names_no_app_is_a_mistake_said_aloud(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage(CatalogStrayPayload::class . ' says it is part of ' . CatalogShellPayload::class . ', which is no app (#[AsApp]).');

        $this->catalog()->appOf(CatalogStrayPayload::class);
    }
}

#[AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes')]
final class CatalogNotesApp
{
}

#[AsApp(name: 'notes', title: 'Notes twin', entry: '/os/app/twin')]
final class CatalogNotesTwinApp
{
}

#[AsApp(name: 'notes-archive', title: 'Archive', entry: '/os/app/notes/archive?tab=all')]
final class CatalogNotesArchiveApp
{
}

#[AsApp(name: 'locked', title: 'Locked', entry: '/os/app/locked', allowed: false)]
final class CatalogLockedApp
{
}

#[PartOfApp(CatalogNotesApp::class)]
final class CatalogNotesSavePayload
{
}

final class CatalogShellPayload
{
}

#[PartOfApp(CatalogShellPayload::class)]
final class CatalogStrayPayload
{
}
