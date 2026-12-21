<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * A class says it belongs to an app the catalog cannot vouch for: a #[PartOfApp] that names no
 * app, an app whose name another app also took, or an app that could not be read.
 *
 * A door maps it to {@see AppAccessDecision::Refused} for that one class, never to "no app": a
 * mistake in one app must neither open it nor take the other apps down (review, Fable).
 */
final class UnknownAppException extends \RuntimeException
{
}
