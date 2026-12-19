<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

use Semitexa\Core\Attribute\CommandColumn;

/**
 * The rows a console command returns, read once into plain cells: the columns are the row
 * class's #[CommandColumn] properties, in declaration order. A value is kept as a scalar or
 * null (an enum by its value, a date in ATOM, a Stringable as its string), so the text table
 * and --json show the same thing; anything else is refused here, where the command returns it,
 * not later while rendering.
 *
 * Not yet @api: part of the console-on-payload proof (tk-console-payload-contract-design, S9).
 */
final class ConsoleTable
{
    /**
     * @param list<array{name: string, header: string}> $columns
     * @param list<array<string, scalar|null>> $rows
     */
    private function __construct(
        public readonly array $columns,
        public readonly array $rows,
    ) {
    }

    /**
     * @param class-string $rowClass
     * @param iterable<mixed> $rows each an instance of $rowClass
     */
    public static function of(string $rowClass, iterable $rows): self
    {
        $properties = [];
        $columns = [];
        foreach ((new \ReflectionClass($rowClass))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $attribute = $property->getAttributes(CommandColumn::class)[0] ?? null;
            if ($attribute === null) {
                continue;
            }
            $header = $attribute->newInstance()->header;
            $properties[] = $property;
            $columns[] = ['name' => $property->getName(), 'header' => $header ?? self::words($property->getName())];
        }
        if ($columns === []) {
            throw new \InvalidArgumentException(sprintf('%s has no #[CommandColumn] property: mark each public property the table shows.', $rowClass));
        }

        $cells = [];
        $index = 0;
        foreach ($rows as $row) {
            if (!$row instanceof $rowClass) {
                throw new \InvalidArgumentException(sprintf('Row %d is %s, not a %s.', $index, get_debug_type($row), $rowClass));
            }
            ++$index;
            $line = [];
            foreach ($properties as $property) {
                $line[$property->getName()] = $property->isInitialized($row)
                    ? self::cell($property->getValue($row), $rowClass . '::$' . $property->getName())
                    : null;
            }
            $cells[] = $line;
        }

        return new self($columns, $cells);
    }

    /** @return scalar|null */
    private static function cell(mixed $value, string $where): string|int|float|bool|null
    {
        return match (true) {
            $value === null, is_string($value), is_int($value), is_bool($value) => $value,
            // JSON has no NAN or INF: the same words the text table prints.
            is_float($value) => is_finite($value) ? $value : (string) $value,
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::ATOM),
            $value instanceof \Stringable => (string) $value,
            default => throw new \InvalidArgumentException(sprintf(
                '%s is %s: a table cell is a scalar, null, an enum, a date or a Stringable.',
                $where,
                get_debug_type($value),
            )),
        };
    }

    /** createdAt -> "Created at", user_id -> "User id". */
    private static function words(string $name): string
    {
        $spaced = strtolower(trim((string) preg_replace(['/(?<=[a-z0-9])(?=[A-Z])/', '/_+/'], [' ', ' '], $name)));

        return ucfirst($spaced);
    }
}
