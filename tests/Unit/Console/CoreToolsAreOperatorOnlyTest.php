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
            // Grouped (#[Other, AsTool(...)]) and qualified (#[\Semitexa\Core\Tool\AsTool(...)]) forms too.
            // A docblock that names the attribute matches as well; reflection then finds none on it.
            if (preg_match('/#\[[^\]]*\bAsTool\(/', $source) !== 1) {
                continue;
            }
            $class = 'Semitexa\\Core\\' . str_replace('/', '\\', substr($file->getPathname(), strlen($src) + 1, -4));
            self::assertTrue(class_exists($class) || interface_exists($class) || enum_exists($class), "{$class} does not load");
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
}
