<?php

declare(strict_types=1);

namespace App\Tests\Auth;

use Symfony\Component\DomCrawler\Crawler;

/**
 * back_url and referer redirects (Redmine's validate_back_url): no redirect to another site after the login form,
 * the 2FA step or redirect_back_or_default, and no javascript: URL in the Cancel links and back_url fields.
 */
final class BackUrlTest extends AuthWebTestCase
{
    private const string XSS = 'javascript:alert(document.domain)';

    private function loginWithBackUrl(string $login, string $backUrl): void
    {
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/login');
        $token = (string) $crawler->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/login', ['username' => $login, 'password' => 'password123', '_csrf_token' => $token, 'back_url' => $backUrl]);
        self::assertSame(302, $this->code(), $backUrl.": ".substr(strip_tags($this->content()), 0, 600));
    }

    private function cancelHref(string $url): string
    {
        $crawler = new Crawler($this->get($url), 'http://localhost'.$url);
        self::assertSame(200, $this->code(), $url);
        self::assertStringNotContainsString('javascript:', $this->content(), $url);
        $links = $crawler->filter('form a')->reduce(static fn (Crawler $a) => 'Cancel' === trim($a->text()));
        self::assertCount(1, $links, $url);

        return (string) $links->attr('href');
    }

    public function testLoginDoesNotRedirectToAnotherSite(): void
    {
        foreach (['https://evil.example/', '//evil.example/', '/\\evil.example', "/\t/evil.example", self::XSS, 'http://localhost/../evil', '/login'] as $back) {
            $this->loginWithBackUrl('jsmith', $back);
            self::assertSame('http://localhost/my/page', $this->location(), $back);
        }
    }

    public function testLoginRedirectsToLocalBackUrl(): void
    {
        foreach (['http://localhost/issues/13' => 'http://localhost/issues/13', '/projects?per_page=50#list' => 'http://localhost/projects?per_page=50#list', '/' => 'http://localhost/'] as $back => $expected) {
            $this->loginWithBackUrl('jsmith', $back);
            self::assertSame($expected, $this->location(), $back);
        }
    }

    public function testLoginFormKeepsValidBackUrlOnly(): void
    {
        $crawler = $this->client->request('GET', '/login?back_url='.rawurlencode('http://localhost/issues/13'));
        self::assertSame('/issues/13', $crawler->filter('input[name="back_url"]')->attr('value'));
        $crawler = $this->client->request('GET', '/login?back_url='.rawurlencode(self::XSS));
        self::assertCount(0, $crawler->filter('input[name="back_url"]'));
    }

    public function testLoggedInLoginPageRedirect(): void
    {
        $this->login('jsmith');
        $this->client->request('GET', '/login?back_url=/%5Cevil.example');
        self::assertSame('/', $this->location());
        $this->client->request('GET', '/login?back_url='.rawurlencode('/projects?per_page=50'));
        self::assertSame('/projects?per_page=50', $this->location());
    }

    public function testTwofaLoginDoesNotRedirectToAnotherSite(): void
    {
        $this->pairTotp('jsmith');
        $this->loginWithBackUrl('jsmith', '/\\evil.example');
        self::assertStringEndsWith('/account/twofa/confirm', $this->location());
        $this->client->request('POST', '/account/twofa', ['twofa_code' => $this->totpCode(), '_token' => $this->csrfFrom('/account/twofa/confirm')]);
        self::assertSame(302, $this->code());
        self::assertStringEndsWith('/my/page', $this->location());
        self::assertStringNotContainsString('evil', $this->location());
    }

    public function testTimelogCancelLinks(): void
    {
        $this->login('jsmith');
        self::assertSame('/time_entries', $this->cancelHref('/time_entries/new?back_url='.rawurlencode(self::XSS)));
        self::assertSame('/projects/ecommerce/time_entries', $this->cancelHref('/projects/ecommerce/time_entries/new?back_url='.rawurlencode(self::XSS)));
        self::assertSame('/projects/ecommerce/time_entries', $this->cancelHref('/time_entries/2/edit?back_url='.rawurlencode(self::XSS)));
        // a valid back_url is kept, with its query string
        self::assertSame('/issues/13?tab=time_entries', $this->cancelHref('/time_entries/new?back_url='.rawurlencode('/issues/13?tab=time_entries')));
        self::assertSame('/issues/13?tab=time_entries', (new Crawler($this->content()))->filter('input[name="back_url"]')->attr('value'));
    }

    public function testWebhookCancelLinks(): void
    {
        $this->setting('webhooks_enabled', '1');
        $this->login('jsmith');
        self::assertSame('/webhooks', $this->cancelHref('/webhooks/new?back_url='.rawurlencode(self::XSS)));
        self::assertCount(0, (new Crawler($this->content()))->filter('input[name="back_url"]'));
        self::assertSame('/webhooks', $this->cancelHref('/webhooks/new?back_url='.rawurlencode('//evil.example/')));
    }

    public function testAttachmentsCancelLink(): void
    {
        $this->login('admin', 'admin');
        self::assertSame('/issues/13', $this->cancelHref('/attachments/issues/13/edit?back_url='.rawurlencode(self::XSS)));
        self::assertSame('/issues/13', (new Crawler($this->content()))->filter('input[name="back_url"]')->attr('value'));
    }

    public function testRedirectBackOrDefault(): void
    {
        $this->login('jsmith');
        $this->submit('/time_entries/2', ['_method' => 'patch', 'time_entry' => ['hours' => '2'], 'back_url' => '/\\evil.example'], 'POST');
        self::assertSame(302, $this->code());
        self::assertSame('/projects/ecommerce/time_entries', $this->location());
        $this->submit('/time_entries/2', ['_method' => 'patch', 'time_entry' => ['hours' => '3'], 'back_url' => 'http://localhost/issues/13'], 'POST');
        self::assertSame('/issues/13', $this->location());
    }

    public function testRefererRedirects(): void
    {
        $this->login('jsmith');
        $this->submit('/watchers/watch', ['object_type' => 'issue', 'object_id' => '13'], 'POST', ['HTTP_REFERER' => 'http://localhost.evil.example/issues/13']);
        self::assertFalse($this->client->getResponse()->isRedirect());
        $this->submit('/watchers/watch', ['object_type' => 'issue', 'object_id' => '13'], 'POST', ['HTTP_REFERER' => 'http://localhost/issues/13?tab=history']);
        self::assertSame('/issues/13?tab=history', $this->location());
        // a time entry deletion goes back to the page it was made from, or to the project's time entries
        $this->submit('/time_entries/destroy', ['ids' => ['2']], 'POST', ['HTTP_REFERER' => 'https://evil.example/time_entries']);
        self::assertSame('/projects/ecommerce/time_entries', $this->location());
    }
}
