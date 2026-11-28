<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Tests\Timelog\TimelogWebTestCase;

/**
 * Lost password requests and registrations are limited per IP and per e-mail address (AccountRequestThrottle):
 * no e-mail is sent once the limit is reached.
 */
final class AccountRequestThrottleTest extends TimelogWebTestCase
{
    private function lostPassword(string $mail): void
    {
        $this->submit('/account/lost_password', ['mail' => $mail]);
    }

    /** The error flash of the page the last request was redirected to */
    private function flashError(): string
    {
        $crawler = $this->client->followRedirect();

        return trim($crawler->filter('div.flash.error')->count() > 0 ? $crawler->filter('div.flash.error')->text() : '');
    }

    public function testLostPasswordRequestsAreLimitedPerAddress(): void
    {
        foreach (['jsmith@example.net', 'nobody@example.net'] as $mail) {
            for ($i = 0; $i < 5; ++$i) {
                // whatever its case
                $this->lostPassword(0 === $i % 2 ? $mail : strtoupper($mail));
                self::assertStringEndsWith('/login', $this->location());
            }
            $this->lostPassword($mail);
            self::assertEmailCount(0);
            self::assertStringEndsWith('/account/lost_password', $this->location());
            // the answer is the same for a known and an unknown address
            self::assertSame('Too many tries.', $this->flashError(), $mail);
        }
        // the other addresses still get their e-mail
        $this->lostPassword('dlopper@example.net');
        self::assertEmailCount(1);
        self::assertStringEndsWith('/login', $this->location());
    }

    public function testLostPasswordRequestsAreLimitedPerIp(): void
    {
        for ($i = 0; $i < 20; ++$i) {
            $this->lostPassword('user'.$i.'@example.net');
            self::assertStringEndsWith('/login', $this->location());
        }
        $this->lostPassword('jsmith@example.net');
        self::assertEmailCount(0);
        self::assertSame('Too many tries.', $this->flashError());
        self::assertSame(0, (int) $this->sql("SELECT COUNT(*) FROM tokens WHERE action = 'recovery'"));
        // another IP is not concerned
        $this->submit('/account/lost_password', ['mail' => 'jsmith@example.net'], 'POST', ['REMOTE_ADDR' => '10.9.0.1']);
        self::assertEmailCount(1);
    }

    public function testRegistrationsAreLimitedPerIp(): void
    {
        $this->setting('self_registration', '1');
        $register = function (int $i): void {
            $this->submit('/account/register', ['user' => [
                'login' => 'user'.$i, 'password' => 'Secret1234', 'password_confirmation' => 'Secret1234',
                'firstname' => 'User', 'lastname' => (string) $i, 'mail' => 'user'.$i.'@example.net', 'language' => 'en',
            ]]);
        };
        for ($i = 0; $i < 10; ++$i) {
            $register($i);
            self::assertStringEndsWith('/login', $this->location());
            self::assertEmailCount(1);
        }
        $register(10);
        self::assertSame(200, $this->code());
        self::assertEmailCount(0);
        self::assertStringContainsString('Too many tries.', $this->content());
        self::assertStringContainsString('value="user10@example.net"', $this->content());
        self::assertSame(0, (int) $this->sql("SELECT COUNT(*) FROM users WHERE login = 'user10'"));
    }
}
