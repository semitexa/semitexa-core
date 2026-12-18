<?php

declare(strict_types=1);

/**
 * Local module-structure extension for `packages/semitexa-core`.
 *
 * STRICTLY ADDITIVE (see the orm/ssr extensions for the pattern). semitexa-core
 * predates the structure spec and hosts framework subsystems at src/ root that
 * are core-only public API. This revision authorizes ONLY what a change has
 * actually needed so far — everything else at core's src/ root remains an
 * open Architecture Question and is NOT silently legalized:
 *
 *   - Server/Lifecycle/ — the worker lifecycle subsystem (phases, context,
 *     invoker, registry, listener contract + core-owned listeners such as
 *     ClearWorkerTimersListener/WorkerTimerRegistry). The whole subsystem
 *     already lives here; new members belong next to it, not in a
 *     validator-appeasing location.
 *   - Tool/ — #[AsTool] and what reads it (ToolRegistry, ToolDefinition,
 *     ToolInterface, ToolResult, ToolCall): the tools any surface offers an
 *     agent, MCP's vocabulary. Core owns it so semitexa/mcp and semitexa/llm
 *     both read it without one depending on the other (09.12).
 *   - Cli/ — console commands on Payload DTOs (tk-console-payload-contract-design,
 *     approved 16.12): how the console reads an #[AsCommand] Payload DTO (its
 *     definition, input, result and progress). Console/ keeps the Symfony
 *     kernel, whose rule allows Application.php, BaseCommand.php and Runtime/
 *     only; this is the contract that kernel will run (18.12).
 */

use Semitexa\Dev\Application\Service\Ai\Verify\Structure\LocalModuleStructureExtension;
use Semitexa\Dev\Application\Service\Ai\Verify\Structure\ModuleStructureRule;

// semitexa/dev reads this file and is a dev-only package: without it there is nothing to extend.
// @phpstan-ignore semitexa.explicitOptionalDependency, semitexa.explicitOptionalDependency
if (!class_exists(LocalModuleStructureExtension::class) || !class_exists(ModuleStructureRule::class)) {
    return null;
}

return new LocalModuleStructureExtension(
    package: 'core',
    topLevelDirectories: [
        'Server',
        'Tool',
        'Limit',
        'Cli',
    ],
    pathRules: [
        'Server' => new ModuleStructureRule(
            path: 'Server',
            allowedDirectories: ['Lifecycle'],
            allowedFilePatterns: ['/^[A-Z][A-Za-z0-9_]*\.php$/'],
            rationale: 'semitexa-core-only: the Swoole server bootstrap subsystem (SwooleBootstrap, SwooleEvent, …).',
        ),
        'Server/Lifecycle' => new ModuleStructureRule(
            path: 'Server/Lifecycle',
            allowedFilePatterns: ['/^[A-Z][A-Za-z0-9_]*\.php$/'],
            excludedFilePatterns: ['/(Helper|Helpers|Util|Utils|Manager|Managers|Misc|Common)\.php$/'],
            mode: ModuleStructureRule::MODE_LEAF_FILES_ONLY,
            rationale: 'semitexa-core-only: worker lifecycle subsystem (phases, context, invoker, registry, core listeners). PascalCase PHP files with the standard drift deny-list; no subdirectories. Kept byte-identical in contract to the global spec rule.',
        ),
        'Tool' => new ModuleStructureRule(
            path: 'Tool',
            allowedFilePatterns: ['/^[A-Z][A-Za-z0-9_]*\.php$/'],
            excludedFilePatterns: ['/(Helper|Helpers|Util|Utils|Manager|Managers|Misc|Common)\.php$/'],
            mode: ModuleStructureRule::MODE_LEAF_FILES_ONLY,
            rationale: 'semitexa-core-only: the tool vocabulary (#[AsTool], ToolRegistry, ToolDefinition, ToolInterface, ToolResult, ToolCall, the policy enums). Leaf: no subdirectories.',
        ),
        'Limit' => new ModuleStructureRule(
            path: 'Limit',
            allowedFilePatterns: ['/^[A-Z][A-Za-z0-9_]*\.php$/'],
            excludedFilePatterns: ['/(Helper|Helpers|Util|Utils|Manager|Managers|Misc|Common)\.php$/'],
            mode: ModuleStructureRule::MODE_LEAF_FILES_ONLY,
            rationale: 'semitexa-core-only: the limits question (LimitsInterface, LimitRequest, LimitDecision, #[AsLimitKey], the allow-everything default). Leaf: no subdirectories.',
        ),
        'Cli' => new ModuleStructureRule(
            path: 'Cli',
            allowedFilePatterns: ['/^[A-Z][A-Za-z0-9_]*\.php$/'],
            excludedFilePatterns: ['/(Helper|Helpers|Util|Utils|Manager|Managers|Misc|Common)\.php$/'],
            mode: ModuleStructureRule::MODE_LEAF_FILES_ONLY,
            rationale: 'semitexa-core-only: console commands on Payload DTOs (PayloadCommandDefinition, its fields, what refuses a DTO the console cannot read). Executable commands still live under Application/Console/Command/. Leaf: no subdirectories.',
        ),
    ],
    reason: 'semitexa-core hosts the framework server/lifecycle subsystem at src/Server/, which is core-only public API predating the structure spec.',
);
