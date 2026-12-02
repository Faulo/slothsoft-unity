<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use Symfony\Component\Process\Process;

/**
 * Creates Unity Hub processes for a concrete platform or discovery strategy.
 *
 * @author Daniel Schulz
 * @since 2022-06-29
 */
interface HubLocatorInterface {
    
    /** @param array<array-key, string> $arguments */
    public function create(array $arguments): Process;
    
    public function exists(): bool;
    
    /** Returns the Hub executable path for bundled CLI discovery, or null when unavailable. */
    public function getExecutablePath(): ?string;
}
