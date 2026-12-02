<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\Exceptions\Exception as ImapException;
use DirectoryTree\ImapEngine\Folder;
use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\MessageQuery;
use Exception;
use SensitiveParameter;

/**
 * Reads verification codes from an IMAP mailbox for external service logins.
 *
 * @author Daniel Schulz
 * @since 2025-04-21
 * @internal
 */
final class MailboxAccess {
    
    public const ENV_EMAIL_USR = 'EMAIL_CREDENTIALS_USR';
    
    public const ENV_EMAIL_PSW = 'EMAIL_CREDENTIALS_PSW';
    
    public static function hasCredentials(): bool {
        return getenv(self::ENV_EMAIL_USR) and getenv(self::ENV_EMAIL_PSW);
    }
    
    /** @var array<string, string> */
    private static array $imapHosts = [
        'gmail.de' => 'imap.gmail.com',
        'gmail.com' => 'imap.gmail.com',
        'outlook.com' => 'imap-mail.outlook.com',
        'gmx.de' => 'imap.gmx.net',
        'web.de' => 'imap.web.de'
    ];
    
    private const IMAP_PORT = 993;
    
    private const IMAP_TIMEOUT_SECONDS = 15;
    
    private static function getServer(string $email): string {
        $email = explode('@', $email, 2);
        $domain = $email[1] ?? 'unknown';
        $imapHost = self::$imapHosts[$domain] ?? "imap.$domain";
        return sprintf('{%s:%d/imap/ssl}INBOX', $imapHost, self::IMAP_PORT);
    }
    
    /** @var array{host: string, port: int, encryption: string, validate_cert: bool, timeout: int, username: string, password: string} */
    private array $config;
    
    private string $folder;
    
    /** @throws Exception If credentials are missing or the server path is invalid. */
    public function __construct(#[SensitiveParameter] ?string $userMail = null, #[SensitiveParameter] ?string $userPassword = null, ?string $userServer = null) {
        $userMail ??= (string) getenv(self::ENV_EMAIL_USR);
        if ($userMail === '') {
            throw new Exception(self::class . ' requires the environment variable "' . MailboxAccess::ENV_EMAIL_USR . '" to be set.');
        }
        
        $userPassword ??= (string) getenv(self::ENV_EMAIL_PSW);
        if ($userPassword === '') {
            throw new Exception(self::class . ' requires the environment variable "' . MailboxAccess::ENV_EMAIL_PSW . '" to be set.');
        }
        
        $userServer ??= self::getServer($userMail);
        if ($userServer === '') {
            throw new Exception(self::class . ' failed to determine the IMAP path.');
        }
        
        if (! preg_match('~\A\{(?<host>\[[0-9a-f:.]+]|[a-z0-9_.-]+)(?::(?<port>[0-9]{1,5}))?(?<options>(?:/[^/}\r\n\x00]+)*)}(?<folder>[^\r\n\x00]*)\z~i', $userServer, $server)) {
            throw new Exception('Invalid IMAP server or mailbox path.');
        }
        
        $options = array_slice(explode('/', strtolower($server['options'])), 1);
        if (array_diff($options, ['imap', 'ssl', 'tls', 'notls', 'validate-cert', 'novalidate-cert', 'readonly', 'norsh'])) {
            throw new Exception('Unsupported IMAP server option.');
        }
        
        $encryption = match (true) {
            in_array('ssl', $options, true) => 'tls',
            in_array('tls', $options, true) => 'starttls',
            in_array('notls', $options, true) => 'tcp',
            default => 'auto'
        };
        $port = $server['port'] === '' ? ($encryption === 'tls' ? self::IMAP_PORT : 143) : (int) $server['port'];
        if ($port < 1 or $port > 65535) {
            throw new Exception('Invalid IMAP server port.');
        }
        
        $this->folder = $server['folder'] === '' ? 'INBOX' : $server['folder'];
        $this->config = [
            'host' => $server['host'],
            'port' => $port,
            'encryption' => $encryption,
            'validate_cert' => ! in_array('novalidate-cert', $options, true),
            'timeout' => self::IMAP_TIMEOUT_SECONDS,
            'username' => $userMail,
            'password' => $userPassword
        ];
    }
    
    /** @throws Exception If the mailbox cannot be read or a message has an invalid date. */
    public function retrieveLatestBy(string $from, DateTimeImmutable $since, DateInterval $range, string $pattern): ?string {
        return $this->readMailbox(fn(Folder $folder): ?string => $this->findCode($folder, $from, $since, $range, $pattern));
    }
    
    /** @throws Exception If the mailbox cannot be read or a message has an invalid date. */
    public function waitForLatestBy(string $from, DateTimeImmutable $since, DateInterval $range, string $pattern): ?string {
        $timeout = $since->add($range);
        sleep(10);
        
        return $this->readMailbox(function (Folder $folder) use ($from, $since, $range, $pattern, $timeout): ?string {
            while (true) {
                if ($code = $this->findCode($folder, $from, $since, $range, $pattern)) {
                    return $code;
                }
                if (new DateTimeImmutable() >= $timeout) {
                    return null;
                }
                sleep(10);
            }
        });
    }
    
    /**
     * @param Closure(Folder): ?string $read
     * @throws Exception
     */
    private function readMailbox(Closure $read): ?string {
        $connection = new MailboxConnection($this->config['validate_cert']);
        $mailbox = new Mailbox($this->config);
        try {
            $mailbox->connect($connection);
            return $read(new Folder($mailbox, $this->folder));
        } catch (ImapException) {
            // IMAP errors can include server replies or message content.
            throw new Exception('Unable to read the verification mailbox.');
        } finally {
            if ($connection->connected()) {
                $mailbox->disconnect();
                $connection->disconnect();
            }
        }
    }
    
    /** @throws Exception If a message has an invalid date. */
    private function findCode(Folder $folder, string $from, DateTimeImmutable $since, DateInterval $range, string $pattern): ?string {
        $query = (new ImapQueryBuilder())->from($from)
            ->since($since)
            ->before($since->add(new DateInterval('P2D')));
        $messages = (new MessageQuery($folder, $query))->newest()
            ->leaveUnread()
            ->withHeaders()
            ->withBody()
            ->lazy(1);
        $end = $since->add($range);
        
        foreach ($messages as $mail) {
            $date = trim($mail->header('Date')?->getRawValue() ?? '');
            try {
                // Preserve the legacy client's fallback for messages without a Date header.
                $mailDate = new DateTimeImmutable($date === '' ? date(DATE_RFC3339) : $date);
            } catch (Exception) {
                throw new Exception('Verification email has an invalid Date header.');
            }
            
            if ($mailDate < $since or $mailDate > $end) {
                continue;
            }
            
            $body = $mail->parse();
            $text = '';
            $partCount = $body->getTextPartCount();
            for ($part = 0; $part < $partCount; $part++) {
                $text .= trim($body->getTextContent($part) ?? '');
            }
            if (preg_match($pattern, $text, $match)) {
                return $match[1];
            }
        }
        
        return null;
    }
}
