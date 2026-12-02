<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Command;

use Composer\Command\BaseCommand;
use Composer\Config;
use Composer\Factory;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WeCodeMore\LinkedPackages\LinkedPackages;
use WeCodeMore\LinkedPackages\LocalLock;
use WeCodeMore\LinkedPackages\UsedLinks;

final class UseLinksCommand extends BaseCommand
{
    /**
     * @return void
     *
     * phpcs:disable Syde.Functions.FunctionLength
     */
    protected function configure(): void
    {
        // phpcs:enable Syde.Functions.FunctionLength
        $this
            ->setName('use-links')
            ->setDescription(
                'Makes the current project use the linked packages, '
                . 'writing composer.local.lock instead of composer.lock on update'
            )
            ->setDefinition([
                new InputArgument(
                    'packages',
                    InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                    'Only uses the linked packages matching these package names. '
                    . 'Wildcards are supported.'
                ),
                new InputOption(
                    'linked-repo-path',
                    null,
                    InputOption::VALUE_REQUIRED,
                    'Directory holding the linked packages file, '
                    . 'defaults to the Composer home directory.'
                ),
                new InputOption(
                    'add',
                    null,
                    InputOption::VALUE_NONE,
                    'Adds the given packages to the linked packages, instead of replacing them.'
                ),
                new InputOption(
                    'disable',
                    null,
                    InputOption::VALUE_NONE,
                    'Stops using the linked packages, keeping them for --enable.'
                ),
                new InputOption(
                    'enable',
                    null,
                    InputOption::VALUE_NONE,
                    'Uses again the linked packages disabled with --disable.'
                ),
                new InputOption(
                    'purge-links',
                    null,
                    InputOption::VALUE_NONE,
                    'Removes the links whose directory does not exist anymore.'
                ),
            ])
            ->setHelp(
                <<<EOT
The <info>use-links</info> command makes the current project use the packages
linked with the <info>link</info> command. It writes them to .linked-packages.json,
next to composer.json. While that file exists, <info>update</info> installs the linked
packages and writes composer.local.lock instead of composer.lock, and <info>install</info>
installs from composer.local.lock.

<info>composer use-links</info>
<info>composer update</info>

Without arguments, all the linked packages are used. To only use some of them:

<info>composer use-links acme/foo "acme/bar-*"</info>

Running it again replaces the linked packages used, unless <info>--add</info> is passed:

<info>composer use-links --add acme/baz</info>

To temporarily go back to composer.lock, and then to the same linked packages:

<info>composer use-links --disable</info>
<info>composer use-links --enable</info>

While disabled, changing the linked packages used keeps them disabled.

Delete .linked-packages.json to go back to composer.lock for good.

A link whose directory does not exist anymore only makes update fail when its
package is required. To remove such links from the linked packages file, after
confirmation:

<info>composer use-links --purge-links</info>
EOT
            );
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('purge-links')) {
            return $this->purgeLinks($input);
        }

        if ($input->getOption('enable') || $input->getOption('disable')) {
            return $this->enableOrDisable($input);
        }

        /** @var list<string> $only */
        $only = $input->getArgument('packages');
        $config = $this->requireComposer()->getConfig();

        if ($input->getOption('add')) {
            return $this->add($input, $config, $only);
        }

        $dir = $input->getOption('linked-repo-path') ?? LinkedPackages::getDefaultDir($config);
        $usedLinks = ['path' => str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $dir)];
        if (count($only) > 0) {
            $usedLinks['only'] = $only;
        }

        return $this->useLinks($usedLinks);
    }

    /**
     * @param InputInterface $input
     * @param Config $config
     * @param list<string >$only
     * @return int
     */
    private function add(InputInterface $input, Config $config, array $only): int
    {
        if ($only === []) {
            throw new \InvalidArgumentException('--add requires the names of the packages to add.');
        }

        if ($input->getOption('linked-repo-path') !== null) {
            throw new \InvalidArgumentException(
                '--add cannot be used with --linked-repo-path, '
                . 'which always replaces the linked packages used.'
            );
        }

        $current = UsedLinks::read(UsedLinks::getFile(Factory::getComposerFile()));

        if ($current === null) {
            $dir = LinkedPackages::getDefaultDir($config);
            $path = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $dir);

            return $this->useLinks(['path' => $path, 'only' => $only]);
        }

        $currentPath = $current['path'];

        if (!isset($current['only'])) {
            $this->getIO()->writeError(
                "<info>All packages linked from '{$currentPath}' are already in use. "
                . "Nothing to add.</info>"
            );

            return 0;
        }

        return $this->useLinks(
            [
                'path' => $currentPath,
                'only' => array_values(array_unique(array_merge($current['only'], $only))),
                'disabled' => (bool) ($current['disabled'] ?? false),
            ]
        );
    }

    /**
     * @param array{path: string, only?: list<string>, disabled?: bool} $links
     * @return int
     */
    private function useLinks(array $links): int
    {
        $io = $this->getIO();
        $only = $links['only'] ?? [];

        $isOnlyUsed = count($only) > 0;
        $linked = new LinkedPackages($links['path'], $io);
        $linksToGet = $isOnlyUsed ? $only : null;
        $linkData = $linked->getLinks($linksToGet);

        if (count($linkData) === 0) {
            throw new \RuntimeException(
                sprintf(
                    'No linked packages found in %s%s.',
                    $linked->getFile(),
                    $isOnlyUsed ? sprintf(' matching %s', implode(', ', $only)) : ''
                )
            );
        }

        $usedLinksFile = UsedLinks::getFile(Factory::getComposerFile());
        $linkNames = implode(', ', array_keys($linkData));

        $disabled = array_key_exists('disabled', $links) ? $links['disabled'] : null;

        unset($links['disabled']);
        if ($disabled === null) {
            $current = UsedLinks::read($usedLinksFile) ?? [];
            $disabled = (bool) ($current['disabled'] ?? false);
        }
        if ($disabled) {
            $links['disabled'] = true;
            $io->writeError(
                '<warning>Package links are disabled, '
                . "run 'composer use-links --enable' to use them.</warning>"
            );
        }

        UsedLinks::write($usedLinksFile, $links);

        $message = "Using the linked packages {$linkNames}";
        $message .= $disabled ? '' : ", run 'composer update' to install them";
        $io->writeError("<info>{$message}.</info>");

        return 0;
    }

    /**
     * @param InputInterface $input
     * @return int
     */
    private function enableOrDisable(InputInterface $input): int
    {
        $enable = (bool) $input->getOption('enable');
        $disable = (bool) $input->getOption('disable');

        if ($enable && $disable) {
            throw new \InvalidArgumentException('--disable and --enable cannot be used together.');
        }

        if (
            ($input->getArgument('packages') !== [])
            || ($input->getOption('linked-repo-path') !== null)
            || $input->getOption('add')
        ) {
            throw new \InvalidArgumentException(
                '--disable and --enable cannot be used with package names, '
                . '--add or --linked-repo-path.'
            );
        }

        $usedLinksFile = UsedLinks::getFile(Factory::getComposerFile());
        $usedLinks = UsedLinks::read($usedLinksFile);

        if ($usedLinks === null) {
            throw new \RuntimeException(
                'The project does not use linked packages, run composer use-links first.'
            );
        }

        unset($usedLinks['disabled']);
        if ($disable) {
            $usedLinks['disabled'] = true;
        }
        UsedLinks::write($usedLinksFile, $usedLinks);

        $composerFile = Factory::getComposerFile();
        $lockFile = $disable
            ? Factory::getLockFile($composerFile)
            : LocalLock::getFile($composerFile);

        $message = sprintf(
            'Linked packages %s, install uses %s',
            $disable ? 'disabled' : 'enabled',
            basename($lockFile)
        );

        $config = $this->requireComposer()->getConfig();
        if (!file_exists($lockFile)) {
            $message .= ' after the next update';
        } elseif (is_dir($config->get('vendor-dir'))) {
            $message .= ', run composer install to update the vendor dir';
        }

        $this->getIO()->writeError("<info>{$message}</info>");

        return 0;
    }

    /**
     * @param InputInterface $input
     * @return int
     */
    private function purgeLinks(InputInterface $input): int
    {
        if (
            ($input->getArgument('packages') !== [])
            || $input->getOption('add')
            || $input->getOption('disable')
            || $input->getOption('enable')
        ) {
            throw new \InvalidArgumentException(
                '--purge-links can only be used with --linked-repo-path.'
            );
        }

        $io = $this->getIO();
        $composer = $this->tryComposer();
        $config = ($composer !== null) ? $composer->getConfig() : Factory::createConfig($io);

        $linkedRepoPath = $input->getOption('linked-repo-path')
            ?? LinkedPackages::getDefaultDir($config);
        $linked = new LinkedPackages($linkedRepoPath, $io);
        $linkedRepoFile = $linked->getFile();

        $missing = $linked->getMissingLinks();
        if ($missing === []) {
            $io->writeError(
                "<info>No links pointing to missing directories found in {$linkedRepoFile}.</info>"
            );

            return 0;
        }

        $io->writeError(
            "<info>Links of missing directories found in {$linkedRepoFile}:</info>"
        );
        foreach ($missing as $name => $link) {
            $io->writeError("  - {$name} ({$link['url']})");
        }
        if (!$io->askConfirmation('Remove them [<comment>yes</comment>]? ', true)) {
            return 0;
        }

        $missingNames = array_keys($missing);
        $missingNamesList = implode(', ', $missingNames);
        foreach ($missingNames as $name) {
            $linked->unlink($name);
        }
        $io->writeError("<info>Removed the links of {$missingNamesList}.</info>");

        return 0;
    }
}
