<?php

declare(strict_types=1);

namespace Semitexa\Core\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Limit\AsLimitKey;
use Semitexa\Core\Limit\AsUsageMetric;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The limit keys the installed code consults (#[AsLimitKey]) and the usage
 * metrics it records (#[AsUsageMetric]): what a product binding its own
 * LimitsInterface is able to limit, and what it can read per account.
 */
#[AsCommand(name: 'limits:keys', description: 'List the limit keys apps and tools consult (#[AsLimitKey]) and the usage metrics they record (#[AsUsageMetric]).')]
final class LimitKeysCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected ClassDiscovery $classDiscovery;

    protected function configure(): void
    {
        $this->setName('limits:keys')
            ->setDescription('List the limit keys apps and tools consult (#[AsLimitKey]) and the usage metrics they record (#[AsUsageMetric]).')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ['keys' => $keys, 'errors' => $keyErrors] = self::keys($this->classDiscovery->findClassesWithAttribute(AsLimitKey::class));
        ['metrics' => $metrics, 'errors' => $metricErrors] = self::metrics($this->classDiscovery->findClassesWithAttribute(AsUsageMetric::class));
        $errors = [...$keyErrors, ...$metricErrors];
        // A class discovery could not load is in neither list, whatever it
        // declares: the listing is then not complete, and says so the way
        // lint:di does (CodeRabbit, core#325). The rows read are kept.
        foreach ($this->classDiscovery->unloadableClasses() as $class => $reason) {
            $errors[] = "{$class}: could not be loaded, so its limit keys and usage metrics are not listed: {$reason}";
        }
        $status = $errors === [] ? Command::SUCCESS : Command::FAILURE;

        if ((bool) $input->getOption('json')) {
            $output->writeln(json_encode(['keys' => $keys, 'metrics' => $metrics, 'errors' => $errors], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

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
        $output->writeln('');
        $output->writeln($metrics === [] ? 'No usage metrics are declared. An app declares one with #[AsUsageMetric] on the class that records it.' : 'Usage metrics:');
        foreach ($metrics as $metric) {
            $output->writeln(sprintf('%s  %s  (%s)', $metric['metric'], $metric['summary'], implode(', ', $metric['declared_by'])));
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
        ['rows' => $rows, 'errors' => $errors] = self::declared($classes, AsLimitKey::class, static fn (AsLimitKey $k): array => [$k->key, $k->summary]);

        return ['keys' => array_map(static fn (array $r): array => ['key' => $r['name'], 'summary' => $r['summary'], 'declared_by' => $r['declared_by']], $rows), 'errors' => $errors];
    }

    /**
     * The usage metrics, read the way {@see keys()} reads limit keys.
     *
     * @param iterable<string> $classes
     * @return array{metrics: list<array{metric: string, summary: string, declared_by: list<string>}>, errors: list<string>}
     */
    public static function metrics(iterable $classes): array
    {
        ['rows' => $rows, 'errors' => $errors] = self::declared($classes, AsUsageMetric::class, static fn (AsUsageMetric $m): array => [$m->metric, $m->summary]);

        return ['metrics' => array_map(static fn (array $r): array => ['metric' => $r['name'], 'summary' => $r['summary'], 'declared_by' => $r['declared_by']], $rows), 'errors' => $errors];
    }

    /**
     * @template T of object
     * @param iterable<string> $classes
     * @param class-string<T> $attributeClass
     * @param \Closure(T): array{0: string, 1: string} $nameAndSummary
     * @return array{rows: list<array{name: string, summary: string, declared_by: list<string>}>, errors: list<string>}
     */
    private static function declared(iterable $classes, string $attributeClass, \Closure $nameAndSummary): array
    {
        $rows = [];
        $errors = [];
        foreach ($classes as $class) {
            try {
                if (!class_exists($class)) {
                    continue;
                }
                $attributes = (new \ReflectionClass($class))->getAttributes($attributeClass);
            } catch (\Throwable $e) {
                $errors[] = "{$class}: {$e->getMessage()}";
                continue;
            }
            foreach ($attributes as $attribute) {
                try {
                    [$name, $summary] = $nameAndSummary($attribute->newInstance());
                } catch (\Throwable $e) {
                    $errors[] = "{$class}: {$e->getMessage()}";
                    continue;
                }
                $rows[$name] ??= ['name' => $name, 'summary' => '', 'declared_by' => []];
                if ($rows[$name]['summary'] === '') {
                    $rows[$name]['summary'] = $summary;
                }
                $rows[$name]['declared_by'][] = $class;
            }
        }
        ksort($rows);

        return ['rows' => array_values($rows), 'errors' => $errors];
    }
}
