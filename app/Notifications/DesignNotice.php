<?php

namespace App\Notifications;

use App\Models\DesignUserSetting;
use App\Models\User;
use App\Services\Integrations\Contracts\NotificationGateway;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * One thing that happened to a design that a member should know about (EA-3 E-02, E-05, E-08): a comment or mention, a
 * review asked of them, a decision on their review request, or access to a design.
 *
 * - In the app: always, written at once (the bell and the notifications page).
 * - By email: queued, unless the person turned it off in Studio settings, and unless Dot.Notify is on (it sends the email
 *   for comments and reviews then, so nobody gets two).
 *
 * The data holds the design's name, the actor's name and a same-site path: never comment text or addresses.
 */
class DesignNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public const COMMENT = 'comment';

    public const MENTION = 'mention';

    public const REVIEW_REQUESTED = 'review_requested';

    public const REVIEW_DECIDED = 'review_decided';

    public const ACCESS_GRANTED = 'access_granted';

    public function __construct(
        public readonly string $kind,
        public readonly int $projectId,
        public readonly string $designName,
        public readonly string $actorName,
        public readonly string $path,
        public readonly ?string $decision = null,
        public readonly ?int $actorId = null,
    ) {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        $channels = ['database'];

        $wantsEmail = (bool) (DesignUserSetting::where('user_id', $notifiable->id)->value('email_notifications') ?? true);
        $notifyCovers = $this->kind !== self::ACCESS_GRANTED && app(NotificationGateway::class)->enabled();

        if ($wantsEmail && ! $notifyCovers && filled($notifiable->email)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /** The in-app copy is written at once; only the email waits for the queue. @return array<string, string> */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    public function headline(): string
    {
        return match ($this->kind) {
            self::COMMENT => "{$this->actorName} commented on {$this->designName}",
            self::MENTION => "{$this->actorName} mentioned you on {$this->designName}",
            self::REVIEW_REQUESTED => "{$this->actorName} asked you to review {$this->designName}",
            self::REVIEW_DECIDED => "{$this->actorName} reviewed {$this->designName}: ".($this->decision ?? 'decided'),
            self::ACCESS_GRANTED => "{$this->actorName} gave you access to {$this->designName}",
            default => "Activity on {$this->designName}",
        };
    }

    /** @return array<string, mixed> */
    public function toArray(User $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'project_id' => $this->projectId,
            'text' => $this->headline(),
            'path' => $this->path,
            // EA-8 (review R1-04): who acted, so their account deletion can remove what names them.
            'actor_id' => $this->actorId,
        ];
    }

    /** Text that renders as itself in a Markdown mail: every Markdown and HTML control character is escaped. */
    public static function markdownSafe(string $text): string
    {
        $text = str_replace(['<', '>'], ['&lt;', '&gt;'], $text);

        return (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!|~])/', '\\\\$1', $text);
    }

    public function toMail(User $notifiable): MailMessage
    {
        $action = match ($this->kind) {
            self::REVIEW_REQUESTED => 'Review the design',
            default => 'Open the design',
        };

        // EA-8 (review R1-05): design and people names are typed by members; the mail body is Markdown, so escape them
        // or a name like "[Verify](https://...)" becomes a link sent from our address.
        return (new MailMessage)
            ->subject($this->headline())
            ->greeting('Hello '.self::markdownSafe((string) $notifiable->name).',')
            ->line(self::markdownSafe($this->headline()).'.')
            ->action($action, url($this->path))
            ->line('You get these emails because you are a member of this workspace. You can turn them off in Dot.Design, Studio settings.');
    }
}
