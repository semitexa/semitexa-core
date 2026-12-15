<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

use ReflectionClass;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Log\StaticLoggerBridge;
use Symfony\Component\Console\Command\Command;

/**
 * Every #[AsTool] in the application, read once per registry. A tool that
 * cannot be read is left out with a warning that names its class. A class
 * whose file does not load never reaches this registry: discovery lists it
 * in ClassDiscovery::unloadableClasses() instead.
 *
 * An #[AsApp] is not a tool and is never collected here.
 */
final class ToolRegistry
{
    /** @var list<ToolDefinition>|null */
    private ?array $all = null;

    public function __construct(
        private ?ClassDiscovery $classDiscovery = null,
    ) {}

    /**
     * Read once per registry: a server builds one per worker, not per request.
     *
     * @return list<ToolDefinition> sorted by name; tools that are not allowed are left out
     */
    public function all(): array
    {
        if ($this->all === null) {
            /** @var list<class-string> $classes */
            $classes = $this->classDiscovery()->findClassesWithAttribute(AsTool::class);
            $this->all = $this->fromClasses($classes);
        }

        return $this->all;
    }

    /**
     * The tools offered on one surface. A tool for the server operator only is
     * left out unless asked for: a surface that serves tenants (mcp, web) must
     * not list a tool that reads across them.
     *
     * @return list<ToolDefinition>
     */
    public function forSurface(string $surface, bool $includeOperatorOnly = false): array
    {
        return self::onSurface($this->all(), $surface, $includeOperatorOnly);
    }

    /**
     * @param list<ToolDefinition> $tools
     * @return list<ToolDefinition>
     */
    public static function onSurface(array $tools, string $surface, bool $includeOperatorOnly = false): array
    {
        return array_values(array_filter(
            $tools,
            static fn (ToolDefinition $tool): bool => $tool->isOn($surface) && ($includeOperatorOnly || !$tool->operatorOnly),
        ));
    }

    /**
     * A tool by its name or by the name an MCP client sees (cache:clear or
     * cache.clear), whatever its surfaces, operator-only tools included. A
     * caller serving one surface checks isOn() and operatorOnly itself, or
     * looks the name up in forSurface().
     */
    public function find(string $name): ?ToolDefinition
    {
        foreach ($this->all() as $tool) {
            if ($tool->name === $name) {
                return $tool;
            }
        }
        foreach ($this->all() as $tool) {
            if ($tool->mcpName() === $name) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @param list<class-string> $classes
     * @return list<ToolDefinition>
     */
    public function fromClasses(array $classes): array
    {
        // In class order, so which of two tools with one name is kept does
        // not depend on the order discovery found them.
        sort($classes);
        $tools = [];
        foreach ($classes as $class) {
            try {
                $ref = new ReflectionClass($class);
                $attributes = $ref->getAttributes(AsTool::class);
                if ($attributes === []) {
                    continue;
                }
                $tool = $attributes[0]->newInstance();
                if (!$tool->resolvedAllowed) {
                    continue;
                }
                if ($ref->getAttributes(AsApp::class) !== []) {
                    throw new \ValueError('A class is a tool or an app, not both: it carries #[AsTool] and #[AsApp].');
                }
                if (!$ref->isInstantiable()) {
                    throw new \ValueError('A tool must be a class that can be built: not abstract, not an interface.');
                }
                if ($ref->getAttributes(AsCommand::class) !== []) {
                    if (!is_subclass_of($ref->getName(), Command::class)) {
                        throw new \ValueError('A class with #[AsCommand] must extend ' . Command::class . ' to be a tool.');
                    }
                } elseif (!$ref->implementsInterface(ToolInterface::class)) {
                    throw new \ValueError('A tool that is not a console command must implement ' . ToolInterface::class . '.');
                }
                $definition = $this->define($ref, $tool);
                foreach ($tools as $kept) {
                    if ($kept->name === $definition->name || $kept->mcpName() === $definition->mcpName()) {
                        throw new \ValueError(sprintf(
                            "The tool name '%s' is taken by %s; one name, one tool.",
                            $definition->name,
                            $kept->class,
                        ));
                    }
                }
                $tools[] = $definition;
            } catch (\Throwable $e) {
                StaticLoggerBridge::warning('tool', 'A tool was left out: it could not be read', [
                    'class' => $class,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        usort($tools, static fn (ToolDefinition $a, ToolDefinition $b): int => strcmp($a->name, $b->name));

        return $tools;
    }

    /**
     * The definition #[AsTool] gives a class. It does not check that a tool
     * which is not a command can be called; all() does.
     *
     * @param ReflectionClass<object> $ref
     * @throws \ValueError when the tool has no name
     */
    public function define(ReflectionClass $ref, AsTool $tool): ToolDefinition
    {
        $command = null;
        $commandDescription = null;
        $commandAttributes = $ref->getAttributes(AsCommand::class);
        if ($commandAttributes !== []) {
            $asCommand = $commandAttributes[0]->newInstance();
            $command = $asCommand->name;
            $commandDescription = $asCommand->description;
        }

        $name = $command ?? $tool->name;
        if ($name === null || $name === '') {
            throw new \ValueError('A tool that is not a console command needs a name: #[AsTool(name: ...)].');
        }

        return new ToolDefinition(
            name: $name,
            title: $tool->title,
            summary: $tool->summary ?? $commandDescription ?? '',
            useWhen: $tool->useWhen ?? '',
            avoidWhen: $tool->avoidWhen ?? '',
            inputSchema: $this->inputSchema($ref, $tool),
            readOnly: $tool->readOnly,
            destructive: $tool->resolvedDestructive,
            idempotent: $tool->resolvedIdempotent,
            openWorld: $tool->openWorld,
            confirmation: $tool->resolvedConfirmation,
            supportsDryRun: $tool->supportsDryRun,
            argumentPolicy: $tool->resolvedArgumentPolicy,
            surfaces: $tool->resolvedSurfaces,
            operatorOnly: $tool->operatorOnly,
            class: $ref->getName(),
            command: $command,
            audience: $tool->audience,
        );
    }

    /**
     * @param ReflectionClass<object> $ref
     * @return array<string, mixed>
     */
    private function inputSchema(ReflectionClass $ref, AsTool $tool): array
    {
        if ($tool->resolvedArgumentPolicy === ToolArgumentPolicy::None) {
            return self::schema([], []);
        }
        if ($tool->inputSchema !== null) {
            return self::declaredSchema($tool);
        }
        if ($tool->exposeArguments === [] && $tool->resolvedArgumentPolicy !== ToolArgumentPolicy::All) {
            return self::schema([], []);
        }

        $isCommand = $ref->getAttributes(AsCommand::class) !== [];
        if (!$isCommand && $tool->resolvedArgumentPolicy === ToolArgumentPolicy::All) {
            throw new \ValueError('A tool that is not a console command has no options to expose: declare its inputSchema.');
        }

        $options = $isCommand ? self::commandOptions($ref) : [];
        $built = $options !== null;
        if ($options === null) {
            // The command cannot be built here (it needs the container), so its
            // options are unknown. Each argument is taken as a string, which a
            // caller can fill, never as a switch it cannot.
            StaticLoggerBridge::warning('tool', 'A tool\'s command could not be built; its arguments are listed as strings', [
                'class' => $ref->getName(),
            ]);
            $options = self::declaredOptions($ref);
        }
        $names = $tool->resolvedArgumentPolicy === ToolArgumentPolicy::All ? array_keys($options) : $tool->exposeArguments;

        $properties = [];
        foreach ($names as $name) {
            $hint = $tool->argumentHints[$name] ?? '';
            // An argument with no console option has no type of its own: a hint
            // makes it a described string, and without one it is a switch. A
            // command that was not built may have it as an option with a value,
            // so there it is a string.
            $property = $options[$name] ?? ['type' => $hint !== '' || !$built ? 'string' : 'boolean', 'description' => ''];
            if ($property['description'] === '' && $hint !== '') {
                $property['description'] = $hint;
            }
            if ($property['description'] === '') {
                unset($property['description']);
            }
            $properties[$name] = $property;
        }

        return self::schema($properties, array_values(array_intersect($tool->requiredArguments, array_keys($properties))));
    }

    /**
     * A schema the tool declared, made into what MCP takes: an object, with
     * properties that are an object in JSON, and requiredArguments as its
     * required list when it names none.
     *
     * @return array<string, mixed>
     */
    private static function declaredSchema(AsTool $tool): array
    {
        $schema = $tool->inputSchema ?? [];
        if (($schema['type'] ?? 'object') !== 'object') {
            throw new \ValueError('A tool\'s inputSchema must be a JSON Schema object (type: object).');
        }
        unset($schema['type']);
        $schema = ['type' => 'object'] + $schema;
        $properties = $schema['properties'] ?? [];
        if (!is_array($properties) && !$properties instanceof \stdClass) {
            throw new \ValueError('A tool\'s inputSchema properties must be an object.');
        }
        // An object in JSON whatever its keys: a map keyed '0' is a list to json_encode.
        $schema['properties'] = is_array($properties) ? (object) $properties : $properties;
        // requiredArguments adds to what the schema requires; an empty list
        // there takes nothing away from it.
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $required = array_values(array_unique([...$required, ...$tool->requiredArguments]));
        unset($schema['required']);
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function schema(array $properties, array $required): array
    {
        // An object once it is JSON, empty or keyed by a number ('0' is a list to json_encode).
        $schema = ['type' => 'object', 'properties' => (object) $properties];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * The command's options as JSON Schema properties, or null when the
     * command cannot be built here (it needs the container).
     *
     * @param ReflectionClass<object> $ref
     * @return array<string, array{type: string, description: string, items?: array{type: string}}>|null
     */
    private static function commandOptions(ReflectionClass $ref): ?array
    {
        if (!$ref->isSubclassOf(Command::class)) {
            return null;
        }
        $constructor = $ref->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            return null;
        }

        try {
            $command = $ref->newInstance();
        } catch (\Throwable) {
            return null;
        }

        $options = [];
        foreach ($command->getDefinition()->getOptions() as $option) {
            $options[$option->getName()] = match (true) {
                $option->isArray() => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => $option->getDescription()],
                $option->acceptValue() => ['type' => 'string', 'description' => $option->getDescription()],
                default => ['type' => 'boolean', 'description' => $option->getDescription()],
            };
        }

        return $options;
    }

    /**
     * The options #[AsCommand] lists, as strings: what is known of a command
     * that cannot be built.
     *
     * @param ReflectionClass<object> $ref
     * @return array<string, array{type: string, description: string}>
     */
    private static function declaredOptions(ReflectionClass $ref): array
    {
        $options = [];
        $attributes = $ref->getAttributes(AsCommand::class);
        if ($attributes === []) {
            return [];
        }
        foreach ($attributes[0]->newInstance()->options as $option) {
            $name = $option['name'] ?? null;
            if (is_string($name) && $name !== '') {
                $description = $option['description'] ?? '';
                $options[$name] = ['type' => 'string', 'description' => is_string($description) ? $description : ''];
            }
        }

        return $options;
    }

    private function classDiscovery(): ClassDiscovery
    {
        return $this->classDiscovery ??= new ClassDiscovery();
    }
}
