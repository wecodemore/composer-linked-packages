<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages;

use Composer\Composer;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\Factory;
use Composer\IO\IOInterface;
use Composer\Package\BasePackage;
use Composer\Package\Link;
use Composer\Package\Loader\ArrayLoader;
use Composer\Plugin\Capability\CommandProvider as CommandProviderCapability;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginEvents;
use Composer\Plugin\PluginInterface;
use Composer\Plugin\PreCommandRunEvent;

final class Plugin implements PluginInterface, Capable, EventSubscriberInterface
{
    private Composer $composer;

    private IOInterface $io;

    /**
     * @param Composer $composer
     * @param IOInterface $io
     * @return void
     */
    public function activate(Composer $composer, IOInterface $io): void
    {
        $this->composer = $composer;
        $this->io = $io;
    }

    /**
     * @param Composer $composer
     * @param IOInterface $io
     * @return void
     */
    public function deactivate(Composer $composer, IOInterface $io): void
    {
    }

    /**
     * @param Composer $composer
     * @param IOInterface $io
     * @return void
     */
    public function uninstall(Composer $composer, IOInterface $io): void
    {
    }

    /**
     * @return array<string, string>
     */
    public function getCapabilities(): array
    {
        return [CommandProviderCapability::class => CommandProvider::class];
    }

    /**
     * @return array<string, string>
     *
     * @see plugin::onPreCommandRun()
     */
    public static function getSubscribedEvents(): array
    {
        return [PluginEvents::PRE_COMMAND_RUN => 'onPreCommandRun'];
    }

    /**
     * @param PreCommandRunEvent $event
     * @return void
     */
    public function onPreCommandRun(PreCommandRunEvent $event): void
    {
        $command = $event->getCommand();
        if (!in_array($command, ['install', 'update'], true)) {
            return;
        }

        $composerFile = Factory::getComposerFile();
        $usedLinks = UsedLinks::read(UsedLinks::getFile($composerFile));
        if (($usedLinks === null) || UsedLinks::isDisabled($usedLinks)) {
            return;
        }
        unset($usedLinks['disabled']);

        $localLockFile = LocalLock::getFile($composerFile);
        $sourceLockFile = null;
        $usingLock = $this->composer->getConfig()->get('lock');

        if ($command === 'update') {
            $this->setUpLinkedPackages($usedLinks);

            // bumping would write the linked versions to composer.json
            $this->composer->getConfig()->merge(['config' => ['bump-after-update' => false]]);
            $input = $event->getInput();
            if ($input->hasOption('bump-after-update')) {
                $input->setOption('bump-after-update', false);
            }

            if (LocalLock::getLinkedPackages($localLockFile) !== $usedLinks) {
                $sourceLockFile = Factory::getLockFile($composerFile);
            }

            if ($usingLock) {
                $this->setLocker($localLockFile, $composerFile, $usedLinks, $sourceLockFile);

                return;
            }
        }

        if (!file_exists($localLockFile)) {
            return;
        }

        $this->addLinkedRequires();
        if ($usingLock) {
            $this->setLocker($localLockFile, $composerFile, $usedLinks, $sourceLockFile);
        }
    }

    /**
     * @param string $localLockFile
     * @param string $composerFile
     * @param array{path: string, only?: list<string>} $linkedPackages
     * @param string|null $sourceLockFile
     * @return void
     */
    private function setLocker(
        string $localLockFile,
        string $composerFile,
        array $linkedPackages,
        ?string $sourceLockFile
    ): void {

        $localLockFilename = basename($localLockFile);
        $lockFile = Factory::getLockFile($composerFile);
        $locker = LocalLock::createLocker(
            $this->io,
            $this->composer,
            $composerFile,
            $linkedPackages,
            $sourceLockFile
        );

        $this->composer->setLocker($locker);
        $this->io->writeError("<info>Using {$localLockFilename} instead of {$lockFile} </info>");
    }

    /**
     * @param array{path: string, only?: list<string>} $usedLinks
     */
    private function setUpLinkedPackages(array $usedLinks): void
    {
        $only = $usedLinks['only'] ?? null;
        $linked = new LinkedPackages($usedLinks['path'], $this->io);
        $linkedFile = $linked->getFile();
        $links = array_change_key_case($linked->getLinks($only), CASE_LOWER);
        $hasLinks = count($links) !== 0;
        if (!$hasLinks) {
            $linkedFile .= ($only !== null) ? sprintf(' matching %s', implode(', ', $only)) : '';
            throw new \RuntimeException(
                sprintf(
                    'No linked packages found in %s, '
                    . "run 'composer use-links' again or delete %s to stop using them.",
                    $linkedFile,
                    UsedLinks::FILENAME
                )
            );
        }

        foreach ($this->addLinkedRequires() as $name) {
            if (!isset($links[$name])) {
                throw new \RuntimeException(
                    "Package \"{$name}\" is listed in 'config.linked-packages.require' "
                    . "but is not one of the linked packages from {$linkedFile}."
                );
            }
        }

        $rootPackage = $this->composer->getPackage();

        $stabilityFlags = $rootPackage->getStabilityFlags();
        foreach (array_keys($links) as $link) {
            $stabilityFlags[$link] = BasePackage::STABILITY_DEV;
        }
        $rootPackage->setStabilityFlags($stabilityFlags);

        $settings = $this->composer->getConfig()->get('linked-packages');
        $repositoryManager = $this->composer->getRepositoryManager();
        $symlink = $settings['symlink'] ?? null;
        if (!is_bool($symlink) && !is_array($symlink)) {
            $symlink = null;
        }
        $repositories = $linked->createRepositories($repositoryManager, $only, $symlink);
        foreach (array_reverse($repositories) as $repository) {
            $repositoryManager->prependRepository($repository);
        }
    }

    /**
     * @return list<string>
     */
    private function addLinkedRequires(): array
    {
        $rootPackage = $this->composer->getPackage();
        $settings = $this->composer->getConfig()->get('linked-packages');
        $requireLinked = (new ArrayLoader())->parseLinks(
            $rootPackage->getName(),
            $rootPackage->getPrettyVersion(),
            Link::TYPE_REQUIRE,
            $settings['require'] ?? []
        );

        $requires = $rootPackage->getRequires();
        $devRequires = $rootPackage->getDevRequires();

        $rootPackage->setRequires(array_merge($requires, $requireLinked));
        $rootPackage->setDevRequires(array_diff_key($devRequires, $requireLinked));

        return array_keys($requireLinked);
    }
}
