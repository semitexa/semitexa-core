<?php

declare(strict_types=1);

namespace Semitexa\Core\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Limit\AsLimitKey;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The limit keys the installed code consults (#[AsLimitKey]): what a product
 * binding its own LimitsInterface is able to limit.
 */
#[AsCommand(name: 'limits:keys', description: 'List the limit keys apps and tools consult (#[AsLimitKey]), so a product knows what it can limit.')]
final class LimitKeysCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected ClassDiscovery $classDiscovery;

    protected function configure(): void
    {
        $this->setName('limits:keys')
            ->setDescription('List the limit keys apps and tools consult (#[AsLimitKey]), so a product knows what it can limit.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ['keys' => $keys, 'errors' => $errors] = self::keys($this->classDiscovery->findClassesWithAttribute(AsLimitKey::class));
        $status = $errors === [] ? Command::SUCCESS : Command::FAILURE;

        if ((bool) $input->getOption('json')) {
            $output->writeln(json_encode(['keys' => $keys, 'errors' => $errors], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

            return $status;
        }
        foreach ($errors as $error) {
            $output->writeln('<error>' . $error . '</error>');
        }
        if ($keys === [] && $errors === []) {
            $output->writeln('No limit keys are declared. An app declares one with #[AsLimitKey] on the class that asks LimitsInterface.');
        }
        foreach ($keys as $key) {
            $output->writeln(sprintf('%s  %s  (%s)', $key['key'], $key['summary'], implode(', ', $key['declared_by'])));
        }

        return $status;
    }

    /**
     * One row per key, sorted, with every class that declares it, and one
     * error per declaration that cannot be read (a badly named key, a class
     * that fails to load): the command fails on them rather than list part of
     * a class's keys as all of them.
     *
     * @param iterable<string> $classes
     * @return array{keys: list<array{key: string, summary: string, declared_by: list<string>}>, errors: list<string>}
     */
    public static function keys(iterable $classes): array
    {
        $rows = [];
        $errors = [];
        foreach ($classes as $class) {
            try {
                if (!class_exists($class)) {
                    continue;
                }
                $attributes = (new \ReflectionClass($class))->getAttributes(AsLimitKey::class);
            } catch (\Throwable $e) {
                $errors[] = "{$class}: {$e->getMessage()}";
                continue;
            }
            foreach ($attributes as $attribute) {
                try {
                    $declared = $attribute->newInstance();
                } catch (\Throwable $e) {
                    $errors[] = "{$class}: {$e->getMessage()}";
                    continue;
                }
                $rows[$declared->key] ??= ['key' => $declared->key, 'summary' => '', 'declared_by' => []];
                if ($rows[$declared->key]['summary'] === '') {
                    $rows[$declared->key]['summary'] = $declared->summary;
                }
                $rows[$declared->key]['declared_by'][] = $class;
            }
        }
        ksort($rows);

        return ['keys' => array_values($rows), 'errors' => $errors];
    }
}
