<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use DirectoryTree\ImapEngine\Collections\ResponseCollection;
use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionFailedException;

/** @internal */
final class MailboxConnection extends ImapConnection {
    
    public function __construct(bool $validateCertificate) {
        parent::__construct(new class ($validateCertificate) extends ImapStream {
            
            public function __construct(private readonly bool $validateCertificate) {
            }
            
            /** @param array<string, array<string, mixed>> $options */
            public function open(string $transport, string $host, int $port, int $timeout, array $options = []): bool {
                // STARTTLS negotiates on a TCP stream and uses the same certificate policy as implicit TLS.
                $options['ssl'] = [
                    'verify_peer' => $this->validateCertificate,
                    'verify_peer_name' => $this->validateCertificate,
                    'peer_name' => trim($host, '[]')
                ];
                parent::open($transport, $host, $port, $timeout, $options);
                if (! $this->setTimeout($timeout)) {
                    throw new ImapConnectionFailedException('Unable to set IMAP read timeout.');
                }
                return true;
            }
            
            public function setSocketSetCrypto(bool $enabled, ?int $method): bool|int {
                return @parent::setSocketSetCrypto($enabled, $method);
            }
        });
    }
    
    /**
     * @param array<string, mixed> $options
     * @throws ImapConnectionFailedException
     */
    public function connect(string $host, ?int $port = null, array $options = []): void {
        $opportunisticTls = ($options['encryption'] ?? '') === 'auto';
        if ($opportunisticTls) {
            $options['encryption'] = 'tcp';
        }
        parent::connect($host, $port, $options);
        
        if ($opportunisticTls) {
            foreach ($this->capability()->tokensAfter(2) as $capability) {
                if ($capability->is('STARTTLS')) {
                    $this->startTls();
                    break;
                }
            }
        }
    }
    
    public function select(string $folder = 'INBOX'): ResponseCollection {
        return $this->examine($folder);
    }
}
