<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use PHPUnit\Framework\TestCase;
use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Unity\Command\SymfonyProcessOutputHandler;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

class UnityHubTest extends TestCase {
    
    public function testClassExists(): void {
        $this->assertTrue(class_exists(UnityHub::class));
    }
    
    public function testLoggingEnabled(): void {
        foreach ([
                     true,
                     false
                 ] as $value) {
            UnityHub::setLoggingEnabled($value);
            $this->assertEquals($value, UnityHub::getLoggingEnabled());
        }
    }
    
    public function testThrowOnFailure(): void {
        foreach ([
                     true,
                     false
                 ] as $value) {
            UnityHub::setThrowOnFailure($value);
            $this->assertEquals($value, UnityHub::getThrowOnFailure());
        }
    }
    
    public function testProcessTimeout(): void {
        try {
            foreach ([
                         0,
                         60
                     ] as $value) {
                UnityHub::setProcessTimeout($value);
                $this->assertEquals($value, UnityHub::getProcessTimeout());
            }
        } finally {
            UnityHub::setProcessTimeout(0);
        }
    }
    
    public function testConfigSnapshot(): void {
        $previousConfig = UnityHub::getConfig();
        $output = new BufferedOutput();
        $handler = new SymfonyProcessOutputHandler($output, $output);
        $config = UnityHub::getConfig();
        $config->loggingEnabled = true;
        $config->throwOnFailure = true;
        $config->propagateProcessExitCodes = true;
        $config->processTimeout = 60;
        $config->processOutputHandler = $handler;
        
        try {
            UnityHub::setConfig($config);
            
            $this->assertTrue(UnityHub::getLoggingEnabled());
            $this->assertTrue(UnityHub::getThrowOnFailure());
            $this->assertTrue(UnityHub::getPropagateProcessExitCodes());
            $this->assertSame(60, UnityHub::getProcessTimeout());
            $this->assertSame($handler, UnityHub::getProcessOutputHandler());
        } finally {
            UnityHub::setConfig($previousConfig);
        }
    }
    
    /**
     * @runInSeparateProcess
     */
    public function testHubExecutionValidationUsesCommandScopedPropagationConfig(): void {
        $previousLocator = UnityHub::getHubLocator();
        $previousConfig = UnityHub::getConfig();
        UnityHub::setHubLocator(new SyntheticHubLocator(42));
        $config = clone $previousConfig;
        $sink = new BufferedOutput();
        $config->processOutputHandler = new SymfonyProcessOutputHandler($sink, $sink);
        UnityHub::setConfig($config);
        
        try {
            $config = UnityHub::getConfig();
            $config->throwOnFailure = true;
            $config->propagateProcessExitCodes = false;
            UnityHub::setConfig($config);
            $hub = UnityHub::getInstance();
            $this->assertNull($hub->getCLI());
            $process = $hub->execute('ignored');
            $this->assertSame(42, $process->getExitCode());
            
            $config->propagateProcessExitCodes = true;
            UnityHub::setConfig($config);
            try {
                UnityHub::getInstance()->execute('ignored');
                $this->fail('Expected a non-zero Hub exit code to be propagated.');
            } catch (ExecutionError $error) {
                $this->assertSame(42, $error->getExitCode());
            }
        } finally {
            UnityHub::setHubLocator($previousLocator);
            UnityHub::setConfig($previousConfig);
        }
    }
    
    /**
     * @runInSeparateProcess
     */
    public function testBundledCliDiscoveryUsesCustomLocatorPath(): void {
        $directory = temp_dir('unity-custom-locator');
        $hubExecutable = $directory . '/Unity Hub';
        $resources = $directory . '/resources';
        $this->assertTrue(touch($hubExecutable));
        $this->assertTrue(mkdir($resources));
        $cliName = PHP_OS_FAMILY === 'Windows' ? 'unity.exe' : 'unity';
        $this->assertTrue(touch($resources . '/' . $cliName));
        
        UnityHub::setHubLocator(new SyntheticHubLocator(0, $hubExecutable));
        
        $this->assertNotNull(UnityHub::getInstance()->getCLI());
    }
    
    public function testHubIsInstalled(): void {
        $hub = UnityHub::getInstance();
        if (! $hub->isInstalled()) {
            $this->markTestSkipped('Please provide a valid Unity Hub installation.');
        }
        $result = $hub->execute('help');
        $ouput = trim($result->getOutput());
        $this->assertNotEquals('', $ouput);
        $this->assertStringContainsString('editors', $ouput);
    }
    
    public function testExecute(): void {
        $hub = UnityHub::getInstance();
        if (! $hub->isInstalled()) {
            $this->markTestSkipped('Please provide a valid Unity Hub installation.');
        }
        
        $result = $hub->execute('install-path', '--get');
        $output = trim($result->getOutput());
        $this->assertSame(0, $result->getExitCode());
        $this->assertNotSame('', $output);
    }
    
    public function testGetEditors(): void {
        $hub = UnityHub::getInstance();
        if (! $hub->isInstalled()) {
            $this->markTestSkipped('Please provide a valid Unity Hub installation.');
        }
        
        $editors = $hub->getEditors();
        $this->assertContainsOnlyInstancesOf(UnityEditor::class, $editors);
        foreach ($editors as $version => $editor) {
            $this->assertEditorIsValid($editor, $version);
        }
    }
    
    /** @runInSeparateProcess */
    public function testEditorDiscoveryRefreshesStaleCacheAndPreservesCommas(): void {
        $cache = temp_dir('unity-editor-discovery-cache');
        ServerEnvironment::setCacheDirectory($cache);
        $cacheFile = $cache . DIRECTORY_SEPARATOR . 'unity-editors-installed.tmp';
        $editor = $cache . DIRECTORY_SEPARATOR . 'Unity, Editor';
        file_put_contents($editor, '');
        file_put_contents($cacheFile, "2021.3.9f1, installed at $cache/missing");
        
        $output = "2021.3.10f1, installed at $editor\r\n2021.3.11f1 installed at $editor\nignored line";
        $program = "echo base64_decode('" . base64_encode($output) . "');";
        UnityHub::setHubLocator(new LocateHubFromCommand([PHP_BINARY, '-r', $program, '--']));
        UnityHub::setLoggingEnabled(false);
        
        $editors = (new UnityHub())->getEditors();
        $this->assertSame(['2021.3.10f1', '2021.3.11f1'], array_keys($editors));
        $this->assertSame($editor, $editors['2021.3.10f1']->executable);
        $this->assertSame($editor, $editors['2021.3.11f1']->executable);
        $this->assertSame($output, Fixture::read($cacheFile));
    }
    
    /**
     * @runInSeparateProcess
     * @throws \Exception
     */
    public function testEditorDiscoveryCanRefreshWhenCachedEditorStillExists(): void {
        $cache = temp_dir('unity-editor-discovery-refresh');
        ServerEnvironment::setCacheDirectory($cache);
        $cacheFile = $cache . DIRECTORY_SEPARATOR . 'unity-editors-installed.tmp';
        $oldEditor = $cache . DIRECTORY_SEPARATOR . 'old-editor';
        $newEditor = $cache . DIRECTORY_SEPARATOR . 'new-editor';
        touch($oldEditor);
        touch($newEditor);
        
        $cachedOutput = "2022.1.20f1, installed at $oldEditor";
        file_put_contents($cacheFile, $cachedOutput);
        $output = "$cachedOutput\n2022.3.62f3, installed at $newEditor";
        $program = "echo base64_decode('" . base64_encode($output) . "');";
        UnityHub::setHubLocator(new LocateHubFromCommand([PHP_BINARY, '-r', $program, '--']));
        UnityHub::setLoggingEnabled(false);
        
        $hub = new UnityHub();
        $this->assertSame(['2022.1.20f1'], array_keys($hub->getEditors()));
        $this->assertSame(['2022.1.20f1', '2022.3.62f3'], array_keys($hub->getEditors(refresh: true)));
        $this->assertSame($newEditor, $hub->getEditors()['2022.3.62f3']->executable);
        $this->assertSame($output, Fixture::read($cacheFile));
    }
    
    /**
     * @param list<string> $cliVersions
     * @runInSeparateProcess
     * @dataProvider cliDiscoveryResults
     */
    public function testEditorDiscoveryUsesBundledCliWithLegacyFallback(bool $cliSucceeded, array $cliVersions): void {
        $cache = temp_dir('unity-cli-discovery');
        ServerEnvironment::setCacheDirectory($cache);
        $editor = $cache . '/Unity, Editor';
        $this->assertTrue(touch($editor));
        $cliInstallPath = $cache . '/CLI Editor Path';
        $this->assertTrue(mkdir($cliInstallPath));
        
        $versions = $cliSucceeded ? $cliVersions : ['2022.3.62f3'];
        $outputs = [
            'legacy' => [
                'editors' => "2022.3.62f3, installed at $editor",
                'install-path' => $cache
            ],
            'cli' => [
                'editors' => json_encode([
                    'success' => $cliSucceeded,
                    'data' => array_map(static fn(string $version): array => ['version' => $version, 'location' => $editor], $cliVersions)
                ], JSON_THROW_ON_ERROR),
                'install-path' => $cliSucceeded
                    ? json_encode(['success' => true, 'data' => ['path' => $cliInstallPath]], JSON_THROW_ON_ERROR)
                    : 'invalid JSON'
            ]
        ];
        $this->configureDiscoveryCli($cache, $outputs);
        
        $hub = new UnityHub();
        $editors = $hub->getEditors(refresh: true);
        $this->assertSame($versions, array_keys($editors));
        foreach ($editors as $installed) {
            $this->assertSame($editor, $installed->executable);
        }
        $this->assertSame(realpath($cliSucceeded ? $cliInstallPath : $cache), $hub->getEditorPath());
        
        if ($cliVersions !== []) {
            $initialCli = $hub->getCLI();
            UnityHub::setProcessTimeout(1);
            $this->assertSame($initialCli, $hub->getCLI());
            $this->assertTrue(touch($cache . '/slow-install-path'));
            $this->assertSame(realpath($cache), (new UnityHub())->getEditorPath());
            $this->assertSame('.', Fixture::read($cache . '/version-probes'));
            
            $outputs['cli'] = [];
            file_put_contents($cache . '/discovery.json', json_encode($outputs, JSON_THROW_ON_ERROR));
            $cachedHub = new UnityHub();
            $this->assertSame($editor, $cachedHub->getEditors()[$cliVersions[0]]->executable);
            $this->assertSame(['2022.3.62f3'], array_keys($cachedHub->getEditors(refresh: true)));
        }
    }
    
    /** @return array<string, array{bool, list<string>}> */
    public static function cliDiscoveryResults(): array {
        return [
            'installed Editors' => [true, ['6000.3.16f1']],
            'valid empty list' => [true, []],
            'CLI failure' => [false, []]
        ];
    }
    
    /**
     * @runInSeparateProcess
     * @dataProvider moduleInstallationResults
     */
    public function testInstallModulesForwardsInstallerResult(bool $supportsModuleAdd, int $exitCode, bool $propagateExitCode): void {
        $directory = temp_dir('unity-cli-modules');
        $executable = $directory . '/Editor/Unity';
        $this->assertTrue(mkdir(dirname($executable)));
        $this->assertTrue(touch($executable));
        file_put_contents($directory . '/modules.json', 'invalid JSON');
        
        $cliOutput = $exitCode === 0 ? 'All modules are already installed.' : 'Module installation failed.';
        $legacyOutput = 'Legacy Hub module installation.';
        $this->configureDiscoveryCli($directory, [
            'cli' => [
                'version' => $supportsModuleAdd ? '1.0.0-beta.13' : '0.1.0-beta.3',
                'module-add' => $cliOutput,
                'module-add-exit' => (string) $exitCode
            ],
            'legacy' => [
                'install-modules' => $legacyOutput,
                'install-modules-exit' => (string) $exitCode
            ]
        ]);
        
        $output = new BufferedOutput();
        $config = UnityHub::getConfig();
        $config->processOutputHandler = new SymfonyProcessOutputHandler($output, $output);
        $config->propagateProcessExitCodes = $propagateExitCode;
        UnityHub::setConfig($config);
        $editor = new UnityEditor(new UnityHub(), '6000.3.16f1');
        $editor->setExecutable($executable);
        
        if ($propagateExitCode && $exitCode !== 0) {
            try {
                $editor->installModules('webgl', 'linux-il2cpp');
                $this->fail('Expected the installer failure to be propagated.');
            } catch (ExecutionError $error) {
                $this->assertSame($exitCode, $error->getExitCode());
            }
        } else {
            $this->assertTrue($editor->installModules('webgl', 'linux-il2cpp'));
        }
        
        $this->assertStringContainsString($supportsModuleAdd ? $cliOutput : $legacyOutput, $output->fetch());
    }
    
    /** @return array<string, array{bool, int, bool}> */
    public static function moduleInstallationResults(): array {
        return [
            'CLI success' => [true, 0, true],
            'CLI failure' => [true, 6, true],
            'CLI failure with exit-code propagation disabled' => [true, 6, false],
            'legacy Hub fallback' => [false, 0, true],
            'legacy Hub failure' => [false, 1, true]
        ];
    }
    
    /**
     * @param list<string> $modules
     * @runInSeparateProcess
     * @dataProvider editorInstallationVariants
     */
    public function testInstallEditorRefreshesDiscovery(bool $hasCliInstaller, array $modules): void {
        $directory = temp_dir('unity-cli-editor-install');
        ServerEnvironment::setCacheDirectory($directory);
        $path = $directory . '/Installed Unity Editor';
        $version = '6000.3.16f1';
        $output = 'Installed Editor through ' . ($hasCliInstaller ? 'CLI' : 'legacy Hub');
        $outputs = $hasCliInstaller
            ? ['cli' => [
                'install' => $output,
                'editors' => json_encode(['success' => true, 'data' => [['version' => $version, 'location' => $path]]], JSON_THROW_ON_ERROR)
            ]]
            : [
                'cli' => ['version' => '0.1.0-beta.3'],
                'legacy' => ['install' => $output, 'editors' => "$version, installed at $path"]
            ];
        if ($modules !== []) {
            $outputs[$hasCliInstaller ? 'cli' : 'legacy']['install-with-modules'] = '1';
        }
        $this->configureDiscoveryCli($directory, $outputs);
        
        $buffer = new BufferedOutput();
        $config = UnityHub::getConfig();
        $config->processOutputHandler = new SymfonyProcessOutputHandler($buffer, $buffer);
        $config->propagateProcessExitCodes = true;
        UnityHub::setConfig($config);
        
        $hub = new UnityHub();
        $hub->registerChangeset($version, '123456789abc');
        $this->assertSame([], $hub->getEditors());
        $editor = new UnityEditor($hub, $version);
        if ($modules === []) {
            $this->assertTrue($editor->install());
        } else {
            $hub->installEditor($editor, ...$modules);
        }
        $this->assertSame($path, $editor->executable);
        $this->assertSame($path, $hub->getEditors()[$version]->executable);
        $this->assertStringContainsString($output, $buffer->fetch());
    }
    
    /** @return array<string, array{bool, list<string>}> */
    public static function editorInstallationVariants(): array {
        return [
            'Editor only through the bundled CLI' => [true, []],
            'Editor and modules through the bundled CLI' => [true, ['webgl', 'linux-il2cpp']],
            'Editor and modules through legacy Hub' => [false, ['webgl', 'linux-il2cpp']]
        ];
    }
    
    /** @param array<string, array<string, string>> $outputs */
    private function configureDiscoveryCli(string $directory, array $outputs): void {
        $hubExecutable = $directory . '/Unity Hub';
        $this->assertTrue(touch($hubExecutable));
        $resources = $directory . '/resources';
        $this->assertTrue(mkdir($resources));
        $fixture = __DIR__ . '/../test-files/Command/unity-discovery.php';
        if (PHP_OS_FAMILY === 'Windows') {
            $this->assertTrue(copy(PHP_BINARY, $resources . '/unity.exe'));
            foreach (['version', 'editors', 'install-path', 'install', 'releases'] as $command) {
                $this->assertTrue(copy($fixture, $directory . '/' . $command));
            }
            $path = dirname(PHP_BINARY) . PATH_SEPARATOR . getenv('PATH');
            putenv('PATH=' . $path);
            $_ENV['PATH'] = $path;
            $_SERVER['PATH'] = $path;
        } else {
            $script = "#!/bin/sh\n" . 'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' "$@"' . "\n";
            file_put_contents($resources . '/unity', $script);
            chmod($resources . '/unity', 0755);
        }
        
        file_put_contents($directory . '/discovery.json', json_encode($outputs, JSON_THROW_ON_ERROR));
        $this->assertTrue(chdir($directory));
        UnityHub::setHubLocator(new LocateHubFromCommand([PHP_BINARY, $fixture, 'legacy'], executable: $hubExecutable));
        UnityHub::setLoggingEnabled(false);
    }
    
    private function assertEditorIsValid(UnityEditor $editor, string $version): void {
        $this->assertInstanceOf(UnityEditor::class, $editor);
        $this->assertTrue($editor->isInstalled());
        $executable = $editor->executable;
        $this->assertNotNull($executable);
        $this->assertStringContainsString($version, $executable);
    }
    
    public function testGetEditorPath(): void {
        $hub = UnityHub::getInstance();
        if (! $hub->isInstalled()) {
            $this->markTestSkipped('Please provide a valid Unity Hub installation.');
        }
        if ($hub->getEditors() === []) {
            $this->markTestSkipped('Please provide at least one installed Unity Editor.');
        }
        
        $path = $hub->getEditorPath();
        $this->assertDirectoryExists($path);
    }
    
    public function testGetEditorByVersion(): void {
        $hub = UnityHub::getInstance();
        if (! $hub->isInstalled()) {
            $this->markTestSkipped('Please provide a valid Unity Hub installation.');
        }
        
        $editors = $hub->getEditors();
        if (count($editors) === 0) {
            $this->markTestSkipped('Needs at least 1 installed editor to test getEditorByVersion.');
        }
        
        $editor = array_shift($editors);
        $version = $editor->version;
        $editor = $hub->getEditorByVersion($version);
        $this->assertEditorIsValid($editor, $version);
    }
    
    /**
     *
     * @dataProvider validUnityVersions
     */
    public function testCreateEditorInstallation(string $version): void {
        $hub = UnityHub::getInstance();
        if (! $hub->isInstalled()) {
            $this->markTestSkipped('Please provide a valid Unity Hub installation.');
        }
        
        $this->assertSame(['install', '--version', $version, '--changeset', $hub->inventChangeset($version)], $hub->createEditorInstallation($version));
    }
    
    /** @return iterable<string, array{string}> */
    public function validUnityVersions(): iterable {
        yield '2019.4.17f1' => [
            '2019.4.17f1'
        ];
        yield '2022.2.0a12' => [
            '2022.2.0a12'
        ];
        yield '2022.2.0b1' => [
            '2022.2.0b1'
        ];
        yield '6000.0.40f1' => [
            '6000.0.40f1'
        ];
    }
    
    const VALID_LICENSE_DIRECTORY = __DIR__ . '/../test-files/ValidLicenses';
    
    public function testFindLicenses(): void {
        $licenseFolder = self::VALID_LICENSE_DIRECTORY;
        $licenseFile = realpath(self::VALID_LICENSE_DIRECTORY . DIRECTORY_SEPARATOR . 'Unity_v2022.x.ulf');
        
        $hub = UnityHub::getInstance();
        if (! $hub->isInstalled()) {
            $this->markTestSkipped('Please provide a valid Unity Hub installation.');
        }
        
        UnityHub::addLicenseFolder($licenseFolder);
        
        $this->assertEquals([
            $licenseFile
        ], iterator_to_array($hub->findLicenses('2022.1.4')));
    }
    
    const VALID_PACKAGE_DIRECTORY = __DIR__ . '/../test-files/ValidPackage';
    
    public function testFindPackage(): void {
        $packageFolder = self::VALID_PACKAGE_DIRECTORY;
        
        $hub = UnityHub::getInstance();
        if (! $hub->isInstalled()) {
            $this->markTestSkipped('Please provide a valid Unity Hub installation.');
        }
        
        $package = $hub->findPackage($packageFolder);
        
        $this->assertNotNull($package, "Failed to find package!");
    }
    
    /**
     * @runInSeparateProcess
     * @dataProvider editorVersions
     */
    public function testInventStableEditorVersion(string $requestedVersion, bool $highest, string $expectedVersion): void {
        UnityHub::setHubLocator(new LocateHubNull());
        $hub = UnityHub::getInstance();
        $releaseApi = new \ReflectionProperty($hub, 'releaseApi');
        $releaseApi->setValue($hub, new UnityReleaseApi(static fn(): string => '{"total":0,"results":[]}'));
        $changesets = new \ReflectionProperty($hub, 'changesets');
        $changesets->setValue($hub, array_fill_keys([
            '2022.3.10f1',
            '2022.3.20f1',
            '6000.0.40f1',
            '6000.0.60f1',
            '6000.1.12f1',
            '6000.2.0b1'
        ], null));
        
        $actualVersion = $hub->inventStableEditorVersion($requestedVersion, $highest);
        
        $this->assertEquals($expectedVersion, $actualVersion);
    }
    
    /**
     * @runInSeparateProcess
     */
    public function testInventChangesetUsesExactReleaseApiResult(): void {
        $hub = UnityHub::getInstance();
        $changesets = new \ReflectionProperty($hub, 'changesets');
        $changesets->setValue($hub, []);
        $releaseApi = new \ReflectionProperty($hub, 'releaseApi');
        $releaseApi->setValue($hub, new UnityReleaseApi(static fn(): string => json_encode([
            'total' => 2,
            'results' => [
                [
                    'version' => '2019.4.41f1',
                    'shortRevision' => 'fb553f8fdd6c'
                ],
                [
                    'version' => '2019.4.41f2',
                    'shortRevision' => '6b23d448b533'
                ]
            ]
        ], JSON_THROW_ON_ERROR)));
        
        $this->assertSame('6b23d448b533', $hub->inventChangeset('2019.4.41f2'));
    }
    
    /**
     * @runInSeparateProcess
     */
    public function testInventStableEditorVersionIncludesReleaseApiResults(): void {
        UnityHub::setHubLocator(new LocateHubNull());
        $hub = UnityHub::getInstance();
        $changesets = new \ReflectionProperty($hub, 'changesets');
        $changesets->setValue($hub, [
            '2019.4.40f1' => null
        ]);
        $releaseApi = new \ReflectionProperty($hub, 'releaseApi');
        $releaseApi->setValue($hub, new UnityReleaseApi(static fn(): string => json_encode([
            'total' => 1,
            'results' => [
                [
                    'version' => '2019.4.41f2',
                    'shortRevision' => '6b23d448b533'
                ]
            ]
        ], JSON_THROW_ON_ERROR)));
        
        $this->assertSame('2019.4.41f2', $hub->inventStableEditorVersion('2019', true));
    }
    
    /** @runInSeparateProcess */
    public function testInventStableEditorVersionUsesCliReleasesWithTargetedFallback(): void {
        $directory = temp_dir('unity-cli-releases');
        $this->configureDiscoveryCli($directory, ['cli' => [
            'releases' => json_encode(['success' => true, 'data' => [
                ['version' => '7000.0.0a22', 'stream' => 'ALPHA', 'revisionHash' => null],
                ['version' => '6000.7.0b11', 'stream' => 'BETA', 'revisionHash' => null],
                ['version' => '6000.5.3f1', 'stream' => 'SUPPORTED', 'revisionHash' => null],
                ['version' => '2022.3.76f1', 'stream' => 'LTS', 'revisionHash' => null],
                ['version' => '2022.3.62f3', 'stream' => 'LTS', 'revisionHash' => null],
                ['version' => '6000.4.1f1', 'stream' => 'SUPPORTED', 'revisionHash' => 'aabbcc112233']
            ]], JSON_THROW_ON_ERROR)
        ]]);
        
        $hub = new UnityHub();
        $requests = [];
        $releaseApi = new \ReflectionProperty($hub, 'releaseApi');
        $releaseApi->setValue($hub, new UnityReleaseApi(static function (string $url) use (&$requests): string {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $requests[] = $query['version'];
            $results = match ($query['version']) {
                '6000.5.3f1' => [['version' => '6000.5.3f1', 'shortRevision' => 'ffeedd445566']],
                '2022.3' => [['version' => '2022.3.62f3', 'shortRevision' => '96770f904ca7']],
                '2019.4' => [['version' => '2019.4.41f2', 'shortRevision' => '6b23d448b533']],
                default => []
            };
            return json_encode(['results' => $results], JSON_THROW_ON_ERROR);
        }));
        
        $this->assertSame('6000.4.1f1', $hub->inventStableEditorVersion('6000.4', true));
        $this->assertSame('6000.5.3f1', $hub->inventStableEditorVersion('', true));
        $this->assertSame('aabbcc112233', $hub->inventChangeset('6000.4.1f1'));
        $this->assertSame('ffeedd445566', $hub->inventChangeset('6000.5.3f1'));
        $this->assertSame('2022.3.62f3', $hub->inventStableEditorVersion('2022.3', true));
        $this->assertSame('2019.4.41f2', $hub->inventStableEditorVersion('2019.4', true));
        $this->assertSame(['6000.5.3f1', '2022.3', '2019.4'], $requests);
        $this->assertSame('.', Fixture::read($directory . '/release-probes'));
    }
    
    /** @return iterable<string, array{string, bool, string}> */
    public function editorVersions(): iterable {
        yield 'major' => [
            '6000',
            true,
            '6000.1.12f1'
        ];
        yield 'minor' => [
            '6000.0',
            true,
            '6000.0.60f1'
        ];
        yield 'patch' => [
            '6000.0.40',
            true,
            '6000.0.40f1'
        ];
        yield 'exact' => [
            '6000.0.40f1',
            true,
            '6000.0.40f1'
        ];
        yield 'latest final release' => [
            '2022.3',
            true,
            '2022.3.20f1'
        ];
        yield 'latest overall' => [
            '',
            true,
            '6000.1.12f1'
        ];
        yield 'minimum package version' => [
            '2022.3',
            false,
            '2022.3.10f1'
        ];
    }
}

final class SyntheticHubLocator implements HubLocatorInterface {
    
    public function __construct(private int $exitCode, private ?string $executablePath = null) {
    }
    
    /** @param array<array-key, string> $arguments */
    public function create(array $arguments): Process {
        return new Process([
            PHP_BINARY,
            __DIR__ . '/../test-files/Command/process-output.php',
            (string) $this->exitCode
        ]);
    }
    
    public function exists(): bool {
        return true;
    }
    
    public function getExecutablePath(): ?string {
        return $this->executablePath;
    }
}
