<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Lifecycle;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Semitexa\Core\Container\RequestScopedContainer;
use Semitexa\Core\Cookie\CookieJarInterface;
use Semitexa\Core\Environment;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Lifecycle\RequestLifecycleContext;
use Semitexa\Core\Lifecycle\SessionPhase;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Request;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionHandlerInterface;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Session\SessionStoreFullException;
use Semitexa\Core\Session\SwooleSessionTableHolder;
use Semitexa\Core\Session\SwooleTableSessionHandler;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tenant\DefaultTenantContextStore;

/**
 * tk-swoole-session-table-exhaustion-dos: a session the table had no room for
 * was dropped in silence, so a sign-in answered "signed in" and the next
 * request was a guest again. The sign-in is now told to retry, an anonymous
 * page is still served, and the full table is logged once, not per request.
 */
final class ASessionThatCannotBeStoredSaysSoTest extends TestCase
{
    private string|false $redisHostBefore = false;

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> what each of the errors gave as its reason */
    private array $reasons = [];

    /** What the worker-wide "last logged" stamp held before the test; put back after it. */
    private int $storeFullLoggedAtBefore = 0;

    /**
     * The CoroutineLocal slots SessionPhase::execute() writes. Outside a
     * coroutine they are one process-wide store, and this test never passes
     * through Application::handleRequest(), which empties it: execute() binds
     * the request's session for csrf_field() and, with tenancy off, clears the
     * tenant. Measured by diffing the store around execute() + finalize();
     * finalize() writes none.
     */
    private const SLOTS = ['core.csrf_session', DefaultTenantContextStore::CONTEXT_KEY];

    /** @var array<string, mixed> what those slots held before the test; a slot that was empty has no entry */
    private array $slotsBefore = [];

    protected function setUp(): void
    {
        $this->slotsBefore = [];
        foreach (self::SLOTS as $slot) {
            if (CoroutineLocal::has($slot)) {
                $this->slotsBefore[$slot] = CoroutineLocal::get($slot);
            }
        }
        $this->redisHostBefore = getenv('REDIS_HOST');
        putenv('REDIS_HOST=');
        $stamp = $this->lastLogStamp()->getValue();
        self::assertIsInt($stamp);
        $this->storeFullLoggedAtBefore = $stamp;
        $this->lastLogStamp()->setValue(null, 0);
    }

    /** PHPUnit runs this after a failed assertion too. */
    protected function tearDown(): void
    {
        $this->redisHostBefore === false ? putenv('REDIS_HOST') : putenv('REDIS_HOST=' . $this->redisHostBefore);
        $this->lastLogStamp()->setValue(null, $this->storeFullLoggedAtBefore);
        // Put back, not cleared: a binding another test left is not ours to drop.
        foreach (self::SLOTS as $slot) {
            if (array_key_exists($slot, $this->slotsBefore)) {
                CoroutineLocal::set($slot, $this->slotsBefore[$slot]);
            } else {
                CoroutineLocal::remove($slot);
            }
        }
    }

    #[Test]
    public function a_sign_in_whose_session_found_no_room_is_told_to_retry(): void
    {
        [$phase, $scope] = $this->phase($this->fullStore());
        $context = new RequestLifecycleContext($this->request('POST', '/login'));
        $phase->execute($context);
        $session = $scope->get(SessionInterface::class);
        self::assertInstanceOf(Session::class, $session);
        $session->regenerate();
        $session->set('user_id', 7);
        $this->setALocaleCookie($scope);

        $response = $phase->finalize($context, HttpResponse::redirect('/dashboard'));

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('1', $response->getHeaders()['Retry-After'] ?? null);
        self::assertSame('The session could not be stored, try again in a moment.', $response->getContent());
        self::assertArrayNotHasKey('Location', $response->getHeaders());
        $cookies = implode("\n", (array) ($response->getHeaders()['Set-Cookie'] ?? []));
        self::assertStringContainsString('locale=uk', $cookies, 'cookies the request set itself still go out');
        self::assertStringNotContainsString('semitexa_session=', $cookies, 'no cookie for a session that is not stored');
    }

    // verify:accept-test-change was an_anonymous_page_is_still_served: a GET that uses no session stores none now, so it never reached the full store (review semitexa-core#272); this one uses its session, and the name says what is left to prove
    #[Test]
    public function a_page_whose_session_found_no_room_is_still_served_without_a_session_cookie(): void
    {
        $writes = new \ArrayObject();
        [$phase, $scope] = $this->phase($this->fullStore($writes));
        $context = new RequestLifecycleContext($this->request('GET', '/'));
        $phase->execute($context);
        $session = $scope->get(SessionInterface::class);
        self::assertInstanceOf(Session::class, $session);
        $session->set('cart', 1);
        $this->setALocaleCookie($scope);

        $response = $phase->finalize($context, new HttpResponse('the page'));

        self::assertCount(1, $writes, 'the full store was asked, once');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('the page', $response->getContent());
        $cookies = implode("\n", (array) ($response->getHeaders()['Set-Cookie'] ?? []));
        self::assertStringContainsString('locale=uk', $cookies);
        self::assertStringNotContainsString('semitexa_session=', $cookies);
    }

    #[Test]
    public function a_full_store_is_logged_once_and_written_once_per_request(): void
    {
        $writes = new \ArrayObject();
        [$phase, $scope] = $this->phase($this->fullStore($writes));

        for ($i = 0; $i < 5; $i++) {
            $context = new RequestLifecycleContext($this->request('GET', '/'));
            $phase->execute($context);
            // verify:accept-test-change a guest request that uses no session writes none now (AnUnusedGuestSessionIsNotStoredTest); these five use theirs, so the full store is still asked five times
            $session = $scope->get(SessionInterface::class);
            self::assertInstanceOf(Session::class, $session);
            $session->set('cart', $i);
            $phase->finalize($context, new HttpResponse('the page'));
        }

        self::assertSame(['Session persistence failed'], $this->errors);
        self::assertCount(5, $writes, 'a full table is not written a second time in the same request');
    }

    /**
     * tk-session-longer-than-its-row-is-lost: a session that outgrew its row was cut in it, and its visitor signed
     * out. The page is served, the visitor stays who they were, and the log says what grew, not what is in it.
     */
    #[Test]
    #[RequiresPhpExtension('swoole')]
    public function a_session_that_outgrew_its_row_stays_what_it_was_and_the_log_says_why(): void
    {
        $id = str_repeat('a', 32);
        $rowBefore = getenv('SWOOLE_SESSION_MAX_BYTES');
        putenv('SWOOLE_SESSION_MAX_BYTES=300');
        try {
            $store = new SwooleTableSessionHandler(SwooleSessionTableHolder::createTable(Environment::create()));
        } finally {
            putenv($rowBefore === false ? 'SWOOLE_SESSION_MAX_BYTES' : 'SWOOLE_SESSION_MAX_BYTES=' . $rowBefore);
        }
        $held = ['user_id' => 7, '__csrf__' => ['value' => 'tok'], '__cookie_until__' => time() + 3600, '__flash__' => []];
        $store->write($id, $held, 3600);
        [$phase, $scope] = $this->phase($store);
        $context = new RequestLifecycleContext(new Request('GET', '/', [], [], [], ['REQUEST_URI' => '/'], ['semitexa_session' => $id, 'XSRF-TOKEN' => 'tok']));
        $phase->execute($context);
        $session = $scope->get(SessionInterface::class);
        self::assertInstanceOf(Session::class, $session);
        $session->set('note', str_repeat('private ', 50));

        $response = $phase->finalize($context, new HttpResponse('the page'));

        self::assertSame([200, 'the page'], [$response->getStatusCode(), $response->getContent()]);
        self::assertSame(['Cache-Control' => 'private'], $response->getHeaders(), 'no Set-Cookie: the browser keeps the cookie it has');
        self::assertSame($held, $store->read($id));
        self::assertSame(
            ['A session of 495 bytes does not fit its row in the session table (300 bytes) and was not stored: what this request changed in it is lost, what it held before stays. '
                . 'Its largest keys, in bytes: note 409, __cookie_until__ 29, __csrf__ 26. Keep less in it, raise SWOOLE_SESSION_MAX_BYTES or configure Redis (REDIS_HOST).'],
            $this->reasons,
            'and nothing of what is in it',
        );
    }

    /** @param \ArrayObject<int, string>|null $writes */
    private function fullStore(?\ArrayObject $writes = null): SessionHandlerInterface
    {
        return new class ($writes ?? new \ArrayObject()) implements SessionHandlerInterface {
            /** @param \ArrayObject<int, string> $writes */
            public function __construct(private readonly \ArrayObject $writes)
            {
            }

            public function read(string $sessionId): array
            {
                return [];
            }

            public function write(string $sessionId, array $data, int $lifetimeSeconds = 3600): void
            {
                $this->writes->append($sessionId);
                throw new SessionStoreFullException('The session table is full.');
            }

            public function destroy(string $sessionId): void
            {
            }
        };
    }

    /** @return array{SessionPhase, RequestScopedContainer} */
    private function phase(SessionHandlerInterface $store): array
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function (string $message, array $context = []): void {
            $this->errors[] = $message;
            $this->reasons[] = is_string($context['message'] ?? null) ? $context['message'] : '';
        });
        $container = new class ($logger) implements ContainerInterface {
            public function __construct(private readonly LoggerInterface $logger)
            {
            }

            public function get(string $id): mixed
            {
                return $id === LoggerInterface::class ? $this->logger : throw new \RuntimeException("not bound: {$id}");
            }

            public function has(string $id): bool
            {
                return $id === LoggerInterface::class;
            }
        };
        $scope = new RequestScopedContainer($container);
        $phase = new SessionPhase($container, $scope, new DefaultTenantContextStore(), null);
        (new \ReflectionProperty(SessionPhase::class, 'sessionHandler'))->setValue($phase, $store);

        return [$phase, $scope];
    }

    private function setALocaleCookie(RequestScopedContainer $scope): void
    {
        $jar = $scope->get(CookieJarInterface::class);
        self::assertInstanceOf(CookieJarInterface::class, $jar);
        $jar->set('locale', 'uk', ['path' => '/']);
    }

    private function request(string $method, string $path): Request
    {
        return new Request($method, $path, [], [], [], ['REQUEST_URI' => $path], []);
    }

    private function lastLogStamp(): \ReflectionProperty
    {
        return new \ReflectionProperty(SessionPhase::class, 'storeFullLoggedAt');
    }
}
