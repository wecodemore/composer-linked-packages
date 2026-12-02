<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Tests;

use Composer\Factory;
use Composer\Util\Platform;
use WeCodeMore\LinkedPackages\LocalLock;
use WeCodeMore\LinkedPackages\LocalLockFile;

class LocalLockTest extends TestCase
{
    /**
     * @return void
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        Platform::clearEnv('COMPOSER');
    }

    /**
     * @test
     */
    public function testGetFile(): void
    {
        $composerFile = Factory::getComposerFile();
        self::assertSame('./composer.local.lock', LocalLock::getFile($composerFile));
        self::assertSame('dir/foo.local.lock', LocalLock::getFile('dir/foo.json'));

        Platform::putEnv('COMPOSER', 'dir/foo.json');
        $composerFile = Factory::getComposerFile();
        self::assertSame('dir/foo.local.lock', LocalLock::getFile($composerFile));
    }

    /**
     * @test
     */
    public function testLocalLockFileReadsSourceUntilWritten(): void
    {
        $dir = $this->createTempDir();
        $lockPath = "{$dir}/composer.lock";
        $localLockPath = "{$dir}/composer.lock.lock";

        file_put_contents($lockPath, '{"packages": []}');
        $links = ['path' => '/home/linked', 'only' => ['acme/*']];
        $file = new LocalLockFile($localLockPath, $links, $lockPath);

        self::assertTrue($file->exists());
        self::assertSame(['packages' => [], 'linked-packages' => $links], $file->read());
        self::assertNull(LocalLock::getLinkedPackages($localLockPath));

        $data = ['packages' => [['name' => 'acme/foo']], 'stability-flags' => new \stdClass()];
        $file->write($data);

        self::assertSame($links, LocalLock::getLinkedPackages($localLockPath));
        $params = [
            'packages' => [
                ['name' => 'acme/foo'],
            ],
            'stability-flags' => [],
            'linked-packages' => $links,
        ];
        $localLockContents = (string) file_get_contents($localLockPath);
        self::assertSame($params, $file->read());
        self::assertStringContainsString('"stability-flags": {}', $localLockContents);
        self::assertSame('{"packages": []}', file_get_contents($lockPath));
    }
}
