<?php

declare(strict_types=1);

namespace App\Tests\Security;

/**
 * ApplicationController#api_session: API requests (json/xml, CSRF exempt) get an empty transient session,
 * never the browser session of the cookie, and never send a session cookie back. Requests are classified on
 * the path as the router matches it (URL-decoded), so /projects%2Ejson is an API request too.
 */
final class ApiSessionTest extends SecurityWebTestCase
{
    private const string RECOVERY_TOKEN = 'recorecorecorecorecorecorecorecorecoreco';

    private function recoveryToken(): void
    {
        $this->conn()->executeStatement("INSERT INTO tokens (user_id, action, value, created_on, updated_on) VALUES (5, 'recovery', ?, datetime('now'), datetime('now'))", [self::RECOVERY_TOKEN]);
    }

    /** A same-site page cannot reset the password of a victim who opened a recovery link (CSRF through the API) */
    public function testApiRequestDoesNotReadTheRecoveryTokenOfTheSession(): void
    {
        $this->recoveryToken();
        $this->as(null);
        // the victim opens the link of the e-mail: the token is moved to the browser session
        $this->client->request('GET', '/account/lost_password?token='.self::RECOVERY_TOKEN);
        self::assertSame(302, $this->code());
        $hash = $this->dbOne('SELECT hashed_password FROM users WHERE id = 5');
        foreach (['/account/lost_password?format=json', '/account/lost_password?format=xml'] as $url) {
            $this->client->request('POST', $url, ['new_password' => 'Hijacked123', 'new_password_confirmation' => 'Hijacked123']);
            self::assertSame($hash, $this->dbOne('SELECT hashed_password FROM users WHERE id = 5'), $url);
        }
        self::assertSame(1, (int) $this->dbOne("SELECT COUNT(*) FROM tokens WHERE action = 'recovery'"));

        // the browser form (with the authenticity token) still uses the token of the session
        $this->client->request('GET', '/account/lost_password');
        self::assertStringContainsString('name="new_password"', $this->body());
        $token = (string) $this->client->getCrawler()->filter('meta[name="csrf-token"]')->attr('content');
        $this->client->request('POST', '/account/lost_password', ['_token' => $token, 'new_password' => 'Changed1234', 'new_password_confirmation' => 'Changed1234']);
        self::assertSame(302, $this->code());
        self::assertNotSame($hash, $this->dbOne('SELECT hashed_password FROM users WHERE id = 5'));
        self::assertSame(0, (int) $this->dbOne("SELECT COUNT(*) FROM tokens WHERE action = 'recovery'"));
    }

    /** What an API request writes to "the session" is neither saved nor sent back as a cookie */
    public function testApiRequestDoesNotWriteTheSession(): void
    {
        $this->recoveryToken();
        $this->as(null);
        $this->client->request('GET', '/account/lost_password?format=json&token='.self::RECOVERY_TOKEN);
        self::assertSame(302, $this->code());
        self::assertSame([], $this->client->getResponse()->headers->getCookies(), 'no session cookie for an API request');
        self::assertSame([], $this->client->getCookieJar()->all());

        // within a browser session: the token does not land in it
        $this->get('/account/lost_password');
        self::assertNotSame([], $this->client->getCookieJar()->all(), 'browser session started');
        $this->client->request('GET', '/account/lost_password?format=json&token='.self::RECOVERY_TOKEN);
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        $this->get('/account/lost_password');
        self::assertStringNotContainsString('name="new_password"', $this->body());
        self::assertStringContainsString('name="mail"', $this->body());
    }

    /** /projects%2Ejson is routed as /projects.json: it is an API request, not a request of the browser session */
    public function testEncodedFormatSuffixIsAnApiRequest(): void
    {
        $this->setting('jsonp_enabled', '1');
        $this->as('jsmith');
        $this->get('/my/page');
        self::assertSame(200, $this->code());
        // the browser session of jsmith (member of the private project "internal") is not used
        $this->get('/projects%2Ejson?callback=f');
        self::assertSame(200, $this->code());
        self::assertStringStartsWith('f(', $this->body());
        self::assertStringContainsString('"identifier":"ecommerce"', $this->body());
        self::assertStringNotContainsString('"identifier":"internal"', $this->body());
        $this->get('/projects%2exml');
        self::assertSame(200, $this->code());
        self::assertStringStartsWith('application/xml', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringNotContainsString('<identifier>internal</identifier>', $this->body());
        $this->get('/projects/internal%2Ejson');
        self::assertSame(401, $this->code());
        self::assertSame([], $this->client->getResponse()->headers->getCookies());
        // API credentials authenticate it like /projects.json
        $this->get('/projects%2Ejson', ['HTTP_X_REDMINE_API_KEY' => '3de6a93a7c5f8921fa98e0fecd9ae25695aa7536']);
        self::assertStringContainsString('"identifier":"internal"', $this->body());
    }
}
