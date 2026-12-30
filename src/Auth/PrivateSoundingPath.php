<?php

declare(strict_types=1);

namespace Semitexa\Core\Auth;

/**
 * A path a visitor would expect to be asked to sign in for. A public route on
 * one says why it is public (`#[AsPublicPayload(reason: '…')]`), or it is
 * likely one that should have been protected: `/guard/profile` was made public
 * by hand and branched on guest or user in its handler, and nothing objected.
 *
 * One rule for whoever asks: `lint:access` over the routes that are there,
 * `make:page` over the one it is about to write.
 */
final class PrivateSoundingPath
{
    /** @var list<string> */
    public const SEGMENTS = ['account', 'admin', 'dashboard', 'profile', 'session', 'settings', 'tokens'];

    /** The segment that sounds private, or null. A parameter's name is no word of the path. */
    public static function segmentOf(string $path): ?string
    {
        foreach (explode('/', strtolower($path)) as $segment) {
            if (in_array($segment, self::SEGMENTS, true)) {
                return $segment;
            }
        }

        return null;
    }

    /**
     * What there is to ask of a public route, or null. Only of one that is read: a form is sent to where its page is.
     *
     * @param array<string> $methods
     */
    public static function questionTo(string $path, array $methods, ?string $reason): ?string
    {
        $segment = self::segmentOf($path);
        if ($segment === null || trim($reason ?? '') !== '' || !in_array('GET', array_map(strtoupper(...), $methods), true)) {
            return null;
        }

        return sprintf(
            '%s is public, and "%s" sounds like something for signed-in visitors. If it is, declare #[AsProtectedPayload]: a guest is refused before the handler runs, and is shown the page named error.401, your sign-in. If it is not, say why: #[AsPublicPayload(…, reason: \'…\')].',
            $path,
            $segment,
        );
    }
}
