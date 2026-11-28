<?php

declare(strict_types=1);

namespace App\Twig;

use App\Security\BackUrlValidator;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * validate_back_url() for the templates (ApplicationController's helper_method :validate_back_url): every
 * back_url rendered into a Cancel link or a back_url hidden field goes through it, like Redmine's
 * back_url_hidden_field_tag and cancel_button_tag.
 */
final class BackUrlExtension extends AbstractExtension
{
    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('validate_back_url', $this->validate(...)),
        ];
    }

    /** The local path of $url, null when it is not a valid back_url */
    public function validate(mixed $url): ?string
    {
        $request = $this->requestStack->getCurrentRequest();

        return null !== $request ? BackUrlValidator::validate($request, $url) : null;
    }
}
