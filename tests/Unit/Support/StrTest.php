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

    #[Test]
    public function an_excerpt_says_that_something_was_left_out(): void
    {
        $excerpts = [];
        foreach (['їжак', 'a😀😀b', "\xe9t\xe9"] as $text) {
            for ($characters = -1; $characters <= 5; $characters++) {
                $excerpts[$text][$characters] = Str::excerpt($text, $characters);
            }
        }

        self::assertSame([
            'їжак'         => [-1 => '', 0 => '', 1 => '…', 2 => 'ї…', 3 => 'їж…', 4 => 'їжак', 5 => 'їжак'],
            'a😀😀b'       => [-1 => '', 0 => '', 1 => '…', 2 => 'a…', 3 => 'a😀…', 4 => 'a😀😀b', 5 => 'a😀😀b'],
            "\xe9t\xe9" => [-1 => '', 0 => '', 1 => '…', 2 => "\u{FFFD}…", 3 => "\u{FFFD}t\u{FFFD}", 4 => "\u{FFFD}t\u{FFFD}", 5 => "\u{FFFD}t\u{FFFD}"],
        ], $excerpts);
        self::assertSame(['їжак', ''], [Str::excerpt('їжак', PHP_INT_MAX), Str::excerpt('їжак', PHP_INT_MIN)], 'the ends of what a limit can be');
    }

    #[Test]
    public function a_cut_counts_bytes_and_ends_between_two_characters(): void
    {
        $cut = [];
        foreach (['їa', 'a😀b', '€'] as $text) {
            for ($bytes = -1; $bytes <= 6; $bytes++) {
                $cut[$text][$bytes] = Str::cut($text, $bytes);
            }
        }

        self::assertSame([
            'їa'   => [-1 => '', 0 => '', 1 => '', 2 => 'ї', 3 => 'їa', 4 => 'їa', 5 => 'їa', 6 => 'їa'],
            'a😀b' => [-1 => '', 0 => '', 1 => 'a', 2 => 'a', 3 => 'a', 4 => 'a', 5 => 'a😀', 6 => 'a😀b'],
            '€'    => [-1 => '', 0 => '', 1 => '', 2 => '', 3 => '€', 4 => '€', 5 => '€', 6 => '€'],
        ], $cut);
        self::assertSame(['їжак', ''], [Str::cut('їжак', PHP_INT_MAX), Str::cut('їжак', PHP_INT_MIN)], 'the ends of what a limit can be');
    }

    /** No character crosses the limit, whatever its bytes look like: nothing before it is taken away. */
    #[Test]
    public function bytes_that_are_no_text_are_cut_where_the_limit_falls(): void
    {
        foreach ([[str_repeat("\x80", 9), 5], ["a\x80b", 1], ["ї\x80b", 2], ["\xf0\x9f\x98", 2], ["\xf0\x9f\x98b", 2], ["\xe2\x82", 1], ["\xc3b", 1], ["\xff\x80\x80\x80", 3], ["\xed\xa0\x80", 2]] as [$text, $bytes]) {
            self::assertSame(bin2hex(substr($text, 0, $bytes)), bin2hex(Str::cut($text, $bytes)), bin2hex($text));
        }
        self::assertSame("\x80a", Str::cut("\x80a€", 4), 'and a whole one after them is kept or left out');
    }

    /** Every text of these characters up to four long, at every limit. */
    #[Test]
    public function a_cut_is_the_most_whole_characters_that_fit(): void
    {
        $texts = [''];
        for ($from = 0; $from < 85; $from++) {
            foreach (['a', 'ї', '€', '😀'] as $character) {
                $texts[] = $texts[$from] . $character;
            }
        }
        self::assertCount(341, array_unique($texts));
        foreach ($texts as $text) {
            for ($bytes = 0; $bytes <= strlen($text) + 1; $bytes++) {
                $fits = '';
                foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
                    if (strlen($fits . $character) > $bytes) {
                        break;
                    }
                    $fits .= $character;
                }
                if (Str::cut($text, $bytes) !== $fits) {
                    self::fail("'{$text}' at {$bytes}: '" . Str::cut($text, $bytes) . "' for '{$fits}'");
                }
            }
        }
    }
}
