<?php

declare(strict_types=1);

namespace Semitexa\Core\Support;

class Str
{
    /**
     * Normalize an identifier into StudlyCase / PascalCase.
     *
     * Inputs that carry word separators (`-`, `_`, whitespace) are split and
     * each chunk is lower-then-upper-cased: `user_profile` / `user-profile`
     * / `USER PROFILE` all become `UserProfile`. Inputs that already look
     * like camelCase or PascalCase (no separators) are preserved as-is,
     * only the first character is upper-cased — so `SyncCommand`,
     * `UserImportCommand`, `XMLExportCommand` survive verbatim instead of
     * collapsing to `Synccommand`, `Userimportcommand`, `Xmlexportcommand`.
     *
     * Acronyms (`XML`, `OAuth`, `OpenApi`) are intentionally preserved when
     * the caller already typed them — Semitexa has no acronym-folding
     * convention, so user intent wins.
     */
    public static function toStudly(string $slug): string
    {
        if ($slug === '') {
            return '';
        }

        $hasSeparator = preg_match('/[-_\s]/', $slug) === 1;
        if (!$hasSeparator) {
            // Single token — preserve internal casing, just ensure the
            // first character is uppercase. ucfirst is a no-op when the
            // first character is already uppercase or non-alphabetic.
            return ucfirst($slug);
        }

        $parts = preg_split('/[-_\s]+/', $slug) ?: [];
        $parts = array_map(
            static fn ($p) => ucfirst(strtolower($p)),
            array_values(array_filter($parts, static fn ($p) => $p !== '')),
        );

        return $parts === [] ? '' : implode('', $parts);
    }

    public static function snakeToCamel(string $key): string
    {
        $parts = explode('_', $key);
        $first = (string) array_shift($parts);
        foreach ($parts as $i => $part) {
            $parts[$i] = ucfirst($part);
        }
        return $first . implode('', $parts);
    }

    /**
     * Somebody else's text as UTF-8: a server's answer, a driver's message, bytes cut at a limit.
     *
     * A database column and json_encode() refuse the whole text over one byte that is no part of a
     * character, and the record that was to keep it is lost. Here such a byte becomes U+FFFD; valid
     * text comes back as it was.
     */
    public static function utf8(string $text): string
    {
        if (preg_match('//u', $text) === 1) {
            return $text;
        }

        // ENT_SUBSTITUTE does it, and what was escaped on the way is put back. Without mbstring,
        // which this package does not require: a failure is being recorded, no place for another.
        return htmlspecialchars_decode(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
    }

    /** The first characters of somebody else's text, as {@see utf8()} gives it: for a VARCHAR, a log line. */
    public static function clip(string $text, int $characters): string
    {
        // Four bytes a character at most, and no more characters than bytes: these hold as many, and one they cut is past the last.
        $text = self::utf8(substr($text, 0, 4 * max(0, min($characters, strlen($text)))));
        for ($at = 0, $begun = 0, $bytes = strlen($text); $at < $bytes; $at++) {
            // 10xxxxxx continues a character, any other byte begins one.
            if ((ord($text[$at]) & 0b1100_0000) !== 0b1000_0000 && ++$begun > $characters) {
                return substr($text, 0, $at);
            }
        }

        return $text;
    }
}
