<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

use Attribute;

/**
 * How a window of an app behaves, said on the app's class beside its #[AsApp] and nowhere else:
 *
 *     #[AsApp(name: 'Orders', title: 'Orders', entry: '/os/app/orders')]
 *     #[AppWindow('record', askUnsaved: false)]
 *     #[AppWindow('quick', buttons: ['save'])]
 *     final class OrdersApp {}
 *
 * Without a name it is the app's main window, with one it is another window of the app. The endpoint
 * and the page in it know nothing of windows, so two windows over one endpoint may behave differently.
 * An app with no #[AppWindow] has windows that ask about unsaved changes and have every button; a name
 * without one of its own is as the main window ({@see AppCatalog::window()}).
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class AppWindow
{
    /** What may stand at the bottom of a window that holds a form. */
    public const array BUTTONS = ['save', 'reset', 'cancel'];

    /** @var list<string> those of {@see BUTTONS} that stand at the bottom when the window holds a form, in that order */
    public array $buttons;

    /** @param list<string> $buttons which of {@see BUTTONS} the window has; how they are ordered here changes nothing */
    public function __construct(
        /** Lowercase letters, digits and dashes; empty for the main window. */
        public string $name = '',
        /** Ask before the window closes over changes nobody saved. */
        public bool $askUnsaved = true,
        array $buttons = self::BUTTONS,
    ) {
        if ($name !== '' && preg_match('/^[a-z][a-z0-9-]*\z/', $name) !== 1) {
            throw new \ValueError(sprintf('"%s" is no name of a window: lowercase letters, digits and dashes, a letter first.', $name));
        }
        $unknown = array_diff($buttons, self::BUTTONS);
        if ($unknown !== []) {
            throw new \ValueError(sprintf('a window has no button "%s", only %s.', implode('", "', $unknown), implode(', ', self::BUTTONS)));
        }
        $this->buttons = array_values(array_intersect(self::BUTTONS, $buttons));
    }
}
