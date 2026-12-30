<?php

declare(strict_types=1);

namespace Semitexa\Core\Attribute;

use Attribute;
use Semitexa\Core\Queue\HandlerExecution;

/**
 * Marks a class as an HTTP payload (request) handler.
 * Match by (payload, resource): this handler runs for the given Payload and builds the given Resource.
 *
 * Several handlers of one pair run one after another on one resource, the highest `priority` first (0 when it is not
 * given): a project's handler of a package's payload says a negative one to change what the package's own handler has
 * built. Listeners go the other way round, the lowest first.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS)]
class AsPayloadHandler
{
    public readonly ?string $doc;

    public function __construct(
        public string $payload,
        public string $resource,
        public HandlerExecution|string|null $execution = null,
        public ?string $transport = null,
        public ?string $queue = null,
        public ?int $priority = null,
        public int $maxRetries = 0,
        public int $retryDelay = 0,
        ?string $doc = null,
    ) {
        $this->doc = $doc;
    }
}
