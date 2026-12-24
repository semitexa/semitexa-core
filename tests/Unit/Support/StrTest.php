<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Support;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Support\Str;

final class StrTest extends TestCase
{
    #[Test]
    public function somebody_elses_text_comes_out_as_utf8_and_valid_text_as_it_was(): void
    {
        $markup = "<b> &amp; &lt; &#39; \"it's\" & \0\x7f\n";
        $texts = [
            'valid'                 => [$markup . 'їжак 😀 ' . "\u{FFFF}", $markup . 'їжак 😀 ' . "\u{FFFF}"],
            'empty'                 => ['', ''],
            'markup, a Latin-1 é'   => [$markup . "\xe9", $markup . "\u{FFFD}"],
            'windows-1251'          => ["550 \xcd\xe5\xf2", "550 \u{FFFD}\u{FFFD}\u{FFFD}"],
            'cut inside a letter'   => [substr('її', 0, 3), "ї\u{FFFD}"],
            'cut inside an emoji'   => [substr('a😀', 0, 4), "a\u{FFFD}"],
            'a byte that begins no character' => ["a\x80b", "a\u{FFFD}b"],
        ];

        self::assertSame(
            array_map(static fn (array $text): string => $text[1], $texts),
            array_map(static fn (array $text): string => Str::utf8($text[0]), $texts),
        );
    }

    /** What a column and json_encode() ask of it, over every kind of byte. */
    #[Test]
    public function any_bytes_can_be_stored_afterwards(): void
    {
        $refused = [];
        for ($first = 0; $first < 256; $first++) {
            foreach (['', 'a', "\x80", "\xbf\xbf", "\x9f\x98\x80", 'ї'] as $rest) {
                $text = Str::utf8("x" . chr($first) . $rest . 'y');
                if (json_decode(json_encode($text, JSON_THROW_ON_ERROR)) !== $text || $text[0] !== 'x' || $text[-1] !== 'y') {
                    $refused[] = bin2hex(chr($first) . $rest);
                }
            }
        }

        self::assertSame([], $refused);
    }

    #[Test]
    public function a_clip_counts_characters_and_ends_between_two(): void
    {
        $clipped = [];
        foreach (['їжак', 'a😀😀b', 'short', "\xe9t\xe9 d\xe9j\xe0"] as $text) {
            for ($characters = -1; $characters <= 6; $characters++) {
                $clipped[$text][$characters] = Str::clip($text, $characters);
            }
        }

        self::assertSame([
            'їжак'                      => [-1 => '', 0 => '', 1 => 'ї', 2 => 'їж', 3 => 'їжа', 4 => 'їжак', 5 => 'їжак', 6 => 'їжак'],
            'a😀😀b'                    => [-1 => '', 0 => '', 1 => 'a', 2 => 'a😀', 3 => 'a😀😀', 4 => 'a😀😀b', 5 => 'a😀😀b', 6 => 'a😀😀b'],
            'short'                     => [-1 => '', 0 => '', 1 => 's', 2 => 'sh', 3 => 'sho', 4 => 'shor', 5 => 'short', 6 => 'short'],
            "\xe9t\xe9 d\xe9j\xe0" => [-1 => '', 0 => '', 1 => "\u{FFFD}", 2 => "\u{FFFD}t", 3 => "\u{FFFD}t\u{FFFD}", 4 => "\u{FFFD}t\u{FFFD} ", 5 => "\u{FFFD}t\u{FFFD} d", 6 => "\u{FFFD}t\u{FFFD} d\u{FFFD}"],
        ], $clipped);
        self::assertSame(str_repeat('я', 200), Str::clip(str_repeat('я', 300), 200), 'the journal of a queue message');
        self::assertSame(["їжак\u{FFFD}", ''], [Str::clip("їжак\xe9", PHP_INT_MAX), Str::clip("їжак\xe9", PHP_INT_MIN)], 'the ends of what a limit can be');
        self::assertSame(70000, preg_match_all('/./us', Str::clip(str_repeat('😀', 80000), 70000)), 'past what a pattern can repeat');
    }
}
