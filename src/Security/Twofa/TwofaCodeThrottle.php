<?php

declare(strict_types=1);

namespace App\Security\Twofa;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Codes entered at the second login step, counted per user (limiter "twofa_code": 10 per hour). Redmine allows
 * 3 codes per successful password entry and relies on the throttling of the password entry, but a successful
 * password entry resets that throttling: the codes are limited on their own, whatever the password entries.
 * Each entry counts before the code is checked; a valid code forgets the count of the user.
 */
final class TwofaCodeThrottle
{
    public function __construct(
        #[Autowire(service: 'limiter.twofa_code')] private readonly RateLimiterFactory $limiter,
    ) {
    }

    /** Counts a code entry: false when the user used up the entries of the period (the code is not to be checked) */
    public function attempt(User $user): bool
    {
        return $this->limiter->create('user-'.$user->id)->consume()->isAccepted();
    }

    /** A valid code was entered */
    public function succeeded(User $user): void
    {
        $this->limiter->create('user-'.$user->id)->reset();
    }
}
