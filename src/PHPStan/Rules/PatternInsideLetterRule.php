<?php

declare(strict_types=1);

namespace Semitexa\Core\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * semitexa.patternInsideLetter
 *
 * Flags \R, \v and \h (and \V, \H) in a pattern of a preg_* function without
 * the u flag. Without it they match single bytes: \R and \v also 85, \h also
 * A0, and both are the second byte of letters in UTF-8.
 *
 * Only a pattern whose text is known is looked at; `(*BSR_ANYCRLF)` in front
 * says that \R is CR, LF or CRLF, so \R is fine there, and `(*UTF)` is the
 * u flag in another place.
 *
 * @implements Rule<FuncCall>
 */
final class PatternInsideLetterRule implements Rule
{
    /** Printed with every report of this rule: why it exists, and what taught us. */
    private const RATIONALE = 'Why: without the u flag \R also takes the byte 85 for a line end and \h the byte A0 for a blank, and these are the second halves of letters in UTF-8 («х», «Р», ą, à): a text in Ukrainian or Polish is split inside its words, and English tests never show it. Learned 2026-12-24: 34 patterns in six packages; a changelog entry, a comment in a config and a diagram were read wrong.';

    private const FUNCTIONS = ['preg_split', 'preg_match', 'preg_match_all', 'preg_replace', 'preg_filter', 'preg_grep', 'preg_replace_callback', 'preg_replace_callback_array'];

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Name || !in_array($node->name->toLowerString(), self::FUNCTIONS, true) || $node->isFirstClassCallable()) {
            return [];
        }
        // The first one, or the one that is named so.
        $given = array_filter($node->getArgs(), static fn (Arg $arg): bool => $arg->name === null ? !$arg->unpack : $arg->name->toString() === 'pattern');
        if ($given === []) {
            return [];
        }

        $type = $scope->getType(reset($given)->value);
        $patterns = $type->getConstantStrings();
        foreach ($type->getConstantArrays() as $array) {
            // preg_replace_callback_array() has its patterns as keys.
            $held = $node->name->toLowerString() === 'preg_replace_callback_array' ? $array->getKeyTypes() : $array->getValueTypes();
            foreach ($held as $one) {
                $patterns = [...$patterns, ...$one->getConstantStrings()];
            }
        }

        $errors = [];
        foreach ($patterns as $pattern) {
            $escape = self::byteEscape($pattern->getValue());
            if ($escape !== null) {
                $errors[$escape] = RuleErrorBuilder::message(sprintf(
                    '\%s in a pattern without the u flag also matches half of a letter in UTF-8. '
                    . 'Split lines at /\r\n|\n|\r/ and name blanks as [ \t], or add the u flag where the text is known to be valid UTF-8.',
                    $escape,
                ))->tip(self::RATIONALE)->identifier('semitexa.patternInsideLetter')->build();
            }
        }

        return array_values($errors);
    }

    /**
     * The first of \R \v \V \h \H that $pattern matches byte by byte, or null.
     *
     * PCRE itself says what is one: with a character over FF in its place, a pattern that reads bytes is an
     * error. In a comment, after \Q or behind another backslash it is not, nor where a letter is one character.
     */
    private static function byteEscape(string $pattern): ?string
    {
        if (@preg_match($pattern, '') === false) {
            return null;
        }
        preg_match_all('/\\\\([RvVhH])/', $pattern, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as $i => [, $at]) {
            if (@preg_match(substr_replace($pattern, '\x{100}', $at, 2), '') === false && !($found[1][$i][0] === 'R' && self::endsLinesOnly($pattern))) {
                return $found[1][$i][0];
            }
        }

        return null;
    }

    /** Whether the options in front of $pattern make \R nothing but CR, LF or CRLF. */
    private static function endsLinesOnly(string $pattern): bool
    {
        preg_match('/\A\s*.((?:\(\*[\w=]+\))*)/s', $pattern, $options);

        return preg_match('/' . ($options[1] ?? '') . '\R/', "\x85") === 0;
    }
}
