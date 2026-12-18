<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\CommandArgument;
use Semitexa\Core\Attribute\CommandOption;
use Semitexa\Core\Attribute\CommandPrompt;
use Semitexa\Core\Cli\InvalidPayloadCommandException;
use Semitexa\Core\Cli\PayloadCommandDefinition;
use Semitexa\Core\Cli\PayloadCommandField;

/**
 * tk-console-payload-contract-design, step S1: an #[AsCommand] Payload DTO read as the console's
 * arguments, options and prompts, and a DTO the console cannot read refused with a message that
 * names the field and the fix.
 */
final class PayloadCommandDefinitionTest extends TestCase
{
    #[Test]
    public function a_dto_is_read_as_arguments_options_and_prompts(): void
    {
        $definition = PayloadCommandDefinition::of(RoleAssignFixture::class);

        self::assertSame(RoleAssignFixture::class, $definition->payloadClass);
        self::assertSame('role:assign', $definition->name);
        self::assertSame('Give a user a role.', $definition->description);
        self::assertSame(['role:give'], $definition->aliases);

        $shape = array_map(static fn (PayloadCommandField $f): array => [
            $f->field, $f->source, $f->inputName, $f->setter, $f->type, $f->required, $f->enum, $f->description, $f->question, $f->hidden,
        ], $definition->fields);
        self::assertSame([
            ['role', 'argument', 'role', 'setRole', 'string', true, null, 'Role name', null, false],
            ['users', 'argument', 'users', 'setUsers', 'array', false, null, 'Addresses', null, false],
            ['tenantId', 'option', 'tenant-id', 'setTenantId', 'string', false, null, 'The user\'s tenant', null, false],
            ['dryRun', 'option', 'dry-run', 'setDryRun', 'bool', false, null, '', null, false],
            ['tags', 'option', 'tags', 'setTags', 'array', false, null, '', null, false],
            ['scope', 'option', 'scope', 'setScope', FixtureScope::class, true, FixtureScope::class, '', null, false],
            ['limit', 'option', 'limit', 'setLimit', 'int', false, null, '', null, false],
            ['password', 'prompt', 'password', 'setPassword', 'string', true, null, '', 'New password', true],
            ['note', 'option', 'note', 'setNote', 'string', true, null, '', null, false],
        ], $shape, 'arguments first in declaration order, then options and prompts in setter order');
        self::assertSame('dryRun', $definition->field('dryRun')?->field);
        self::assertNull($definition->field('nope'));

        $input = $definition->inputDefinition();
        self::assertSame(['role', 'users'], array_keys($input->getArguments()));
        self::assertTrue($input->getArgument('role')->isRequired());
        self::assertTrue($input->getArgument('users')->isArray());
        self::assertFalse($input->getArgument('users')->isRequired());

        self::assertSame(['tenant-id', 'dry-run', 'tags', 'scope', 'limit', 'note'], array_keys($input->getOptions()), 'no prompt and no --json among them');
        self::assertNull($input->getOption('note')->getShortcut());
        self::assertSame('t', $input->getOption('tenant-id')->getShortcut());
        self::assertTrue($input->getOption('tenant-id')->isValueRequired());
        self::assertFalse($input->getOption('dry-run')->acceptValue(), 'a bool is a flag');
        self::assertTrue($input->getOption('tags')->isArray(), 'an array repeats');
        self::assertSame('One of: shared, site. Required.', $input->getOption('scope')->getDescription());
        self::assertSame("The user's tenant", $input->getOption('tenant-id')->getDescription());
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function unreadable(): iterable
    {
        yield 'no #[AsCommand]' => [NoCommandFixture::class, NoCommandFixture::class . ' has no #[AsCommand]: it is no console command.'];
        yield 'a union type' => [UnionFixture::class, UnionFixture::class . '::setValue() takes a union or no type: the console reads one named type per field (int, float, string, bool, array or a backed enum).'];
        yield 'an object type' => [ObjectFixture::class, ObjectFixture::class . '::setAt() takes DateTimeImmutable, which the console has no input for: use int, float, string, bool, array or a backed enum.'];
        yield 'an attribute with no setter' => [NoSetterFixture::class, NoSetterFixture::class . '::$name carries #[CommandArgument] but has no public setName() taking one value: the console could not hand it the input.'];
        yield 'two sources' => [TwoSourcesFixture::class, TwoSourcesFixture::class . '::$name carries more than one of #[CommandArgument], #[CommandOption] and #[CommandPrompt]: its value comes from one place.'];
        yield 'a bool argument' => [BoolArgumentFixture::class, BoolArgumentFixture::class . '::$force is a bool and carries #[CommandArgument]: a yes or no is a flag. Drop #[CommandArgument] and it is --force.'];
        yield 'a prompt for a list' => [ListPromptFixture::class, ListPromptFixture::class . '::$codes is an array and carries #[CommandPrompt]: a prompt asks for one typed value.'];
        yield '--json' => [JsonFieldFixture::class, JsonFieldFixture::class . '::$json would be --json, which the console keeps for itself. Rename the field.'];
        yield '--help' => [HelpFieldFixture::class, HelpFieldFixture::class . '::$help would be --help, which the console keeps for itself. Rename the field.'];
        yield '--no-ansi, a negation Symfony keeps' => [NoAnsiFixture::class, NoAnsiFixture::class . '::$noAnsi would be --no-ansi, which the console keeps for itself. Rename the field.'];
        yield 'a shortcut with its dash' => [DashShortcutFixture::class, DashShortcutFixture::class . "::\$query asks for the shortcut '-q': a shortcut is one letter, written without its dash."];
        yield 'a static prompt' => [StaticPromptFixture::class, StaticPromptFixture::class . '::$password carries #[CommandPrompt] but is static: the console fills one instance per run. Make it an instance property.'];
        yield 'shortcut aliases' => [AliasShortcutFixture::class, AliasShortcutFixture::class . "::\$query asks for the shortcut 'x|q': a shortcut is one letter, written without its dash."];
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('unreadable')]
    public function a_dto_the_console_cannot_read_is_refused_by_name(string $class, string $message): void
    {
        try {
            PayloadCommandDefinition::of($class);
            self::fail('read ' . $class);
        } catch (InvalidPayloadCommandException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    #[Test]
    public function a_private_property_of_a_parent_keeps_its_attribute(): void
    {
        $definition = PayloadCommandDefinition::of(InheritedFixture::class);

        self::assertSame([
            ['role', 'argument', true],
            ['team', 'option', false],
            ['password', 'prompt', true],
        ], array_map(static fn (PayloadCommandField $f): array => [$f->field, $f->source, $f->required], $definition->fields), 'the parent\'s private #[CommandArgument] and #[CommandPrompt] hold');
        $input = $definition->inputDefinition();
        self::assertSame(['role'], array_keys($input->getArguments()));
        self::assertSame(['team'], array_keys($input->getOptions()), 'the inherited prompt stays off argv');
        self::assertSame('m', $input->getOption('team')->getShortcut(), 'and the inherited shortcut holds');
    }

    /**
     * Review, core#328: a child's private $password of the same name is not the property the
     * inherited setPassword() writes; the parent's #[CommandPrompt] still decides.
     */
    #[Test]
    public function a_childs_same_named_private_property_does_not_hide_the_parents_prompt(): void
    {
        $definition = PayloadCommandDefinition::of(ShadowingFixture::class);

        $password = $definition->field('password');
        self::assertNotNull($password);
        self::assertSame('prompt', $password->source);
        self::assertSame('Password', $password->question);
        self::assertSame(['team'], array_keys($definition->inputDefinition()->getOptions()), 'the password is never on argv');
        self::assertSame(['role'], array_keys($definition->inputDefinition()->getArguments()));
    }

    /** Review, core#328: a redeclared protected property is one field, not a parent orphan. */
    #[Test]
    public function a_redeclared_protected_property_is_one_field(): void
    {
        $definition = PayloadCommandDefinition::of(RedeclaringFixture::class);

        self::assertSame([['name', 'argument', 'The new name']], array_map(
            static fn (PayloadCommandField $f): array => [$f->field, $f->source, $f->description],
            $definition->fields,
        ), 'the child\'s declaration decides');
        self::assertSame(['name'], array_keys($definition->inputDefinition()->getArguments()));
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function unorderable(): iterable
    {
        yield 'a list argument before another' => [ListFirstFixture::class, ListFirstFixture::class . ': the list argument $paths takes the rest of the words, so $mode cannot come after it. Make $paths the last argument.'];
        yield 'required after optional' => [RequiredAfterOptionalFixture::class, RequiredAfterOptionalFixture::class . ': the required argument $to comes after the optional $from. Declare required arguments first.'];
        yield 'a shortcut the console keeps' => [QuietShortcutFixture::class, QuietShortcutFixture::class . '::$query asks for -q, which the console keeps for --quiet. Pick another letter.'];
        yield 'one shortcut for two options' => [SameShortcutFixture::class, SameShortcutFixture::class . '::$team asks for -t, which $tenant already has. Give one of them another letter.'];
    }

    /** @param class-string $class */
    #[Test]
    #[DataProvider('unorderable')]
    public function arguments_symfony_cannot_order_are_refused_by_name(string $class, string $message): void
    {
        $definition = PayloadCommandDefinition::of($class);
        try {
            $definition->inputDefinition();
            self::fail('built ' . $class);
        } catch (InvalidPayloadCommandException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }
}

enum FixtureScope: string
{
    case Shared = 'shared';
    case Site = 'site';
}

#[AsCommand(name: 'role:assign', description: 'Give a user a role.', aliases: ['role:give'])]
final class RoleAssignFixture
{
    #[CommandArgument('Role name')]
    private string $role;

    #[CommandOption("The user's tenant", shortcut: 't')]
    private string $tenantId = '';

    /** @var list<string> */
    #[CommandArgument('Addresses')]
    private array $users = [];

    private bool $dryRun = false;

    /** @var list<string> */
    private array $tags = [];

    /** Null means not given: the setter takes none, so it is required. */
    private ?FixtureScope $scope = null;

    private int $limit = 50;

    #[CommandPrompt('New password')]
    private string $password;

    public function setRole(string $role): void { $this->role = $role; }
    /** @param list<string> $users */
    public function setUsers(array $users): void { $this->users = $users; }
    public function setTenantId(string $tenantId): void { $this->tenantId = $tenantId; }
    public function setDryRun(bool $dryRun): void { $this->dryRun = $dryRun; }
    /** @param list<string> $tags */
    public function setTags(array $tags): void { $this->tags = $tags; }
    public function setScope(FixtureScope $scope): void { $this->scope = $scope; }
    public function setLimit(int $limit): void { $this->limit = $limit; }
    public function setPassword(string $password): void { $this->password = $password; }
    /** A setter with no property of its name: an option all the same, required as its parameter is. */
    public function setNote(string $note): void { $this->password .= $note; }
    public function getRole(): string { return $this->role . $this->tenantId . count($this->users) . ($this->dryRun ? 1 : 0) . count($this->tags) . ($this->scope->value ?? '') . $this->limit . $this->password; }
    /** Not a setter of one value: no field. */
    public function setBoth(string $a, string $b): void {}
    public static function setStatic(string $a): void {}
}

final class NoCommandFixture
{
}

#[AsCommand(name: 'x:union')]
final class UnionFixture
{
    public function setValue(int|string $value): void {}
}

#[AsCommand(name: 'x:object')]
final class ObjectFixture
{
    public function setAt(\DateTimeImmutable $at): void {}
}

#[AsCommand(name: 'x:no-setter')]
final class NoSetterFixture
{
    #[CommandArgument]
    public string $name = '';
}

// Fixtures from here on keep their fields public: only their shape is read, never their values.
#[AsCommand(name: 'x:two')]
final class TwoSourcesFixture
{
    #[CommandArgument]
    #[CommandOption]
    public string $name = '';

    public function setName(string $name): void { $this->name = $name; }
}

#[AsCommand(name: 'x:bool-arg')]
final class BoolArgumentFixture
{
    #[CommandArgument]
    public bool $force = false;

    public function setForce(bool $force): void { $this->force = $force; }
}

#[AsCommand(name: 'x:list-prompt')]
final class ListPromptFixture
{
    /** @var list<string> */
    #[CommandPrompt('Codes')]
    public array $codes = [];

    /** @param list<string> $codes */
    public function setCodes(array $codes): void { $this->codes = $codes; }
}

#[AsCommand(name: 'x:json')]
final class JsonFieldFixture
{
    public bool $json = false;

    public function setJson(bool $json): void { $this->json = $json; }
}

#[AsCommand(name: 'x:help')]
final class HelpFieldFixture
{
    public string $help = '';

    public function setHelp(string $help): void { $this->help = $help; }
}

#[AsCommand(name: 'x:list-first')]
final class ListFirstFixture
{
    /** @var list<string> */
    #[CommandArgument]
    public array $paths = [];

    #[CommandArgument]
    public string $mode = '';

    /** @param list<string> $paths */
    public function setPaths(array $paths): void { $this->paths = $paths; }
    public function setMode(string $mode): void { $this->mode = $mode; }
}

#[AsCommand(name: 'x:order')]
final class RequiredAfterOptionalFixture
{
    #[CommandArgument]
    public string $from = '';

    #[CommandArgument]
    public string $to;

    public function setFrom(string $from): void { $this->from = $from; }
    public function setTo(string $to): void { $this->to = $to; }
}

#[AsCommand(name: 'x:quiet')]
final class QuietShortcutFixture
{
    #[CommandOption(shortcut: 'q')]
    public string $query = '';

    public function setQuery(string $query): void { $this->query = $query; }
}

#[AsCommand(name: 'x:no-ansi')]
final class NoAnsiFixture
{
    public bool $noAnsi = false;

    public function setNoAnsi(bool $noAnsi): void { $this->noAnsi = $noAnsi; }
}

#[AsCommand(name: 'x:dash')]
final class DashShortcutFixture
{
    #[CommandOption(shortcut: '-q')]
    public string $query = '';

    public function setQuery(string $query): void { $this->query = $query; }
}

#[AsCommand(name: 'x:alias')]
final class AliasShortcutFixture
{
    #[CommandOption(shortcut: 'x|q')]
    public string $query = '';

    public function setQuery(string $query): void { $this->query = $query; }
}

#[AsCommand(name: 'x:same')]
final class SameShortcutFixture
{
    #[CommandOption(shortcut: 't')]
    public string $tenant = '';

    #[CommandOption(shortcut: 't')]
    public string $team = '';

    public function setTenant(string $tenant): void { $this->tenant = $tenant; }
    public function setTeam(string $team): void { $this->team = $team; }
}

/** Its fields are private: only the public setters reach a child. */
abstract class InheritedParentFixture
{
    #[CommandArgument('Role name')]
    private string $role;

    #[CommandOption(shortcut: 'm')]
    private string $team = '';

    #[CommandPrompt('Password')]
    private string $password;

    public function setRole(string $role): void { $this->role = $role; }
    public function setTeam(string $team): void { $this->team = $team; }
    public function setPassword(string $password): void { $this->password = $password; }
    public function summary(): string { return $this->role . $this->team . $this->password; }
}

#[AsCommand(name: 'x:inherited')]
final class InheritedFixture extends InheritedParentFixture
{
}

#[AsCommand(name: 'x:shadowing')]
final class ShadowingFixture extends InheritedParentFixture
{
    /** Its own, of the same name: the inherited setPassword() never writes it. */
    private string $password = '';

    public function own(): string { return $this->password; }
}

#[AsCommand(name: 'x:static-prompt')]
final class StaticPromptFixture
{
    #[CommandPrompt('Password')]
    public static string $password = '';

    public function setPassword(string $password): void { self::$password = $password; }
}

abstract class RedeclaredParentFixture
{
    #[CommandArgument('The old name')]
    protected string $name = '';

    public function setName(string $name): void { $this->name = $name; }
}

#[AsCommand(name: 'x:redeclaring')]
final class RedeclaringFixture extends RedeclaredParentFixture
{
    #[CommandArgument('The new name')]
    protected string $name = '';

    public function name(): string { return $this->name; }
}
