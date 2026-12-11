<?php

declare(strict_types=1);

namespace Semitexa\Core\Pipeline;

/**
 * Encodes a response body, or refuses with the key that cannot be encoded.
 *
 * json_encode() answers false on invalid UTF-8, NAN or INF, and the renderer
 * sent `false ?: ''`: a 200 with an empty body, nothing logged. Thrown, it is
 * a 500 the pipeline reports, and the message names the first bad key.
 *
 * @internal
 */
final class JsonBody
{
    /** @throws \JsonException */
    public static function encode(mixed $value, int $flags = 0): string
    {
        try {
            return json_encode($value, $flags | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $path = self::firstBadPath($value, $flags);
            throw new \JsonException(
                sprintf('The response body cannot be encoded as JSON%s: %s', $path === null ? '' : " at key '$path'", $e->getMessage()),
                $e->getCode(),
                $e,
            );
        }
    }

    /** The dotted path to the deepest value json_encode refuses, or null for the value itself. */
    private static function firstBadPath(mixed $value, int $flags): ?string
    {
        if ($value instanceof \JsonSerializable) {
            $value = $value->jsonSerialize();
        }
        if (!is_array($value)) {
            return null;
        }
        foreach ($value as $key => $item) {
            if (json_encode($item, $flags) !== false) {
                continue;
            }
            $inner = self::firstBadPath($item, $flags);

            return $inner === null ? (string) $key : $key . '.' . $inner;
        }

        return null;
    }
}
