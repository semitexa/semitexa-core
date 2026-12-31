<?php

declare(strict_types=1);

namespace Semitexa\Core\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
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
 * pcntl alone is let through in a class that asks function_exists() for the
 * function it calls: the server's image has no pcntl, and such a class works
 * without it. Asked anywhere in the class, since the answer may be kept in a
 * property for another method (orm's LeaseRenewal). The packages that are
 * commands from end to end are not looked at.
 *
 * Every node, not a class and what is found in it: a trait's body is no part of
 * the class that uses it, and PHPStan reads it in that class's place.
 *
 * @implements Rule<Node>
 */
final class CliOnlyRule implements Rule
{
    /** Printed with every report of this rule: why it exists, and what taught us. */
    private const RATIONALE = 'Why: the web server runs from an image without imagick and pcntl, and a worker serves nobody else while one request draws a picture or waits for a process. Learned 2026-12-31: every upload was decoded by imagick inside its request, up to 290 MB for one photo, only to learn its size.';

    private const STARTS_A_PROCESS = ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen'];

    /** The tools a developer runs, and tests. */
    private const NOT_LOOKED_AT = ['\\Semitexa\\Dev\\', '\\Semitexa\\McpDev\\', '\\Semitexa\\ProjectGraph\\', '\\Semitexa\\Update\\', '\\Tests\\'];

    /** @var array<string, list<string>> class name => the functions it asks function_exists() for */
    private array $asked = [];

    /** @param list<string> $notLookedAt parts of class names, with a leading backslash */
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly array $notLookedAt = self::NOT_LOOKED_AT,
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        // Comes before anything in the class does.
        if ($node instanceof Node\Stmt\Class_ && $node->namespacedName !== null) {
            $this->asked[$node->namespacedName->toString()] = self::functionsAskedFor($node);

            return $this->unmarkedContracts($node, $node->namespacedName->toString());
        }
        $what = match (true) {
            $node instanceof Expr => $this->heavy($node, $scope),
            $node instanceof Node\Stmt\Property => $this->injected($node),
            default => null,
        };
        $class = $scope->getClassReflection();

        return $what === null || $class === null || $this->mayDoIt($class)
            ? []
            : [self::error(sprintf('%s %s, and a request may build it.', $class->getDisplayName(), $what), $node->getStartLine())];
    }

    private function mayDoIt(ClassReflection $class): bool
    {
        foreach ($this->notLookedAt as $part) {
            if (str_contains('\\' . $class->getName(), $part)) {
                return true;
            }
        }

        return $class->isAnonymous()
            || $class->is(\PHPUnit\Framework\TestCase::class)
            || $class->is(\Symfony\Component\Console\Command\Command::class)
            || $this->isCliOnly($class);
    }

    /** What the class does here that is a command's work, or null. */
    private function heavy(Expr $node, Scope $scope): ?string
    {
        if ($node instanceof Expr\ShellExec || self::isCall($node, self::STARTS_A_PROCESS)) {
            return 'starts a process';
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && str_starts_with($node->name->toLowerString(), 'pcntl_') && !$this->isAsked($node->name->toLowerString(), $scope)) {
            return sprintf('calls %s(), which the web server does not have', $node->name->toString());
        }
        $name = match (true) {
            $node instanceof Expr\New_, $node instanceof Expr\StaticCall => $node->class,
            // $container->get(Heavy::class)
            $node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'get'
                && ($node->args[0] ?? null) instanceof Node\Arg && self::isClassName($node->args[0]->value) => $node->args[0]->value->class,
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
        // A factory names what it makes in the attribute: InjectAsFactory(of: Contract::class).
        $type = self::factoryOf($property->attrGroups) ?? ($property->type instanceof Node\NullableType ? $property->type->type : $property->type);

        return $type instanceof Node\Name && $this->isCliOnlyName($type->toString())
            ? sprintf('injects %s, which is #[CliOnly]', $type->getLast())
            : null;
    }

    /**
     * Whoever injects the contract gets the marked class and sees no mark.
     *
     * @return list<IdentifierRuleError>
     */
    private function unmarkedContracts(Node\Stmt\Class_ $node, string $name): array
    {
        if (!$this->isCliOnlyName($name)) {
            return [];
        }
        $class = $this->reflectionProvider->getClass($name);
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

    /** @param array<Node\AttributeGroup> $groups */
    private static function factoryOf(array $groups): ?Node
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                foreach ($attribute->name->toString() === InjectAsFactory::class ? $attribute->args : [] as $position => $argument) {
                    if (($argument->name?->toString() ?? ($position === 0 ? 'of' : '')) === 'of' && self::isClassName($argument->value)) {
                        return $argument->value->class;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Heavy::class, and not another constant of the class.
     *
     * @phpstan-assert-if-true Expr\ClassConstFetch $value
     */
    private static function isClassName(Expr $value): bool
    {
        return $value instanceof Expr\ClassConstFetch && $value->name instanceof Node\Identifier && $value->name->toLowerString() === 'class';
    }

    /** By the class, or right before the call: a trait's body is not in the class that was read. */
    private function isAsked(string $function, Scope $scope): bool
    {
        return in_array($function, $this->asked[$scope->getClassReflection()?->getName() ?? ''] ?? [], true)
            || $scope->isInFunctionExists($function);
    }

    /** @return list<string> */
    private static function functionsAskedFor(Node\Stmt\Class_ $class): array
    {
        $asked = [];
        foreach ((new NodeFinder())->findInstanceOf($class->stmts, Expr\FuncCall::class) as $call) {
            $function = ($call->args[0] ?? null) instanceof Node\Arg ? $call->args[0]->value : null;
            if ($function instanceof Node\Scalar\String_ && self::isCall($call, ['function_exists'])) {
                $asked[] = strtolower($function->value);
            }
        }

        return $asked;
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
