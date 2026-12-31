<?php

declare(strict_types=1);

namespace Semitexa\Core\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Eval_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Semitexa\Core\Http\PayloadFactory;

/**
 * semitexa.noEval
 *
 * Reports `eval()`, in what a request runs and in commands alike. One class has
 * it: PayloadFactory joins a payload with the traits other modules declare for
 * it (`#[AsPayloadPart]`) into one class, from names of classes already loaded.
 *
 * @implements Rule<Eval_>
 */
final class NoEvalRule implements Rule
{
    /** Printed with every report of this rule: why it exists, and what taught us. */
    private const RATIONALE = 'Why: eval() runs whatever text reaches it, and disable_functions cannot switch it off, so a value of a request that finds a way in is code of the site. Policy since 2026-12-31 (hardening of the web server); no incident on record.';

    public function getNodeType(): string
    {
        return Eval_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($scope->getClassReflection()?->getName() === PayloadFactory::class) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'eval() runs text as code. Name the cases in a match or an array of closures, or have a command write the file (`make:*`); '
                . 'a template is rendered by Twig, which keeps what it compiles.'
            )->tip(self::RATIONALE)->identifier('semitexa.noEval')->build(),
        ];
    }
}
