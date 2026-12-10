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
 *  - the module ships with the framework (a semitexa/* package): every tenant
 *    sees it. Any other package, a consumer's own `packages/acme-backoffice`
 *    or `vendor/acme/admin`, is treated as project code;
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

    /** @var \Closure(string): ?array{name: string, packaged: bool} */
    private \Closure $moduleOf;

    /** @var \Closure(string): list<string|int> */
    private \Closure $tenantsOf;

    /**
     * @param (\Closure(string): ?array{name: string, packaged: bool})|null $moduleOf the module a
     *        class belongs to, and whether that module ships with a package
     * @param (\Closure(string): list<string|int>)|null $tenantsOf the tenants a module is mapped to (an id may be an integer key)
     */
    public function __construct(
        ?\Closure $moduleOf = null,
        ?\Closure $tenantsOf = null,
    ) {
        $registry = null;
        /** @var array<string, bool> $framework by module path */
        $framework = [];
        $this->moduleOf = $moduleOf ?? static function (string $class) use (&$registry, &$framework): ?array {
            $owners = ($registry ??= new ModuleRegistry())->getModulesForClass($class);
            if ($owners === []) {
                return null;
            }

            // Packaged is the OWNERS' records (a local module can carry a
            // package's alias), and only a semitexa/* package counts. When two
            // modules declare the same prefix, every one of them must be.
            $packaged = true;
            foreach ($owners as $owner) {
                $path = $owner['path'];
                if (!isset($framework[$path])) {
                    $framework[$path] = in_array($owner['type'], self::PACKAGED, true)
                        && str_starts_with(self::composerName($path), 'semitexa/');
                }
                $packaged = $packaged && $framework[$path] === true;
            }
            $module = $owners[0];

            return ['name' => (string) $module['name'], 'packaged' => $packaged];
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

    private static function composerName(string $path): string
    {
        $file = $path . '/composer.json';
        $json = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($json) && is_string($json['name'] ?? null) ? $json['name'] : '';
    }

    public function isVisible(ToolDefinition $tool, string $tenantId): bool
    {
        return !$tool->operatorOnly && $this->moduleAllows($tool->class, $tenantId);
    }

    /**
     * The module half of the rule, for a class that is not a ToolDefinition
     * (semitexa/llm's skills): whether the module owning $class lets tenant
     * $tenantId see it. `operatorOnly` is the caller's to check first.
     */
    public function moduleAllows(string $class, string $tenantId): bool
    {
        $module = ($this->moduleOf)($class);
        // A class outside every module is project code with no module to scope it by.
        if ($module === null || $module['name'] === '' || $module['name'] === 'project') {
            return false;
        }

        // TENANT_1_MODULES gives tenant 1: an integer key, so compare as strings.
        $tenants = array_map(strval(...), ($this->tenantsOf)($module['name']));
        if ($tenants !== []) {
            return in_array($tenantId, $tenants, true);
        }

        return $module['packaged'];
    }
}
