<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The security headers Rails adds to every response (action_dispatch.default_headers, which Redmine keeps):
 * no framing by other sites, no MIME sniffing, no full URL in the Referer sent to other origins. A response
 * that already has one of them (attachment, theme and repository downloads set their own nosniff and CSP)
 * keeps its own value. Strict-Transport-Security is sent on HTTPS requests only, so a plain HTTP install
 * (local use, e.g. http://localhost:8080) is not pinned to HTTPS.
 */
final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public const array HEADERS = [
        'X-Frame-Options' => 'SAMEORIGIN',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
    ];

    public const string HSTS = 'max-age=31536000';

    public static function getSubscribedEvents(): array
    {
        // after the listeners that build or adjust the response
        return [KernelEvents::RESPONSE => ['onResponse', -64]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $headers = $event->getResponse()->headers;
        foreach (self::HEADERS as $name => $value) {
            if (!$headers->has($name)) {
                $headers->set($name, $value);
            }
        }
        if ($event->getRequest()->isSecure() && !$headers->has('Strict-Transport-Security')) {
            $headers->set('Strict-Transport-Security', self::HSTS);
        }
    }
}
