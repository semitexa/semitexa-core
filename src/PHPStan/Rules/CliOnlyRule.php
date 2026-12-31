<?php

declare(strict_types=1);

namespace Semitexa\Core\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use Semitexa\Core\Attribute\CliOnly;
use Semitexa\Core\Attribute\InjectAsFactory;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;

/**
 * semitexa.cliOnly
 *
 * A class a request may build does no work that belongs to a command: it draws
 * no picture with imagick, starts no process, forks nothing, and neither
 * injects nor builds a class marked #[CliOnly]. A command, a class marked
 * #[CliOnly] and a test may.
 *
 * pcntl alone is let through where the class asks function_exists() first: the
 * server's image has no pcntl, and such a class works without it. The packages
 * that are commands from end to end are not looked at.
 *
 * @implements Rule<InClassNode>
 */
final class CliOnlyRule implements Rule
{
    /** Printed with every report of this rule: why it exists, and what taught us. */
    private const RATIONALE = 'Why: the web server runs from an image without imagick and pcntl, and a worker serves nobody else while one request draws a picture or waits for a process. Learned 2026-12-31: every upload was decoded by imagick inside its request, up to 290 MB for one photo, only to learn its size.';

    private const STARTS_A_PROCESS = ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen'];

    /** The tools a developer runs, and tests. */
    private const NOT_LOOKED_AT = ['\\Semitexa\\Dev\\', '\\Semitexa\\McpDev\\', '\\Semitexa\\ProjectGraph\\', '\\Semitexa\\Update\\', '\\Tests\\'];

    /** @param list<string> $notLookedAt parts of class names, with a leading backslash */
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly array $notLookedAt = self::NOT_LOOKED_AT,
    ) {}

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        if ($class->isAnonymous() || $class->is(\PHPUnit\Framework\TestCase::class)) {
            return [];
        }
        foreach ($this->notLookedAt as $part) {
            if (str_contains('\\' . $class->getName(), $part)) {
                return [];
            }
        }
        if ($this->isCliOnly($class)) {
            return $this->unmarkedContracts($class, $node);
        }
        if ($class->is(\Symfony\Component\Console\Command\Command::class)) {
            return [];
        }

        $errors = [];
        $finder = new NodeFinder();
        $original = $node->getOriginalNode();
        $guarded = $finder->findFirst($original->stmts, static fn (Node $n): bool => self::isCall($n, ['function_exists', 'extension_loaded'])) !== null;
        foreach ($finder->find($original->stmts, static fn (Node $n): bool => $n instanceof Expr || $n instanceof Node\Stmt\Property) as $found) {
            $what = match (true) {
                $found instanceof Node\Stmt\Property => $this->injected($found),
                default => $this->heavy($found, $guarded),
            };
            if ($what !== null) {
                $errors[] = self::error(sprintf('%s %s, and a request may build it.', $class->getDisplayName(), $what), $found->getStartLine());
            }
        }

        return $errors;
    }

    /** What the class does here that is a command's work, or null. */
    private function heavy(Node $node, bool $guarded): ?string
    {
        if ($node instanceof Expr\ShellExec || self::isCall($node, self::STARTS_A_PROCESS)) {
            return 'starts a process';
        }
        if (!$guarded && $node instanceof Expr\FuncCall && $node->name instanceof Node\Name && str_starts_with($node->name->toLowerString(), 'pcntl_')) {
            return sprintf('calls %s(), which the web server does not have', $node->name->toString());
        }
        $name = match (true) {
            $node instanceof Expr\New_, $node instanceof Expr\StaticCall => $node->class,
            // $container->get(Heavy::class)
            $node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'get'
                && ($node->args[0] ?? null) instanceof Node\Arg && $node->args[0]->value instanceof Expr\ClassConstFetch => $node->args[0]->value->class,
            default => null,
        };
        if (!$name instanceof Node\Name) {
            return null;
        }
        if ($name->toString() === \Symfony\Component\Process\Process::class) {
            return 'starts a process';
        }
        if (preg_match('/^Imagick(Draw|Pixel|PixelIterator|Kernel)?$/i', $name->toString()) === 1) {
            return 'draws with imagick';
        }

        return $this->isCliOnlyName($name->toString()) ? sprintf('uses %s, which is #[CliOnly]', $name->getLast()) : null;
    }

    private function injected(Node\Stmt\Property $property): ?string
    {
        if (!self::hasAttribute($property->attrGroups, [InjectAsReadonly::class, InjectAsMutable::class, InjectAsFactory::class])) {
            return null;
        }
        $type = $property->type instanceof Node\NullableType ? $property->type->type : $property->type;

        return $type instanceof Node\Name && $this->isCliOnlyName($type->toString())
            ? sprintf('injects %s, which is #[CliOnly]', $type->getLast())
            : null;
    }

    /**
     * Whoever injects the contract gets the marked class and sees no mark.
     *
     * @return list<IdentifierRuleError>
     */
    private function unmarkedContracts(ClassReflection $class, InClassNode $node): array
    {
        $errors = [];
        foreach ($class->getNativeReflection()->getAttributes(SatisfiesServiceContract::class) as $attribute) {
            $contract = $attribute->getArguments()['of'] ?? $attribute->getArguments()[0] ?? null;
            if (is_string($contract) && $this->reflectionProvider->hasClass($contract) && !$this->isCliOnlyName($contract)) {
                $errors[] = self::error(sprintf('%s is #[CliOnly] and its contract %s is not: a class that injects the contract does not see it.', $class->getDisplayName(), $contract), $node->getStartLine());
            }
        }

        return $errors;
    }

    private function isCliOnlyName(string $name): bool
    {
        return $this->reflectionProvider->hasClass($name) && $this->isCliOnly($this->reflectionProvider->getClass($name));
    }

    private function isCliOnly(ClassReflection $class): bool
    {
        for ($at = $class; $at !== null; $at = $at->getParentClass()) {
            if ($at->getNativeReflection()->getAttributes(CliOnly::class) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $functions */
    private static function isCall(Node $node, array $functions): bool
    {
        return $node instanceof Expr\FuncCall && $node->name instanceof Node\Name && in_array($node->name->toLowerString(), $functions, true);
    }

    /**
     * @param array<Node\AttributeGroup> $groups
     * @param list<class-string> $names
     */
    private static function hasAttribute(array $groups, array $names): bool
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                if (in_array($attribute->name->toString(), $names, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function error(string $message, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message($message . ' Mark the class #[CliOnly] and reach it through a command, a queued listener or a scheduled job.')
            ->line($line)
            ->tip(self::RATIONALE)->identifier('semitexa.cliOnly')->build();
    }
}
