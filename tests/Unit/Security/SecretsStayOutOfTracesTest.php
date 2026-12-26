<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\CurlHttpClient;
use Semitexa\Core\Http\Client\FakeHttpClient;
use Semitexa\Core\Http\Client\HttpCallOptions;
use Semitexa\Core\Http\Client\HttpClientInterface;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpResponse;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Core\Security\AppSecret;
use Semitexa\Core\Security\AppSecretDoctorCheck;
use Semitexa\Core\Security\AppSecretStartWarning;
use Semitexa\Core\Security\EncrypterInterface;
use Semitexa\Core\Security\SodiumEncrypter;
use Semitexa\Core\Security\UrlSigner;

/**
 * An exception's trace holds what every call was given, and a log, an error page or an error tracker can show it. The
 * app image keeps it (zend.exception_ignore_args=0), and an exception thrown below encrypt() or send() then brought a
 * password, the application's secret or a provider's key along.
 */
final class SecretsStayOutOfTracesTest extends TestCase
{
    private const string TEXT = 'made-up-text';
    private const string KEY = 'made-up-key';

    #[Test]
    public function a_text_that_could_not_be_encrypted_is_not_in_the_trace(): void
    {
        $before = ['APP_ENV' => getenv('APP_ENV'), 'APP_SECRET' => getenv('APP_SECRET')];
        putenv('APP_ENV=prod');
        putenv('APP_SECRET=');
        try {
            $trace = self::traceOf(static fn (): string => (new SodiumEncrypter())->encrypt(self::TEXT, 'cookie:cart'), \LogicException::class);
        } finally {
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        self::assertStringContainsString('cookie:cart', $trace, 'what is no secret is still there to read');
        self::assertSame([1, 0], [substr_count($trace, 'SensitiveParameterValue'), substr_count($trace, self::TEXT)]);
    }

    /** No one listens on the port: the call fails in the connection, below everything that was handed the request. */
    #[Test]
    public function a_request_that_failed_is_not_in_the_trace(): void
    {
        $url = 'http://127.0.0.1:1/v1/messages';
        $calls = [
            'get' => static fn (HttpClientInterface $http): HttpResponse => $http->get($url, ['x-api-key' => self::KEY]),
            'postJson' => static fn (HttpClientInterface $http): HttpResponse => $http->postJson($url, ['text' => self::TEXT], ['x-api-key' => self::KEY]),
            'postForm' => static fn (HttpClientInterface $http): HttpResponse => $http->postForm($url, ['text' => self::TEXT], ['x-api-key' => self::KEY]),
            'send' => static fn (HttpClientInterface $http): HttpResponse => $http->send(HttpRequest::make('POST', $url)->withHeader('x-api-key', self::KEY)->withBody(self::TEXT)),
        ];
        $shown = array_map(static fn (\Closure $call): string => self::traceOf(static fn (): HttpResponse => $call(new CurlHttpClient()), HttpTransportException::class), $calls);

        self::assertSame($calls, array_filter($calls, static fn (string $name): bool => str_contains($shown[$name], $name) && str_contains($shown[$name], 'SensitiveParameterValue'), ARRAY_FILTER_USE_KEY));
        self::assertSame([], array_filter($shown, static fn (string $trace): bool => str_contains($trace, self::KEY) || str_contains($trace, self::TEXT)));
    }

    /** PHP's own functions mark nothing: what curl and json_encode() are given stands in the trace of what they throw. */
    #[Test]
    public function a_request_that_could_not_be_made_is_not_in_the_trace(): void
    {
        $headers = ['x-api-key' => self::KEY];
        $played = new FakeHttpClient();
        $shown = [
            'an address curl does not take' => self::traceOf(static fn (): HttpResponse => (new CurlHttpClient())->send(HttpRequest::make('POST', "http://127.0.0.1:1/\0")->withHeaders($headers)->withBody(self::TEXT)), HttpTransportException::class),
            'a body that is no JSON' => self::traceOf(static fn (): HttpResponse => (new CurlHttpClient())->postJson('http://127.0.0.1:1/', [self::TEXT, "\xFF"], $headers), \JsonException::class),
            'the same, played' => self::traceOf(static fn (): HttpResponse => $played->postJson('http://127.0.0.1:1/', [self::TEXT, "\xFF"], $headers), \JsonException::class),
        ];

        self::assertSame(array_keys($shown), array_keys(array_filter($shown, static fn (string $trace): bool => str_contains($trace, 'SensitiveParameterValue'))));
        self::assertSame([], array_filter($shown, static fn (string $trace): bool => str_contains($trace, self::KEY) || str_contains($trace, self::TEXT)));
        self::assertSame([], $played->recorded(), 'a request without its body is not sent');
    }

    /** What the calls above do not reach: a function added later that is given a secret, or a request, has to say so too. */
    #[Test]
    public function whatever_is_given_a_secret_is_marked(): void
    {
        $secret = ['secret', 'plaintext', 'current', 'previous', 'headers', 'body', 'fields', 'value', 'values'];
        $marked = $plain = [];
        $given = [
            AppSecret::class, AppSecretDoctorCheck::class, AppSecretStartWarning::class, EncrypterInterface::class, SodiumEncrypter::class, UrlSigner::class,
            HttpRequest::class, HttpClientInterface::class, CurlHttpClient::class, FakeHttpClient::class,
        ];
        foreach ($given as $class) {
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                foreach ($method->getParameters() as $parameter) {
                    $name = $method->class . '::' . $method->name . '($' . $parameter->name . ')';
                    if ($parameter->getAttributes(\SensitiveParameter::class) !== []) {
                        $marked[] = $name;
                    } elseif (\in_array($parameter->name, $secret, true) || (string) $parameter->getType() === HttpRequest::class) {
                        $plain[] = $name;
                    }
                }
            }
        }

        self::assertSame([], $plain);
        self::assertContains(AppSecret::class . '::derive($secret)', $marked);
        self::assertContains(UrlSigner::class . '::signature($secret)', $marked);
    }

    /**
     * What the trace says of the calls below this test, and of what the exception was made of.
     *
     * @param class-string<\Throwable> $thrown
     */
    private static function traceOf(\Closure $failing, string $thrown): string
    {
        $before = (string) ini_set('zend.exception_ignore_args', '0');
        try {
            $failing();
        } catch (\Throwable $e) {
            self::assertInstanceOf($thrown, $e);
            $shown = '';
            for ($one = $e; $one !== null; $one = $one->getPrevious()) {
                $own = array_search(self::class, array_map(static fn (array $call): string => $call['class'] ?? '', $one->getTrace()), true);
                $shown .= print_r(\array_slice($one->getTrace(), 0, (int) $own), true);
            }

            return $shown;
        } finally {
            ini_set('zend.exception_ignore_args', $before);
        }

        self::fail('It did not fail.');
    }
}
