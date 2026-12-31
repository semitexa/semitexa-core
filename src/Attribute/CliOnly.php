<?php

declare(strict_types=1);

namespace Semitexa\Core\Attribute;

/**
 * Runs in a command, a worker or a scheduled job, never while a request waits.
 *
 * The web server and the commands run in containers of their own, from two
 * images: the server's has no imagick, pcntl or pcov, and what it spends on
 * one request every other request of the worker waits for. A class that draws
 * a picture, starts a process or forks carries this attribute, and so does the
 * contract it satisfies. {@see \Semitexa\Core\PHPStan\Rules\CliOnlyRule}
 * reports such work in a class without it, and a class without it that injects
 * or builds one with it.
 *
 * A request that needs the work done leaves it where a worker finds it: a row
 * that a scheduled job or a command of yours takes (as `media:work` does), or
 * an event whose listener has `execution: EventExecution::Queued`. That only with a
 * transport a worker reads (`nats`, `database`): with `in-memory`, which is
 * what EVENTS_ASYNC=0 gives (`semitexa/essential`), its listener runs in the
 * web server itself, after the answer.
 *
 * ```php
 * #[AsService]
 * #[CliOnly]
 * final class InvoiceRenderer
 * ```
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class CliOnly {}
