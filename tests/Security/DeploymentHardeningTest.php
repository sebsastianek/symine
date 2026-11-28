<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\EventSubscriber\DefaultSecretGuardSubscriber;
use App\EventSubscriber\SecurityHeadersSubscriber;
use App\Log\SensitiveParametersProcessor;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Hardening of a deployment: Rails' default security headers (+ HSTS over HTTPS), trusted proxies from
 * SYMINE_TRUSTED_PROXIES, the HTTP methods a _method parameter may ask for, the guard against a published
 * APP_SECRET in prod and the redaction of keys and tokens in the logs.
 */
final class DeploymentHardeningTest extends SecurityWebTestCase
{
    public function testSecurityHeaders(): void
    {
        $response = $this->get('/');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
        self::assertFalse($response->headers->has('Strict-Transport-Security'), 'no HSTS over plain HTTP');

        $response = $this->get('/', ['HTTPS' => 'on']);
        self::assertSame('max-age=31536000', $response->headers->get('Strict-Transport-Security'));

        // the headers of the downloads are kept (one value each)
        $this->as('admin');
        $response = $this->get('/attachments/download/1/notes.txt');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('sandbox', (string) $response->headers->get('Content-Security-Policy'));
        self::assertCount(1, $response->headers->all('content-security-policy'));
        self::assertSame(['nosniff'], $response->headers->all('x-content-type-options'));
        self::assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));

        // headers set by the application win
        $response = new Response('', 200, ['X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'no-referrer', 'Strict-Transport-Security' => 'max-age=60']);
        (new SecurityHeadersSubscriber())->onResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), Request::create('https://symine.test/'), HttpKernelInterface::MAIN_REQUEST, $response));
        self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('max-age=60', $response->headers->get('Strict-Transport-Security'));
    }

    public function testTrustedProxiesFromTheEnvironment(): void
    {
        // not trusted by default: a client cannot claim HTTPS (nor another IP) with X-Forwarded-* headers
        self::assertSame([], Request::getTrustedProxies());
        $response = $this->get('/', ['HTTP_X_FORWARDED_PROTO' => 'https']);
        self::assertFalse($response->headers->has('Strict-Transport-Security'));

        [$proxies, $headers] = [Request::getTrustedProxies(), Request::getTrustedHeaderSet()];
        $_SERVER['SYMINE_TRUSTED_PROXIES'] = '10.0.0.0/8, 127.0.0.1';
        try {
            self::ensureKernelShutdown();
            $this->client = static::createClient();
            self::assertSame(['10.0.0.0/8', '127.0.0.1'], Request::getTrustedProxies());
            self::assertSame(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT, Request::getTrustedHeaderSet());
            $response = $this->get('/', ['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7']);
            self::assertSame('max-age=31536000', $response->headers->get('Strict-Transport-Security'));
            self::assertSame('203.0.113.7', $this->client->getRequest()->getClientIp());
        } finally {
            unset($_SERVER['SYMINE_TRUSTED_PROXIES']);
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    /** Only PUT, PATCH and DELETE can be asked for by a POST with _method (rails-ujs data-method, hidden fields) */
    public function testHttpMethodOverride(): void
    {
        self::assertSame(['PUT', 'PATCH', 'DELETE'], Request::getAllowedHttpMethodOverride());
        foreach (['delete' => 'DELETE', 'PATCH' => 'PATCH', 'put' => 'PUT', 'PURGE' => 'POST', 'OPTIONS' => 'POST', 'propfind' => 'POST'] as $asked => $method) {
            self::assertSame($method, Request::create('/issues/1', 'POST', ['_method' => $asked])->getMethod(), $asked);
        }
        self::assertSame('POST', Request::create('/issues/1', 'POST', [], [], [], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'LINK'])->getMethod());
    }

    public function testPublishedAppSecretIsRefusedInProd(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $event = static fn () => new RequestEvent($kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST);
        foreach (['change-me-symine-dev-secret', 'change-me', '', null, ' change-me '] as $secret) {
            $e = $event();
            (new DefaultSecretGuardSubscriber('prod', $secret))->onRequest($e);
            self::assertTrue($e->hasResponse(), var_export($secret, true));
            self::assertSame(500, $e->getResponse()->getStatusCode());
            self::assertStringContainsString('APP_SECRET', (string) $e->getResponse()->getContent());
        }
        $e = $event();
        (new DefaultSecretGuardSubscriber('prod', bin2hex(random_bytes(16))))->onRequest($e);
        self::assertFalse($e->hasResponse());
        foreach (['dev', 'test'] as $env) {
            $e = $event();
            (new DefaultSecretGuardSubscriber($env, 'change-me-symine-dev-secret'))->onRequest($e);
            self::assertFalse($e->hasResponse(), $env);
        }
        $sub = new RequestEvent($kernel, Request::create('/'), HttpKernelInterface::SUB_REQUEST);
        (new DefaultSecretGuardSubscriber('prod', 'change-me'))->onRequest($sub);
        self::assertFalse($sub->hasResponse());
    }

    public function testKeysAndTokensAreRedactedInLogs(): void
    {
        $processor = new SensitiveParametersProcessor();
        $record = $processor(new LogRecord(
            new \DateTimeImmutable(),
            'request',
            Level::Debug,
            'Matched route "issues_index" for GET http://symine.test/issues.atom?key=0123abcd&query_id=4 (from "http://symine.test/my/account?token=ffee")',
            ['request_uri' => 'http://symine.test/issues.atom?key=0123abcd&set_filter=1', 'route_parameters' => ['_route' => 'issues_index'], 'nested' => ['url' => '/account/activate?token=t0k3n']],
            ['url' => '/projects.json?api_key=sekr3t;x=1', 'referrer' => '/login?user[password]=hunter2&back_url=%2F', 'monkey' => '/x?monkey=banana&_token=csrf1'],
        ));
        $all = $record->message.json_encode($record->context).json_encode($record->extra);
        foreach (['0123abcd', 'ffee', 't0k3n', 'sekr3t', 'hunter2', 'csrf1'] as $secret) {
            self::assertStringNotContainsString($secret, $all, $secret);
        }
        self::assertStringContainsString('issues.atom?key=[FILTERED]&query_id=4', $record->message);
        self::assertSame('http://symine.test/issues.atom?key=[FILTERED]&set_filter=1', $record->context['request_uri']);
        self::assertSame('/account/activate?token=[FILTERED]', $record->context['nested']['url']);
        self::assertSame('/projects.json?api_key=[FILTERED];x=1', $record->extra['url']);
        self::assertSame('/login?user[password]=[FILTERED]&back_url=%2F', $record->extra['referrer']);
        self::assertSame('/x?monkey=banana&_token=[FILTERED]', $record->extra['monkey']);
        self::assertSame('Login failed for jsmith', SensitiveParametersProcessor::redact('Login failed for jsmith'));

        // registered on the application logger
        $logger = static::getContainer()->get('logger');
        self::assertInstanceOf(Logger::class, $logger);
        self::assertNotEmpty(array_filter($logger->getProcessors(), static fn ($p) => $p instanceof SensitiveParametersProcessor));
    }
}
