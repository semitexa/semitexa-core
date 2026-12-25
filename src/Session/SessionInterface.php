<?php

declare(strict_types=1);

namespace Semitexa\Core\Session;

/**
 * Session contract. Prefer typed access via session payloads (getPayload/setPayload).
 *
 * @api
 */
interface SessionInterface
{
    /**
     * The value under $key, as this request sees it. An object (a store of your
     * own may give one) that is changed in place is saved once it is {@see set()} again.
     */
    public function get(string $key, mixed $default = null): mixed;

    public function set(string $key, mixed $value): void;

    public function has(string $key): bool;

    public function remove(string $key): void;

    public function clear(): void;

    public function getId(): string;

    /** Generate new session id and keep data. Call after login to prevent fixation. */
    public function regenerate(): void;

    /** A one-time message for a later request: it waits until {@see getFlash()} takes it. */
    public function flash(string $key, mixed $value): void;

    /** Takes the message an earlier request left under $key: the next request no longer finds it. */
    public function getFlash(string $key, mixed $default = null): mixed;

    /**
     * Get session segment as typed payload. Class must be attributed with #[SessionSegment('name')].
     *
     * Returns a hydrated payload when the segment exists, otherwise a new empty payload instance.
     *
     * @template T of object
     * @param class-string<T> $payloadClass
     * @return T
     */
    public function getPayload(string $payloadClass): object;

    /**
     * Persist payload into session segment. Class must be attributed with #[SessionSegment('name')].
     */
    public function setPayload(object $payload): void;

    /**
     * Stores what this request changed, over what other requests of the same
     * browser have stored meanwhile. Called by the framework at the end of the
     * request.
     */
    public function save(): void;
}
