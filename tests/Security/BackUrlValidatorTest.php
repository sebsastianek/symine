<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\BackUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * BackUrlValidator against the back_url cases of Redmine's AccountControllerTest
 * (test_login_should_redirect_to_back_url_param, test_login_should_not_redirect_to_another_host,
 * test_login_with_suburi_should_(not_)redirect_to_(another_suburi|back_url_param)) and the bypasses it closes.
 */
final class BackUrlValidatorTest extends TestCase
{
    private static function request(string $root = ''): Request
    {
        return Request::create('http://localhost'.$root.'/issues', 'GET', [], [], [], '' === $root ? [] : [
            'SCRIPT_FILENAME' => '/var/www/public/index.php',
            'SCRIPT_NAME' => $root.'/index.php',
            'PHP_SELF' => $root.'/index.php',
        ]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function validUrls(): iterable
    {
        yield 'root' => ['/', '/'];
        yield 'same host' => ['http://localhost/issues/show/1', '/issues/show/1'];
        yield 'same host root' => ['http://localhost/', '/'];
        yield 'same host and port' => ['http://localhost:80/projects', '/projects'];
        yield 'query and anchor' => ['/issues?set_filter=1&f[]=status_id&op[status_id]=o#note-2', '/issues?set_filter=1&f[]=status_id&op[status_id]=o#note-2'];
        yield 'absolute with query' => ['http://localhost/projects/ecommerce/issues?per_page=50', '/projects/ecommerce/issues?per_page=50'];
        yield 'encoded slashes stay a path' => ['/%2F%2Fevil.example', '/%2F%2Fevil.example'];
        yield 'colon in the path' => ['/projects/ecommerce/wiki/Foo:Bar', '/projects/ecommerce/wiki/Foo:Bar'];
        yield 'userinfo of this host' => ['http://evil.example@localhost/my/page', '/my/page'];
    }

    #[DataProvider('validUrls')]
    public function testValidUrlsBecomeLocalPaths(string $url, string $expected): void
    {
        self::assertSame($expected, BackUrlValidator::validate(self::request(), $url));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidUrls(): iterable
    {
        yield 'blank' => [''];
        yield 'spaces' => ['   '];
        yield 'not a string' => [['/']];
        yield 'another host' => ['http://test.foo/fake'];
        yield 'another host over https' => ['https://evil.example/'];
        yield 'protocol relative' => ['//test.foo/fake'];
        yield 'protocol relative with userinfo' => ['//bar@test.foo'];
        yield 'protocol relative host' => ['//test.foo'];
        yield 'four slashes' => ['////test.foo'];
        yield 'userinfo of another host' => ['http://localhost@evil.example/'];
        yield 'another scheme' => ['https://localhost/issues'];
        yield 'another port' => ['http://localhost:8080/issues'];
        yield 'invalid port' => ['http://localhost:abc/issues'];
        yield 'javascript' => ['javascript:alert(document.domain)'];
        yield 'javascript uppercase' => ['JaVaScRiPt:alert(1)'];
        yield 'javascript after a slash comment' => ['javascript://%0Aalert(1)'];
        yield 'data' => ['data:text/html,<script>alert(1)</script>'];
        yield 'backslash' => ['/\\evil.example'];
        yield 'backslashes' => ['\\\\evil.example'];
        yield 'same host then backslash' => ['http://localhost/\\evil.example'];
        yield 'double slash path' => ['http://localhost//fake'];
        yield 'newline' => ["http://localhost/\n//fake"];
        yield 'tab' => ["/\t/evil.example"];
        yield 'nul' => ["/\0/evil.example"];
        yield 'dot dot' => ['/projects/../admin'];
        yield 'encoded dot dot' => ['/redmine/%2e%2e/fake'];
        yield 'dot segment' => ['/./issues'];
        yield 'encoded dot segment' => ['/%2e/issues'];
        yield 'relative' => ['issues'];
        yield 'at host' => ['@test.foo'];
        yield 'userinfo only' => ['fake@test.foo'];
        yield 'dot host' => ['.test.foo'];
        yield 'login' => ['/login'];
        yield 'login absolute' => ['http://localhost/login?back_url=/'];
        yield 'register' => ['/account/register'];
        yield 'lost password' => ['/account/lost_password'];
    }

    #[DataProvider('invalidUrls')]
    public function testInvalidUrlsAreRejected(mixed $url): void
    {
        self::assertNull(BackUrlValidator::validate(self::request(), $url));
    }

    public function testRelativeUrlRoot(): void
    {
        $request = self::request('/redmine');
        self::assertSame('/redmine', $request->getBasePath());
        self::assertSame('/redmine/issues/show/1', BackUrlValidator::validate($request, 'http://localhost/redmine/issues/show/1'));
        self::assertSame('/redmine', BackUrlValidator::validate($request, '/redmine'));
        self::assertSame('/redmine?jump=issues', BackUrlValidator::validate($request, '/redmine?jump=issues'));
        foreach (['http://localhost/', 'http://localhost/fake', 'http://localhost/fake/issues', 'http://localhost/redmine/../fake',
            'http://localhost/redmine/../fake/issues', 'http://localhost/redmine/%2e%2e/fake', '/redminefake', '/'] as $url) {
            self::assertNull(BackUrlValidator::validate($request, $url), $url);
        }
    }

    public function testParamPrefersTheRequestBodyAndIgnoresArrays(): void
    {
        $request = Request::create('http://localhost/x?back_url=/from-query', 'POST', ['back_url' => '/from-body']);
        self::assertSame('/from-body', BackUrlValidator::param($request));
        self::assertSame('/from-query', BackUrlValidator::param(Request::create('http://localhost/x?back_url=/from-query')));
        self::assertNull(BackUrlValidator::param(Request::create('http://localhost/x?back_url[]=/a')));
        self::assertNull(BackUrlValidator::param(Request::create('http://localhost/x?back_url=/%5Cevil.example')));
    }

    public function testReferer(): void
    {
        $request = Request::create('http://localhost/x', 'POST', [], [], [], ['HTTP_REFERER' => 'http://localhost/issues?page=2']);
        self::assertSame('/issues?page=2', BackUrlValidator::referer($request));
        $request->headers->set('Referer', 'http://localhost.evil.example/issues');
        self::assertNull(BackUrlValidator::referer($request));
        $request->headers->remove('Referer');
        self::assertNull(BackUrlValidator::referer($request));
    }
}
