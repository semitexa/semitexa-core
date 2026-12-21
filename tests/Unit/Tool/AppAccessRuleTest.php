<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Tool;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AppAccessDecision;
use Semitexa\Core\Tool\AppAccessInterface;
use Semitexa\Core\Tool\AppAccessRule;
use Semitexa\Core\Tool\AppAccessSubject;
use Semitexa\Core\Tool\AppSiteState;
use Semitexa\Core\Tool\AsApp;

// verify:accept-test-change Fable review of the unpushed first commit: the two-assertion checks of a missing and an unreadable store became one assertSame over every case, decideForSite and a grants-only failure included
/** tk-app-access-core-contract: every step of the one rule, in its order. */
final class AppAccessRuleTest extends TestCase
{
    /** @return iterable<string, array{AsApp, AppAccessSubject, ?string, ?AppSiteState, list<string>, AppAccessDecision}> */
    public static function steps(): iterable
    {
        $app = new AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes');
        $essential = new AsApp(name: 'settings', title: 'S', entry: '/s', essential: true);
        $terminal = new AsApp(name: 'terminal', title: 'T', entry: '/t', operatorOnly: true);
        $member = AppAccessSubject::account('u-1');
        $admin = AppAccessSubject::adminOf('u-2', 'site-a');
        $owner = AppAccessSubject::owner('u-0');

        yield '1 not allowed: not even the owner' => [new AsApp(name: 'notes', title: 'Notes', entry: '/n', allowed: false), $owner, 'site-a', AppSiteState::On, [], AppAccessDecision::Refused];
        yield '2 operator only: the owner' => [$terminal, $owner, 'site-a', null, [], AppAccessDecision::Granted];
        yield '2 operator only: not an admin, whatever the site says' => [$terminal, $admin, 'site-a', AppSiteState::On, [], AppAccessDecision::Refused];
        yield '2 operator only: not a grantee' => [$terminal, $member, 'site-a', AppSiteState::Restricted, ['terminal'], AppAccessDecision::Refused];
        yield '3 owner: an app the site turned off' => [$app, $owner, 'site-a', AppSiteState::Off, [], AppAccessDecision::Granted];
        yield '3 owner: before essential' => [$essential, $owner, 'site-a', null, [], AppAccessDecision::Granted];
        yield '3 owner: with no site known' => [$app, $owner, null, null, [], AppAccessDecision::Granted];
        yield '4 essential: the site\'s off is not read' => [$essential, $member, 'site-a', AppSiteState::Off, [], AppAccessDecision::Unmanaged];
        yield '4 essential: nor its restriction' => [$essential, $member, 'site-a', AppSiteState::Restricted, [], AppAccessDecision::Unmanaged];
        yield '5 no site known: refused, whatever the single site says' => [$app, $member, null, AppSiteState::On, [], AppAccessDecision::Refused];
        yield '5 no site known: not an admin of some site either' => [$app, $admin, null, AppSiteState::Restricted, [], AppAccessDecision::Refused];
        yield '6 the site says nothing' => [$app, $member, 'site-a', null, [], AppAccessDecision::Unmanaged];
        yield '6 an install without tenancy is the site \'\'' => [$app, $member, '', AppSiteState::Off, [], AppAccessDecision::Refused];
        yield '6 off: not a grantee' => [$app, $member, 'site-a', AppSiteState::Off, ['notes'], AppAccessDecision::Refused];
        yield '6 off: not the site\'s admin' => [$app, $admin, 'site-a', AppSiteState::Off, [], AppAccessDecision::Refused];
        yield '6 off: not a guest' => [$app, AppAccessSubject::guest(), 'site-a', AppSiteState::Off, [], AppAccessDecision::Refused];
        yield '6 on: anyone of the site' => [$app, $member, 'site-a', AppSiteState::On, [], AppAccessDecision::Granted];
        yield '6 on: a guest too, the ceilings are the caller\'s' => [$app, AppAccessSubject::guest(), 'site-a', AppSiteState::On, [], AppAccessDecision::Granted];
        yield '7 restricted: the site\'s admin' => [$app, $admin, 'site-a', AppSiteState::Restricted, [], AppAccessDecision::Granted];
        yield '7 restricted: another site\'s admin is an account here' => [$app, AppAccessSubject::adminOf('u-2', 'site-b'), 'site-a', AppSiteState::Restricted, [], AppAccessDecision::Refused];
        yield '7 restricted: the site\'s credential' => [$app, AppAccessSubject::siteCredential('site-a'), 'site-a', AppSiteState::Restricted, [], AppAccessDecision::Granted];
        yield '7 restricted: another site\'s credential' => [$app, AppAccessSubject::siteCredential('site-b'), 'site-a', AppSiteState::Restricted, [], AppAccessDecision::Refused];
        yield '7 restricted: a grantee' => [$app, $member, 'site-a', AppSiteState::Restricted, ['notes'], AppAccessDecision::Granted];
        yield '7 restricted: no grant' => [$app, $member, 'site-a', AppSiteState::Restricted, ['calendar'], AppAccessDecision::Refused];
        yield '7 restricted: a guest, whatever is granted' => [$app, AppAccessSubject::guest(), 'site-a', AppSiteState::Restricted, ['notes'], AppAccessDecision::Refused];
    }

    /** @param list<string> $grantedApps */
    #[Test]
    #[DataProvider('steps')]
    public function each_step_answers_in_order(AsApp $app, AppAccessSubject $subject, ?string $tenantId, ?AppSiteState $state, array $grantedApps, AppAccessDecision $expected): void
    {
        $access = new RecordingAppAccess([$app->name => $state], [$subject->accountId => $grantedApps]);

        self::assertSame($expected, (new AppAccessRule($access))->decide($app, $subject, $tenantId));
    }

    /** @return iterable<string, array{AsApp, ?string, ?AppSiteState, AppAccessDecision}> */
    public static function siteSteps(): iterable
    {
        $app = new AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes');

        yield 'not allowed' => [new AsApp(name: 'notes', title: 'Notes', entry: '/n', allowed: false), 'site-a', AppSiteState::On, AppAccessDecision::Refused];
        yield 'operator only is never a site\'s' => [new AsApp(name: 'notes', title: 'T', entry: '/t', operatorOnly: true), 'site-a', AppSiteState::On, AppAccessDecision::Refused];
        yield 'essential' => [new AsApp(name: 'notes', title: 'S', entry: '/s', essential: true), 'site-a', AppSiteState::Off, AppAccessDecision::Unmanaged];
        yield 'no site known' => [$app, null, AppSiteState::On, AppAccessDecision::Refused];
        yield 'nothing said' => [$app, 'site-a', null, AppAccessDecision::Unmanaged];
        yield 'off' => [$app, 'site-a', AppSiteState::Off, AppAccessDecision::Refused];
        yield 'on' => [$app, 'site-a', AppSiteState::On, AppAccessDecision::Granted];
        yield 'restricted is there' => [$app, 'site-a', AppSiteState::Restricted, AppAccessDecision::Granted];
    }

    #[Test]
    #[DataProvider('siteSteps')]
    public function a_site_says_whether_the_app_is_there_for_nobody_in_particular(AsApp $app, ?string $tenantId, ?AppSiteState $state, AppAccessDecision $expected): void
    {
        self::assertSame($expected, (new AppAccessRule(new RecordingAppAccess([$app->name => $state], [])))->decideForSite($app, $tenantId));
    }

    #[Test]
    public function the_site_and_the_account_asked_about_are_the_ones_given(): void
    {
        $access = new RecordingAppAccess(['notes' => AppSiteState::Restricted], ['u-1' => ['notes']]);

        (new AppAccessRule($access))->decide(new AsApp(name: 'notes', title: 'Notes', entry: '/n'), AppAccessSubject::account('u-1'), 'site-a');

        self::assertSame(['state notes site-a', 'grant notes site-a u-1'], $access->asked);
    }

    #[Test]
    public function an_install_with_no_store_manages_nothing(): void
    {
        $rule = new AppAccessRule();
        $app = new AsApp(name: 'notes', title: 'Notes', entry: '/n');

        self::assertSame(
            [AppAccessDecision::Unmanaged, AppAccessDecision::Unmanaged, AppAccessDecision::Granted, AppAccessDecision::Refused],
            [
                $rule->decide($app, AppAccessSubject::account('u-1'), 'site-a'),
                $rule->decideForSite($app, 'site-a'),
                $rule->decide($app, AppAccessSubject::owner('u-0'), 'site-a'),
                $rule->decide(new AsApp(name: 't', title: 'T', entry: '/t', operatorOnly: true), AppAccessSubject::adminOf('u-1', 'site-a'), 'site-a'),
            ],
        );
    }

    /** Review, core#337: a logger that throws as well must not turn the refusal into an error. */
    #[Test]
    public function a_logger_that_fails_too_still_leaves_a_refusal(): void
    {
        \Semitexa\Core\Log\StaticLoggerBridge::set(new class implements \Semitexa\Core\Log\LoggerInterface {
            public function error(string $message, array $context = []): void
            {
                throw new \RuntimeException('the log is full');
            }

            public function critical(string $message, array $context = []): void
            {
                throw new \RuntimeException('the log is full');
            }

            public function warning(string $message, array $context = []): void
            {
                throw new \RuntimeException('the log is full');
            }

            public function info(string $message, array $context = []): void
            {
                throw new \RuntimeException('the log is full');
            }

            public function notice(string $message, array $context = []): void
            {
                throw new \RuntimeException('the log is full');
            }

            public function debug(string $message, array $context = []): void
            {
                throw new \RuntimeException('the log is full');
            }
        });
        try {
            $decision = (new AppAccessRule(new ThrowingAppAccess(stateThrows: true, grantThrows: true)))
                ->decide(new AsApp(name: 'notes', title: 'Notes', entry: '/n'), AppAccessSubject::account('u-1'), 'site-a');
        } finally {
            \Semitexa\Core\Log\StaticLoggerBridge::reset();
        }

        self::assertSame(AppAccessDecision::Refused, $decision);
    }

    #[Test]
    public function a_store_that_cannot_be_read_refuses_all_but_the_owner(): void
    {
        $app = new AsApp(name: 'notes', title: 'Notes', entry: '/n');
        $down = new ThrowingAppAccess(stateThrows: true, grantThrows: true);
        $grantsDown = new ThrowingAppAccess(stateThrows: false, grantThrows: true);

        self::assertSame(
            [AppAccessDecision::Refused, AppAccessDecision::Refused, AppAccessDecision::Granted, AppAccessDecision::Refused, AppAccessDecision::Granted],
            [
                (new AppAccessRule($down))->decide($app, AppAccessSubject::adminOf('u-2', 'site-a'), 'site-a'),
                (new AppAccessRule($down))->decideForSite($app, 'site-a'),
                (new AppAccessRule($down))->decide($app, AppAccessSubject::owner('u-0'), 'site-a'),
                (new AppAccessRule($grantsDown))->decide($app, AppAccessSubject::account('u-1'), 'site-a'),
                (new AppAccessRule($grantsDown))->decide($app, AppAccessSubject::adminOf('u-2', 'site-a'), 'site-a'),
            ],
        );
    }

    #[Test]
    public function only_an_unmanaged_app_falls_back_to_the_module_rule(): void
    {
        self::assertSame([true, false, true, false, true, false], [
            AppAccessDecision::Granted->opens(false),
            AppAccessDecision::Refused->opens(true),
            AppAccessDecision::Unmanaged->opens(true),
            AppAccessDecision::Unmanaged->opens(false),
            AppAccessDecision::Granted->opens(true),
            AppAccessDecision::Refused->opens(false),
        ]);
    }
}

/** A store whose grants read throws, and its states read too when asked; a state read that works says restricted. */
final class ThrowingAppAccess implements AppAccessInterface
{
    public function __construct(
        private readonly bool $stateThrows,
        private readonly bool $grantThrows,
    ) {
    }

    public function siteState(string $app, string $tenantId): AppSiteState
    {
        if ($this->stateThrows) {
            throw new \RuntimeException('table is down');
        }

        return AppSiteState::Restricted;
    }

    public function granted(string $app, string $tenantId, string $accountId): bool
    {
        if ($this->grantThrows) {
            throw new \RuntimeException('table is down');
        }

        return true;
    }
}

final class RecordingAppAccess implements AppAccessInterface
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param array<string, ?AppSiteState> $states by app
     * @param array<string, list<string>> $grants apps by account
     */
    public function __construct(
        private readonly array $states,
        private readonly array $grants,
    ) {
    }

    public function siteState(string $app, string $tenantId): ?AppSiteState
    {
        $this->asked[] = "state {$app} {$tenantId}";

        return $this->states[$app] ?? null;
    }

    public function granted(string $app, string $tenantId, string $accountId): bool
    {
        $this->asked[] = "grant {$app} {$tenantId} {$accountId}";

        return in_array($app, $this->grants[$accountId] ?? [], true);
    }
}
