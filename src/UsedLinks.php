<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages;

use Composer\Json\JsonFile;

final class UsedLinks
{
    public const FILENAME = '.linked-packages.json';

    private static bool $ignoreDisabled = false;

    /**
     * @param string $composerFile
     * @return string
     */
    public static function getFile(string $composerFile): string
    {
        return dirname($composerFile) . '/' . self::FILENAME;
    }

    /**
     * @return array{path: string, only?: list<string>, disabled?: true}|null
     */
    public static function read(string $file): ?array
    {
        if (!file_exists($file)) {
            return null;
        }

        $data = (new JsonFile($file))->read();
        if (!isset($data['path']) || !is_string($data['path'])) {
            throw new \UnexpectedValueException(
                "{$file} does not contain the path of the linked packages, "
                . 'run composer use-links to write it again.'
            );
        }

        return $data;
    }

    /**
     * @param array{path: string, only?: list<string>, disabled?: true} $usedLinks
     */
    public static function write(string $file, array $usedLinks): void
    {
        (new JsonFile($file))->write($usedLinks);
    }

    /**
     * @param array{path: string, only?: list<string>, disabled?: true} $usedLinks
     */
    public static function isDisabled(array $usedLinks): bool
    {
        return ($usedLinks['disabled'] ?? false) && !self::$ignoreDisabled;
    }

    /**
     * @param callable(): int $callback
     */
    public static function executeIgnoringDisabled(callable $callback): int
    {
        self::$ignoreDisabled = true;
        try {
            return $callback();
        } finally {
            self::$ignoreDisabled = false;
        }
    }
}
