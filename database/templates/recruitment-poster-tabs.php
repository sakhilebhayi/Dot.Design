<?php

declare(strict_types=1);

require_once __DIR__.'/Support/bootstrap.php';

use Database\Templates\Support\Palette;
use Database\Templates\Support\Sample;
use Database\Templates\Support\Template;
use Database\Templates\Support\TypePair;

// A notice-board job advert: the job in a band you can read from across the shop, what the job asks for, the closing date,
// how to apply, and a row of tear-off tabs with the phone number for people who walk past without a pen.
$t = Template::start([
    'slug' => 'recruitment-poster-tabs', 'name' => 'We are hiring poster',
    'description' => 'A job advert for a shop window or notice board. The job title in a strong band, what the job asks for, the closing date and how to apply, with tear-off tabs carrying your number. Print it on A3 or share it as a PDF.',
    'category' => 'marketing', 'kind' => 'poster',
    'industries' => ['retail', 'food', 'general'], 'purposes' => ['announcement', 'advertise'], 'objectives' => ['leads'],
    'styles' => ['bold', 'clean'], 'platforms' => ['print', 'pdf'], 'format_key' => 'a3-portrait', 'popularity' => 80,
    'slot_labels' => [
        'subheadline' => 'Job title', 'time' => 'Hours and place', 'description' => 'What the job asks for',
        'date' => 'Closing date', 'cta' => 'How to apply',
    ],
    'slot_help' => [
        'subheadline' => 'The job, as you would say it to someone at the counter.', 'time' => 'Full or part time, the days, and where the work is.',
        'description' => 'Three or four things the person needs, one per line.', 'date' => 'The last day you will take applications.',
        'cta' => 'What to send and where, or whether to bring it in.',
    ],
    'standard' => ['processes' => ['writing-a-job-description-and-advert'], 'stages' => ['manage']],
])->palette(new Palette('#f4efe4', '#151515', '#1f45c9', '#ffffff', '#c9c0ae'))->type(new TypePair('archivo-black', 'inter', 400, 400));

$p = $t->page();
$p->bg('bg');
$m = $p->m;
$cw = $p->cw();

// Masthead: who is hiring.
$p->text('Your Business', $m, $m, $cw - 150, ['size' => 20, 'weight' => 700, 'ls' => 0.12, 'case' => 'upper', 'role' => 'contact', 'bind' => 'business_name', 'name' => 'Business name']);
$p->rect($p->right() - 120, $m - 4, 120, 64, 'surface', ['name' => 'Logo backing', 'radius' => 6]);
$p->image($p->right() - 112, $m, 104, 56, ['bind' => 'logo', 'role' => 'logo', 'name' => 'Logo', 'fit' => 'contain']);

$p->text("WE'RE\nHIRING", $m, 118, $cw, ['font' => 'head', 'size' => 150, 'lh' => 0.92, 'case' => 'upper', 'role' => 'headline', 'bind' => 'headline', 'name' => 'Headline']);

// The job, in a band that runs to the edge so it reads from across the room.
$p->rect(0, 430, $p->w, 132, 'accent', ['name' => 'Job band']);
$p->text('Sales assistant', $m, 452, $cw, ['font' => 'head', 'size' => 52, 'lh' => 1.05, 'color' => 'surface', 'role' => 'subhead', 'bind' => 'subheadline', 'name' => 'Job title']);
$p->text('Full time, Monday to Saturday, at our Main Street shop', $m, 516, $cw, ['size' => 21, 'weight' => 600, 'color' => 'surface', 'role' => 'body', 'bind' => 'time', 'name' => 'Hours and place']);

// What the job asks for, beside a picture of the team or the shop.
$col = ($cw - 30) * 0.56;
$p->text('What you need', $m, 600, $col, ['font' => 'head', 'size' => 26, 'lh' => 1.1, 'role' => 'subhead', 'name' => 'Requirements heading']);
$p->text("• Matric, and a year in retail\n• Friendly and patient with customers\n• Confident with a till and cash\n• Free to work on Saturdays", $m, 646, $col, ['size' => 23, 'lh' => 1.5, 'role' => 'body', 'bind' => 'description', 'name' => 'What the job asks for']);
$p->photo($m + $col + 30, 600, $cw - $col - 30 - 14, 250, 'photo_1', 'offset', ['name' => 'Team picture']);

// When to apply by, and how.
$p->text('Apply by', $m, 872, $cw, ['size' => 16, 'weight' => 700, 'ls' => 0.12, 'case' => 'upper', 'role' => 'body', 'name' => 'Apply by']);
$p->text('Friday 30 January', $m, 894, $cw, ['font' => 'head', 'size' => 34, 'lh' => 1.1, 'color' => 'accent', 'role' => 'subhead', 'bind' => 'date', 'name' => 'Closing date']);
$p->text('Send your CV and a short note about yourself, or bring it to the shop.', $m, 942, $cw, ['size' => 20, 'role' => 'body', 'bind' => 'cta', 'name' => 'How to apply']);
$p->contactRow([['mail', Sample::EMAIL, 'email', 'email'], ['phone', Sample::PHONE, 'phone', 'phone']], $m, 994, $cw, 19, 'ink', 'accent');

// Tear-off tabs: a cut line, then the number repeated across the bottom.
$tabsTop = 1046;
$tabsH = $p->bottom() - $tabsTop;
$n = 5;
$tw = $cw / $n;
$p->rule($m, $tabsTop, $cw, 1.5, 'extra', ['name' => 'Cut line']);
$p->icon('scissors', $m - 2, $tabsTop - 11, 22, 'ink', ['name' => 'Cut here']);
for ($i = 0; $i < $n; $i++) {
    if ($i > 0) {
        // the edges run to the paper's edge, so each tab tears off cleanly
        $p->rule($m + $i * $tw, $tabsTop, 1.5, $p->h - $tabsTop, 'extra', ['name' => 'Tab edge '.$i]);
    }
    $p->text(Sample::PHONE, $m + $i * $tw + 6, $tabsTop + 10, $tw - 12, ['size' => 19, 'weight' => 700, 'lh' => 1.2, 'align' => 'center', 'valign' => 'middle', 'h' => $tabsH - 20, 'role' => 'contact', 'bind' => 'phone', 'name' => 'Tab '.($i + 1)]);
}

return $t->done();
