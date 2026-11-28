<?php

declare(strict_types=1);

namespace App\Tests\Auth;

/**
 * Codes of the second login step: 3 per password entry (AccountController#twofa) and, whatever the password
 * entries, 10 wrong ones per user and hour (TwofaCodeThrottle).
 */
final class TwofaCodeThrottleTest extends AuthWebTestCase
{
    /** Enters the password, then $codes wrong codes; the location of the last answer */
    private function wrongCodes(int $codes): string
    {
        $this->login('jsmith');
        self::assertStringEndsWith('/account/twofa/confirm', $this->location());
        $csrf = $this->csrfFrom('/account/twofa/confirm');
        for ($i = 0; $i < $codes; ++$i) {
            $this->client->request('POST', '/account/twofa', ['twofa_code' => '000000', '_token' => $csrf]);
        }

        return $this->location();
    }

    private function validCode(): void
    {
        $this->login('jsmith');
        $this->client->request('POST', '/account/twofa', ['twofa_code' => $this->totpCode(), '_token' => $this->csrfFrom('/account/twofa/confirm')]);
    }

    public function testWrongCodesAreLimitedAcrossPasswordEntries(): void
    {
        $this->pairTotp('jsmith');
        for ($i = 0; $i < 3; ++$i) {
            // the third wrong code ends the pending login (twofa_too_many_tries)
            self::assertStringEndsWith('/', $this->wrongCodes(3));
        }
        self::assertStringEndsWith('/account/twofa/confirm', $this->wrongCodes(1));
        // 10 wrong codes: even the right one is not checked any more, and the pending login is over
        $this->client->request('POST', '/account/twofa', ['twofa_code' => $this->totpCode(), '_token' => $this->csrfFrom('/account/twofa/confirm')]);
        self::assertStringEndsWith('/', $this->location());
        self::assertStringContainsString('Too many tries.', $this->flash());
        self::assertSame(0, (int) $this->sql("SELECT COUNT(*) FROM tokens WHERE action = 'twofa_session'"));
        self::assertFalse($this->isLoggedIn());
        // a new password entry gives no more codes
        $this->validCode();
        self::assertStringEndsWith('/', $this->location());
        self::assertFalse($this->isLoggedIn());
        // the codes of the other users are counted apart
        $this->pairTotp('dlopper', 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
        $this->login('dlopper');
        $this->client->request('POST', '/account/twofa', ['twofa_code' => $this->totpCode('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'), '_token' => $this->csrfFrom('/account/twofa/confirm')]);
        self::assertStringEndsWith('/my/page', $this->location());
    }

    public function testValidCodeForgetsTheWrongOnes(): void
    {
        $this->pairTotp('jsmith');
        for ($round = 0; $round < 2; ++$round) {
            for ($i = 0; $i < 3; ++$i) {
                $this->wrongCodes(3);
            }
            $this->resetTotpReplay('jsmith');
            $this->validCode();
            self::assertStringEndsWith('/my/page', $this->location(), 'round '.$round);
            self::assertTrue($this->isLoggedIn());
        }
    }
}
