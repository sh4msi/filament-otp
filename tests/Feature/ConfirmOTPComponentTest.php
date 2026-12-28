<?php

use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Livewire\Livewire;
use Sh4msi\FilamentOtp\Events\TokenSent;
use Sh4msi\FilamentOtp\FilamentOtp;
use Sh4msi\FilamentOtp\Http\Livewire\Auth\ConfirmOTP;
use Sh4msi\FilamentOtp\Tests\Fixtures\FilamentUser;
use Sh4msi\FilamentOtp\Tests\Fixtures\MfaUser;
use Sh4msi\FilamentOtp\Tests\Fixtures\User;

beforeEach(function () {
    $this->user = User::create([
        'name' => 'Bob Test',
        'email' => 'bob@example.com',
    ]);
});

it('redirects to login when session has no loginId', function () {
    Session::forget('loginId');

    Livewire::test(ConfirmOTP::class)
        ->assertRedirect(route('filament.app.auth.login'));
});

it('redirects authenticated user to panel url on mount', function () {
    Session::put('loginId', 'bob@example.com');
    Filament::auth()->login($this->user);

    Livewire::test(ConfirmOTP::class)
        ->assertRedirect(Filament::getUrl());
});

it('renders component successfully when loginId exists in session', function () {
    Session::put('loginId', 'bob@example.com');
    Session::put('token', '123456');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->assertSuccessful()
        ->assertSee(__('filament-otp::filament-otp.confirm.heading'));
});

it('validates token field is required', function () {
    Session::put('loginId', 'bob@example.com');
    Session::put('token', '123456');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => ''])
        ->call('authenticate')
        ->assertHasFormErrors(['token' => 'required']);
});

it('fails validation when wrong token is submitted', function () {
    Session::put('loginId', 'bob@example.com');
    Session::put('token', '123456');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => '999999'])
        ->call('authenticate')
        ->assertHasErrors(['token']);
});

it('handles expired token by clearing session and redirecting to login', function () {
    Session::put('loginId', 'bob@example.com');
    Session::put('token', '123456');
    Session::put('token_expiry', now()->subMinutes(1)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => '123456'])
        ->call('authenticate')
        ->assertRedirect(route('filament.app.auth.login'));

    expect(Session::has('token'))->toBeFalse();
    expect(Session::has('token_expiry'))->toBeFalse();
    expect(Filament::auth()->check())->toBeFalse();
});

it('authenticates user and clears token session on valid token', function () {
    Session::put('loginId', 'bob@example.com');
    Session::put('token', '123456');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => '123456'])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect(Filament::auth()->check())->toBeTrue();
    expect(Filament::auth()->user()->id)->toBe($this->user->id);
    expect(Session::has('token'))->toBeFalse();
    expect(Session::has('token_expiry'))->toBeFalse();
});

it('rejects authentication if user cannot access panel', function () {
    config()->set('filament-otp.user_model', FilamentUser::class);
    app()->forgetInstance(FilamentOtp::class);
    FilamentUser::$canAccessPanel = false;

    $restrictedUser = FilamentUser::create([
        'name' => 'Restricted User',
        'email' => 'restricted@example.com',
    ]);

    Session::put('loginId', 'restricted@example.com');
    Session::put('token', '543210');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => '543210'])
        ->call('authenticate')
        ->assertHasErrors(['loginId']);

    expect(Filament::auth()->check())->toBeFalse();

    FilamentUser::$canAccessPanel = true;
});

it('dispatches countdown and fires TokenSent on resentToken', function () {
    Event::fake();
    Session::put('loginId', 'bob@example.com');
    config()->set('filament-otp.resent_token_countdown_time', 90);

    Livewire::test(ConfirmOTP::class)
        ->call('resentToken')
        ->assertDispatched('startCountdown', 90);

    Event::assertDispatched(TokenSent::class, function ($event) {
        return $event->user->id === $this->user->id;
    });
});

it('applies rate limiting on repeated resentToken calls', function () {
    Session::put('loginId', 'bob@example.com');
    config()->set('filament-otp.rate_limit_count', 2);
    config()->set('filament-otp.rate_limit_decay_seconds', 60);

    $component = Livewire::test(ConfirmOTP::class);

    // Call 1
    $component->call('resentToken');

    // Call 2
    $component->call('resentToken');

    // Call 3 should be throttled
    $component->call('resentToken')
        ->assertHasErrors(['token']);
});

it('does not allow empty token to bypass authentication when session token is empty', function () {
    Session::put('loginId', 'bob@example.com');
    Session::forget('token');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => ''])
        ->call('authenticate')
        ->assertHasErrors(['token']);

    expect(Filament::auth()->check())->toBeFalse();
});

it('clears loginId from session upon successful authentication', function () {
    Session::put('loginId', 'bob@example.com');
    Session::put('token', '123456');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => '123456'])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect(Session::has('loginId'))->toBeFalse();
});

it('does not dispatch Login event when user cannot access panel', function () {
    Event::fake([Login::class]);
    config()->set('filament-otp.user_model', FilamentUser::class);
    app()->forgetInstance(FilamentOtp::class);
    FilamentUser::$canAccessPanel = false;

    FilamentUser::create([
        'name' => 'Blocked User',
        'email' => 'blocked@example.com',
    ]);

    Session::put('loginId', 'blocked@example.com');
    Session::put('token', '654321');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => '654321'])
        ->call('authenticate')
        ->assertHasErrors(['loginId']);

    expect(Filament::auth()->check())->toBeFalse();
    Event::assertNotDispatched(Login::class);

    FilamentUser::$canAccessPanel = true;
});

it('fails gracefully and clears session when resolved user no longer exists', function () {
    Session::put('loginId', 'ghost@example.com');
    Session::put('token', '654321');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => '654321'])
        ->call('authenticate')
        ->assertHasErrors(['loginId']);

    expect(Filament::auth()->check())->toBeFalse();
    expect(Session::has('token'))->toBeFalse();
});

it('authenticates with leading zero token and normalized persian or arabic digits', function (string $input, string $stored) {
    Session::put('loginId', 'bob@example.com');
    Session::put('token', $stored);
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => $input])
        ->call('authenticate')
        ->assertHasNoFormErrors();

    expect(Filament::auth()->check())->toBeTrue();
    expect(Filament::auth()->user()->id)->toBe($this->user->id);
})->with([
    'leading zero' => ['012345', '012345'],
    'persian digits' => ['۶۵۴۳۲۱', '654321'],
    'arabic digits' => ['٦٥٤٣٢١', '654321'],
    'spaced code' => ['654 321', '654321'],
]);

it('rate limits repeated invalid verification attempts and invalidates token', function () {
    config()->set('filament-otp.verify_max_attempts', 3);
    config()->set('filament-otp.verify_decay_seconds', 300);

    Session::put('loginId', 'bob@example.com');
    Session::put('token', '654321');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);
    RateLimiter::clear('otp-verify:' . sha1('bob@example.com|127.0.0.1'));
    RateLimiter::clear('otp-verify:session:' . sha1(session()->getId() . '|bob@example.com'));

    $component = Livewire::test(ConfirmOTP::class);

    for ($i = 0; $i < 3; $i++) {
        $component->fillForm(['token' => '00000' . $i])
            ->call('authenticate')
            ->assertHasErrors(['token']);
    }

    expect(Session::has('token'))->toBeFalse();

    $component->fillForm(['token' => '654321'])
        ->call('authenticate')
        ->assertHasErrors(['token']);

    expect(Filament::auth()->check())->toBeFalse();
});

it('defers final login and Login event until after Filament native MFA challenge', function () {
    Schema::table('users', function (Blueprint $table) {
        $table->text('app_authentication_secret')->nullable();
        $table->text('app_authentication_recovery_codes')->nullable();
    });

    $appAuth = AppAuthentication::make()->recoverable();
    Filament::getCurrentPanel()->multiFactorAuthentication([$appAuth]);

    config()->set('auth.providers.users.model', MfaUser::class);
    config()->set('filament-otp.user_model', MfaUser::class);
    app()->forgetInstance(FilamentOtp::class);

    $mfaUser = MfaUser::create([
        'name' => 'MFA User',
        'email' => 'mfa@example.com',
    ]);
    $secret = $appAuth->generateSecret();
    $mfaUser->saveAppAuthenticationSecret($secret);

    Event::fake([Login::class]);

    Session::put('loginId', 'mfa@example.com');
    Session::put('token', '654321');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    $component = Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => '654321'])
        ->call('authenticate')
        ->assertHasNoErrors();

    // User must stay guest and Login event must not fire before MFA succeeds.
    expect(Filament::auth()->check())->toBeFalse();
    expect(Session::has('token'))->toBeFalse();
    Event::assertNotDispatched(Login::class);

    // Wrong MFA code keeps user guest.
    $component
        ->set('multiFactorData.app.code', '000000')
        ->call('authenticate')
        ->assertHasErrors(['multiFactorData.app.code']);
    expect(Filament::auth()->check())->toBeFalse();
    Event::assertNotDispatched(Login::class);

    // Valid TOTP completes final login and fires Login event.
    $validCode = $appAuth->getCurrentCode($mfaUser, $secret);
    $component
        ->set('multiFactorData.app.code', $validCode)
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Filament::auth()->check())->toBeTrue();
    expect(Filament::auth()->user()->id)->toBe($mfaUser->id);
    Event::assertDispatched(Login::class, fn (Login $event) => $event->user->id === $mfaUser->id);
})->skip(
    ! class_exists(AppAuthentication::class),
    'Filament native MFA requires Filament v4+.',
);

it('invokes custom MFA challenge callback without calling login prematurely', function () {
    Schema::table('users', function (Blueprint $table) {
        $table->text('app_authentication_secret')->nullable();
        $table->text('app_authentication_recovery_codes')->nullable();
    });

    $appAuth = AppAuthentication::make()->recoverable();
    Filament::getCurrentPanel()->multiFactorAuthentication([$appAuth]);

    config()->set('auth.providers.users.model', MfaUser::class);
    config()->set('filament-otp.user_model', MfaUser::class);
    app()->forgetInstance(FilamentOtp::class);

    $mfaUser = MfaUser::create([
        'name' => 'Callback MFA User',
        'email' => 'cbmfa@example.com',
    ]);
    $mfaUser->saveAppAuthenticationSecret($appAuth->generateSecret());

    Event::fake([Login::class]);
    $callbackCalled = false;

    FilamentOtp::handleMfaChallengeUsing(function ($user, $panel) use (&$callbackCalled, $mfaUser) {
        $callbackCalled = true;
        expect($user->id)->toBe($mfaUser->id);

        return redirect()->to('/custom-two-factor');
    });

    try {
        Session::put('loginId', 'cbmfa@example.com');
        Session::put('token', '654321');
        Session::put('token_expiry', now()->addMinutes(15)->timestamp);

        Livewire::test(ConfirmOTP::class)
            ->fillForm(['token' => '654321'])
            ->call('authenticate')
            ->assertRedirect('/custom-two-factor');

        expect($callbackCalled)->toBeTrue();
        expect(Filament::auth()->check())->toBeFalse();
        Event::assertNotDispatched(Login::class);
    } finally {
        FilamentOtp::handleMfaChallengeUsing(null);
    }
})->skip(
    ! class_exists(AppAuthentication::class),
    'Filament native MFA requires Filament v4+.',
);

it('cancels MFA challenge and redirects to login', function () {
    Schema::table('users', function (Blueprint $table) {
        $table->text('app_authentication_secret')->nullable();
        $table->text('app_authentication_recovery_codes')->nullable();
    });

    $appAuth = AppAuthentication::make()->recoverable();
    Filament::getCurrentPanel()->multiFactorAuthentication([$appAuth]);

    config()->set('auth.providers.users.model', MfaUser::class);
    config()->set('filament-otp.user_model', MfaUser::class);
    app()->forgetInstance(FilamentOtp::class);

    $mfaUser = MfaUser::create([
        'name' => 'Cancel MFA User',
        'email' => 'cancelmfa@example.com',
    ]);
    $mfaUser->saveAppAuthenticationSecret($appAuth->generateSecret());

    Session::put('loginId', 'cancelmfa@example.com');
    Session::put('token', '654321');
    Session::put('token_expiry', now()->addMinutes(15)->timestamp);

    Livewire::test(ConfirmOTP::class)
        ->fillForm(['token' => '654321'])
        ->call('authenticate')
        ->call('cancelMultiFactorChallenge')
        ->assertRedirect(route('filament.app.auth.login'));

    expect(Filament::auth()->check())->toBeFalse();
})->skip(
    ! class_exists(AppAuthentication::class),
    'Filament native MFA requires Filament v4+.',
);
