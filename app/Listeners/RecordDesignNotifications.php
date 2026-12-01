<?php

namespace App\Listeners;

use App\Events\DesignAccessGranted;
use App\Events\DesignCommentAdded;
use App\Events\DesignReviewDecided;
use App\Events\DesignReviewRequested;
use App\Models\DesignProject;
use App\Models\Team;
use App\Models\User;
use App\Notifications\DesignNotice;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns design events into DesignNotice notifications (EA-3). Same rules as the Dot.Notify planner: only members of the
 * design's workspace are told, never the person who acted, each person once. Unlike Dot.Notify it needs no InfoDot
 * company, so personal and unlinked workspaces get notifications too. Runs after the surrounding transaction commits and
 * never breaks the action that caused the event.
 */
class RecordDesignNotifications implements ShouldHandleEventsAfterCommit
{
    public function commentAdded(DesignCommentAdded $e): void
    {
        if ($e->comment->user_id === null) {
            return; // a guest comment through a share link: no member to credit
        }

        $actor = (int) $e->comment->user_id;
        $mentioned = array_map('intval', $e->mentioned);

        $this->send($e->project, $actor, $mentioned, DesignNotice::MENTION);
        $this->send($e->project, $actor, array_values(array_diff([(int) $e->project->user_id], $mentioned)), DesignNotice::COMMENT);
    }

    public function reviewRequested(DesignReviewRequested $e): void
    {
        $project = DesignProject::withoutGlobalScopes()->find((int) $e->review->design_project_id);
        $this->send($project, (int) $e->review->requested_by, [(int) $e->review->reviewer_id], DesignNotice::REVIEW_REQUESTED);
    }

    public function reviewDecided(DesignReviewDecided $e): void
    {
        $status = $e->review->status instanceof \BackedEnum ? (string) $e->review->status->value : (string) $e->review->status;
        $decision = match ($status) {
            'approved' => 'approved',
            'changes_requested' => 'changes requested',
            default => str_replace('_', ' ', $status),
        };
        $project = DesignProject::withoutGlobalScopes()->find((int) $e->review->design_project_id);

        $this->send($project, (int) $e->review->reviewer_id, [(int) $e->review->requested_by], DesignNotice::REVIEW_DECIDED, $decision);
    }

    public function accessGranted(DesignAccessGranted $e): void
    {
        $this->send($e->project, $e->grantedBy, [(int) $e->grant->user_id], DesignNotice::ACCESS_GRANTED);
    }

    /** @param  list<int>  $recipientIds */
    private function send(?DesignProject $project, int $actorId, array $recipientIds, string $kind, ?string $decision = null): void
    {
        try {
            if ($project === null || $project->team_id === null) {
                return;
            }

            $team = Team::find((int) $project->team_id);
            $actor = User::find($actorId);

            if ($team === null || $actor === null) {
                return;
            }

            $path = route('design.projects.show', $project, false);
            $name = Str::limit((string) $project->name, 120, '...');

            foreach (array_unique($recipientIds) as $id) {
                if ($id === $actor->id) {
                    continue;
                }

                $user = User::find($id);

                if ($user === null || ! $team->hasUser($user)) {
                    continue;
                }

                $user->notify(new DesignNotice($kind, (int) $project->id, $name, (string) $actor->name, $path, $decision, (int) $actor->id));
            }
        } catch (Throwable $e) {
            report($e);
            Log::warning('A design notification could not be recorded.', ['kind' => $kind, 'error' => class_basename($e)]);
        }
    }
}
