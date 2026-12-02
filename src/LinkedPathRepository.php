<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages;

use Composer\Repository\PathRepository;

final class LinkedPathRepository extends PathRepository
{
    public const TYPE = 'linked-path';

    /**
     * @param array<string, \Composer\Semver\Constraint\ConstraintInterface|null> $packageNameMap
     * @param array<'alpha'|'beta'|'dev'|'RC'|'stable', 0|5|10|15|20> $acceptableStabilities
     * @param array<string, 0|5|10|15|20> $stabilityFlags
     * @param array<string, array<string, \Composer\Package\PackageInterface>> $alreadyLoaded
     * @return array{namesFound: array<string>, packages: array<\Composer\Package\BasePackage>}
     */
    public function loadPackages(
        array $packageNameMap,
        array $acceptableStabilities,
        array $stabilityFlags,
        array $alreadyLoaded = []
    ) {

        if ($this->isMissing() && !isset($packageNameMap[$this->getPackageName()])) {
            return ['namesFound' => [], 'packages' => []];
        }

        return parent::loadPackages(
            $packageNameMap,
            $acceptableStabilities,
            $stabilityFlags,
            $alreadyLoaded
        );
    }

    /**
     * @param string $name
     * @param string $constraint
     * @return \Composer\Package\PackageInterface|mixed|null
     */
    public function findPackage(string $name, $constraint)
    {
        if ($this->isMissing() && (strtolower($name) !== $this->getPackageName())) {
            return null;
        }

        return parent::findPackage($name, $constraint);
    }

    /**
     * @param string $name
     * @param mixed $constraint
     * @return array<\Composer\Package\BasePackage>
     */
    public function findPackages(string $name, $constraint = null)
    {
        if ($this->isMissing() && (strtolower($name) !== $this->getPackageName())) {
            return [];
        }

        return parent::findPackages($name, $constraint);
    }

    /**
     * @param string $packageName
     * @return array<string, array{name:string, description:string|null, type:string}>
     */
    public function getProviders(string $packageName)
    {
        return $this->isMissing() ? [] : parent::getProviders($packageName);
    }

    /**
     * @return void
     */
    protected function initialize(): void
    {
        if ($this->isMissing()) {
            $name = $this->getPackageName();
            $url = $this->getRepoConfig()['url'];
            throw new \RuntimeException(
                "The directory of the linked package {$name} does not exist: {$url}. "
                . 'Link it again, or remove the links of missing directories '
                . "with 'composer use-links --purge-links'."
            );
        }

        parent::initialize();
    }

    /**
     * @return bool
     */
    private function isMissing(): bool
    {
        return !is_dir($this->getRepoConfig()['url']);
    }

    /**
     * @return string
     */
    private function getPackageName(): string
    {
        return strtolower($this->getRepoConfig()['package'] ?? '');
    }
}
