{{-- EA-1 D-01: self-service account deletion that does not need a password, so it works for people who sign in through
     InfoDot. Confirmed by typing the account's email address. What happens to the person's work: AccountErasure. --}}
@php($blockers = app(\App\Services\Privacy\AccountErasure::class)->blockers(auth()->user()))
<x-action-section id="delete-account">
    <x-slot name="title">{{ __('Delete your Dot.Design account') }}</x-slot>
    <x-slot name="description">{{ __('Removes you and your private work from Dot.Design. Your InfoDot account is not affected.') }}</x-slot>
    <x-slot name="content">
        <div style="display: flex; flex-direction: column; gap: var(--lt-space-5); max-width: 36rem;">
            <p class="lt-small">
                {{ __('Your private designs, pictures, templates and settings are deleted, with their files. Designs you shared with a workspace stay with its owner. Comments you wrote stay under the name "Former member". Share links you made stop working. This cannot be undone.') }}
                @if (\Illuminate\Support\Facades\Route::has('design.settings.my-data'))
                    <a href="{{ route('design.settings.my-data') }}" download>{{ __('Download a copy of your data first') }}</a>.
                @endif
            </p>

            @if ($blockers !== [])
                <x-ds.status-line kind="warn">{{ __('You own workspaces with other people in them (:names). Remove the other members or delete those workspaces first, so nobody loses their designs by accident.', ['names' => implode(', ', $blockers)]) }}</x-ds.status-line>
            @else
                <form method="POST" action="{{ route('design.settings.delete-account') }}" style="display: flex; flex-direction: column; align-items: flex-start; gap: var(--lt-space-4); max-width: 28rem;">
                    @csrf
                    @method('DELETE')
                    <div style="align-self: stretch;">
                        <x-ds.field name="confirm_email" type="email" autocomplete="off" required
                            :label="__('To confirm, type your email address (:email)', ['email' => auth()->user()->email])" />
                    </div>
                    <x-ds.button type="submit" variant="danger">{{ __('Delete my account') }}</x-ds.button>
                </form>
            @endif
        </div>
    </x-slot>
</x-action-section>
