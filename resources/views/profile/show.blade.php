<x-app-layout>
    <x-slot name="header">{{ __('Profile and security') }}</x-slot>

    @php($infodotOwned = \App\Support\InfoDotIdentity::manages(auth()->user()))
    <div class="lt-stack">
        <div>
            @if (Laravel\Fortify\Features::canUpdateProfileInformation())
                @livewire('profile.update-profile-information-form')

                <x-section-border />
            @endif

            @if (! $infodotOwned && Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.update-password-form')
                </div>

                <x-section-border />
            @endif

            @if (! $infodotOwned && Laravel\Fortify\Features::canManageTwoFactorAuthentication())
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.two-factor-authentication-form')
                </div>

                <x-section-border />
            @endif

            @if ($infodotOwned)
                {{-- EA-1 S-04: password, second factor and "sign out other browsers" all need a password this person never chose.
                     InfoDot holds them; signing out at InfoDot signs out here too. --}}
                <x-action-section>
                    <x-slot name="title">{{ __('Sign-in and security') }}</x-slot>
                    <x-slot name="description">{{ __('Managed by InfoDot.') }}</x-slot>
                    <x-slot name="content">
                        <x-ds.status-line>{{ __('You sign in to Dot.Design with your InfoDot account. Change your password, turn on two-step sign-in or sign out everywhere in InfoDot; it applies here too.') }}</x-ds.status-line>
                    </x-slot>
                </x-action-section>
            @else
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.logout-other-browser-sessions-form')
                </div>
            @endif

            <x-section-border />

            @include('profile.delete-account-section')
        </div>
    </div>
</x-app-layout>
