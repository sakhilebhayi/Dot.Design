<?php

declare(strict_types=1);

require_once __DIR__.'/Support/bootstrap.php';

use Database\Templates\Support\Palette;
use Database\Templates\Support\Template;
use Database\Templates\Support\TypePair;

// Campaign set (connected template library T6): one message in five sizes. The five share the palette, the type pair,
// the bound slots (headline, subheadline, offer, date, cta, photo_1) and the three-stripe band, so a business fills one
// and the others read as the same campaign.
$t = Template::start([
    'slug' => 'campaign-set-web-banner', 'name' => 'Campaign set: web banner',
    'description' => 'The 728 by 90 website banner of a five-piece campaign set: your name, the headline, the offer and a button, read in a glance.',
    'category' => 'marketing', 'kind' => 'web-banner',
    'standard' => ['stages' => ['grow'], 'processes' => ['planning-and-running-a-marketing-campaign']],
    'industries' => ['retail', 'food', 'general'], 'purposes' => ['sale', 'advertise'], 'objectives' => ['sales', 'footfall'],
    'styles' => ['bold'], 'platforms' => ['web'], 'format_key' => 'web-banner-leaderboard', 'margin' => 8, 'popularity' => 58,
])->palette(new Palette('#f7f0e4', '#13392b', '#b83c14', '#eadcc4', '#e9a91f'))->type(new TypePair('fraunces', 'dm-sans', 700, 500));

$p = $t->page();
$p->bg('bg');

$p->rect(0, 0, 8, 90, 'accent', ['name' => 'Stripe 1']);
$p->rect(8, 0, 8, 90, 'extra', ['name' => 'Stripe 2']);
$p->rect(16, 0, 8, 90, 'ink', ['name' => 'Stripe 3']);

$p->text('Your Business', 40, 8, 128, ['size' => 13, 'weight' => 700, 'ls' => 0.1, 'case' => 'upper', 'lh' => 1.15, 'valign' => 'middle', 'h' => 74, 'role' => 'logo', 'bind' => 'business_name', 'name' => 'Business name']);
$p->text('Month-end specials', 178, 8, 250, ['font' => 'head', 'size' => 26, 'lh' => 1.0, 'valign' => 'middle', 'h' => 74, 'role' => 'headline', 'bind' => 'headline', 'name' => 'Headline']);
$p->rect(438, 22, 150, 46, 'accent', ['name' => 'Offer pill', 'radius' => 23]);
$p->text('Up to 25% off', 444, 22, 138, ['size' => 16, 'weight' => 700, 'color' => 'bg', 'align' => 'center', 'valign' => 'middle', 'h' => 46, 'role' => 'price', 'bind' => 'offer', 'name' => 'Offer text']);
$p->button('Shop now', 598, 22, 118, 46, 'ink', 'bg', ['size' => 15]);

return $t->done();
