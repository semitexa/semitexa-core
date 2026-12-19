<?php

declare(strict_types=1);

namespace Semitexa\Core\Http;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Http\Exception\MalformedRequestBodyException;
use Semitexa\Core\Http\Exception\TypeMismatchException;
use Semitexa\Core\Http\UploadedFile;
use Semitexa\Core\Request;
use Semitexa\Core\Support\Str;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionUnionType;

/**
 * Hydrates Payload from HTTP Request using setter convention.
 *
 * For each key in raw data (JSON/POST/query + path params), calls set{CamelCase}($value)
 * if the method exists. Value is cast to the setter's parameter type before calling.
 * Path params are keyed by route param name (e.g. 'id' -> setId($value)).
 *
 * Strict mode: when the incoming Request carries $strictHydration === true, type
 * mismatches that cannot be meaningfully coerced throw TypeMismatchException
 * instead of silently casting. The flag is PER-REQUEST (read off the Request,
 * never a process-global static), so it is safe under Swoole concurrency: one
 * request's strictness can never bleed into another's. Only semitexa-testing's
 * InProcessTransport sets it; production requests carry false.
 */
class PayloadHydrator
{
    /** How deep a JSON request body may nest; deeper is a 400 that names this limit. */
    private const JSON_DEPTH = 64;

    public static function hydrate(object $dto, Request $httpRequest): object
    {
        $strict = $httpRequest->strictHydration;
        $pathParams = self::extractPathParams($dto, $httpRequest);
        $fromQuery = [];
        $data = self::collectData($httpRequest, $fromQuery);
        $data = array_merge($data, $pathParams);
        $fromQuery = array_diff_key($fromQuery, $pathParams);

        $reflection = new ReflectionClass($dto);
        $mismatches = [];
        $setterError = null;

        foreach ($data as $key => $value) {
            // A JSON list, `{"0":…}` or a form field named `0` arrives with an
            // int key. Named as a string it can still reach a real setter —
            // PHP allows `set0()`, and PayloadMetadataReflector publishes it as
            // field `0` — while method_exists() below skips every key that does
            // not. Passing the int on would TypeError and fail the whole request.
            $key = (string) $key;
            $setterName = self::keyToSetterName($key);
            if (!method_exists($dto, $setterName)) {
                continue;
            }

            $method = $reflection->getMethod($setterName);
            // method_exists() sees private and static methods too, and invoke()
            // would call them: a body key must only reach the public setters
            // the payload publishes as its contract (PayloadMetadataReflector).
            if (!$method->isPublic() || $method->isStatic()) {
                continue;
            }
            if ($method->getNumberOfRequiredParameters() !== 1) {
                continue;
            }

            $param = $method->getParameters()[0];
            // A secret never comes from the URL: query strings land in access
            // logs, browser history and Referer headers. A parameter marked
            // #[\SensitiveParameter] takes its value from the body only.
            if (isset($fromQuery[$key]) && $param->getAttributes(\SensitiveParameter::class) !== []) {
                continue;
            }
            $type = $param->getType();
            try {
                $typedValue = self::castValue($value, $type, $key, $strict);
            } catch (TypeMismatchException $e) {
                // Kept, and the next field read: every badly typed field is
                // reported in one answer, not one per round trip.
                $mismatches[] = $e;
                continue;
            }
            try {
                $method->invoke($dto, $typedValue);
            } catch (\TypeError $e) {
                // A setter PHP refuses must not hide the fields already found
                // badly typed, before or after it: it is thrown only without them.
                $setterError ??= $e;
            }
        }

        if ($mismatches !== []) {
            throw TypeMismatchException::all($mismatches);
        }
        if ($setterError !== null) {
            throw $setterError;
        }

        return $dto;
    }

    /**
     * Convert data key (snake_case or camelCase) to setter method name.
     */
    private static function keyToSetterName(string $key): string
    {
        $camel = Str::snakeToCamel($key);
        return 'set' . ucfirst($camel);
    }

    /**
     * Per payload class: the compiled path regex and group name => param name,
     * or false when the class declares no parameterised route. A pure function
     * of the class's route attribute, which cannot change inside a worker, so
     * it is built once instead of re-reading the attribute on every request.
     *
     * @var array<class-string, array{0: string, 1: array<string, string>}|false>
     */
    #[WorkerState('Path-parameter plan keyed by payload class; derived from code only.')]
    private static array $pathParamPlans = [];

    /**
     * @param class-string $class
     * @return array{0: string, 1: array<string, string>}|false
     */
    private static function buildPathParamPlan(string $class): array|false
    {
        $requestAttrs = (new ReflectionClass($class))->getAttributes(
            \Semitexa\Core\Attribute\AbstractPayloadRoute::class,
            \ReflectionAttribute::IS_INSTANCEOF,
        );
        if (empty($requestAttrs)) {
            return false;
        }

        try {
            $requestAttr = $requestAttrs[0]->newInstance();
            $routePattern = $requestAttr->path ?? null;
            $requirements = $requestAttr->requirements ?? [];
        } catch (\Throwable) {
            return false;
        }

        if (!is_string($routePattern) || $routePattern === '') {
            return false;
        }

        if (strpos($routePattern, '{') === false) {
            return false;
        }

        $compiled = RoutePathPattern::compile($routePattern, $requirements);

        return [$compiled['regex'], $compiled['groups']];
    }

    /**
     * Extract path parameters from URL; keys are route param names (e.g. 'id').
     *
     * @return array<string, string>
     */
    private static function extractPathParams(object $dto, Request $httpRequest): array
    {
        $class = $dto::class;
        $plan = self::$pathParamPlans[$class] ??= self::buildPathParamPlan($class);
        if ($plan === false) {
            return [];
        }
        [$regexPattern, $pathParams] = $plan;

        if (!preg_match($regexPattern, $httpRequest->getPath(), $matches)) {
            return [];
        }

        // Match against the raw path, decode only captured values: an encoded
        // slash (%2F) inside a segment must not influence segment splitting.
        return array_map(rawurldecode(...), RoutePathPattern::values($pathParams, $matches));
    }

    /**
     * @return array<string, mixed>
     */
    public static function getRawData(Request $httpRequest, object $dto): array
    {
        return array_merge(self::collectData($httpRequest), self::extractPathParams($dto, $httpRequest));
    }

    /**
     * @param array<string, true> $fromQuery filled with the keys whose value came from the query string
     * @return array<string, mixed>
     */
    private static function collectData(Request $httpRequest, array &$fromQuery = []): array
    {
        $data = [];

        $content = $httpRequest->getContent() ?? '';
        if ($httpRequest->isJson()) {
            // A blank JSON body leaves the defaults; it never falls through to post data.
            if (trim($content, " \t\r\n") !== '') {
                /** @var array<string, mixed> $decoded */
                $decoded = self::jsonObject($content);
                $data = array_merge($data, $decoded);
            }
        } elseif ($httpRequest->isXml() && $httpRequest->getContent()) {
            $data = array_merge($data, self::xmlToArray($httpRequest->getContent()));
        } else {
            /** @var array<string, mixed> $postData */
            $postData = $httpRequest->post;
            $data = array_merge($data, $postData);
        }

        foreach ($httpRequest->query as $key => $value) {
            if (is_string($key) && !array_key_exists($key, $data)) {
                $data[$key] = $value;
                $fromQuery[$key] = true;
            }
        }

        // Multipart uploads ride alongside post/json data — the setter dispatch
        // ('setX(UploadedFile $file)') expects the typed object, not raw bytes.
        // A field name collision (file under the same key as a string field) is
        // resolved in favor of the file: uploads only show up in actual
        // multipart requests, where overlap is a clear bug in the client.
        foreach ($httpRequest->files as $field => $upload) {
            if (!is_string($field) || $field === '') {
                continue;
            }
            $data[$field] = $upload;
            unset($fromQuery[$field]);
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private static function xmlToArray(string $xml): array
    {
        $element = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
        if ($element === false) {
            return [];
        }
        $json = json_encode($element);
        if (!is_string($json)) {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * One value cast as hydrate() casts it in strict mode, for a caller that reads its fields
     * itself: the console filling an #[AsCommand] payload (tk-console-payload-contract-design,
     * step S2), so a typed field takes the same values from argv as from a strict request.
     *
     * @internal
     *
     * @throws TypeMismatchException when the value does not fit the type
     */
    public static function castStrict(mixed $value, ?\ReflectionType $type, string $fieldName): mixed
    {
        return self::castValue($value, $type, $fieldName, true);
    }

    private static function castValue(mixed $value, ?\ReflectionType $type, string $fieldName = '', bool $strict = false): mixed
    {
        // Not text in any mode: it passed here and failed later, as a 500 from the database
        // or the JSON encoder. The bytes stay out of the exception, whose message is sent back.
        if (self::holdsInvalidUtf8($value)) {
            throw new TypeMismatchException($fieldName, 'valid UTF-8 text', 'invalid bytes');
        }

        if ($type === null) {
            return $value;
        }

        if ($type instanceof ReflectionUnionType) {
            // Same rule as a nullable named type below; otherwise null was cast
            // to the first arm and int|float|null received 0.
            if ($type->allowsNull() && ($value === null || $value === '')) {
                return null;
            }
            $firstNamed = null;
            foreach ($type->getTypes() as $t) {
                if (!$t instanceof ReflectionNamedType || $t->getName() === 'null') {
                    continue;
                }
                $firstNamed ??= $t->getName();
                // In strict mode, accept the first arm the value cleanly fits so a
                // union like int|string does not reject a valid "hello" just
                // because int happens to be declared first.
                if ($strict && self::isTypeCompatible($value, $t->getName())) {
                    return self::castToType($value, $t->getName(), $fieldName, $strict);
                }
                // Non-strict casts to the first arm, but never through a numeric
                // arm the value does not fit: int|string must keep "hello".
                if (!$strict && (!self::isNumericType($t->getName()) || self::isTypeCompatible($value, $t->getName()))) {
                    return self::castToType($value, $t->getName(), $fieldName, $strict);
                }
            }
            if ($firstNamed === null) {
                return $value;
            }
            // No arm took the value. castToType throws TypeMismatchException
            // for it: in strict mode for any type, otherwise for a number.
            return self::castToType($value, $firstNamed, $fieldName, $strict);
        }

        if ($type instanceof ReflectionNamedType) {
            $typeName = $type->getName();
            if ($type->allowsNull() && ($value === null || $value === '')) {
                return null;
            }
            // Two files under one field, or a text value (empty included) under
            // a file field's name, reached the setter and failed as a TypeError:
            // a generic 422 that named no field. Only for a setter typed exactly
            // UploadedFile: a union such as UploadedFile|string takes text.
            if ($typeName === UploadedFile::class && !$value instanceof UploadedFile) {
                throw new TypeMismatchException($fieldName, 'one uploaded file', $value);
            }
            return self::castToType($value, $typeName, $fieldName, $strict);
        }

        if ($type instanceof ReflectionIntersectionType) {
            return $value;
        }

        return $value;
    }

    private static function castToType(mixed $value, string $type, string $fieldName = '', bool $strict = false): mixed
    {
        if ($value === null || $value === '') {
            // A blank or null number under a non-nullable int or float is a
            // 422 naming the field, as ' ' and 'abc' are: it became 0, and a
            // form left empty ordered zero items or paid zero. A nullable
            // field took null before it got here; an absent field keeps its
            // default (no setter runs). A bool keeps checkbox semantics: an
            // unticked or empty box is false.
            if (self::isNumericType($type)) {
                throw new TypeMismatchException($fieldName, $type, $value);
            }

            return match ($type) {
                'bool' => false,
                'string' => '',
                'array' => [],
                default => null,
            };
        }

        // Strict mode: reject values that cannot be meaningfully coerced to the target type.
        // Numbers are checked in every mode: the cast would turn "abc" into 0 and
        // clamp a 20-digit id to PHP_INT_MAX, handing the handler a value the
        // client never sent. That is a malformed request, not a lenient one.
        if (($strict || self::isNumericType($type)) && !self::isTypeCompatible($value, $type)) {
            throw new TypeMismatchException($fieldName, $type, $value);
        }

        return match ($type) {
            'int' => is_scalar($value) ? (int) $value : 0,
            'float' => is_scalar($value) ? (float) $value : 0.0,
            'bool' => self::castToBool($value),
            'string' => is_float($value) ? self::exactFloatString($value, $fieldName) : (is_scalar($value) ? (string) $value : ''),
            'array' => is_array($value) ? $value : [$value],
            default => $value,
        };
    }

    /**
     * A JSON body, which must be an object. A body that did not decode left the
     * payload on its defaults and the handler ran on them; it is a 400 naming
     * the decode error now, before any setter runs. Invalid UTF-8 keeps its
     * TypeMismatch (a 422 naming the body). An empty body is not here: it
     * leaves the defaults, and validate() judges them.
     *
     * @return array<array-key, mixed>
     */
    private static function jsonObject(string $content): array
    {
        // json_decode counts the values inside the deepest container as one more level.
        $decoded = json_decode($content, true, self::JSON_DEPTH + 1, JSON_BIGINT_AS_STRING);
        $error = json_last_error();
        if ($error === JSON_ERROR_UTF8) {
            throw new TypeMismatchException('body', 'valid UTF-8 text', 'invalid bytes');
        }
        if ($error === JSON_ERROR_DEPTH) {
            throw new MalformedRequestBodyException('nested deeper than ' . self::JSON_DEPTH . ' levels');
        }
        if ($error !== JSON_ERROR_NONE) {
            throw new MalformedRequestBodyException(json_last_error_msg());
        }
        // Read from the text: {"0":"a"} and ["a"] decode to the same PHP array.
        if (!is_array($decoded) || !str_starts_with(ltrim($content), '{')) {
            throw new MalformedRequestBodyException('it is ' . get_debug_type($decoded) . ', and the fields are read from an object');
        }

        return $decoded;
    }

    /**
     * A JSON number under a string setter, in the shortest form that reads back
     * as the same float, written in plain digits. (string) rounds to 14 digits:
     * 123456789012.345 became "123456789012.35". The shortest form is what
     * json_encode() prints under serialize_precision -1; its exponent, either
     * way (1.0e+20, 3.0517578125e-5), is written out. Digits a float cannot
     * hold were lost by json_decode() already and are not detected here: a
     * value whose exact digits matter is sent as a JSON string. Big integers
     * do not get here: the body is decoded with JSON_BIGINT_AS_STRING.
     */
    private static function exactFloatString(float $value, string $fieldName): string
    {
        $previous = ini_set('serialize_precision', '-1');
        try {
            $text = json_encode($value);
        } finally {
            if ($previous !== false) {
                ini_set('serialize_precision', $previous);
            }
        }
        if (!is_string($text)) {
            throw new TypeMismatchException($fieldName, 'a finite number', $value);
        }
        if (preg_match('/^(-?)(\d)(?:\.(\d+))?e([+-]\d+)$/i', $text, $m) !== 1) {
            return $text;
        }
        $digits = $m[2] . $m[3];
        $point = 1 + (int) $m[4];
        if ($point <= 0) {
            return $m[1] . '0.' . str_repeat('0', -$point) . rtrim($digits, '0');
        }
        if ($point >= strlen($digits)) {
            return $m[1] . $digits . str_repeat('0', $point - strlen($digits));
        }

        return $m[1] . substr($digits, 0, $point) . '.' . substr($digits, $point);
    }

    private static function holdsInvalidUtf8(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (self::holdsInvalidUtf8($key) || self::holdsInvalidUtf8($item)) {
                    return true;
                }
            }

            return false;
        }

        return is_string($value) && !mb_check_encoding($value, 'UTF-8');
    }

    private static function isNumericType(string $type): bool
    {
        return $type === 'int' || $type === 'float';
    }

    /**
     * Determines whether $value can be meaningfully coerced to $type without semantic loss.
     * Every mode checks int and float; strict mode checks every type.
     */
    private static function isTypeCompatible(mixed $value, string $type): bool
    {
        return match ($type) {
            'int'          => self::isExactInt($value),
            // is_numeric() accepts "1e309", whose cast is INF: a value the client
            // never sent. Only a finite result is the number that was asked for.
            'float'        => (is_int($value) || is_float($value) || is_string($value))
                && is_numeric($value)
                && is_finite((float) $value),
            'string'       => is_scalar($value),
            'bool'         => is_bool($value) || in_array($value, [0, 1, '0', '1', 'true', 'false', 'yes', 'no', 'on', 'off'], true),
            'array'        => is_array($value),
            default        => true, // Objects and unknown types: leave to PHP
        };
    }

    /**
     * is_numeric() is not enough for int: the (int) cast that follows truncates
     * "1.9" to 1 and clamps a 20-digit id to PHP_INT_MAX. Accept only a value
     * whose number is whole and fits, so the cast cannot change it.
     */
    private static function isExactInt(mixed $value): bool
    {
        if (is_int($value)) {
            return true;
        }
        if (is_string($value)) {
            // Decided on the digits, never through a float: `+ 0` rounded
            // "1.0000000000000001" to 1 and "9007199254740993e0" to …992 before
            // the check could see them, so strict mode accepted a changed value.
            return self::isExactIntString($value);
        }
        // 2^63 as a float: PHP_INT_MAX itself is not representable, so the
        // upper bound must be exclusive.
        return is_float($value)
            && floor($value) === $value
            && $value >= -9.2233720368547758E18
            && $value < 9.2233720368547758E18;
    }

    /**
     * A plain integer spelling must fit PHP's int. A decimal or exponent
     * spelling must be whole AND at most 2^53: its (int) cast goes through a
     * float, and only such values survive that exactly.
     */
    private static function isExactIntString(string $value): bool
    {
        $value = trim($value);
        if (preg_match('/^([+-]?)0*(\d+)$/', $value, $m) === 1) {
            return self::magnitudeAtMost($m[2], $m[1] === '-' ? '9223372036854775808' : '9223372036854775807');
        }
        if (preg_match('/^[+-]?(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/', $value, $m) !== 1 || ($m[1] === '' && ($m[2] ?? '') === '')) {
            return false;
        }

        $fraction = $m[2] ?? '';
        $digits = $m[1] . $fraction;
        $shift = (int) ($m[3] ?? 0) - strlen($fraction);
        if ($shift < 0) {
            // Whole only when every digit shifted past the point is a zero.
            if (trim(substr($digits, $shift), '0') !== '') {
                return false;
            }
            $digits = (string) substr($digits, 0, $shift);
        }
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return true;
        }
        if ($shift > 0 && strlen($digits) + $shift > 16) {
            return false;
        }

        return self::magnitudeAtMost($digits . str_repeat('0', max(0, $shift)), '9007199254740992');
    }

    /** Compares two unsigned decimal digit strings without converting either. */
    private static function magnitudeAtMost(string $digits, string $limit): bool
    {
        $digits = ltrim($digits, '0');

        return strlen($digits) < strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) <= 0);
    }

    private static function castToBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            $lower = strtolower($value);
            return in_array($lower, ['1', 'true', 'yes', 'on'], true);
        }
        return (bool) $value;
    }
}
