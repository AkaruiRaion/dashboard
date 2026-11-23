<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Authentication\HybridAuthenticationService;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use MoonShine\Laravel\Http\Requests\LoginFormRequest;
use MoonShine\Laravel\MoonShineAuth;

class HybridLoginRequest extends LoginFormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string', 'max:4096'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        try {
            $user = app(HybridAuthenticationService::class)->authenticate(
                $this->validated('username'),
                $this->validated('password'),
            );
        } catch (ValidationException $exception) {
            RateLimiter::hit($this->getThrottleKey());

            throw $exception;
        }

        MoonShineAuth::getGuard()->login(
            $user,
            $user->auth_source === 'local' && $this->boolean('remember'),
        );

        $this->session()->regenerate();
        $this->session()->forget('url.intended');
        Inertia::clearHistory();

        RateLimiter::clear($this->getThrottleKey());
    }

    protected function prepareForValidation(): void
    {
        $username = $this->input('username');

        if (is_string($username)) {
            $this->merge(['username' => Str::lower(trim($username))]);
        }
    }
}
