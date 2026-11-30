<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class UnityAccountLoginTest extends TestCase {
    
    public function testCliSignInFollowsUnityConsentLink(): void {
        $start = 'https://services.api.unity.com/app-linking/v1/login/start';
        $authorize = 'https://api.unity.com/v1/oauth2/authorize?client_id=fixture';
        $signIn = 'https://login.unity.com/en/sign-in';
        $consent = 'https://services.api.unity.com/app-linking/v1/login/consent';
        $approve = 'https://services.api.unity.com/app-linking/v1/login/approve';
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$requests, $start, $authorize, $signIn, $consent, $approve): MockResponse {
            $requests[] = [$method, $url];
            return match ($url) {
                $start => new MockResponse('<a href="' . $authorize . '">Continue</a>'),
                $authorize => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location: ' . $signIn]]),
                $signIn => new MockResponse('<form><input name="email"></form>'),
                'https://login.unity.com/api/auth/csrf' => new MockResponse('{"csrfToken":"fixture"}'),
                'https://login.unity.com/api/auth/callback/credentials' => new MockResponse(json_encode(['url' => $consent], JSON_THROW_ON_ERROR)),
                $consent => new MockResponse('<a href="' . $approve . '"><button>Allow Login Request</button></a>'),
                $approve => new MockResponse('<p>Sign-in complete</p>'),
                default => throw new LogicException('Unexpected Unity sign-in request.')
            };
        });
        
        (new UnityAccountLogin($client, new HttpBrowser($client), 'unity@example.invalid', 'fixture-password'))->authorizeCli($start);
        
        $this->assertSame([
            ['GET', $start],
            ['GET', $authorize],
            ['GET', $signIn],
            ['GET', 'https://login.unity.com/api/auth/csrf'],
            ['POST', 'https://login.unity.com/api/auth/callback/credentials'],
            ['GET', $consent],
            ['GET', $approve]
        ], $requests);
    }
}
