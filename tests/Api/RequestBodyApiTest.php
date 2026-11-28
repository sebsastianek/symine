<?php

declare(strict_types=1);

namespace App\Tests\Api;

/**
 * Request bodies are parsed by their Content-Type, like Rails' params parsers (JSON for application/json,
 * XML for application/xml, form parameters otherwise): a JSON or XML body sent with another type gives no
 * parameters (422 for a create). A cross-site <form enctype="text/plain"> cannot post a JSON payload.
 */
final class RequestBodyApiTest extends ApiTestCase
{
    use AdminApiHelpers;

    private const array USER = ['user' => ['login' => 'csrfadmin', 'firstname' => 'Csrf', 'lastname' => 'Admin', 'mail' => 'csrf@example.net', 'password' => 'secret123', 'admin' => true]];

    public function testJsonBodyNeedsAJsonContentType(): void
    {
        $before = $this->rows('users');
        // what a cross-site <form enctype="text/plain"> sends (with the admin's cached Basic credentials: here his key)
        $body = (string) json_encode(self::USER);
        foreach (['text/plain', 'text/plain; charset=UTF-8', 'application/octet-stream', 'multipart/form-data; boundary=x', 'application/x-www-form-urlencoded'] as $type) {
            $this->request('POST', '/users.json', $body, 'admin', ['CONTENT_TYPE' => $type]);
            $this->assertJsonResponse(422);
            self::assertContains('Login cannot be blank', json_decode($this->body(), true)['errors'] ?? [], $type);
        }
        self::assertSame($before, $this->rows('users'));
        self::assertSame(0, $this->rows('users', "login = 'csrfadmin'"));
    }

    public function testXmlBodyNeedsAnXmlContentType(): void
    {
        $xml = '<user><login>csrfadmin</login><firstname>Csrf</firstname><lastname>Admin</lastname><mail>csrf@example.net</mail><password>secret123</password></user>';
        $this->request('POST', '/users.xml', $xml, 'admin', ['CONTENT_TYPE' => 'text/plain']);
        $this->assertXmlResponse(422);
        self::assertSame(0, $this->rows('users', "login = 'csrfadmin'"));
        $this->request('POST', '/users.xml', $xml, 'admin', ['CONTENT_TYPE' => 'text/xml; charset=utf-8']);
        $this->assertXmlResponse(201);
        self::assertSame(1, $this->rows('users', "login = 'csrfadmin'"));
    }

    public function testJsonContentTypes(): void
    {
        $this->request('POST', '/users.json', (string) json_encode(self::USER), 'admin', ['CONTENT_TYPE' => 'Application/JSON; charset=utf-8']);
        $this->assertJsonResponse(201);
        self::assertSame(1, (int) $this->dbOne("SELECT admin FROM users WHERE login = 'csrfadmin'"));
        $user = self::USER;
        $user['user']['login'] = 'jsonapi';
        $user['user']['mail'] = 'jsonapi@example.net';
        $this->request('POST', '/users.json', (string) json_encode($user), 'admin', ['CONTENT_TYPE' => 'application/vnd.api+json']);
        $this->assertJsonResponse(201);
        // form parameters are still accepted (Rails parses them whatever the format)
        $user['user']['login'] = 'formuser';
        $user['user']['mail'] = 'formuser@example.net';
        $this->form('POST', '/users.json', $user);
        $this->assertJsonResponse(201);
    }

    /** POST /uploads.json reads the raw body of application/octet-stream requests */
    public function testUploadsStillReadTheRawBody(): void
    {
        $this->request('POST', '/uploads.json?filename=notes.txt', '{"upload": "raw"}', 'jsmith', ['CONTENT_TYPE' => 'application/octet-stream']);
        $this->assertJsonResponse(201);
        self::assertNotEmpty(json_decode($this->body(), true)['upload']['token'] ?? null);
    }
}
