<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\PrivateSoundingPath;

/** tk-guard-sensitive-path-public: /guard/profile was made public by hand, and nothing objected. */
final class PrivateSoundingPathTest extends TestCase
{
    /** @param list<string> $methods */
    #[Test]
    #[TestWith(['/guard/profile', ['GET'], 'profile'])]
    #[TestWith(['/Admin', ['get', 'POST'], 'admin'])]
    #[TestWith(['/shop/{shop}/settings/mail', ['GET'], 'settings'])]
    public function a_public_page_on_such_a_path_is_asked_why(string $path, array $methods, string $segment): void
    {
        $question = PrivateSoundingPath::questionTo($path, $methods, null);

        self::assertStringStartsWith("{$path} is public, and \"{$segment}\" sounds like something for signed-in visitors.", (string) $question);
        self::assertStringContainsString('#[AsProtectedPayload]', (string) $question);
        self::assertStringContainsString('reason:', (string) $question);
        self::assertSame($question, PrivateSoundingPath::questionTo($path, $methods, '  '), 'blanks are no reason');
        self::assertNull(PrivateSoundingPath::questionTo($path, $methods, 'The page a returning visitor signs in on.'));
    }

    /** @param list<string> $methods */
    #[Test]
    #[TestWith(['/pricing', ['GET'], 'nothing private'])]
    #[TestWith(['/admin-guide', ['GET'], 'a word of its own'])]
    #[TestWith(['/users/{account}', ['GET'], 'the name of a parameter'])]
    #[TestWith(['/account/new', ['POST'], 'a form is sent there, not read'])]
    #[TestWith(['/', ['GET'], 'the first page'])]
    public function another_is_not(string $path, array $methods, string $why): void
    {
        self::assertNull(PrivateSoundingPath::questionTo($path, $methods, null), $why);
    }
}
