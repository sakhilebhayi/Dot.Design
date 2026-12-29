<?php

/*
 * Six processes do the same kind of thing at the same moment. A workspace keeps one default brand kit, a kit gets a new version for every change, a
 * design has one open review, a review is decided once, and nobody is answered with an error. SQLite has one writer at a time, so the test suite
 * cannot show this. It commits rows: never for a real database.
 */

use App\Models\BrandKit;
use App\Models\DesignAsset;
use App\Models\DesignProject;
use App\Models\DesignReview;
use App\Models\Team;
use App\Models\User;
use App\Services\Design\BrandKitService;
use App\Services\Design\ReviewRefused;
use App\Services\Design\ReviewService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    $owner = User::findOrFail($id['owner']);
    Auth::setUser($owner);
    $kits = app(BrandKitService::class);
    $reviews = app(ReviewService::class);
    $kit = in_array($argv[1], ['default', 'delete', 'picture'], true) ? BrandKit::query()->findOrFail($id['kits'][$argv[1] === 'picture' ? 0 : $n]) : null;
    $project = DesignProject::withoutGlobalScopes()->findOrFail($id['project']);
    $review = isset($id['review']) ? DesignReview::findOrFail($id['review']) : null;
    $run = match ($argv[1]) {
        'create' => fn () => $kits->create($owner, ['name' => "Kit {$n}"]),
        'default' => fn () => $kits->makeDefault($kit),
        'delete' => fn () => $n < 5 ? $kits->delete($kit, $owner) : null,
        'picture' => fn () => $kits->attachAsset($kit, $owner, $id['pictures'][$n], 'image'),
        'ask' => fn () => $reviews->request($project, $owner, $id['reviewer'], null),
        'approve' => fn () => $reviews->approve($review, User::findOrFail($id['reviewer'])),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $run();
        echo 'fine';
    } catch (ReviewRefused) {
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.5);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'DB_BUSY_TIMEOUT' => '20000'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());

    return array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getOutput().$p->getErrorOutput(), 0, 260))), $all));
}

$bad = 0;
$say = function (string $what, int $round, bool $ok, array $said, string $found, array $want = ['fine' => 6]) use (&$bad): void {
    ksort($said);
    $ok = $ok && $said === $want;
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};

for ($round = 1; $round <= 4; $round++) {
    $owner = User::factory()->withPersonalTeam()->create(['email' => 'race-'.str()->uuid().'@example.test']);
    $reviewer = User::factory()->withPersonalTeam()->create(['email' => 'race-'.str()->uuid().'@example.test']);
    $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Race', 'personal_team' => false]);
    DB::table('team_user')->where('team_id', $team->id)->delete(); // a made-up row may already carry this number: the table has no foreign keys
    $team->users()->attach($reviewer->id, ['role' => 'admin']);
    $owner->forceFill(['current_team_id' => $team->id])->save();
    $project = new DesignProject(['user_id' => $owner->id, 'name' => 'Race', 'type' => 'graphic', 'width' => 1200, 'height' => 628, 'unit' => 'px']);
    $project->forceFill(['visibility' => 'team', 'team_id' => $team->id])->save();
    $project->addPage();
    $ids = ['owner' => $owner->id, 'reviewer' => $reviewer->id, 'project' => $project->id];
    $defaults = fn (): int => DB::table('brand_kits')->where('team_id', $team->id)->where('is_default', true)->count();

    $said = six('create', $ids);
    $ids['kits'] = DB::table('brand_kits')->where('team_id', $team->id)->orderBy('id')->pluck('id')->all();
    $say('six first brand kits', $round, count($ids['kits']) === 6 && $defaults() === 1, $said, count($ids['kits']).' kits, '.$defaults().' default');
    if (count($ids['kits']) < 6) {
        continue;
    }

    $said = six('default', $ids);
    $say('six kits made the default', $round, $defaults() === 1, $said, $defaults().' default');

    $ids['pictures'] = array_map(fn (int $i): int => DesignAsset::forceCreate(['user_id' => $owner->id, 'team_id' => $team->id, 'name' => "p$i", 'type' => 'image', 'file_path' => "race/$i.png", 'mime_type' => 'image/png', 'file_size' => 10, 'width' => 5, 'height' => 5])->id, range(0, 5));
    $before = (int) DB::table('brand_kits')->where('id', $ids['kits'][0])->value('version');
    $said = six('picture', $ids);
    $more = (int) DB::table('brand_kits')->where('id', $ids['kits'][0])->value('version') - $before;
    $say('six pictures put in one kit', $round, $more === 6, $said, "{$more} new versions");

    $said = six('delete', $ids);
    $left = DB::table('brand_kits')->where('team_id', $team->id)->count();
    $say('five of six kits deleted', $round, $left === 1 && $defaults() === 1, $said, "{$left} kit, ".$defaults().' default');

    $said = six('ask', $ids);
    $open = DB::table('design_reviews')->where('design_project_id', $project->id)->where('status', 'pending')->count();
    $say('six ask for a review', $round, $open === 1, $said, "{$open} open", ['fine' => 1, 'refused' => 5]);

    $ids['review'] = (int) DB::table('design_reviews')->where('design_project_id', $project->id)->min('id');
    $said = six('approve', $ids);
    $say('one review approved six times', $round, DB::table('design_projects')->where('id', $project->id)->value('status') === 'approved', $said, 'approved', ['fine' => 1, 'refused' => 5]);
}
exit($bad === 0 ? 0 : 1);
