<?php

declare(strict_types=1);

namespace Semitexa\Core\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Discovery\SealedCodeMap;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** The last step of an image's build, after all code is in place: {@see SealedCodeMap}. */
#[AsCommand(name: 'code:seal', description: 'Write the map of the code into an image being built, so a start reads it instead of every source file. Used when SEMITEXA_SEALED_CODE=1.')]
final class CodeSealCommand extends BaseCommand
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $map = SealedCodeMap::seal($this->getProjectRoot());
            $alone = SealedCodeMap::sealPackages($this->getProjectRoot());
        } catch (\RuntimeException $failure) {
            $output->writeln('<error>' . $failure->getMessage() . '</error>');

            return self::FAILURE;
        }
        foreach ($map->unloadable as $class => $why) {
            $output->writeln("Does not load: {$class}: {$why}", OutputInterface::OUTPUT_RAW);
        }
        $output->writeln(sprintf('%s: %d classes, %d with attributes.', SealedCodeMap::RELATIVE_FILE, count($map->classMap), count($map->attributes)));
        $output->writeln($alone === null
            ? SealedCodeMap::PACKAGES_FILE . ': the packages alone, for an image that gets another src/.'
            : "No map of the packages alone, so a start with another src/ reads every file: {$alone}", OutputInterface::OUTPUT_RAW);
        $output->writeln('It is read when ' . SealedCodeMap::ENV . '=1. Seal again after any change of the code.');

        return self::SUCCESS;
    }
}
