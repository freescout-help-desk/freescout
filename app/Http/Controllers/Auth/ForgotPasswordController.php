<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\SendsPasswordResetEmails;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Cache\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\Events\Lockout;

class ForgotPasswordController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling password reset emails and
    | includes a trait which assists in sending these notifications from
    | your application to your users. Feel free to explore this trait.
    |
    */

    use SendsPasswordResetEmails;

    // Max reset password requests from one IP per period.
    const THROTTLE_ATTEMPTS = 5;

    // Minutes
    const THROTTLE_PERIOD = 1;

    // Max reset password requests for one email address per period.
    const EMAIL_THROTTLE_ATTEMPTS = 5;

    // Minutes
    const EMAIL_THROTTLE_PERIOD = 60;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('guest');
    }

    /**
     * Send a reset link to the given user.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
     */
    public function sendResetLinkEmail(Request $request)
    {
        $this->validateEmail($request);

        // https://github.com/freescout-help-desk/freescout/security/advisories/GHSA-jvmv-2qcp-7855
        // Every request is counted, whether the email exists or not, and the counters
        // are never cleared by a successful one. Otherwise it is possible to mail bomb
        // a user and to find out which emails are registered.
        $limits = $this->resetEmailLimits($request);
        $limiter = app(RateLimiter::class);

        foreach ($limits as $key => $limit) {
            if ($limiter->tooManyAttempts($key, $limit['attempts'], $limit['period'])) {
                event(new Lockout($request));
                return $this->sendLockoutResponse($limiter->availableIn($key));
            }
        }

        // Count the request before sending the email, as sending may be slow or fail.
        foreach ($limits as $key => $limit) {
            $limiter->hit($key, $limit['period']);
        }

        // We will send the password reset link to this user.
        $this->broker()->sendResetLink(
            $request->only('email')
        );

        // For security purposes always return an identical response regardless of whether the email exists.
        return $this->sendResetLinkResponse(__('If an account exists for this email, you will receive a password reset link.'));
    }

    protected function resetEmailLimits(Request $request)
    {
        return [
            strtolower($request->ip()).'|reset_email_password' => [
                'attempts' => self::THROTTLE_ATTEMPTS,
                'period'   => self::THROTTLE_PERIOD,
            ],
            // Limits requests for one address coming from many IPs.
            sha1(strtolower($request->input('email'))).'|reset_email_password_address' => [
                'attempts' => self::EMAIL_THROTTLE_ATTEMPTS,
                'period'   => self::EMAIL_THROTTLE_PERIOD,
            ],
        ];
    }

    protected function sendLockoutResponse($seconds)
    {
        throw ValidationException::withMessages([
            'email' => [trans('auth.throttle', ['seconds' => $seconds])],
        ])->status(423);
    }
}
