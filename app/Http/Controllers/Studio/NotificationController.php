<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The person's own notifications (EA-3 E-08): the list behind the bell, opening one (which marks it read), and marking all
 * read. Only ever the signed-in person's rows: another person's notification id is a 404.
 */
class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();

        return view('design.notifications.index', [
            'rows' => $user->notifications()->latest()->paginate(30),
            'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    public function open(Request $request, string $id): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        // Not a uuid is a 404 before any query (PostgreSQL would refuse to compare it with the uuid column).
        abort_unless(Str::isUuid($id), 404);
        $notification = $user->notifications()->whereKey($id)->firstOrFail();
        $notification->markAsRead();

        return redirect(self::safePath($notification->data['path'] ?? null));
    }

    public function readAll(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->unreadNotifications()->update(['read_at' => now()]);

        return back(fallback: route('design.notifications.index'))->with('status', __('All notifications marked as read.'));
    }

    /** A stored path is only ever followed when it is a path on this site. */
    public static function safePath(mixed $path): string
    {
        $path = is_string($path) ? $path : '';

        return str_starts_with($path, '/') && ! str_starts_with($path, '//') && ! str_contains($path, '\\') ? $path : route('design.notifications.index', [], false);
    }
}
