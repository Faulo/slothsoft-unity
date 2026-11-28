<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use DateInterval;
use DateTimeImmutable;
use Exception;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class MailboxProtocolTest extends TestCase {
    
    private const SENDER = 'sender@example.test';
    
    private const PATTERN = '/Code: (\d{6})/';
    
    private const SEARCH = 'UID SEARCH FROM "sender@example.test" SINCE 28-Nov-2026 BEFORE 30-Nov-2026';
    
    private const SINCE = '2026-11-28 01:00:00+02:00';
    
    /**
     * @dataProvider provideMessages
     * @param list<array{string, string}> $steps
     */
    public function testRetrieveLatestCode(array $steps, ?string $expected): void {
        $this->withMailbox($steps, function (MailboxAccess $mailbox) use ($expected): void {
            self::assertSame($expected, $mailbox->retrieveLatestBy(self::SENDER, new DateTimeImmutable(self::SINCE), new DateInterval('PT5M'), self::PATTERN));
        });
    }
    
    /** @return iterable<string, array{list<array{string, string}>, ?string}> */
    public static function provideMessages(): iterable {
        $start = 'Fri, 27 Nov 2026 23:00:00 +0000';
        $end = 'Fri, 27 Nov 2026 23:05:00 +0000';
        $tooEarly = 'Fri, 27 Nov 2026 22:59:59 +0000';
        $tooLate = 'Fri, 27 Nov 2026 23:05:01 +0000';
        
        yield 'newest eligible UID with multipart and encoded text' => [[
            [self::SEARCH, "* SEARCH 10 12 11\r\n"],
            self::message(12, $tooLate, 'Code: 999999'),
            self::message(11, $start, 'Code: 123456', true)
        ], '123456'];
        yield 'inclusive upper boundary' => [[
            [self::SEARCH, "* SEARCH 10\r\n"],
            self::message(10, $end, 'Code: 654321')
        ], '654321'];
        yield 'outside the interval and no matching code' => [[
            [self::SEARCH, "* SEARCH 10 11\r\n"],
            self::message(11, $tooEarly, 'Code: 111111'),
            self::message(10, $start, 'No code here.')
        ], null];
        yield 'empty search' => [[[self::SEARCH, "* SEARCH\r\n"]], null];
    }
    
    public function testInvalidDateFailsWithoutLeakingTheHeader(): void {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Verification email has an invalid Date header.');
        $this->withMailbox([
            [self::SEARCH, "* SEARCH 10\r\n"],
            self::message(10, 'Invalid confidential header', 'Code: 123456')
        ], function (MailboxAccess $mailbox): void {
            $mailbox->retrieveLatestBy(self::SENDER, new DateTimeImmutable(self::SINCE), new DateInterval('PT5M'), self::PATTERN);
        });
    }
    
    public function testMissingDateUsesCurrentTime(): void {
        $since = new DateTimeImmutable('-1 minute');
        $this->withMailbox([
            [self::search($since), "* SEARCH 10\r\n"],
            self::message(10, null, 'Code: 123456')
        ], function (MailboxAccess $mailbox) use ($since): void {
            self::assertSame('123456', $mailbox->retrieveLatestBy(self::SENDER, $since, new DateInterval('PT5M'), self::PATTERN));
        });
    }
    
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWaitPollsOnTheSameConnectionUntilACodeArrives(): void {
        require __DIR__ . '/../test-files/Mailbox/PollingClock.php';
        $since = new DateTimeImmutable('-1 minute');
        $search = self::search($since);
        $this->withMailbox([
            [$search, "* SEARCH\r\n"],
            [$search, "* SEARCH 10\r\n"],
            self::message(10, null, 'Code: 123456')
        ], function (MailboxAccess $mailbox) use ($since): void {
            self::assertSame('123456', $mailbox->waitForLatestBy(self::SENDER, $since, new DateInterval('PT5M'), self::PATTERN));
        });
        self::assertSame([10, 10], PollingClock::$sleeps);
    }
    
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testWaitPollsOnceAfterTheDeadline(): void {
        require __DIR__ . '/../test-files/Mailbox/PollingClock.php';
        $since = new DateTimeImmutable('2000-01-01Z');
        $this->withMailbox([[self::search($since), "* SEARCH\r\n"]], function (MailboxAccess $mailbox) use ($since): void {
            self::assertNull($mailbox->waitForLatestBy(self::SENDER, $since, new DateInterval('PT5M'), self::PATTERN));
        });
        self::assertSame([10], PollingClock::$sleeps);
    }
    
    /** @dataProvider provideTlsCases */
    public function testTlsCertificatePolicy(string $tls, string $options, bool $rejectCertificate): void {
        if (! extension_loaded('openssl')) {
            self::markTestSkipped('PHP OpenSSL support is required for the TLS fixture.');
        }
        if ($rejectCertificate) {
            $this->expectException(Exception::class);
            $this->expectExceptionMessage('Unable to read the verification mailbox.');
        }
        $this->withMailbox([[self::SEARCH, "* SEARCH\r\n"]], function (MailboxAccess $mailbox): void {
            self::assertNull($mailbox->retrieveLatestBy(self::SENDER, new DateTimeImmutable(self::SINCE), new DateInterval('PT5M'), self::PATTERN));
        }, $options, $tls, $rejectCertificate);
    }
    
    /** @return iterable<string, array{string, string, bool}> */
    public static function provideTlsCases(): iterable {
        yield 'implicit TLS rejects an untrusted certificate by default' => ['implicit', '/ssl', true];
        yield 'implicit TLS honors explicit certificate override' => ['implicit', '/ssl/novalidate-cert', false];
        yield 'STARTTLS rejects an untrusted certificate by default' => ['required', '/tls', true];
        yield 'STARTTLS honors explicit certificate override' => ['required', '/tls/novalidate-cert', false];
        yield 'auto negotiates STARTTLS before authentication' => ['auto', '/novalidate-cert', false];
    }
    
    private static function search(DateTimeImmutable $since): string {
        $before = $since->add(new DateInterval('P2D'));
        return sprintf('UID SEARCH FROM "%s" SINCE %s BEFORE %s', self::SENDER, $since->format('d-M-Y'), $before->format('d-M-Y'));
    }
    
    /** @return array{string, string} */
    private static function message(int $uid, ?string $date, string $text, bool $multipart = false): array {
        $header = 'From: ' . self::SENDER . "\r\n";
        if ($date !== null) {
            $header .= "Date: $date\r\n";
        }
        $header .= "MIME-Version: 1.0\r\n";
        if ($multipart) {
            $header .= "Content-Type: multipart/mixed; boundary=fixture\r\n";
            $body = "--fixture\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nAccount notification.\r\n"
                . "--fixture\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . base64_encode($text) . "\r\n--fixture\r\nContent-Type: text/html\r\n\r\n<p>Code: 999999</p>\r\n--fixture--\r\n";
        } else {
            $header .= "Content-Type: text/plain; charset=UTF-8\r\n";
            $body = $text . "\r\n";
        }
        $header .= "\r\n";
        return [
            "UID FETCH $uid (BODY.PEEK[HEADER] BODY.PEEK[TEXT])",
            "* 1 FETCH (UID $uid BODY[HEADER] {" . strlen($header) . "}\r\n$header" . ' BODY[TEXT] {' . strlen($body) . "}\r\n$body)\r\n"
        ];
    }
    
    /**
     * @param list<array{string, string}> $steps
     * @param callable(MailboxAccess): void $read
     */
    private function withMailbox(array $steps, callable $read, string $options = '/notls', ?string $tls = null, bool $rejectCertificate = false): void {
        $commands = [
            ['LOGIN "user@example.test" "fixture-password"', ''],
            ['EXAMINE "Verification Codes"', "* 3 EXISTS\r\n* OK [UIDVALIDITY 1]\r\n"],
            ...$steps,
            ['LOGOUT', "* BYE\r\n"]
        ];
        if ($tls === 'required' || $tls === 'auto') {
            array_unshift($commands, ['STARTTLS', '']);
        }
        if ($tls === 'auto') {
            array_unshift($commands, ['CAPABILITY', "* CAPABILITY IMAP4rev1 STARTTLS\r\n"]);
        }
        $script = __DIR__ . '/../test-files/Mailbox/server.php';
        $input = json_encode(['commands' => $commands, 'tls' => $tls, 'rejectCertificate' => $rejectCertificate], JSON_THROW_ON_ERROR);
        $server = new Process([PHP_BINARY, $script], input: $input, timeout: 20);
        $server->start();
        try {
            $endpoint = '/^(127\.0\.0\.1:[0-9]{1,5})\r?\n/m';
            // Process can buffer the fixture's address before the caller starts waiting for it.
            while ($server->isRunning() && ! preg_match($endpoint, $server->getOutput())) {
                $server->checkTimeout();
                usleep(10000);
            }
            if (preg_match($endpoint, $server->getOutput(), $address) !== 1) {
                self::fail("IMAP fixture did not report a local address.\n" . $server->getErrorOutput());
            }
            try {
                $read(new MailboxAccess('user@example.test', 'fixture-password', '{' . $address[1] . '/imap' . $options . '}Verification Codes'));
            } finally {
                self::assertSame(0, $server->wait(), $server->getErrorOutput());
            }
        } finally {
            $server->stop(0);
        }
    }
}

final class PollingClock {
    
    /** @var list<int> */
    public static array $sleeps = [];
}
