<?php

declare(strict_types=1);

namespace Semitexa\Core\Validation;

/**
 * Runs a caller-supplied validator on the error list.
 *
 * Every composing validation trait (collection, composite, conditional) hands
 * `$errors` to a callable by reference. PHPStan cannot know what a callable
 * leaves in a reference, so after the call the list reads as `mixed` and every
 * later write to it fails analysis. The validator's contract is to append
 * messages; this reads the list back through that shape, in one place.
 */
final class ValidatorCall
{
    /**
     * @param callable(array<string, list<string>>&, string, mixed): void $validator
     * @param array<string, list<string>> $errors
     * @param-out array<string, list<string>> $errors
     */
    public static function apply(callable $validator, array &$errors, string $path, mixed $value): void
    {
        // The list itself, by reference. A copy taken per call ($out = $errors)
        // was separated by the validator's first append, so validating n bad
        // items copied 1 + 2 + ... + n entries: 64,000 took 34 s (2026-12-11).
        // Through an alias: the same array, and PHPStan, which reads what a
        // callable leaves in a reference as mixed, keeps the declared type.
        $list = &$errors;
        $validator($list, $path, $value);
    }
}
