<?php

namespace Sh4msi\FilamentOtp\Http\Livewire\Auth;

use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Form;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\Notification;
use Filament\Pages\SimplePage;
use Filament\Panel;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Sh4msi\FilamentOtp\Events\TokenSent;
use Sh4msi\FilamentOtp\FilamentOtp;

/**
 * @property Form $form
 * @property Schema $multiFactorChallengeForm
 */
#[\AllowDynamicProperties]
class ConfirmOTP extends SimplePage
{
    use InteractsWithForms;
    use WithRateLimiting;

    public $token = '';

    public string $loginId = '';

    #[Locked]
    public ?string $userUndertakingMultiFactorAuthentication = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $multiFactorData = [];

    public function getView(): string
    {
        return 'filament-otp::livewire.confirm-otp';
    }

    public function mount(): void
    {
        if (Filament::auth()->check()) {
            redirect()->intended(Filament::getUrl());
        }

        if (! session()->has('loginId')) {
            $this->redirect($this->getLoginUrl());

            return;
        }

        $this->loginId = (string) session()->get('loginId', '');
        $this->form->fill();
    }

    public function getLoginUrl(): string
    {
        try {
            $panel = Filament::getCurrentPanel() ?? Filament::getDefaultPanel();
        } catch (\Throwable) {
            $panel = null;
        }

        if ($panel && method_exists($panel, 'hasLogin') && $panel->hasLogin()) {
            return $panel->getLoginUrl();
        }

        if ($panel && Route::has("filament-otp.{$panel->getId()}.login")) {
            return route("filament-otp.{$panel->getId()}.login");
        }

        if (Route::has('filament-otp.login')) {
            return route('filament-otp.login');
        }

        return url('/');
    }

    protected function getFormSchema(): array
    {
        $gridClass = class_exists(Grid::class)
            ? Grid::class
            : 'Filament\Forms\Components\Grid';

        $viewClass = class_exists(View::class)
            ? View::class
            : 'Filament\Forms\Components\View';

        return [
            $gridClass::make([
                'default' => 1,
                'md' => 12,
            ])
                ->columnSpanFull()
                ->schema([
                    TextInput::make('token')
                        ->label(__('filament-otp::filament-otp.confirm.fields.token.label'))
                        ->required()
                        ->columnSpan([
                            'default' => 1,
                            'md' => session()->has('token') ? 8 : 12,
                        ])
                        // Avoid ->numeric() because NumberStateCast strips leading zeros from OTP codes.
                        ->when(
                            config('filament-otp.token_type') === 'number',
                            fn (TextInput $input): TextInput => $input->rule('digits:' . config('filament-otp.token_count')),
                        )
                        ->length(config('filament-otp.token_count')),

                    $viewClass::make('filament-otp::livewire.resend-token')
                        ->visible(session()->has('token'))
                        ->columnSpan([
                            'default' => 1,
                            'md' => 4,
                        ]),
                ]),
        ];
    }

    public function updatedToken($value): void
    {
        $this->token = $this->sanitizeToken((string) $value);
    }

    public function getHeading(): string | Htmlable
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return __('filament-panels::auth/pages/login.multi_factor.heading');
        }

        return __('filament-otp::filament-otp.confirm.heading');
    }

    public function getSubheading(): string | Htmlable | null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return __('filament-panels::auth/pages/login.multi_factor.subheading');
        }

        return null;
    }

    public function defaultMultiFactorChallengeForm(Schema $schema): Schema
    {
        return $schema
            ->components(function (): array {
                $user = $this->getUserUndertakingMultiFactorAuthentication();

                if (! $user || ! class_exists(MultiFactorChallenge::class)) {
                    return [];
                }

                $challenge = MultiFactorChallenge::make();
                $reflection = new \ReflectionClass($challenge);
                $method = $reflection->hasMethod('getFormComponents')
                    ? 'getFormComponents'
                    : 'getSchemaComponents';

                /** @var array<mixed> */
                return $reflection->getMethod($method)->invoke($challenge, $user);
            })
            ->statePath('multiFactorData');
    }

    public function multiFactorChallengeForm(Schema $schema): Schema
    {
        return $schema;
    }

    public function cancelMultiFactorChallenge(): mixed
    {
        $this->userUndertakingMultiFactorAuthentication = null;
        $this->multiFactorData = [];
        $this->resetErrorBag();

        return $this->redirect($this->getLoginUrl());
    }

    /**
     * @throws ValidationException
     */
    public function authenticate()
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return $this->authenticateMultiFactorChallenge();
        }

        $this->token = $this->sanitizeToken((string) $this->token);
        $this->ensureVerifyNotRateLimited();

        $data = $this->form->getState();
        $tokenExpiry = session()->get('token_expiry');

        if ($tokenExpiry < now()->timestamp) {
            $this->handleExpiredToken();

            return $this->redirect($this->getLoginUrl());
        }

        $this->hasValidToken($this->sanitizeToken((string) $data['token']));
        $user = app(FilamentOtp::class)->getUser();

        if (! $user instanceof Authenticatable) {
            $this->clearSession(request());
            $this->throwFailureValidationException();
        }

        $panel = $this->resolveCurrentPanel();

        // Check panel access before calling login() so unauthorized users never fire Login events or alerts.
        if ($user instanceof FilamentUser && ! $user->canAccessPanel($panel)) {
            $this->clearSession(request());
            $this->throwFailureValidationException();
        }

        $this->clearSession(request());

        if ($this->shouldDeferLoginForMultiFactor($user, $panel)) {
            session()->regenerate();

            $callback = FilamentOtp::getMfaChallengeCallback();
            if ($callback !== null) {
                return $callback($user, $panel);
            }

            $challenge = MultiFactorChallenge::make();
            $firstProvider = $challenge->getFirstEnabledProvider($user);
            /** @var Authenticatable $user */
            $this->userUndertakingMultiFactorAuthentication = encrypt($user->getAuthIdentifier());
            $challenge->beforeChallenge($user, $firstProvider);
            $this->multiFactorChallengeForm->fill();

            return null;
        }

        Filament::auth()->login($user);
        session()->regenerate();

        return $this->resolveLoginResponse();
    }

    protected function authenticateMultiFactorChallenge(): mixed
    {
        $user = $this->getUserUndertakingMultiFactorAuthentication();

        if (! $user) {
            $this->userUndertakingMultiFactorAuthentication = null;

            return $this->redirect($this->getLoginUrl());
        }

        $panel = $this->resolveCurrentPanel();
        if ($user instanceof FilamentUser && ! $user->canAccessPanel($panel)) {
            $this->userUndertakingMultiFactorAuthentication = null;
            $this->throwFailureValidationException();
        }

        $challenge = MultiFactorChallenge::make();
        if ($challenge->isRateLimited($user)) {
            $seconds = $challenge->getRateLimiterAvailableInSeconds($user);
            Notification::make()
                ->title(__('filament-panels::auth/pages/login.notifications.throttled.title', [
                    'seconds' => $seconds,
                    'minutes' => (int) ceil($seconds / 60),
                ]))
                ->danger()
                ->send();

            return null;
        }

        $challenge->hitRateLimiter($user);

        if (! $challenge->hasEnabledProviders($user)) {
            $this->userUndertakingMultiFactorAuthentication = null;

            return $this->redirect($this->getLoginUrl());
        }

        $this->multiFactorChallengeForm->validate();

        // Perform final login only after the MFA challenge succeeds so Login events and alerts are deferred.
        Filament::auth()->login($user);
        $this->userUndertakingMultiFactorAuthentication = null;
        session()->regenerate();

        return $this->resolveLoginResponse();
    }

    protected function shouldDeferLoginForMultiFactor(Authenticatable $user, ?Panel $panel): bool
    {
        if (
            $panel === null
            || ! class_exists(MultiFactorChallenge::class)
            || ! method_exists($panel, 'hasMultiFactorAuthentication') /** @phpstan-ignore function.alreadyNarrowedType */
            || ! $panel->hasMultiFactorAuthentication()
        ) {
            return false;
        }

        return MultiFactorChallenge::make()->hasEnabledProviders($user);
    }

    protected function getUserUndertakingMultiFactorAuthentication(): ?Authenticatable
    {
        if (blank($this->userUndertakingMultiFactorAuthentication)) {
            return null;
        }

        try {
            $id = decrypt($this->userUndertakingMultiFactorAuthentication);
        } catch (\Throwable) {
            return null;
        }

        $guard = Filament::auth();
        if (! method_exists($guard, 'getProvider')) {
            return null;
        }

        return $guard->getProvider()?->retrieveById($id);
    }

    protected function resolveCurrentPanel(): ?Panel
    {
        try {
            return Filament::getCurrentPanel() ?? Filament::getDefaultPanel();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function resolveLoginResponse(): mixed
    {
        $loginResponseClass = interface_exists(\Filament\Auth\Http\Responses\Contracts\LoginResponse::class)
            ? \Filament\Auth\Http\Responses\Contracts\LoginResponse::class
            : LoginResponse::class;

        return app($loginResponseClass);
    }

    protected function sanitizeToken(string $token): string
    {
        $normalized = str_replace(
            ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            $token,
        );

        return trim(str_replace([' ', '-'], '', $normalized));
    }

    /**
     * @throws ValidationException
     */
    public function resentToken()
    {
        $this->doResentRateLimit();
        $this->dispatchCountdown();

        $user = app(FilamentOtp::class)->getUser();

        if (! $user) {
            $this->redirect($this->getLoginUrl());

            return;
        }

        event(new TokenSent($user));

        Notification::make()
            ->title(__('filament-otp::filament-otp.confirm.messages.token_resent'))
            ->seconds(12)
            ->success()
            ->send();
    }

    public function getTitle(): string | Htmlable
    {
        return __('filament-otp::filament-otp.confirm.heading');
    }

    // ------ private methods ------

    /**
     * @throws ValidationException
     */
    private function doResentRateLimit()
    {
        try {
            $this->rateLimit(
                config('filament-otp.rate_limit_count', 3),
                config('filament-otp.rate_limit_decay_seconds', 60)
            );
        } catch (TooManyRequestsException $exception) {
            $throttledBodyKey = Lang::has('filament-panels::auth/pages/login.notifications.throttled.body')
                ? 'filament-panels::auth/pages/login.notifications.throttled.body'
                : 'filament-panels::pages/auth/login.notifications.throttled.body';

            $throttledKey = Lang::has('filament-panels::auth/pages/login.notifications.throttled')
                ? 'filament-panels::auth/pages/login.notifications.throttled'
                : 'filament-panels::pages/auth/login.notifications.throttled';

            Notification::make()
                ->title(__('filament-otp::filament-otp.confirm.messages.throttled', [
                    'seconds' => $exception->secondsUntilAvailable,
                    'minutes' => ceil($exception->secondsUntilAvailable / 60),
                ]))
                ->body(array_key_exists('body', __($throttledKey) ?: [])
                    ? __($throttledBodyKey, [
                        'seconds' => $exception->secondsUntilAvailable,
                        'minutes' => ceil($exception->secondsUntilAvailable / 60),
                    ]) : null)
                ->danger()
                ->send();

            throw ValidationException::withMessages([
                'token' => __('filament-otp::filament-otp.confirm.messages.throttled', [
                    'seconds' => $exception->secondsUntilAvailable,
                    'minutes' => ceil($exception->secondsUntilAvailable / 60),
                ]),
            ]);
        }
    }

    private function dispatchCountdown(): void
    {
        $this->dispatch(
            'startCountdown',
            config('filament-otp.resent_token_countdown_time')
        );
    }

    /**
     * @throws ValidationException
     */
    private function ensureVerifyNotRateLimited(): void
    {
        $maxAttempts = (int) config('filament-otp.verify_max_attempts', 5);
        $ipKey = $this->getVerifyRateLimitKey();
        $sessionKey = $this->getVerifySessionRateLimitKey();

        if (
            ! RateLimiter::tooManyAttempts($ipKey, $maxAttempts)
            && ! RateLimiter::tooManyAttempts($sessionKey, $maxAttempts)
        ) {
            return;
        }

        $seconds = max(RateLimiter::availableIn($ipKey), RateLimiter::availableIn($sessionKey));
        $throttledKey = Lang::has('filament-panels::auth/pages/login.notifications.throttled.title')
            ? 'filament-panels::auth/pages/login.notifications.throttled'
            : 'filament-panels::pages/auth/login.notifications.throttled';

        Notification::make()
            ->title(__("{$throttledKey}.title", [
                'seconds' => $seconds,
                'minutes' => (int) ceil($seconds / 60),
            ]))
            ->danger()
            ->send();

        throw ValidationException::withMessages([
            'token' => __("{$throttledKey}.title", [
                'seconds' => $seconds,
                'minutes' => (int) ceil($seconds / 60),
            ]),
        ]);
    }

    private function getVerifyRateLimitKey(): string
    {
        $loginId = mb_strtolower(trim((string) (session()->get('loginId') ?: $this->loginId)));

        return 'otp-verify:' . sha1($loginId . '|' . request()->ip());
    }

    private function getVerifySessionRateLimitKey(): string
    {
        $loginId = mb_strtolower(trim((string) (session()->get('loginId') ?: $this->loginId)));

        return 'otp-verify:session:' . sha1(session()->getId() . '|' . $loginId);
    }

    /**
     * @throws ValidationException
     */
    private function hasValidToken(string $token): void
    {
        $sessionToken = (string) session()->get('token');

        if ($sessionToken === '' || ! hash_equals($sessionToken, $token)) {
            $maxAttempts = (int) config('filament-otp.verify_max_attempts', 5);
            $decaySeconds = (int) config('filament-otp.verify_decay_seconds', 300);
            $ipKey = $this->getVerifyRateLimitKey();
            $sessionKey = $this->getVerifySessionRateLimitKey();

            RateLimiter::increment($ipKey, $decaySeconds);
            RateLimiter::increment($sessionKey, $decaySeconds);

            if (
                RateLimiter::attempts($ipKey) >= $maxAttempts
                || RateLimiter::attempts($sessionKey) >= $maxAttempts
            ) {
                $this->clearSession(request());
            }

            throw ValidationException::withMessages([
                'token' => [__('filament-otp::validation.wrong_token')],
            ]);
        }

        RateLimiter::clear($this->getVerifyRateLimitKey());
        RateLimiter::clear($this->getVerifySessionRateLimitKey());
    }

    private function handleExpiredToken(): void
    {
        if (Filament::auth()->check()) {
            Filament::auth()->logout();
        }

        $this->clearSession(request());
        Notification::make()
            ->title(__('filament-otp::validation.expired_token'))
            ->seconds(9)
            ->danger()
            ->send();
    }

    private function clearSession($request = null): void
    {
        $keys = ['token', 'token_expiry', 'loginId'];

        if ($request && method_exists($request, 'hasSession') && $request->hasSession()) {
            $request->session()->forget($keys);
        } else {
            session()->forget($keys);
        }
    }

    /**
     * @throws ValidationException
     */
    private function throwFailureValidationException()
    {
        $failedKey = Lang::has('filament-panels::auth/pages/login.messages.failed')
            ? 'filament-panels::auth/pages/login.messages.failed'
            : 'filament-panels::pages/auth/login.messages.failed';

        throw ValidationException::withMessages([
            'loginId' => __($failedKey),
        ]);
    }
}
