<?php

declare(strict_types=1);

namespace Semitexa\Core;

use Semitexa\Core\Discovery\SealedCodeMap;
use Semitexa\Core\Server\SwooleLogRetention;

use Semitexa\Core\Support\EnvFileCache;
use Semitexa\Core\Support\ProjectRoot;

/**
 * Immutable Environment configuration handler
 */
readonly class Environment
{
    public function __construct(
        public string $appEnv,
        public bool $appDebug,
        public string $appName,
        public string $appHost,
        public int $appPort,
        public int $swoolePort,
        public int $swooleSsePort,
        public string $swooleHost,
        public int $swooleWorkerNum,
        public int $swooleMaxRequest,
        public int $swooleMaxCoroutine,
        public string $swooleLogFile,
        public int $swooleLogLevel,
        public int $swooleSessionTableSize,
        public int $swooleSessionMaxBytes,
        public int $swooleSseWorkerTableSize,
        public int $swooleSseDeliverTableSize,
        public int $swooleSsePayloadMaxBytes,
        public string $corsAllowOrigin,
        public string $corsAllowMethods,
        public string $corsAllowHeaders,
        public bool $corsAllowCredentials,
        public int $redisPoolSize = 16,
        // Appended with defaults rather than slotted in beside the other swoole*
        // log settings: Environment is public and constructed positionally by
        // consumer code, so inserting in the middle silently reassigns every
        // argument after it.
        public string $swooleLogRotation = 'daily',
        public int $swooleLogRetentionDays = 14,
        // The largest request Swoole accepts (its package_max_length). Uploads
        // ride a request, so this is also the ceiling of every upload field.
        public int $swoolePackageMaxLength = self::DEFAULT_PACKAGE_MAX_LENGTH,
    ) {}

    /**
     * 32 MiB. Swoole's own default (2 MiB) is smaller than one photo from a
     * phone camera, and a request over it is refused before PHP sees it: the
     * visitor's upload simply never arrives (apartmens, 2026-10-06).
     */
    public const DEFAULT_PACKAGE_MAX_LENGTH = 33_554_432;

    /** Below this an ordinary form post or HUG call no longer fits. */
    public const MIN_PACKAGE_MAX_LENGTH = 65_536;

    /**
     * The largest request this server accepts (SWOOLE_PACKAGE_MAX_LENGTH, or
     * the default), read where no Environment instance is at hand: the page
     * head tells the browser, and upload fields cap themselves below it.
     */
    public static function requestLimit(): int
    {
        $configured = self::getEnvValue('SWOOLE_PACKAGE_MAX_LENGTH');

        return $configured === null || $configured === ''
            ? self::DEFAULT_PACKAGE_MAX_LENGTH
            : self::parsePackageMaxLength($configured);
    }

    public static function create(): self
    {
        $fileEnv = self::loadEnv();

        // The process environment first, then .env over .env.default, then the
        // default: always a string, so every value below is read from text.
        $get = static function (string $key, string $default) use ($fileEnv): string {
            $value = getenv($key);

            return $value !== false ? $value : ($fileEnv[$key] ?? $default);
        };

        $redisPoolSize = self::parsePositiveInt($get('REDIS_POOL_SIZE', '16'), 'REDIS_POOL_SIZE');
        $logRetention = $get('SWOOLE_LOG_RETENTION_DAYS', '14');

        return new self(
            appEnv: $get('APP_ENV', 'prod'),
            appDebug: filter_var($get('APP_DEBUG', '0'), FILTER_VALIDATE_BOOLEAN),
            appName: $get('APP_NAME', 'Semitexa Framework'),
            appHost: $get('APP_HOST', 'localhost'),
            appPort: (int) $get('APP_PORT', '8000'),
            swoolePort: (int) $get('SWOOLE_PORT', '9502'),
            swooleSsePort: (int) $get('SWOOLE_SSE_PORT', '9503'),
            swooleHost: $get('SWOOLE_HOST', '0.0.0.0'),
            swooleWorkerNum: (int) $get('SWOOLE_WORKER_NUM', '4'),
            swooleMaxRequest: (int) $get('SWOOLE_MAX_REQUEST', '10000'),
            swooleMaxCoroutine: (int) $get('SWOOLE_MAX_COROUTINE', '100000'),
            swooleLogFile: $get('SWOOLE_LOG_FILE', 'var/log/swoole.log'),
            swooleLogLevel: (int) $get('SWOOLE_LOG_LEVEL', '1'),
            // Defaults chosen so an untended install cannot fill its disk: without
            // rotation swoole.log simply grows forever (a release clone reached 47MB
            // across 2.5 months), and rotation without retention only slices it.
            swooleSessionTableSize: (int) $get('SWOOLE_SESSION_TABLE_SIZE', '4096'),
            swooleSessionMaxBytes: (int) $get('SWOOLE_SESSION_MAX_BYTES', '65535'),
            swooleSseWorkerTableSize: (int) $get('SWOOLE_SSE_WORKER_TABLE_SIZE', '4096'),
            swooleSseDeliverTableSize: (int) $get('SWOOLE_SSE_DELIVER_TABLE_SIZE', '8192'),
            swooleSsePayloadMaxBytes: (int) $get('SWOOLE_SSE_PAYLOAD_MAX_BYTES', '65535'),
            corsAllowOrigin: $get('CORS_ALLOW_ORIGIN', '*'),
            corsAllowMethods: $get('CORS_ALLOW_METHODS', 'GET, POST, PUT, DELETE, OPTIONS'),
            corsAllowHeaders: $get('CORS_ALLOW_HEADERS', 'Content-Type, Authorization'),
            corsAllowCredentials: filter_var($get('CORS_ALLOW_CREDENTIALS', '0'), FILTER_VALIDATE_BOOLEAN),
            redisPoolSize: $redisPoolSize,
            swooleLogRotation: $get('SWOOLE_LOG_ROTATION', 'daily'),
            swooleLogRetentionDays: SwooleLogRetention::daysFromEnv($logRetention),
            swoolePackageMaxLength: self::parsePackageMaxLength($get('SWOOLE_PACKAGE_MAX_LENGTH', (string) self::DEFAULT_PACKAGE_MAX_LENGTH)),
        );
    }

    /**
     * SWOOLE_PACKAGE_MAX_LENGTH, in bytes. A value Swoole would take but that
     * breaks every POST (under 64 KiB) is refused at boot rather than
     * discovered as dropped connections.
     */
    public static function parsePackageMaxLength(mixed $value): int
    {
        $bytes = self::parsePositiveInt($value, 'SWOOLE_PACKAGE_MAX_LENGTH');
        if ($bytes < self::MIN_PACKAGE_MAX_LENGTH) {
            throw new \InvalidArgumentException(sprintf('SWOOLE_PACKAGE_MAX_LENGTH must be at least %d bytes', self::MIN_PACKAGE_MAX_LENGTH));
        }

        return $bytes;
    }

    /** @return array<string, string> */
    private static function loadEnv(): array
    {
        $env = [];
        $root = ProjectRoot::get();

        $envDefaultFile = $root . '/.env.default';
        if (is_file($envDefaultFile)) {
            $env = array_merge($env, self::parseEnvFile($envDefaultFile));
        }

        $envFile = $root . '/.env';
        if (is_file($envFile)) {
            $env = array_merge($env, self::parseEnvFile($envFile));
        }

        return $env;
    }

    /** @return array<string, string> */
    private static function parseEnvFile(string $file): array
    {
        $env = [];
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            return [];
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue; // Blank, comment (indented ones too), or not an assignment
            }

            [$key, $raw] = explode('=', $line, 2);
            // `export KEY=value` keeps a file usable with `source` as well.
            $key = trim((string) preg_replace('/^export\s+/', '', trim($key)));
            if ($key === '') {
                continue;
            }

            $env[$key] = self::parseEnvValue($raw);
        }

        return $env;
    }

    /**
     * dotenv conventions: a quoted value runs to its closing quote (so `#`
     * inside it is data, and anything after it is ignored); an unquoted value
     * ends at a `#` preceded by whitespace, so `URL=https://x # note` is the
     * URL alone while `COLOR=#fff` keeps its hash. Double quotes allow \" and
     * \\ escapes; single quotes are literal.
     */
    private static function parseEnvValue(string $raw): string
    {
        $value = ltrim($raw);
        $quote = $value[0] ?? '';

        if ($quote === '"' || $quote === "'") {
            $end = 1;
            $length = strlen($value);
            while ($end < $length && $value[$end] !== $quote) {
                $end += ($quote === '"' && $value[$end] === '\\') ? 2 : 1;
            }
            if ($end < $length) {
                $inner = substr($value, 1, $end - 1);

                return $quote === '"' ? strtr($inner, ['\\"' => '"', '\\\\' => '\\']) : $inner;
            }
            // No closing quote: fall through and treat it as unquoted text.
        }

        return trim((string) preg_replace('/\s#.*$/', '', $raw));
    }

    private static function parsePositiveInt(mixed $value, string $name): int
    {
        if (!is_scalar($value) || preg_match('/^[1-9]\d*$/', (string) $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('%s must be a positive integer', $name));
        }

        return (int) $value;
    }

    public function get(string $key, string $default = ''): string
    {
        return match($key) {
            'APP_ENV' => $this->appEnv,
            'APP_DEBUG' => $this->appDebug ? '1' : '0',
            'APP_NAME' => $this->appName,
            'APP_HOST' => $this->appHost,
            'APP_PORT' => (string) $this->appPort,
            'SWOOLE_PORT' => (string) $this->swoolePort,
            'SWOOLE_HOST' => $this->swooleHost,
            'SWOOLE_WORKER_NUM' => (string) $this->swooleWorkerNum,
            'SWOOLE_MAX_REQUEST' => (string) $this->swooleMaxRequest,
            'SWOOLE_MAX_COROUTINE' => (string) $this->swooleMaxCoroutine,
            'SWOOLE_LOG_FILE' => $this->swooleLogFile,
            'SWOOLE_LOG_LEVEL' => (string) $this->swooleLogLevel,
            'SWOOLE_LOG_ROTATION' => $this->swooleLogRotation,
            'SWOOLE_LOG_RETENTION_DAYS' => (string) $this->swooleLogRetentionDays,
            'SWOOLE_SESSION_TABLE_SIZE' => (string) $this->swooleSessionTableSize,
            'SWOOLE_SESSION_MAX_BYTES' => (string) $this->swooleSessionMaxBytes,
            'SWOOLE_SSE_WORKER_TABLE_SIZE' => (string) $this->swooleSseWorkerTableSize,
            'SWOOLE_SSE_DELIVER_TABLE_SIZE' => (string) $this->swooleSseDeliverTableSize,
            'SWOOLE_SSE_PAYLOAD_MAX_BYTES' => (string) $this->swooleSsePayloadMaxBytes,
            'CORS_ALLOW_ORIGIN' => $this->corsAllowOrigin,
            'CORS_ALLOW_METHODS' => $this->corsAllowMethods,
            'CORS_ALLOW_HEADERS' => $this->corsAllowHeaders,
            'CORS_ALLOW_CREDENTIALS' => $this->corsAllowCredentials ? '1' : '0',
            'REDIS_POOL_SIZE' => (string) $this->redisPoolSize,
            'SWOOLE_PACKAGE_MAX_LENGTH' => (string) $this->swoolePackageMaxLength,
            default => $default
        };
    }

    public function isDev(): bool
    {
        return $this->appEnv === 'dev';
    }

    /**
     * A Cloud preview (APP_ENV=preview): never prod, never dev. Dev surfaces stay closed, and
     * nothing leaves the process (SandboxGuard).
     */
    public function isPreview(): bool
    {
        return $this->appEnv === 'preview';
    }

    public function isDebug(): bool
    {
        return $this->appDebug;
    }

    /**
     * Get any environment variable value (not just predefined ones).
     * Checks getenv() first, then cached .env.default/.env values.
     * The .env file cache is parsed once per worker and reused across requests.
     *
     * @param string $key Environment variable name
     * @param string|null $default Default value if not found
     * @return string|null
     */
    public static function getEnvValue(string $key, ?string $default = null): ?string
    {
        // 1. Process env (populated by syncEnvFromFiles() at WorkerStart)
        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }

        // 2. Cached .env file values (parsed once per worker)
        $cache = EnvFileCache::values(static fn (): array => self::loadEnv());
        if (isset($cache[$key])) {
            return $cache[$key];
        }

        return $default;
    }

    /**
     * Load .env.default and .env into getenv() / $_ENV / $_SERVER.
     * Call from Swoole WorkerStart so workers have DB_*, etc. (fork may not inherit env in some setups).
     * Variables already set in the process env (e.g. by Docker) are not overwritten, so compose overrides win.
     */
    public static function syncEnvFromFiles(): void
    {
        self::promoteFileValues(self::loadEnv());
    }

    /**
     * Keys only whoever starts the process may set, never a project file: a preview's egress
     * grant must not come from the project it sandboxes (review, core#330), and that the code is
     * sealed is true of an image, not of a project (core#344).
     */
    public const OPERATOR_ONLY_KEYS = ['PREVIEW_ALLOWED_HOSTS', SealedCodeMap::ENV];

    /**
     * Copy env-file values into the process environment, leaving what is already set and the
     * operator-only keys alone.
     *
     * @internal public for its test; call syncEnvFromFiles()
     * @param array<string, string> $env
     */
    public static function promoteFileValues(array $env): void
    {
        foreach ($env as $key => $value) {
            if (getenv($key) !== false || in_array($key, self::OPERATOR_ONLY_KEYS, true)) {
                continue; // Preserve container/system env (e.g. DB_PORT=3306 in Docker)
            }
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }
}
