<?php

namespace App\Traits;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * #2047: step-up password confirmation for destructive or privilege-granting
 * Livewire actions.
 *
 * The gate lives in the ACTION, never only in Blade: a Livewire method is
 * callable directly through `/livewire/update`. A successful confirmation
 * records the framework's conventional `auth.password_confirmed_at` session
 * key, so `config('auth.password_timeout')` (AUTH_PASSWORD_TIMEOUT) is the
 * single knob for how long a confirmation lasts.
 *
 * Flows that must be fresh on every action (backup restore, owner decision
 * #1) call `verifyPasswordConfirmation(remember: false)` and ignore the
 * session timestamp entirely.
 *
 * The trait deliberately mirrors `auth/changepassword.blade.php`: the same
 * per-account throttle (#1719), the same generic Persian error, and the same
 * plaintext reset in `finally` (#1912) so no password survives in the
 * Livewire snapshot.
 */
trait ConfirmsPassword
{
    public bool $showPasswordConfirmModal = false;

    public string $confirmPassword = '';

    protected const PASSWORD_CONFIRM_THROTTLE_MAX_ATTEMPTS = 5;

    protected const PASSWORD_CONFIRM_THROTTLE_DECAY = 900;

    /**
     * Has this session confirmed the password inside password_timeout?
     */
    protected function passwordConfirmedRecently(): bool
    {
        $confirmedAt = session('auth.password_confirmed_at');

        if (! is_numeric($confirmedAt)) {
            return false;
        }

        $timeout = (int) config('auth.password_timeout', 10800);

        return (time() - (int) $confirmedAt) <= $timeout;
    }

    /**
     * Ask for the password without running the action.
     */
    protected function openPasswordConfirmation(): void
    {
        $this->confirmPassword = '';
        $this->showPasswordConfirmModal = true;
        $this->resetValidation('confirmPassword');
    }

    /**
     * Dismiss the prompt and drop the plaintext password.
     */
    public function cancelPasswordConfirmation(): void
    {
        $this->confirmPassword = '';
        $this->showPasswordConfirmModal = false;
        $this->resetValidation('confirmPassword');
    }

    /**
     * Verify the submitted password against the acting account.
     *
     * Throws a validation error on failure, so the caller does nothing else.
     * On success the timestamp is recorded (unless `$remember` is false) and
     * the prompt closes. The plaintext is always dropped.
     *
     * @throws ValidationException
     */
    protected function verifyPasswordConfirmation(bool $remember = true): void
    {
        try {
            if ($this->confirmPassword === '') {
                throw ValidationException::withMessages([
                    'confirmPassword' => 'رمز عبور الزامی است.',
                ]);
            }

            $user = auth()->user();

            if (! $user instanceof User) {
                abort(403);
            }

            $this->ensurePasswordConfirmationIsNotRateLimited();

            if (! Hash::check($this->confirmPassword, $user->password)) {
                // Only a wrong guess burns budget; the rate limiter itself
                // hashes nothing, so the key is hashed below.
                RateLimiter::hit($this->passwordConfirmationThrottleKey(), self::PASSWORD_CONFIRM_THROTTLE_DECAY);

                throw ValidationException::withMessages([
                    'confirmPassword' => 'رمز عبور اشتباه است.',
                ]);
            }

            RateLimiter::clear($this->passwordConfirmationThrottleKey());

            if ($remember) {
                session()->put('auth.password_confirmed_at', time());
            }

            $this->showPasswordConfirmModal = false;
        } finally {
            // #1912: never let the confirmed password travel in the snapshot.
            $this->confirmPassword = '';
        }
    }

    /**
     * #1719: five wrong confirmations per account per 15 minutes.
     */
    protected function ensurePasswordConfirmationIsNotRateLimited(): void
    {
        $key = $this->passwordConfirmationThrottleKey();

        if (! RateLimiter::tooManyAttempts($key, self::PASSWORD_CONFIRM_THROTTLE_MAX_ATTEMPTS)) {
            return;
        }

        $seconds = RateLimiter::availableIn($key);

        throw ValidationException::withMessages([
            'confirmPassword' => __('auth.change_password_throttle', [
                'minutes' => max(1, (int) ceil($seconds / 60)),
            ]),
        ]);
    }

    /**
     * Account-scoped, IP-independent, hashed throttle key.
     */
    protected function passwordConfirmationThrottleKey(): string
    {
        return 'confirm-password-account:'.hash('sha256', 'user:'.(string) auth()->id());
    }
}
