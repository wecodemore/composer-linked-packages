<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Tests\Command;

use Composer\Json\JsonFile;
use Composer\Util\Filesystem;
use WeCodeMore\LinkedPackages\Tests\TestCase;

class UseLinksCommandTest extends TestCase
{
    /**
     * @test
     */
    public function testUseLinks(): void
    {
        $dir = $this->initTempProject([]);
        $linkedFile = "{$dir}/.linked-packages.json";

        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        $this->linkPackage($dir, 'acme/bar', '1.x-dev');
        $this->linkPackage($dir, 'other/baz', '1.x-dev');

        $appTester = $this->getApplicationTester();

        $appTester->run(['command' => 'use-links']);
        $appTester->assertCommandIsSuccessful();

        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('acme/foo', $message);
        self::assertStringContainsString('acme/bar', $message);
        self::assertStringContainsString('other/baz', $message);

        $jsonFile = new JsonFile($linkedFile);
        $home = realpath("{$dir}/composer-home");
        self::assertSame(['path' => $home], $jsonFile->read());

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'use-links', 'packages' => ['acme/foo', 'other/*']]);

        $appTester->assertCommandIsSuccessful();
        $jsonFile = new JsonFile($linkedFile);
        self::assertSame(['path' => $home, 'only' => ['acme/foo', 'other/*']], $jsonFile->read());

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'use-links', '--disable' => true]);

        $appTester->assertCommandIsSuccessful();
        $jsonFile = new JsonFile($linkedFile);
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('disabled', $message);
        $expectedContent = ['path' => $home, 'only' => ['acme/foo', 'other/*'], 'disabled' => true];
        self::assertSame($expectedContent, $jsonFile->read());

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'use-links', '--enable' => true]);

        $appTester->assertCommandIsSuccessful();
        $jsonFile = new JsonFile($linkedFile);
        $expectedContent = ['path' => $home, 'only' => ['acme/foo', 'other/*']];
        self::assertSame($expectedContent, $jsonFile->read());
    }

    /**
     * @test
     */
    public function testUseLinksAdd(): void
    {
        $dir = $this->initTempProject([]);
        $linkedPath = "{$dir}/.linked-packages.json";

        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        $this->linkPackage($dir, 'acme/bar', '1.x-dev');
        $this->linkPackage($dir, 'other/baz', '1.x-dev');

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'use-links', 'packages' => ['acme/foo'], '--add' => true]);
        $jsonFile = new JsonFile($linkedPath);
        $home = realpath("{$dir}/composer-home");
        self::assertSame(['path' => $home, 'only' => ['acme/foo']], $jsonFile->read());

        $appTester = $this->getApplicationTester();
        $params = [
            'command' => 'use-links',
            'packages' => ['other/*', 'acme/foo'],
            '--add' => true,
        ];
        $appTester->run($params);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('acme/foo', $message);
        self::assertStringContainsString('other/baz', $message);
        $expectedContent = ['path' => $home, 'only' => ['acme/foo', 'other/*']];
        $jsonFile = new JsonFile($linkedPath);
        self::assertSame($expectedContent, $jsonFile->read());

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'use-links']);
        $appTester->run(['command' => 'use-links', 'packages' => ['acme/bar'], '--add' => true]);
        $jsonFile = new JsonFile($linkedPath);
        self::assertSame(['path' => $home], $jsonFile->read());
    }

    /**
     * @test
     */
    public function testUseLinksKeepsDisabledLinkedPackagesDisabled(): void
    {
        $dir = $this->initTempProject([]);
        $linkedJsonFile = new JsonFile("{$dir}/.linked-packages.json");

        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        $this->linkPackage($dir, 'acme/bar', '1.x-dev');
        $path = realpath("{$dir}/composer-home");
        $this->getApplicationTester()->run(['command' => 'use-links', 'packages' => ['acme/foo']]);
        $this->getApplicationTester()->run(['command' => 'use-links', '--disable' => true]);

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'use-links', 'packages' => ['acme/bar'], '--add' => true]);

        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('acme/foo', $message);
        self::assertStringContainsString('acme/bar', $message);
        self::assertStringContainsString('disabled', $message);

        self::assertSame(
            ['path' => $path, 'only' => ['acme/foo', 'acme/bar'], 'disabled' => true],
            $linkedJsonFile->read()
        );

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'use-links']);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('disabled', $message);
        self::assertSame(['path' => $path, 'disabled' => true], $linkedJsonFile->read());
        $appTester->run(['command' => 'use-links', '--enable' => true]);
        self::assertSame(['path' => $path], $linkedJsonFile->read());
    }

    /**
     * @test
     */
    public function testUseLinksAddFailsWithLinkedRepoPath(): void
    {
        $dir = $this->initTempProject([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches("#--add.+?--linked-repo-path#");

        $this->getApplicationTester()->run([
            'command' => 'use-links',
            'packages' => ['acme/foo'],
            '--add' => true,
            '--linked-repo-path' => "{$dir}/linked",
        ]);
    }

    /**
     * @test
     */
    public function testUseLinksDisableFailsWithoutUsedLinks(): void
    {
        $this->initTempProject([]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('#not.+?linked#');

        $this->getApplicationTester()->run(['command' => 'use-links', '--disable' => true]);
    }

    /**
     * @test
     */
    public function testUseLinksFailsWithoutMatchingLinkedPackages(): void
    {
        $dir = $this->initTempProject([]);
        $this->linkPackage($dir, 'acme/foo', '1.x-dev');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('#other/\*#');

        $this->getApplicationTester()->run(['command' => 'use-links', 'packages' => ['other/*']]);
    }

    /**
     * @test
     */
    public function testUseLinksPurgeLinks(): void
    {
        $dir = $this->initTempProject([]);
        $this->linkPackage($dir, 'acme/foo', '1.x-dev');
        $this->linkPackage($dir, 'acme/gone', '1.x-dev');
        $this->linkPackage($dir, 'acme/gone-too', '1.x-dev');
        $filesystem = new Filesystem();
        $filesystem->removeDirectory("{$dir}/packages/acme/gone");
        $filesystem->removeDirectory("{$dir}/packages/acme/gone-too");
        $linkedFile = "{$dir}/composer-home/linked-packages.json";
        $linkedContents = file_get_contents($linkedFile);

        $params = ['command' => 'use-links', '--purge-links' => true];

        // interactive, we say no, nothing happens
        $appTester = $this->getApplicationTester();
        $appTester->setInputs(['no']);
        $appTester->run($params, ['interactive' => true]);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertStringContainsString('acme/gone', $message);
        self::assertStringContainsString('acme/gone-too', $message);
        self::assertSame($linkedContents, file_get_contents($linkedFile));

        // not interactive, it happens
        unlink("{$dir}/composer.json");
        $appTester = $this->getApplicationTester();
        $appTester->run($params, ['interactive' => false]);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertMatchesRegularExpression('#removed.+?acme/gone[^\-]#i', $message);
        self::assertMatchesRegularExpression('#removed.+? acme/gone-too#i', $message);
        $jsonFile = new JsonFile($linkedFile);
        self::assertSame(['acme/foo'], array_keys($jsonFile->read()['packages']));

        $appTester = $this->getApplicationTester();
        $params['--linked-repo-path'] = "{$dir}/composer-home";
        $appTester->run($params);
        $appTester->assertCommandIsSuccessful();
        $message = $appTester->getDisplay(true);
        self::assertMatchesRegularExpression('#no.+?missing#i', $message);
    }

    /**
     * @test
     */
    public function testUseLinksPurgeLinksFailsWithOtherOptions(): void
    {
        $this->initTempProject([]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('#--purge-links.+?--linked-repo-path.#i');

        $this->getApplicationTester()->run([
            'command' => 'use-links',
            '--purge-links' => true,
            '--disable' => true,
        ]);
    }
}
