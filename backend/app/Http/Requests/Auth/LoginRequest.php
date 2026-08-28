<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class LoginRequest extends FormRequest
{
    /** Wrong guesses allowed before the door closes, per account per address. */
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Brute-force protection.
     *
     * Counted here rather than with the `throttle` middleware because the
     * middleware counts *every* attempt: a shared office or campus address —
     * much of this app's market — would lock its own users out after five
     * successful sign-ins. Only failures accumulate here, and a success wipes
     * the slate, so the limit only ever bites someone who is guessing.
     *
     * Keyed on email *and* address together. Email alone would let an attacker
     * lock a known victim out of their own account on purpose; address alone is
     * sidestepped from a handful of hosts.
     */
    public function throttleKey(): string
    {
        return 'login|' . Str::lower((string) $this->input('email')) . '|' . $this->ip();
    }

    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), self::MAX_ATTEMPTS)) {
            return;
        }

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw new HttpResponseException(response()->json([
            'message' => "Too many login attempts. Please try again in {$seconds} seconds.",
            'code' => 'too_many_attempts',
            'retry_after' => $seconds,
        ], 429));
    }

    public function recordFailedAttempt(): void
    {
        RateLimiter::hit($this->throttleKey(), self::DECAY_SECONDS);
    }

    public function clearAttempts(): void
    {
        RateLimiter::clear($this->throttleKey());
    }
}
