<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Locates Unity Hub through a configured command line.
 *
 * @author Daniel Schulz
 * @since 2022-06-29
 * @internal
 */
final class LocateHubFromCommand implements HubLocatorInterface {
    
    /** @var list<string> */
    private array $command;
    
    /** @param list<string> $command */
    public function __construct(array $command, private readonly ?string $executable = null) {
        $this->command = $command;
    }
    
    /** @param array<array-key, string> $arguments */
    public function create(array $arguments): Process {
        $arguments = array_merge($this->command, $arguments);
        return new Process($arguments);
    }
    
    public function exists(): bool {
        return true;
    }
    
    public function getExecutablePath(): ?string {
        $command = $this->executable ?? $this->command[0] ?? null;
        if ($command === null) {
            return null;
        }
        
        $isPath = str_contains($command, '/') || (DIRECTORY_SEPARATOR === '\\' && str_contains($command, '\\'));
        $path = $isPath ? $command : (new ExecutableFinder())->find($command);
        return $path !== null && is_file($path) ? (realpath($path) ?: null) : null;
    }
}
