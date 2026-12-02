<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use Symfony\Component\Process\Process;

/**
 * Locates Unity Hub from the Windows registry.
 *
 * @author Daniel Schulz
 * @since 2022-01-03
 * @internal
 */
final class LocateHubFromWindowsRegistry implements HubLocatorInterface {
    
    private const REG_HUB_COMMAND = 'REG QUERY %s /v %s';
    
    private const REG_HUB_KEY = 'HKEY_LOCAL_MACHINE\\SOFTWARE\\Unity Technologies\\Hub';
    
    private const REG_HUB_VALUE = 'InstallLocation';
    
    private const HUB_EXECUTABLE = 'Unity Hub.exe';
    
    private string $file = '';
    
    private bool $exists = false;
    
    /** @var list<string> */
    private array $command;
    
    /** @param list<string> $command */
    public function __construct(array $command) {
        $this->command = $command;
    }
    
    /** @param array<array-key, string> $arguments */
    public function create(array $arguments): Process {
        $this->init();
        $arguments = array_merge([
            $this->file
        ], $this->command, $arguments);
        return new Process($arguments);
    }
    
    public function exists(): bool {
        $this->init();
        return $this->exists;
    }
    
    public function getExecutablePath(): ?string {
        return $this->exists() ? $this->file : null;
    }
    
    private function init(): void {
        if ($this->exists) {
            return;
        }
        $command = sprintf(self::REG_HUB_COMMAND, escapeshellarg(self::REG_HUB_KEY), escapeshellarg(self::REG_HUB_VALUE));
        $process = Process::fromShellCommandline($command);
        $process->run();
        $output = $process->getOutput();
        $output = explode('REG_SZ', $output, 2);
        if (count($output) !== 2) {
            return;
        }
        $this->file = trim($output[1]) . DIRECTORY_SEPARATOR . self::HUB_EXECUTABLE;
        if ($file = realpath($this->file)) {
            $this->file = $file;
            $this->exists = true;
        }
    }
}
