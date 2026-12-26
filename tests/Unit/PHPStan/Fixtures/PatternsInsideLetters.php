<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures;

/** Patterns as they were found in the framework, and the ones that are right. */
final class PatternsInsideLetters
{
    private const LINE_END = '/\R/';

    public function flagged(string $text): void
    {
        preg_split('/\R/', $text);
        preg_match('/\A---\R(.*?)\R---/s', $text);
        preg_match_all('~^---\h*$~m', $text);
        preg_replace(['/a/', '/\v+/'], ' ', $text);
        preg_replace_callback_array(['/[^\H]x/' => static fn (array $m): string => $m[0]], $text);
        preg_grep(self::LINE_END, [$text]);
        \preg_split('{\V\R}i', $text);
        preg_split("/\\R/", $text);
        preg_filter('/\Qa\E\R/', '', $text);
        preg_match(subject: $text, pattern: '/a\hb/');
        preg_split('/(*BSR_ANYCRLF)(*BSR_UNICODE)\R/', $text);
        preg_split('/(?#\Q)\R/', $text);
        preg_split("/a # \\Q\n\\R/x", $text);
        preg_split('/[#]\R/x', $text);
    }

    public function silent(string $text, string $pattern): void
    {
        preg_split('/\R/u', $text);
        preg_split('/\r\n|\n|\r/', $text);
        preg_split('/(*BSR_ANYCRLF)\R/', $text);
        preg_match('/^---[ \t]*$/m', $text);
        preg_match('/a\\\\R/', $text);
        preg_match('/\Q\R\E/', $text);
        preg_match($pattern, $text);
        preg_quote('\R');
        explode('\R', $text);
        preg_match('/(*BSR_ANYCRLF)\R\s/iu', $text);
        array_map(preg_quote(...), [$text]);
        preg_split('/(*UTF)\R/', $text);
        preg_split(' ~(*UTF8)(*UCP)\h~', $text);
        preg_split('/(*UCP)(*LIMIT_MATCH=99)(*BSR_ANYCRLF)\R/', $text);
        preg_split('/(?#\R)a/', $text);
        preg_split("/a # \\R\n/x", $text);
        preg_split('/(\R/', $text);
        preg_replace(...['/a/', '/\R/', $text]);
    }

    public function mixed(string $text, bool $unicode): void
    {
        preg_split($unicode ? '/\R/u' : '/\R/', $text);
        preg_match('/(*BSR_ANYCRLF)\R\h/', $text);
    }
}
