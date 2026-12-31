<?php

declare(strict_types=1);

namespace Semitexa\Core\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\Container;
use PHPStan\Parser\Parser;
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
 * A class that is not marked #[CliOnly] may be built by a request, and does no work that belongs to a command: it draws
 * no picture with imagick, starts no process, forks nothing, and neither
 * injects nor builds a class marked #[CliOnly]. A command, a class marked
 * #[CliOnly] and a test may.
 *
 * pcntl alone is let through in a class that asks whether it is there: the
 * server's image has none, and such a class works without it. Asked for any of
 * its functions, which come together, and anywhere in the class or a trait of
 * it, since the answer may be kept in a property for another method (orm's
 * LeaseRenewal).
 * Imagick is not: where it is there, a request would draw with it. The packages
 * that are commands from end to end are not looked at.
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

    /** @var array<string, bool> class name => whether it asks if pcntl is there */
    private array $asksForPcntl = [];

    /** @param list<string> $notLookedAt parts of class names, with a leading backslash */
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly Container $container,
        private readonly array $notLookedAt = self::NOT_LOOKED_AT,
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof Node\Stmt\ClassLike && $node->namespacedName !== null) {
            $name = $node->namespacedName->toString();

            return $this->isNotLookedAt($name) ? [] : $this->unmarkedContracts($node, $name);
        }
        $what = match (true) {
            $node instanceof Expr => $this->heavy($node, $scope),
            $node instanceof Node\Stmt\Property => $this->injected($node),
            default => null,
        };
        $class = $scope->getClassReflection();

        return $what === null || $class === null || $this->mayDoIt($class)
            ? []
            : [self::error(sprintf('%s %s, and nothing keeps a request from building it.', $class->getDisplayName(), $what), $node->getStartLine())];
    }

    private function isNotLookedAt(string $name): bool
    {
        return array_any($this->notLookedAt, static fn (string $part): bool => str_contains('\\' . $name, $part));
    }

    private function mayDoIt(ClassReflection $class): bool
    {
        return $this->isNotLookedAt($class->getName())
            || $class->isAnonymous()
            || $class->is(\PHPUnit\Framework\TestCase::class)
            || $class->is(\Symfony\Component\Console\Command\Command::class)
            || $this->isCliOnly($class);
    }

    /** What the class does here that is a command's work, or null. */
    private function heavy(Expr $node, Scope $scope): ?string
    {
        $function = $this->functionOf($node, $scope);
        if ($node instanceof Expr\ShellExec || in_array($function, self::STARTS_A_PROCESS, true)) {
            return 'starts a process';
        }
        if (str_starts_with($function, 'pcntl_') && !$scope->isInFunctionExists($function) && !$this->asksForPcntl($scope->getClassReflection())) {
            return sprintf('calls %s(), which the web server does not have', $function);
        }
        $name = match (true) {
            $node instanceof Expr\New_, $node instanceof Expr\StaticCall => $node->class,
            // $container->get(Heavy::class)
            $node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), ['get', 'getornull', 'resolve'], true)
                && ($node->args[0] ?? null) instanceof Node\Arg && self::isClassName($node->args[0]->value) => $node->args[0]->value->class,
            default => null,
        };
        if (!$name instanceof Node\Name) {
            return null;
        }
        if ($this->startsAProcess($name->toString(), $node)) {
            return 'starts a process';
        }
        if (preg_match('/^Imagick(Draw|Pixel|PixelIterator|Kernel)?$/i', $name->toString()) === 1) {
            return 'draws with imagick';
        }

        return $this->isCliOnlyName($name->toString()) ? sprintf('uses %s, which is #[CliOnly]', $name->getLast()) : null;
    }

    /** Symfony's Process and what is made of it, Swoole's, and Swoole's exec() in a coroutine. */
    private function startsAProcess(string $class, Expr $node): bool
    {
        if (in_array(ltrim($class, '\\'), ['Swoole\Coroutine', 'Swoole\Coroutine\System', 'Co'], true)) {
            return $node instanceof Expr\StaticCall && $node->name instanceof Node\Identifier && $node->name->toLowerString() === 'exec';
        }
        if (!$this->reflectionProvider->hasClass($class)) {
            return false;
        }
        $reflection = $this->reflectionProvider->getClass($class);

        return $reflection->is(\Symfony\Component\Process\Process::class) || $reflection->is(\Swoole\Process::class) && $node instanceof Expr\New_;
    }

    private function injected(Node\Stmt\Property $property): ?string
    {
        if (!self::hasAttribute($property->attrGroups, [InjectAsReadonly::class, InjectAsMutable::class, InjectAsFactory::class])) {
            return null;
        }
        $type = $property->type instanceof Node\NullableType ? $property->type->type : $property->type;
        // A factory names what it makes in the attribute, InjectAsFactory(of: Contract::class), or is the contract's own Factory* interface.
        $names = [self::factoryOf($property->attrGroups), ...($type instanceof Node\UnionType ? $type->types : [$type])];
        foreach ($names as $name) {
            if (!$name instanceof Node\Name) {
                continue;
            }
            $made = (string) preg_replace('/(^|\\\\)Factory(?=\w+$)/', '$1', $name->toString());
            foreach (array_unique([$name->toString(), $made]) as $class) {
                if ($this->isCliOnlyName($class)) {
                    return sprintf('injects %s, which is #[CliOnly]', $name->getLast());
                }
            }
        }

        return null;
    }

    /**
     * Whoever injects the contract gets the marked class and sees no mark.
     *
     * @return list<IdentifierRuleError>
     */
    private function unmarkedContracts(Node\Stmt\ClassLike $node, string $name): array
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

    /** Read from the file: a trait is in another one, whose nodes are not at hand here. */
    private function asksForPcntl(?ClassReflection $class): bool
    {
        if ($class === null) {
            return false;
        }

        return $this->asksForPcntl[$class->getName()] ??= array_any([$class, ...$class->getTraits(true)], function (ClassReflection $part): bool {
            // By its name, since PHPStan has several: this one keeps the bodies of
            // methods, of a file that is not analysed too.
            $parser = $this->container->getService('currentPhpVersionRichParser');
            \assert($parser instanceof Parser);
            $finder = new NodeFinder();
            $body = $finder->findFirst(
                $part->getFileName() === null ? [] : $parser->parseFile($part->getFileName()),
                // isset(): PHPStan's node of a class without a name leaves that property unset.
                static fn (Node $node): bool => $node instanceof Node\Stmt\ClassLike && isset($node->namespacedName) && $node->namespacedName->toString() === $part->getName(),
            );

            return $body !== null && $finder->findFirst([$body], self::isTheQuestion(...)) !== null;
        });
    }

    /** extension_loaded('pcntl'), or function_exists() of one of its functions; an alias of either is resolved by the parser. */
    private static function isTheQuestion(Node $node): bool
    {
        if (!$node instanceof Expr\FuncCall || !$node->name instanceof Node\Name) {
            return false;
        }
        $of = ($node->args[0] ?? null) instanceof Node\Arg ? $node->args[0]->value : null;

        return $of instanceof Node\Scalar\String_ && match ($node->name->toLowerString()) {
            'extension_loaded' => strtolower($of->value) === 'pcntl',
            'function_exists', 'is_callable' => str_starts_with(strtolower(ltrim($of->value, '\\')), 'pcntl_'),
            default => false,
        };
    }

    /** The function a node calls, in lower case, or ''. One of the project's own by the same name is another. */
    private function functionOf(Node $node, Scope $scope): string
    {
        if (!$node instanceof Expr\FuncCall || !$node->name instanceof Node\Name) {
            return '';
        }

        return strtolower($this->reflectionProvider->resolveFunctionName($node->name, $scope) ?? $node->name->toString());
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
        return RuleErrorBuilder::message($message . ' Mark the class #[CliOnly] and reach it through a command or a scheduled job, or through a queued listener whose transport a worker reads (nats, database): with in-memory, which EVENTS_ASYNC=0 gives, it runs in the web server.')
            ->line($line)
            ->tip(self::RATIONALE)->identifier('semitexa.cliOnly')->build();
    }
}
