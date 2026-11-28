<?php

declare(strict_types=1);

namespace App\Tests\Auth;

/**
 * ApplicationController#session_expiration: the "Session maximum lifetime" and "Session inactivity timeout"
 * settings (SessionExpirationSubscriber).
 */
final class SessionExpirationTest extends AuthWebTestCase
{
    /** Moves a time of the browser session (ctime: login, atime: last request) $seconds back; null removes it */
    private function shiftSession(string $key, ?int $seconds): void
    {
        $session = $this->client->getRequest()->getSession();
        if (null === $seconds) {
            $session->remove($key);
        } else {
            $session->set($key, (int) $session->get($key) - $seconds);
        }
        $session->save();
    }

    private function sessionValue(string $key): mixed
    {
        return $this->client->getRequest()->getSession()->get($key);
    }

    private function assertSentToLogin(string $path): void
    {
        self::assertSame(302, $this->code());
        self::assertStringEndsWith('/login?back_url=http://localhost'.$path, urldecode($this->location()));
        self::assertStringContainsString('Your session has expired. Please login again.', $this->flash());
        self::assertFalse($this->isLoggedIn());
    }

    public function testSessionLifetime(): void
    {
        $this->setting('session_lifetime', '60');
        $this->login('jsmith');
        $this->client->request('GET', '/my/page');
        self::assertSame(200, $this->code());
        $this->shiftSession('ctime', 59 * 60);
        $this->client->request('GET', '/my/page');
        self::assertSame(200, $this->code());
        // activity does not extend the lifetime
        $this->shiftSession('ctime', 2 * 60);
        $this->client->request('GET', '/my/page');
        $this->assertSentToLogin('/my/page');
    }

    public function testSessionTimeout(): void
    {
        $this->setting('session_timeout', '60');
        $this->login('jsmith');
        $this->client->request('GET', '/my/page');
        self::assertSame(200, $this->code());
        // the time of the last request is written at most once a minute
        $this->shiftSession('atime', 30);
        $atime = $this->sessionValue('atime');
        $this->client->request('GET', '/my/page');
        self::assertSame($atime, $this->sessionValue('atime'));
        // each request starts the timeout again
        for ($i = 0; $i < 2; ++$i) {
            $this->shiftSession('atime', 59 * 60);
            $this->client->request('GET', '/my/page');
            self::assertSame(200, $this->code());
            self::assertGreaterThan(time() - 10, $this->sessionValue('atime'));
        }
        $this->shiftSession('atime', 61 * 60);
        $this->client->request('GET', '/projects?sort=name');
        $this->assertSentToLogin('/projects?sort=name');
    }

    public function testDisabledSettingsKeepTheSession(): void
    {
        $this->login('jsmith');
        $this->client->request('GET', '/my/page');
        $this->shiftSession('ctime', 400 * 86400);
        $this->shiftSession('atime', 400 * 86400);
        $this->client->request('GET', '/my/page');
        self::assertSame(200, $this->code());
    }

    public function testSessionWithoutTheTimesIsExpired(): void
    {
        $this->setting('session_lifetime', '60');
        $this->login('jsmith');
        $this->client->request('GET', '/my/page');
        $this->shiftSession('ctime', null);
        $this->client->request('GET', '/my/page');
        $this->assertSentToLogin('/my/page');
    }

    public function testExpiredSessionPostGoesToTheLoginPage(): void
    {
        $this->setting('session_timeout', '60');
        $this->login('jsmith');
        $token = $this->csrfFrom('/my/account');
        $this->shiftSession('atime', 61 * 60);
        // not refused as a forgery: the token of the page was valid
        $this->client->request('POST', '/my/account', ['_token' => $token, 'user' => ['firstname' => 'Changed']]);
        self::assertSame(302, $this->code());
        self::assertStringContainsString('/login?back_url=', $this->location());
        self::assertSame('John', $this->userRow('jsmith')['firstname']);
    }

    public function testAutologinStartsANewSession(): void
    {
        $this->setting('autologin', '7');
        $this->setting('session_lifetime', '60');
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/login');
        $token = (string) $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/login', ['username' => 'jsmith', 'password' => 'password123', '_csrf_token' => $token, 'autologin' => '1']);
        self::assertNotNull($this->client->getCookieJar()->get('autologin'));
        $this->client->request('GET', '/my/page');
        $this->shiftSession('ctime', 61 * 60);
        $this->client->request('GET', '/my/page');
        self::assertSame(200, $this->code());
        self::assertStringNotContainsString('Your session has expired', $this->content());
        self::assertGreaterThan(time() - 10, $this->sessionValue('ctime'));
    }

    public function testApiRequestsDoNotUseTheSession(): void
    {
        $this->setting('session_lifetime', '60');
        $this->login('jsmith');
        $this->client->request('GET', '/my/page');
        $this->shiftSession('ctime', 61 * 60);
        $d = $this->api('GET', '/users/current.json');
        self::assertSame(200, $this->code());
        self::assertSame('jsmith', $d['user']['login']);
    }
}
