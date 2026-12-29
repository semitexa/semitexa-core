<?php

declare(strict_types=1);

namespace Semitexa\Core\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Semitexa\Core\Application\Console\Command\LintResponsesCommand;
use Semitexa\Core\Contract\ExceptionResponseMapperInterface;
use Semitexa\Core\HttpResponse;

/**
 * semitexa.directResponseConstruction
 *
 * Flags `new HttpResponse(` and `HttpResponse::` static calls in application code, under whatever name the class is
 * imported. `lint:responses` reads the same by text, and says what is no application code for both.
 *
 * @implements Rule<Node>
 */
final class DirectResponseConstructionRule implements Rule
{
    /** Printed with every report of this rule: why it exists, and what taught us. */
    private const RATIONALE = 'Why: an HttpResponse built in application code skips ResponseRenderer, so the route\'s produces list, the CSP nonce and the deferred-region manifest are never applied to it. Policy since 2026-03-28; no incident on record.';

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $isResponseNew = $node instanceof New_
            && $node->class instanceof Node\Name
            && $this->isResponseClass($node->class);

        $isResponseStatic = $node instanceof StaticCall
            && $node->class instanceof Node\Name
            && $this->isResponseClass($node->class);

        if (!$isResponseNew && !$isResponseStatic) {
            return [];
        }

        // An exception mapper is asked for one by its contract, wherever it lives; the kernel makes its own.
        if (LintResponsesCommand::standsOutsideTheHandlers($scope->getFile())
            || ($isResponseNew && str_contains(str_replace('\\', '/', $scope->getFile()), 'semitexa-core/'))
            || $scope->getClassReflection()?->implementsInterface(ExceptionResponseMapperInterface::class) === true) {
            return [];
        }

        $action = $isResponseNew ? 'new HttpResponse(' : 'HttpResponse:: static call';
        return [
            RuleErrorBuilder::message(
                sprintf(
                    '%s is forbidden in application code. '
                    . 'Handlers must return ResourceInterface DTOs. '
                    . 'Only framework kernel code (Http/, Pipeline/, Lifecycle/) may construct HttpResponse objects.',
                    $action,
                )
            )->tip(self::RATIONALE)->identifier('semitexa.directResponseConstruction')->build(),
        ];
    }

    private function isResponseClass(Node\Name $name): bool
    {
        $resolved = $name->getAttribute('resolvedName');
        if ($resolved instanceof Node\Name) {
            return $resolved->toString() === HttpResponse::class;
        }

        return $name->toString() === HttpResponse::class;
    }
}
