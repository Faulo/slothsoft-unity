<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use InvalidArgumentException;
use Slothsoft\Core\Configuration\ConfigurationField;
use Slothsoft\Core\DOMHelper;
use Slothsoft\Core\FileSystem;
use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Unity\Command\DefaultUnityProcessOutputHandler;
use Slothsoft\Unity\Command\UnityProcessOutputHandlerInterface;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Process-wide facade for Unity Hub discovery, editor installation, and project/package lookup.
 *
 * @author Daniel Schulz
 * @since 2020-12-27
 */
final class UnityHub {
    
    /** @internal */
    public static bool $USE_UNITY_ARCHIVE = false;
    
    private const UNITY_VERSION_HISTORY = 'https://symbolserver.unity3d.com/000Admin/history.txt';
    
    private const UNITY_ARCHIVE_ALL = 'https://unity.com/releases/editor/archive';
    
    private const UNITY_ARCHIVE_FINAL = 'https://unity.com/releases/editor/whats-new/';
    
    private const UNITY_ARCHIVE_BETA = 'https://unity.com/releases/editor/beta/';
    
    private const UNITY_ARCHIVE_ALPHA = 'https://unity.com/releases/editor/alpha/';
    
    /** @internal */
    public static function getInstance(): self {
        static $instance;
        if ($instance === null) {
            $instance = new self();
        }
        return $instance;
    }
    
    /** @var list<string> */
    private static array $licenseFolders = [];
    
    private static ?UnityHubConfig $config = null;
    
    public static function addLicenseFolder(string $folder): void {
        if (! is_dir($folder)) {
            throw new InvalidArgumentException("Folder '$folder' does not exist!");
        }
        self::$licenseFolders[] = $folder;
    }
    
    private static function config(): UnityHubConfig {
        return self::$config ??= new UnityHubConfig();
    }
    
    public static function getConfig(): UnityHubConfig {
        return clone self::config();
    }
    
    public static function setConfig(UnityHubConfig $config): void {
        self::$config = clone $config;
    }
    
    public static function setLoggingEnabled(bool $value): void {
        self::config()->loggingEnabled = $value;
    }
    
    public static function getLoggingEnabled(): bool {
        return self::config()->loggingEnabled;
    }
    
    public static function setThrowOnFailure(bool $value): void {
        self::config()->throwOnFailure = $value;
    }
    
    public static function getThrowOnFailure(): bool {
        return self::config()->throwOnFailure;
    }
    
    public static function getPropagateProcessExitCodes(): bool {
        return self::config()->propagateProcessExitCodes;
    }
    
    public static function setProcessTimeout(int $value): void {
        self::config()->processTimeout = $value;
    }
    
    public static function getProcessTimeout(): int {
        return self::config()->processTimeout;
    }
    
    public static function setProcessOutputHandler(?UnityProcessOutputHandlerInterface $handler): void {
        self::config()->processOutputHandler = $handler;
    }
    
    public static function getProcessOutputHandler(): ?UnityProcessOutputHandlerInterface {
        return self::config()->processOutputHandler;
    }
    
    private static function hubLocator(): ConfigurationField {
        static $field;
        if ($field === null) {
            $field = new ConfigurationField(self::inventHubLocator());
        }
        return $field;
    }
    
    private static function inventHubLocator(): HubLocatorInterface {
        if (PHP_OS === 'WINNT') {
            return new LocateHubFromWindowsRegistry([
                '--',
                '--headless'
            ]);
        }
        if (FileSystem::commandExists('unityhub')) {
            if (FileSystem::commandExists('xvfb-run')) {
                return new LocateHubFromCommand([
                    'xvfb-run',
                    '-a',
                    'unityhub',
                    '--no-sandbox',
                    '--headless'
                ], executable: 'unityhub');
            }
            
            return new LocateHubFromCommand([
                'unityhub',
                '--no-sandbox',
                '--headless'
            ]);
        }
        return new LocateHubNull();
    }
    
    public static function setHubLocator(HubLocatorInterface $value): void {
        self::hubLocator()->setValue($value);
    }
    
    public static function getHubLocator(): HubLocatorInterface {
        return self::hubLocator()->getValue();
    }
    
    /** @internal */
    public function isInstalled(): bool {
        return self::getHubLocator()->exists();
    }
    
    /** @internal */
    public function getCLI(): ?UnityCLI {
        try {
            $hubExecutable = self::getHubLocator()->getExecutablePath();
            return $hubExecutable === null ? null : UnityCLI::fromHubExecutable($hubExecutable);
        } catch (ProcessRuntimeException) {
            return null;
        }
    }
    
    /** @internal */
    public function activatePersonalLicenseThroughCLI(): bool {
        return $this->getCLI()?->activatePersonalLicense() ?? false;
    }
    
    /** @var array<string, UnityEditor>|null */
    private ?array $editors = null;
    
    private bool $hasLoadedEditorsFromCache = false;
    
    private string $editorPath = '';
    
    /** @var array<string, string|null>|null */
    private ?array $changesets = null;
    
    /** @var array<string, array{stream: string, revisionHash: string|null}>|null */
    private ?array $cliReleases = null;
    
    private ?UnityReleaseApi $releaseApi = null;
    
    /** @var array<string, bool> */
    private array $releaseApiQueries = [];
    
    /** @var resource|null */
    private mixed $fileContext = null;
    
    /** @return resource */
    private function getFileContext(): mixed {
        if ($this->fileContext === null) {
            $this->fileContext = stream_context_create([
                "ssl" => [
                    "verify_peer" => false,
                    "verify_peer_name" => false
                ]
            ]);
        }
        
        return $this->fileContext;
    }
    
    /**
     * @param bool $refresh Query installed Editors even if the list is cached.
     * @return array<string, UnityEditor>
     * @internal
     */
    public function getEditors(bool $refresh = false): array {
        $this->loadEditors(! $refresh);
        return $this->editors ?? [];
    }
    
    private function loadEditors(bool $allowCache): void {
        if ($allowCache and $this->editors !== null) {
            return;
        }
        
        $editors = [];
        foreach ($this->loadInstalledEditors($allowCache) as $version => $path) {
            if (is_file($path)) {
                $editors[$version] = new UnityEditor($this, $version);
                $editors[$version]->setExecutable($path);
            } elseif ($this->hasLoadedEditorsFromCache) {
                // The cached path no longer exists, so query Hub again.
                $this->loadEditors(false);
                return;
            }
        }
        $this->editors = $editors;
    }
    
    /** @return iterable<string, string> */
    private function loadInstalledEditors(bool $allowCache): iterable {
        $editorPaths = $allowCache ? $this->loadInstalledEditorsCache() : null;
        
        if ($editorPaths) {
            $this->hasLoadedEditorsFromCache = true;
            self::logInstalledEditorsCache($editorPaths);
            $paths = json_decode($editorPaths, true);
            if (is_array($paths)) {
                foreach ($paths as $version => $path) {
                    if (is_string($version) && is_string($path)) {
                        yield $version => $path;
                    }
                }
            } else {
                yield from self::parseLegacyInstalledEditors($editorPaths);
            }
            return;
        }
        
        $this->hasLoadedEditorsFromCache = false;
        $editors = $this->getCLI()?->getInstalledEditors();
        if ($editors !== null) {
            $cache = $editors === [] ? '' : json_encode($editors);
            if ($cache !== false) {
                $this->saveInstalledEditorsCache($cache);
            }
            yield from $editors;
            return;
        }
        
        yield from $this->loadLegacyInstalledEditors();
    }
    
    /** @return iterable<string, string> */
    private function loadLegacyInstalledEditors(): iterable {
        $editorPaths = trim($this->execute('editors', '--installed')->getOutput());
        $this->saveInstalledEditorsCache($editorPaths);
        yield from self::parseLegacyInstalledEditors($editorPaths);
    }
    
    /** @return iterable<string, string> */
    private static function parseLegacyInstalledEditors(string $editorPaths): iterable {
        foreach (explode("\n", $editorPaths) as $line) {
            $editor = self::parseInstalledEditor($line);
            if ($editor !== null) {
                yield $editor['version'] => $editor['path'];
            }
        }
    }
    
    private static function logInstalledEditorsCache(string $editorPaths): void {
        if (self::getLoggingEnabled() or UnityEnvironment::isLoggingCache()) {
            fwrite(STDERR, UnityEnvironment::formatCache(self::editorPathCache() . PHP_EOL));
            fwrite(STDERR, UnityEnvironment::formatCache($editorPaths . PHP_EOL));
        }
    }
    
    /** @return array{version: string, path: string}|null */
    private static function parseInstalledEditor(string $line): ?array {
        $line = explode('installed at', $line, 2);
        if (count($line) !== 2) {
            return null;
        }
        
        $version = rtrim(rtrim($line[0]), ", \t");
        $path = trim($line[1]);
        if ($version === '' or $path === '') {
            return null;
        }
        
        return [
            'version' => $version,
            'path' => $path
        ];
    }
    
    private const EDITOR_PATH_CACHE = 'unity-editors-installed.tmp';
    
    private static function editorPathCache(): string {
        return ServerEnvironment::getCacheDirectory() . DIRECTORY_SEPARATOR . self::EDITOR_PATH_CACHE;
    }
    
    private function loadInstalledEditorsCache(): ?string {
        $cache = self::editorPathCache();
        $contents = is_file($cache) ? file_get_contents($cache) : false;
        return $contents === false ? null : $contents;
    }
    
    private function saveInstalledEditorsCache(string $data): void {
        if (is_dir(ServerEnvironment::getCacheDirectory())) {
            file_put_contents(self::editorPathCache(), $data);
            chmod(self::editorPathCache(), 0777);
        }
    }
    
    /** @internal */
    public function getEditorPath(): string {
        $this->loadEditorPath();
        return $this->editorPath;
    }
    
    private function loadEditorPath(): void {
        if ($this->editorPath !== '') {
            return;
        }
        
        $cliPath = $this->getCLI()?->getEditorPath();
        if ($cliPath !== null && ($path = realpath($cliPath)) !== false) {
            $this->editorPath = $path;
            return;
        }
        
        $result = $this->execute('install-path', '--get');
        if ($path = realpath(trim($result->getOutput()))) {
            $this->editorPath = $path;
        }
    }
    
    /** @internal */
    public function getEditorByVersion(string $version): UnityEditor {
        $this->loadEditors(true);
        if (! isset($this->editors[$version]) and $this->hasLoadedEditorsFromCache) {
            $this->loadEditors(false);
        }
        
        if (! isset($this->editors[$version])) {
            $this->editors[$version] = new UnityEditor($this, $version);
        }
        
        return $this->editors[$version];
    }
    
    /** @internal */
    public function installEditor(UnityEditor $editor, string ...$modules): void {
        $version = $editor->version;
        $process = $this->getCLI()?->createEditorInstallation($version, $this->inventChangeset($version), ...array_values($modules));
        if ($process === null) {
            $this->execute(...$this->createEditorInstallation($version, $modules));
        } else {
            self::runUnityProcess($process, self::getPropagateProcessExitCodes());
        }
        
        $path = $this->getEditors(refresh: true)[$version]->executable ?? null;
        if ($path !== null) {
            $editor->setExecutable($path);
        }
    }
    
    /** @internal */
    public function installEditorModule(UnityEditor $editor, string ...$modules): void {
        $process = $this->getCLI()?->createModuleAddition($editor->version, ...$modules);
        if ($process !== null) {
            self::runUnityProcess($process, self::getPropagateProcessExitCodes());
            return;
        }
        
        $process = $this->execute(...$this->createModuleInstallation($editor->version, $modules));
        // Older Hub installers can leave the Android JDK without executable permissions.
        if ($process->isSuccessful() && $editor->executable !== null && FileSystem::commandExists('chmod')) {
            exec('chmod -R 777 ' . escapeshellarg(dirname($editor->executable)));
        }
    }
    
    /**
     * @return iterable<string>
     *
     * @internal
     */
    public function findLicenses(string $editorVersion): iterable {
        foreach (self::$licenseFolders as $folder) {
            foreach (FileSystem::scanDir($folder, FileSystem::SCANDIR_EXCLUDE_DIRS | FileSystem::SCANDIR_REALPATH) as $file) {
                if (is_string($file) and pathinfo($file, PATHINFO_EXTENSION) === 'ulf') {
                    $document = DOMHelper::loadDocument($file);
                    $xpath = DOMHelper::loadXPath($document);
                    if ($licenseVersion = $xpath->evaluate('string(//ClientProvidedVersion/@Value)')) {
                        if (substr($licenseVersion, 0, 4) === substr($editorVersion, 0, 4)) {
                            yield $file;
                        }
                    }
                }
            }
        }
    }
    
    /** @internal */
    public function prepareLicense(string $licenseFile): void {
        assert(is_file($licenseFile));
        foreach (self::$licenseFolders as $folder) {
            $targetFile = $folder . DIRECTORY_SEPARATOR . basename($licenseFile);
            copy($licenseFile, $targetFile);
            chmod($targetFile, 0777);
        }
    }
    
    /**
     * @param array<array-key, string> $modules
     * @return list<string>
     * @internal
     */
    public function createEditorInstallation(string $version, array $modules = []): array {
        assert($version !== '');
        
        $changeset = $this->inventChangeset($version);
        
        $args = [
            'install',
            '--version',
            $version,
            '--changeset',
            $changeset
        ];
        
        if (count($modules)) {
            $args[] = '--childModules';
            foreach ($modules as $module) {
                $args[] = '--module';
                $args[] = $module;
            }
        }
        
        return $args;
    }
    
    /** @internal */
    public function inventStableEditorVersion(string $minVersion, bool $highest = false): string {
        $maxVersion = $highest ? $this->findLatestCliEditorVersion(trim($minVersion)) : null;
        if ($maxVersion === null && (! $highest || ! $this->loadChangesetsFromReleaseApi(trim($minVersion)))) {
            $this->loadChangesets();
        }
        foreach (array_keys($this->changesets ?? []) as $version) {
            $matches = $highest ? self::matchesEditorVersion($version, $minVersion) : version_compare($version, $minVersion, '>=');
            if ($matches) {
                $operator = $highest ? '>' : '<';
                if ($maxVersion === null or version_compare($version, $maxVersion, $operator)) {
                    $maxVersion = $version;
                }
            }
        }
        if ($maxVersion === null and trim($minVersion) !== '') {
            $version = explode('.', trim($minVersion));
            if (count($version) <= 3) {
                $version[1] ??= '0';
                $version[2] ??= '0f1';
                $maxVersion = implode('.', $version);
            }
        }
        if ($maxVersion === null) {
            throw ExecutionError::Error('AssertEditorVersion', "Failed to find editor that satisfies mininum version requirement '$minVersion'!");
        }
        return $maxVersion;
    }
    
    private function findLatestCliEditorVersion(string $requestedVersion): ?string {
        $this->cliReleases ??= $this->getCLI()?->getReleases() ?? [];
        $latest = null;
        foreach ($this->cliReleases as $version => $release) {
            if (($version === $requestedVersion || in_array($release['stream'], ['LTS', 'SUPPORTED', 'TECH'], true))
                && self::matchesEditorVersion($version, $requestedVersion)
                && ($latest === null || version_compare($version, $latest, '>'))) {
                $latest = $version;
            }
        }
        
        // The CLI catalog gives public and extended-support releases the same LTS stream.
        return $latest !== null && $this->cliReleases[$latest]['stream'] !== 'LTS' ? $latest : null;
    }
    
    private static function matchesEditorVersion(string $version, string $requestedVersion): bool {
        $requestedVersion = trim($requestedVersion);
        if ($requestedVersion === '') {
            return str_contains($version, 'f');
        }
        if (preg_match('~^\d+(?:\.\d+){0,2}$~', $requestedVersion)) {
            return preg_match('~^' . preg_quote($requestedVersion, '~') . '[.f]~', $version) === 1 and str_contains($version, 'f');
        }
        return $version === $requestedVersion;
    }
    
    /** @var array<string, string> */
    private array $customChangesets = [];
    
    /** @internal */
    public function registerChangeset(string $version, string $changeset): void {
        $this->customChangesets[$version] = $changeset;
    }
    
    /** @internal */
    public function inventChangeset(string $version): string {
        if (isset($this->customChangesets[$version])) {
            return $this->customChangesets[$version];
        }
        
        if (isset($this->changesets[$version])) {
            return $this->changesets[$version];
        }
        
        if (isset($this->cliReleases[$version]['revisionHash'])) {
            return $this->cliReleases[$version]['revisionHash'];
        }
        
        $this->loadChangesetsFromReleaseApi($version);
        
        if (isset($this->changesets[$version])) {
            return $this->changesets[$version];
        }
        
        $this->loadChangesets();
        
        if (isset($this->changesets[$version])) {
            return $this->changesets[$version];
        }
        
        if (str_contains($version, 'f')) {
            $this->loadChangesetsFromUrl(self::UNITY_ARCHIVE_FINAL . preg_replace('~f.*~', '', $version));
            
            if (isset($this->changesets[$version])) {
                return $this->changesets[$version];
            }
        }
        
        if (str_contains($version, 'b')) {
            $this->loadChangesetsFromUrl(self::UNITY_ARCHIVE_BETA . $version);
            
            if (isset($this->changesets[$version])) {
                return $this->changesets[$version];
            }
        }
        
        if (str_contains($version, 'b')) {
            $this->loadChangesetsFromUrl(self::UNITY_ARCHIVE_BETA . $version);
            
            if (isset($this->changesets[$version])) {
                return $this->changesets[$version];
            }
        }
        
        if (str_contains($version, 'a')) {
            $this->loadChangesetsFromUrl(self::UNITY_ARCHIVE_ALPHA . $version);
            
            if (isset($this->changesets[$version])) {
                return $this->changesets[$version];
            }
        }
        
        throw ExecutionError::Error('AssertEditorChangeset', "Failed to determine changeset ID for Unity version '$version'!");
    }
    
    /**
     * @param array<array-key, string> $modules
     * @return list<string>
     * @internal
     */
    public function createModuleInstallation(string $version, array $modules = []): array {
        assert($version !== '');
        
        $args = [
            'install-modules',
            '--version',
            $version,
            '--childModules'
        ];
        foreach ($modules as $module) {
            $args[] = '--module';
            $args[] = $module;
        }
        return $args;
    }
    
    /** @internal */
    public function execute(string ...$arguments): Process {
        assert($this->isInstalled());
        
        $process = self::getHubLocator()->create($arguments);
        
        self::runUnityProcess($process, self::getPropagateProcessExitCodes());
        
        return $process;
    }
    
    /** @internal */
    public static function runUnityProcess(Process $process, bool $validateExitCode = true): void {
        $outputHandler = self::getProcessOutputHandler() ?? new DefaultUnityProcessOutputHandler();
        $outputHandler->onProcessStarted($process);
        
        $process->setTimeout(self::getProcessTimeout());
        
        try {
            $process->run(function (string $type, string $data) use ($outputHandler): void {
                if ($type === Process::OUT) {
                    $outputHandler->onStandardOutput($data);
                } else {
                    $outputHandler->onErrorOutput($data);
                }
            });
        } catch (Throwable $e) {
            throw ExecutionError::Exception($e, $process);
        } finally {
            $outputHandler->onProcessFinished($process);
        }
        
        if ($validateExitCode and $process->getExitCode() !== 0) {
            $code = json_encode($process->getExitCode());
            $text = $process->getExitCodeText();
            throw ExecutionError::Error("AssertExitCode", "Process finished with exit code '$code': $text.", $process);
        }
    }
    
    private function loadChangesets(): void {
        if ($this->changesets === null) {
            $this->changesets = [];
            
            $this->loadVersionsFromUrl(self::UNITY_VERSION_HISTORY);
            
            if (self::$USE_UNITY_ARCHIVE) {
                $this->loadChangesetsFromUrl(self::UNITY_ARCHIVE_ALL);
            }
        }
    }
    
    private function loadChangesetsFromReleaseApi(string $requestedVersion): bool {
        if (array_key_exists($requestedVersion, $this->releaseApiQueries)) {
            return $this->releaseApiQueries[$requestedVersion];
        }
        
        $this->releaseApi ??= new UnityReleaseApi();
        try {
            $releases = $this->releaseApi->find($requestedVersion);
        } catch (Throwable) {
            $releases = [];
        }
        
        $matchingReleases = [];
        foreach ($releases as $version => $changeset) {
            if (self::matchesEditorVersion($version, $requestedVersion)) {
                $matchingReleases[$version] = $changeset;
            }
        }
        $this->releaseApiQueries[$requestedVersion] = $matchingReleases !== [];
        if ($matchingReleases !== []) {
            $this->changesets ??= [];
            $this->changesets = array_replace($this->changesets, $matchingReleases);
        }
        return $this->releaseApiQueries[$requestedVersion];
    }
    
    private function loadChangesetsFromUrl(string $url): void {
        if ($html = file_get_contents($url, false, $this->getFileContext())) {
            $matches = [];
            $count = preg_match_all('~unityhub://([^/]+)/([a-f0-9]{12})~', $html, $matches, PREG_SET_ORDER);
            if ($count) {
                foreach ($matches as $match) {
                    $version = $match[1];
                    $changeset = $match[2];
                    $this->changesets[$version] = $changeset;
                }
                return;
            }
        }
        
        // legacy website
        $document = @DOMHelper::loadDocument($url, true);
        $xpath = DOMHelper::loadXPath($document);
        foreach ($xpath->evaluate('//a[starts-with(@href, "unityhub")]') as $node) {
            // unityhub://2019.4.17f1/667c8606c536
            $href = $node->getAttribute('href');
            $version = parse_url($href, PHP_URL_HOST);
            $changeset = parse_url($href, PHP_URL_PATH);
            
            if (is_string($version) and is_string($changeset)) {
                $this->changesets[$version] = substr($changeset, 1);
            }
        }
    }
    
    private function loadVersionsFromUrl(string $url): void {
        if (($handle = fopen($url, "r", false, $this->getFileContext())) !== false) {
            while (($data = fgetcsv($handle)) !== false) {
                $version = $data[6] ?? '';
                if ($version !== '') {
                    $this->changesets[$version] = null;
                }
            }
            fclose($handle);
        }
    }
    
    /** @internal */
    public function findProject(string $projectPath, bool $includeSubdirectories = false): ?UnityProject {
        if ($info = UnityProjectInfo::find($projectPath, $includeSubdirectories)) {
            if ($info->editorChangeset !== null) {
                $this->registerChangeset($info->editorVersion, $info->editorChangeset);
            }
            return new UnityProject($info, $this);
        }
        return null;
    }
    
    /** @internal */
    public function findPackage(string $projectPath, bool $includeSubdirectories = false): ?UnityPackage {
        if ($info = UnityPackageInfo::find($projectPath, $includeSubdirectories)) {
            $editorVersion = $this->inventStableEditorVersion($info->getMinEditorVersion());
            $editor = $this->getEditorByVersion($editorVersion);
            return new UnityPackage($info, $editor);
        }
        return null;
    }
}
