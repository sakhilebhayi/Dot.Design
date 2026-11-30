<x-app-layout>
    @push('head')
        @vite(['resources/css/pages/reviews.css'])
    @endpush
<div class="lt-page lt-page--narrow">
    <x-ds.page-header title="Notifications" sub="Comments, mentions, reviews and designs shared with you, newest first.">
        @if ($unread > 0)
            <form method="POST" action="{{ route('design.notifications.read-all') }}">
                @csrf
                <x-ds.button type="submit" variant="secondary">Mark all as read</x-ds.button>
            </form>
        @endif
    </x-ds.page-header>

    @if (session('status'))
        <x-ds.status-line kind="ok" role="status">{{ session('status') }}</x-ds.status-line>
    @endif

    @if ($rows->isEmpty())
        <x-ds.empty title="Nothing here yet">
            When someone comments on your design, mentions you, asks you for a review, answers yours or gives you access to a design, it appears here.
            <x-slot name="actions">
                <x-ds.button :href="route('design.projects.index')" variant="secondary">Go to designs</x-ds.button>
            </x-slot>
        </x-ds.empty>
    @else
        <ul class="rv-list" aria-label="Notifications">
            @foreach ($rows as $n)
                <li class="rv-row rv-row--note" @if ($n->read_at === null) data-unread @endif>
                    <div class="rv-row__main">
                        <a class="rv-row__name" href="{{ route('design.notifications.open', $n->id) }}">{{ $n->data['text'] ?? 'Activity on a design' }}</a>
                        <p class="rv-row__who"><span class="rv-row__age"><time datetime="{{ $n->created_at?->toIso8601String() }}" title="{{ $n->created_at?->format('j M Y, H:i') }}">{{ $n->created_at?->diffForHumans() }}</time></span></p>
                    </div>
                    @if ($n->read_at === null)
                        <div class="rv-row__end"><x-ds.tag kind="accent">New</x-ds.tag></div>
                    @endif
                </li>
            @endforeach
        </ul>
        {{ $rows->links() }}
    @endif
</div>
</x-app-layout>
