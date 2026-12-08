<?php

declare(strict_types=1);

namespace Semitexa\Core\Server;

use Semitexa\Core\Application;
use Semitexa\Core\Http\SwooleResponseEmitter;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Request;
use Swoole\Coroutine;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server;

/**
 * A request on a shadow host (tk-shadow-host-gate), from SwooleBootstrap's
 * entry: the per-worker cap (ShadowCapacity), the host's prebuilt files
 * (ShadowStaticFiles), the boot gate, the modules' files at their neutral
 * paths (semitexa/ssr's /_/<id>/..., never /assets/<module>/), then the routes
 * the host serves, sessionless and scrubbed (Application::handleShadowRequest).
 */
final class ShadowRequestHandler
{
    public static function handle(
        SwooleRequest $request,
        SwooleResponse $response,
        Server $server,
        SwooleResponseEmitter $emitter,
        WorkerBootGate $bootGate,
        string $host,
        float $bootWaitSeconds,
        ?\Closure $moduleFiles = null,
    ): void {
        $response->header('Server', ShadowResponses::serverHeader());
        // Past SHADOW_MAX_CONCURRENT in this worker: the neutral 503, so a
        // flood on the public hosts leaves the console room.
        if (!ShadowCapacity::enter()) {
            $emitter->emit(ShadowResponses::status(503, $host, ['Retry-After' => '1']), $response, !RawResponse::isHead($request));

            return;
        }
        try {
            // The host's prebuilt files need no booted app: served before the
            // boot gate, as before routes.
            if (ShadowStaticFiles::serve($request, $response, $host)) {
                return;
            }
            if (!$bootGate->wait($bootWaitSeconds)) {
                $emitter->emit(ShadowResponses::status(503, $host, ['Retry-After' => '1']), $response, !RawResponse::isHead($request));

                return;
            }
            // After the gate: the aliases a module's files resolve through
            // are registered while the worker boots, and before them a page's
            // stylesheet would be the 404 (Fable on the first draft).
            if ($moduleFiles !== null && self::servedModuleFile($moduleFiles, $request, $response, $host)) {
                return;
            }
            self::serveRoutes($request, $response, $server, $emitter, $host);
        } finally {
            ShadowCapacity::leave();
        }
    }

    /**
     * What it does not serve falls through to the routes, whose answer to an
     * unknown path is the neutral 404; so does what it fails on, rather than
     * an error page of Swoole's or ours.
     *
     * @param \Closure(SwooleRequest, SwooleResponse): bool $moduleFiles
     */
    private static function servedModuleFile(\Closure $moduleFiles, SwooleRequest $request, SwooleResponse $response, string $host): bool
    {
        try {
            return $moduleFiles($request, $response) === true;
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Shadow host module file failed', [
                'host' => $host,
                'message' => $e->getMessage(),
                'exception' => $e::class,
            ]);

            return false;
        }
    }

    /**
     * A request on a shadow host: the app's opted-in route, sessionless, its
     * response scrubbed of every header and cookie that names the framework;
     * any failure the plain 500 (ShadowResponses).
     */
    private static function serveRoutes(SwooleRequest $request, SwooleResponse $response, Server $server, SwooleResponseEmitter $emitter, string $host): void
    {
        $coroutineContext = Coroutine::getContext();
        if ($coroutineContext instanceof \ArrayObject) {
            $coroutineContext[SwooleBootstrap::COROUTINE_CONTEXT_KEY] = [$request, $response, $server];
        }
        $app = null;
        $semitexaRequest = null;
        try {
            $app = new Application();
            $semitexaRequest = Request::create($request);
            $answer = ShadowResponses::scrub($app->handleShadowRequest($semitexaRequest, $host));
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Shadow host request failed', [
                'host' => $host,
                'message' => $e->getMessage(),
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $answer = ShadowResponses::status(500, $host);
        } finally {
            if ($coroutineContext instanceof \ArrayObject) {
                unset($coroutineContext[SwooleBootstrap::COROUTINE_CONTEXT_KEY]);
            }
            $app?->requestScopedContainer->reset();
            if (class_exists(\Semitexa\Ssr\Application\Service\Asset\AssetCollectorStore::class)) {
                \Semitexa\Ssr\Application\Service\Asset\AssetCollectorStore::reset();
            }
        }
        try {
            $emitter->emit($answer, $response, $semitexaRequest === null || !$semitexaRequest->isMethod('HEAD'));
        } catch (\Throwable) {
        }
    }
}
