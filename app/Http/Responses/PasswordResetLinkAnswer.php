<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;

/**
 * "Forgot password" for an address with no account, or asked again too soon: the same answer as when a link was sent,
 * so the page does not tell a stranger which addresses are staff.
 */
final class PasswordResetLinkAnswer extends SuccessfulPasswordResetLinkRequestResponse implements FailedPasswordResetLinkRequestResponse
{
    public function __construct()
    {
        parent::__construct(Password::RESET_LINK_SENT);
    }
}
