<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;

/** Runs commands through the Unity CLI bundled with Unity Hub. */
final class UnityCLI {
    
    private function __construct(private readonly string $executable, public readonly string $version) {
    }
    
    public static function fromHubExecutable(string $hubExecutable): ?self {
        $name = PHP_OS_FAMILY === 'Windows' ? 'unity.exe' : 'unity';
        $resources = dirname($hubExecutable) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR;
        
        foreach ([$resources . $name, $resources . 'cli' . DIRECTORY_SEPARATOR . $name] as $executable) {
            if (! is_file($executable)) {
                continue;
            }
            
            try {
                $version = self::readVersion($executable);
            } catch (ProcessRuntimeException) {
                continue;
            }
            
            // Hub 3 ships prereleases from the Unity CLI 1.x line.
            if ($version !== null && preg_match('~\A1\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?\z~', $version)) {
                return new self($executable, $version);
            }
        }
        
        return null;
    }
    
    private static function readVersion(string $executable): ?string {
        $process = self::createProcess($executable, ['version', '--format', 'json'], 10);
        if ($process->run() === 0) {
            $version = json_decode($process->getOutput(), true)['data']['version'] ?? null;
            if (is_string($version)) {
                return $version;
            }
        }
        
        // Older 1.x prereleases only support the global version flag.
        $process = self::createProcess($executable, ['--version'], 10);
        return $process->run() === 0 ? trim($process->getOutput()) : null;
    }
    
    public function activatePersonalLicense(): bool {
        $process = self::createProcess($this->executable, [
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
    private static function createProcess(string $executable, array $arguments, int $timeout): Process {
        return new Process([$executable, ...$arguments], env: ['UNITY_NO_UPDATE_CHECK' => '1'], timeout: $timeout);
    }
}
