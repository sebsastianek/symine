<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\KeyAuthScope;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * ApplicationController#api_session: an API request (json/xml) never uses the browser session of the user.
 * It gets an empty, transient session (Rails' NullSession) instead: nothing is read from the session of the
 * cookie, and nothing written during the request is saved or sent back as a session cookie. This is what
 * makes the CSRF exemption of API requests (CsrfSubscriber) safe for actions that keep state in the session
 * (e.g. the password recovery token).
 */
final class ApiSessionSubscriber implements EventSubscriberInterface
{
    /** Name of the transient session: never the name of the real session cookie */
    public const string SESSION_NAME = 'symine_api_null_session';

    public static function getSubscribedEvents(): array
    {
        return [
            // before the SessionListener (128), which then leaves the request's session alone
            KernelEvents::REQUEST => ['onRequest', 192],
            // just before the SessionListener (-1000), which saves started sessions and sets their cookie
            KernelEvents::RESPONSE => ['onResponse', -990],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !KeyAuthScope::isApiRequest($request)) {
            return;
        }
        $request->setSession(new Session(new MockArraySessionStorage(self::SESSION_NAME)));
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->hasSession(true)) {
            return;
        }
        $session = $request->getSession();
        if (self::SESSION_NAME === $session->getName() && $session->isStarted()) {
            // closes the transient session (nothing is persisted): the SessionListener sends no cookie for it
            $session->save();
        }
    }
}
