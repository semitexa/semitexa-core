<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\PayloadHydrator;
use Semitexa\Core\RequestFactory;

/**
 * A setter parameter marked #[\SensitiveParameter] never takes its value from
 * the query string (idea-post-payload-ignores-query-for-body-fields): a URL
 * lands in access logs, browser history and Referer headers.
 */
final class PayloadHydratorSensitiveQueryTest extends TestCase
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     */
    private static function hydrate(array $query, array $post = [], string $method = 'POST'): HydratorSensitiveFixturePayload
    {
        $request = RequestFactory::fromArray([
            'method' => $method,
            'uri' => '/sign-in',
            'query' => $query,
            'post' => $post,
        ]);
        $dto = new HydratorSensitiveFixturePayload();
        PayloadHydrator::hydrate($dto, $request);

        return $dto;
    }

    #[Test]
    public function a_password_in_the_query_string_is_not_taken(): void
    {
        $dto = self::hydrate(['email' => 'a@example.test', 'password' => 'x']);

        self::assertSame('', $dto->password);
        self::assertSame('a@example.test', $dto->email, 'an ordinary field still reads the query');
    }

    #[Test]
    public function a_get_request_does_not_take_it_from_the_query_either(): void
    {
        self::assertSame('', self::hydrate(['password' => 'x'], [], 'GET')->password);
    }

    #[Test]
    public function the_body_still_fills_a_sensitive_field_and_wins_over_the_query(): void
    {
        self::assertSame('from-body', self::hydrate([], ['password' => 'from-body'])->password);
        self::assertSame('from-body', self::hydrate(['password' => 'from-query'], ['password' => 'from-body'])->password);
    }
}

final class HydratorSensitiveFixturePayload
{
    public string $email = '';

    public string $password = '';

    public function setEmail(string $email): void
    {
        $this->email = $email;
    }

    public function setPassword(#[\SensitiveParameter] string $password): void
    {
        $this->password = $password;
    }
}
