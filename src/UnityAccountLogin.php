<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use DateInterval;
use DateTimeImmutable;
use DOMElement;
use Exception;
use SensitiveParameter;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** @internal Handles the Unity account flow shared by CLI and web license activation. */
final class UnityAccountLogin {
    
    private const LOGIN_HOST = 'login.unity.com';
    
    private const APP_LINKING_HOST = 'services.api.unity.com';
    
    private const AUTH_CSRF = 'https://login.unity.com/api/auth/csrf';
    
    private const AUTH_CREDENTIALS = 'https://login.unity.com/api/auth/callback/credentials';
    
    private const AUTH_CALLBACK = 'https://login.unity.com/en/sign-in';
    
    private const SECURITY_CHECK = '/sign-in/security-check';
    
    public function __construct(private readonly HttpClientInterface $client, private readonly HttpBrowser $browser, #[SensitiveParameter] private readonly string $email, #[SensitiveParameter] private readonly string $password) {
    }
    
    public function authorizeCli(#[SensitiveParameter] string $url): void {
        if (! self::isHttpsOn($url, self::APP_LINKING_HOST)) {
            throw new Exception('Unity CLI did not provide an official sign-in URL.');
        }
        
        $page = $this->browser->request('GET', $url);
        $authorize = $page->filterXPath('.//a[starts-with(@href, "https://api.unity.com/v1/oauth2/authorize?")]');
        $page = $this->browser->click($authorize->first()->link());
        if (! self::isHttpsOn($page->getUri() ?? '', self::LOGIN_HOST)) {
            throw new Exception('Unity CLI did not reach the account sign-in page.');
        }
        
        $page = $this->signIn(new DateTimeImmutable());
        $approve = $page->filterXPath('.//a[@href][.//button]');
        if (! self::isHttpsOn($page->getUri() ?? '', self::APP_LINKING_HOST) || $approve->count() !== 1) {
            throw new Exception('Unity CLI did not reach the expected consent page.');
        }
        
        $link = $approve->link();
        $target = $link->getUri();
        if (! self::isHttpsOn($target, self::APP_LINKING_HOST) || ! str_starts_with((string) parse_url($target, PHP_URL_PATH), '/app-linking/v1/login/')) {
            throw new Exception('Unity CLI did not provide an official consent URL.');
        }
        $this->browser->click($link);
    }
    
    public function signIn(DateTimeImmutable $startTime): Crawler {
        $deviceFingerprint = hash('sha256', $this->email . "\0" . microtime(true));
        $this->browser->getCookieJar()->set(new Cookie('device_fp', $deviceFingerprint, null, '/', self::LOGIN_HOST, true, false, false, 'Lax'));
        
        $this->browser->request('GET', self::AUTH_CSRF);
        $csrfResponse = json_decode($this->browser->getInternalResponse()->getContent(), true);
        $csrfToken = $csrfResponse['csrfToken'] ?? null;
        if (! is_string($csrfToken) || $csrfToken === '') {
            throw new Exception('Failed to retrieve the Unity sign-in CSRF token.');
        }
        
        $this->browser->followRedirects(false);
        try {
            $this->browser->request('POST', self::AUTH_CREDENTIALS, [
                'email' => $this->email,
                'password' => $this->password,
                'csrfToken' => $csrfToken,
                'callbackUrl' => self::AUTH_CALLBACK
            ], [], ['HTTP_X_AUTH_RETURN_REDIRECT' => '1']);
        } finally {
            $this->browser->followRedirects();
        }
        
        $loginResponse = json_decode($this->browser->getInternalResponse()->getContent(), true);
        $redirectUrl = $loginResponse['url'] ?? null;
        if (! is_string($redirectUrl) || $redirectUrl === '') {
            throw new Exception('Failed to authenticate through the Unity account form.');
        }
        
        $page = $this->followMetaRefresh($this->browser->request('GET', $redirectUrl));
        return str_ends_with((string) parse_url($page->getUri() ?? '', PHP_URL_PATH), self::SECURITY_CHECK)
            ? $this->completeSecurityCheck($page, $startTime)
            : $page;
    }
    
    private function completeSecurityCheck(Crawler $crawler, DateTimeImmutable $startTime): Crawler {
        $securityCheckUrl = $crawler->getUri() ?? '';
        if (! self::isHttpsOn($securityCheckUrl, self::LOGIN_HOST)) {
            throw new Exception('Unity did not provide an official security check URL.');
        }
        if (! MailboxAccess::hasCredentials()) {
            throw new Exception(sprintf('Unity sent a security code to "%s", but mail access has not been granted via the environment variables "%s" and "%s".', $this->email, MailboxAccess::ENV_EMAIL_USR, MailboxAccess::ENV_EMAIL_PSW));
        }
        
        $mailbox = new MailboxAccess();
        $code = $mailbox->waitForLatestBy(UnityLicensor::UNITY_EMAIL, $startTime, new DateInterval('PT5M'), UnityLicensor::UNITY_2FA_PATTERN);
        if ($code === null) {
            throw new Exception(sprintf('Unity sent a security code to "%s", but no matching email arrived within five minutes.', $this->email));
        }
        
        $action = $this->findServerAction($crawler, 'verifyEmailSecurityCode');
        $body = json_encode([$code, ['rememberDevice' => true]], JSON_THROW_ON_ERROR);
        $this->browser->followRedirects(false);
        try {
            $this->browser->request('POST', $securityCheckUrl, [], [], [
                'HTTP_ACCEPT' => 'text/x-component',
                'HTTP_NEXT_ACTION' => $action,
                'CONTENT_TYPE' => 'text/plain;charset=UTF-8'
            ], $body);
        } finally {
            $this->browser->followRedirects();
        }
        
        $statusCode = $this->browser->getInternalResponse()->getStatusCode();
        if ($statusCode !== 200) {
            throw new Exception(sprintf('Unity rejected the security code with HTTP status %d.', $statusCode));
        }
        
        $crawler = $this->followMetaRefresh($this->browser->request('GET', $securityCheckUrl));
        if (str_ends_with((string) parse_url($crawler->getUri() ?? '', PHP_URL_PATH), self::SECURITY_CHECK)) {
            throw new Exception('Unity did not accept the security code.');
        }
        return $crawler;
    }
    
    private function findServerAction(Crawler $crawler, string $actionName): string {
        $pattern = '/createServerReference\)\("([a-f0-9]+)"(?:(?!createServerReference).){0,512}"' . preg_quote($actionName, '/') . '"/s';
        foreach ($crawler->filterXPath('.//script[@src]') as $scriptNode) {
            assert($scriptNode instanceof DOMElement);
            $scriptUrl = $scriptNode->getAttribute('src');
            if ($scriptUrl === '') {
                continue;
            }
            $script = $this->client->request('GET', $scriptUrl)->getContent();
            if (preg_match($pattern, $script, $match)) {
                return $match[1];
            }
        }
        throw new Exception(sprintf('Failed to locate Unity server action "%s".', $actionName));
    }
    
    private function followMetaRefresh(Crawler $crawler): Crawler {
        if ($crawler->filterXPath('.//meta[translate(@http-equiv, "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz") = "refresh"]')->count() > 0) {
            $redirect = $crawler->filterXPath('.//a[@href]');
            if ($redirect->count() === 0) {
                throw new Exception('Unity returned a meta refresh without a redirect link.');
            }
            return $this->browser->click($redirect->link());
        }
        return $crawler;
    }
    
    private static function isHttpsOn(#[SensitiveParameter] string $url, string $host): bool {
        $location = parse_url($url);
        return ($location['scheme'] ?? null) === 'https' && ($location['host'] ?? null) === $host && ($location['port'] ?? 443) === 443;
    }
}
