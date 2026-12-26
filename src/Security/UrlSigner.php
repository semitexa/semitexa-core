<?php

declare(strict_types=1);

namespace Semitexa\Core\Security;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;

/**
 * Links that prove they were made by this application: an unsubscribe link,
 * a download handed out for a day, a confirmation sent by mail.
 *
 * The signature covers the path and every query parameter, so changing any of
 * them breaks it; `expires` (unix seconds) is one of the parameters. The host
 * is not covered: the same link verifies behind any proxy or domain the
 * application answers on. On a multi-site install a link made for one site
 * then verified on every other with the same path: pass the site to sign()
 * ($tenantId, kept as `signed_tenant`) and checkRequest() refuses it
 * anywhere else. Parameter order and encoding do not matter: both sides
 * compare the query as PHP parses it.
 */
#[AsService]
final class UrlSigner
{
    public const SIGNATURE = 'signature';
    public const EXPIRES = 'expires';
    public const TENANT = 'signed_tenant';
    private const PURPOSE = 'url';

    private const MAX_TTL_SECONDS = 10 * 366 * 86400;

    /** @var non-empty-list<string>|null */
    private ?array $secrets = null;

    #[InjectAsReadonly(optional: true)]
    protected TenantContextStoreInterface $tenants;

    /** @param list<string> $previous */
    public static function withSecrets(#[\SensitiveParameter] string $current, #[\SensitiveParameter] array $previous = []): self
    {
        $signer = new self();
        $signer->secrets = [$current, ...$previous];

        return $signer;
    }

    /**
     * Sign a path (`/unsubscribe?list=news`) or an absolute URL. With a TTL the
     * link stops verifying that many seconds from now; with $tenantId only on
     * that site.
     */
    public function sign(string $url, ?int $ttlSeconds = null, ?int $now = null, ?string $tenantId = null): string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            throw new \InvalidArgumentException("Cannot sign '{$url}': not a URL.");
        }

        // The link keeps the query as written; only expires and signature are
        // replaced. Rebuilding it from parse_str() would rename `a.b` to `a_b`.
        $pairs = array_values(array_filter(
            explode('&', $parts['query'] ?? ''),
            static fn (string $pair): bool => $pair !== ''
                && !in_array(urldecode(explode('=', $pair, 2)[0]), [self::SIGNATURE, self::EXPIRES, self::TENANT], true),
        ));
        if ($tenantId !== null && trim($tenantId) !== '') {
            $pairs[] = self::TENANT . '=' . rawurlencode(trim($tenantId));
        }
        if ($ttlSeconds !== null) {
            if ($ttlSeconds < 1) {
                throw new \InvalidArgumentException('A signed URL needs a TTL of at least one second.');
            }
            // PHP_INT_MAX overflowed into a float (`expires=9.22E+18`), a link
            // that was expired from the start. A link for ever has no TTL.
            if ($ttlSeconds > self::MAX_TTL_SECONDS) {
                throw new \InvalidArgumentException('A signed URL TTL is at most ten years; leave it out for a link that does not expire.');
            }
            $pairs[] = self::EXPIRES . '=' . (($now ?? time()) + $ttlSeconds);
        }

        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        parse_str(implode('&', $pairs), $query);
        $pairs[] = self::SIGNATURE . '=' . $this->signature($this->secrets()[0], $path, $query);

        $prefix = isset($parts['host'])
            ? ($parts['scheme'] ?? 'https') . '://' . (isset($parts['user']) ? $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@' : '') . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : '';

        return $prefix . $path . '?' . implode('&', $pairs) . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    public function check(string $path, string $queryString, ?int $now = null): SignatureCheck
    {
        parse_str($queryString, $query);
        $given = $query[self::SIGNATURE] ?? null;
        unset($query[self::SIGNATURE]);
        if (!is_string($given) || $given === '') {
            return SignatureCheck::Invalid;
        }

        $path = $path === '' ? '/' : $path;
        $signed = false;
        foreach ($this->secrets() as $secret) {
            if (hash_equals($this->signature($secret, $path, $query), $given)) {
                $signed = true;
                break;
            }
        }
        if (!$signed) {
            return SignatureCheck::Invalid;
        }

        $expires = $query[self::EXPIRES] ?? null;
        if ($expires !== null && (!is_string($expires) || !ctype_digit($expires) || (int) $expires <= ($now ?? time()))) {
            return SignatureCheck::Expired;
        }

        return SignatureCheck::Valid;
    }

    /**
     * The path the visitor asked for (locale prefix included) and its query,
     * and a link made for one site (`signed_tenant`) only on that site.
     */
    public function checkRequest(Request $request, ?int $now = null): SignatureCheck
    {
        $check = $this->check($request->getServedPath(), $request->getQueryString(), $now);
        if ($check !== SignatureCheck::Valid) {
            return $check;
        }
        parse_str($request->getQueryString(), $query);
        $site = $query[self::TENANT] ?? null;
        if ($site === null) {
            return $check;
        }
        $current = isset($this->tenants) ? TenantContextAccess::tenantIdOrDefault($this->tenants->tryGet()) : 'default';

        return is_string($site) && $site === $current ? $check : SignatureCheck::Invalid;
    }

    /** @param array<array-key, mixed> $query */
    private function signature(#[\SensitiveParameter] string $secret, string $path, array $query): string
    {
        // The path as the router matches it: raw, never decoded. Routing tells
        // `/files/%61dmin` from `/files/admin`, `a%2Fb` from `a/b` and from
        // `a%2fb`, so a signature for one that verified another let a link
        // open a route it was not made for. Only what a client must escape is
        // encoded (as a browser sends it, upper hex), so `/files/a b` signs as
        // the `/files/a%20b` it arrives as; every escape already there is kept.
        $canonicalPath = (string) preg_replace_callback(
            "~[^A-Za-z0-9\\-._\\~!$&'()*+,;=:@/%]~",
            static fn (array $byte): string => sprintf('%%%02X', ord($byte[0])),
            $path,
        );
        $mac = hash_hmac('sha256', $canonicalPath . '?' . self::canonicalQuery($query), AppSecret::derive($secret, self::PURPOSE), true);

        return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }

    /** @param array<array-key, mixed> $query */
    private static function canonicalQuery(array $query): string
    {
        /**
         * Keys sorted at every level, as the signature is made over them.
         *
         * @param array<array-key, mixed> $value
         * @return array<array-key, mixed>
         */
        $sort = static function (array $value) use (&$sort): array {
            ksort($value, SORT_STRING);
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $sort($item);
                }
            }

            return $value;
        };
        $query = $sort($query);

        return http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return non-empty-list<string> */
    private function secrets(): array
    {
        return $this->secrets ?? [AppSecret::current(), ...AppSecret::previous()];
    }
}
