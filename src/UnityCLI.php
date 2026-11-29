<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;

/** Runs commands through the Unity CLI bundled with Unity Hub. */
final class UnityCLI {
    
    // Beta 5 fixed installed-editor queries hanging when the release feed was unavailable.
    private const INSTALLED_EDITORS_MINIMUM_VERSION = '0.1.0-beta.5';
    
    private const INSTALL_PATH_MINIMUM_VERSION = '0.1.0-beta.4';
    
    private const EDITOR_INSTALL_MINIMUM_VERSION = '0.1.0-beta.4';
    
    private const MODULE_ADD_MINIMUM_VERSION = '0.1.0-beta.4';
    
    private const PERSONAL_LICENSE_MINIMUM_VERSION = '0.1.0-beta.7';
    
    // Beta 8 fixed releases ignoring the limit.
    private const RELEASES_MINIMUM_VERSION = '0.1.0-beta.8';
    
    private bool $versionProbed = false;
    
    private ?string $version = null;
    
    private function __construct(private readonly string $executable) {
    }
    
    public static function fromHubExecutable(string $hubExecutable): ?self {
        static $instances = [];
        
        $name = PHP_OS_FAMILY === 'Windows' ? 'unity.exe' : 'unity';
        $resources = dirname($hubExecutable) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR;
        
        foreach ([$resources . $name, $resources . 'cli' . DIRECTORY_SEPARATOR . $name] as $executable) {
            $path = realpath($executable);
            if ($path !== false && is_file($path)) {
                return $instances[$path] ??= new self($path);
            }
        }
        
        return null;
    }
    
    public function getVersion(): ?string {
        if (! $this->versionProbed) {
            $this->versionProbed = true;
            
            try {
                $this->version = $this->readVersion();
            } catch (ProcessRuntimeException) {
            }
        }
        
        return $this->version;
    }
    
    private function readVersion(): ?string {
        $process = $this->createProcess(['version', '--format', 'json'], 10);
        if ($process->run() === 0) {
            $version = json_decode($process->getOutput(), true)['data']['version'] ?? null;
            if (is_string($version)) {
                return $version;
            }
        }
        
        // Older releases only support the global version flag.
        $process = $this->createProcess(['--version'], 10);
        return $process->run() === 0 ? trim($process->getOutput()) : null;
    }
    
    public function activatePersonalLicense(): bool {
        if (! $this->supportsVersion(self::PERSONAL_LICENSE_MINIMUM_VERSION)) {
            return false;
        }
        
        $process = $this->createProcess([
            'license',
            'activate',
            '--personal',
            '--accept-eula',
            '--non-interactive'
        ], 120);
        
        try {
            return $process->run() === 0;
        } catch (ProcessRuntimeException) {
            return false;
        }
    }
    
    /** @return array<string, string>|null */
    public function getInstalledEditors(): ?array {
        $data = $this->readJsonData(['editors', '--installed'], self::INSTALLED_EDITORS_MINIMUM_VERSION);
        if (! is_array($data)) {
            return null;
        }
        
        $editors = [];
        foreach ($data as $editor) {
            $version = $editor->version ?? null;
            $path = $editor->location ?? null;
            if (! is_string($version) || $version === '' || ! is_string($path) || $path === '') {
                return null;
            }
            $editors[$version] = $path;
        }
        return $editors;
    }
    
    public function getEditorPath(): ?string {
        $data = $this->readJsonData(['install-path', '--get'], self::INSTALL_PATH_MINIMUM_VERSION);
        $path = $data->path ?? null;
        return is_string($path) && $path !== '' ? $path : null;
    }
    
    /** @return array<string, array{stream: string, revisionHash: string|null}>|null */
    public function getReleases(): ?array {
        $data = $this->readJsonData(['releases', '--limit', '250'], self::RELEASES_MINIMUM_VERSION);
        if (! is_array($data)) {
            return null;
        }
        
        $releases = [];
        foreach ($data as $release) {
            $version = $release->version ?? null;
            $stream = $release->stream ?? null;
            if (! is_string($version) || $version === '' || ! is_string($stream) || $stream === '') {
                return null;
            }
            $revision = $release->revisionHash ?? null;
            $releases[$version] = [
                'stream' => $stream,
                'revisionHash' => is_string($revision) && preg_match('~^[a-f0-9]{12}$~D', $revision) ? $revision : null
            ];
        }
        return $releases;
    }
    
    public function createEditorInstallation(string $version, string $changeset, string ...$modules): ?Process {
        if (! $this->supportsVersion(self::EDITOR_INSTALL_MINIMUM_VERSION)) {
            return null;
        }
        
        $arguments = ['install', $version, '--changeset', $changeset, '--non-interactive'];
        if ($modules !== []) {
            array_push($arguments, '--accept-eula', '--cm', '--module', ...array_values($modules));
        }
        return $this->createProcess($arguments);
    }
    
    public function createModuleAddition(string $version, string ...$modules): ?Process {
        if ($modules === [] || ! $this->supportsVersion(self::MODULE_ADD_MINIMUM_VERSION)) {
            return null;
        }
        
        return $this->createProcess([
            'editors',
            'module',
            'add',
            $version,
            '--child-modules',
            '--accept-eula',
            '--non-interactive',
            '--module',
            ...array_values($modules)
        ]);
    }
    
    public function getHelp(): ?string {
        $output = $this->readOutput(['--help']);
        return $output !== null && trim($output) !== '' ? $output : null;
    }
    
    /** @param list<string> $arguments */
    private function readJsonData(array $arguments, string $minimumVersion): mixed {
        if (! $this->supportsVersion($minimumVersion)) {
            return null;
        }
        
        $output = $this->readOutput([...$arguments, '--format', 'json', '--non-interactive']);
        if ($output === null) {
            return null;
        }
        
        $result = json_decode($output);
        return ($result->success ?? null) === true ? ($result->data ?? null) : null;
    }
    
    private function supportsVersion(string $minimumVersion): bool {
        $version = $this->getVersion();
        return $version !== null && version_compare(explode('+', $version, 2)[0], $minimumVersion, '>=');
    }
    
    /** @param list<string> $arguments */
    private function readOutput(array $arguments): ?string {
        try {
            $process = $this->createProcess($arguments);
            return $process->run() === 0 ? $process->getOutput() : null;
        } catch (ProcessRuntimeException) {
            return null;
        }
    }
    
    /** @param list<string> $arguments */
    private function createProcess(array $arguments, ?int $timeout = null): Process {
        return new Process([$this->executable, ...$arguments], env: ['UNITY_NO_UPDATE_CHECK' => '1'], timeout: $timeout ?? UnityHub::getProcessTimeout());
    }
}
