<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Tool;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Core\Tool\AppWindow;
use Semitexa\Core\Tool\AsApp;

/** tk-app-declares-its-windows: how a window behaves is said on its app, one window at a time. */
final class AppWindowTest extends TestCase
{
    #[Test]
    public function each_window_of_an_app_behaves_as_its_own_attribute_says(): void
    {
        $catalog = new AppCatalog(classes: [WindowOrdersApp::class]);

        self::assertEquals(new AppWindow('record', askUnsaved: false), $catalog->window('orders', 'record'));
        self::assertEquals(new AppWindow('quick-add', buttons: ['save']), $catalog->window('orders', 'quick-add'));
        self::assertSame([], $catalog->problems());
    }

    /** What an app that says nothing gets, and what stands for a window of a name nobody declared. */
    #[Test]
    public function a_window_nobody_declared_asks_and_has_every_button(): void
    {
        $catalog = new AppCatalog(classes: [WindowOrdersApp::class, WindowPlainApp::class]);

        foreach ([['plain', ''], ['plain', 'record'], ['orders', ''], ['orders', 'made-up'], ['no-such-app', '']] as [$app, $name]) {
            $window = $catalog->window($app, $name);
            self::assertTrue($window->askUnsaved, "{$app} / {$name}");
            self::assertSame(['save', 'reset', 'cancel'], $window->buttons, "{$app} / {$name}");
        }
    }

    /** Which buttons there are is the app's to say; the order is the same in every window. */
    #[Test]
    public function the_buttons_stand_in_one_order_and_once_however_they_are_named(): void
    {
        self::assertSame(['save', 'cancel'], (new AppWindow(buttons: ['cancel', 'save', 'cancel']))->buttons);
        /** @phpstan-ignore-next-line keys on purpose: PHP takes them */
        self::assertSame(['reset'], (new AppWindow(buttons: ['first' => 'reset']))->buttons);
    }

    /** The main window is the app's: a window without an attribute of its own is like it. */
    #[Test]
    public function a_name_nobody_declared_behaves_as_the_main_window(): void
    {
        $catalog = new AppCatalog(classes: [WindowQuietApp::class]);

        self::assertFalse($catalog->window('quiet')->askUnsaved);
        self::assertEquals($catalog->window('quiet'), $catalog->window('quiet', 'record'));
        // One that has its own does not take a word from the main one.
        self::assertEquals(new AppWindow('loud', buttons: []), $catalog->window('quiet', 'loud'));
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('mistakes')]
    public function a_window_declared_wrong_is_named_and_its_app_still_opens(string $class, string $app, string $why, AppWindow $record): void
    {
        $catalog = new AppCatalog(classes: [WindowPlainApp::class, $class]);

        self::assertSame([$class => $class . $why], $catalog->problems());
        self::assertSame([$class => $class . $why], $catalog->problems(), 'asked twice, said the same');
        self::assertSame($app, $catalog->find($app)?->name);
        self::assertSame($app, $catalog->appOf($class));
        self::assertEquals($record, $catalog->window($app, 'record'));
    }

    /** @return iterable<string, array{class-string, string, string, AppWindow}> the class, its app, what is said, its window "record" */
    public static function mistakes(): iterable
    {
        yield 'a name twice' => [WindowTwiceApp::class, 'twice', " declares its window 'record' twice; the first one holds.", new AppWindow('record', buttons: ['save'])];
        yield 'the main window twice' => [WindowTwoMainApp::class, 'two-main', ' declares its main window twice; the first one holds.', new AppWindow(askUnsaved: false)];
        yield 'an unknown button' => [WindowButtonApp::class, 'button', ' has an #[AppWindow] that cannot be read: a window has no button "delete", "print", only save, reset, cancel.', new AppWindow('record', askUnsaved: false)];
        yield 'a name that is no word' => [WindowNameApp::class, 'name', ' has an #[AppWindow] that cannot be read: "Quick add" is no name of a window: lowercase letters, digits and dashes, a letter first.', new AppWindow()];
    }

    #[Test]
    public function a_window_on_a_class_that_is_no_app_is_named_beside_the_mistakes_of_the_others(): void
    {
        $catalog = new AppCatalog(classes: [WindowOfNothing::class, WindowTwiceApp::class, WindowOrdersApp::class]);

        self::assertSame([
            WindowOfNothing::class => WindowOfNothing::class . ' has an #[AppWindow] and is no app: it belongs beside an #[AsApp].',
            WindowTwiceApp::class => WindowTwiceApp::class . " declares its window 'record' twice; the first one holds.",
        ], $catalog->problems());
        self::assertSame(['orders', 'twice'], array_keys($catalog->apps()));
    }

    /** An app that cannot be read has that to fix first; its windows are nobody's. */
    #[Test]
    public function an_app_that_cannot_be_read_is_named_for_that_and_not_for_its_window(): void
    {
        $catalog = new AppCatalog(classes: [WindowUnreadableApp::class]);

        self::assertSame(
            [WindowUnreadableApp::class => WindowUnreadableApp::class . ' is an app that cannot be read: AsApp needs a name, a title and an entry route.'],
            $catalog->problems(),
        );
        self::assertTrue($catalog->window('unreadable', 'record')->askUnsaved);
    }
}

#[AsApp(name: 'orders', title: 'Orders', entry: '/os/app/orders')]
#[AppWindow('record', askUnsaved: false)]
#[AppWindow('quick-add', buttons: ['save'])]
final class WindowOrdersApp
{
}

#[AsApp(name: 'plain', title: 'Plain', entry: '/os/app/plain')]
final class WindowPlainApp
{
}

#[AsApp(name: 'quiet', title: 'Quiet', entry: '/os/app/quiet')]
#[AppWindow(askUnsaved: false, buttons: ['save', 'cancel'])]
#[AppWindow('loud', buttons: [])]
final class WindowQuietApp
{
}

#[AsApp(name: 'twice', title: 'Twice', entry: '/os/app/twice')]
#[AppWindow('record', buttons: ['save'])]
#[AppWindow('record', askUnsaved: false)]
final class WindowTwiceApp
{
}

#[AsApp(name: 'two-main', title: 'Two main windows', entry: '/os/app/two-main')]
#[AppWindow(askUnsaved: false)]
#[AppWindow]
final class WindowTwoMainApp
{
}

#[AsApp(name: 'button', title: 'A button', entry: '/os/app/button')]
#[AppWindow(buttons: ['save', 'delete', 'print'])]
#[AppWindow('record', askUnsaved: false)]
final class WindowButtonApp
{
}

#[AsApp(name: 'name', title: 'A name', entry: '/os/app/name')]
#[AppWindow('Quick add', askUnsaved: false)]
final class WindowNameApp
{
}

#[AppWindow('record')]
final class WindowOfNothing
{
}

#[AsApp(name: 'unreadable', title: '', entry: '/os/app/unreadable')]
#[AppWindow('record', askUnsaved: false)]
#[AppWindow('record')]
final class WindowUnreadableApp
{
}
