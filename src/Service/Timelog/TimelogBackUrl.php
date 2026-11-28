<?php

declare(strict_types=1);

namespace App\Service\Timelog;

use App\Security\BackUrlValidator;
use Symfony\Component\HttpFoundation\Request;

/** Where the time log sends the user back to when the request gives no back_url: the page it came from. */
final class TimelogBackUrl
{
    /** The back_url parameter of the request when validate_back_url accepts it ('' otherwise) */
    public static function param(Request $request): string
    {
        return BackUrlValidator::param($request) ?? '';
    }

    /**
     * After a deletion without a valid back_url: the referring page, unless it is a page of a deleted entry
     * (null: the caller falls back to its default).
     */
    public static function afterDestroy(Request $request): ?string
    {
        if ('' === self::param($request) && null !== ($ref = BackUrlValidator::referer($request))) {
            if (!preg_match('#\A[^?\#]*/time_entries/\d+#', $ref)) {
                return $ref;
            }
        }

        return null;
    }

    /** The back_url of the context menu links: the valid back_url given, else the path of the referring page */
    public static function ofContextMenu(Request $request): string
    {
        $back = self::param($request);

        return '' !== $back ? $back : (BackUrlValidator::referer($request) ?? '');
    }
}
