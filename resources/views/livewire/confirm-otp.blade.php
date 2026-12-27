<x-filament-panels::page.simple>
    @if (filled($this->userUndertakingMultiFactorAuthentication))
        <form wire:submit="authenticate" class="fi-form grid gap-y-6">
            {{ $this->multiFactorChallengeForm }}

            <x-filament::button type="submit" class="w-full">
                {{ __('filament-panels::auth/pages/login.multi_factor.form.actions.authenticate.label') }}
            </x-filament::button>

            <div class="text-center">
                <x-filament::button type="button" color="gray" class="text-sm" wire:click="cancelMultiFactorChallenge">
                    {{ __('filament-otp::filament-otp.confirm.buttons.sign_in.label') }}
                </x-filament::button>
            </div>
        </form>
    @else
        <form wire:submit="authenticate" class="fi-form grid gap-y-6">
            {{ $this->form }}

            <x-filament::button type="submit" class="w-full">
                {{ __('filament-otp::filament-otp.confirm.buttons.submit.label') }}
            </x-filament::button>

            <div class="text-center">
                <a href="{{ $this->getLoginUrl() }}" class="text-primary-600 hover:text-primary-700">
                    <x-filament::button type="button" color="gray" class="text-sm">
                        {{ __('filament-otp::filament-otp.confirm.buttons.sign_in.label') }}
                    </x-filament::button>
                </a>
            </div>
        </form>
    @endif
</x-filament-panels::page.simple>
