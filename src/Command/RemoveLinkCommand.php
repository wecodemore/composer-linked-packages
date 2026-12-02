<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Command;

use Composer\Command\RemoveCommand;
use Composer\Package\BasePackage;
use Composer\Pcre\Preg;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class RemoveLinkCommand extends AbstractLinkedRequireCommand
{
    /**
     * @return void
     */
    protected function configure(): void
    {
        $this
            ->setName('remove-link')
            ->setDescription('Removes requirements of linked packages and updates them')
            ->setDefinition([
                new InputArgument(
                    'packages',
                    InputArgument::IS_ARRAY | InputArgument::REQUIRED,
                    'Package names to remove from config.linked-packages.require. '
                    . 'Wildcards are supported.'
                ),
            ])
            ->setHelp(
                <<<EOT
The <info>remove-link</info> command removes requirements from config.linked-packages.require
in composer.json, and updates the packages like <info>remove</info> does, so that the
requirements of the root package apply again.

<info>composer remove-link acme/foo</info>

If the linked packages are disabled with <info>use-links --disable</info>, --no-install
is assumed and only composer.local.lock is updated.
EOT
            );

        $this->inheritOptionsFromCommand(new RemoveCommand(), ['dev', 'dry-run', 'unused']);
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $require = $this->readCurrentlyLinkedRequire();
        $removed = [];
        foreach ($input->getArgument('packages') as $package) {
            $matches = Preg::grep(BasePackage::packageNameToRegexp($package), array_keys($require));
            if ($matches === []) {
                $this->getIO()->writeError(
                    "<warning>{$package} is not listed in config.linked-packages.require "
                    . "and has not been removed</warning>"
                );
            }
            foreach ($matches as $name) {
                unset($require[$name]);
                $removed[] = $name;
            }
        }
        if ($removed === []) {
            return 0;
        }

        $updateOptions = [];
        if (
            !$this->isOptionSet($input, 'no-update-with-dependencies')
            && !$this->isOptionSet($input, 'update-with-all-dependencies')
            && !$this->isOptionSet($input, 'with-all-dependencies')
        ) {
            $updateOptions['--with-dependencies'] = true;
        }

        return $this->writeAndUpdate(
            $input,
            $output,
            $require,
            $removed,
            $updateOptions,
            'Removal failed'
        );
    }

    /**
     * @param InputInterface $input
     * @param string $name
     * @return bool
     */
    private function isOptionSet(InputInterface $input, string $name): bool
    {
        return $input->hasOption($name) && ($input->getOption($name) === true);
    }
}
