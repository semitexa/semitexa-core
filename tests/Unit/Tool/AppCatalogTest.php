<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Tool;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Core\Tool\UnknownAppException;

/** tk-app-access-core-contract: which app a class or a route belongs to, and a mistake kept to its app. */
final class AppCatalogTest extends TestCase
{
    /** @param list<class-string> $extra */
    private function catalog(array $extra = []): AppCatalog
    {
        return new AppCatalog(classes: [CatalogNotesApp::class, CatalogNotesArchiveApp::class, CatalogLockedApp::class, CatalogNotesSavePayload::class, ...$extra]);
    }

    #[Test]
    public function apps_are_listed_by_name_the_not_allowed_ones_too(): void
    {
        $apps = $this->catalog()->apps();

        self::assertSame(['locked', 'notes', 'notes-archive'], array_keys($apps));
        self::assertSame(CatalogNotesApp::class, $apps['notes']['class']);
        self::assertFalse($apps['locked']['app']->resolvedAllowed);
        self::assertSame([], $this->catalog()->problems());
    }

    #[Test]
    public function two_apps_of_one_name_are_both_refused_and_neither_is_listed(): void
    {
        $catalog = new AppCatalog(classes: [CatalogSettingsApp::class, CatalogSettingsTwinApp::class, CatalogSettingsPartPayload::class, CatalogNotesApp::class]);
        $why = "The app name 'settings' is taken by " . CatalogSettingsApp::class . ' and ' . CatalogSettingsTwinApp::class . '; one name, one app, so none of them opens.';

        self::assertSame(['notes'], array_keys($catalog->apps()));
        self::assertNull($catalog->find('settings'));
        self::assertSame([
            CatalogSettingsApp::class => $why,
            CatalogSettingsPartPayload::class => CatalogSettingsPartPayload::class . ' says it is part of ' . CatalogSettingsApp::class . ', which is no app the catalog lists (#[AsApp]).',
            CatalogSettingsTwinApp::class => $why,
        ], $catalog->problems());
        foreach ([CatalogSettingsApp::class, CatalogSettingsTwinApp::class, CatalogSettingsPartPayload::class] as $class) {
            try {
                $catalog->appOf($class, '/os/app/notes');
                self::fail($class . ' was given an app');
            } catch (UnknownAppException $e) {
                self::assertSame($catalog->problems()[$class], $e->getMessage());
            }
        }
    }

    /** Review, Fable: a route under a twin's entry path with no #[PartOfApp] passed as no app's. */
    #[Test]
    public function a_route_under_a_twins_entry_path_is_refused_too(): void
    {
        $catalog = new AppCatalog(classes: [CatalogSettingsApp::class, CatalogSettingsTwinApp::class, CatalogNotesApp::class]);
        $why = "The app name 'settings' is taken by " . CatalogSettingsApp::class . ' and ' . CatalogSettingsTwinApp::class . '; one name, one app, so none of them opens.';

        foreach (['/os/app/settings', '/os/app/settings/save', '/os/app/twin/run'] as $path) {
            try {
                $catalog->appOf(CatalogShellPayload::class, $path);
                self::fail($path . ' was left unmanaged');
            } catch (UnknownAppException $e) {
                self::assertSame($why, $e->getMessage(), $path);
            }
        }
        self::assertSame(['notes', null], [$catalog->appOf(CatalogShellPayload::class, '/os/app/notes/1'), $catalog->appAt('/os/app/settingsx')]);
    }

    #[Test]
    public function an_app_that_cannot_be_read_is_refused_not_dropped(): void
    {
        $catalog = $this->catalog([CatalogUnreadableApp::class]);

        self::assertSame(['locked', 'notes', 'notes-archive'], array_keys($catalog->apps()));
        self::assertSame([CatalogUnreadableApp::class], array_keys($catalog->problems()));
        $this->expectException(UnknownAppException::class);
        $catalog->appOf(CatalogUnreadableApp::class, '/os/app/notes');
    }

    #[Test]
    public function a_class_belongs_to_the_app_it_is_or_names_the_attribute_before_the_path(): void
    {
        $catalog = $this->catalog();

        self::assertSame(
            ['notes', 'notes', null],
            [
                $catalog->appOf(CatalogNotesApp::class),
                $catalog->appOf(CatalogNotesSavePayload::class, '/os/app/notes/archive/save'),
                $catalog->appOf(CatalogShellPayload::class),
            ],
        );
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
    public function a_part_that_names_no_app_is_refused_and_listed(): void
    {
        $catalog = $this->catalog([CatalogStrayPayload::class]);
        $why = CatalogStrayPayload::class . ' says it is part of ' . CatalogShellPayload::class . ', which is no app the catalog lists (#[AsApp]).';

        self::assertSame([CatalogStrayPayload::class => $why], $catalog->problems());
        $this->expectException(UnknownAppException::class);
        $this->expectExceptionMessage($why);
        $catalog->appOf(CatalogStrayPayload::class, '/os/app/notes');
    }
}

#[AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes')]
final class CatalogNotesApp
{
}

#[AsApp(name: 'settings', title: 'Settings', entry: '/os/app/settings')]
final class CatalogSettingsApp
{
}

#[AsApp(name: 'settings', title: 'Settings twin', entry: '/os/app/twin', operatorOnly: true)]
final class CatalogSettingsTwinApp
{
}

#[PartOfApp(CatalogSettingsApp::class)]
final class CatalogSettingsPartPayload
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

#[AsApp(name: 'unreadable', title: '', entry: '/os/app/unreadable')]
final class CatalogUnreadableApp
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
