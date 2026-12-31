<?php

declare(strict_types=1);

namespace Semitexa\Core\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FileNode;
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
 * It reads the file, not the analysed code: PHPStan analyses a trait only in the
 * classes that use it, and a payload part has none but what the factory makes.
 *
 * @implements Rule<FileNode>
 */
final class NoEvalRule implements Rule
{
    /** Printed with every report of this rule: why it exists, and what taught us. */
    private const RATIONALE = 'Why: eval() runs whatever text reaches it, and disable_functions cannot switch it off, so a value of a request that finds a way in is code of the site. Policy since 2026-12-31 (hardening of the web server); no incident on record.';

    public function getNodeType(): string
    {
        return FileNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $file = $node->getNodes();
        $finder = new NodeFinder();
        // isset(): PHPStan's node of a class without a name leaves that property unset.
        $isFactory = static fn (Node $found): bool => $found instanceof Class_ && isset($found->namespacedName) && $found->namespacedName->toString() === PayloadFactory::class;
        if ($finder->findFirst($file, $isFactory) !== null) {
            return [];
        }

        return array_map(
            static fn (Eval_ $eval) => RuleErrorBuilder::message(
                'eval() runs text as code. Name the cases in a match or an array of closures, or have a command write the file (`make:*`); '
                . 'a template is rendered by Twig, which keeps what it compiles.'
            )->line($eval->getStartLine())->tip(self::RATIONALE)->identifier('semitexa.noEval')->build(),
            array_values($finder->findInstanceOf($file, Eval_::class)),
        );
    }
}
