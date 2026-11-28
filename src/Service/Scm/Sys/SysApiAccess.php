<?php

declare(strict_types=1);

namespace App\Service\Scm\Sys;

use App\Security\CurrentUser;
use App\Service\Settings;
use Symfony\Component\HttpFoundation\Request;

/**
 * Guards the repository management web service (SysController: before_action :check_enabled): it must be
 * enabled (Setting sys_api_enabled) and the request must carry its key (Setting sys_api_key).
 */
final class SysApiAccess
{
    /** Body of the 403 answered to a refused request (text/plain) */
    public const string DENIED = 'Access denied. Repository management WS is disabled or key is invalid.';

    public function __construct(
        private readonly Settings $settings,
        private readonly CurrentUser $currentUser,
    ) {
    }

    /**
     * Whether the request may use the web service, which always acts as the anonymous user. Unlike Redmine
     * (params[:key].to_s == Setting.sys_api_key), a blank key never matches: enabling the web service without
     * generating a key must not open it to every request (same rule as MailHandlerWebService).
     */
    public function granted(Request $request): bool
    {
        $this->currentUser->set(null);
        $apiKey = $this->settings->string('sys_api_key');
        $key = SysApiRequest::param($request, 'key');

        return $this->settings->bool('sys_api_enabled') && '' !== $apiKey && \is_scalar($key) && hash_equals($apiKey, (string) $key);
    }
}
