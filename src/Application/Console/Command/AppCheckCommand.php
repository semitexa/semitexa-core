<?php

declare(strict_types=1);

namespace Semitexa\Core\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Application\Service\Check\AppCheck;
use Semitexa\Core\Support\ProjectRoot;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Checks an app's code before it is started: files parse, classes load, the container builds,
 * apps, handlers, routes and templates hold together. Needs no database, no Redis and no network, and
 * starts no other program, so it runs where a site's code is only being looked at. bin/semitexa
 * runs it without the container ({@see AppCheck}): an app that cannot start is what it is for.
 */
#[AsCommand(name: 'app:check', description: 'Check the app\'s code with no database and no network: syntax, classes, container, apps, handlers, routes, templates. Every problem names its file and line.')]
final class AppCheckCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('app:check');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print one JSON report: ok, checks, problems [{check, file, line, message}]');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $json = (bool) $input->getOption('json');
        // What is logged from here on stays on this machine: the copy LOG_REMOTE asks for is the network.
        putenv('LOG_REMOTE=');
        $check = new AppCheck(ProjectRoot::get());

        // Some mistakes (a missing abstract method, one class declared twice, an exit beside a class) end
        // the process where nothing can catch them. The report is still the answer, and it still goes out.
        $shown = ini_set('display_errors', 'stderr');
        register_shutdown_function(static function () use ($check, $output, $json): void {
            if (!$check->isRunning()) {
                return;
            }
            $error = error_get_last();
            self::closeBuffers(0);
            if ($error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) !== 0) {
                $check->endedBy(strtok($error['message'], "\n") ?: $error['message'], $error['file'], $error['line']);
            } else {
                $check->endedByExit();
            }
            self::write($check, $output, $json);
            exit(self::FAILURE);
        });

        // What a file prints when it is loaded is not part of the report.
        $level = ob_get_level();
        ob_start(static fn (): string => ''); // also what PHP itself flushes from it at the end
        try {
            $check->run();
        } finally {
            self::closeBuffers($level); // a loaded file may have left one of its own open
            if ($shown !== false) {
                ini_set('display_errors', $shown);
            }
        }
        self::write($check, $output, $json);

        return $check->problems() === [] ? self::SUCCESS : self::FAILURE;
    }

    /** One that refuses to be removed (ob_start with no flags) stays, and the one of this command under it, which prints nothing. */
    private static function closeBuffers(int $downTo): void
    {
        while (ob_get_level() > $downTo && @ob_end_clean()) {
        }
    }

    private static function write(AppCheck $check, OutputInterface $output, bool $json): void
    {
        $report = $check->report();
        if ($json) {
            $output->writeln(json_encode(
                $report,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
            ), OutputInterface::OUTPUT_RAW);

            return;
        }
        foreach ($report['checks'] as $name => $state) {
            $output->writeln(sprintf('%-16s %s', $name, $state), OutputInterface::OUTPUT_RAW);
        }
        foreach ($report['problems'] as $problem) {
            $where = $problem['file'] === null ? '' : $problem['file'] . ($problem['line'] === null ? '' : ':' . $problem['line']) . '  ';
            $output->writeln(sprintf("\n%s[%s]\n  %s", $where, $problem['check'], $problem['message']), OutputInterface::OUTPUT_RAW);
        }
        $output->writeln(sprintf(
            "\n%s: %d files, %d classes, %d problem(s).",
            $report['ok'] ? 'OK' : 'FAILED',
            $report['files'],
            $report['classes'],
            count($report['problems']),
        ), OutputInterface::OUTPUT_RAW);
    }
}
