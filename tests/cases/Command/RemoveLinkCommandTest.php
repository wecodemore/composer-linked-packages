<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Tests\Command;

use Composer\Json\JsonFile;
use WeCodeMore\LinkedPackages\Tests\TestCase;

class RemoveLinkCommandTest extends TestCase
{
    /**
     * @test
     */
    public function testRemoveLink(): void
    {
        $dir = $this->initTempProject([
            'repositories' => [
                ['type' => 'package', 'package' => [['name' => 'acme/foo', 'version' => '1.0.0']]],
            ],
            'require' => [
                'acme/foo' => '^1.0',
            ],
            'config' => [
                'linked-packages' => ['require' => ['acme/foo' => '*', 'acme/bar' => '*']],
            ],
        ]);

        $composerPath = "{$dir}/composer.json";

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'update', '--no-install' => true]);
        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        $this->linkPackage($dir, 'acme/bar', '1.x-dev');
        $appTester->run(['command' => 'use-links']);
        $appTester->run(['command' => 'update', '--no-install' => true]);

        $lock = $this->getLocalLockVersions($dir);
        self::assertSame(['acme/bar' => '1.x-dev', 'acme/foo' => '1.x-dev'], $lock);

        $appTester = $this->getApplicationTester();
        $params = ['command' => 'remove-link', 'packages' => ['acme/b*'], '--no-install' => true];
        $appTester->run($params);

        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('acme/bar', $message);
        self::assertStringContainsString('composer update', $message);
        $jsonFile = new JsonFile($composerPath);
        self::assertSame(
            ['require' => ['acme/foo' => '*']],
            $jsonFile->read()['config']['linked-packages']
        );
        self::assertSame(['acme/foo' => '1.x-dev'], $this->getLocalLockVersions($dir));

        $composerJsonContents = file_get_contents($composerPath);
        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'remove-link', 'packages' => ['acme/baz']]);

        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('acme/baz', $message);
        self::assertMatchesRegularExpression('/not.+?listed/', $message);
        self::assertMatchesRegularExpression('/not.+?removed/', $message);
        self::assertSame($composerJsonContents, file_get_contents($composerPath));

        $appTester = $this->getApplicationTester();
        $params = ['command' => 'remove-link', 'packages' => ['ACME/FOO'], '--no-update' => true];
        $appTester->run($params);

        $appTester->assertCommandIsSuccessful();
        $jsonFile = new JsonFile($composerPath);
        self::assertArrayNotHasKey('config', $jsonFile->read());
    }

    /**
     * @return array<string, string>
     */
    private function getLocalLockVersions(string $dir): array
    {
        $localLock = new JsonFile("{$dir}/composer.local.lock");
        $packages = $localLock->read()['packages'] ?? [];

        return array_column($packages, 'version', 'name');
    }
}
