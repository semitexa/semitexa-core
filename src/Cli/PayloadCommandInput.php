<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Exception\ValidationException;
use Semitexa\Core\Http\Exception\TypeMismatchException;
use Semitexa\Core\Http\PayloadHydrator;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Fills an #[AsCommand] Payload DTO from what the console read (tk-console-payload-contract-design,
 * step S2): each field's value through its setter, cast as a strict HTTP request is cast
 * (PayloadHydrator::castStrict), a backed enum taking one of its values. A field not given keeps
 * the DTO's default; a required one not given is an error. A #[CommandPrompt] is asked only
 * through a prompter, which only a terminal has.
 *
 * Every field at fault is reported at once, then validate() runs on a payload whose fields all
 * took their values, as RouteExecutor runs it. Any error ends the run with INVALID (2); what the
 * handler then throws is the command's own failure (1).
 *
 * Not yet @api: part of the console-on-payload proof (step S9 decides).
 */
final class PayloadCommandInput
{
    /** The exit code of a run whose input made no valid payload. */
    public const INVALID = 2;

    /**
     * The shortest hidden answer looked for in messages under other fields. A shorter one cannot
     * be told from ordinary text ('s' is in "characters"), so finding it would refuse every
     * message; under its own field every message is replaced whatever its length.
     */
    private const QUOTABLE = 4;

    /**
     * @throws PayloadCommandInputException when a field is missing, badly typed or invalid
     * @throws HiddenAnswerAborted when the person ended a hidden answer: nothing after it is filled
     * @throws InvalidPayloadCommandException when the DTO cannot be built with no arguments
     */
    public static function hydrate(PayloadCommandDefinition $definition, InputInterface $input, ?PayloadCommandPrompter $prompter = null): object
    {
        $ref = new \ReflectionClass($definition->payloadClass);
        $constructor = $ref->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            throw new InvalidPayloadCommandException("{$definition->payloadClass}'s constructor takes arguments: the console fills a payload through its setters, so it builds one with none.");
        }
        $dto = $ref->newInstance();

        /** @var array<string, list<string>> $errors */
        $errors = [];
        /** @var list<string> $secrets every hidden answer given, kept out of every message */
        $secrets = [];
        foreach ($definition->fields as $field) {
            $name = self::nameOf($field);
            try {
                $raw = self::raw($field, $input, $prompter);
            } catch (HiddenAnswerAborted $e) {
                // The person ended it (Ctrl-D, an interrupt): the run stops here, and no later
                // field's setter runs. It is a console RuntimeException too, so it is caught
                // first, or it would be filed as this field's error (review, core#333).
                throw $e;
            } catch (ConsoleRuntimeException $e) {
                // The terminal could not ask it (no way to hide the answer, input closed): an
                // input error naming the field, never the generic failure (review, core#331).
                $errors[$name][] = 'could not be asked on this terminal: ' . $e->getMessage();
                continue;
            }
            if ($field->hidden && is_string($raw) && strlen($raw) >= self::QUOTABLE) {
                $secrets[] = $raw;
            }
            if ($raw === null) {
                // What the constructor set, a promoted default too, is kept, for every kind of
                // field: it is the DTO's own default. A null a required field cannot take is no
                // value (review, core#331).
                $property = $field->propertyClass !== null ? new \ReflectionProperty($field->propertyClass, $field->field) : null;
                $initialized = $property !== null && $property->isInitialized($dto);
                $kept = $initialized && $property->getValue($dto) !== null;
                // A flag with no default and not given is off, not an uninitialized property
                // that validate() or the handler then fails on (review, core#331).
                if ($field->isFlag() && $field->propertyClass !== null && !$initialized) {
                    try {
                        $ref->getMethod($field->setter)->invoke($dto, false);
                    } catch (ValidationException $e) {
                        // A refusal naming nothing still refuses, on this flag (review, core#331).
                        $errors = self::merge($errors, $definition, $e->getErrors() === [] ? [$field->field => ['is invalid.']] : $e->getErrors());
                    }
                    continue;
                }
                if ($field->required && !$kept) {
                    $errors[$name][] = $field->source === PayloadCommandField::PROMPT && $prompter === null
                        ? 'is asked on a terminal, and this run has none: run it in one.'
                        : 'is required.';
                }
                continue;
            }
            $setter = $ref->getMethod($field->setter);
            try {
                $value = $field->enum !== null
                    ? self::enumCase($field, $raw)
                    : PayloadHydrator::castStrict($raw, $setter->getParameters()[0]->getType(), $field->field);
            } catch (TypeMismatchException $e) {
                // A hidden answer is a secret: it never reaches the message (review, core#331).
                $errors[$name][] = $field->hidden
                    ? sprintf('expected %s.', $e->expectedType)
                    : sprintf('expected %s, got %s.', $e->expectedType, self::shown($e->receivedValue));
                continue;
            }
            try {
                $setter->invoke($dto, $value);
            } catch (ValidationException $e) {
                // A setter's message may quote the value: a hidden one's never shows, and a refusal
                // naming nothing still refuses, on this field (review, core#331).
                $errors = $field->hidden || $e->getErrors() === []
                    ? self::merge($errors, $definition, [$field->field => ['is invalid.']])
                    : self::merge($errors, $definition, $e->getErrors());
            }
        }

        if ($errors === [] && $dto instanceof ValidatablePayloadInterface) {
            try {
                $errors = self::merge($errors, $definition, $dto->validate());
            } catch (ValidationException $e) {
                $errors = self::merge($errors, $definition, $e->getErrors());
            }
        }
        // A field named with no message is still a refusal, as HTTP takes it (review, core#331).
        // A message under any key that quotes a hidden answer is replaced: the redaction is by
        // value, whichever field a setter or validate() wrote it under (tk-console-hidden-prompt-terminal-state).
        $errors = array_map(static fn (array $messages): array => $messages === [] ? ['is invalid.'] : array_map(
            static fn (string $message): string => array_filter($secrets, static fn (string $secret): bool => str_contains($message, $secret)) === [] ? $message : 'is invalid.',
            $messages,
        ), $errors);
        if ($errors !== []) {
            throw new PayloadCommandInputException($errors);
        }

        return $dto;
    }

    /** How the console names a field: --option, or the argument's or prompt's name. */
    public static function nameOf(PayloadCommandField $field): string
    {
        return $field->source === PayloadCommandField::OPTION ? '--' . $field->inputName : $field->inputName;
    }

    /** What was given for the field, or null when nothing was: the DTO then keeps its default. */
    private static function raw(PayloadCommandField $field, InputInterface $input, ?PayloadCommandPrompter $prompter): mixed
    {
        $value = match ($field->source) {
            PayloadCommandField::ARGUMENT => $input->getArgument($field->inputName),
            PayloadCommandField::OPTION => $input->getOption($field->inputName),
            default => $prompter?->ask($field),
        };
        // An unset flag, an empty list and an empty answer are "not given", never false, [] or ''.
        if ($value === false || $value === [] || $value === '') {
            return null;
        }

        return $value;
    }

    /** @throws TypeMismatchException when $raw is none of the enum's values */
    private static function enumCase(PayloadCommandField $field, mixed $raw): \BackedEnum
    {
        /** @var class-string<\BackedEnum> $enum */
        $enum = $field->enum;
        $values = [];
        foreach ($enum::cases() as $case) {
            // A string as argv gives it, or the int an input built in code holds; '01' is not 1.
            if ((is_string($raw) || is_int($raw)) && (string) $case->value === (string) $raw) {
                return $case;
            }
            $values[] = (string) $case->value;
        }

        throw new TypeMismatchException($field->field, 'one of: ' . implode(', ', $values), $raw);
    }

    /**
     * @param array<string, list<string>> $errors
     * @param array<string, list<string>> $more keyed by field, as setters and validate() key them
     * @return array<string, list<string>>
     */
    private static function merge(array $errors, PayloadCommandDefinition $definition, array $more): array
    {
        foreach ($more as $key => $messages) {
            // A field named "0" comes back as the int key 0 (review, core#331).
            $key = (string) $key;
            $field = $definition->field($key);
            $name = $field === null ? $key : self::nameOf($field);
            // Any message keyed to a hidden field may quote it, whichever setter or validate()
            // wrote it: replaced here, where every refusal passes (review, core#331).
            $errors[$name] = $field !== null && $field->hidden ? ['is invalid.'] : [...($errors[$name] ?? []), ...$messages];
        }

        return $errors;
    }

    private static function shown(mixed $value): string
    {
        if (is_array($value)) {
            return 'a list';
        }

        return is_scalar($value) ? "'" . $value . "'" : get_debug_type($value);
    }
}
