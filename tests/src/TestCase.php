<?php

declare(strict_types=1);

namespace WeCodeMore\LinkedPackages\Tests;

use Composer\Composer;
use Composer\Console\Application;
use Composer\Json\JsonFile;
use Composer\Util\Filesystem;
use Composer\Util\Platform;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;
use WeCodeMore\LinkedPackages\CommandProvider;
use WeCodeMore\LinkedPackages\LinkedPackages;
use WeCodeMore\LinkedPackages\Plugin;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    private ?string $prevCwd = null;

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        if ($this->prevCwd !== null) {
            chdir($this->prevCwd);
            $this->prevCwd = null;
            Platform::clearEnv('COMPOSER_HOME');
            Platform::clearEnv('COMPOSER_ROOT_VERSION');
            Platform::clearEnv('COMPOSER_DISABLE_XDEBUG_WARN');
            Platform::clearEnv('NO_COLOR');
            Platform::clearEnv('COMPOSER_NO_AUDIT');
        }

        $filesystem = new Filesystem();
        foreach ($this->tempDirs as $dir) {
            $filesystem->removeDirectory($dir);
        }
    }

    /**
     * @return string
     */
    protected function createTempDir(): string
    {
        $suffix = bin2hex(random_bytes(10));
        $dir = sys_get_temp_dir() . "/linked-packages-test-{$suffix}";
        mkdir($dir, 0777, true);
        $this->tempDirs[] = $dir;

        return (string) realpath($dir);
    }

    /**
     * @param array<string, mixed> $composerJson
     */
    protected function initTempProject(array $composerJson): string
    {
        $dir = $this->createTempDir();
        $this->prevCwd = (string) getcwd();
        Platform::putEnv('COMPOSER_HOME', $dir . DIRECTORY_SEPARATOR . 'composer-home');
        Platform::putEnv('COMPOSER_ROOT_VERSION', '1.0.0');
        Platform::putEnv('COMPOSER_DISABLE_XDEBUG_WARN', '1');
        Platform::putEnv('NO_COLOR', '1');
        Platform::putEnv('COMPOSER_NO_AUDIT', '1');

        $composerJson['repositories'][] = ['packagist.org' => false];
        chdir($dir);
        $jsonFile = new JsonFile("{$dir}/composer.json");
        $jsonFile->write($composerJson);

        return $dir;
    }

    /**
     * @param string $dir
     * @param string $name
     * @param string $version
     * @param string|null $linkedDir
     * @return void
     */
    protected function linkPackage(
        string $dir,
        string $name,
        string $version,
        ?string $linkedDir = null
    ): void {

        $path = "{$dir}/packages/{$name}";
        $jsonFile = new JsonFile("{$path}/composer.json");
        $jsonFile->write(['name' => $name]);
        $linkedDir = ($linkedDir === null) ? "{$dir}/composer-home" : $linkedDir;
        $linked = new LinkedPackages($linkedDir);
        $linked->link($name, $path, $version);
    }

    /**
     * @return ApplicationTester
     */
    protected function getApplicationTester(): ApplicationTester
    {
        $application = new class () extends Application
        {
            private ?Composer $activated = null;
            private bool $interactive = true;

            public function doRun(InputInterface $input, OutputInterface $output): int
            {
                $this->interactive = $input->isInteractive();

                return parent::doRun($input, $output);
            }

            protected function doRunCommand(
                Command $command,
                InputInterface $input,
                OutputInterface $output
            ): int {

                $input->setInteractive($this->interactive);

                return parent::doRunCommand($command, $input, $output);
            }

            public function getComposer(
                bool $required = true,
                ?bool $disablePlugins = null,
                ?bool $disableScripts = null
            ): ?Composer {

                $composer = parent::getComposer($required, $disablePlugins, $disableScripts);
                if (($composer !== null) && ($composer !== $this->activated)) {
                    $this->activated = $composer;
                    $plugin = new Plugin();
                    $plugin->activate($composer, $this->getIO());
                    $composer->getEventDispatcher()->addSubscriber($plugin);
                }

                return $composer;
            }
        };
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        if (method_exists($application, 'setCatchErrors')) { // @phpstan-ignore-line
            $application->setCatchErrors(false);
        }
        foreach ((new CommandProvider())->getCommands() as $command) {
            method_exists($application, 'addCommand') // @phpstan-ignore-line
                ? $application->addCommand($command) // @phpstan-ignore-line
                : $application->add($command); // @phpstan-ignore-line
        }

        return new ApplicationTester($application);
    }
}
