<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;

/** Runs commands through the Unity CLI bundled with Unity Hub. */
final class UnityCLI {
    
    private const PERSONAL_LICENSE_MINIMUM_VERSION = '0.1.0-beta.7';
    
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
        $version = $this->getVersion();
        if ($version === null || version_compare(explode('+', $version, 2)[0], self::PERSONAL_LICENSE_MINIMUM_VERSION, '<')) {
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
    
    /** @param list<string> $arguments */
    private function createProcess(array $arguments, int $timeout): Process {
        return new Process([$this->executable, ...$arguments], env: ['UNITY_NO_UPDATE_CHECK' => '1'], timeout: $timeout);
    }
}
