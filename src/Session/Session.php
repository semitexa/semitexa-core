<?php

declare(strict_types=1);

namespace Semitexa\Core\Session;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\Session\Attribute\SessionSegment;
use Semitexa\Core\Support\PayloadSerializer;

/**
 * Session implementation: in-memory bag + backend persistence (Swoole Table or Redis).
 * Supports typed payloads via getPayload/setPayload (class must have #[SessionSegment('name')]).
 *
 * A request sees the session as it was when it opened it, with its own changes,
 * and saves those changes only ({@see SessionChanges}, {@see save()}).
 */
final class Session implements SessionInterface
{
    private array $data = [];
    private array $flash = [];
    private SessionChanges $changes;
    /**
     * What the store held when this request last read or wrote it: save()
     * writes over that and nothing else.
     *
     * @var array<string, mixed>
     */
    private array $held;
    /**
     * The id regenerate() replaced. On save() its stored data is replaced by a
     * short-lived marker ({@see RETIRED_MARKER}) when the store holds it, and
     * destroyed when it never did.
     */
    private ?string $retiredId = null;
    /** Whether the id this session was built with is one regenerate() retired moments ago. */
    private bool $openedOnRetiredId = false;
    /**
     * Whether save() found that the id this session was built with is no
     * longer a session in the store: another request retired it (or it ran
     * out) while this one was on its way.
     */
    private bool $retiredMeanwhile = false;
    private bool $regenerated = false;
    /** Whether the store returned data for the id this session was built with. */
    private bool $heldByStore;
    /**
     * Whether this request gave the session something to keep or showed it to
     * the client: a write, or a read of its id or its CSRF token. A session
     * the store does not hold and nothing used is not worth a row
     * ({@see isWorthStoring()}).
     */
    private bool $used = false;
    private const COOKIE_EXPIRES_AT_KEY = '__cookie_until__';
    /**
     * Before 2026.12 the stamp was the issue time. It is read as unknown, so
     * that cookie is sent once more: its expiry was issue time plus a
     * lifetime that may since have changed.
     */
    private const LEGACY_COOKIE_ISSUED_AT_KEY = '__cookie_at__';
    /**
     * When the session cookie (and XSRF-TOKEN) last sent for this id expires in
     * the browser: the time it was sent plus the lifetime it was sent with.
     */
    private ?int $cookieExpiresAt = null;
    /** The CSRF token the stored session held when opened, '' when it had none. */
    private string $storedCsrfToken = '';

    /**
     * The one shape a session id has: what {@see generateId()} mints, 32
     * lowercase hex characters. `D` keeps `$` from matching before a trailing
     * newline.
     */
    private const ID_PATTERN = '/^[0-9a-f]{32}$/D';

    /**
     * What the store holds under an id regenerate() retired, for
     * {@see RETIRED_ID_GRACE_SECONDS}: this and nothing else. It says "this id
     * was replaced a moment ago". It carries none of the session's data and
     * does not name the id that replaced it, so whoever knew the id from
     * before a sign-in learns and reaches nothing through it (CWE-384). A
     * saved session always carries `__flash__`, so no session equals it.
     *
     * Public for the stores: a store that makes room by evicting rows leaves
     * a marker alone ({@see SwooleTableSessionHandler}), as it leaves by
     * itself within seconds and its id is one a browser may still present.
     */
    public const RETIRED_MARKER = ['__retired__' => 1];

    /**
     * How often save() tries when another request's save landed since it
     * looked. Every such time another request got its changes in, and a request
     * saves once, so it takes a thousand of them ending together, in one
     * session, to run out of tries. Not a handful: requests that end in step
     * can come in ahead of this one every time.
     */
    private const SAVE_ATTEMPTS = 1000;

    /**
     * How long a retired id stays marked. A browser sends the old cookie only
     * on requests that left before it processed the sign-in's response (a
     * poll, a stream reconnecting), so the marker has to outlive one such
     * request's way to a worker: a slow mobile round trip plus a queue, not a
     * session. Ten seconds covers that. Kept short because a browser that
     * never received the new cookie gets no cookie in answer to the old one
     * while the marker lives, and so stays a guest that cannot start a session
     * for that long. The marker costs nothing more: it replaces the old row in
     * place, and it is the first row the Swoole table reclaims.
     */
    public const RETIRED_ID_GRACE_SECONDS = 10;

    /**
     * #[SessionSegment] name per payload class. A class's attributes cannot
     * change inside a worker, so the reflection runs once per class rather
     * than on every getPayload()/setPayload() (several per request).
     *
     * @var array<class-string, string>
     */
    #[WorkerState('#[SessionSegment] name keyed by payload class; derived from code only.')]
    private static array $segmentNames = [];

    public function __construct(
        private string $id,
        private SessionHandlerInterface $handler,
        private string $cookieName,
        private int $lifetimeSeconds = 3600,
    ) {
        $this->changes = new SessionChanges();
        $this->data = $handler->read($id);
        if ($this->data === self::RETIRED_MARKER) {
            // Not a session: nothing is read from it, and nothing is held.
            $this->openedOnRetiredId = true;
            $this->data = [];
        }
        $this->held = $this->data;
        $this->heldByStore = $this->data !== [];
        $this->flash = $this->data[SessionChanges::MESSAGES] ?? [];
        $cookieExpiresAt = $this->data[self::COOKIE_EXPIRES_AT_KEY] ?? null;
        $this->cookieExpiresAt = is_int($cookieExpiresAt) ? $cookieExpiresAt : null;
        if (isset($this->data[self::LEGACY_COOKIE_ISSUED_AT_KEY])) {
            $this->changes->remove(self::LEGACY_COOKIE_ISSUED_AT_KEY);
        }
        unset($this->data[SessionChanges::MESSAGES], $this->data[self::COOKIE_EXPIRES_AT_KEY], $this->data[self::LEGACY_COOKIE_ISSUED_AT_KEY]);
        $this->storedCsrfToken = $this->heldByStore ? $this->csrfTokenForCheck() : '';
    }

    /**
     * The session for an id a client presented (its cookie), in strict mode:
     * the id is used only when it has the shape this class mints AND the store
     * holds a session under it. Anything else gets a fresh server-made id, so a
     * client cannot choose the id a session lives under (session fixation,
     * CWE-384).
     *
     * "Holds" is the read this constructor does anyway: every saved session
     * carries at least its `__flash__` key, so an empty read is an id the store
     * does not know (never issued, expired, evicted). No second store call, and
     * nothing is created for an unknown id.
     *
     * The fresh id is written by save() like any other, and the phase sends
     * its cookie only after that write: a browser never holds an id the store
     * has not seen.
     *
     * An id regenerate() retired a moment ago is not held either: its session
     * starts empty under a fresh id, and {@see isOnRetiredId()} tells
     * the phase to leave the browser's cookies alone.
     *
     * @throws \Throwable whatever the handler's read() throws (store unreadable)
     */
    public static function open(
        string $presentedId,
        SessionHandlerInterface $handler,
        string $cookieName,
        int $lifetimeSeconds = 3600,
    ): self {
        if (!self::isWellFormedId($presentedId)) {
            return new self(self::generateId(), $handler, $cookieName, $lifetimeSeconds);
        }

        $session = new self($presentedId, $handler, $cookieName, $lifetimeSeconds);
        if (!$session->heldByStore) {
            $session->id = self::generateId();
        }

        return $session;
    }

    /** A new session id: 128 random bits as 32 lowercase hex characters. */
    public static function generateId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** Whether $id has the shape {@see generateId()} produces. Says nothing about the store. */
    public static function isWellFormedId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->used = true;
        $this->data[$key] = $value;
        $this->changes->set($key, $value);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function remove(string $key): void
    {
        $this->used = true;
        unset($this->data[$key]);
        $this->changes->remove($key);
    }

    /** Alias for remove() for compatibility with auth handlers. */
    public function forget(string $key): void
    {
        $this->remove($key);
    }

    public function clear(): void
    {
        $this->used = true;
        $this->data = [];
        $this->flash = [];
        $this->changes->clear();
    }

    /**
     * Counts as use: whoever asks for the id binds something to it (a signed
     * UI context, a state key), and that holds only when the browser is sent
     * the same id. The phase reads it through getSessionIdForCookie().
     */
    public function getId(): string
    {
        $this->used = true;

        return $this->id;
    }

    public function regenerate(): void
    {
        // The new id takes effect now, not on save(): anything bound to the
        // session later in this request (signed UI contexts, UI state keys)
        // must carry the id the browser presents next. Taken at save() it
        // left them on the old id, and the next request refused them.
        $this->retiredId ??= $this->id;
        $this->regenerated = true;
        $this->used = true;
        $this->cookieExpiresAt = null;
        $this->changes->remove(self::COOKIE_EXPIRES_AT_KEY);
        $this->id = self::generateId();
        // The CSRF token must not survive a privilege change: under session fixation
        // an attacker who read the token before login would otherwise still hold a
        // valid one afterwards. Rotated here rather than in save() so anything
        // rendered later in this request, and the XSRF-TOKEN cookie emitted in
        // SessionPhase::finalize(), already carry the new value.
        $this->setPayload(CsrfToken::generate());
    }

    /**
     * True once regenerate() ran in this request: a sign-in or sign-out whose
     * result lives only in the session about to be saved.
     */
    public function wasRegenerated(): bool
    {
        return $this->regenerated;
    }

    public function flash(string $key, mixed $value): void
    {
        $this->used = true;
        $this->changes->leaveMessage($key, $value);
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->flash)) {
            $this->changes->takeMessage($key, $this->flash[$key]);
        }
        $v = $this->flash[$key] ?? $default;
        unset($this->flash[$key]);
        return $v;
    }

    /**
     * @template T of object
     * @param class-string<T> $payloadClass
     * @return T
     */
    public function getPayload(string $payloadClass): object
    {
        // A CSRF token that was read is on its way to the client, in a form
        // field or a header: the session it belongs to has to exist when it
        // comes back.
        if ($payloadClass === CsrfToken::class) {
            $this->used = true;
        }
        $segment = $this->getSegmentName($payloadClass);
        $arr = $this->data[$segment] ?? [];
        $dto = new $payloadClass();
        if (is_array($arr) && $arr !== []) {
            /** @var array<string, mixed> $arr */
            PayloadSerializer::hydrate($dto, $arr);
        }

        return $dto;
    }

    public function setPayload(object $payload): void
    {
        $this->set($this->getSegmentName($payload::class), PayloadSerializer::toArray($payload));
    }

    /**
     * Writes what this request changed in the session, unless the id it was
     * opened with stopped being a session while this request ran.
     *
     * An id the store held is one a browser holds, and this request is not
     * the only one that presented it. What the others stored since stays: the
     * changes go over what the store holds by now ({@see writeChanges()}), and
     * a request that changed nothing only gives the session a new lifetime.
     * Saved whole, the session went back to what the request that ended last
     * had read when it began, without what another one had stored meanwhile
     * (tk-session-save-puts-back-what-it-read).
     *
     * One of the others may have been a sign-in or a sign-out, which retires
     * the id. A blind write here put the old session back under it with a full
     * lifetime: after a sign-in the visitor was signed out again (the old
     * cookie was re-sent with it), and after a sign-out the signed-in session
     * was back for whoever held the old cookie. So a held id is written, and
     * retired, only while the store still holds a session under it. When it
     * does not, nothing is written, and {@see isOnRetiredId()} says so to the
     * phase.
     *
     * An id the store never held was never sent to a browser: no other
     * request can have it, and it is written as it is.
     *
     * A session opened on an id that was already retired writes nothing
     * either: it is sent no cookie, so no browser would ever ask for its row.
     */
    public function save(): void
    {
        if ($this->openedOnRetiredId || $this->retiredMeanwhile) {
            return;
        }

        if (!$this->heldByStore) {
            if ($this->retiredId !== null) {
                $this->handler->destroy($this->retiredId);
                $this->retiredId = null;
            }
            $this->handler->write($this->id, $this->changes->over([]), $this->lifetimeSeconds);

            return;
        }

        $store = $this->handler instanceof HeldSessionWriterInterface ? $this->handler : new ReadThenWriteSessionHandler($this->handler);
        $this->retiredMeanwhile = !($this->changes->none()
            ? $store->prolongIfHeld($this->id, $this->lifetimeSeconds, self::RETIRED_MARKER)
            : $this->writeChanges($store));
    }

    /**
     * Writes the changes over what the store holds, and again over what it
     * holds instead when another request's save landed since this one looked.
     *
     * An id that was replaced is marked in the same way: over what this
     * request built the new session on, so what another request stored under
     * the old id a moment before goes along. It is marked, not deleted,
     * because requests the browser sent before it received the new cookie are
     * still on their way. Deleted, the id was unknown to them, their response
     * expired "the unknown cookie", and reaching the browser after the
     * sign-in's, that dropped the new session cookie. The marker is written
     * with the store's own expiry, so it is gone by itself.
     *
     * @return bool false when the id is no longer a session: nothing of this request is stored
     */
    private function writeChanges(HeldSessionWriterInterface $store): bool
    {
        $held = $this->held;
        try {
            for ($attempt = 0; $attempt < self::SAVE_ATTEMPTS; $attempt++) {
                $data = $this->changes->over($held);
                if ($this->retiredId === null) {
                    $instead = $store->replaceIfSame($this->id, $held, $data, $this->lifetimeSeconds);
                } else {
                    // The new id first, the marker after. The other way round, a full
                    // Swoole table made room for the new id by deleting the row that
                    // expires soonest: the marker just written. And a new id that finds
                    // no room now leaves the old session as it was.
                    $store->write($this->id, $data, $this->lifetimeSeconds);
                    $instead = $store->replaceIfSame($this->retiredId, $held, self::RETIRED_MARKER, self::RETIRED_ID_GRACE_SECONDS);
                }
                if ($instead === null) {
                    // Written: a second save() in this request starts from here.
                    $this->held = $data;
                    $this->changes = new SessionChanges();
                    $this->retiredId = null;
                    // The phase sends the browser the session's CSRF token after this. That is
                    // the stored one: another request may have given the session a new one.
                    $token = [$this->getSegmentName(CsrfToken::class) => true];
                    $this->data = array_diff_key($this->data, $token) + array_intersect_key($data, $token);

                    return true;
                }
                if ($instead === [] || $instead === self::RETIRED_MARKER) {
                    return false;
                }
                $held = $instead;
            }
        } finally {
            if ($this->retiredId !== null) {
                // The old id was not retired, so no cookie will name the new one.
                // Another request retired it first: this one came second, and its
                // session is built on data that request has already replaced. (An
                // old id that ran out, or that a full table evicted to make room
                // for the write above, reads the same: the phase answers a sign-in
                // with "try again", and the retry starts clean.) Or the store failed.
                $store->destroy($this->id);
            }
        }

        throw new \RuntimeException(sprintf('The session was changed by another request before each of %d attempts to save it; the changes of this one are not stored.', self::SAVE_ATTEMPTS));
    }

    /**
     * Gives the session its CSRF token when it has none, without that counting
     * as use: every session has a token, and one nobody read is no reason to
     * store the session.
     *
     * @internal for SessionPhase
     */
    public function ensureCsrfToken(): void
    {
        if ($this->csrfTokenForCheck() !== '') {
            return;
        }
        $segment = $this->getSegmentName(CsrfToken::class);
        $this->data[$segment] = PayloadSerializer::toArray(CsrfToken::generate());
        $this->changes->set($segment, $this->data[$segment]);
    }

    /**
     * The session's CSRF token for comparing with a submitted one, '' when it
     * has none. Not a use, unlike getPayload(CsrfToken::class): a check sends
     * the token nowhere, and a refused POST is no reason to store a session
     * (a POST with an invented cookie and no token left a row per request).
     *
     * @internal for SessionPhase and CsrfListener
     */
    public function csrfTokenForCheck(): string
    {
        $raw = $this->data[$this->getSegmentName(CsrfToken::class)] ?? null;
        $value = is_array($raw) ? ($raw['value'] ?? '') : '';

        return is_string($value) ? $value : '';
    }

    /**
     * Whether the end of the request should write this session and send its
     * cookies: the store already holds it (so its lifetime keeps sliding), or
     * this request used it (see {@see $used}). False for the session of a
     * visitor who presented none and whose request touched none: an error
     * page, a machine route, a page without a form. Stored, each of those was
     * a row per request for whoever asked, and on the Swoole table a flood of
     * them evicted the sessions of signed-in visitors.
     *
     * save() itself stays unconditional.
     */
    public function isWorthStoring(): bool
    {
        return $this->heldByStore || $this->used;
    }

    /**
     * True when the id the request presented is one another request retired.
     *
     * Either it was already marked when this request opened it (within the
     * last {@see RETIRED_ID_GRACE_SECONDS}: the request left the browser
     * before the sign-in's response arrived), and it was served as a guest on
     * an empty session. Or it was a session then and is none by the time of
     * save(): the request was served with what it read, and save() wrote
     * nothing. Both ways the phase sends no session cookie, so this response
     * cannot replace the cookie the other request set, and nothing of this
     * session is in the store.
     *
     * @internal for SessionPhase
     */
    public function isOnRetiredId(): bool
    {
        return $this->openedOnRetiredId || $this->retiredMeanwhile;
    }

    /**
     * False for a request served on a {@see TransientSessionHandler} because
     * the real store could not be read: nothing it holds is kept.
     */
    public function persists(): bool
    {
        return !$this->handler instanceof TransientSessionHandler;
    }

    public function setHandler(SessionHandlerInterface $handler): void
    {
        $this->handler = $handler;
    }

    public function getCookieName(): string
    {
        return $this->cookieName;
    }

    public function getSessionIdForCookie(): string
    {
        return $this->id;
    }

    /**
     * Whether the response should send the session cookie (and XSRF-TOKEN),
     * stamping the expiry it sends for {@see save()} when it should.
     *
     * Sent when the browser does not yet hold this id, when the cookie's expiry
     * is not recorded in the session (a session stored before deploy, or one
     * stamped with the old issue time), when XSRF-TOKEN is missing or
     * mismatched, when the session's CSRF token changed, once the cookie has
     * less than three quarters of the lifetime left, or when it has more left than the whole
     * lifetime (SESSION_LIFETIME was lowered). The expiry is what is compared,
     * not the issue time: after SESSION_LIFETIME was raised, an issue time
     * read against the new lifetime put the refresh past the old cookie's
     * expiry, and an active user was signed out. Refreshed every quarter of
     * the lifetime, not every half: a refresh response that is lost (a tab
     * closed mid-request, a dropped connection) leaves the browser on the old
     * cookie while the session already records the new expiry, and with a
     * half-lifetime step the next refresh came due when that old cookie died.
     * With a quarter step the next one becomes due before it dies when the
     * lost refresh went out with more than a quarter of the old cookie's
     * lifetime, plus a second, left (with 3600: lost at second 2698 or
     * earlier) and SESSION_LIFETIME has not changed, up or down, since the
     * old cookie was issued. It is a due
     * refresh, not a rescue: it helps only if the visitor makes a request
     * before the old cookie expires (review, core#279).
     * Not re-sent on ordinary requests within that quarter-lifetime
     * window, so their late responses emit no Set-Cookie; responses that do
     * refresh Max-Age or repair XSRF-TOKEN must emit Set-Cookie (and if a
     * sign-in runs after save(), RFC 6265 applies Set-Cookie in arrival order).
     *
     * @internal for SessionPhase
     */
    public function refreshCookieIfDue(string $presentedId, string $presentedXsrfToken = '', ?int $now = null): bool
    {
        $now ??= time();
        $csrf = $this->csrfTokenForCheck();
        $sameCookie = !$this->regenerated
            && $this->heldByStore
            && $presentedId === $this->id
            && $this->storedCsrfToken !== ''
            && $csrf === $this->storedCsrfToken
            && $presentedXsrfToken === $csrf;

        $left = $this->cookieExpiresAt === null ? null : $this->cookieExpiresAt - $now;
        if (
            $sameCookie
            && $left !== null
            && $this->lifetimeSeconds > 0
            && $left >= $this->lifetimeSeconds - intdiv($this->lifetimeSeconds, 4)
            && $left <= $this->lifetimeSeconds
        ) {
            return false;
        }

        $this->cookieExpiresAt = $now + $this->lifetimeSeconds;
        $this->changes->set(self::COOKIE_EXPIRES_AT_KEY, $this->cookieExpiresAt);

        return true;
    }

    /** @param class-string $payloadClass */
    private function getSegmentName(string $payloadClass): string
    {
        if (isset(self::$segmentNames[$payloadClass])) {
            return self::$segmentNames[$payloadClass];
        }

        $ref = new \ReflectionClass($payloadClass);
        $attrs = $ref->getAttributes(SessionSegment::class);
        if ($attrs === []) {
            throw new \InvalidArgumentException("Session payload class {$payloadClass} must have #[SessionSegment('name')] attribute.");
        }
        return self::$segmentNames[$payloadClass] = $attrs[0]->newInstance()->segment;
    }
}
