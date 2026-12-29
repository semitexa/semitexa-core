<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Semitexa\Core\PHPStan\Rules\ConfigOnArrayTypeRule;
use Semitexa\Core\PHPStan\Rules\ConfigOnClassTypeRule;
use Semitexa\Core\PHPStan\Rules\EventListenerMissingExecutionRule;
use Semitexa\Core\PHPStan\Rules\InjectedPropertyVisibilityRule;
use Semitexa\Core\PHPStan\Rules\InjectOnScalarTypeRule;
use Semitexa\Core\PHPStan\Rules\TraitInjectionRule;

/**
 * Runs the rules on injection over real code. They compared with Semitexa\Core\Attributes\…, a namespace that was gone
 * since April, so for nine months none of the six reported anything and no test ran one (tk-six-injection-rules-never-fire).
 *
 * @extends RuleTestCase<Rule<covariant \PhpParser\Node>>
 */
final class InjectionAttributeRulesTest extends RuleTestCase
{
    /** @var class-string<Rule<covariant \PhpParser\Node>> */
    private static string $rule = InjectedPropertyVisibilityRule::class;

    protected function getRule(): Rule
    {
        return new (self::$rule)();
    }

    /** @return array<string, array{class-string, string, list<string>}> rule, its identifier, and what it reports: file:line */
    public static function rules(): array
    {
        return [
            'visibility' => [InjectedPropertyVisibilityRule::class, 'semitexa.injectedPropertyVisibility', ['InjectsWrongly.php:21', 'InjectsWrongly.php:24', 'InjectsWrongly.php:27']],
            'scalar' => [InjectOnScalarTypeRule::class, 'semitexa.injectOnScalarType', ['InjectsWrongly.php:30', 'InjectsWrongly.php:33', 'InjectsWrongly.php:36']],
            'trait' => [TraitInjectionRule::class, 'semitexa.traitInjection', ['InjectsInATrait.php:13', 'InjectsInATrait.php:16']],
            'setting of an array' => [ConfigOnArrayTypeRule::class, 'semitexa.configOnArrayType', ['InjectsWrongly.php:39']],
            'setting of a class' => [ConfigOnClassTypeRule::class, 'semitexa.configOnClassType', ['InjectsWrongly.php:42']],
            'execution of a listener' => [EventListenerMissingExecutionRule::class, 'semitexa.eventListenerMissingExecution', ['InjectsWrongly.php:16']],
        ];
    }

    /**
     * @param class-string<Rule<covariant \PhpParser\Node>> $rule
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('rules')]
    public function a_rule_reports_what_it_is_for_and_nothing_else(string $rule, string $identifier, array $expected): void
    {
        self::$rule = $rule;
        $reported = [];
        foreach ($this->gatherAnalyserErrors(array_map(static fn (string $class): string => __DIR__ . '/Fixtures/Injection/' . $class . '.php', ['InjectsInATrait', 'InjectsWrongly', 'InjectsAsItShould'])) as $error) {
            $reported[] = [$error->getIdentifier(), basename($error->getTraitFilePath() ?? $error->getFilePath()) . ':' . $error->getLine()];
        }

        sort($reported);
        self::assertSame(array_map(static fn (string $at): array => [$identifier, $at], $expected), $reported);
    }

    /** A name written as text goes on when the class moves, and the rule falls silent. */
    #[Test]
    public function every_class_of_core_that_a_rule_names_as_text_is_there(): void
    {
        $gone = $named = $namespaces = [];
        $core = \dirname(__DIR__, 3) . '/src';
        foreach (glob($core . '/PHPStan/Rules/*.php') ?: [] as $file) {
            $source = file_get_contents($file);
            self::assertIsString($source, "{$file} cannot be read");
            foreach (token_get_all($source) as $token) {
                if (\is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING && preg_match('/^\'\\\\{0,2}(Semitexa(?:\\\\\\\\|\\\\)Core(?:(?:\\\\\\\\|\\\\)[A-Z]\w*)+)\'$/', $token[1], $match) === 1) {
                    $class = str_replace('\\\\', '\\', $match[1]);
                    $named[] = $class;
                    if (class_exists($class) || interface_exists($class) || trait_exists($class)) {
                        continue;
                    }
                    is_dir($core . strtr(substr($class, \strlen('Semitexa\Core')), '\\', '/')) ? $namespaces[] = $class : $gone[] = basename($file) . ': ' . $class;
                }
            }
        }

        self::assertContains(\Semitexa\Core\Session\SessionInterface::class, $named, 'the names were found');
        self::assertSame([], $gone);
        // verify:accept-test-change a folder stood in for any class that had moved; the namespaces a rule is about are named here
        self::assertSame(['Semitexa\Core\Contract'], array_values(array_unique($namespaces)), 'a folder of that name is there, and no class: was the class moved?');
    }
}
