<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Tests;

use Composer\Json\JsonFile;
use Composer\Util\Filesystem;
use WeCodeMore\LinkedPackages\LinkedPackages;

class PluginTest extends TestCase
{
    /**
     * @test
     */
    public function testUpdateAndInstallUseLinkedPackages(): void
    {
        $dir = $this->initTempProject([
            'repositories' => [
                ['type' => 'package', 'package' => [['name' => 'acme/foo', 'version' => '1.0.0']]],
            ],
            'require-dev' => [
                'acme/foo' => '1.0.0',
            ],
            'config' => [
                'bump-after-update' => true,
                'linked-packages' => ['require' => ['acme/foo' => '^1.0'], 'symlink' => false],
            ],
        ]);
        $composerPath = "{$dir}/composer.json";
        $lockPath = "{$dir}/composer.lock";

        $this->getApplicationTester()->run(['command' => 'update', '--no-install' => true]);

        $composerJsonContents = file_get_contents($composerPath);
        $lockContents = file_get_contents($lockPath);
        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        $this->getApplicationTester()->run(['command' => 'use-links']);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--no-install' => true]);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('composer.local.lock', $message);
        self::assertStringContainsString('Upgrading acme/foo (1.0.0 => 1.x-dev', $message);
        self::assertSame($composerJsonContents, file_get_contents($composerPath));
        self::assertSame($lockContents, file_get_contents($lockPath));

        $localLock = (new JsonFile("{$dir}/composer.local.lock"))->read();
        self::assertSame('acme/foo', $localLock['packages'][0]['name']);
        self::assertSame('1.x-dev', $localLock['packages'][0]['version']);
        self::assertSame('path', $localLock['packages'][0]['dist']['type']);
        self::assertFalse($localLock['packages'][0]['transport-options']['symlink']);
        self::assertSame([], $localLock['packages-dev']);
        self::assertSame(
            ['path' => realpath("{$dir}/composer-home")],
            $localLock['linked-packages']
        );

        // install uses the local lock only while the project uses linked packages
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'install', '--dry-run' => true]);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('composer.local.lock', $message);
        self::assertMatchesRegularExpression('#install.+?acme/foo#i', $message);

        // changing the linked requirements flags only the local lock as not up to date
        $composerJson = new JsonFile($composerPath);
        $composerData = array_replace_recursive(
            $composerJson->read(),
            ['config' => ['linked-packages' => ['require' => ['acme/foo' => '>=1.0']]]]
        );
        $composerJson->write($composerData);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'install', '--dry-run' => true]);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertMatchesRegularExpression('#not.+?up to date#i', $message);

        unlink("{$dir}/.linked-packages.json");

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'install', '--dry-run' => true]);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringNotContainsString('composer.local.lock', $message);
        self::assertStringNotContainsString('The lock file is not up to date', $message);
        self::assertMatchesRegularExpression('#install.+?acme/foo#i', $message);
    }

    /**
     * @test
     */
    public function testUpdateFollowsTheLocalLockUntilTheUsedLinksChange(): void
    {
        $dir = $this->initTempProject([
            'repositories' => [
                [
                    'type' => 'package',
                    'package' => [
                        ['name' => 'acme/foo', 'version' => '1.0.0'],
                        ['name' => 'other/bar', 'version' => '1.0.0'],
                    ],
                ],
            ],
            'require' => [
                'acme/foo' => '^1.0',
                'other/bar' => '^1.0',
            ],
        ]);
        $lockPath = "{$dir}/composer.lock";
        $localLockPath = "{$dir}/composer.local.lock";

        $linkedDir = "{$dir}/linked";
        $this->linkPackage($dir, 'acme/foo', '1.0.x-dev', $linkedDir);
        $this->linkPackage($dir, 'other/bar', '1.x-dev', $linkedDir);
        $params = [
            'command' => 'use-links',
            'packages' => ['acme/*'],
            '--linked-repo-path' => $linkedDir,
        ];
        $this->getApplicationTester()->run($params);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--no-install' => true]);

        $appTester->assertCommandIsSuccessful();
        $jsonFile = new JsonFile($localLockPath);
        $localLock = $jsonFile->read();
        self::assertSame(
            ['acme/foo' => '1.0.x-dev', 'other/bar' => '1.0.0'],
            array_column($localLock['packages'], 'version', 'name')
        );
        self::assertSame(
            ['path' => realpath($linkedDir), 'only' => ['acme/*']],
            $localLock['linked-packages']
        );
        self::assertFileDoesNotExist($lockPath);

        // a partial update keeps the other packages of the local lock
        $linked = new LinkedPackages($linkedDir);
        $linked->link('acme/foo', "{$dir}/packages/acme/foo", '1.x-dev');
        $appTester = $this->getApplicationTester();
        $params = ['command' => 'update', 'packages' => ['acme/foo'], '--no-install' => true];
        $appTester->run($params);
        $appTester->assertCommandIsSuccessful();
        $jsonFile = new JsonFile($localLockPath);
        $localLock = $jsonFile->read();
        self::assertSame(
            ['acme/foo' => '1.x-dev', 'other/bar' => '1.0.0'],
            array_column($localLock['packages'], 'version', 'name')
        );

        // changing links local lock starts from composer.lock
        // and a failed update keeps the local lock
        $localLockContents = file_get_contents($localLockPath);
        $params = ['command' => 'use-links', '--linked-repo-path' => $linkedDir];
        $this->getApplicationTester()->run($params);
        $linked = new LinkedPackages($linkedDir);
        $linked->link('other/bar', "{$dir}/packages/other/bar", '2.x-dev');
        $appTester = $this->getApplicationTester();
        self::assertSame(2, $appTester->run(['command' => 'update', '--no-install' => true]));
        self::assertSame($localLockContents, file_get_contents($localLockPath));
    }

    /**
     * @test
     */
    public function testUpdateAndInstallIgnoreLinkedPackagesWhenDisabled(): void
    {
        $dir = $this->initTempProject([
            'repositories' => [
                ['type' => 'package', 'package' => [['name' => 'acme/foo', 'version' => '1.0.0']]],
            ],
            'require' => [
                'acme/foo' => '^1.0',
            ],
        ]);
        $composerPath = "{$dir}/composer.json";
        $lockPath = "{$dir}/composer.lock";
        $localLockPath = "{$dir}/composer.local.lock";
        $linksPath = "{$dir}/.linked-packages.json";

        $this->getApplicationTester()->run(['command' => 'update', '--no-install' => true]);
        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        $this->getApplicationTester()->run(['command' => 'use-links']);
        $this->getApplicationTester()->run(['command' => 'update', '--no-install' => true]);

        $composerJsonContents = file_get_contents($composerPath);
        $usedLinksContents = file_get_contents($linksPath);
        $localLockContents = file_get_contents($localLockPath);

        mkdir("{$dir}/vendor");
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'use-links', '--disable' => true]);

        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('disabled', $message);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'install', '--dry-run' => true]);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringNotContainsString('composer.local.lock', $message);
        self::assertMatchesRegularExpression('#install.+?acme/foo#i', $message);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--no-install' => true]);

        $appTester->assertCommandIsSuccessful();
        self::assertSame($localLockContents, file_get_contents($localLockPath));
        $jsonFile = new JsonFile($lockPath);
        self::assertSame('1.0.0', $jsonFile->read()['packages'][0]['version']);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'use-links', '--enable' => true]);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('enabled', $message);
        self::assertStringContainsString('composer.local.lock', $message);
        self::assertSame($usedLinksContents, file_get_contents($linksPath));
        self::assertSame($composerJsonContents, file_get_contents($composerPath));

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'install', '--dry-run' => true]);

        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('composer.local.lock', $message);
        self::assertMatchesRegularExpression('#install.+?acme/foo#i', $message);
    }

    /**
     * @test
     */
    public function testUpdateIgnoresMissingLinkedPackagesNotRequired(): void
    {
        $dir = $this->initTempProject([
            'repositories' => [
                [
                    'type' => 'package',
                    'package' => [
                        [
                            'name' => 'acme/foo',
                            'version' => '1.0.0',
                        ],
                    ],
                ],
            ],
            'require' => [
                'acme/foo' => '^1.0',
            ],
        ]);

        // linked first, so that its repository is asked for acme/foo before the one of acme/foo
        $this->linkPackage($dir, 'acme/gone', '1.x-dev');
        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        (new Filesystem())->removeDirectory("{$dir}/packages/acme/gone");
        $this->getApplicationTester()->run(['command' => 'use-links']);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--no-install' => true]);
        $appTester->assertCommandIsSuccessful();
        $localLock = (new JsonFile("{$dir}/composer.local.lock"))->read();
        self::assertSame(
            ['acme/foo' => '1.x-dev'],
            array_column($localLock['packages'], 'version', 'name')
        );

        $composerJson = new JsonFile("{$dir}/composer.json");
        $composerData = array_replace_recursive(
            $composerJson->read(),
            ['require' => ['acme/gone' => '*']]
        );
        $composerJson->write($composerData);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('#acme/gone.+?not.+?exist#i');
        $this->getApplicationTester()->run(['command' => 'update', '--no-install' => true]);
    }

    /**
     * @test
     */
    public function testUpdateFailsIfLinkedRequirementIsNotLinked(): void
    {
        $dir = $this->initTempProject([
            'config' => [
                'linked-packages' => [
                    'require' => ['acme/bar' => '^1.0'],
                ],
            ],
        ]);
        $this->linkPackage($dir, 'acme/foo', '1.x-dev');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'use-links']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('#acme/bar.+?not.+?linked#i');

        $appTester->run(['command' => 'update', '--no-install' => true]);
    }
}
