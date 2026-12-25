<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Lifecycle;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Semitexa\Core\Container\RequestScopedContainer;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Lifecycle\RequestLifecycleContext;
use Semitexa\Core\Lifecycle\SessionPhase;
use Semitexa\Core\Request;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Session\SwooleTableSessionHandler;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Swoole\Table;

/**
 * Whole requests of one browser, one inside the other, as the server runs
 * them: a page still loading (a poll, a stream) while a form is saved. The
 * page's end put the session back as it was before the form, and the next
 * page said nothing of "Saved" (tk-session-save-puts-back-what-it-read).
 */
final class ARequestInFlightKeepsWhatAnotherStoredTest extends TestCase
{
    private const ID = '0123456789abcdef0123456789abcdef';

    /** As in SessionPhaseStrictSessionIdTest: the slots execute() writes outside a coroutine. */
    private const SLOTS = ['core.csrf_session', DefaultTenantContextStore::CONTEXT_KEY];

    /** @var array<string, string|false> */
    private array $envBefore = [];

    /** @var array<string, mixed> */
    private array $slotsBefore = [];

    protected function setUp(): void
    {
        foreach (self::SLOTS as $slot) {
            if (CoroutineLocal::has($slot)) {
                $this->slotsBefore[$slot] = CoroutineLocal::get($slot);
            }
        }
        foreach (['REDIS_HOST' => '', 'SESSION_LIFETIME' => '3600'] as $name => $value) {
            $this->envBefore[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBefore as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        foreach (self::SLOTS as $slot) {
            array_key_exists($slot, $this->slotsBefore) ? CoroutineLocal::set($slot, $this->slotsBefore[$slot]) : CoroutineLocal::remove($slot);
        }
    }

    /** @return iterable<string, array{int, bool}> how long the session cookie still lives, and whether the page sends it again */
    public static function cookies(): iterable
    {
        yield 'the page changes nothing' => [3600 - 5, false];
        yield 'the page sends the cookie again, and says so in the session' => [3600 - 1000, true];
    }

    #[Test]
    #[DataProvider('cookies')]
    public function a_page_that_ends_after_a_form_leaves_what_the_form_stored(int $cookieLeft, bool $sentAgain): void
    {
        $table = $this->held($cookieLeft);

        [$page, $pageSession, $pageContext] = $this->start($table);
        [$form, $formSession, $formContext] = $this->start($table);
        $formSession->set('cart', ['a']);
        $formSession->flash('notice', 'Saved');
        $form->finalize($formContext, new HttpResponse('', 302));
        self::assertSame(7, $pageSession->get('user_id'));
        $response = $page->finalize($pageContext, new HttpResponse('the page'));

        $row = $table->get(self::ID);
        self::assertIsArray($row);
        self::assertGreaterThan(time() + 3500, $row['expires_at'], 'the page gave the session its lifetime again');
        self::assertSame($sentAgain, isset($response->getHeaders()['Set-Cookie']));

        [, $next] = $this->start($table);
        self::assertSame(['a'], $next->get('cart'));
        self::assertSame('Saved', $next->getFlash('notice'));
        self::assertSame(7, $next->get('user_id'));
    }

    /**
     * Sent the token it had read, the browser would hold one the session no
     * longer has: its next form was refused (CodeRabbit on semitexa-core#353).
     */
    #[Test]
    public function a_page_that_sends_the_cookies_again_sends_the_token_that_is_stored(): void
    {
        $table = $this->held(3600 - 1000);
        [$page, , $pageContext] = $this->start($table);
        [$form, $formSession, $formContext] = $this->start($table);
        $token = CsrfToken::generate();
        $formSession->setPayload($token);
        $form->finalize($formContext, new HttpResponse('', 302));

        $response = $page->finalize($pageContext, new HttpResponse('the page'));

        $cookies = (array) ($response->getHeaders()['Set-Cookie'] ?? []);
        self::assertCount(2, $cookies);
        self::assertStringStartsWith('semitexa_session=' . self::ID . ';', $cookies[0]);
        self::assertStringStartsWith('XSRF-TOKEN=' . $token->getValue() . ';', $cookies[1]);
        [, $next] = $this->start($table);
        self::assertSame($token->getValue(), $next->csrfTokenForCheck());
    }

    /** The table with the session of a signed-in visitor, whose cookie still lives this long. */
    private function held(int $cookieLeft): Table
    {
        $table = new Table(16);
        $table->column('data', Table::TYPE_STRING, 1024);
        $table->column('expires_at', Table::TYPE_INT);
        $table->create();
        $table->set(self::ID, [
            'data' => json_encode(['user_id' => 7, '__csrf__' => ['value' => 'tok'], '__cookie_until__' => time() + $cookieLeft, '__flash__' => []], JSON_THROW_ON_ERROR),
            'expires_at' => time() + 100,
        ]);

        return $table;
    }

    /** @return array{SessionPhase, Session, RequestLifecycleContext} a request whose session is open */
    private function start(Table $table): array
    {
        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException("not bound: {$id}");
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
        $scope = new RequestScopedContainer($container);
        $phase = new SessionPhase($container, $scope, new DefaultTenantContextStore(), null);
        (new \ReflectionProperty(SessionPhase::class, 'sessionHandler'))->setValue($phase, new SwooleTableSessionHandler($table));
        $context = new RequestLifecycleContext(new Request('GET', '/', [], [], [], ['REQUEST_URI' => '/'], ['semitexa_session' => self::ID, 'XSRF-TOKEN' => 'tok']));
        $phase->execute($context);
        $session = $scope->get(SessionInterface::class);
        self::assertInstanceOf(Session::class, $session);

        return [$phase, $session, $context];
    }
}
