<?php
declare(strict_types = 1);

namespace Slothsoft\Unity\Assets\Hub;

use Slothsoft\Core\IO\Writable\Delegates\ChunkWriterFromChunksDelegate;
use Slothsoft\Farah\FarahUrl\FarahUrlArguments;
use Slothsoft\Farah\Module\Asset\AssetInterface;
use Slothsoft\Farah\Module\Asset\ExecutableBuilderStrategy\ExecutableBuilderStrategyInterface;
use Slothsoft\Farah\Module\Executable\ExecutableStrategies;
use Slothsoft\Farah\Module\Executable\ResultBuilderStrategy\ChunkWriterResultBuilder;
use Slothsoft\Unity\UnityHub;
use Generator;

/**
 * Exposes Unity CLI or Unity Hub help output as a Farah executable asset.
 *
 * @author Daniel Schulz
 * @since 2020-12-27
 * @internal
 */
final class HelpExecutable implements ExecutableBuilderStrategyInterface {
    
    public function buildExecutableStrategies(AssetInterface $context, FarahUrlArguments $args): ExecutableStrategies {
        $delegate = function (): Generator {
            $hub = UnityHub::getInstance();
            $help = $hub->getCLI()?->getHelp();
            if ($help !== null) {
                yield $help;
            } elseif ($hub->isInstalled()) {
                yield $hub->execute('help')->getOutput();
            } else {
                yield 'Unity Hub is not installed!';
            }
        };
        $writer = new ChunkWriterFromChunksDelegate($delegate);
        $resultBuilder = new ChunkWriterResultBuilder($writer, "help.txt", true);
        return new ExecutableStrategies($resultBuilder);
    }
}
