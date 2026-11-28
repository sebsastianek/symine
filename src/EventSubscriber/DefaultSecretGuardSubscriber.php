<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Refuses to serve HTTP requests in the prod environment while APP_SECRET is empty or still one of the values
 * published with Symine (.env, the former docker-compose.yml default...): the secret signs the remember-me
 * cookies, the CSRF tokens and the login links, so a known value lets anybody forge them. The console (and the
 * cache:warmup of the Docker image build, which runs without the secret) is not concerned.
 */
final class DefaultSecretGuardSubscriber implements EventSubscriberInterface
{
    /** Secrets that are not secret: committed in .env / .env.test or former defaults of docker-compose.yml */
    public const array KNOWN_SECRETS = ['', 'change-me', 'change-me-symine-dev-secret', '$ecretf0rt3st'];

    public const string MESSAGE = 'Symine is not configured: APP_SECRET is empty or has a published default value. '
        .'Set APP_SECRET (SYMINE_APP_SECRET with docker compose) to a random string, e.g. the output of "openssl rand -hex 32", and restart.';

    public function __construct(
        #[Autowire('%kernel.environment%')] private readonly string $environment,
        #[Autowire('%env(default::APP_SECRET)%')] #[\SensitiveParameter] private readonly ?string $secret,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // before anything else: routing, the firewalls, the session
        return [KernelEvents::REQUEST => ['onRequest', 4096]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if ('prod' !== $this->environment || !$event->isMainRequest() || !self::isKnownSecret($this->secret)) {
            return;
        }
        $this->logger?->critical(self::MESSAGE);
        $event->setResponse(new Response(self::MESSAGE, Response::HTTP_INTERNAL_SERVER_ERROR, ['Content-Type' => 'text/plain; charset=utf-8']));
    }

    public static function isKnownSecret(?string $secret): bool
    {
        return \in_array(trim((string) $secret), self::KNOWN_SECRETS, true);
    }
}
