<?php

declare(strict_types=1);

namespace Semitexa\Core\Server;

use Semitexa\Core\Environment;
use Semitexa\Core\Http\HttpStatus;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;

readonly class CorsHandler
{
    public function __construct(private Environment $env) {}

    /**
     * Handle CORS headers. Returns true if the request was fully handled (preflight).
     */
    public function handle(SwooleRequest $request, SwooleResponse $response): bool
    {
        $origin = $request->header['origin'] ?? null;
        // A header sent twice arrives as an array. No browser sends two origins, so
        // whoever did gets no CORS answer.
        if (!is_string($origin)) {
            return false;
        }

        if (!$this->isAllowedOrigin($origin)) {
            return false;
        }

        $response->header('Access-Control-Allow-Origin', $this->resolveAllowOrigin($origin));
        $response->header('Vary', 'Origin');

        if ($this->env->corsAllowCredentials) {
            $response->header('Access-Control-Allow-Credentials', 'true');
        }

        // A CORS preflight is OPTIONS + Access-Control-Request-Method (the
        // fetch spec always sends that header on preflights). An explicit
        // application-level `fetch(url, {method: 'OPTIONS'})` carries Origin
        // but NOT Access-Control-Request-Method — it must fall through to
        // routing, where OptionsMetadataHandler serves the route contract.
        if (($request->server['request_method'] ?? '') === 'OPTIONS'
            && is_array($request->header)
            && isset($request->header['access-control-request-method'])
        ) {
            $response->header('Access-Control-Allow-Methods', $this->env->corsAllowMethods);
            $response->header('Access-Control-Allow-Headers', $this->env->corsAllowHeaders);
            $response->header('Access-Control-Max-Age', '7200');
            $response->status(HttpStatus::NoContent->value);
            $response->end();
            return true;
        }

        return false;
    }

    private function isAllowedOrigin(string $origin): bool
    {
        if ($this->env->corsAllowOrigin === '*') {
            // Security: never allow wildcard origin with credentials (VULN-003)
            // This prevents any website from making authenticated cross-origin requests
            if ($this->env->corsAllowCredentials) {
                return false;
            }
            return true;
        }

        $allowed = array_map('trim', explode(',', $this->env->corsAllowOrigin));
        return in_array($origin, $allowed, true);
    }

    private function resolveAllowOrigin(string $origin): string
    {
        if ($this->env->corsAllowOrigin === '*' && !$this->env->corsAllowCredentials) {
            return '*';
        }

        // When credentials are enabled or origin is in explicit list, echo back the specific origin
        return $origin;
    }
}
