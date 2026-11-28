<?php

declare(strict_types=1);

namespace App\Service\Admin\Workflows;

use App\Security\BackUrlValidator;
use Symfony\Component\HttpFoundation\Request;

/** Where a workflow update sends the browser back to: the page it was made from (redirect_to_referer_or). */
final class RefererUrl
{
    /** The referer when it is a page of this site (BackUrlValidator), $default otherwise */
    public function orDefault(Request $request, string $default): string
    {
        return BackUrlValidator::referer($request) ?? $default;
    }
}
