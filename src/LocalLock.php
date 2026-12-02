<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages;

use Composer\Composer;
use Composer\Factory;
use Composer\IO\IOInterface;
use Composer\Json\JsonFile;
use Composer\Package\Locker;

final class LocalLock
{
    public const KEY = 'linked-packages';

    public static function getFile(string $composerFile): string
    {
        return substr(Factory::getLockFile($composerFile), 0, -4) . 'local.lock';
    }

    /**
     * @param IOInterface $io
     * @param Composer $composer
     * @param string $composerFile
     * @param array{path: string, only?: list<string>} $linkedPackages
     * @param string|null $sourceLockFile
     * @return Locker
     */
    public static function createLocker(
        IOInterface $io,
        Composer $composer,
        string $composerFile,
        array $linkedPackages,
        ?string $sourceLockFile = null
    ): Locker {

        $contents = file_get_contents($composerFile);
        if ($contents === false) {
            throw new \RuntimeException(
                "Unable to read {$composerFile} contents to load the local lock file."
            );
        }

        $settings = $composer->getConfig()->get('linked-packages');
        if (isset($settings['require'])) {
            // config is not part of the content-hash, adding the linked requirements to extra makes
            // changing them flag the local lock file as not up to date
            /** @var array<string, mixed> $composerJson */
            $composerJson = JsonFile::parseJson($contents, $composerFile);
            $composerJson['extra']['linked-packages-require'] = $settings['require'];
            $contents = JsonFile::encode($composerJson);
        }

        $filePath = self::getFile($composerFile);
        $lockFile = new LocalLockFile($filePath, $linkedPackages, $sourceLockFile, $io);
        $locker = new Locker(
            $io,
            $lockFile,
            $composer->getInstallationManager(),
            $contents,
            $composer->getLoop()->getProcessExecutor()
        );
        // @phpstan-ignore-next-line
        if (method_exists($locker, 'setRepositoryManager')) {
            $locker->setRepositoryManager($composer->getRepositoryManager());
        }

        return $locker;
    }

    /**
     * @return array{path: string, only?: list<string>}|null
     */
    public static function getLinkedPackages(string $file): ?array
    {
        if (!file_exists($file)) {
            return null;
        }

        $data = (new JsonFile($file))->read();

        return isset($data[self::KEY]['path']) ? $data[self::KEY] : null;
    }
}
