<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tool\AsTool;

/**
 * Core is a composer-plugin, not a module, so the tenant scope finds no module
 * for its tools: cache:clear and contracts:list act for the whole install.
 * Each core tool says operatorOnly itself, and a new one must too.
 *
 * #[AsTool] lives in core now, so the attribute is read by reflection; while
 * it was #[AsAiSkill] from semitexa/llm, which core does not require, this
 * test had to read tokens.
 */
final class CoreToolsAreOperatorOnlyTest extends TestCase
{
    #[Test]
    public function every_core_tool_is_marked_operator_only(): void
    {
        // verify:accept-test-change the token scanner and its own test are gone: #[AsTool] is core's, so reflection reads it
        $src = dirname(__DIR__, 3) . '/src';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source, 'cannot read ' . $file->getPathname());
            if (!self::declaresAsTool($source)) {
                continue;
            }
            $class = 'Semitexa\\Core\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($src) + 1, -4));
            self::assertTrue(class_exists($class), "{$class} does not load");
            foreach ((new \ReflectionClass($class))->getAttributes(AsTool::class) as $attribute) {
                $found[$class] = $attribute->newInstance()->operatorOnly;
            }
        }
        ksort($found);

        self::assertSame([
            'Semitexa\Core\Application\Console\Command\CacheClearCommand' => true,
            'Semitexa\Core\Application\Console\Command\ContractsListCommand' => true,
        ], $found);
    }

    /**
     * Whether an attribute group in $source names AsTool: read from the
     * tokens, so a comment does not count, and a grouped (#[Other(['x']),
     * AsTool(...)]), aliased-path or qualified form does (CodeRabbit, core#300).
     * Not every core file can be loaded here (the composer plugin needs
     * Composer), so only a file that names it is reflected.
     */
    private static function declaresAsTool(string $source): bool
    {
        $depth = 0;
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->id === T_ATTRIBUTE) {
                $depth = 1;
                continue;
            }
            if ($depth === 0) {
                continue;
            }
            if ($token->text === '[') {
                $depth++;
            } elseif ($token->text === ']') {
                $depth--;
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                && preg_match('/(^|\\\\)AsTool$/', $token->text) === 1) {
                return true;
            }
        }

        return false;
    }

    #[Test]
    public function the_scan_finds_every_form_and_skips_comments(): void
    {
        self::assertTrue(self::declaresAsTool("<?php\n#[Other(['x']), AsTool(name: 'probe')]\nfinal class A {}"));
        self::assertTrue(self::declaresAsTool("<?php\n#[\\Semitexa\\Core\\Tool\\AsTool(name: 'probe')]\nfinal class A {}"));
        self::assertTrue(self::declaresAsTool("<?php\n#[AsTool]\nfinal class A {}"));
        self::assertFalse(self::declaresAsTool("<?php\n/** #[AsTool(name: 'x')] */\n#[Other]\nfinal class A {}"));
        self::assertFalse(self::declaresAsTool("<?php\n#[NotAsTool]\nfinal class A {}"));
    }
}
