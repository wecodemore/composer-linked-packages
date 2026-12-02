<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Command;

use Composer\Command\BaseCommand;
use Composer\Factory;
use Composer\Json\JsonFile;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WeCodeMore\LinkedPackages\LinkedPackages;

final class LinkCommand extends BaseCommand
{
    /**
     * @return void
     */
    protected function configure(): void
    {
        $this
            ->setName('link')
            ->setDescription(
                'Links the current package so that projects can install it from its directory'
            )
            ->setDefinition([
                new InputOption(
                    'as-version',
                    null,
                    InputOption::VALUE_REQUIRED,
                    'Version to expose the package as, e.g. 1.x-dev.'
                ),
                new InputOption(
                    'linked-repo-path',
                    null,
                    InputOption::VALUE_REQUIRED,
                    'Linked packages repository directory, defaults to the Composer home directory.'
                ),
            ])
            ->setHelp(
                <<<EOT
The <info>link</info> command links the package in the current directory, so that
projects can install it from there instead of from their repositories.

<info>composer link --as-version=1.x-dev</info>

Then run <info>composer use-links</info> in a project to use it.
EOT
            )
        ;
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = $this->getIO();
        $composerFile = new JsonFile(Factory::getComposerFile(), null, $io);
        $composerFilePath = $composerFile->getPath();
        if (!$composerFile->exists()) {
            throw new \RuntimeException(
                "{$composerFilePath} not found, "
                . "run this command in the directory of the package to link."
            );
        }

        $composerJson = $composerFile->read();
        if (!isset($composerJson['name']) || !is_string($composerJson['name'])) {
            throw new \RuntimeException("{$composerFilePath} must define a \"name\" to be linked.");
        }

        $repoPath = $input->getOption('linked-repo-path')
                    ?? LinkedPackages::getDefaultDir(Factory::createConfig($io));
        $linkedPackages = new LinkedPackages($repoPath, $io);
        $path = dirname((string) realpath($composerFilePath));
        $version = $input->getOption('as-version');
        $linkedPackages->link($composerJson['name'], $path, $version);
        $repoPathFile = $linkedPackages->getFile();

        $linkName = $composerJson['name'];
        if ($version !== null) {
            $linkName .= " as {$version}";
        }
        $io->writeError("<info>Linked {$linkName} from {$path} in {$repoPathFile} </info>");

        return 0;
    }
}
