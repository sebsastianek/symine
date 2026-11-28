<?php

declare(strict_types=1);

namespace App\Tests\Api;

/**
 * HTTP Basic login/password on the REST API: throttling of the attempts (HttpBasicThrottle), two-factor
 * refusal only after valid credentials, and the forced password change of find_current_user (403).
 */
final class HttpBasicHardeningTest extends ApiTestCase
{
    /**
     * All the tests send their requests from the same IP: they also check that the counts do not outlive a
     * test (SharedPoolResetExtension).
     */
    private const string IP = '10.1.0.1';

    /** HTTP Basic credentials sent from $ip */
    private static function basicFrom(string $ip, string $user, string $password = 'password123'): array
    {
        return self::basic($user, $password) + ['REMOTE_ADDR' => $ip];
    }

    public function testLoginAttemptsAreThrottledPerLoginAndIp(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->request('GET', '/users/current.json', null, null, self::basicFrom(self::IP, 'jsmith', 'wrong'));
            $this->assertStatus(401);
        }
        // the password is not even checked any more
        foreach (['wrong', 'password123'] as $password) {
            $this->request('GET', '/users/current.json', null, null, self::basicFrom(self::IP, 'jsmith', $password));
            $this->assertStatus(429);
            self::assertGreaterThan(0, (int) $this->response()->headers->get('Retry-After'));
        }
        // other logins of this IP, the same login from another IP and API keys still work
        $this->json('GET', '/users/current.json', null, null, self::basicFrom(self::IP, 'dlopper'));
        $this->assertStatus(200);
        $this->json('GET', '/users/current.json', null, null, self::basicFrom('10.1.0.2', 'jsmith'));
        $this->assertStatus(200);
        $data = $this->json('GET', '/users/current.json', null, 'jsmith', ['REMOTE_ADDR' => self::IP]);
        $this->assertStatus(200);
        self::assertSame('jsmith', $data['user']['login']);
    }

    public function testLoginAttemptsAreThrottledPerIp(): void
    {
        for ($i = 0; $i < 50; ++$i) {
            $this->request('GET', '/users/current.json', null, null, self::basicFrom(self::IP, 'guess'.$i, 'wrong'));
            $this->assertStatus(401);
        }
        $this->request('GET', '/users/current.json', null, null, self::basicFrom(self::IP, 'jsmith'));
        $this->assertStatus(429);
    }

    public function testSuccessfulLoginForgetsTheAttempts(): void
    {
        for ($round = 0; $round < 2; ++$round) {
            for ($i = 0; $i < 9; ++$i) {
                $this->request('GET', '/users/current.json', null, null, self::basicFrom(self::IP, 'jsmith', 'wrong'));
                $this->assertStatus(401);
            }
            $this->json('GET', '/users/current.json', null, null, self::basicFrom(self::IP, 'jsmith'));
            $this->assertStatus(200);
        }
    }

    public function testValidCredentialsAreNeverThrottled(): void
    {
        // a successful attempt gives the IP its attempt back: clients using HTTP Basic are not limited
        for ($i = 0; $i < 55; ++$i) {
            $data = $this->json('GET', '/users/current.json', null, null, self::basicFrom(self::IP, 0 === $i % 2 ? 'jsmith' : self::JSMITH_KEY, 0 === $i % 2 ? 'password123' : 'X'));
            $this->assertStatus(200);
            self::assertSame('jsmith', $data['user']['login']);
        }
    }

    public function testWrongPasswordOfTwofaUserIsAnsweredLikeAnUnknownUser(): void
    {
        $this->conn()->executeStatement("UPDATE users SET twofa_scheme = 'totp' WHERE login = 'jsmith'");
        $answers = [];
        foreach (['jsmith', 'nobody'] as $login) {
            $r = $this->request('GET', '/users/current.json', null, null, self::basicFrom(self::IP, $login, 'wrong'));
            $answers[$login] = [$r->getStatusCode(), $r->headers->get('WWW-Authenticate'), $r->getContent()];
        }
        self::assertSame($answers['nobody'], $answers['jsmith']);
        self::assertSame(401, $answers['jsmith'][0]);
        self::assertNotNull($answers['jsmith'][1]);
        // the right password is refused: HTTP Basic authentication is not allowed
        $this->request('GET', '/users/current.json', null, null, self::basicFrom(self::IP, 'jsmith'));
        $this->assertStatus(401);
        self::assertFalse($this->response()->headers->has('WWW-Authenticate'));
        self::assertSame('', $this->body());
    }

    public function testUserWhoMustChangePasswordIsRefused(): void
    {
        $this->conn()->executeStatement("UPDATE users SET must_change_passwd = 1 WHERE login = 'jsmith'");
        $this->request('GET', '/users/current.json', null, null, self::basic('jsmith'));
        $this->assertStatus(403);
        // the API key as user name too (find_current_user checks every HTTP Basic user)
        $this->request('GET', '/users/current.json', null, null, self::basic(self::JSMITH_KEY, 'X'));
        $this->assertStatus(403);
        // a wrong password is still a wrong password
        $this->request('GET', '/users/current.json', null, null, self::basic('jsmith', 'wrong'));
        $this->assertStatus(401);
        // the API key header is not concerned
        $this->request('GET', '/users/current.json');
        $this->assertStatus(200);
    }

    public function testUserWithExpiredPasswordIsRefused(): void
    {
        $this->setting('password_max_age', '7');
        $this->conn()->executeStatement("UPDATE users SET passwd_changed_on = '2020-01-01 00:00:00' WHERE login = 'jsmith'");
        $this->request('GET', '/users/current.json', null, null, self::basic('jsmith'));
        $this->assertStatus(403);
        $this->request('GET', '/users/current.json', null, null, self::basic('dlopper'));
        $this->assertStatus(403);
        $this->setting('password_max_age', '0');
        $this->json('GET', '/users/current.json', null, null, self::basic('jsmith'));
        $this->assertStatus(200);
    }

    /** The credentials a browser caches after a Basic prompt cannot drive the API from the forms of other sites */
    public function testCrossSiteRequestsIgnoreHttpBasicCredentials(): void
    {
        $crossSite = ['HTTP_SEC_FETCH_SITE' => 'cross-site'];
        foreach ([self::basic('jsmith'), self::basic(self::JSMITH_KEY, 'X')] as $credentials) {
            $this->request('GET', '/users/current.json', null, null, $credentials + $crossSite);
            $this->assertStatus(401);
            self::assertTrue($this->response()->headers->has('WWW-Authenticate'));
        }
        // writes neither: the request is anonymous
        $user = ['user' => ['login' => 'csrfuser', 'firstname' => 'C', 'lastname' => 'S', 'mail' => 'csrf@example.net', 'password' => 'Secret1234']];
        $this->request('POST', '/users.json', $user, null, self::basic('admin', 'admin') + $crossSite);
        $this->assertStatus(401);
        self::assertSame(0, $this->rows('users', "login = 'csrfuser'"));
        // the same requests of the site itself, or of API clients (no Sec-Fetch-* header), are authenticated
        foreach ([['HTTP_SEC_FETCH_SITE' => 'same-origin'], []] as $headers) {
            $data = $this->json('GET', '/users/current.json', null, null, self::basic('jsmith') + $headers);
            $this->assertStatus(200);
            self::assertSame('jsmith', $data['user']['login']);
        }
        // the API key header and parameter are not cached by browsers: not concerned
        $data = $this->json('GET', '/users/current.json?key='.self::JSMITH_KEY, null, null, $crossSite);
        $this->assertStatus(200);
        self::assertSame('jsmith', $data['user']['login']);
        $this->request('GET', '/users/current.json', null, 'jsmith', $crossSite);
        $this->assertStatus(200);
    }
}
