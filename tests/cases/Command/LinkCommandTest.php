<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Tests\Command;

use Composer\Json\JsonFile;
use WeCodeMore\LinkedPackages\LinkedPackages;
use WeCodeMore\LinkedPackages\Tests\TestCase;

class LinkCommandTest extends TestCase
{
    /**
     * @test
     */
    public function testLinkAndUnlinkCurrentPackage(): void
    {
        $dir = $this->initTempProject(['name' => 'acme/foo']);
        $linkedDir = "{$dir}/linked";

        $appTester = $this->getApplicationTester();
        $appTester->run([
            'command' => 'link',
            '--as-version' => '1.x-dev',
            '--linked-repo-path' => $linkedDir,
        ]);
        $appTester->assertCommandIsSuccessful();
        $linkedPackages = new LinkedPackages($linkedDir);
        $params = ['acme/foo' => ['url' => $dir, 'version' => '1.x-dev']];
        self::assertSame($params, $linkedPackages->getLinks());

        $appTester = $this->getApplicationTester();
        $appTester->run(['command' => 'unlink', '--linked-repo-path' => $linkedDir]);
        $appTester->assertCommandIsSuccessful();
        $jsonFile = new JsonFile("{$linkedDir}/linked-packages.json");
        self::assertSame(['packages' => []], $jsonFile->read());
    }

    /**
     * @test
     */
    public function testUnlinkFailsForPackageNotLinked(): void
    {
        $this->initTempProject([]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('acme/bar is not linked in ');

        $this->getApplicationTester()->run(['command' => 'unlink', 'package' => 'acme/bar']);
    }
}
