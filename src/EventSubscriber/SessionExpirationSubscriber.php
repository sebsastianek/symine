<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\I18n\Localizer;
use App\Security\ApiRequestMatcher;
use App\Security\AutologinHandler;
use App\Security\LoginEntryPoint;
use App\Service\Settings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * ApplicationController#session_expiration: the "Session maximum lifetime" (session_lifetime) and "Session
 * inactivity timeout" (session_timeout) settings, in minutes (0: disabled).
 *
 * The time of the login and of the last request are kept in the session (session[:ctime], session[:atime] of
 * Redmine < 4; Redmine 4+ keeps them on the session token). Like the updated_on of that token
 * (User.verify_session_token), the time of the last request is written at most once a minute.
 *
 * An expired session is dropped before the firewall reads it: the user is logged out, then logged in again by
 * the autologin cookie when there is a valid one (try_to_autologin starts a new session), otherwise sent to the
 * login page with error_session_expired (require_login). API requests never use the session.
 */
final class SessionExpirationSubscriber implements EventSubscriberInterface
{
    public const string SESSION_CTIME = 'ctime';
    public const string SESSION_ATIME = 'atime';

    /** The security token of the "main" firewall in the session */
    private const string TOKEN_KEY = '_security_main';

    /** Assets of the login page: not application pages, they do not use the session */
    private const array IGNORED_ROUTES = ['theme_asset', 'theme_generated_css'];

    public function __construct(
        private readonly Settings $settings,
        private readonly Localizer $i18n,
        private readonly LoginEntryPoint $entryPoint,
        private readonly AutologinHandler $autologin,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // after the router (32), before the firewall (8) reads the security token of the session
            KernelEvents::REQUEST => ['onRequest', 9],
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    /** ApplicationController#start_user_session (form login, second factor, autologin, registration) */
    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        if ('main' !== $event->getFirewallName() || !$request->hasSession()) {
            return;
        }
        $session = $request->getSession();
        $now = time();
        $session->set(self::SESSION_CTIME, $now);
        $session->set(self::SESSION_ATIME, $now);
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || ApiRequestMatcher::isApiRequest($request) || !$request->hasPreviousSession()) {
            return;
        }
        $route = (string) $request->attributes->get('_route');
        if (str_starts_with($route, '_') || \in_array($route, self::IGNORED_ROUTES, true)) {
            return;
        }
        $session = $request->getSession();
        if (!$session->has(self::TOKEN_KEY)) {
            return;
        }
        $now = time();
        if (!$this->expired($session, $now)) {
            $atime = $session->get(self::SESSION_ATIME);
            if (!\is_int($atime) || $atime <= $now - 60) {
                $session->set(self::SESSION_ATIME, $now);
            }

            return;
        }

        // logged_user = nil: a new, empty session; the CSRF tokens of the page that sent the request stay valid
        // (Rails checks them before the session expiration)
        $csrf = array_filter($session->all(), static fn (string $key): bool => str_starts_with($key, SessionTokenStorage::SESSION_NAMESPACE.'/'), \ARRAY_FILTER_USE_KEY);
        $session->invalidate();
        foreach ($csrf as $key => $value) {
            $session->set($key, $value);
        }
        if ($this->autologin->accepts($request->cookies->get(AutologinHandler::COOKIE_NAME))) {
            // try_to_autologin: the firewall logs the user in again
            return;
        }
        $session->getFlashBag()->add('error', $this->i18n->l('error_session_expired'));
        if ('signin' !== $route) {
            $event->setResponse($this->entryPoint->start($request));
        }
    }

    /** ApplicationController#session_expired?: a session without the time of the login or of the last request is expired */
    private function expired(SessionInterface $session, int $now): bool
    {
        $lifetime = $this->settings->int('session_lifetime');
        if ($lifetime > 0) {
            $ctime = $session->get(self::SESSION_CTIME);
            if (!\is_int($ctime) || $now - $ctime > $lifetime * 60) {
                return true;
            }
        }
        $timeout = $this->settings->int('session_timeout');
        if ($timeout > 0) {
            $atime = $session->get(self::SESSION_ATIME);
            if (!\is_int($atime) || $now - $atime > $timeout * 60) {
                return true;
            }
        }

        return false;
    }
}
