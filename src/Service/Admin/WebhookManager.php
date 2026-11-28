<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\Project;
use App\Entity\ProjectWebhook;
use App\Entity\User;
use App\Entity\Webhook;
use App\I18n\Localizer;
use App\Security\Authorization;
use App\Service\Settings;
use App\Webhook\WebhookEndpointValidator;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Webhook model logic (app/models/webhook.rb): safe attributes, validation (incl. the
 * WebhookEndpointValidator SSRF checks), setable projects and events.
 * Delivery itself is done by the notification/webhook listeners.
 */
final class WebhookManager
{
    /** WHATWG "bad ports" (lib/webhook_endpoint_validator.rb) */
    public const array BAD_PORTS = WebhookEndpointValidator::BAD_PORTS;

    /** @var array<string, list<string>> event types => actions (WebhookPayload.events) */
    public const array EVENTS = [
        'issue' => ['created', 'updated', 'deleted'],
        'news' => ['created', 'updated', 'deleted'],
        'time_entry' => ['created', 'updated', 'deleted'],
        'version' => ['created', 'updated', 'deleted'],
        'wiki_page' => ['created', 'updated', 'deleted'],
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Authorization $auth,
        private readonly Settings $settings,
        private readonly Localizer $i18n,
    ) {
    }

    public function enabled(): bool
    {
        return $this->settings->bool('webhooks_enabled');
    }

    public function isEditable(Webhook $webhook, User $user): bool
    {
        return $user->admin || $webhook->user->id === $user->id;
    }

    /** @return list<string> */
    public static function eventNames(): array
    {
        $out = [];
        foreach (self::EVENTS as $type => $actions) {
            foreach ($actions as $a) {
                $out[] = $type.'.'.$a;
            }
        }

        return $out;
    }

    /** @return list<Webhook> the webhooks of the user, by URL (the list of /webhooks) */
    public function ownedBy(User $user): array
    {
        return $this->em->createQuery('SELECT w FROM App\Entity\Webhook w WHERE w.user = :u ORDER BY w.url')->setParameter('u', $user->id)->getResult();
    }

    /** @return list<Webhook> every webhook, by owner then URL (the list of Administration > Webhooks) */
    public function allByOwner(): array
    {
        return $this->em->createQuery('SELECT w, u FROM App\Entity\Webhook w JOIN w.user u ORDER BY u.firstname, u.lastname, w.url')->getResult();
    }

    /** Projects where the webhook owner has the use_webhooks permission, ordered by lft */
    public function setableProjects(User $owner): array
    {
        $cond = $this->auth->allowedToCondition('use_webhooks', 'p.id', $owner);

        return $this->em->createQuery("SELECT p FROM App\Entity\Project p WHERE $cond ORDER BY p.lft")->getResult();
    }

    /** @return list<int> */
    public function projectIds(Webhook $webhook): array
    {
        return array_values(array_map(static fn (ProjectWebhook $l) => (int) $l->project->id, $webhook->projectLinks->toArray()));
    }

    /**
     * Assigns safe attributes (url, secret, active, events, project_ids).
     *
     * @param array<string, mixed> $attrs
     */
    public function assign(Webhook $webhook, array $attrs, User $current): void
    {
        if (\array_key_exists('url', $attrs)) {
            $webhook->url = trim((string) $attrs['url']);
        }
        if (\array_key_exists('secret', $attrs)) {
            $secret = (string) $attrs['secret'];
            // the secret of another user's webhook is kept when left blank
            if (!('' === trim($secret) && null !== $webhook->id && $webhook->user->id !== $current->id)) {
                $webhook->secret = '' === $secret ? null : $secret;
            }
        }
        if (\array_key_exists('active', $attrs)) {
            $webhook->active = \in_array($attrs['active'], ['1', 1, true, 'true'], true);
        }
        if (\array_key_exists('events', $attrs)) {
            $webhook->events = array_values(array_filter(array_map('strval', (array) $attrs['events']), static fn ($e) => '' !== $e));
        }
        if (\array_key_exists('project_ids', $attrs)) {
            $wanted = array_map('intval', array_filter((array) $attrs['project_ids'], static fn ($v) => '' !== (string) $v));
            $setable = array_map(static fn (Project $p) => $p->id, $this->setableProjects($webhook->user));
            $wanted = array_values(array_intersect($wanted, $setable));
            foreach ($webhook->projectLinks->toArray() as $link) {
                if (!\in_array($link->project->id, $wanted, true)) {
                    $webhook->projectLinks->removeElement($link);
                }
            }
            $existing = $this->projectIds($webhook);
            foreach ($wanted as $pid) {
                if (!\in_array($pid, $existing, true) && ($p = $this->em->find(Project::class, $pid))) {
                    $link = new ProjectWebhook();
                    $link->project = $p;
                    $link->webhook = $webhook;
                    $webhook->projectLinks->add($link);
                }
            }
        }
    }

    /** @return list<string> full error messages */
    public function validate(Webhook $webhook): array
    {
        $errors = [];
        $label = fn (string $f) => $this->i18n->l('field_'.$f);
        if ('' === trim($webhook->url)) {
            $errors[] = $label('url').' '.$this->i18n->l('activerecord.errors.messages.blank');
        } elseif (mb_strlen($webhook->url) > 2000) {
            $errors[] = $label('url').' '.$this->i18n->l('activerecord.errors.messages.too_long', ['count' => 2000]);
        } elseif (!self::isSafeUrl($webhook->url)) {
            $errors[] = $label('url').' '.$this->i18n->l('activerecord.errors.messages.invalid');
        }
        if (null !== $webhook->secret && mb_strlen($webhook->secret) > 255) {
            $errors[] = $label('secret').' '.$this->i18n->l('activerecord.errors.messages.too_long', ['count' => 255]);
        }
        if (!\is_array($webhook->events) || [] !== array_diff($webhook->getEvents(), self::eventNames())) {
            $errors[] = $this->i18n->l('label_webhook_events').' '.$this->i18n->l('activerecord.errors.messages.invalid');
        }

        return $errors;
    }

    public function save(Webhook $webhook): void
    {
        $webhook->updatedAt = new \DateTimeImmutable();
        $this->em->persist($webhook);
        $this->em->flush();
    }

    public function delete(Webhook $webhook): void
    {
        $this->em->remove($webhook);
        $this->em->flush();
    }

    /** WebhookEndpointValidator.safe_webhook_uri? (the checks of the delivery, App\Webhook\WebhookEndpointValidator) */
    public static function isSafeUrl(string $url): bool
    {
        return (new WebhookEndpointValidator())->isSafe($url);
    }
}
