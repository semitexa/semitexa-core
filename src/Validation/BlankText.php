<?php

declare(strict_types=1);

namespace Semitexa\Core\Validation;

/**
 * The one definition of blank text the validation traits share
 * (validateNotBlank, validateBlank, validateSometimes, validateRequiredIf):
 * only whitespace, Unicode's included. A no-break space (U+00A0) and the
 * other space separators are blank, which trim() alone misses.
 */
final class BlankText
{
    public static function is(string $value): bool
    {
        if (trim($value) === '') {
            return true;
        }
        // Not valid UTF-8: preg_match gives false, and the value counts as text.
        return preg_match('/^[\s\p{Z}]+$/Du', $value) === 1;
    }
}
