<?php

declare(strict_types=1);

namespace Semitexa\Core\Server;

use Semitexa\Core\Support\Row;
use JsonException;
use Semitexa\Core\Application;
use Semitexa\Core\Container\ContainerFactory;
use Semitexa\Core\Environment;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\ErrorHandler;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Http\StrictTransportSecurity;
use Semitexa\Core\Http\SwooleResponseEmitter;
use Semitexa\Core\Console\Runtime\RuntimePidfile;
use Semitexa\Core\Request;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Discovery\NamedAttributeDiscovery;
use Semitexa\Core\Server\Lifecycle\ServerLifecycleContext;
use Semitexa\Core\Server\Lifecycle\ServerBootstrapState;
use Semitexa\Core\Server\Lifecycle\ServerLifecycleInvoker;
use Semitexa\Core\Server\Lifecycle\ServerLifecyclePhase;
use Semitexa\Core\Server\Lifecycle\ServerLifecycleRegistry;
use Semitexa\Core\Session\SwooleSessionTableHolder;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Ssr\Application\Service\Asset\StaticAssetHandler;
use Swoole\Coroutine;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server;
use Swoole\Table;
class SwooleBootstrap
{
    private const COROUTINE_CONTEXT_KEY = '__semitexa_swoole_ctx';

    /** How long a request that reached a still-booting worker waits before a 503. */
    private const WORKER_BOOT_WAIT_SECONDS = 30.0;

    /** Swoole Table: integer column size in bytes (32-bit). */
    private const TABLE_COLUMN_INT_SIZE = 4;

    /** @return array{0: SwooleRequest, 1: SwooleResponse, 2: Server}|null */
    /**
     * The Swoole request/response bound to this coroutine, or null.
     *
     * The extension check lives HERE, not at the call sites. Two callers in
     * semitexa/ssr guarded this with `class_exists(SwooleBootstrap::class)`,
     * which asked the wrong question twice over: semitexa/core is a require of
     * that package, so the class is always there, and what they actually needed
     * to know was whether ext-swoole is loaded — because the line below calls
     * Coroutine::getCid() unguarded, and without the extension that is a fatal
     * rather than a null. Answered once, so every caller is covered rather than
     * the two that happened to think of it.
     *
     * The SHAPE is stated because callers destructure it — `[$request,
     * $response, $server]` — and a bare `?array` made every one of those three
     * `mixed`, so `$request->server` read as a property access on mixed in a
     * dozen files. It is written in exactly one place, the request handler
     * below.
     *
     * @return array{0: SwooleRequest, 1: SwooleResponse, 2: Server}|null
     */
    public static function getCurrentSwooleRequestResponse(): ?array
    {
        if (Coroutine::getCid() < 0) {
            return null;
        }

        $context = Coroutine::getContext()[self::COROUTINE_CONTEXT_KEY] ?? null;
        if (!is_array($context)
            || !($context[0] ?? null) instanceof SwooleRequest
            || !($context[1] ?? null) instanceof SwooleResponse
            || !($context[2] ?? null) instanceof Server) {
            return null;
        }

        return [$context[0], $context[1], $context[2]];
    }

    /**
     * Whether the calling coroutine is the one onRequest runs a request in —
     * which exits once the response is out. A child coroutine of a request,
     * and a standing one (a NATS consume loop, a timer), answer false.
     */
    public static function isRequestCoroutine(): bool
    {
        if (Coroutine::getCid() <= 0) {
            return false;
        }

        $context = Coroutine::getContext();

        return $context instanceof \ArrayObject && isset($context[self::COROUTINE_CONTEXT_KEY]);
    }

    public static function run(): void
    {
        $bootStartedAt = time(); // MasterLoadedFiles: a file touched after this may not be what the master loaded
        // Every worker builds its own container: one that cannot build fails the start here, not in
        // a respawn loop of workers (Fable's review of tk-master-loads-no-app-classes). Before the
        // hooks below: a hooked proc_open needs a coroutine.
        $buildFailure = ContainerBuildProbe::failure(\Semitexa\Core\Support\ProjectRoot::get());
        if ($buildFailure !== null) {
            fwrite(STDERR, "The container does not build, so no worker could start:\n{$buildFailure}\n");
            exit(1);
        }
        // Once, from the master, before any worker exists; to STDERR because outside dev
        // error_log goes to var/log/error.log, where nobody looks at a start. A warning,
        // not a refusal: a project that signs nothing runs without the secret.
        $secretWarning = \Semitexa\Core\Security\AppSecretStartWarning::current();
        if ($secretWarning !== null) {
            fwrite(STDERR, $secretWarning . "\n");
        }
        $env = Environment::create();
        $config = new ServerConfigurator($env);
        // A refusal, unlike the warning above: a server that cannot create its log file does not
        // fail, it hangs with every worker blocked inside Swoole's logger and writes nothing
        // (tk-root-owned-var-hangs-the-server). Before the hooks and before ErrorHandler, which
        // points error_log into the same directory.
        $unwritable = WritableDirectory::refusalExitCode(WritableDirectory::startPaths($config), STDERR, null, WritableDirectory::rotationProblem($config));
        if ($unwritable !== 0) {
            exit($unwritable);
        }
        // Hook all blocking PHP functions (PDO, streams, file I/O, sleep, etc.)
        // so they yield to other coroutines instead of blocking the worker.
        // Must be called before Server creation.
        \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

        ErrorHandler::configure($env);

        // Age out rotated logs here: the master process, before any worker exists,
        // is the one point that runs exactly once per boot. Doing it per worker
        // would have four processes racing to unlink the same files.
        if ($config->logRotation()->isEnabled()) {
            $config->logRetention()->prune();
        }

        $server = new Server($config->getHost(), $config->getPort());
        $server->set($config->getServerOptions());

        // Session storage table (worker-shared, per-session data)
        $sessionTable = new Table($env->swooleSessionTableSize);
        $sessionTable->column('data', Table::TYPE_STRING, $env->swooleSessionMaxBytes);
        $sessionTable->column('expires_at', Table::TYPE_INT, self::TABLE_COLUMN_INT_SIZE);
        $sessionTable->create();
        SwooleSessionTableHolder::setTable($sessionTable);

        // Allocated BEFORE start() so the shared table survives the fork: the manager
        // writes each crash, and the worker Swoole respawns in its place reads its own
        // history back. Created here rather than in a listener because a listener runs
        // inside the very worker whose boot we may need to distrust.
        $crashLoopBreaker = new WorkerCrashLoopBreaker($env->swooleWorkerNum);
        // Built here, before start(), so every worker forks its own copy: the drain it
        // reports on is the worker's own last few seconds and must not be shared.
        $drainReporter = new WorkerExitDrainReporter();
        $servedConnections = new ServedConnections();
        $workerRecycle = new WorkerRecycle($env->swooleMaxRequest, $env->swooleWorkerNum);
        $drain = new WorkerExitDrain(WorkerExitDrainPolicy::forMaxWaitTime(ServerConfigurator::maxWaitSeconds()), $drainReporter, $servedConnections);

        $corsHandler = new CorsHandler($env);
        // Read once at boot, not per request: it is a deployment setting, and
        // resolving it on every response would put an env lookup in the hot path
        // for a string that cannot change without a restart.
        $hstsHeader = StrictTransportSecurity::headerValue();
        $healthHandler = new HealthCheckHandler();
        $metricsHandler = new MetricsHandler($server);
        // The master builds no container and loads no application class: whatever it loads, every
        // worker inherits through the fork, and server:reload (which only respawns workers) could
        // never change it (tk-master-loads-no-app-classes). Each worker builds its own container.
        $moduleRegistry = new ModuleRegistry();
        $moduleRegistry->initialize();
        $staticAssetHandler = new StaticAssetHandler($moduleRegistry);
        $bootstrapState = new ServerBootstrapState();
        $lifecycleRegistry = new ServerLifecycleRegistry(new NamedAttributeDiscovery());
        $lifecycleInvoker = new ServerLifecycleInvoker($lifecycleRegistry);
        $bootstrapContext = new ServerLifecycleContext(
            server: $server,
            workerId: null,
            environment: $env,
            bootstrapState: $bootstrapState,
        );
        $lifecycleInvoker->invokePhase(ServerLifecyclePhase::PreStart, $bootstrapContext, false);
        // The class map the master walked stays here: each worker walks the tree again, so a class
        // added since the master started is found after server:reload.
        ClassDiscovery::resetSharedCache();

        $bootGate = new WorkerBootGate();

        $server->on(SwooleEvent::WorkerStart->value, function (Server $server, int $workerId) use ($bootstrapState, $lifecycleInvoker, $crashLoopBreaker, $bootGate) {
            // This callback yields (hooked file I/O, DB warm-up) and Swoole
            // dispatches requests to this worker while it does; they wait at
            // the gate until every lifecycle phase below has run.
            $bootGate->close();
            try {
                self::syncInheritedComposerAutoloader();
                Environment::syncEnvFromFiles();
                $workerEnv = Environment::create();
                $context = new ServerLifecycleContext(
                    server: $server,
                    workerId: $workerId,
                    environment: $workerEnv,
                    bootstrapState: $bootstrapState,
                    // The master builds no container: this is the worker's own, built here, and
                    // create() below returns the same one.
                    container: ContainerFactory::get(),
                    recentWorkerCrashes: $crashLoopBreaker->crashCount($workerId, time()),
                );
                $lifecycleInvoker->invokePhase(ServerLifecyclePhase::WorkerStartBeforeContainer, $context, false);
                ContainerFactory::create();
                // Switch to container-managed registry (uses container's ClassDiscovery,
                // avoiding duplicate attribute scanning).
                $containerRegistry = ContainerFactory::get()->get(ServerLifecycleRegistry::class);
                if ($containerRegistry instanceof ServerLifecycleRegistry) {
                    $lifecycleInvoker->setRegistry($containerRegistry);
                }
                $lifecycleInvoker->invokePhase(ServerLifecyclePhase::WorkerStartAfterContainer, $context, true);
                $lifecycleInvoker->invokePhase(ServerLifecyclePhase::WorkerStartAfterServerBindings, $context, true);
                $lifecycleInvoker->invokePhase(ServerLifecyclePhase::WorkerStartFinalize, $context, true);
            } finally {
                $bootGate->open();
            }
        });

        $server->on(SwooleEvent::WorkerExit->value, function (Server $server, int $workerId) use ($bootstrapState, $lifecycleInvoker, $drain) {
            $drain->pass($workerId, $server);

            $context = new ServerLifecycleContext(
                server: $server,
                workerId: $workerId,
                environment: Environment::create(),
                bootstrapState: $bootstrapState,
            );
            $lifecycleInvoker->invokePhase(ServerLifecyclePhase::WorkerExit, $context, true);
        });

        $server->on(SwooleEvent::WorkerStop->value, function (Server $server, int $workerId) use ($bootstrapState, $lifecycleInvoker, $drainReporter) {
            // The only hook that runs once the drain is actually over, so it is the only
            // place that can say what the episode cost. Printing the suppressed count is
            // what keeps the throttle honest: an operator can see what was withheld.
            $drainSummary = $drainReporter->summary(self::monotonicSeconds());
            if ($drainSummary !== null) {
                StaticLoggerBridge::warning(
                    'lifecycle',
                    'Worker exit drain finished with coroutines that refused cancellation',
                    ['worker_id' => $workerId] + $drainSummary,
                );
            }

            $context = new ServerLifecycleContext(
                server: $server,
                workerId: $workerId,
                environment: Environment::create(),
                bootstrapState: $bootstrapState,
            );
            $lifecycleInvoker->invokePhase(ServerLifecyclePhase::WorkerStop, $context, true);
        });

        $server->on(SwooleEvent::WorkerError->value, function (Server $server, int $workerId, int $workerPid, int $exitCode, int $signal) use ($bootstrapState, $lifecycleInvoker, $crashLoopBreaker) {
            ServerLifecycleFallbackLogger::logWorkerError($workerId, $workerPid, $exitCode, $signal);
            // This handler runs in the MANAGER, the one process that outlives every
            // worker and therefore the only one that can tell a repeat from a one-off.
            $crashes = $crashLoopBreaker->recordCrash($workerId, time());
            if (WorkerCrashLoopBreaker::shouldAlarm($crashes)) {
                ServerLifecycleFallbackLogger::logWorkerCrashLoop(
                    $workerId,
                    $crashes,
                    WorkerCrashLoopBreaker::WINDOW_SECONDS,
                );
            }
            $context = new ServerLifecycleContext(
                server: $server,
                workerId: $workerId,
                environment: Environment::create(),
                bootstrapState: $bootstrapState,
                workerPid: $workerPid,
                exitCode: $exitCode,
                signal: $signal,
                recentWorkerCrashes: $crashes,
            );
            $lifecycleInvoker->invokePhase(ServerLifecyclePhase::WorkerError, $context, false);
        });

        $server->on(SwooleEvent::Start->value, function (Server $server) use ($bootstrapState, $lifecycleInvoker) {
            // Write the identity cookie so server:reload / server:stop can verify the
            // pidfile PID before signalling; without this the PID can be recycled to
            // an unrelated process and the signal delivered to the wrong target.
            //
            // The cookie MUST align with Swoole's own pidfile (the `pid_file` config
            // option), because that is the PID the reload/stop verifier reads and the
            // target of SIGUSR1/SIGTERM. Using `$server->master_pid` drifts in the
            // Docker-PID-1 case: Swoole daemonises, the original process is stuck as
            // PID 1 (container init cannot exit), so Swoole treats PID 1 as manager
            // and the forked child as master. The pidfile is written pre-fork (PID 1),
            // but `$server->master_pid` is the post-fork child — they disagree and
            // verifyProcess rejects the signal.
            $projectRoot = \Semitexa\Core\Support\ProjectRoot::get();
            $pidfilePath = $projectRoot . '/var/run/semitexa.pid';
            $pidfilePid = 0;
            if (is_readable($pidfilePath)) {
                $pidfileRaw = @file_get_contents($pidfilePath);
                if ($pidfileRaw !== false) {
                    $pidfilePid = (int) trim($pidfileRaw);
                }
            }
            /** @var int $masterPid */
            $masterPid = $server->master_pid;
            $cookiePid = $pidfilePid > 0 ? $pidfilePid : $masterPid;

            $rawScript = $_SERVER['SCRIPT_FILENAME'] ?? '';
            $scriptPath = is_string($rawScript) ? $rawScript : '';

            RuntimePidfile::writeCookie(
                $projectRoot,
                $cookiePid,
                $scriptPath,
            );

            $context = new ServerLifecycleContext(
                server: $server,
                workerId: null,
                environment: Environment::create(),
                bootstrapState: $bootstrapState,
            );
            $lifecycleInvoker->invokePhase(ServerLifecyclePhase::Start, $context, false);
        });

        $server->on(SwooleEvent::Shutdown->value, function (Server $server) use ($bootstrapState, $lifecycleInvoker) {
            $context = new ServerLifecycleContext(
                server: $server,
                workerId: null,
                environment: Environment::create(),
                bootstrapState: $bootstrapState,
            );
            $lifecycleInvoker->invokePhase(ServerLifecyclePhase::Shutdown, $context, false);
        });

        $emitter = new SwooleResponseEmitter();

        $handleRequest = function (SwooleRequest $request, SwooleResponse $response) use ($emitter, $corsHandler, $healthHandler, $metricsHandler, $staticAssetHandler, $server, $hstsHeader, $bootGate): void {
            // Before every early return below, because HSTS has to be on the
            // boot-timeout 503, the static asset and the health check too — a browser that learns the
            // policy from one response applies it to the host, and a path that
            // omits it is a path that leaves the first plaintext request open.
            if ($hstsHeader !== null) {
                $response->header(StrictTransportSecurity::HEADER, $hstsHeader);
            }

            // A shadow host (tk-shadow-host-gate) names nothing: not Swoole in
            // Server, not the framework in an error page, a health check, an
            // asset or a CORS answer. Its requests take their own way below.
            // Read in the worker, per request: a host added to SHADOW_HOSTS
            // takes effect with server:reload, not only with a restart.
            $shadowHosts = ShadowHosts::fromEnvironment();
            $shadowHost = $shadowHosts->isEmpty() ? null : $shadowHosts->match(self::hostHeader($request));
            if ($shadowHost !== null) {
                $response->header('Server', ShadowResponses::serverHeader());
                // The host's prebuilt files (tk-shadow-static-per-host) need
                // no booted app: served before the boot gate, as before routes.
                if (ShadowStaticFiles::serve($request, $response, $shadowHost)) {
                    return;
                }
                if (!$bootGate->wait(self::WORKER_BOOT_WAIT_SECONDS)) {
                    $emitter->emit(ShadowResponses::status(503, $shadowHost, ['Retry-After' => '1']), $response, !RawResponse::isHead($request));

                    return;
                }
                self::handleShadowRequest($request, $response, $server, $emitter, $shadowHost);

                return;
            }

            if (!$bootGate->wait(self::WORKER_BOOT_WAIT_SECONDS)) {
                $response->status(HttpStatus::ServiceUnavailable->value);
                $response->header('Retry-After', '1');
                $response->header('Content-Type', 'text/plain');
                RawResponse::end($request, $response, 'Service Unavailable');

                return;
            }

            $sent = false;
            $ensureResponseSent = function () use ($request, $response, &$sent): void {
                if ($sent) {
                    return;
                }
                try {
                    @$response->status(HttpStatus::InternalServerError->value);
                    @$response->header('Content-Type', 'text/plain');
                    @RawResponse::end($request, $response, 'Internal Server Error');
                    $sent = true;
                } catch (\Throwable) {
                }
            };

            if ($healthHandler->handle($request, $response)) {
                return;
            }

            if ($metricsHandler->handle($request, $response)) {
                return;
            }

            if ($staticAssetHandler->handle($request, $response)) {
                return;
            }

            if ($corsHandler->handle($request, $response)) {
                return;
            }

            Coroutine::getContext()[self::COROUTINE_CONTEXT_KEY] = [$request, $response, $server];
            $app = null;
            $semitexaRequest = null;

            try {
                $app = new Application();
                $semitexaRequest = Request::create($request);
                $semitexaResponse = $app->handleRequest($semitexaRequest);

                $emitter->emit($semitexaResponse, $response, !$semitexaRequest->isMethod('HEAD'));
                $sent = true;
            } catch (\Throwable $e) {
                try {
                    $env = $app !== null ? $app->environment : Environment::create();
                    self::handleError($e, $response, $env, $semitexaRequest, $app);
                    $sent = true;
                } catch (\Throwable $inner) {
                    $ensureResponseSent();
                }
            } finally {
                unset(Coroutine::getContext()[self::COROUTINE_CONTEXT_KEY]);
                $app?->requestScopedContainer->reset();
                if (class_exists(\Semitexa\Ssr\Application\Service\Asset\AssetCollectorStore::class)) {
                    \Semitexa\Ssr\Application\Service\Asset\AssetCollectorStore::reset();
                }
                if (!$sent) {
                    $ensureResponseSent();
                }
            }
        };

        // Every request says it is in flight, so a worker that is leaving lets
        // it finish instead of cancelling it (WorkerExitDrainPolicy).
        $server->on(SwooleEvent::Request->value, static function (SwooleRequest $request, SwooleResponse $response) use ($handleRequest, $workerRecycle, $server): void {
            $cid = Row::asInt(Coroutine::getCid());
            $sessionId = Row::asInt($request->fd);
            $clientTold = $workerRecycle->arrived($sessionId);
            if ($clientTold) {
                $response->header('Connection', 'close');
            }
            if ($workerRecycle->dueToLeave()) {
                \Swoole\Timer::after(WorkerRecycle::LEAVE_AFTER_MS, static function () use ($server): void {
                    $server->stop();
                });
            }
            InFlightRequests::enter($cid);
            try {
                $handleRequest($request, $response);
            } finally {
                InFlightRequests::leave($cid);
                // A stream still writing is not over: it keeps its connection.
                if ($clientTold && !$response->isWritable()) {
                    \Swoole\Timer::after(WorkerRecycle::CLOSE_AFTER_MS, static function () use ($server, $sessionId): void {
                        if ($server->exist($sessionId)) {
                            $server->close($sessionId);
                        }
                    });
                }
            }
        });

        // On connect, not on the first request: a client accepted as the worker stops
        // never reaches a request, and the drain must still be able to close it.
        $server->on(SwooleEvent::Connect->value, static function (Server $server, int $sessionId) use ($servedConnections): void {
            $servedConnections->served($sessionId);
        });

        $server->on(SwooleEvent::Close->value, static function (Server $server, int $sessionId) use ($servedConnections, $workerRecycle): void {
            $servedConnections->closed($sessionId);
            $workerRecycle->closed($sessionId);
        });

        // What the master holds now, every worker inherits; server:reload reads this.
        if (!\Semitexa\Core\Console\Runtime\MasterLoadedFiles::record(\Semitexa\Core\Support\ProjectRoot::get(), get_included_files(), time(), $bootStartedAt)) {
            \Semitexa\Core\Log\StaticLoggerBridge::warning('server', 'Could not record the files the master loaded; server:reload will refuse until it can (run server:restart app).', []);
        }
        $server->start();
    }

    /**
     * Sync the inherited Composer ClassLoader with the latest files from vendor/composer.
     *
     * The reload command does not rebuild autoload itself; this hook keeps newly-forked workers
     * aligned with whatever autoload files are already present on disk after a restart or build.
     */
    private static function syncInheritedComposerAutoloader(): void
    {
        $composerDir = \Semitexa\Core\Support\ProjectRoot::get() . '/vendor/composer';
        $classMapFile = $composerDir . '/autoload_classmap.php';
        $psr4File = $composerDir . '/autoload_psr4.php';

        if (!is_file($classMapFile)) {
            return;
        }

        try {
            // `require` returns whatever the file returns — mixed, and an
            // empty or half-written map file returns `1`. Guarded so a bad
            // dump-autoload degrades to "no refresh" instead of a TypeError
            // inside worker startup.
            $freshClassMap = require $classMapFile;
            $freshPsr4 = is_file($psr4File) ? require $psr4File : [];
            // Both are `class/namespace => path(s)` maps; a dumped file that
            // is neither becomes empty rather than half-applied.
            $freshClassMap = self::stringMap(is_array($freshClassMap) ? $freshClassMap : []);
            $freshPsr4 = is_array($freshPsr4) ? Row::keyedByName($freshPsr4) : [];

            foreach (spl_autoload_functions() as $loader) {
                if (!is_array($loader) || !($loader[0] instanceof \Composer\Autoload\ClassLoader)) {
                    continue;
                }
                /** @var \Composer\Autoload\ClassLoader $classLoader */
                $classLoader = $loader[0];
                $classLoader->addClassMap($freshClassMap);
                foreach ($freshPsr4 as $namespace => $dirs) {
                    $classLoader->addPsr4($namespace, $dirs);
                }
                break;
            }
        } catch (\Throwable) {
            // Autoloader refresh is best-effort; never block worker startup.
        }
    }

    /**
     * @throws JsonException
     */
    private static function handleError(
        \Throwable $e,
        SwooleResponse $response,
        Environment $env,
        ?Request $request = null,
        ?Application $app = null,
    ): void
    {
        $errorResponse = self::buildFatalErrorResponse($e, $env, $request, $app);
        /** @var array<string, mixed> $headers */
        $headers = $errorResponse->getHeaders();

        $response->status($errorResponse->getStatusCode());
        self::emitResponseHeaders(
            $headers,
            static fn (string $header, mixed $value): mixed => call_user_func([$response, 'header'], $header, $value),
        );

        if ($request?->isMethod('HEAD') === true) {
            $response->end();

            return;
        }

        $response->end($errorResponse->getContent());
    }

    public static function buildFatalErrorResponse(
        \Throwable $e,
        Environment $env,
        ?Request $request = null,
        ?Application $app = null,
    ): HttpResponse {
        if ($app !== null && $request !== null) {
            try {
                $routeResponse = $app->renderErrorThrowable($e, $request);
                if ($routeResponse !== null) {
                    return $routeResponse;
                }
            } catch (\Throwable) {
                // Fatal recovery must degrade immediately to the safe renderer.
            }
        }

        return \Semitexa\Core\Http\ErrorRenderer::render($e, $request, $env->isDebug());
    }

    /**
     * @param array<string, mixed> $headers
     * @param \Closure(string, mixed): mixed $headerEmitter
     */
    private static function emitResponseHeaders(array $headers, \Closure $headerEmitter): void
    {
        foreach ($headers as $header => $value) {
            $headerEmitter($header, $value);
        }
    }

    /**
     * Where a coroutine is parked, as a compact frame trail for the exit log.
     *
     * Only ever called for a coroutine that refused cancellation, so the cost is
     * paid on the rare path that actually needs explaining. Best-effort by
     * design: introspection must never be the reason a worker fails to exit, so
     * any failure degrades to a placeholder rather than propagating.
     */
    /**
     * Seconds from a clock that only moves forward.
     *
     * The drain measures elapsed time and gates a re-alarm on it, and `microtime()` follows
     * the system clock — an NTP correction or a manual change mid-drain would produce
     * negative durations and could postpone the re-alarm by the size of the jump. `hrtime()`
     * has no absolute meaning, which is fine: nothing here reports a wall-clock instant,
     * only distances between two readings of the same clock.
     */
    private static function monotonicSeconds(): float
    {
        return \hrtime(true) / 1_000_000_000;
    }

    /**
     * A dumped classmap narrowed to the `class-string => path` shape composer
     * declares, dropping any entry that is not one.
     *
     * @param array<mixed> $map
     * @return array<string, string>
     */
    private static function stringMap(array $map): array
    {
        $out = [];
        foreach ($map as $key => $value) {
            if (is_string($value)) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }

    private static function hostHeader(SwooleRequest $request): ?string
    {
        $headers = $request->header;
        $host = is_array($headers) ? ($headers['host'] ?? null) : null;

        return is_string($host) ? $host : null;
    }

    /**
     * A request on a shadow host: the app's opted-in route, sessionless, its
     * response scrubbed of every header and cookie that names the framework;
     * any failure the plain 500 (ShadowResponses).
     */
    private static function handleShadowRequest(SwooleRequest $request, SwooleResponse $response, Server $server, SwooleResponseEmitter $emitter, string $host): void
    {
        $coroutineContext = Coroutine::getContext();
        if ($coroutineContext instanceof \ArrayObject) {
            $coroutineContext[self::COROUTINE_CONTEXT_KEY] = [$request, $response, $server];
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
                unset($coroutineContext[self::COROUTINE_CONTEXT_KEY]);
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
