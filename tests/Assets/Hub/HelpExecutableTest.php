<?php
declare(strict_types = 1);

namespace Slothsoft\Unity\Assets\Hub;

use PHPUnit\Framework\TestCase;
use Slothsoft\Farah\FarahUrl\FarahUrl;
use Slothsoft\Farah\Module\Module;
use Slothsoft\Unity\Command\SymfonyProcessOutputHandler;
use Slothsoft\Unity\LocateHubFromCommand;
use Slothsoft\Unity\LocateHubNull;
use Slothsoft\Unity\UnityHub;
use Symfony\Component\Console\Output\NullOutput;

/**
 * HelpExecutableTest
 *
 * @see HelpExecutable
 */
final class HelpExecutableTest extends TestCase {
    
    /**
     *
     * @test
     */
    public function testClassExists(): void {
        $this->assertTrue(class_exists(HelpExecutable::class), "Failed to load class 'Slothsoft\Unity\Assets\Hub\HelpExecutable'!");
    }
    
    /**
     * @runInSeparateProcess
     * @dataProvider cliAvailability
     */
    public function testHelpUsesBundledCliWithLegacyFallback(?bool $cliWorks): void {
        $directory = temp_dir('unity-help-test');
        $hubExecutable = $directory . '/Unity Hub';
        $this->assertTrue(touch($hubExecutable));
        UnityHub::setHubLocator(new LocateHubFromCommand([PHP_BINARY, '-r', 'echo "Legacy Hub help\n";', '--'], executable: $hubExecutable));
        $output = new NullOutput();
        UnityHub::setProcessOutputHandler(new SymfonyProcessOutputHandler($output, $output));
        
        if ($cliWorks !== null) {
            $resources = $directory . '/resources';
            $this->assertTrue(mkdir($resources));
            $cli = $resources . (PHP_OS_FAMILY === 'Windows' ? '/unity.exe' : '/unity');
            if ($cliWorks) {
                $this->assertTrue(copy(PHP_BINARY, $cli));
                if (PHP_OS_FAMILY === 'Windows') {
                    $path = dirname(PHP_BINARY) . PATH_SEPARATOR . getenv('PATH');
                    putenv('PATH=' . $path);
                    $_ENV['PATH'] = $path;
                    $_SERVER['PATH'] = $path;
                } else {
                    chmod($cli, 0755);
                }
            } elseif (PHP_OS_FAMILY === 'Windows') {
                $this->assertTrue(copy(getenv('WINDIR') . '/System32/where.exe', $cli));
            } else {
                file_put_contents($cli, "#!/bin/sh\nexit 2\n");
                chmod($cli, 0755);
            }
        }
        
        $help = $this->resolveHelp();
        if ($cliWorks) {
            $this->assertStringContainsString('No configuration (ini) files will be used', $help);
        } else {
            $this->assertSame("Legacy Hub help\n", $help);
        }
    }
    
    /** @return array<string, array{?bool}> */
    public static function cliAvailability(): array {
        return [
            'bundled CLI' => [true],
            'old Hub' => [null],
            'bundled CLI returns an error' => [false]
        ];
    }
    
    /** @runInSeparateProcess */
    public function testHelpReportsMissingHub(): void {
        UnityHub::setHubLocator(new LocateHubNull());
        $this->assertSame('Unity Hub is not installed!', $this->resolveHelp());
    }
    
    private function resolveHelp(): string {
        $url = FarahUrl::createFromComponents('slothsoft@unity', '/hub/help');
        $result = Module::resolveToResult($url);
        $this->assertSame('help.txt', $result->lookupFileName());
        $this->assertSame('text/plain', $result->lookupMimeType());
        return $result->lookupStringWriter()->toString();
    }
}
