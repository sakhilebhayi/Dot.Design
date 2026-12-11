<?php

namespace App\Console\Commands;

use App\Models\DesignComment;
use App\Models\DesignProject;
use App\Models\DesignReview;
use App\Models\Team;
use App\Models\User;
use App\Support\Design\ReviewStatus;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Digital office, O5: tells InfoDot, for each company linked to it, what in its Dot.Design projects waits for someone, and the figures
 * for its Dot.Design card. A company's projects carry its team; archived projects are left out.
 *
 *   reviews still pending go to the person named as reviewer (only they decide),
 *   open comment threads go to the project's owner, as one item per project with the count.
 *
 * An item goes to its person when they signed in through InfoDot; otherwise to the company's owners and admins. No comment text, guest
 * name or review note is sent. Each report is the company's whole current set ("complete"), so anything decided or resolved drops out on
 * the next run. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'design:report-activity';

    protected $description = 'Send each linked company\'s pending design reviews and open comments to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($team),
                        'complete' => true,
                        'summary' => $this->summary($team),
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Design on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The company's figures for its Dot.Design card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(Team $team): array
    {
        $reviews = $this->pendingReviews($team)->count();
        $comments = $this->openComments($team)->count();
        $inReview = $this->projects($team)->where('status', 'in_review')->count();
        $approved = $this->projects($team)->where('status', 'approved')->count();
        $url = route('design.projects.index');

        return [
            ['label' => 'Reviews waiting', 'count' => $reviews, 'tone' => $reviews > 0 ? 'attention' : 'normal', 'url' => $url],
            ['label' => 'Open comments', 'count' => $comments, 'tone' => $comments > 0 ? 'warning' : 'normal', 'url' => $url],
            ['label' => 'Projects in review', 'count' => $inReview, 'tone' => 'normal', 'url' => $url],
            ['label' => 'Approved projects', 'count' => $approved, 'tone' => 'good', 'url' => $url],
        ];
    }

    /** @return list<array<string, string>> */
    private function items(Team $team): array
    {
        $reviews = $this->pendingReviews($team)->orderBy('created_at')->orderBy('id')->limit(self::LIMIT)->get();
        $threads = $this->openComments($team)->groupBy('design_project_id')
            ->selectRaw('design_project_id, count(*) as open_count, min(created_at) as oldest')->orderBy('design_project_id')->limit(self::LIMIT)->get();

        $projects = DesignProject::query()->withoutGlobalScopes()
            ->whereIn('id', $reviews->pluck('design_project_id')->merge($threads->pluck('design_project_id'))->unique())->get()->keyBy('id');
        $people = $this->people($reviews->pluck('reviewer_id')->merge($projects->pluck('user_id')));

        $items = $reviews->map(function (DesignReview $review) use ($projects, $people) {
            $asked = CarbonImmutable::instance($review->created_at ?? now());

            return $this->item('review-'.$review->id, 'Review the design: '.($projects->get($review->design_project_id)->name ?? 'a project'),
                'Asked on '.$asked->format('j M'), 'approval', 'high', $review->design_project_id, $asked, $people->get($review->reviewer_id));
        });

        $items = $items->concat($threads->map(function (DesignComment $thread) use ($projects, $people) {
            $project = $projects->get($thread->design_project_id);
            $count = (int) $thread->getAttribute('open_count');
            $oldest = CarbonImmutable::parse((string) $thread->getAttribute('oldest'));

            return $this->item('comments-'.$thread->design_project_id, $count.' open '.($count === 1 ? 'comment' : 'comments').': '.($project->name ?? 'a project'),
                'Oldest from '.$oldest->format('j M'), 'reply', 'normal', $thread->design_project_id, $oldest, $project !== null ? $people->get($project->user_id) : null);
        }));

        return $items->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)->values()->all();
    }

    /**
     * The company's live projects. DesignProject carries a workspace scope that only applies to a signed-in person, so the team is named.
     *
     * @return Builder<DesignProject>
     */
    private function projects(Team $team): Builder
    {
        return DesignProject::query()->withoutGlobalScopes()->where('team_id', $team->id)->where('status', '!=', 'archived');
    }

    /** @return Builder<DesignReview> */
    private function pendingReviews(Team $team): Builder
    {
        return DesignReview::query()->where('status', ReviewStatus::Pending->value)->whereIn('design_project_id', $this->projects($team)->select('id'));
    }

    /**
     * Unresolved comment threads (top-level comments) on the company's live projects.
     *
     * @return Builder<DesignComment>
     */
    private function openComments(Team $team): Builder
    {
        return DesignComment::query()->whereIn('design_project_id', $this->projects($team)->select('id'))->whereNull('parent_id')->whereNull('resolved_at');
    }

    /**
     * @param  Collection<int, mixed>  $ids
     * @return Collection<int, string>
     */
    private function people(Collection $ids): Collection
    {
        return User::query()->whereIn('id', $ids->filter()->unique())->whereNotNull('infodot_user_uuid')->pluck('infodot_user_uuid', 'id');
    }

    /** @return array<string, string> */
    private function item(string $id, string $title, string $what, string $kind, string $priority, int $projectId, CarbonImmutable $at, ?string $person): array
    {
        return array_filter([
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'url' => route('design.projects.show', $projectId),
            'at' => $at->toIso8601String(),
            'priority' => $priority,
            'audience' => $person !== null ? 'person' : 'approvers',
            'person' => $person,
        ], fn ($value) => $value !== null);
    }
}
