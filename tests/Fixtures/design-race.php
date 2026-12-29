<?php

/*
 * Six colleagues work in one design at the same time, each from their own process, through the application's own pages. Everyone saves a page of their
 * own; everyone also adds, copies, moves and deletes pages and saves versions, and changes one page together. Nobody may be answered with an error, no
 * accepted save may go missing, and the pages stay numbered 1, 2, 3. Then pictures: one person deletes a picture while another places it. A page may
 * never show a picture that is gone. It commits rows: never for a real database.
 */

use App\Models\DesignAsset;
use App\Models\DesignCanvas;
use App\Models\DesignProject;
use App\Models\Team;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as Console;
use Illuminate\Contracts\Http\Kernel as Http;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Console::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});

const PEOPLE = 6;
const TURNS = 20;
const PICTURES = 40;

$text = fn (string $words): array => ['id' => 't1', 'type' => 'text', 'x' => 10, 'y' => 20, 'width' => 300, 'height' => 60, 'text' => $words, 'fontSize' => 32, 'color' => '#111111'];

if (in_array($argv[1] ?? '', ['work', 'place', 'remove'], true)) {
    [$person, $projectId, $userId, $mine, $shared] = array_map('intval', array_slice($argv, 2, 5));
    $user = User::findOrFail($userId);
    $http = $app->make(Http::class);
    $did = ['saved' => 0, 'together' => 0, 'added' => 0, 'moved' => 0, 'versions' => 0, 'again' => 0, 'errors' => [], 'last' => null, 'pictures' => []];

    $ask = function (string $method, string $path, array $body = [], array $fine = []) use ($app, $http, $user, &$did): array {
        Cache::flush(); // the limit on requests a minute is not what this looks at
        $app->forgetScopedInstances();
        Auth::guard('web')->setUser($user->fresh());
        $request = Request::create($path, $method, [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], $method === 'GET' ? null : json_encode($body));
        $response = $http->handle($request);
        $http->terminate($request, $response);
        $code = $response->getStatusCode();
        if ($code >= 400 && ! in_array($code, $fine, true)) {
            $why = isset($response->exception) ? $response->exception->getMessage() : (string) $response->getContent();
            $did['errors'][] = "$method ".preg_replace('/\d+/', 'N', $path)." answered $code: ".preg_replace('/\d+/', 'N', mb_substr($why, 0, 260));
        }

        return [$code, json_decode((string) $response->getContent(), true) ?? []];
    };
    // An editor that is out of date (409) loads the page again and repeats the change.
    $save = function (int $page, string $words) use ($ask, $projectId, $text, &$did): bool {
        for ($try = 0; $try < 60; $try++) {
            $revision = (int) DesignCanvas::whereKey($page)->value('revision');
            [$code] = $ask('PUT', "/design/projects/$projectId/pages/$page", ['revision' => $revision, 'elements' => [$text($words)]], [409]);
            if ($code !== 409) {
                return $code === 200;
            }
            $did['again']++;
        }
        $did['errors'][] = 'still out of date after 60 tries';

        return false;
    };

    if ($argv[1] !== 'work') {
        $at = (float) $argv[7];
        foreach (json_decode($argv[8], true) as $n => [$page, $picture]) {
            usleep((int) max(0, ($at + $n * 0.15 + ($argv[1] === 'place' ? $n % 10 * 0.0015 : 0) - microtime(true)) * 1e6)); // not always the same one first
            $did['pictures'][] = $argv[1] === 'place'
                ? $ask('PUT', "/design/projects/$projectId/pages/$page", ['revision' => 1, 'elements' => [['id' => 'i1', 'type' => 'image', 'x' => 0, 'y' => 0, 'width' => 50, 'height' => 50, 'asset_id' => $picture]]], [422])[0]
                : $ask('DELETE', "/design/assets/$picture", [], [409])[0];
        }
        echo "\nDID".json_encode($did);
        exit(0);
    }

    for ($turn = 1; $turn <= TURNS; $turn++) {
        if ($save($mine, "p{$person}t{$turn}")) {
            $did['saved']++;
            $did['last'] = "p{$person}t{$turn}";
        }
        if ($turn % 3 === $person % 3) {
            $did['together'] += $save($shared, "together p{$person}t{$turn}") ? 1 : 0;
        }
        if ($turn % 4 === $person % 4) {
            $path = $turn % 8 < 4 ? "/design/projects/$projectId/pages" : "/design/projects/$projectId/pages/$mine/duplicate";
            [$code, $said] = $ask('POST', $path, $turn % 8 < 4 ? ['after_page_id' => $mine] : []);
            if ($code === 201) {
                $did['added']++;
                [$code] = $ask('DELETE', "/design/projects/$projectId/pages/".$said['page']['id']);
            }
        }
        if ($turn % 5 === $person % 5) {
            $order = DesignCanvas::where('design_project_id', $projectId)->pluck('id')->shuffle()->all();
            [$code] = $ask('PUT', "/design/projects/$projectId/pages/order", ['order' => $order], [422]); // a page came or went meanwhile
            $did['moved'] += $code === 200 ? 1 : 0;
        }
        if ($turn % 7 === $person) {
            [$code] = $ask('POST', "/design/projects/$projectId/versions", ['label' => "p{$person}t{$turn}"]);
            $did['versions'] += $code < 300 ? 1 : 0;
        }
        $ask('GET', "/design/projects/$projectId/document");
    }
    echo "\nDID".json_encode($did);
    exit(0);
}

$run = function (array $jobs): array {
    $all = array_map(fn (array $job): Process => new Process([PHP_BINARY, __FILE__, ...array_map('strval', $job)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'DB_BUSY_TIMEOUT' => '20000'], timeout: 150), $jobs);
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());

    return array_map(fn (Process $p) => json_decode((string) last(explode("\nDID", $p->getOutput())), true) ?? ['errors' => ['died: '.mb_substr($p->getOutput().$p->getErrorOutput(), 0, 300)]], $all);
};
$owner = User::factory()->withPersonalTeam()->create(['email' => 'race-'.str()->uuid().'@example.test']);
$team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Race', 'personal_team' => false]);
DB::table('team_user')->where('team_id', $team->id)->delete(); // a made-up row may already carry this number: the table has no foreign keys
$make = function () use ($owner, $team): DesignProject {
    $project = new DesignProject(['user_id' => $owner->id, 'name' => 'Race', 'type' => 'graphic', 'width' => 1200, 'height' => 628, 'unit' => 'px']);
    $project->forceFill(['visibility' => 'team', 'team_id' => $team->id])->save();

    return $project;
};
$people = array_map(function () use ($team): User {
    $user = User::factory()->withPersonalTeam()->create(['email' => 'race-'.str()->uuid().'@example.test']);
    $team->users()->attach($user->id, ['role' => 'editor']);

    return $user;
}, range(1, PEOPLE));

// Many hands on one design
$project = $make();
$shared = $project->addPage(['elements' => []]);
$pages = array_map(fn () => $project->addPage(['elements' => []]), $people);
$start = microtime(true);
$all = $run(array_map(fn (int $i) => ['work', $i + 1, $project->id, $people[$i]->id, $pages[$i]->id, $shared->id], array_keys($people)));
$seconds = round(microtime(true) - $start, 1);
$sum = [];
foreach (['saved', 'together', 'added', 'moved', 'versions', 'again'] as $key) {
    $sum[$key] = array_sum(array_column($all, $key));
}
$errors = array_merge(...array_column($all, 'errors'));
$sum['errors'] = count($errors);
$sum['lost'] = 0;
foreach ($pages as $i => $page) {
    $page = $page->fresh();
    $sum['lost'] += ($page?->elements[0]['text'] ?? null) === ($all[$i]['last'] ?? '') && (int) $page->revision === 1 + ($all[$i]['saved'] ?? 0) ? 0 : 1;
}
$sum['lost'] += (int) $shared->fresh()->revision === 1 + $sum['together'] ? 0 : 1;
$numbers = DesignCanvas::where('design_project_id', $project->id)->orderBy('page_number')->pluck('page_number')->all();
$sum['misnumbered'] = $numbers === range(1, PEOPLE + 1) ? 0 : 1;
$automatic = DB::table('design_versions')->where('design_project_id', $project->id)->where('kind', 'auto')->whereNull('label')->count();
$sum['extra copies'] = max(0, $automatic - 1);
$ok = $sum['saved'] === PEOPLE * TURNS && $sum['errors'] + $sum['lost'] + $sum['misnumbered'] + $sum['extra copies'] === 0;
echo $ok ? 'ok   ' : 'FAIL ', PEOPLE, ' people, ', TURNS, " turns each, {$seconds} s: ", json_encode($sum), "\n";

// A picture deleted while it is placed
$project = $make();
$pairs = [];
for ($i = 0; $i < PICTURES; $i++) {
    $picture = DesignAsset::forceCreate(['user_id' => $owner->id, 'team_id' => $team->id, 'name' => "p$i", 'type' => 'image', 'file_path' => "race/$i.png", 'mime_type' => 'image/png', 'file_size' => 10, 'width' => 5, 'height' => 5]);
    $pairs[] = [$project->addPage(['elements' => []])->id, $picture->id];
}
$at = microtime(true) + 1.5;
$both = $run([['place', 1, $project->id, $owner->id, 0, 0, $at, json_encode($pairs)], ['remove', 2, $project->id, $owner->id, 0, 0, $at, json_encode($pairs)]]);
$gone = 0;
foreach ($pairs as [$page, $picture]) {
    $placed = str_contains((string) DB::table('design_canvases')->where('id', $page)->value('elements'), '"image"');
    $gone += $placed && ! DB::table('design_assets')->where('id', $picture)->exists() ? 1 : 0;
}
$pictureErrors = array_merge(...array_column($both, 'errors'));
$fine = $gone === 0 && $pictureErrors === [];
echo $fine ? 'ok   ' : 'FAIL ', PICTURES, ' pictures: ', $gone, ' placed but gone; placing ', json_encode(array_count_values($both[0]['pictures'] ?? [])), ', deleting ', json_encode(array_count_values($both[1]['pictures'] ?? [])), "\n";

foreach (array_slice(array_count_values(array_merge($errors, $pictureErrors)), 0, 8) as $error => $times) {
    echo "  {$times} x {$error}\n";
}
exit($ok && $fine ? 0 : 1);
