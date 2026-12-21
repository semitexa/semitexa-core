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

/** tk-app-access-core-contract: every step of the one rule, in its order. */
final class AppAccessRuleTest extends TestCase
{
    /** @return iterable<string, array{AsApp, AppAccessSubject, ?AppSiteState, list<string>, AppAccessDecision}> */
    public static function steps(): iterable
    {
        $app = new AsApp(name: 'notes', title: 'Notes', entry: '/os/app/notes');
        $member = new AppAccessSubject('u-1');
        $admin = new AppAccessSubject('u-2', siteAdmin: true);
        $owner = new AppAccessSubject('u-0', owner: true);

        yield '1 not allowed: not even the owner' => [new AsApp(name: 'notes', title: 'Notes', entry: '/n', allowed: false), $owner, AppSiteState::On, [], AppAccessDecision::Refused];
        yield '2 operator only: the owner' => [new AsApp(name: 'terminal', title: 'T', entry: '/t', operatorOnly: true), $owner, null, [], AppAccessDecision::Granted];
        yield '2 operator only: not an admin, whatever the site says' => [new AsApp(name: 'terminal', title: 'T', entry: '/t', operatorOnly: true), $admin, AppSiteState::On, [], AppAccessDecision::Refused];
        yield '2 operator only: not a grantee' => [new AsApp(name: 'terminal', title: 'T', entry: '/t', operatorOnly: true), $member, AppSiteState::Restricted, ['terminal'], AppAccessDecision::Refused];
        yield '3 owner: an app the site turned off' => [$app, $owner, AppSiteState::Off, [], AppAccessDecision::Granted];
        yield '4 essential: the site\'s off is not read' => [new AsApp(name: 'settings', title: 'S', entry: '/s', essential: true), $member, AppSiteState::Off, [], AppAccessDecision::Unmanaged];
        yield '4 essential: nor its restriction' => [new AsApp(name: 'settings', title: 'S', entry: '/s', essential: true), $member, AppSiteState::Restricted, [], AppAccessDecision::Unmanaged];
        yield '4 the site says nothing' => [$app, $member, null, [], AppAccessDecision::Unmanaged];
        yield '5 off: not a grantee' => [$app, $member, AppSiteState::Off, ['notes'], AppAccessDecision::Refused];
        yield '5 off: not the site\'s admin' => [$app, $admin, AppSiteState::Off, [], AppAccessDecision::Refused];
        yield '5 on: anyone of the site' => [$app, $member, AppSiteState::On, [], AppAccessDecision::Granted];
        yield '6 restricted: the site\'s admin' => [$app, $admin, AppSiteState::Restricted, [], AppAccessDecision::Granted];
        yield '6 restricted: a grantee' => [$app, $member, AppSiteState::Restricted, ['notes'], AppAccessDecision::Granted];
        yield '6 restricted: no grant' => [$app, $member, AppSiteState::Restricted, ['calendar'], AppAccessDecision::Refused];
        yield '6 restricted: a guest, whatever is granted' => [$app, AppAccessSubject::guest(), AppSiteState::Restricted, ['notes'], AppAccessDecision::Refused];
    }

    /** @param list<string> $grantedApps */
    #[Test]
    #[DataProvider('steps')]
    public function each_step_answers_in_order(AsApp $app, AppAccessSubject $subject, ?AppSiteState $state, array $grantedApps, AppAccessDecision $expected): void
    {
        $access = new RecordingAppAccess([$app->name => $state], [$subject->accountId => $grantedApps]);

        self::assertSame($expected, (new AppAccessRule($access))->decide($app, $subject, 'site-a'));
    }

    #[Test]
    public function the_site_and_the_account_asked_about_are_the_ones_given(): void
    {
        $access = new RecordingAppAccess(['notes' => AppSiteState::Restricted], ['u-1' => ['notes']]);

        (new AppAccessRule($access))->decide(new AsApp(name: 'notes', title: 'Notes', entry: '/n'), new AppAccessSubject('u-1'), 'site-a');

        self::assertSame(['state notes site-a', 'grant notes site-a u-1'], $access->asked);
    }

    #[Test]
    public function an_install_with_no_store_manages_nothing(): void
    {
        $rule = new AppAccessRule();

        self::assertSame(AppAccessDecision::Unmanaged, $rule->decide(new AsApp(name: 'notes', title: 'Notes', entry: '/n'), new AppAccessSubject('u-1'), 'site-a'));
        self::assertSame(AppAccessDecision::Refused, $rule->decide(new AsApp(name: 't', title: 'T', entry: '/t', operatorOnly: true), new AppAccessSubject('u-1', siteAdmin: true), 'site-a'));
    }

    #[Test]
    public function a_store_that_cannot_be_read_refuses_all_but_the_owner(): void
    {
        $broken = new class implements AppAccessInterface {
            public function siteState(string $app, string $tenantId): ?AppSiteState
            {
                throw new \RuntimeException('table is down');
            }

            public function granted(string $app, string $tenantId, string $accountId): bool
            {
                throw new \RuntimeException('table is down');
            }
        };
        $app = new AsApp(name: 'notes', title: 'Notes', entry: '/n');

        self::assertSame(AppAccessDecision::Refused, (new AppAccessRule($broken))->decide($app, new AppAccessSubject('u-2', siteAdmin: true), 'site-a'));
        self::assertSame(AppAccessDecision::Granted, (new AppAccessRule($broken))->decide($app, new AppAccessSubject('u-0', owner: true), 'site-a'));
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
