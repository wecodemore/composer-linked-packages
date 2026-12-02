<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Tests\Command;

use Composer\Json\JsonFile;
use WeCodeMore\LinkedPackages\Tests\TestCase;

class RequireLinkCommandTest extends TestCase
{
    /**
     * @test
     */
    public function testRequireLink(): void
    {
        $dir = $this->initLinkedProject();
        $composerPath = "{$dir}/composer.json";
        $lockPath = "{$dir}/composer.lock";
        $localLockPath = "{$dir}/composer.local.lock";
        $composerJson = new JsonFile($composerPath);
        $lockContents = file_get_contents($lockPath);

        $appTester = $this->getApplicationTester();
        $params = ['command' => 'require-link', 'packages' => ['acme/foo'], '--no-install' => true];
        $appTester->run($params);

        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);

        self::assertMatchesRegularExpression('#composer\.json.+?updated#i', $message);
        self::assertMatchesRegularExpression('#update.+?acme/foo#i', $message);
        self::assertStringContainsString('composer.local.lock', $message);
        $linkedPackages = $composerJson->read()['config']['linked-packages'];
        self::assertSame(['symlink' => false, 'require' => ['acme/foo' => '*']], $linkedPackages);
        self::assertSame(['acme/foo' => '1.x-dev'], $this->getLocalLockVersions($dir));
        self::assertSame($lockContents, file_get_contents($lockPath));

        $appTester = $this->getApplicationTester();
        $params = [
            'command' => 'require-link',
            'packages' => ['acme/bar:^1.0@dev'],
            '--sort-packages' => true,
            '--no-install' => true,
        ];
        $appTester->run($params);
        $appTester->assertCommandIsSuccessful();
        $require = $composerJson->read()['config']['linked-packages']['require'];
        $lockVersion = $this->getLocalLockVersions($dir);
        self::assertSame(['acme/bar' => '^1.0@dev', 'acme/foo' => '*'], $require);
        self::assertSame(['acme/bar' => '1.x-dev', 'acme/foo' => '1.x-dev'], $lockVersion);

        $composerJsonContents = file_get_contents($composerPath);
        $localLockContents = file_get_contents($localLockPath);
        $appTester = $this->getApplicationTester();
        $params = [
            'command' => 'require-link',
            'packages' => ['acme/foo:^2.0'],
            '--no-install' => true,
        ];
        self::assertSame(2, $appTester->run($params));
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('reverting', $message);
        self::assertStringContainsString('composer.json', $message);
        self::assertStringContainsString('composer.local.lock', $message);
        self::assertSame($composerJsonContents, file_get_contents($composerPath));
        self::assertSame($localLockContents, file_get_contents($localLockPath));
    }

    /**
     * @test
     */
    public function testRequireLinkWhenDisabled(): void
    {
        $dir = $this->initLinkedProject();

        $params = ['command' => 'require-link', 'packages' => ['acme/foo'], '--no-install' => true];
        $appTester = $this->getApplicationTester();
        $appTester->run($params);
        $appTester->run(['command' => 'use-links', '--disable' => true]);
        $localLockContents = file_get_contents("{$dir}/composer.local.lock");

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'require-link', 'packages' => ['acme/foo:^1.0@dev']]);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('disabled', $message);
        self::assertStringContainsString('--no-install', $message);
        self::assertMatchesRegularExpression('#composer\.local\.lock.+?composer\.lock#', $message);
        self::assertNotSame($localLockContents, file_get_contents("{$dir}/composer.local.lock"));
        self::assertSame(['acme/foo' => '1.x-dev'], $this->getLocalLockVersions($dir));
        self::assertDirectoryDoesNotExist("{$dir}/vendor/acme");
        $jsonFile = new JsonFile("{$dir}/.linked-packages.json");
        self::assertTrue($jsonFile->read()['disabled']);

        $localLockContents = file_get_contents("{$dir}/composer.local.lock");
        $appTester = $this->getApplicationTester();
        $params = ['command' => 'require-link', 'packages' => ['acme/foo'], '--no-update' => true];
        $appTester->run($params);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('disabled', $message);
        $jsonFile = new JsonFile("{$dir}/composer.json");
        $require = $jsonFile->read()['config']['linked-packages']['require'];
        self::assertSame(['acme/foo' => '*'], $require);
        self::assertSame($localLockContents, file_get_contents("{$dir}/composer.local.lock"));
    }

    /**
     * @test
     */
    public function testRequireLinkFailsWithoutUsedLinks(): void
    {
        $dir = $this->initTempProject([]);
        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        $composerJsonContents = file_get_contents("{$dir}/composer.json");

        try {
            $params = ['command' => 'require-link', 'packages' => ['acme/foo:^1.0']];
            $this->getApplicationTester()->run($params);
            self::fail('An exception should have been thrown.');
        } catch (\RuntimeException $exception) {
            $message = $exception->getMessage();
            self::assertMatchesRegularExpression('#not.+?linked packages.+?use-links#i', $message);
        }

        self::assertSame($composerJsonContents, file_get_contents("{$dir}/composer.json"));
    }

    /**
     * @test
     * @dataProvider provideUseLinksPackages
     *
     * @param array{list<string>, string} $packages
     */
    public function testRequireLinkFailsIfPackageIsNotLinked(array $packages, string $package): void
    {
        $dir = $this->initTempProject([]);

        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        $this->linkPackage($dir, 'acme/bar', '1.x-dev');
        $tester = $this->getApplicationTester();

        $tester->run(['command' => 'use-links', 'packages' => $packages]);

        $composerJsonContents = file_get_contents("{$dir}/composer.json");

        try {
            $params = ['command' => 'require-link', 'packages' => [$package]];
            $tester->run($params);
            self::fail('An exception should have been thrown.');
        } catch (\InvalidArgumentException $exception) {
            self::assertMatchesRegularExpression('/not.+?linked/i', $exception->getMessage());
        }
        self::assertSame($composerJsonContents, file_get_contents("{$dir}/composer.json"));
    }

    /**
     * @return array<string, array{list<string>, string}>
     */
    public static function provideUseLinksPackages(): array
    {
        return [
            'linked but not used' => [['acme/foo'], 'acme/bar'],
            'all links used, not linked' => [[], 'acme/baz'],
        ];
    }

    /**
     * @return string
     */
    private function initLinkedProject(): string
    {
        $dir = $this->initTempProject([
            'repositories' => [
                ['type' => 'package', 'package' => [['name' => 'acme/foo', 'version' => '1.0.0']]],
            ],
            'require' => [
                'acme/foo' => '1.0.0',
            ],
            'config' => [
                'linked-packages' => ['symlink' => false],
            ],
        ]);
        $this->getApplicationTester()->run(['command' => 'update', '--no-install' => true]);
        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        $this->linkPackage($dir, 'acme/bar', '1.x-dev');
        $this->getApplicationTester()->run(['command' => 'use-links']);

        return $dir;
    }

    /**
     * @return array<string, string>
     */
    private function getLocalLockVersions(string $dir): array
    {
        $jsonFile = new JsonFile("{$dir}/composer.local.lock");

        return array_column($jsonFile->read()['packages'], 'version', 'name');
    }
}
