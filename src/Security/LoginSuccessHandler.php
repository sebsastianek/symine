<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\Authentication\DefaultAuthenticationSuccessHandler;
use Symfony\Component\Security\Http\ParameterBagUtils;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Where the login form sends the user once authenticated (AccountController#successful_authentication:
 * redirect_back_or_default my_page_path): the back_url when BackUrlValidator accepts it, the my page otherwise.
 * Symfony's default handler would follow any absolute http(s) URL.
 */
final class LoginSuccessHandler extends DefaultAuthenticationSuccessHandler
{
    use TargetPathTrait;

    protected function determineTargetUrl(Request $request): string
    {
        if ($this->options['always_use_default_target_path']) {
            return $this->options['default_target_path'];
        }
        $back = BackUrlValidator::validate($request, ParameterBagUtils::getRequestParameterValue($request, $this->options['target_path_parameter']));
        // the page the firewall remembered when it asked for the login
        $firewall = $this->getFirewallName();
        if (null === $back && null !== $firewall && $request->hasSession() && !$request->attributes->getBoolean('_stateless')
            && null !== ($saved = $this->getTargetPath($request->getSession(), $firewall))) {
            $this->removeTargetPath($request->getSession(), $firewall);
            $back = BackUrlValidator::validate($request, $saved);
        }

        // the path holds the relative URL root already: made absolute so that HttpUtils does not add it again
        return null !== $back ? $request->getSchemeAndHttpHost().$back : $this->options['default_target_path'];
    }
}
