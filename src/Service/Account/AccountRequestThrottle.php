<?php

declare(strict_types=1);

namespace App\Service\Account;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Lost password requests and registrations, counted per IP and per e-mail address (config/packages/rate_limiter.yaml),
 * so that a client cannot have e-mails sent at will. Redmine has no such limit. A request is counted whether the
 * address is known or not: the answer does not tell which addresses have an account.
 */
final class AccountRequestThrottle
{
    public function __construct(
        #[Autowire(service: 'limiter.lost_password_ip')] private readonly RateLimiterFactory $lostPasswordIp,
        #[Autowire(service: 'limiter.lost_password_mail')] private readonly RateLimiterFactory $lostPasswordMail,
        #[Autowire(service: 'limiter.registration_ip')] private readonly RateLimiterFactory $registrationIp,
        #[Autowire(service: 'limiter.registration_mail')] private readonly RateLimiterFactory $registrationMail,
    ) {
    }

    /** Counts a request for the password recovery e-mail: false when the IP or the address used up its requests */
    public function lostPassword(Request $request, string $mail): bool
    {
        return self::consume($this->lostPasswordIp, $this->lostPasswordMail, $request, $mail);
    }

    /** Counts a registration (account created, e-mail sent): false when the IP or the address used up its registrations */
    public function registration(Request $request, string $mail): bool
    {
        return self::consume($this->registrationIp, $this->registrationMail, $request, $mail);
    }

    private static function consume(RateLimiterFactory $byIp, RateLimiterFactory $byMail, Request $request, string $mail): bool
    {
        // both limits count the request, even when the first one refuses it
        $ip = $byIp->create('ip-'.$request->getClientIp())->consume()->isAccepted();
        $address = $byMail->create('mail-'.mb_strtolower(trim($mail)))->consume()->isAccepted();

        return $ip && $address;
    }
}
