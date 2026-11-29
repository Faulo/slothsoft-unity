<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use PHPUnit\Framework\Constraint\IsEqual;
use PHPUnit\Framework\TestCase;
use Slothsoft\Core\FileSystem;
use Slothsoft\Core\ServerEnvironment;
use Slothsoft\FarahTesting\TestUtils;
use Slothsoft\Unity\Command\SymfonyProcessOutputHandler;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process;

/**
 * UnityEditorTest
 *
 * @see UnityEditor
 */
final class UnityEditorTest extends TestCase {

    public static function setUpBeforeClass(): void {
        TestUtils::changeWorkingDirectoryToComposerRoot();
    }
    
    public function testClassExists(): void {
        $this->assertTrue(class_exists(UnityEditor::class), "Failed to load class 'Slothsoft\Unity\UnityEditor'!");
    }

    /**
     * @runInSeparateProcess
     */
    public function testInstallModulesSkipsModulesThatAreAlreadyInstalled(): void {
        [$editor, $locator] = $this->createSyntheticEditor([
            'webgl' => true
        ], [], 42);

        $this->assertTrue($editor->installModules('webgl'));
        $this->assertSame(0, $locator->executionCount);
    }

    /**
     * @runInSeparateProcess
     */
    public function testInstallModulesVerifiesInstalledModulesInsteadOfExitCode(): void {
        [$editor, $locator] = $this->createSyntheticEditor([
            'webgl' => false
        ], [
            'webgl'
        ], 1);

        $this->assertTrue($editor->installModules('webgl'));
        $this->assertSame(1, $locator->executionCount);
        $this->assertSame([
            'install-modules',
            '--version',
            '6000.3.13f1',
            '--childModules',
            '--module',
            'webgl'
        ], $locator->arguments);
    }

    /**
     * @runInSeparateProcess
     */
    public function testInstallModulesOnlyRequestsMissingModules(): void {
        [$editor, $locator] = $this->createSyntheticEditor([
            'webgl' => true,
            'linux-il2cpp' => false
        ], [
            'linux-il2cpp'
        ], 0);

        $this->assertTrue($editor->installModules('webgl', 'linux-il2cpp'));
        $this->assertSame([
            'install-modules',
            '--version',
            '6000.3.13f1',
            '--childModules',
            '--module',
            'linux-il2cpp'
        ], $locator->arguments);
        $this->assertSame([
            'webgl',
            'linux-il2cpp'
        ], $editor->getInstalledModules());
    }

    /**
     * @runInSeparateProcess
     */
    public function testInstallModulesPreservesFailureWhenModuleIsStillMissing(): void {
        [$editor] = $this->createSyntheticEditor([
            'webgl' => false
        ], [], 42);

        try {
            $editor->installModules('webgl');
            $this->fail('Expected the failed module installation to be propagated.');
        } catch (ExecutionError $error) {
            $this->assertSame(42, $error->getExitCode());
        }
    }

    /**
     * @runInSeparateProcess
     */
    public function testInstallModulesRejectsSuccessfulProcessWithoutInstalledModule(): void {
        [$editor] = $this->createSyntheticEditor([
            'webgl' => false
        ], [], 0);

        $this->expectException(ExecutionError::class);
        $this->expectExceptionMessage('Unity Hub finished without installing the requested modules: webgl.');

        $editor->installModules('webgl');
    }
    
    /** @runInSeparateProcess */
    public function testExecuteRetriesAfterActivationWithCliDirectlyInResources(): void {
        [$editor, $activationFile] = $this->createEditorWithPersonalCli(0, nested: false, version: '1.1.0');
        
        $process = $editor->execute(true, '-quit');
        
        $this->assertSame(0, $process->getExitCode());
        $this->assertFileExists($activationFile);
    }
    
    /**
     * @runInSeparateProcess
     * @dataProvider personalCliVersions
     */
    public function testExecuteRetriesAfterPersonalCliActivation(string $version): void {
        [$editor, $activationFile] = $this->createEditorWithPersonalCli(0, version: $version);
        $cli = $editor->hub->getCLI();
        $this->assertInstanceOf(UnityCLI::class, $cli);
        $this->assertSame($version, $cli->getVersion());
        $this->assertSame($cli, $editor->hub->getCLI());
        
        $process = $editor->execute(true, '-quit');
        
        $this->assertSame(0, $process->getExitCode());
        $this->assertFileExists($activationFile);
        $this->assertSame('.', file_get_contents($activationFile . '.version'));
    }
    
    /** @return array<string, array{string}> */
    public static function personalCliVersions(): array {
        return [
            'first release with Personal activation' => ['0.1.0-beta.7'],
            'Hub 3.22.6 bundle' => ['1.0.0-beta.13']
        ];
    }
    
    /** @runInSeparateProcess */
    public function testPersonalCliActivationFallsBackWithoutAUserSession(): void {
        [$editor, $activationFile] = $this->createEditorWithPersonalCli(3);
        
        try {
            $editor->execute(true, '-quit');
            $this->fail('Expected the unlicensed editor to fail.');
        } catch (ExecutionError $error) {
            $this->assertSame(198, $error->getExitCode());
            $this->assertFileExists($activationFile . '.cli');
            $this->assertFileExists($activationFile . '.legacy');
        }
    }
    
    /**
     * @runInSeparateProcess
     * @dataProvider unsupportedPersonalCliVersions
     */
    public function testPersonalCliActivationFallsBackWhenUnavailable(?string $version): void {
        [$editor, $activationFile] = $this->createEditorWithPersonalCli(0, version: $version);
        $cli = $editor->hub->getCLI();
        $this->assertSame($version !== null, $cli !== null);
        $this->assertFileDoesNotExist($activationFile . '.version');
        
        try {
            $editor->execute(true, '-quit');
            $this->fail('Expected the unlicensed editor to fail.');
        } catch (ExecutionError $error) {
            $this->assertSame(198, $error->getExitCode());
            $this->assertFileDoesNotExist($activationFile . '.cli');
            $this->assertFileExists($activationFile . '.legacy');
        }
        
        if ($cli !== null) {
            $cli->getVersion();
            $this->assertSame('.', file_get_contents($activationFile . '.version'));
        }
    }
    
    /** @return array<string, array{?string}> */
    public static function unsupportedPersonalCliVersions(): array {
        return [
            'old Hub without the CLI' => [null],
            'CLI before Personal activation' => ['0.1.0-beta.6'],
            'unrecognized version' => ['unknown']
        ];
    }
    
    /** @return array{UnityEditor, string} */
    private function createEditorWithPersonalCli(int $exitCode, bool $nested = true, ?string $version = '1.0.0-beta.13'): array {
        $directory = temp_dir('unity-personal-license');
        $activationFile = $directory . DIRECTORY_SEPARATOR . 'activated';
        $fixture = __DIR__ . '/../test-files/Command/unity-personal-license.php';
        $hubDirectory = $directory . '/Hub Installation';
        $cliDirectory = $hubDirectory . ($nested ? '/resources/cli' : '/resources');
        $this->assertTrue(mkdir($cliDirectory, 0755, true));
        $hub = $hubDirectory . '/unityhub';
        $this->assertTrue(touch($hub));
        $runner = $directory . '/unity-editor';
        $environment = [
            'SLOTHSOFT_UNITY_TEST_CLI_VERSION' => $version ?? '',
            'SLOTHSOFT_UNITY_TEST_ACTIVATION_FILE' => $activationFile,
            'SLOTHSOFT_UNITY_TEST_ACTIVATION_EXIT' => (string) $exitCode
        ];
        
        if (PHP_OS_FAMILY === 'Windows') {
            if ($version !== null) {
                // PHP runs the fixture named after the CLI subcommand.
                $this->assertTrue(copy(PHP_BINARY, $cliDirectory . '/unity.exe'));
                $this->assertTrue(copy($fixture, $directory . '/version'));
                $this->assertTrue(copy($fixture, $directory . '/license'));
            }
            $this->assertTrue(chdir($directory));
            $environment['PATH'] = dirname(PHP_BINARY) . PATH_SEPARATOR . getenv('PATH');
            $runner .= '.bat';
            file_put_contents($runner, sprintf("@echo off\r\n\"%s\" \"%s\" %%*\r\nexit /b %%errorlevel%%\r\n", PHP_BINARY, $fixture));
            UnityHub::setHubLocator(new LocateHubFromCommand([$hub]));
        } else {
            $command = '#!/bin/sh' . "\n" . 'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' "$@"' . "\n";
            $cli = $cliDirectory . '/unity';
            file_put_contents($runner, $command);
            if ($version !== null) {
                file_put_contents($cli, $command);
                chmod($cli, 0755);
            }
            chmod($hub, 0755);
            chmod($runner, 0755);
            
            $launcher = $directory . '/unityhub';
            $this->assertTrue(symlink($hub, $launcher));
            $environment['PATH'] = $directory . PATH_SEPARATOR . getenv('PATH');
            UnityHub::setHubLocator(new LocateHubFromCommand(['xvfb-run', '-a', 'unityhub'], executable: 'unityhub'));
        }
        
        foreach ($environment as $name => $value) {
            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
        
        $output = new NullOutput();
        UnityHub::setProcessOutputHandler(new SymfonyProcessOutputHandler($output, $output));
        $editor = new UnityEditor(UnityHub::getInstance(), '6000.3.16f1');
        $editor->setExecutable($runner);
        return [$editor, $activationFile];
    }
    
    public function testCreateEmptyProject(): void {
        $hub = new UnityHub();
        
        if (! $hub->isInstalled()) {
            $this->markTestSkipped('Please provide a valid Unity Hub installation.');
        }
        
        $editors = $hub->getEditors(refresh: true);
        if ($editors === []) {
            $this->markTestSkipped('Please provide at least one installed Unity Editor.');
        }
        // Keep this smoke test aligned with the agent instead of installing an obsolete editor.
        usort($editors, static fn (UnityEditor $left, UnityEditor $right): int => version_compare($left->version, $right->version));
        $editor = array_pop($editors);
        $this->assertInstanceOf(UnityEditor::class, $editor);
        
        $target = ServerEnvironment::getCacheDirectory() . DIRECTORY_SEPARATOR . 'EmptyProject';
        
        FileSystem::removeDir($target, true);
        FileSystem::ensureDirectory($target);
        
        $editor->createEmptyProject($target, false);
        
        $result = $editor->execute(true, '-projectPath', $target, '-quit');
        
        $this->assertThat($result->getExitCode(), new IsEqual(0));
    }

    /**
     * @param array<string, bool> $modules
     * @param list<string> $modulesToInstall
     * @return array{UnityEditor, SyntheticModuleInstallHubLocator}
     */
    private function createSyntheticEditor(array $modules, array $modulesToInstall, int $exitCode): array {
        $editorDirectory = temp_dir(str_replace(':', '-', __METHOD__)) . DIRECTORY_SEPARATOR . '6000.3.13f1';
        $executableDirectory = $editorDirectory . DIRECTORY_SEPARATOR . 'Editor';
        FileSystem::ensureDirectory($executableDirectory);
        $executable = $executableDirectory . DIRECTORY_SEPARATOR . 'Unity';
        touch($executable);

        $manifest = [];
        foreach ($modules as $id => $selected) {
            $manifest[] = [
                'id' => $id,
                'selected' => $selected
            ];
        }
        JsonUtils::save($editorDirectory . DIRECTORY_SEPARATOR . 'modules.json', $manifest);

        $locator = new SyntheticModuleInstallHubLocator(
            $editorDirectory . DIRECTORY_SEPARATOR . 'modules.json',
            $modulesToInstall,
            $exitCode
        );
        UnityHub::setHubLocator($locator);
        $config = UnityHub::getConfig();
        $config->propagateProcessExitCodes = true;
        // PHPUnit treats STDERR from a separate-process test as a framework error.
        $output = new NullOutput();
        $config->processOutputHandler = new SymfonyProcessOutputHandler($output, $output);
        UnityHub::setConfig($config);
        $editor = new UnityEditor(UnityHub::getInstance(), '6000.3.13f1');
        $editor->setExecutable($executable);

        return [$editor, $locator];
    }
}

final class SyntheticModuleInstallHubLocator implements HubLocatorInterface {

    public int $executionCount = 0;

    /** @var array<array-key, string> */
    public array $arguments = [];

    /** @param list<string> $modulesToInstall */
    public function __construct(
        private readonly string $manifest,
        private readonly array $modulesToInstall,
        private readonly int $exitCode
    ) {
    }

    /** @param array<array-key, string> $arguments */
    public function create(array $arguments): Process {
        $this->executionCount ++;
        $this->arguments = $arguments;
        return new Process([
            PHP_BINARY,
            __DIR__ . '/../test-files/Command/install-modules.php',
            $this->manifest,
            json_encode($this->modulesToInstall, JSON_THROW_ON_ERROR),
            (string) $this->exitCode
        ]);
    }

    public function exists(): bool {
        return true;
    }
    
    public function getExecutablePath(): ?string {
        return null;
}
}
