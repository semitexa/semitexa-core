<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Support\TenantModuleScopeResolver;

/**
 * Which tools one caller may see: the operator, or one tenant.
 *
 * A tool belongs to the module that declares it, and modules are mapped to
 * tenants by TENANT_*_MODULES in the environment:
 *
 *  - the module is mapped to tenants: only those tenants see it;
 *  - the module ships with the framework (a vendor or composer package):
 *    every tenant sees it;
 *  - a PROJECT module mapped to no tenant, or a class in no module: the
 *    operator only.
 *
 * Whatever its module, an `operatorOnly` tool is the operator's only.
 *
 * The third case is the one worth stating plainly. "Unmapped means shared"
 * reads as the generous default, and it would hand every tenant the project's
 * own cross-site tooling, which is precisely the module nobody scoped. The
 * same rule decides the assistant's manifest (semitexa/llm TenantSkillScope);
 * it lives here so that every surface that lists tools to a tenant (the MCP
 * endpoint first) asks the same question.
 */
final class ToolTenantScope
{
    private const PACKAGED = ['vendor', 'composer'];

    /** @var \Closure(string): ?string */
    private \Closure $moduleOf;

    /** @var \Closure(string): bool */
    private \Closure $isPackaged;

    /** @var \Closure(string): list<string> */
    private \Closure $tenantsOf;

    /**
     * @param (\Closure(string): ?string)|null $moduleOf the module a class belongs to
     * @param (\Closure(string): bool)|null $isPackaged whether a module ships with a package
     * @param (\Closure(string): list<string>)|null $tenantsOf the tenants a module is mapped to
     */
    public function __construct(
        ?\Closure $moduleOf = null,
        ?\Closure $isPackaged = null,
        ?\Closure $tenantsOf = null,
    ) {
        $registry = null;
        $module = static function () use (&$registry): ModuleRegistry {
            return $registry ??= new ModuleRegistry();
        };
        $packaged = null;

        $this->moduleOf = $moduleOf ?? static fn (string $class): ?string => $module()->getModuleNameForClass($class);
        $this->isPackaged = $isPackaged ?? static function (string $name) use ($module, &$packaged): bool {
            $packaged ??= self::packagedModuleNames($module());

            return isset($packaged[$name]);
        };
        $this->tenantsOf = $tenantsOf ?? static fn (string $name): array => TenantModuleScopeResolver::scopesForModule($name);
    }

    /**
     * @param list<ToolDefinition> $tools
     * @param ?string $tenantId null is the operator, who sees every tool
     * @return list<ToolDefinition>
     */
    public function visibleTo(array $tools, ?string $tenantId): array
    {
        if ($tenantId === null) {
            return $tools;
        }

        return array_values(array_filter(
            $tools,
            fn (ToolDefinition $tool): bool => $this->isVisible($tool, $tenantId),
        ));
    }

    public function isVisible(ToolDefinition $tool, string $tenantId): bool
    {
        if ($tool->operatorOnly) {
            return false;
        }

        $module = ($this->moduleOf)($tool->class);
        // A tool outside every module is project code with no module to scope it by.
        if ($module === null || $module === '' || $module === 'project') {
            return false;
        }

        $tenants = ($this->tenantsOf)($module);
        if ($tenants !== []) {
            return in_array($tenantId, $tenants, true);
        }

        return ($this->isPackaged)($module);
    }

    /** @return array<string, true> */
    private static function packagedModuleNames(ModuleRegistry $registry): array
    {
        $names = [];
        foreach (self::PACKAGED as $type) {
            foreach ($registry->getModulesByType($type) as $module) {
                $names[(string) $module['name']] = true;
                foreach ($module['aliases'] as $alias) {
                    $names[(string) $alias] = true;
                }
            }
        }

        return $names;
    }
}
