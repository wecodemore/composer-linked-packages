<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Command;

use Composer\Command\BaseCommand;
use Composer\Factory;
use Composer\Json\JsonFile;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WeCodeMore\LinkedPackages\LinkedPackages;

final class UnlinkCommand extends BaseCommand
{
    /**
     * @return void
     */
    protected function configure(): void
    {
        $this
            ->setName('unlink')
            ->setDescription('Removes a package from the linked packages')
            ->setDefinition([
                new InputArgument(
                    'package',
                    InputArgument::OPTIONAL,
                    'Package to unlink, defaults to the package in the current directory.'
                ),
                new InputOption(
                    'linked-repo-path',
                    null,
                    InputOption::VALUE_REQUIRED,
                    'Directory holding the linked packages file, '
                    . 'defaults to the Composer home directory.'
                ),
            ])
            ->setHelp(
                <<<EOT
The <info>unlink</info> command removes a package from the linked packages.

<info>composer unlink acme/foo</info>

Without an argument, the package in the current directory is unlinked.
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
        $name = $input->getArgument('package');
        if ($name === null) {
            $composerFile = new JsonFile(Factory::getComposerFile(), null, $io);
            $composerJson = $composerFile->exists() ? $composerFile->read() : [];
            if (!isset($composerJson['name']) || !is_string($composerJson['name'])) {
                throw new \RuntimeException(
                    'Pass the name of the package to unlink, '
                    . 'or run this command in the directory of the package.'
                );
            }
            $name = $composerJson['name'];
        }

        $repoPath = $input->getOption('linked-repo-path')
                    ?? LinkedPackages::getDefaultDir(Factory::createConfig($io));
        $linkedPackages = new LinkedPackages($repoPath, $io);
        $linkedPackagesFile = $linkedPackages->getFile();
        if (!$linkedPackages->unlink($name)) {
            throw new \RuntimeException("{$name} is not linked in {$linkedPackagesFile}.");
        }

        $io->writeError("<info>Unlinked {$name} from {$linkedPackagesFile}.</info>");

        return 0;
    }
}
