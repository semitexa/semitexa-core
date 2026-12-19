<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

/**
 * One field of an #[AsCommand] Payload DTO as the console sees it: where its value comes from
 * (a positional argument, an --option or a prompt), the setter it is handed to, and the type
 * that setter takes.
 *
 * Not yet @api: part of the console-on-payload proof, promised only once the operator decides
 * on it (tk-console-payload-contract-design, step S9).
 */
final class PayloadCommandField
{
    public const ARGUMENT = 'argument';
    public const OPTION = 'option';
    public const PROMPT = 'prompt';

    /**
     * @param self::ARGUMENT|self::OPTION|self::PROMPT $source
     * @param string $type the setter's parameter type: int, float, string, bool, array, or a backed enum's class
     * @param class-string<\BackedEnum>|null $enum the enum the value must be one of, when the type is one
     * @param string|null $shortcut the option's one letter, from #[CommandOption]
     * @param class-string|null $propertyClass the class declaring the property the setter writes,
     *     so the console can see whether a flag not given left it uninitialized
     */
    public function __construct(
        public readonly string $field,
        public readonly string $source,
        public readonly string $inputName,
        public readonly string $setter,
        public readonly string $type,
        public readonly bool $required,
        public readonly ?string $enum = null,
        public readonly string $description = '',
        public readonly ?string $question = null,
        public readonly bool $hidden = false,
        public readonly ?string $shortcut = null,
        public readonly ?string $propertyClass = null,
    ) {
    }

    public function isList(): bool
    {
        return $this->type === 'array';
    }

    public function isFlag(): bool
    {
        return $this->type === 'bool';
    }
}
