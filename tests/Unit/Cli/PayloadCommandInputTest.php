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
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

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
        $definition = PayloadCommandDefinition::of(SentinelFixture::class);
        try {
            PayloadCommandInput::hydrate($definition, new ArrayInput(['--count' => 'eleven'], $definition->inputDefinition()));
            self::fail('accepted');
        } catch (PayloadCommandInputException $e) {
            // validate() always refuses, so its absence shows it did not run on a half-filled payload (review, core#331).
            self::assertSame(['--count' => ["expected int, got 'eleven'."]], $e->errors());
        }
        try {
            PayloadCommandInput::hydrate($definition, new ArrayInput(['--count' => '3'], $definition->inputDefinition()));
            self::fail('accepted');
        } catch (PayloadCommandInputException $e) {
            self::assertSame(['validate' => ['was called.']], $e->errors(), 'and it does run once every field has its value');
        }
    }

    /** Review, core#331: a flag left off whose setter refuses false with no message still refuses. */
    #[Test]
    public function a_flag_left_off_and_refused_with_no_message_refuses(): void
    {
        $definition = PayloadCommandDefinition::of(MustAgreeFixture::class);
        try {
            PayloadCommandInput::hydrate($definition, new ArrayInput([], $definition->inputDefinition()));
            self::fail('accepted');
        } catch (PayloadCommandInputException $e) {
            self::assertSame(['--agree' => ['is invalid.']], $e->errors());
        }
        $dto = PayloadCommandInput::hydrate($definition, new ArrayInput(['--agree' => true], $definition->inputDefinition()));
        self::assertInstanceOf(MustAgreeFixture::class, $dto);
        self::assertTrue($dto->agree);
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

    /** Review, core#331: an answer is kept as typed, spaces too; only the Enter that ended it goes. */
    #[Test]
    public function a_visible_answer_keeps_its_spaces_and_loses_only_the_line_end(): void
    {
        $input = new ArrayInput([]);
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, " blue \n");
        rewind($stream);
        $input->setStream($stream);
        $field = PayloadCommandDefinition::of(InputFixture::class)->field('colour');
        self::assertInstanceOf(PayloadCommandField::class, $field);

        self::assertSame(' blue ', (new TerminalPayloadCommandPrompter($input, new BufferedOutput()))->ask($field));
        self::assertSame(['a', 'a', 'a', "a\n", ' a '], array_map(
            TerminalPayloadCommandPrompter::withoutLineEnd(...),
            ["a\r\n", "a\n", 'a', "a\n\n", ' a '],
        ));
    }

    /** Review, core#331: a hidden answer is never asked on a section, which keeps and redraws it. */
    #[Test]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('posix')]
    public function a_hidden_answer_is_asked_on_the_plain_stream_not_a_section(): void
    {
        $sections = [];
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        $section = new ConsoleSectionOutput($stream, $sections, OutputInterface::VERBOSITY_NORMAL, false, new \Symfony\Component\Console\Formatter\OutputFormatter());
        $field = PayloadCommandDefinition::of(EdgeFixture::class)->field('pin');
        self::assertInstanceOf(PayloadCommandField::class, $field);

        self::assertSame('s3 cret', (new TerminalPayloadCommandPrompter(new ArrayInput([]), $section, hidden: HiddenAnswerReaderTest::reading("s3 cret\n")))->ask($field));
        self::assertSame('', $section->getContent(), 'the section keeps nothing of it');
        rewind($stream);
        self::assertSame("PIN: \n", stream_get_contents($stream), 'asked on the plain stream');

        // A console output whose error output is a section: the section Symfony would ask on.
        $console = new \Symfony\Component\Console\Output\ConsoleOutput();
        $console->setErrorOutput($section);
        self::assertSame('s3 cret', (new TerminalPayloadCommandPrompter(new ArrayInput([]), $console, hidden: HiddenAnswerReaderTest::reading("s3 cret\n")))->ask($field));
        self::assertSame('', $section->getContent());
    }

    /** Review, core#333: a run made non-interactive after forTerminal() is asked nothing hidden. */
    #[Test]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('posix')]
    public function a_hidden_answer_is_not_asked_once_the_run_stopped_asking(): void
    {
        $field = PayloadCommandDefinition::of(EdgeFixture::class)->field('pin');
        self::assertInstanceOf(PayloadCommandField::class, $field);
        $input = new ArrayInput([]);
        $input->setInteractive(false);
        $output = new BufferedOutput();

        try {
            (new TerminalPayloadCommandPrompter($input, $output, hidden: HiddenAnswerReaderTest::reading("1234\n")))->ask($field);
            self::fail('asked');
        } catch (\Symfony\Component\Console\Exception\RuntimeException $e) {
            self::assertSame('this run no longer asks questions.', $e->getMessage());
        }
        self::assertSame('', $output->fetch(), 'not even the question');
    }

    /** Review, core#333: an input closed during a hidden answer ends the asking, as Symfony's does. */
    #[Test]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('posix')]
    public function an_input_closed_during_a_hidden_answer_stops_the_asking(): void
    {
        $field = PayloadCommandDefinition::of(EdgeFixture::class)->field('pin');
        self::assertInstanceOf(PayloadCommandField::class, $field);
        $input = new ArrayInput([]);
        self::assertTrue($input->isInteractive());

        try {
            (new TerminalPayloadCommandPrompter($input, new BufferedOutput(), hidden: HiddenAnswerReaderTest::reading(null)))->ask($field);
            self::fail('read');
        } catch (\Semitexa\Core\Cli\HiddenAnswerAborted $e) {
            self::assertSame('the input closed before an answer was given.', $e->getMessage());
        }
        self::assertFalse($input->isInteractive());
    }

    /** A hidden answer is read on STDIN alone: an input whose stream was replaced after forTerminal() is refused. */
    #[Test]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('pcntl')]
    #[\PHPUnit\Framework\Attributes\RequiresPhpExtension('posix')]
    public function a_hidden_answer_is_not_read_from_a_stream_set_after_the_check(): void
    {
        $field = PayloadCommandDefinition::of(EdgeFixture::class)->field('pin');
        self::assertInstanceOf(PayloadCommandField::class, $field);
        $input = new ArrayInput([]);
        $other = fopen('php://memory', 'r+');
        self::assertIsResource($other);
        $input->setStream($other);

        $this->expectException(\Symfony\Component\Console\Exception\RuntimeException::class);
        $this->expectExceptionMessage("a hidden answer is read only from the process's own terminal, and this input reads another stream.");

        (new TerminalPayloadCommandPrompter($input, new BufferedOutput(), hidden: HiddenAnswerReaderTest::reading("s3 cret\n")))->ask($field);
    }

    /** Review, core#331: what a setter or validate() says about a hidden field may quote it; it is replaced. */
    #[Test]
    public function a_hidden_field_refused_by_its_setter_or_validate_is_not_quoted(): void
    {
        $definition = PayloadCommandDefinition::of(HiddenRefusalFixture::class);
        foreach (['ab', 'abcdef'] as $secret) {
            try {
                PayloadCommandInput::hydrate($definition, new ArrayInput([], $definition->inputDefinition()), $this->answering(['token' => $secret]));
                self::fail('accepted');
            } catch (PayloadCommandInputException $e) {
                self::assertSame(['token' => ['is invalid.']], $e->errors(), $secret);
            }
        }
    }

    /** A message under another field that quotes a hidden answer is replaced: redaction is by value. */
    #[Test]
    public function a_message_under_another_field_quoting_a_hidden_answer_is_replaced(): void
    {
        $definition = PayloadCommandDefinition::of(QuotingValidateFixture::class);
        try {
            PayloadCommandInput::hydrate($definition, new ArrayInput(['name' => 'clash'], $definition->inputDefinition()), $this->answering(['token' => 'hunter2']));
            self::fail('accepted');
        } catch (PayloadCommandInputException $e) {
            self::assertSame(['name' => ['is invalid.', 'is too short.']], $e->errors());
        }
    }

    /** Review, core#331: another field's setter quoting a hidden one, or refusing with no message. */
    #[Test]
    public function a_refusal_quoting_a_hidden_field_or_naming_nothing_is_still_safe_and_refused(): void
    {
        $definition = PayloadCommandDefinition::of(CrossRefusalFixture::class);
        try {
            PayloadCommandInput::hydrate($definition, new ArrayInput(['name' => 'same', '--count' => '11'], $definition->inputDefinition()), $this->answering(['secret' => 'same']));
            self::fail('accepted');
        } catch (PayloadCommandInputException $e) {
            self::assertSame(['secret' => ['is invalid.'], '--count' => ['is invalid.']], $e->errors());
        }
    }

    /** Review, core#331: a value the constructor set is kept for a prompt too, with no terminal. */
    #[Test]
    public function a_prompt_the_constructor_set_is_kept_without_a_terminal(): void
    {
        $definition = PayloadCommandDefinition::of(ConstructedPromptFixture::class);
        $dto = PayloadCommandInput::hydrate($definition, new ArrayInput([], $definition->inputDefinition()));

        self::assertInstanceOf(ConstructedPromptFixture::class, $dto);
        self::assertSame('abc', $dto->token());
    }

    /** Review, core#331: a hidden answer the cast refuses never reaches the message. */
    #[Test]
    public function a_refused_hidden_answer_is_not_repeated(): void
    {
        $e = $this->refusedEdge(['--archived' => true], $this->answering(['pin' => 's3cret']));

        self::assertSame(['pin' => ['expected int.']], $e->errors());
        self::assertSame("Invalid input:\n  pin: expected int.", $e->getMessage());
    }

    /** Review, core#331: a terminal that cannot ask (no way to hide, input closed) is an input error. */
    #[Test]
    public function a_prompt_the_terminal_cannot_ask_is_an_input_error_naming_it(): void
    {
        $failing = new class implements PayloadCommandPrompter {
            public function ask(PayloadCommandField $field): string
            {
                throw new ConsoleRuntimeException('Unable to hide the response.');
            }
        };

        $e = $this->refusedEdge(['--archived' => true], $failing);

        self::assertSame(['pin' => ['could not be asked on this terminal: Unable to hide the response.']], $e->errors());
        self::assertSame(2, $e->exitCode());
    }

    /** Review, core#333 (tk-payload-input-stops-on-hidden-abort): a hidden answer the person ended ends the hydration. */
    #[Test]
    public function a_hidden_answer_the_person_ended_ends_the_hydration(): void
    {
        $aborting = new class implements PayloadCommandPrompter {
            public function ask(PayloadCommandField $field): string
            {
                throw new \Semitexa\Core\Cli\HiddenAnswerAborted('the answer was interrupted.');
            }
        };

        AbortOrderFixture::$set = [];
        $definition = PayloadCommandDefinition::of(AbortOrderFixture::class);
        try {
            PayloadCommandInput::hydrate($definition, new ArrayInput(['--before' => 'a', '--after' => 'b'], $definition->inputDefinition()), $aborting);
            self::fail('hydrated');
        } catch (\Semitexa\Core\Cli\HiddenAnswerAborted $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
        }
        // Review, core#335: the field before the PIN was filled; the one after it, given as an option, was not.
        self::assertSame(['before'], AbortOrderFixture::$set);
    }

    /**
     * Review, core#331: a flag with no default, not given, is off (validate() reads it), and an
     * error keyed "0" comes back as the int key 0 and is still named.
     */
    #[Test]
    public function a_flag_without_a_default_is_off_and_an_int_error_key_is_named(): void
    {
        $e = $this->refusedEdge([], $this->answering(['pin' => '1234']));
        self::assertSame(['0' => ['row 0 is wrong']], $e->errors());

        $dto = $this->hydrateEdge(['--archived' => true], $this->answering(['pin' => '1234']));
        self::assertInstanceOf(EdgeFixture::class, $dto);
        self::assertSame([1234, true], [$dto->pin, $dto->archived]);
    }

    /**
     * Review, core#331: a parent's private flag with no default is set off too, and a setter that
     * refuses false is an input error naming the flag.
     */
    #[Test]
    public function an_inherited_private_flag_is_set_off_and_its_setter_may_refuse_it(): void
    {
        $definition = PayloadCommandDefinition::of(ChildFlagFixture::class);
        $dto = PayloadCommandInput::hydrate($definition, new ArrayInput([], $definition->inputDefinition()));
        self::assertInstanceOf(ChildFlagFixture::class, $dto);
        self::assertFalse($dto->confirmed());

        $refusing = PayloadCommandDefinition::of(RefusesOffFixture::class);
        try {
            PayloadCommandInput::hydrate($refusing, new ArrayInput([], $refusing->inputDefinition()));
            self::fail('accepted');
        } catch (PayloadCommandInputException $e) {
            self::assertSame(['--agree' => ['must be given']], $e->errors());
        }
    }

    /** Review, core#331: a flag the constructor set is kept; a method-only flag is refused up front. */
    #[Test]
    public function a_flag_set_by_the_constructor_is_kept_and_one_with_no_property_is_refused(): void
    {
        $definition = PayloadCommandDefinition::of(ConstructedFlagFixture::class);
        $dto = PayloadCommandInput::hydrate($definition, new ArrayInput([], $definition->inputDefinition()));
        self::assertInstanceOf(ConstructedFlagFixture::class, $dto);
        self::assertTrue($dto->force());

        try {
            PayloadCommandDefinition::of(MethodOnlyFlagFixture::class);
            self::fail('read');
        } catch (InvalidPayloadCommandException $e) {
            self::assertSame(MethodOnlyFlagFixture::class . '::setForce() is a flag but writes no property $force the console can see. Declare it, so a run without --force keeps or sets its value knowingly.', $e->getMessage());
        }
    }

    /** Review, core#331: validate() naming a field with no message still refuses, as HTTP does. */
    #[Test]
    public function a_validate_entry_without_a_message_still_refuses(): void
    {
        $definition = PayloadCommandDefinition::of(EmptyRefusalFixture::class);
        try {
            PayloadCommandInput::hydrate($definition, new ArrayInput([], $definition->inputDefinition()));
            self::fail('accepted');
        } catch (PayloadCommandInputException $e) {
            self::assertSame(['general' => ['is invalid.']], $e->errors());
        }
    }

    /** Review, core#331: an int-backed enum takes the int an input built in code holds; '01' is not 1. */
    #[Test]
    public function an_int_backed_enum_takes_its_value_as_int_or_exact_string(): void
    {
        foreach ([2, '2'] as $given) {
            $dto = $this->hydrateEdge(['--archived' => true, '--number' => $given], $this->answering(['pin' => '1']));
            self::assertInstanceOf(EdgeFixture::class, $dto);
            self::assertSame(InputNumber::Two, $dto->number);
        }

        $e = $this->refusedEdge(['--archived' => true, '--number' => '01'], $this->answering(['pin' => '1']));
        self::assertSame(['--number' => ["expected one of: 1, 2, got '01'."]], $e->errors());
    }

    /** @param array<string, mixed> $parameters */
    private function hydrateEdge(array $parameters, ?PayloadCommandPrompter $prompter): object
    {
        $definition = PayloadCommandDefinition::of(EdgeFixture::class);

        return PayloadCommandInput::hydrate($definition, new ArrayInput($parameters, $definition->inputDefinition()), $prompter);
    }

    /** @param array<string, mixed> $parameters */
    private function refusedEdge(array $parameters, ?PayloadCommandPrompter $prompter): PayloadCommandInputException
    {
        try {
            $this->hydrateEdge($parameters, $prompter);
        } catch (PayloadCommandInputException $e) {
            return $e;
        }
        self::fail('accepted');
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

enum InputNumber: int
{
    case One = 1;
    case Two = 2;
}

#[AsCommand(name: 'fixture:edge')]
final class EdgeFixture implements ValidatablePayloadInterface
{
    #[CommandPrompt(question: 'PIN')]
    public ?int $pin = null;

    public bool $archived;

    public ?InputNumber $number = null;

    public function setPin(int $pin): void
    {
        $this->pin = $pin;
    }

    public function setArchived(bool $archived): void
    {
        $this->archived = $archived;
    }

    public function setNumber(?InputNumber $number): void
    {
        $this->number = $number;
    }

    public function validate(): array
    {
        // PHP turns the key '0' into the int 0, whatever the contract says: the case under test.
        return $this->archived ? [] : ['0' => ['row 0 is wrong']]; // @phpstan-ignore return.type
    }
}

abstract class ParentFlagFixture
{
    private bool $confirmed;

    public function setConfirmed(bool $confirmed): void
    {
        $this->confirmed = $confirmed;
    }

    public function confirmed(): bool
    {
        return $this->confirmed;
    }
}

#[AsCommand(name: 'fixture:child-flag')]
final class ChildFlagFixture extends ParentFlagFixture
{
}

#[AsCommand(name: 'fixture:refuses-off')]
final class RefusesOffFixture
{
    public bool $agree;

    public function setAgree(bool $agree): void
    {
        if (!$agree) {
            throw new ValidationException(['agree' => ['must be given']]);
        }
        $this->agree = $agree;
    }
}

#[AsCommand(name: 'fixture:constructed-flag')]
final class ConstructedFlagFixture
{
    private bool $force;

    public function __construct()
    {
        $this->force = true;
    }

    public function setForce(bool $force): void
    {
        $this->force = $force;
    }

    public function force(): bool
    {
        return $this->force;
    }
}

#[AsCommand(name: 'fixture:method-only-flag')]
final class MethodOnlyFlagFixture
{
    public bool $enabled = true;

    public function setForce(bool $force): void
    {
        $this->enabled = !$force;
    }
}

#[AsCommand(name: 'fixture:empty-refusal')]
final class EmptyRefusalFixture implements ValidatablePayloadInterface
{
    public function validate(): array
    {
        return ['general' => []];
    }
}

#[AsCommand(name: 'fixture:hidden-refusal')]
final class HiddenRefusalFixture implements ValidatablePayloadInterface
{
    #[CommandPrompt('Token', hidden: true)]
    private string $token = '';

    public function setToken(string $token): void
    {
        if (strlen($token) < 3) {
            throw new ValidationException(['token' => ["'{$token}' is too short."]]);
        }
        $this->token = $token;
    }

    public function validate(): array
    {
        return ['token' => ["'{$this->token}' is not a known token."]];
    }
}

#[AsCommand(name: 'fixture:constructed-prompt')]
final class ConstructedPromptFixture
{
    #[CommandPrompt('Token')]
    private string $token;

    public function __construct()
    {
        $this->token = 'abc';
    }

    public function setToken(string $token): void
    {
        $this->token = $token;
    }

    public function token(): string
    {
        return $this->token;
    }
}

#[AsCommand(name: 'fixture:cross-refusal')]
final class CrossRefusalFixture
{
    #[CommandPrompt('Secret', hidden: true)]
    private string $secret = '';

    #[CommandArgument]
    private string $name = '';

    private int $count = 0;

    public function setSecret(string $secret): void
    {
        $this->secret = $secret;
    }

    public function setName(string $name): void
    {
        // Keyed to the hidden field, whatever the order the console sets them in.
        if ($name === 'same') {
            throw new ValidationException(['secret' => ['must differ from ' . $name]]);
        }
        $this->name = $name;
    }

    public function setCount(int $count): void
    {
        if ($count > 10) {
            throw new ValidationException([]);
        }
        $this->count = $count;
    }
}

#[AsCommand(name: 'fixture:sentinel')]
final class SentinelFixture implements ValidatablePayloadInterface
{
    private int $count = 1;

    public function setCount(int $count): void
    {
        $this->count = $count;
    }

    public function validate(): array
    {
        return ['validate' => ['was called.']];
    }
}

#[AsCommand(name: 'fixture:must-agree')]
final class MustAgreeFixture
{
    public bool $agree;

    public function setAgree(bool $agree): void
    {
        if (!$agree) {
            throw new ValidationException([]);
        }
        $this->agree = $agree;
    }
}

#[AsCommand(name: 'fixture:quoting-validate')]
final class QuotingValidateFixture implements ValidatablePayloadInterface
{
    #[CommandPrompt('Token', hidden: true)]
    private string $token = '';

    #[CommandArgument]
    private string $name = '';

    public function setToken(string $token): void
    {
        $this->token = $token;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function validate(): array
    {
        // Keyed to the visible field, quoting the hidden one: the shape a key-based redaction misses.
        return ['name' => [sprintf("'%s' may not be named %s.", $this->token, $this->name), 'is too short.']];
    }
}

#[AsCommand(name: 'fixture:abort-order')]
final class AbortOrderFixture
{
    /** @var list<string> the setters that ran, in order */
    public static array $set = [];

    public ?string $before = null;

    #[CommandPrompt(question: 'PIN')]
    public ?string $pin = null;

    public ?string $after = null;

    public function setBefore(string $before): void
    {
        self::$set[] = 'before';
        $this->before = $before;
    }

    public function setPin(string $pin): void
    {
        self::$set[] = 'pin';
        $this->pin = $pin;
    }

    public function setAfter(string $after): void
    {
        self::$set[] = 'after';
        $this->after = $after;
    }
}
