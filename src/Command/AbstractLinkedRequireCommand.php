<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Command;

use Composer\Command\BaseCommand;
use Composer\Config\JsonConfigSource;
use Composer\Factory;
use Composer\Installer;
use Composer\Json\JsonFile;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use WeCodeMore\LinkedPackages\LocalLock;
use WeCodeMore\LinkedPackages\UsedLinks;

abstract class AbstractLinkedRequireCommand extends BaseCommand
{
    protected const OPTIONS_NAME_MAP = [
        'update-no-dev' => 'no-dev',
        'update-with-dependencies' => 'with-dependencies',
        'update-with-all-dependencies' => 'with-all-dependencies',
    ];

    /**
     * @param list<string> $excluded
     */
    protected function inheritOptionsFromCommand(Command $command, array $excluded): void
    {
        foreach ($command->getDefinition()->getOptions() as $option) {
            if (!in_array($option->getName(), $excluded, true)) {
                $this->getDefinition()->addOption($option);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    protected function readCurrentlyLinkedRequire(): array
    {
        $composerJson = (new JsonFile(Factory::getComposerFile()))->read();

        return $composerJson['config']['linked-packages']['require'] ?? [];
    }

    /**
     * @param InputInterface $input
     * @param OutputInterface $output
     * @param array<string, string> $require
     * @param list<string> $packages
     * @param array<string, mixed> $updateOptions
     * @param string $failureMessage
     * @return int
     */
    protected function writeAndUpdate(
        InputInterface $input,
        OutputInterface $output,
        array $require,
        array $packages,
        array $updateOptions,
        string $failureMessage
    ): int {

        $io = $this->getIO();
        $composer = $this->requireComposer();
        $composerFile = Factory::getComposerFile();
        $composerBackup = (string) file_get_contents($composerFile);

        $this->addOrRemoveLinksConfig($composerFile, $require);
        $io->writeError("<info>{$composerFile} has been updated</info>");

        $usedLinksData = UsedLinks::read(UsedLinks::getFile($composerFile));

        $usingLinks = $usedLinksData !== null;
        $isDisabled = $usingLinks && (($usedLinksData['disabled'] ?? false));

        if ($input->getOption('no-update')) {
            return $this->noUpdate($isDisabled);
        }
        if (!$usingLinks) {
            return $this->notUsingLinks();
        }

        $localLockFile = LocalLock::getFile($composerFile);
        if ($this->maybeNoInstall($input, $isDisabled, $localLockFile)) {
            $updateOptions['--no-install'] = true;
        }

        $updateCommand = $this->getApplication()->find('update');
        $updateOptions = $this->mergeOptions($input, $updateOptions, $updateCommand);

        unset($usedLinksData['disabled']);
        // The base lock file is the local lock when the linked packages did not change,
        // otherwise it's the default lock.
        $lockFile = (LocalLock::getLinkedPackages($localLockFile) === $usedLinksData)
            ? $localLockFile
            : Factory::getLockFile($composerFile);

        if (!file_exists($lockFile)) {
            $packages = [];
        }

        $flags = isset($updateOptions['--with-all-dependencies'])
            ? '--with-all-dependencies'
            : (isset($updateOptions['--with-dependencies']) ? '--with-dependencies' : '');
        $packagesList = implode(' ', $packages);
        $io->writeError("<info>Running composer update {$packagesList} {$flags}</info>");

        $composer->getPluginManager()->deactivateInstalledPlugins();
        $this->resetComposer();

        $allInputs = ['command' => 'update', 'packages' => $packages] + $updateOptions;
        $updateInput = new ArrayInput($allInputs);
        $updateInput->setInteractive($input->isInteractive());

        return $this->runUpdate(
            $updateCommand,
            $failureMessage,
            $composerFile,
            $composerBackup,
            $localLockFile,
            $updateInput,
            $output
        );
    }

    /**
     * @param string $composerFile
     * @param array<string, string> $require
     * @return void
     */
    private function addOrRemoveLinksConfig(string $composerFile, array $require): void
    {
        $json = new JsonFile($composerFile);
        /** @var array{config?: array{linked-packages?: array<string, mixed>}} $composerJson */
        $composerJson = $json->read();
        $settings = $composerJson['config']['linked-packages'] ?? [];
        $settings['require'] = $require;
        if ($require === []) {
            unset($settings['require']);
        }

        $source = new JsonConfigSource($json);
        if ($settings !== []) {
            $source->addConfigSetting('linked-packages', $settings);

            return;
        }

        $source->removeConfigSetting('linked-packages');
        if (($json->read()['config'] ?? null) === []) {
            $source->removeProperty('config');
        }
    }

    /**
     * @param bool $isDisabled
     * @return int
     */
    private function noUpdate(bool $isDisabled): int
    {
        if ($isDisabled) {
            $this->getIO()->writeError(
                '<comment>The linked packages are disabled, '
                . 'run composer use-links --enable to use them.</comment>'
            );
        }

        return 0;
    }

    /**
     * @return int
     */
    private function notUsingLinks(): int
    {
        $this->getIO()->writeError(
            '<warning>The project does not use linked packages, '
            . 'so --no-update is assumed, run composer use-links to use them.</warning>'
        );

        return 0;
    }

    /**
     * @param InputInterface $input
     * @param bool $isDisabled
     * @param string $localLockFile
     * @return bool
     */
    private function maybeNoInstall(
        InputInterface $input,
        bool $isDisabled,
        string $localLockFile
    ): bool {

        $io = $this->getIO();
        if (!$isDisabled) {
            return false;
        }

        if (!$input->getOption('no-install')) {
            $localLockFilename = basename($localLockFile);
            $io->writeError(
                '<warning>The linked packages are disabled, so --no-install is assumed '
                . "and only {$localLockFilename} is updated, "
                . 'run composer use-links --enable to use them.</warning>'
            );

            return true;
        }

        $io->writeError(
            '<comment>The linked packages are disabled, '
            . 'run composer use-links --enable to use them.</comment>'
        );

        return false;
    }

    /**
     * @param InputInterface $input
     * @param array<string, scalar> $options
     * @param Command $updateCmd
     * @return array<string, scalar>
     */
    private function mergeOptions(InputInterface $input, array $options, Command $updateCmd): array
    {
        foreach ($this->getDefinition()->getOptions() as $option) {
            $optionName = $option->getName();
            $targetName = self::OPTIONS_NAME_MAP[$optionName] ?? $optionName;
            $value = $input->getOption($optionName);
            $default = $option->getDefault();
            if (
                ($value !== $default)
                && !isset($options["--{$targetName}"])
                && (
                    $updateCmd->getNativeDefinition()->hasOption($targetName)
                    || $this->getApplication()->getDefinition()->hasOption($targetName)
                )
            ) {
                $options["--{$targetName}"] = $value;
            }
        }

        return $options;
    }

    /**
     * @param Command $updateCommand
     * @param string $failureMessage
     * @param string $composerFile
     * @param string $composerBackup
     * @param string $localLockFile
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    private function runUpdate(
        Command $updateCommand,
        string $failureMessage,
        string $composerFile,
        string $composerBackup,
        string $localLockFile,
        InputInterface $input,
        OutputInterface $output
    ): int {

        $localLockBackup = file_exists($localLockFile)
            ? (string) file_get_contents($localLockFile)
            : null;

        try {
            $status = UsedLinks::executeIgnoringDisabled(
                static function () use ($updateCommand, $input, $output): int {
                    return $updateCommand->run($input, $output);
                }
            );
        } catch (\Throwable $exception) {
            $this->revert(
                $failureMessage,
                $composerFile,
                $composerBackup,
                $localLockFile,
                $localLockBackup
            );

            throw $exception;
        }

        $acceptedCodes = defined(Installer::class . '::ERROR_AUDIT_FAILED')
            ? [0, Installer::ERROR_AUDIT_FAILED]
            : [0];

        if (!in_array($status, $acceptedCodes, true)) {
            $this->revert(
                $failureMessage,
                $composerFile,
                $composerBackup,
                $localLockFile,
                $localLockBackup
            );
        }

        return $status;
    }

    /**
     * @param string $failure
     * @param string $composerFile
     * @param string $composerBackup
     * @param string $localLockFile
     * @param string|null $localLockBackup
     * @return void
     */
    private function revert(
        string $failure,
        string $composerFile,
        string $composerBackup,
        string $localLockFile,
        ?string $localLockBackup
    ): void {

        $message = "\n<error>{$failure}, reverting {$composerFile}";
        $message .= ($localLockBackup === null) ? " to its " : " and {$localLockFile} to their ";
        $message .= 'original content.</error>';

        $this->getIO()->writeError($message);
        file_put_contents($composerFile, $composerBackup);

        if ($localLockBackup !== null) {
            file_put_contents($localLockFile, $localLockBackup);
        } elseif (file_exists($localLockFile)) {
            unlink($localLockFile);
        }
    }
}
