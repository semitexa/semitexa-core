<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Cli;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\CommandArgument;
use Semitexa\Core\Attribute\CommandPrompt;
use Semitexa\Core\Cli\InvalidPayloadCommandException;
use Semitexa\Core\Cli\PayloadCommandDefinition;
use Semitexa\Core\Cli\PayloadCommandField;
use Semitexa\Core\Cli\PayloadCommandInput;
use Semitexa\Core\Cli\PayloadCommandInputException;
use Semitexa\Core\Cli\PayloadCommandPrompter;
use Semitexa\Core\Cli\TerminalPayloadCommandPrompter;
use Semitexa\Core\Contract\ValidatablePayloadInterface;
use Semitexa\Core\Exception\ValidationException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** The console fills an #[AsCommand] payload as a strict request fills it (tk-console-payload-contract-design, S2). */
final class PayloadCommandInputTest extends TestCase
{
    #[Test]
    public function every_source_reaches_its_setter_typed(): void
    {
        $dto = $this->hydrate(
            ['name' => 'ada', 'tags' => ['x', 'y'], '--count' => '3', '--force' => true, '--level' => 'high', '--ratio' => '0.5'],
            $this->answering(['secret' => 's3cret']),
        );

        self::assertInstanceOf(InputFixture::class, $dto);
        self::assertSame(['ada', ['x', 'y'], 3, true, InputLevel::High, 0.5, 's3cret'], [$dto->name, $dto->tags, $dto->count, $dto->force, $dto->level, $dto->ratio, $dto->secret]);
    }

    #[Test]
    public function a_field_not_given_keeps_its_default(): void
    {
        $dto = $this->hydrate(['name' => 'ada'], $this->answering(['secret' => 's']));

        self::assertInstanceOf(InputFixture::class, $dto);
        self::assertSame([[], 1, false, InputLevel::Low, null], [$dto->tags, $dto->count, $dto->force, $dto->level, $dto->ratio]);
    }

    #[Test]
    public function every_badly_typed_field_is_named_at_once_and_the_run_exits_2(): void
    {
        $e = $this->refused(['name' => 'ada', '--count' => 'abc', '--level' => 'nope', '--ratio' => 'x'], $this->answering(['secret' => 's']));

        self::assertSame([
            '--count' => ["expected int, got 'abc'."],
            '--level' => ["expected one of: low, high, got 'nope'."],
            '--ratio' => ["expected float, got 'x'."],
        ], $e->errors());
        self::assertSame(2, $e->exitCode());
        self::assertSame(PayloadCommandInput::INVALID, $e->exitCode());
        self::assertSame("Invalid input:\n  --count: expected int, got 'abc'.\n  --level: expected one of: low, high, got 'nope'.\n  --ratio: expected float, got 'x'.", $e->getMessage());
    }

    #[Test]
    public function a_prompt_without_a_terminal_is_not_read_from_anywhere_else(): void
    {
        $e = $this->refused(['name' => 'ada'], null);

        self::assertSame(['secret' => ['is asked on a terminal, and this run has none: run it in one.']], $e->errors());
    }

    #[Test]
    public function an_empty_answer_to_a_required_prompt_is_missing(): void
    {
        $e = $this->refused(['name' => 'ada'], $this->answering(['secret' => '']));

        self::assertSame(['secret' => ['is required.']], $e->errors());
    }

    #[Test]
    public function setter_and_validate_errors_are_named_as_the_console_names_the_field(): void
    {
        $setter = $this->refused(['name' => 'a'], $this->answering(['secret' => 's']));
        self::assertSame(['name' => ['at least 2 characters']], $setter->errors());

        $validate = $this->refused(['name' => 'ada', '--count' => '11'], $this->answering(['secret' => 's']));
        self::assertSame(['--count' => ['above 10 needs --force'], 'general' => ['checked last']], $validate->errors());

        $dto = $this->hydrate(['name' => 'ada', '--count' => '11', '--force' => true], $this->answering(['secret' => 's']));
        self::assertInstanceOf(InputFixture::class, $dto);
        self::assertSame(11, $dto->count);
    }

    #[Test]
    public function validate_waits_for_every_field_to_take_its_value(): void
    {
        $e = $this->refused(['name' => 'ada', '--count' => 'eleven'], $this->answering(['secret' => 's']));

        self::assertSame(['--count' => ["expected int, got 'eleven'."]], $e->errors(), 'validate() did not run on a half-filled payload');
    }

    #[Test]
    public function a_payload_built_with_arguments_is_refused_by_name(): void
    {
        try {
            PayloadCommandInput::hydrate(PayloadCommandDefinition::of(ConstructorFixture::class), new ArrayInput([]));
            self::fail('built');
        } catch (InvalidPayloadCommandException $e) {
            self::assertSame(ConstructorFixture::class . "'s constructor takes arguments: the console fills a payload through its setters, so it builds one with none.", $e->getMessage());
        }
    }

    #[Test]
    public function the_terminal_prompter_asks_the_question_and_keeps_the_answer(): void
    {
        $input = new ArrayInput([]);
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, "blue\n");
        rewind($stream);
        $input->setStream($stream);
        $output = new BufferedOutput();
        $field = PayloadCommandDefinition::of(InputFixture::class)->field('colour');
        self::assertInstanceOf(PayloadCommandField::class, $field);

        self::assertSame('blue', (new TerminalPayloadCommandPrompter($input, $output))->ask($field));
        self::assertSame('Favourite colour: ', $output->fetch());
        self::assertNull(TerminalPayloadCommandPrompter::forTerminal($input, $output), 'a memory stream is no terminal');
        $input->setInteractive(false);
        self::assertNull(TerminalPayloadCommandPrompter::forTerminal($input, $output), '--no-interaction has none');
    }

    /** @param array<string, mixed> $parameters */
    private function hydrate(array $parameters, ?PayloadCommandPrompter $prompter): object
    {
        $definition = PayloadCommandDefinition::of(InputFixture::class);

        return PayloadCommandInput::hydrate($definition, new ArrayInput($parameters, $definition->inputDefinition()), $prompter);
    }

    /** @param array<string, mixed> $parameters */
    private function refused(array $parameters, ?PayloadCommandPrompter $prompter): PayloadCommandInputException
    {
        try {
            $this->hydrate($parameters, $prompter);
        } catch (PayloadCommandInputException $e) {
            return $e;
        }
        self::fail('accepted');
    }

    /** @param array<string, string> $answers by field */
    private function answering(array $answers): PayloadCommandPrompter
    {
        return new class ($answers) implements PayloadCommandPrompter {
            /** @param array<string, string> $answers */
            public function __construct(private readonly array $answers)
            {
            }

            public function ask(PayloadCommandField $field): string
            {
                return $this->answers[$field->field] ?? '';
            }
        };
    }
}

enum InputLevel: string
{
    case Low = 'low';
    case High = 'high';
}

#[AsCommand(name: 'fixture:input')]
final class InputFixture implements ValidatablePayloadInterface
{
    #[CommandArgument]
    public string $name;

    /** @var list<string> */
    #[CommandArgument]
    public array $tags = [];

    public int $count = 1;

    public bool $force = false;

    public InputLevel $level = InputLevel::Low;

    public ?float $ratio = null;

    #[CommandPrompt(question: 'Secret')]
    public ?string $secret = null;

    #[CommandPrompt(question: 'Favourite colour', hidden: false)]
    public string $colour = '';

    public function setName(string $name): void
    {
        if (strlen($name) < 2) {
            throw new ValidationException(['name' => ['at least 2 characters']]);
        }
        $this->name = $name;
    }

    /** @param list<string> $tags */
    public function setTags(array $tags): void
    {
        $this->tags = $tags;
    }

    public function setCount(int $count): void
    {
        $this->count = $count;
    }

    public function setForce(bool $force): void
    {
        $this->force = $force;
    }

    public function setLevel(InputLevel $level): void
    {
        $this->level = $level;
    }

    public function setRatio(?float $ratio): void
    {
        $this->ratio = $ratio;
    }

    public function setSecret(string $secret): void
    {
        $this->secret = $secret;
    }

    public function setColour(string $colour): void
    {
        $this->colour = $colour;
    }

    public function validate(): array
    {
        return $this->count > 10 && !$this->force
            ? ['count' => ['above 10 needs --force'], 'general' => ['checked last']]
            : [];
    }
}

#[AsCommand(name: 'fixture:constructor')]
final class ConstructorFixture
{
    // The very mistake under test: phpstan refuses it too, the console says why at run time.
    public function __construct(public string $value) // @phpstan-ignore semitexa.injectionViaConstructor
    {
    }
}
