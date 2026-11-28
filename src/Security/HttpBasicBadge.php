<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Http\Authenticator\Passport\Badge\BadgeInterface;

/**
 * Marks the passport of an HTTP Basic authentication (ApiKeyAuthenticator), checked once the credentials are
 * valid: the password of the user was checked (User.try_to_login), or the login was an API key.
 */
final class HttpBasicBadge implements BadgeInterface
{
    public function __construct(public readonly bool $password)
    {
    }

    public function isResolved(): bool
    {
        return true;
    }
}
