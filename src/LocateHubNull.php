<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use Symfony\Component\Process\Process;
use Symfony\Component\Filesystem\Exception\FileNotFoundException;

/**
 * Null object hub locator used when Unity Hub cannot be discovered.
 *
 * @author Daniel Schulz
 * @since 2022-07-11
 * @internal
 */
final class LocateHubNull implements HubLocatorInterface {
    
    /** @param array<array-key, string> $arguments */
    public function create(array $arguments): Process {
        throw new FileNotFoundException('Unity is not installed!');
    }
    
    public function exists(): bool {
        return false;
    }
    
    public function getExecutablePath(): ?string {
        return null;
    }
}
