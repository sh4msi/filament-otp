# Changelog

All notable changes to `filament-otp` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## v5.0.1 - 2026-12-28

### Fixed

- Updated `ConfirmOTP::getHeading()` return type to `string | Htmlable` for compatibility with newer Filament v5 `BasePage::getHeading()`.
- Replaced deprecated `RateLimiter::hit()` calls with `RateLimiter::increment()` for Laravel 12/13.
- Resolved `MultiFactorChallenge::getFormComponents()` / `getSchemaComponents()` dynamically via `ReflectionClass` to avoid deprecation and PHPStan narrowing errors across Filament v4/v5 releases.
- Skipped native Filament MFA feature tests in `ConfirmOTPComponentTest` when `AppAuthentication` is unavailable (Filament v3 `prefer-lowest` runs).

**Full Changelog**: https://github.com/sh4msi/filament-otp/compare/v5.0.0...v5.0.1

## v5.0.0 - 2026-12-28

### Changed

- **BREAKING**: Raised minimum required PHP version from `^8.2` to `^8.3` in `composer.json` (aligned with `openspout/openspout` v4.33.1+ pulled in by `filament/filament`).
- **BREAKING**: Dropped support for **Laravel 11** (`illuminate/contracts` is now `^12.0 || ^13.0`).
- **BREAKING**: Dropped `orchestra/testbench` v9 dev dependency (`^10.0 || ^11.0`).
- Updated GitHub Actions test matrix to drop PHP 8.2 and Laravel 11, run `Install dependencies` under `shell: bash` for cross-OS consistency, and disable `policy.advisories.block` only on ephemeral `prefer-lowest` CI runs.

**Full Changelog**: https://github.com/sh4msi/filament-otp/compare/v4.3.0...v5.0.0

## v4.3.0 - 2026-12-27

### Added

- Support for Filament native multi-factor authentication (MFA) challenges and custom challenge handlers via `FilamentOtp::handleMfaChallengeUsing()` / `FilamentOtp::getMfaChallengeCallback()`.
- Configurable verification throttling options in `config/filament-otp.php`: `verify_max_attempts` (default `5`) and `verify_decay_seconds` (default `300`).
- Comprehensive Pest feature tests covering deferred MFA login, digit normalization, leading-zero preservation, panel access guards, and verification rate limiting (`tests/Feature/ConfirmOTPComponentTest.php`, `tests/Fixtures/MfaUser.php`).

### Changed

- Normalized Persian and Arabic-Indic digits and stripped whitespace/hyphens during OTP verification.
- Preserved leading zeros in OTP codes by validating with `digits` rules instead of numeric casting.

### Security

- Deferred `auth()->login()` until after panel access verification and any required MFA challenge so unauthorized or unchallenged users never trigger `Login` events.
- Added per-session and per-IP OTP verification rate limiting that invalidates the pending session token after exceeding `verify_max_attempts`.

**Full Changelog**: https://github.com/sh4msi/filament-otp/compare/v4.2.2...v4.3.0

## v4.2.2 - 2026-10-08

**Full Changelog**: https://github.com/sh4msi/filament-otp/compare/v4.2.0...v4.2.2

## v4.2.0 - 2026-10-08

### Added

- Multi-panel support with panel-scoped route names (`filament-otp.{panelId}.login` and `filament-otp.{panelId}.confirm`).
- Configurable `'panels'` option in `config/filament-otp.php` to restrict OTP routes to designated panel IDs.
- Automatic panel detection via `FilamentOtpPlugin` registration (`$panel->hasPlugin('filament-otp')`).
- Helper methods on `FilamentOtp` service and facade: `getLoginUrl()`, `getConfirmUrl()`, `getLoginRouteName()`, `getConfirmRouteName()`, and `getCurrentPanelId()`.
- Multi-panel route registration and serialization test suite (`tests/Feature/MultiPanelRoutesTest.php`).

### Fixed

- Fixed route serialization collision (`Unable to prepare route [login/otp/confirm] for serialization. Another route has already been assigned name [filament-otp.confirm]`) when multiple panels are present.
- Dynamically resolved redirect targets in `LoginOTP`, `ConfirmOTP`, and `TokenGuard` based on the current Filament panel.
- Updated `login-otp-btn.blade.php` to dynamically link to the current panel's OTP login route.

## v4.1.0 - 2026-10-03

### Added

- Official support for **Laravel 13** alongside Laravel 11 and 12.

## v4.0.0 - 2026-10-03

### Added

- Official support for **Filament v5** alongside Filament v3 and v4.
- Support for `livewire:init` and `window.Livewire` in countdown timer for SPA navigation and Livewire 4 compatibility.

### Changed

- Normalized event payload handling in `resend-token` component for Livewire 4.
- Localized countdown resend button state using package translation keys.

### Fixed

- Removed trailing comment syntax artifact in `login-otp-btn.blade.php`.

## v3.0.1 - 2026-10-02

### Fixed

- Fixed Filament v3 compatibility by overriding `getView()` method instead of `$view` property.
- Fixed panel resolution across Filament v3 and v4 using `getCurrentPanel()` and `getDefaultPanel()`.
- Removed unused `spatie/laravel-ray` dependency and faked notifications in test setup.

## v3.0.0 - 2026-10-02

### Added

- Official support for **Filament v4** alongside **Filament v3**.
- Dynamic `LoginResponse` contract resolution across Filament v3 and v4 namespaces.
- Dynamic panel login route resolution in Livewire components (`getLoginUrl()`).
- Comprehensive **Pest 3** test suite covering Unit, Feature, and Architecture tests (54 tests, 213 assertions).
- Static analysis with **PHPStan** (level 4) and custom test fixtures.

### Changed

- Updated default OTP token length (`token_count`) from 5 to 6 digits.
- Replaced `<x-filament-panels::form>` in Blade views with standard `<form wire:submit="authenticate">` for cross-version compatibility.
- Decoupled `TokenListener` to depend on `TokenGeneratorInterface` contract instead of concrete implementation.
- Upgraded dev dependencies (`pestphp/pest: ^3.0`, `orchestra/testbench: ^9.0 || ^10.0`).

### Security

- Migrated token generation from `mt_rand()` / `str_shuffle()` to CSPRNG `random_int()`.
- Mitigated authentication bypass by enforcing timing-safe `hash_equals()` and strict non-empty session token validation.
- Ensured complete session cleanup (`loginId`, `token`, `token_expiry`) post-authentication and within `TokenGuard`.
- Added null-safe guards for authenticatable user instances during token resend operations.

## v2.0.0 - 2025-09-13

support Laravel 11 and 12

## 1.0.0 - 202X-XX-XX

- initial release
