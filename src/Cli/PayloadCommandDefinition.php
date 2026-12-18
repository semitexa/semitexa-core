<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\CommandArgument;
use Semitexa\Core\Attribute\CommandOption;
use Semitexa\Core\Attribute\CommandPrompt;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

/**
 * What the console reads for an #[AsCommand] Payload DTO (tk-console-payload-contract-design,
 * step S1). The DTO is the command's contract: each public one-argument setter is a field, as
 * it is for HTTP. A field marked #[CommandArgument] is positional, in declaration order; one marked
 * #[CommandPrompt] is asked on the terminal and never read from argv; every other is an --option named
 * in kebab case. A bool is a flag, an array a repeatable option (or the last argument, taking the
 * rest of the words), a backed enum one of its values.
 *
 * A field is required when its property has no default, or defaults to null while the setter
 * takes no null: the DTO's way of saying "not given". Symfony has no required options, so the
 * console checks those itself when it reads the input; this only says which they are.
 *
 * --json is not a field: the console owns it, for every payload command, to print the result
 * as JSON. Neither are Symfony's own options (--help, --quiet, ...). A DTO that names one is
 * refused, as is any field the console has no input for: the message names the field and the fix.
 *
 * Not yet @api: part of the console-on-payload proof, promised only once the operator decides
 * on it (tk-console-payload-contract-design, step S9).
 */
final class PayloadCommandDefinition
{
    /** The console's own option on every payload command (step S3); never a field. */
    public const JSON_OPTION = 'json';

    private const SCALARS = ['int', 'float', 'string', 'bool', 'array'];

    /**
     * @param class-string $payloadClass
     * @param list<string> $aliases
     * @param list<PayloadCommandField> $fields arguments in order, then options and prompts
     */
    private function __construct(
        public readonly string $payloadClass,
        public readonly string $name,
        public readonly ?string $description,
        public readonly array $aliases,
        public readonly array $fields,
    ) {
    }

    /**
     * @param class-string $payloadClass
     *
     * @throws InvalidPayloadCommandException when the class is no payload command the console can read
     */
    public static function of(string $payloadClass): self
    {
        $ref = new \ReflectionClass($payloadClass);
        $attrs = $ref->getAttributes(AsCommand::class);
        if ($attrs === []) {
            throw new InvalidPayloadCommandException("{$payloadClass} has no #[AsCommand]: it is no console command.");
        }
        $command = $attrs[0]->newInstance();

        $arguments = [];
        $others = [];
        $seen = [];
        foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $field = self::fieldOf($ref, $method);
            if ($field === null) {
                continue;
            }
            $seen[$field->field] = true;
            if ($field->source === PayloadCommandField::ARGUMENT) {
                $arguments[$field->field] = $field;
            } else {
                $others[] = $field;
            }
        }

        foreach ($ref->getProperties() as $property) {
            if (isset($seen[$property->getName()])) {
                continue;
            }
            foreach ([CommandArgument::class, CommandOption::class, CommandPrompt::class] as $attribute) {
                if ($property->getAttributes($attribute) !== []) {
                    throw new InvalidPayloadCommandException(sprintf(
                        '%s::$%s carries #[%s] but has no public set%s() taking one value: the console could not hand it the input.',
                        $payloadClass,
                        $property->getName(),
                        (new \ReflectionClass($attribute))->getShortName(),
                        ucfirst($property->getName()),
                    ));
                }
            }
        }

        $fields = [...self::inDeclarationOrder($ref, $arguments), ...$others];
        self::refuseReservedNames($payloadClass, $fields);

        return new self(
            $payloadClass,
            $command->name,
            $command->description,
            array_values(array_filter($command->aliases, 'is_string')),
            $fields,
        );
    }

    public function field(string $field): ?PayloadCommandField
    {
        foreach ($this->fields as $candidate) {
            if ($candidate->field === $field) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * A new Symfony definition of the arguments and options; prompts and --json are not in it.
     *
     * @throws InvalidPayloadCommandException when the arguments cannot be ordered as Symfony requires
     */
    public function inputDefinition(): InputDefinition
    {
        $definition = new InputDefinition();
        $optionalSeen = null;
        $listSeen = null;
        foreach ($this->fields as $field) {
            if ($field->source === PayloadCommandField::ARGUMENT) {
                if ($listSeen !== null) {
                    throw new InvalidPayloadCommandException("{$this->payloadClass}: the list argument \${$listSeen} takes the rest of the words, so \${$field->field} cannot come after it. Make \${$listSeen} the last argument.");
                }
                if ($field->required && $optionalSeen !== null) {
                    throw new InvalidPayloadCommandException("{$this->payloadClass}: the required argument \${$field->field} comes after the optional \${$optionalSeen}. Declare required arguments first.");
                }
                $mode = ($field->required ? InputArgument::REQUIRED : InputArgument::OPTIONAL)
                    | ($field->isList() ? InputArgument::IS_ARRAY : 0);
                $definition->addArgument(new InputArgument($field->inputName, $mode, self::describe($field), null, self::choices($field)));
                if (!$field->required) {
                    $optionalSeen = $field->field;
                }
                if ($field->isList()) {
                    $listSeen = $field->field;
                }
            } elseif ($field->source === PayloadCommandField::OPTION) {
                $mode = $field->isFlag()
                    ? InputOption::VALUE_NONE
                    : InputOption::VALUE_REQUIRED | ($field->isList() ? InputOption::VALUE_IS_ARRAY : 0);
                $definition->addOption(new InputOption($field->inputName, self::shortcutOf($this->payloadClass, $field), $mode, self::describe($field), null, self::choices($field)));
            }
        }

        return $definition;
    }

    /**
     * The field a public method sets, or null when it is no setter of one value.
     *
     * @param \ReflectionClass<object> $ref
     */
    private static function fieldOf(\ReflectionClass $ref, \ReflectionMethod $method): ?PayloadCommandField
    {
        $setter = $method->getName();
        if (!str_starts_with($setter, 'set') || strlen($setter) <= 3 || $method->isStatic()
            || $method->getNumberOfParameters() !== 1) {
            return null;
        }
        $field = lcfirst(substr($setter, 3));
        $parameter = $method->getParameters()[0];
        $type = $parameter->getType();
        if (!$type instanceof \ReflectionNamedType) {
            throw new InvalidPayloadCommandException("{$ref->getName()}::{$setter}() takes a union or no type: the console reads one named type per field (int, float, string, bool, array or a backed enum).");
        }
        $typeName = $type->getName();
        $enum = null;
        if (!in_array($typeName, self::SCALARS, true)) {
            if (!is_subclass_of($typeName, \BackedEnum::class)) {
                throw new InvalidPayloadCommandException("{$ref->getName()}::{$setter}() takes {$typeName}, which the console has no input for: use int, float, string, bool, array or a backed enum.");
            }
            $enum = $typeName;
        }

        $property = $ref->hasProperty($field) ? $ref->getProperty($field) : null;
        $argument = $property?->getAttributes(CommandArgument::class)[0] ?? null;
        $option = $property?->getAttributes(CommandOption::class)[0] ?? null;
        $prompt = $property?->getAttributes(CommandPrompt::class)[0] ?? null;
        if (count(array_filter([$argument, $option, $prompt])) > 1) {
            throw new InvalidPayloadCommandException("{$ref->getName()}::\${$field} carries more than one of #[CommandArgument], #[CommandOption] and #[CommandPrompt]: its value comes from one place.");
        }
        if ($prompt !== null && in_array($typeName, ['bool', 'array'], true)) {
            throw new InvalidPayloadCommandException("{$ref->getName()}::\${$field} is " . ($typeName === 'array' ? 'an array' : 'a bool') . ' and carries #[CommandPrompt]: a prompt asks for one typed value.');
        }
        if ($argument !== null && $typeName === 'bool') {
            throw new InvalidPayloadCommandException("{$ref->getName()}::\${$field} is a bool and carries #[CommandArgument]: a yes or no is a flag. Drop #[CommandArgument] and it is --" . self::kebab($field) . '.');
        }

        $required = $property !== null
            ? !$property->hasDefaultValue() || ($property->getDefaultValue() === null && !$type->allowsNull())
            : !$parameter->isOptional();
        $name = self::kebab($field);

        if ($prompt !== null) {
            $p = $prompt->newInstance();

            return new PayloadCommandField($field, PayloadCommandField::PROMPT, $name, $setter, $typeName, $required, $enum, '', $p->question, $p->hidden);
        }
        if ($argument !== null) {
            return new PayloadCommandField($field, PayloadCommandField::ARGUMENT, $name, $setter, $typeName, $required, $enum, $argument->newInstance()->description);
        }

        return new PayloadCommandField($field, PayloadCommandField::OPTION, $name, $setter, $typeName, $required && $typeName !== 'bool', $enum, $option?->newInstance()->description ?? '');
    }

    /**
     * @param \ReflectionClass<object> $ref
     * @param array<string, PayloadCommandField> $arguments
     * @return list<PayloadCommandField>
     */
    private static function inDeclarationOrder(\ReflectionClass $ref, array $arguments): array
    {
        $ordered = [];
        foreach ($ref->getProperties() as $property) {
            if (isset($arguments[$property->getName()])) {
                $ordered[] = $arguments[$property->getName()];
            }
        }

        return $ordered;
    }

    /** @param list<PayloadCommandField> $fields */
    private static function refuseReservedNames(string $payloadClass, array $fields): void
    {
        $reserved = [self::JSON_OPTION => true];
        foreach ((new SymfonyApplication())->getDefinition()->getOptions() as $option) {
            $reserved[$option->getName()] = true;
        }
        foreach ($fields as $field) {
            if ($field->source === PayloadCommandField::OPTION && isset($reserved[$field->inputName])) {
                throw new InvalidPayloadCommandException("{$payloadClass}::\${$field->field} would be --{$field->inputName}, which the console keeps for itself. Rename the field.");
            }
        }
    }

    /** @param class-string $payloadClass */
    private static function shortcutOf(string $payloadClass, PayloadCommandField $field): ?string
    {
        if (!property_exists($payloadClass, $field->field)) {
            return null; // a setter with no property of its name carries no #[CommandOption]
        }
        $property = new \ReflectionProperty($payloadClass, $field->field);
        $option = $property->getAttributes(CommandOption::class)[0] ?? null;
        $shortcut = $option?->newInstance()->shortcut;
        if ($shortcut === null) {
            return null;
        }
        foreach ((new SymfonyApplication())->getDefinition()->getOptions() as $global) {
            if ($global->getShortcut() !== null && in_array($shortcut, explode('|', $global->getShortcut()), true)) {
                throw new InvalidPayloadCommandException("{$payloadClass}::\${$field->field} asks for -{$shortcut}, which the console keeps for --{$global->getName()}. Pick another letter.");
            }
        }

        return $shortcut;
    }

    private static function describe(PayloadCommandField $field): string
    {
        $choices = self::choices($field);
        $parts = array_filter([
            $field->description,
            $choices === [] ? '' : 'One of: ' . implode(', ', $choices) . '.',
            $field->required && $field->source === PayloadCommandField::OPTION ? 'Required.' : '',
        ]);

        return implode(' ', $parts);
    }

    /** @return list<string> the values a backed enum field takes, [] for any other */
    private static function choices(PayloadCommandField $field): array
    {
        if ($field->enum === null) {
            return [];
        }

        return array_map(static fn (\BackedEnum $case): string => (string) $case->value, $field->enum::cases());
    }

    private static function kebab(string $field): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '-$1', $field));
    }
}
