<?php

declare(strict_types=1);

namespace App\Security\Twofa;

/** The outcome of a code entered at the second login step (TwofaLoginFlow::checkCode()). */
enum TwofaCodeCheck
{
    /** The code is valid: the user may be logged in */
    case Valid;
    /** Wrong code: another one may be entered */
    case Invalid;
    /** No more code may be entered (twofa_too_many_tries): the pending login is forgotten */
    case TooManyTries;
}
