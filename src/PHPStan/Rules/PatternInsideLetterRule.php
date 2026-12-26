<?php

declare(strict_types=1);

namespace Semitexa\Core\PHPStan\Rules;

use PhpParser\Node;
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
 * says that \R is CR, LF or CRLF, so \R is fine there.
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
        $arg = $node->getArgs()[0] ?? null;
        if ($arg === null) {
            return [];
        }

        $type = $scope->getType($arg->value);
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

    /** The first of \R \v \V \h \H that $pattern matches byte by byte, or null. */
    private static function byteEscape(string $pattern): ?string
    {
        $pattern = ltrim($pattern);
        $open = $pattern[0] ?? '';
        $end = strrpos($pattern, ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$open] ?? $open);
        if ($end === false || $end === 0 || str_contains(substr($pattern, $end), 'u')) {
            return null;
        }
        $body = substr($pattern, 1, $end - 1);
        $lineEndsOnly = str_starts_with($body, '(*BSR_ANYCRLF)');
        // An escaped character, or \Q…\E, where a backslash is a backslash.
        preg_match_all('/\\\\(?:Q.*?(?:\\\\E|\z)|(.))/s', $body, $found);
        foreach ($found[1] as $escape) {
            if (in_array($escape, ['R', 'v', 'V', 'h', 'H'], true) && !($escape === 'R' && $lineEndsOnly)) {
                return $escape;
            }
        }

        return null;
    }
}
