<?php

namespace Tests\Feature;

use App\Models\DesignComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StudioWorld;
use Tests\TestCase;

/** EA-4 F-06: a comment listing is bounded in replies per thread as well as in threads. */
class CommentRepliesBoundTest extends TestCase
{
    use RefreshDatabase;
    use StudioWorld;

    public function test_replies_are_capped_per_thread_and_keep_their_order(): void
    {
        config(['design.studio.comments.max_replies_per_thread' => 3]);
        $w = $this->workspace();
        $project = $this->project($w['owner'], $w['team'], 'team');
        $url = route('design.projects.comments.store', $project);

        $roots = [];
        foreach (['A', 'B'] as $t) {
            $roots[$t] = $this->actingAs($w['editor'])->postJson($url, ['body' => "Thread {$t}"])->json('comment.id');
            foreach (range(1, 5) as $i) {
                $this->actingAs($w['viewer'])->postJson($url, ['body' => "{$t}{$i}", 'parent_id' => $roots[$t]])->assertCreated();
            }
        }

        $list = $this->actingAs($w['owner'])->getJson(route('design.projects.comments.index', $project))->assertOk();

        $list->assertJsonCount(2, 'comments');
        $this->assertSame(['A1', 'A2', 'A3'], array_column($list->json('comments.0.replies'), 'body'));
        $this->assertSame(['B1', 'B2', 'B3'], array_column($list->json('comments.1.replies'), 'body'));
        $this->assertSame(12, DesignComment::count());
    }
}
