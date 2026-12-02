<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages;

use Composer\IO\IOInterface;
use Composer\Json\JsonFile;

final class LocalLockFile extends JsonFile
{
    /** @var array{path: string, only?: list<string>} */
    private array $linkedPackages;

    private ?JsonFile $source;

    /**
     * @param string $path
     * @param array{path: string, only?: list<string>} $linkedPackages
     * @param string|null $sourcePath
     * @param IOInterface|null $io
     */
    public function __construct(
        string $path,
        array $linkedPackages,
        ?string $sourcePath = null,
        ?IOInterface $io = null
    ) {

        parent::__construct($path, null, $io);
        $this->linkedPackages = $linkedPackages;
        $this->source = ($sourcePath !== null) ? new JsonFile($sourcePath, null, $io) : null;
    }

    /**
     * @return bool
     */
    public function exists(): bool
    {
        return ($this->source !== null) ? $this->source->exists() : parent::exists();
    }

    /**
     * @return mixed
     */
    public function read()
    {
        if ($this->source === null) {
            return parent::read();
        }

        $data = $this->source->read();
        // makes the data differ, to ensure the local lock file is written when nothing else changes
        $data[LocalLock::KEY] = $this->linkedPackages;

        return $data;
    }

    /**
     * @param array<mixed> $hash
     * @param int $options
     * @return void
     */
    public function write(
        array $hash,
        int $options = \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE
    ): void {

        $hash[LocalLock::KEY] = $this->linkedPackages;
        parent::write($hash, $options);
        $this->source = null;
    }
}
