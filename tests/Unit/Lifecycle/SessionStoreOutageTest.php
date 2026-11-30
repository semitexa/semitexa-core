<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Lifecycle;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Semitexa\Core\Auth\AuthContextInterface;
use Semitexa\Core\Container\RequestScopedContainer;
use Semitexa\Core\Cookie\CookieJarInterface;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Lifecycle\RequestLifecycleContext;
use Semitexa\Core\Lifecycle\SessionPhase;
use Semitexa\Core\Request;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionHandlerInterface;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Session\SessionStoreFullException;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tenant\DefaultTenantContextStore;

/**
 * A session store that cannot be read must not take the page down.
 *
 * Measured 2026-10-15: with Redis stopped, every page of the dev site answered
 * 500, anonymous visitors included, because SessionPhase read the session
 * before anything else and let the connection error escape.
 */
final class SessionStoreOutageTest extends TestCase
{
    private const SID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** As in SessionPhaseStrictSessionIdTest: the slots execute() writes outside a coroutine. */
    private const SLOTS = ['core.csrf_session', DefaultTenantContextStore::CONTEXT_KEY];

    private string|false $redisHostBefore = false;

    /** @var array<string, mixed> */
    private array $slotsBefore = [];

    /** SessionPhase::$storeFullLoggedAt: a full-store finalize() here would mute the next test's warning for a minute. */
    private int $storeFullLoggedAtBefore = 0;

    protected function setUp(): void
    {
        $this->slotsBefore = [];
        foreach (self::SLOTS as $slot) {
            if (CoroutineLocal::has($slot)) {
                $this->slotsBefore[$slot] = CoroutineLocal::get($slot);
            }
        }
        $loggedAt = (new \ReflectionProperty(SessionPhase::class, 'storeFullLoggedAt'))->getValue();
        $this->storeFullLoggedAtBefore = is_int($loggedAt) ? $loggedAt : 0;
        $this->redisHostBefore = getenv('REDIS_HOST');
        putenv('REDIS_HOST=');
    }

    protected function tearDown(): void
    {
        $this->redisHostBefore === false ? putenv('REDIS_HOST') : putenv('REDIS_HOST=' . $this->redisHostBefore);
        (new \ReflectionProperty(SessionPhase::class, 'storeFullLoggedAt'))->setValue(null, $this->storeFullLoggedAtBefore);
        foreach (self::SLOTS as $slot) {
            if (array_key_exists($slot, $this->slotsBefore)) {
                CoroutineLocal::set($slot, $this->slotsBefore[$slot]);
            } else {
                CoroutineLocal::remove($slot);
            }
        }
    }

    #[Test]
    public function an_unreadable_store_serves_the_request_on_a_transient_session(): void
    {
        $store = new OutageSessionHandler(readable: false);
        [$phase, $scope] = $this->phase($store);
        $context = new RequestLifecycleContext($this->request());

        $phase->execute($context);

        $session = $scope->get(SessionInterface::class);
        self::assertInstanceOf(Session::class, $session);
        self::assertFalse($session->persists());
        self::assertSame(self::SID, $session->getSessionIdForCookie(), 'the visitor keeps their session id');
        self::assertInstanceOf(AuthContextInterface::class, $scope->get(AuthContextInterface::class));

        $session->set('written_during_outage', true);
        $jar = $scope->get(CookieJarInterface::class);
        self::assertInstanceOf(CookieJarInterface::class, $jar);
        $jar->set('locale', 'uk', ['path' => '/']);
        $response = $phase->finalize($context, new HttpResponse('ok'));

        self::assertSame([], $store->writes, 'nothing may be written back over the real session');
        $cookies = implode("\n", (array) ($response->getHeaders()['Set-Cookie'] ?? []));
        self::assertStringNotContainsString('semitexa_session=', $cookies, 'the session cookie is left as it was');
        self::assertStringNotContainsString('XSRF-TOKEN=', $cookies, 'no CSRF token the real session does not hold');
        self::assertStringContainsString('locale=uk', $cookies, 'cookies the request set itself still go out');
    }

    #[Test]
    public function a_readable_store_still_persists_and_sets_cookies(): void
    {
        $store = new OutageSessionHandler(readable: true);
        [$phase, $scope] = $this->phase($store);
        $context = new RequestLifecycleContext($this->request());

        $phase->execute($context);
        $session = $scope->get(SessionInterface::class);
        self::assertInstanceOf(Session::class, $session);
        self::assertTrue($session->persists());

        $response = $phase->finalize($context, new HttpResponse('ok'));

        self::assertSame([self::SID], $store->writes);
        self::assertArrayHasKey('Set-Cookie', $response->getHeaders());
    }

    /**
     * Fable's review of tk-session-quiet-response-cacheable-by-shared-proxy:
     * a page with a form rendered during an outage carries a token no other
     * visitor's session holds; a shared cache must not keep it.
     */
    #[Test]
    public function a_form_rendered_on_a_transient_session_is_private(): void
    {
        [$phase, $scope] = $this->phase(new OutageSessionHandler(readable: false));
        $context = new RequestLifecycleContext($this->request());
        $phase->execute($context);
        $session = $scope->get(SessionInterface::class);
        self::assertInstanceOf(Session::class, $session);
        self::assertFalse($session->persists());

        $token = $session->getPayload(CsrfToken::class);
        self::assertNotSame('', $token->getValue(), 'the form got a token');
        $response = $phase->finalize($context, new HttpResponse('<form>', 200, ['Content-Type' => 'text/html']));

        self::assertSame(['Content-Type' => 'text/html', 'Cache-Control' => 'private'], $response->getHeaders());
    }

    /** A full store refuses the save; the page was still answered from the visitor's session. */
    #[Test]
    public function a_page_whose_session_could_not_be_saved_is_still_private(): void
    {
        $store = new OutageSessionHandler(readable: true, full: true);
        [$phase, $scope] = $this->phase($store);
        $context = new RequestLifecycleContext($this->request());
        $phase->execute($context);
        $session = $scope->get(SessionInterface::class);
        self::assertInstanceOf(Session::class, $session);
        $session->set('cart', 3);

        $response = $phase->finalize($context, new HttpResponse('3 items', 200, ['Content-Type' => 'text/html']));

        self::assertSame(1, $store->refusedWrites, 'the save was tried and refused');
        self::assertSame(['Content-Type' => 'text/html', 'Cache-Control' => 'private'], $response->getHeaders());
    }

    /** @return array{SessionPhase, RequestScopedContainer} */
    private function phase(SessionHandlerInterface $store): array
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
        (new \ReflectionProperty(SessionPhase::class, 'sessionHandler'))->setValue($phase, $store);

        return [$phase, $scope];
    }

    private function request(): Request
    {
        return new Request('GET', '/', [], [], [], ['REQUEST_URI' => '/'], ['semitexa_session' => self::SID]);
    }
}

final class OutageSessionHandler implements SessionHandlerInterface
{
    /** @var list<string> */
    public array $writes = [];

    public int $refusedWrites = 0;

    public function __construct(private readonly bool $readable, private readonly bool $full = false)
    {
    }

    public function read(string $sessionId): array
    {
        if (!$this->readable) {
            throw new \RuntimeException('php_network_getaddresses: getaddrinfo for redis failed');
        }

        // The store holds the visitor's session: an id it does not hold is
        // not kept (SessionPhaseStrictSessionIdTest).
        return ['__flash__' => []];
    }

    public function write(string $sessionId, array $data, int $lifetimeSeconds = 3600): void
    {
        if ($this->full) {
            $this->refusedWrites++;
            throw new SessionStoreFullException('the session table is full');
        }
        $this->writes[] = $sessionId;
    }

    public function destroy(string $sessionId): void
    {
    }
}
