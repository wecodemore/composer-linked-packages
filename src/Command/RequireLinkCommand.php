<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Command;

use Composer\Command\RequireCommand;
use Composer\Factory;
use Composer\Package\Version\VersionParser;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use WeCodeMore\LinkedPackages\LinkedPackages;
use WeCodeMore\LinkedPackages\UsedLinks;

final class RequireLinkCommand extends AbstractLinkedRequireCommand
{
    /**
     * @return void
     */
    protected function configure(): void
    {
        $this
            ->setName('require-link')
            ->setDescription('Adds requirements of linked packages and updates them')
            ->setDefinition([
                new InputArgument(
                    'packages',
                    InputArgument::IS_ARRAY | InputArgument::REQUIRED,
                    'Linked package names, optionally with a version constraint,'
                    . 'e.g. foo/bar or foo/bar:^1.0 or foo/bar=^1.0 or "foo/bar ^1.0".'
                ),
            ])
            ->setHelp(
                <<<EOT
The <info>require-link</info> command adds requirements to config.linked-packages.require
in composer.json, and updates the packages like <info>require</info> does. Those requirements
replace the ones of the root package while the project uses linked packages.

<info>composer require-link acme/foo:^2.0</info>

Without a version constraint, any version of the linked package is required.

If the linked packages are disabled with <info>use-links --disable</info>, --no-install
is assumed and only composer.local.lock is updated.
EOT
            );
        $this->inheritOptionsFromCommand(
            new RequireCommand(),
            ['dev', 'dry-run', 'prefer-install', 'fixed']
        );
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $versionParser = new VersionParser();
        $requirements = [];
        $requireLinks = $input->getArgument('packages');
        foreach ($versionParser->parseNameVersionPairs($requireLinks) as $requirement) {
            $constraint = $requirement['version'] ?? '*';
            $versionParser->parseConstraints($constraint);
            $requirements[$requirement['name']] = $constraint;
        }

        $usedLinks = UsedLinks::read(UsedLinks::getFile(Factory::getComposerFile()));
        if ($usedLinks === null) {
            throw new \RuntimeException(
                'The project does not use linked packages, run composer use-links first.'
            );
        }

        // without package names, use-links uses all the linked packages of the file
        $linked = new LinkedPackages($usedLinks['path'], $this->getIO());
        $links = array_change_key_case($linked->getLinks($usedLinks['only'] ?? null), CASE_LOWER);
        $linkedFile = $linked->getFile();
        foreach ($requirements as $name => $constraint) {
            if (!isset($links[strtolower($name)])) {
                throw new \InvalidArgumentException(
                    "Package \"{$name}\" is not one of the linked packages from {$linkedFile}."
                );
            }
        }

        $require = $this->readCurrentlyLinkedRequire();
        $names = [];
        foreach (array_keys($require) as $name) {
            $names[strtolower($name)] = $name;
        }
        foreach ($requirements as $name => $constraint) {
            $require[$names[strtolower($name)] ?? $name] = $constraint;
        }
        if (
            $input->getOption('sort-packages')
            || $this->requireComposer()->getConfig()->get('sort-packages')
        ) {
            uksort($require, 'strnatcmp');
        }

        return $this->writeAndUpdate(
            $input,
            $output,
            $require,
            array_keys($requirements),
            [],
            'Installation failed'
        );
    }
}
