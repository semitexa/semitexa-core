<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Cli;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\CommandColumn;
use Semitexa\Core\Cli\ConsoleNoticeLevel;
use Semitexa\Core\Cli\ConsoleResource;
use Semitexa\Core\Cli\ConsoleResourceRenderer;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

/** What a console command returns and how the console prints it (tk-console-payload-contract-design, S3). */
final class ConsoleResourceRendererTest extends TestCase
{
    #[Test]
    public function the_answer_goes_to_standard_output_and_notices_to_standard_error(): void
    {
        $output = new SplitOutput();
        $resource = ConsoleResource::lines('Created user ada.')
            ->withLine('Role: admin')
            ->withNotice(ConsoleNoticeLevel::Warning, 'No mailer: the invitation was not sent.');

        $code = (new ConsoleResourceRenderer())->render($resource, $output, json: false);

        self::assertSame(0, $code);
        self::assertSame("Created user ada.\nRole: admin\n", $output->fetch());
        self::assertSame("warning: No mailer: the invitation was not sent.\n", $output->errors->fetch());
    }

    #[Test]
    public function one_stream_gets_the_notices_after_the_answer_and_a_given_error_stream_gets_them_alone(): void
    {
        $resource = ConsoleResource::lines('answer')->withNotice(ConsoleNoticeLevel::Warning, 'careful');

        $merged = new BufferedOutput();
        (new ConsoleResourceRenderer())->render($resource, $merged, json: false);
        self::assertSame("answer\nwarning: careful\n", $merged->fetch());

        $answer = new BufferedOutput();
        $errors = new BufferedOutput();
        (new ConsoleResourceRenderer())->render($resource, $answer, json: false, errors: $errors);
        self::assertSame("answer\n", $answer->fetch());
        self::assertSame("warning: careful\n", $errors->fetch());
    }

    #[Test]
    public function the_answer_streams_verbosity_decides_which_notices_a_given_error_stream_shows(): void
    {
        $resource = ConsoleResource::lines('answer')->withNotice(ConsoleNoticeLevel::Warning, 'careful')->withNotice(ConsoleNoticeLevel::Error, 'failed');

        $errors = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL);
        (new ConsoleResourceRenderer())->render($resource, new BufferedOutput(OutputInterface::VERBOSITY_QUIET), json: false, errors: $errors);
        self::assertSame("error: failed\n", $errors->fetch(), 'quiet answer: only the error, though the error stream is normal');

        $errors = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);
        (new ConsoleResourceRenderer())->render($resource, new BufferedOutput(), json: false, errors: $errors);
        self::assertSame("warning: careful\nerror: failed\n", $errors->fetch(), 'normal answer: every notice, though the error stream is quiet');
    }

    #[Test]
    public function a_c1_control_is_replaced_in_text_that_is_not_valid_utf8_too(): void
    {
        $output = new BufferedOutput();
        (new ConsoleResourceRenderer())->render(ConsoleResource::lines("\xFFbefore\u{009B}2Jafter", "ok \u{00E9}"), $output, json: false);

        self::assertSame("\u{FFFD}before?2Jafter\nok \u{00E9}\n", $output->fetch());
    }

    #[Test]
    public function json_carries_no_raw_control_or_non_ascii_byte_and_parses_to_the_same_value(): void
    {
        $output = new BufferedOutput();
        (new ConsoleResourceRenderer())->render(ConsoleResource::lines("csi \u{009B}2J caf\u{00E9}"), $output, json: true);

        $json = $output->fetch();
        self::assertSame('{"lines":["csi \\u009b2J caf\\u00e9"],"table":null,"notices":[],"exit_code":0}' . "\n", $json);
        self::assertSame(["csi \u{009B}2J caf\u{00E9}"], json_decode($json, true, flags: JSON_THROW_ON_ERROR)['lines']);
    }

    #[Test]
    public function a_column_with_a_get_hook_is_read_through_it(): void
    {
        $document = (new ConsoleResourceRenderer())->document(ConsoleResource::lines()->withTable(HookedRow::class, [new HookedRow()]));

        self::assertSame([['computed' => 'computed', 'passthrough' => null, 'virtual' => 'v']], $document['table']['rows'] ?? null);

        $this->expectException(\DomainException::class);
        ConsoleResource::lines()->withTable(FailingHookRow::class, [new FailingHookRow()]);
    }

    #[Test]
    public function json_is_one_document_holding_everything(): void
    {
        $output = new SplitOutput();
        $resource = ConsoleResource::lines('2 users')
            ->withTable(UserRow::class, [new UserRow('ada', Role::Admin, new \DateTimeImmutable('2026-12-19T10:00:00+00:00'), true, 'hash-1'), new UserRow('bob', Role::Member, null, false, 'hash-2')])
            ->withNotice(ConsoleNoticeLevel::Info, 'One more is disabled.')
            ->withExitCode(3);

        $code = (new ConsoleResourceRenderer())->render($resource, $output, json: true);

        self::assertSame(3, $code);
        self::assertSame(
            '{"lines":["2 users"],"table":{"columns":[{"name":"name","header":"Login"},{"name":"role","header":"Role"},{"name":"createdAt","header":"Created at"},{"name":"active","header":"Active"}],'
            . '"rows":[{"name":"ada","role":"admin","createdAt":"2026-12-19T10:00:00+00:00","active":true},{"name":"bob","role":"member","createdAt":null,"active":false}]},'
            . '"notices":[{"level":"info","message":"One more is disabled."}],"exit_code":3}' . "\n",
            $output->fetch(),
        );
        self::assertSame('', $output->errors->fetch(), 'under --json the notices are in the document');
    }

    #[Test]
    public function json_is_printed_under_quiet_and_so_is_an_error_notice(): void
    {
        $output = new SplitOutput(OutputInterface::VERBOSITY_QUIET);
        $resource = ConsoleResource::lines('done')->withNotice(ConsoleNoticeLevel::Warning, 'minor')->withNotice(ConsoleNoticeLevel::Error, 'the mirror failed');

        (new ConsoleResourceRenderer())->render($resource, $output, json: false);
        self::assertSame('', $output->fetch());
        self::assertSame("error: the mirror failed\n", $output->errors->fetch());

        (new ConsoleResourceRenderer())->render($resource, $output, json: true);
        self::assertSame('{"lines":["done"],"table":null,"notices":[{"level":"warning","message":"minor"},{"level":"error","message":"the mirror failed"}],"exit_code":0}' . "\n", $output->fetch());
    }

    #[Test]
    public function the_table_shows_only_marked_properties_in_their_order(): void
    {
        $output = new SplitOutput();
        $resource = ConsoleResource::lines()->withTable(UserRow::class, [new UserRow('ada', Role::Admin, null, true, 'secret-hash')]);

        (new ConsoleResourceRenderer())->render($resource, $output, json: false);

        $text = $output->fetch();
        self::assertSame(
            "+-------+-------+------------+--------+\n"
            . "| Login | Role  | Created at | Active |\n"
            . "+-------+-------+------------+--------+\n"
            . "| ada   | admin |            | true   |\n"
            . "+-------+-------+------------+--------+\n",
            $text,
        );
        self::assertStringNotContainsString('secret-hash', $text);
    }

    #[Test]
    public function what_the_command_returned_is_printed_as_data_not_markup_or_terminal_control(): void
    {
        $output = new SplitOutput(decorated: true);
        $resource = ConsoleResource::lines("<error>not red</error> \e[2Jcleared?\rback")
            ->withTable(UserRow::class, [new UserRow('<info>x</info>', Role::Member, null, false, '')])
            ->withNotice(ConsoleNoticeLevel::Warning, "\e]0;title\x07");

        (new ConsoleResourceRenderer())->render($resource, $output, json: false);

        $text = $output->fetch();
        self::assertStringStartsWith("<error>not red</error> ?[2Jcleared??back\n", $text);
        self::assertStringContainsString('| <info>x</info> |', $text);
        // The only escape sequences left are the table header's own colours.
        self::assertSame(4, substr_count($text, "\e[32m"));
        self::assertSame(8, substr_count($text, "\e["));
        self::assertSame("warning: ?]0;title?\n", $output->errors->fetch());
    }

    #[Test]
    public function a_row_of_another_class_or_an_unprintable_cell_is_refused_where_it_is_returned(): void
    {
        try {
            ConsoleResource::lines()->withTable(UserRow::class, [new \stdClass()]);
            self::fail('a row of another class was taken');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Row 0 is stdClass, not a ' . UserRow::class . '.', $e->getMessage());
        }

        try {
            ConsoleResource::lines()->withTable(ListRow::class, [new ListRow(['a'])]);
            self::fail('an array cell was taken');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(ListRow::class . '::$tags is array: a table cell is a scalar, null, an enum, a date or a Stringable.', $e->getMessage());
        }

        try {
            ConsoleResource::lines()->withTable(\stdClass::class, []);
            self::fail('a class with no column was taken');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('stdClass has no #[CommandColumn] property: mark each public property the table shows.', $e->getMessage());
        }
    }

    #[Test]
    public function an_exit_code_is_a_process_exit_code(): void
    {
        self::assertSame(255, ConsoleResource::lines()->withExitCode(255)->exitCode());
        foreach ([-1, 256] as $code) {
            try {
                ConsoleResource::lines()->withExitCode($code);
                self::fail("{$code} was taken");
            } catch (\InvalidArgumentException $e) {
                self::assertSame("An exit code is 0 to 255, not {$code}.", $e->getMessage());
            }
        }
    }

    #[Test]
    public function each_with_returns_a_copy(): void
    {
        $first = ConsoleResource::lines('a');
        $second = $first->withLine('b')->withExitCode(1);

        self::assertSame(['a'], $first->getLines());
        self::assertSame(0, $first->exitCode());
        self::assertSame(['a', 'b'], $second->getLines());
    }

    #[Test]
    public function an_uninitialized_column_is_empty_and_a_non_finite_float_is_its_word(): void
    {
        $row = new MeasureRow();
        $row->ratio = NAN;

        $document = (new ConsoleResourceRenderer())->document(ConsoleResource::lines()->withTable(MeasureRow::class, [$row]));

        self::assertSame([['label' => null, 'ratio' => 'NAN']], $document['table']['rows'] ?? null);
    }
}

enum Role: string
{
    case Admin = 'admin';
    case Member = 'member';
}

final class UserRow
{
    public function __construct(
        #[CommandColumn(header: 'Login')] public string $name,
        #[CommandColumn] public Role $role,
        #[CommandColumn] public ?\DateTimeImmutable $createdAt,
        #[CommandColumn] public bool $active,
        public string $passwordHash,
    ) {
    }
}

final class ListRow
{
    /** @param list<string> $tags */
    public function __construct(#[CommandColumn] public array $tags)
    {
    }
}

final class MeasureRow
{
    #[CommandColumn] public string $label;
    #[CommandColumn] public float $ratio = 0.0;
}

final class HookedRow
{
    #[CommandColumn] public string $computed { get => $this->computed ?? 'computed'; set { $this->computed = $value; } }
    #[CommandColumn] public string $passthrough { get => $this->passthrough; set { $this->passthrough = $value; } }
    #[CommandColumn] public string $virtual { get => 'v'; }
}

final class FailingHookRow
{
    #[CommandColumn] public string $broken { get => throw new \DomainException('the row is broken'); }
}

/** Standard output and standard error kept apart, as a terminal's ConsoleOutput has them. */
final class SplitOutput extends BufferedOutput implements ConsoleOutputInterface
{
    public BufferedOutput $errors;

    public function __construct(int $verbosity = self::VERBOSITY_NORMAL, bool $decorated = false)
    {
        parent::__construct($verbosity, $decorated);
        $this->errors = new BufferedOutput($verbosity, $decorated);
    }

    public function getErrorOutput(): OutputInterface
    {
        return $this->errors;
    }

    public function setErrorOutput(OutputInterface $error): void
    {
        throw new \LogicException('not used');
    }

    public function section(): ConsoleSectionOutput
    {
        throw new \LogicException('not used');
    }
}
