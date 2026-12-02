<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages;

use Composer\Config;
use Composer\IO\IOInterface;
use Composer\Json\JsonFile;
use Composer\Package\BasePackage;
use Composer\Package\Version\VersionParser;
use Composer\Pcre\Preg;
use Composer\Repository\RepositoryInterface;
use Composer\Repository\RepositoryManager;

final class LinkedPackages
{
    public const FILENAME = 'linked-packages.json';

    private JsonFile $file;

    /**
     * @param Config $config
     * @return string
     */
    public static function getDefaultDir(Config $config): string
    {
        return $config->get('home');
    }

    /**
     * @param string $linkedPackagesDir
     * @param IOInterface|null $io
     */
    public function __construct(string $linkedPackagesDir, ?IOInterface $io = null)
    {
        $linkedPackagesFile = rtrim($linkedPackagesDir, '/\\') . '/' . self::FILENAME;
        $this->file = new JsonFile($linkedPackagesFile, null, $io);
    }

    /**
     * @return string
     */
    public function getFile(): string
    {
        return $this->file->getPath();
    }

    /**
     * @param string $name
     * @param string $path
     * @param string|null $version
     * @return void
     */
    public function link(string $name, string $path, ?string $version = null): void
    {
        $url = realpath($path);
        if (($url === false) || !is_dir($url)) {
            throw new \InvalidArgumentException("The directory \"{$path}\" does not exist.");
        }

        $link = ['url' => $url];
        if ($version !== null) {
            // we use not-normalized version, but call normalize to validate version
            (new VersionParser())->normalize($version);
            $link['version'] = $version;
        }

        $this->write($name, $link);
    }

    /**
     * @param string $name
     * @return bool
     */
    public function unlink(string $name): bool
    {
        if (!isset($this->getLinks()[$name])) {
            return false;
        }

        $this->write($name, null);

        return true;
    }

    /**
     * @param list<string>|null $only package name patterns, null for all
     * @return array<string, array{url: string, version?: string}>
     */
    public function getLinks(?array $only = null): array
    {
        if (!$this->file->exists()) {
            return [];
        }

        /** @var array{packages?: array<string, array{url: string, version?: string}>} $data */
        $data = $this->file->read();
        $links = $data['packages'] ?? [];
        if ($only === null) {
            return $links;
        }

        $pattern = BasePackage::packageNamesToRegexp($only);
        return array_filter(
            $links,
            static function (string $name) use ($pattern): bool {
                return Preg::isMatch($pattern, $name);
            },
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * @return array<string, array{url: string, version?: string}>
     */
    public function getMissingLinks(): array
    {
        return array_filter(
            $this->getLinks(),
            static function (array $link): bool {
                return !is_dir($link['url']);
            }
        );
    }

    /**
     * @param RepositoryManager $repoManager
     * @param list<string>|null $only package name patterns, null for all
     * @param mixed $symlinkConfig the config.linked-packages.symlink setting
     * @return list<RepositoryInterface>
     */
    public function createRepositories(
        RepositoryManager $repoManager,
        ?array $only,
        $symlinkConfig = null
    ): array {

        $repositories = [];
        foreach ($this->getLinks($only) as $name => $link) {
            $options = [];
            $symlink = self::getSymlink($symlinkConfig, $name);
            if ($symlink !== null) {
                $options['symlink'] = $symlink;
            }
            if (isset($link['version'])) {
                $options['versions'] = [$name => $link['version']];
            }

            $repoManager->setRepositoryClass(
                LinkedPathRepository::TYPE,
                LinkedPathRepository::class
            );
            $repositories[] = $repoManager->createRepository(
                LinkedPathRepository::TYPE,
                ['url' => $link['url'], 'package' => $name, 'options' => $options]
            );
        }

        return $repositories;
    }

    /**
     * @param mixed $symlinkConfig
     * @param string $name
     * @return bool|null
     */
    private static function getSymlink($symlinkConfig, string $name): ?bool
    {
        if (!is_array($symlinkConfig)) {
            return ($symlinkConfig !== null) ? (bool) $symlinkConfig : null;
        }

        $symlinkConfig = array_change_key_case($symlinkConfig, CASE_LOWER);
        if (isset($symlinkConfig[strtolower($name)])) {
            return (bool) $symlinkConfig[strtolower($name)];
        }

        foreach ($symlinkConfig as $pattern => $symlink) {
            if (Preg::isMatch(BasePackage::packageNameToRegexp((string) $pattern), $name)) {
                return (bool) $symlink;
            }
        }

        return null;
    }

    /**
     * @param string $name
     * @param array{url: string, version?: string}|null $link `null` removes the link
     * @return void
     */
    private function write(string $name, ?array $link): void
    {
        $data = $this->file->exists() ? $this->file->read() : [];

        if ($link === null) {
            unset($data['packages'][$name]);
            $this->file->write($data);

            return;
        }

        $data['packages'][$name] = $link;
        $this->file->write($data);
    }
}
