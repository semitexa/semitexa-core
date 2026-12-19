<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints what a console command returned. As text: the lines and the table on standard output,
 * each notice on standard error. Under --json, which the console owns, not the command: one
 * JSON document on one line holding all of it, the stable contract.
 *
 * What the command returned is data, never markup: a "<error>" in a line is printed as it is,
 * and a control character (an escape sequence, a carriage return) is shown as "?" so a value
 * cannot rewrite the terminal.
 *
 * Not yet @api: part of the console-on-payload proof (tk-console-payload-contract-design, S9).
 */
final class ConsoleResourceRenderer
{
    /**
     * Non-ASCII stays escaped (\u009b, not the code point): the document may go to a terminal,
     * and a C1 control written raw would act on it; a parser reads the same value (review, core#332).
     */
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * Where the notices go as text: to $errors when given, else to a ConsoleOutput's error
     * output; an output with one stream (a buffer, a file) gets them after the answer on that
     * same stream, merged, as a caller passing one stream asked for (review, core#332). Which
     * notices are shown follows $output's verbosity: quiet shows only errors.
     *
     * @return int<0, 255> the exit code the process ends with
     */
    public function render(ConsoleResource $resource, OutputInterface $output, bool $json, ?OutputInterface $errors = null): int
    {
        $json ? $this->renderJson($resource, $output) : $this->renderText($resource, $output, $errors);

        return $resource->exitCode();
    }

    /**
     * The --json document: {"lines": [...], "table": null | {"columns": [{"name", "header"}],
     * "rows": [{name: value}]}, "notices": [{"level", "message"}], "exit_code": n}.
     *
     * @return array{lines: list<string>, table: array{columns: list<array{name: string, header: string}>, rows: list<array<string, scalar|null>>}|null, notices: list<array{level: string, message: string}>, exit_code: int}
     */
    public function document(ConsoleResource $resource): array
    {
        $table = $resource->getTable();

        return [
            'lines' => $resource->getLines(),
            'table' => $table === null ? null : ['columns' => $table->columns, 'rows' => $table->rows],
            'notices' => array_map(
                static fn (ConsoleNotice $notice): array => ['level' => $notice->level->value, 'message' => $notice->message],
                $resource->getNotices(),
            ),
            'exit_code' => $resource->exitCode(),
        ];
    }

    private function renderJson(ConsoleResource $resource, OutputInterface $output): void
    {
        // Printed under --quiet too: a caller that asked for JSON gets the document.
        $output->writeln(json_encode($this->document($resource), self::JSON_FLAGS), OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
    }

    private function renderText(ConsoleResource $resource, OutputInterface $output, ?OutputInterface $errors): void
    {
        foreach ($resource->getLines() as $line) {
            $output->writeln(self::plain($line), OutputInterface::OUTPUT_RAW);
        }

        $table = $resource->getTable();
        if ($table !== null) {
            $rendered = new Table($output);
            $rendered->setHeaders(array_map(static fn (array $column): string => OutputFormatter::escape(self::plain($column['header'])), $table->columns));
            foreach ($table->rows as $row) {
                $rendered->addRow(array_map(static fn (string|int|float|bool|null $cell): string => OutputFormatter::escape(self::plain(self::text($cell))), array_values($row)));
            }
            $rendered->render();
        }

        $errors ??= $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        // The answer stream's verbosity decides, whatever the error stream's own is (review, core#332):
        // under --quiet only an error is shown, otherwise every notice. A stream the caller made
        // silent stays silent.
        $quiet = $output->getVerbosity() <= OutputInterface::VERBOSITY_QUIET;
        foreach ($resource->getNotices() as $notice) {
            if ($quiet && $notice->level !== ConsoleNoticeLevel::Error) {
                continue;
            }
            $errors->writeln($notice->level->value . ': ' . self::plain($notice->message), OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
        }
    }

    private static function text(string|int|float|bool|null $cell): string
    {
        return match (true) {
            $cell === null => '',
            is_bool($cell) => $cell ? 'true' : 'false',
            default => (string) $cell,
        };
    }

    /** Every control character but tab and newline as "?"; a byte that is not UTF-8 as U+FFFD. */
    private static function plain(string $text): string
    {
        // Made valid UTF-8 first, so the C1 controls (U+009B, a CSI) are found in any text, not
        // only in valid text (review, core#332). JSON is always there, unlike mbstring.
        $valid = json_decode(json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);

        return (string) preg_replace('/[\x{0}-\x{8}\x{B}-\x{1F}\x{7F}-\x{9F}]/u', '?', is_string($valid) ? $valid : '');
    }
}
