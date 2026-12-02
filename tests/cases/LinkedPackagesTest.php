<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Tests;

use Composer\Config;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\PackageInterface;
use Composer\Repository\RepositoryFactory;
use Composer\Util\HttpDownloader;
use WeCodeMore\LinkedPackages\LinkedPackages;

class LinkedPackagesTest extends TestCase
{
    private string $dir;

    /**
     * @test
     */
    protected function setUp(): void
    {
        $this->dir = $this->createTempDir();
    }

    /**
     * @test
     */
    public function testLinkAndUnlink(): void
    {
        $foo = $this->createPackageDir('acme/foo');
        $bar = $this->createPackageDir('acme/bar');
        $home = "{$this->dir}/home";

        $linkedPackages = new LinkedPackages($home);
        $linkedPackages->link('acme/foo', $foo, '1.x-dev');
        $linkedPackages->link('acme/bar', $bar);

        $linkedFile = $linkedPackages->getFile();
        $linkedJson = new JsonFile($linkedFile);
        self::assertSame("{$home}/linked-packages.json", $linkedFile);
        self::assertSame(
            [
                'packages' => [
                    'acme/foo' => ['url' => $foo, 'version' => '1.x-dev'],
                    'acme/bar' => ['url' => $bar],
                ],
            ],
            $linkedJson->read()
        );

        $linkedPackages->link('acme/bar', $bar, '2.0.x-dev');
        self::assertTrue($linkedPackages->unlink('acme/foo'));
        self::assertFalse($linkedPackages->unlink('acme/foo'));
        self::assertSame(
            ['acme/bar' => ['url' => $bar, 'version' => '2.0.x-dev']],
            $linkedPackages->getLinks()
        );
    }

    /**
     * @test
     */
    public function testLinkRejectsInvalidVersion(): void
    {
        $linkedPackages = new LinkedPackages($this->dir);
        $this->expectException(\UnexpectedValueException::class);
        $linkedPackages->link('acme/foo', $this->createPackageDir('acme/foo'), 'foo');
    }

    /**
     * @test
     */
    public function testGetLinksFiltersByPattern(): void
    {
        $linkedPackages = new LinkedPackages($this->dir);
        $linkedPackages->link('acme/foo', $this->createPackageDir('acme/foo'));
        $linkedPackages->link('acme/bar', $this->createPackageDir('acme/bar'));
        $linkedPackages->link('other/baz', $this->createPackageDir('other/baz'));

        self::assertSame(
            ['acme/foo', 'acme/bar'],
            array_keys($linkedPackages->getLinks(['acme/*']))
        );
    }

    /**
     * @test
     */
    public function testCreateRepositories(): void
    {
        $extra = ['branch-alias' => ['dev-main' => '2.x-dev']];
        $foo = $this->createPackageDir('acme/foo', ['version' => 'dev-main', 'extra' => $extra]);
        $bar = $this->createPackageDir('acme/bar', ['version' => 'dev-main', 'extra' => $extra]);

        $linkedPackages = new LinkedPackages($this->dir);
        $linkedPackages->link('acme/foo', $foo);
        $linkedPackages->link('acme/bar', $bar, '1.x-dev');

        $config = new Config(false);
        $io = new NullIO();
        $repoManager = RepositoryFactory::manager($io, $config, new HttpDownloader($io, $config));
        $repositories = $linkedPackages->createRepositories($repoManager, null, false);

        self::assertCount(2, $repositories);

        $versions = array_map(
            static function (PackageInterface $package): string {
                return $package->getPrettyVersion();
            },
            $repositories[0]->getPackages()
        );
        self::assertSame(['2.x-dev', 'dev-main'], $versions);

        $packages = $repositories[1]->getPackages();
        self::assertCount(1, $packages);
        self::assertSame('acme/bar', $packages[0]->getName());
        self::assertSame('1.x-dev', $packages[0]->getPrettyVersion());
        self::assertFalse($packages[0]->getTransportOptions()['symlink']);
    }

    /**
     * @test
     */
    public function testCreateRepositoriesWithSymlinkMap(): void
    {
        $linkedPackages = new LinkedPackages($this->dir);
        foreach (['foo/bar', 'acme/foo', 'acme/outlier', 'other/baz'] as $name) {
            $linkedPackages->link($name, $this->createPackageDir($name));
        }

        $config = new Config(false);
        $io = new NullIO();
        $repoManager = RepositoryFactory::manager($io, $config, new HttpDownloader($io, $config));
        $symlinkConfig = ['foo/bar' => false, 'acme/*' => false, 'acme/outlier' => true];

        $symlinks = [];
        $repositories = $linkedPackages->createRepositories($repoManager, null, $symlinkConfig);
        foreach ($repositories as $repository) {
            $package = $repository->getPackages()[0];
            $symlinks[$package->getName()] = $package->getTransportOptions()['symlink'] ?? null;
        }

        self::assertSame(
            ['foo/bar' => false, 'acme/foo' => false, 'acme/outlier' => true, 'other/baz' => null],
            $symlinks
        );
    }

    /**
     * @param array<string, mixed> $composerJson
     */
    private function createPackageDir(string $name, array $composerJson = []): string
    {
        $path = "{$this->dir}/packages/{$name}";
        mkdir($path, 0777, true);
        $composerJson['name'] = $name;
        file_put_contents("{$path}/composer.json", JsonFile::encode($composerJson));

        return (string) realpath($path);
    }
}
