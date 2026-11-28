<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Http\RateLimiter\DefaultLoginRateLimiter;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Login throttling of HTTP Basic login/password authentication (ApiKeyAuthenticator). The login_throttling of the
 * login form cannot be used on the stateless API firewall: it would count the API key requests too. The limits
 * are those of the login form (config/packages/rate_limiter.yaml), with the same keys: login + IP and IP.
 *
 * Every attempt counts before the password is checked (parallel guesses cannot pass the limit); a successful
 * authentication forgets the attempts of the login and gives the IP its attempt back.
 */
final class HttpBasicThrottle
{
    /** Request attribute: an attempt of this request was counted */
    private const string ATTRIBUTE = '_http_basic_attempt';

    private readonly DefaultLoginRateLimiter $limiter;

    public function __construct(
        #[Autowire(service: 'limiter.http_basic_login_ip')] RateLimiterFactory $ipLimiter,
        #[Autowire(service: 'limiter.http_basic_login')] RateLimiterFactory $loginLimiter,
        #[Autowire('%kernel.secret%')] #[\SensitiveParameter] string $secret,
    ) {
        $this->limiter = new DefaultLoginRateLimiter($ipLimiter, $loginLimiter, $secret);
    }

    /**
     * Counts an attempt of the login/password of the request.
     *
     * @return int|null the minutes to wait when the login or the IP used up its attempts, null when the password may be checked
     */
    public function attempt(Request $request): ?int
    {
        $limit = $this->limiter->consume(self::keyed($request));
        if (!$limit->isAccepted()) {
            return max(1, (int) ceil(($limit->getRetryAfter()->getTimestamp() - time()) / 60));
        }
        $request->attributes->set(self::ATTRIBUTE, true);

        return null;
    }

    /** The request was authenticated: the attempts of its login are forgotten */
    public function succeeded(Request $request): void
    {
        if (true !== $request->attributes->get(self::ATTRIBUTE)) {
            return;
        }
        $request->attributes->remove(self::ATTRIBUTE);
        $this->limiter->reset(self::keyed($request));
    }

    /** DefaultLoginRateLimiter reads the login of the login form: a copy of the request carries the Basic one */
    private static function keyed(Request $request): Request
    {
        $copy = $request->duplicate();
        $copy->attributes->set(SecurityRequestAttributes::LAST_USERNAME, (string) $request->getUser());

        return $copy;
    }
}
