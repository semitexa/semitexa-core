<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Tool;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tests\Support\ThrowingLogger;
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

    /** tk-app-public-route-under-entry: an app that was off took a published page's images along. */
    #[Test]
    public function a_class_that_says_it_is_of_no_app_is_not_given_one_by_its_route(): void
    {
        $catalog = $this->catalog([CatalogPublicImagePayload::class]);

        self::assertSame('notes', $catalog->appOf(CatalogShellPayload::class, '/os/app/notes/media/1'));
        self::assertNull($catalog->appOf(CatalogPublicImagePayload::class, '/os/app/notes/media/1'));
        self::assertNull($catalog->appOf(CatalogPublicImagePayload::class));
        self::assertSame([], $catalog->problems());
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

    /** Review, core#337: on entry paths of one length a listed app did not displace a twin's. */
    #[Test]
    public function a_twins_entry_is_not_masked_by_a_listed_app_of_the_same_length(): void
    {
        $catalog = new AppCatalog(classes: [CatalogSharedNotesApp::class, CatalogSharedSettingsApp::class, CatalogSettingsTwinApp::class]);

        try {
            $catalog->appAt('/shared/save');
            self::fail('/shared/save was given to shared-notes');
        } catch (UnknownAppException $e) {
            self::assertSame("The app name 'settings' is taken by " . CatalogSettingsTwinApp::class . ' and ' . CatalogSharedSettingsApp::class . '; one name, one app, so none of them opens.', $e->getMessage());
        }
    }

    /**
     * Review, core#337: an app whose attribute cannot be built keeps its routes refused and its
     * name, so a readable app of that name does not take its rows.
     */
    #[Test]
    public function an_unreadable_app_keeps_its_routes_and_its_name(): void
    {
        $catalog = new AppCatalog(classes: [CatalogUnreadableApp::class, CatalogUnreadableNameApp::class, CatalogNotesApp::class]);

        self::assertSame(['notes'], array_keys($catalog->apps()));
        foreach ([[CatalogShellPayload::class, '/os/app/unreadable/list'], [CatalogUnreadableNameApp::class, null]] as [$class, $path]) {
            try {
                $catalog->appOf($class, $path);
                self::fail($class . ' at ' . $path . ' was given an app');
            } catch (UnknownAppException $e) {
                self::assertStringStartsWith($class === CatalogShellPayload::class ? CatalogUnreadableApp::class . ' is an app that cannot be read: ' : "The app name 'unreadable' is taken by " . CatalogUnreadableApp::class . ' and ' . CatalogUnreadableNameApp::class . ';', $e->getMessage());
            }
        }
    }

    /** Review, core#337: a root entry owns `/` alone, a numeric name stays a string, a malformed part is a problem. */
    #[Test]
    public function a_root_entry_a_numeric_name_and_a_malformed_part(): void
    {
        $catalog = new AppCatalog(classes: [CatalogRootApp::class, CatalogNumericApp::class, CatalogNotesApp::class, CatalogMalformedPartPayload::class]);

        self::assertSame(
            ['home', 'home', null, 'notes', '123', '123'],
            [
                $catalog->appAt('/'),
                $catalog->appOf(CatalogShellPayload::class, '/'),
                $catalog->appAt('/os/shell'),
                $catalog->appAt('/os/app/notes/1'),
                $catalog->appOf(CatalogNumericApp::class),
                $catalog->appAt('/numbers/7'),
            ],
        );
        self::assertSame([CatalogMalformedPartPayload::class], array_keys($catalog->problems()));
        self::assertStringStartsWith(CatalogMalformedPartPayload::class . ' has a #[PartOfApp] that cannot be read: ', $catalog->problems()[CatalogMalformedPartPayload::class]);
    }

    /** Review, core#337: a repeated #[AsApp] cannot be built, and each one's entry and name stay refused. */
    #[Test]
    public function every_attribute_of_a_repeated_app_keeps_its_routes_and_its_name(): void
    {
        $catalog = new AppCatalog(classes: [CatalogTwiceApp::class, CatalogSecondNameApp::class, CatalogNotesApp::class]);

        self::assertSame(['notes'], array_keys($catalog->apps()));
        self::assertSame(
            "The app name 'second' is taken by " . CatalogSecondNameApp::class . ' and ' . CatalogTwiceApp::class . '; one name, one app, so none of them opens.',
            $catalog->problems()[CatalogSecondNameApp::class],
        );
        foreach (['/twice/first/1', '/twice/second/1'] as $path) {
            self::assertStringStartsWith(CatalogTwiceApp::class . ' is an app that cannot be read: ', $this->refusalAt($catalog, $path));
        }
    }

    /** Review, core#337: neither arguments PHP cannot evaluate nor a failing log stop the other apps. */
    #[Test]
    public function one_unreadable_app_and_a_failing_log_leave_the_catalog_standing(): void
    {
        [$names, $problems] = ThrowingLogger::during(static function (): array {
            $catalog = new AppCatalog(classes: [CatalogMissingConstantApp::class, CatalogUnreadableApp::class, CatalogSettingsApp::class, CatalogSettingsTwinApp::class, CatalogNotesApp::class]);

            return [array_keys($catalog->apps()), array_keys($catalog->problems())];
        });

        self::assertSame(['notes'], $names);
        self::assertSame([CatalogMissingConstantApp::class, CatalogSettingsApp::class, CatalogSettingsTwinApp::class, CatalogUnreadableApp::class], $problems);
    }

    /** Review, core#337: one argument PHP cannot evaluate does not lose the name and the entry beside it. */
    #[Test]
    public function an_app_with_one_unreadable_argument_keeps_its_literal_ones(): void
    {
        $catalog = new AppCatalog(classes: [CatalogMissingConstantApp::class, CatalogMissingNameApp::class, CatalogMissingTitleApp::class, CatalogNotesApp::class]);

        self::assertSame(['notes'], array_keys($catalog->apps()));
        self::assertNull($catalog->find('missing'));
        self::assertSame(
            "The app name 'missing' is taken by " . CatalogMissingConstantApp::class . ' and ' . CatalogMissingNameApp::class . '; one name, one app, so none of them opens.',
            $catalog->problems()[CatalogMissingNameApp::class],
        );
        // Positional arguments too.
        self::assertStringStartsWith(CatalogMissingTitleApp::class . ' is an app that cannot be read: ', $this->refusalAt($catalog, '/missing-title/1'));
    }

    /** Review, core#337: a numeric entry stays a string, and a part names its app in any letter case, as PHP does. */
    #[Test]
    public function a_numeric_entry_and_a_part_in_another_letter_case(): void
    {
        $catalog = new AppCatalog(classes: [CatalogNumericEntryApp::class, CatalogNotesApp::class, CatalogOtherCasePayload::class]);

        self::assertSame(
            ['numeric-entry', 'numeric-entry', 'notes', []],
            [$catalog->appAt('123'), $catalog->appAt('123/4'), $catalog->appOf(CatalogOtherCasePayload::class), $catalog->problems()],
        );
    }

    /** Review, core#337: an app asked for in another letter case is that app, not one the catalog does not list. */
    #[Test]
    public function an_app_is_found_by_its_class_in_any_letter_case(): void
    {
        $catalog = $this->catalog();
        $spelled = '\\' . strtoupper(CatalogNotesApp::class);
        self::assertTrue(class_exists($spelled, false));

        $before = $catalog->problems();

        self::assertSame(['notes', 'notes', $before], [$catalog->appOf($spelled), $catalog->appOf(CatalogNotesApp::class), $catalog->problems()]);
    }

    /**
     * Review, core#337: a part that names a class which cannot load is refused like any unknown
     * app, and hides no other problem; loading it threw an Error past the refusal.
     */
    #[Test]
    public function a_part_that_names_a_class_which_cannot_load_is_refused(): void
    {
        $asked = [];
        $loader = static function (string $class) use (&$asked): void {
            if ($class === 'Semitexa\\Core\\Tests\\Unit\\Tool\\CatalogUnloadableApp') {
                $asked[] = $class;
                throw new \Error('Class "Missing\\Base" not found');
            }
        };
        spl_autoload_register($loader, prepend: true);
        try {
            $catalog = $this->catalog([CatalogUnloadablePartPayload::class]);
            $why = CatalogUnloadablePartPayload::class . ' says it is part of Semitexa\\Core\\Tests\\Unit\\Tool\\CatalogUnloadableApp, which is no app the catalog lists (#[AsApp]).';
            $refused = null;
            try {
                $catalog->appOf(CatalogUnloadablePartPayload::class);
            } catch (UnknownAppException $e) {
                $refused = $e->getMessage();
            }

            self::assertSame([$why, $why, []], [$refused, $catalog->problems()[CatalogUnloadablePartPayload::class] ?? null, $asked]);
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    /** Review, core#337: which of two apps on one path a route belongs to is not guessed. */
    #[Test]
    public function a_path_two_apps_share_gives_a_route_to_neither(): void
    {
        $catalog = new AppCatalog(classes: [CatalogSharedNotesApp::class, CatalogSharedSettingsApp::class, CatalogNotesApp::class]);
        $why = "The entry path '/shared' is shared by " . CatalogSharedNotesApp::class . ' and ' . CatalogSharedSettingsApp::class . '; a route there belongs to neither unless its class has a #[PartOfApp].';

        self::assertSame([CatalogSharedNotesApp::class => $why, CatalogSharedSettingsApp::class => $why], $catalog->sharedEntries());
        self::assertSame(['notes', 'settings', 'shared-notes'], array_keys($catalog->apps()));
        self::assertSame([CatalogSharedNotesApp::class => $why, CatalogSharedSettingsApp::class => $why], $catalog->problems());
        self::assertSame($why, $this->refusalAt($catalog, '/shared/1'));
        // Who says so itself still belongs to its app, on that path too.
        self::assertSame(
            ['settings', 'notes'],
            [$catalog->appOf(CatalogSharedSettingsApp::class, '/shared'), $catalog->appOf(CatalogNotesSavePayload::class, '/shared/save')],
        );
    }

    /** Review, core#337: what a caller does to an app it was given stays with the caller. */
    #[Test]
    public function a_callers_edit_does_not_reach_the_catalog(): void
    {
        $catalog = $this->catalog();
        $catalog->apps()['notes']['app']->entry = '/elsewhere';
        $found = $catalog->find('notes');
        self::assertNotNull($found);
        $found->name = 'taken';

        self::assertSame(
            ['notes', '/os/app/notes', 'notes', null],
            [$catalog->find('notes')?->name, $catalog->find('notes')?->entry, $catalog->appAt('/os/app/notes/1'), $catalog->appAt('/elsewhere')],
        );
    }

    private function refusalAt(AppCatalog $catalog, string $path): string
    {
        try {
            $app = $catalog->appOf(CatalogShellPayload::class, $path);
        } catch (UnknownAppException $e) {
            return $e->getMessage();
        }
        self::fail($path . ' was given ' . ($app ?? 'no app'));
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

#[PartOfApp(null)]
final class CatalogPublicImagePayload
{
}

final class CatalogShellPayload
{
}

#[PartOfApp(CatalogShellPayload::class)]
final class CatalogStrayPayload
{
}

#[AsApp(name: 'shared-notes', title: 'Shared notes', entry: '/shared')]
final class CatalogSharedNotesApp
{
}

#[AsApp(name: 'settings', title: 'Settings', entry: '/shared')]
final class CatalogSharedSettingsApp
{
}

#[AsApp(name: 'unreadable', title: 'A readable app of the unreadable one\'s name', entry: '/os/app/other')]
final class CatalogUnreadableNameApp
{
}

#[AsApp(name: 'home', title: 'Home', entry: '/')]
final class CatalogRootApp
{
}

#[AsApp(name: '123', title: 'Numbers', entry: '/numbers')]
final class CatalogNumericApp
{
}

/** @phpstan-ignore-next-line a malformed attribute on purpose: it names no app */
#[PartOfApp(application: CatalogNotesApp::class)]
final class CatalogMalformedPartPayload
{
}

#[AsApp(name: 'first', title: 'First', entry: '/twice/first')]
/** @phpstan-ignore-next-line repeated on purpose: PHP refuses to build either */
#[AsApp(name: 'second', title: 'Second', entry: '/twice/second')]
final class CatalogTwiceApp
{
}

#[AsApp(name: 'second', title: 'A readable app of a repeated one\'s name', entry: '/os/app/second')]
final class CatalogSecondNameApp
{
}

/** @phpstan-ignore-next-line a constant of a missing class on purpose: PHP cannot evaluate it */
#[AsApp(name: 'missing', title: 'Missing', entry: MissingEntry::PATH)]
final class CatalogMissingConstantApp
{
}

#[AsApp(name: 'missing', title: 'A readable app of the missing one\'s name', entry: '/os/app/missing')]
final class CatalogMissingNameApp
{
}

/** @phpstan-ignore-next-line a constant of a missing class on purpose: PHP cannot evaluate it */
#[AsApp('missing-title', MissingEntry::TITLE, '/missing-title')]
final class CatalogMissingTitleApp
{
}

#[AsApp(name: 'numeric-entry', title: 'Numeric entry', entry: '123')]
final class CatalogNumericEntryApp
{
}

/** @phpstan-ignore-next-line a class that is not there on purpose */
#[PartOfApp(CatalogUnloadableApp::class)]
final class CatalogUnloadablePartPayload
{
}

/** @phpstan-ignore-next-line another letter case on purpose: PHP takes it for the same class */
#[PartOfApp(catalogNOTESapp::class)]
final class CatalogOtherCasePayload
{
}
