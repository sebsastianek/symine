<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;

/**
 * Port of ApplicationController#validate_back_url (app/controllers/application_controller.rb): the only way a
 * back_url parameter or a referer becomes a redirect target, a Cancel link or a back_url hidden field.
 *
 * A URL is kept when it names no other scheme, host or port than the request, holds no backslash, control
 * character or dot segment, is not one of the login pages and stays under the relative URL root; it is then
 * returned as a local path (with its query string and anchor), so that it can never point to another site
 * or be a javascript: URL.
 */
final class BackUrlValidator
{
    /** RFC 3986 appendix B (Addressable::URI::URIREGEX): scheme, authority, path, query, fragment */
    private const string URI = '~\A(?:([^:/?#]+):)?(?://([^/?#]*))?([^?#]*)(?:\?([^#]*))?(?:#(.*))?\z~s';

    /** validate_back_url: the local path $backUrl points to, null when it must not be used */
    public static function validate(Request $request, mixed $backUrl): ?string
    {
        if (!\is_string($backUrl) || '' === trim($backUrl)) {
            return null;
        }
        if (str_contains(urldecode($backUrl), '..')) {
            return null;
        }
        if (!preg_match(self::URI, $backUrl, $m, \PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        [$scheme, $authority, $path, $query, $fragment] = [$m[1] ?? null, $m[2] ?? null, (string) ($m[3] ?? ''), $m[4] ?? null, $m[5] ?? null];
        if (null !== $scheme && strtolower($scheme) !== strtolower($request->getScheme())) {
            return null;
        }
        if (null !== $authority && !self::sameAuthority($request, $authority)) {
            return null;
        }
        // uri.omit!(:scheme, :authority)
        $url = $path.(null !== $query ? '?'.$query : '').(null !== $fragment ? '#'.$fragment : '');

        // browsers treat a backslash like a slash and remove ASCII tab and newline characters,
        // so that a path like "/\example.com" points to another host
        if (preg_match('/[\\\\\x00-\x1f\x7f]/', $url)) {
            return null;
        }
        // a slash followed by a non-slash character or the end
        if (!preg_match('~\A/(?:[^/]|\z)~', $url)) {
            return null;
        }
        if (preg_match('~(?:\A|/)\.(?:/|\z)~', rawurldecode($path))) {
            return null;
        }
        if (preg_match('~/(login|account/register|account/lost_password)~', $url)) {
            return null;
        }
        // the relative URL root itself or a page under it
        $root = rtrim($request->getBasePath(), '/');
        if ('' !== $root && $url !== $root && !\in_array(substr($url, 0, \strlen($root) + 1), [$root.'/', $root.'?', $root.'#'], true)) {
            return null;
        }

        return $url;
    }

    /** validate_back_url(params[:back_url]): the back_url of the request body or query string */
    public static function param(Request $request): ?string
    {
        return self::validate($request, $request->request->all()['back_url'] ?? $request->query->all()['back_url'] ?? null);
    }

    /** The referer as a local path when it is a page of this site (redirect_to_referer_or), null otherwise */
    public static function referer(Request $request): ?string
    {
        return self::validate($request, $request->headers->get('referer'));
    }

    /** Whether the authority ([userinfo@]host[:port]) names no other host or port than the request */
    private static function sameAuthority(Request $request, string $authority): bool
    {
        $at = strrpos($authority, '@');
        $hostPort = false !== $at ? substr($authority, $at + 1) : $authority;
        if (!preg_match('~\A(\[[^\]]*\]|[^:\[\]]*)(?::(.*))?\z~s', $hostPort, $a)) {
            return false;
        }
        $host = $a[1];
        $port = $a[2] ?? '';
        // Addressable::URI::InvalidURIError
        if ('' !== $port && !ctype_digit($port)) {
            return false;
        }
        if ('' !== $host && strtolower($host) !== strtolower($request->getHost())) {
            return false;
        }

        return '' === $port || (int) $port === (int) $request->getPort();
    }
}
