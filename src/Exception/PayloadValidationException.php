<?php

declare(strict_types=1);

namespace Semitexa\Core\Exception;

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
     * answer. The first error always stays; past either limit the rest is
     * dropped and one entry says how many fields were not reported.
     *
     * @param array<string, list<string>> $errors
     * @return array<string, list<string>>
     */
    private static function capped(array $errors): array
    {
        if (count($errors) <= self::MAX_FIELDS && strlen(serialize($errors)) <= self::MAX_BYTES) {
            return $errors;
        }

        $kept = [];
        $bytes = 0;
        foreach ($errors as $field => $messages) {
            $size = strlen($field) + array_sum(array_map('strlen', $messages));
            if ($kept !== [] && (count($kept) >= self::MAX_FIELDS - 1 || $bytes + $size > self::MAX_BYTES)) {
                break;
            }
            $kept[$field] = $messages;
            $bytes += $size;
        }
        $dropped = count($errors) - count($kept);
        $kept[self::TRUNCATED_FIELD] = [sprintf('Validation stopped reporting after %d failed fields; %d more were not reported.', count($kept), $dropped)];

        return $kept;
    }
}
