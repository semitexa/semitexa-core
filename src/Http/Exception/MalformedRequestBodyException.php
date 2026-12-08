<?php

declare(strict_types=1);

namespace Semitexa\Core\Http\Exception;

use Semitexa\Core\Exception\DomainException;
use Semitexa\Core\Http\HttpStatus;

/**
 * A request that declares a JSON body and sends one that is not a JSON object:
 * a syntax error, nesting past the limit, a control character, or a value that
 * is not an object. Answered 400 before any setter runs. A body that failed to
 * decode used to leave the payload on its defaults, and the handler ran on them.
 */
final class MalformedRequestBodyException extends DomainException
{
    public function __construct(private readonly string $reason)
    {
        parent::__construct('The request body is not a JSON object: ' . $reason . '.');
    }

    public function getStatusCode(): HttpStatus
    {
        return HttpStatus::BadRequest;
    }

    public function getErrorContext(): array
    {
        return ['reason' => $this->reason];
    }
}
