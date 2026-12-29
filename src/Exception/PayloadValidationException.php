<?php

declare(strict_types=1);

namespace Semitexa\Core\Exception;

use Semitexa\Core\Support\Str;

/**
 * Validation that failed in the PIPELINE, before any handler ran.
 *
 * The distinction from a plain {@see ValidationException} is where it was
 * raised, and that decides the response shape:
 *
 *  - A handler throwing ValidationException is stating a DOMAIN rule, and its
 *    answer is the domain envelope — `{error, message, context}` — pinned by
 *    ExceptionMapperEnvelopeTest.
 *  - Hydration and `ValidatablePayloadInterface::validate()` failing is the
 *    REQUEST being malformed, and its answer has always been the flat
 *    `{errors: {field: [message]}}` with 422, pinned by eleven test files
 *    including RuntimeValidationPipelineTest.
 *
 * RouteExecutor used to encode that difference by returning the flat body
 * directly from the hydrate/validate stage, which meant pipeline validation
 * never reached an ExceptionResponseMapperInterface at all — so an
 * #[ExternalApi] route, whose whole contract is a machine-facing envelope, got
 * the flat shape instead. The mapper knew how to answer; it was never asked.
 *
 * Carrying the distinction as a TYPE lets both mappers answer correctly: core
 * renders the flat body, and semitexa-api renders the API envelope because this
 * is still a DomainException.
 */
class PayloadValidationException extends ValidationException
{
    /**
     * @param array<string, list<string>> $errors
     * @param object|null $payload the payload as hydrated, holding what was
     *        submitted: a HandlesInvalidPayloadInterface handler shows it again
     */
    public function __construct(array $errors, public readonly ?object $payload = null)
    {
        parent::__construct(self::capped($errors));
    }

    /** At most this many entries in the 422, the cut-short note included. */
    public const int MAX_FIELDS = 1000;

    /** At most this many bytes of field names plus messages in the 422. */
    public const int MAX_BYTES = 262_144;

    /** The field that says the list was cut short. */
    public const string TRUNCATED_FIELD = '_truncated';

    /**
     * A request with 200,000 bad list items must not get a 200,000-field
     * answer. The first error always stays (its first message cut to fit when
     * it alone would pass the byte limit); past either limit the rest is
     * dropped and one note says how many fields were not reported. Bytes are
     * field names plus messages, the same measure for the check and the cut,
     * and the cut leaves room for the note itself.
     *
     * @param array<string, list<string>> $errors
     * @return array<string, list<string>>
     */
    private static function capped(array $errors): array
    {
        $sizes = [];
        foreach ($errors as $field => $messages) {
            // A numeric field name arrives as an int key.
            $sizes[] = strlen((string) $field) + array_sum(array_map('strlen', $messages));
        }
        if (count($errors) <= self::MAX_FIELDS && array_sum($sizes) <= self::MAX_BYTES) {
            return $errors;
        }

        $noteRoom = strlen(self::TRUNCATED_FIELD) + strlen(self::note(PHP_INT_MAX, PHP_INT_MAX, true));
        $cut = false;
        $kept = [];
        $bytes = 0;
        foreach ($errors as $field => $messages) {
            $size = $sizes[count($kept)];
            if ($kept !== [] && (count($kept) >= self::MAX_FIELDS - 1 || $bytes + $size > self::MAX_BYTES - $noteRoom)) {
                break;
            }
            if ($kept === [] && $size > self::MAX_BYTES - $noteRoom) {
                // The first error stays, but not past the limit: its first
                // message is cut to what fits beside the note (UTF-8 kept whole).
                $messages = [Str::cut($messages[0] ?? '', self::MAX_BYTES - $noteRoom - strlen((string) $field))];
                $size = strlen((string) $field) + strlen($messages[0]);
                $cut = true;
            }
            $kept[$field] = $messages;
            $bytes += $size;
        }
        $reported = count($kept);
        // A field the payload itself named _truncated keeps its messages; the note joins them.
        $kept[self::TRUNCATED_FIELD] = [...($kept[self::TRUNCATED_FIELD] ?? []), self::note($reported, count($errors) - $reported, $cut)];

        return $kept;
    }

    private static function note(int $reported, int $dropped, bool $cut): string
    {
        $note = $dropped > 0
            ? sprintf('Validation stopped reporting after %d failed fields; %d more were not reported.', $reported, $dropped)
            : 'Every failed field is reported.';

        return $cut ? $note . ' The first message was cut to fit the response limit.' : $note;
    }
}
