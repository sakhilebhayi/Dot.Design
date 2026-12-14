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
    'slug' => 'campaign-set-post-square', 'name' => 'Campaign set: square post',
    'description' => 'The square post of a five-piece campaign set: one headline, one offer sticker, the dates and a button. The story, Facebook post, A4 poster and web banner in the set carry the same message and look.',
    'category' => 'social', 'kind' => 'instagram-post',
    'standard' => ['stages' => ['grow'], 'processes' => ['planning-and-running-a-marketing-campaign']],
    'industries' => ['retail', 'food', 'general'], 'purposes' => ['sale', 'advertise'], 'objectives' => ['sales', 'footfall'],
    'styles' => ['bold'], 'platforms' => ['instagram', 'facebook', 'whatsapp'], 'format_key' => 'instagram-post-square', 'popularity' => 62,
])->palette(new Palette('#f7f0e4', '#13392b', '#b83c14', '#eadcc4', '#e9a91f'))->type(new TypePair('fraunces', 'dm-sans', 700, 500));

$p = $t->page();
$p->bg('bg');

// The set's signature: three stripes along the bottom edge.
$p->rect(0, 1044, 1080, 12, 'accent', ['name' => 'Stripe 1']);
$p->rect(0, 1056, 1080, 12, 'extra', ['name' => 'Stripe 2']);
$p->rect(0, 1068, 1080, 12, 'ink', ['name' => 'Stripe 3']);

$p->text('Your Business', 72, 72, 640, ['size' => 30, 'weight' => 700, 'ls' => 0.12, 'case' => 'upper', 'role' => 'logo', 'bind' => 'business_name', 'name' => 'Business name']);
$p->text("Month-end\nspecials", 72, 128, 640, ['font' => 'head', 'size' => 112, 'lh' => 0.95, 'ls' => -0.01, 'role' => 'headline', 'bind' => 'headline', 'name' => 'Headline']);
$p->text('Stock up on what you use every week', 72, 392, 640, ['size' => 34, 'lh' => 1.25, 'h' => 90, 'role' => 'subhead', 'bind' => 'subheadline', 'name' => 'Supporting line']);

// The picture runs the full width; the offer sticker is pinned to its top right corner.
$p->photo(72, 500, 936, 400, 'photo_1', 'plain', ['radius' => 28, 'name' => 'Product picture']);
$p->ellipse(740, 240, 280, 280, 'accent', ['name' => 'Offer sticker']);
$p->text("Up to\n25% off", 782, 282, 197, ['font' => 'head', 'size' => 46, 'lh' => 1.1, 'color' => 'bg', 'align' => 'center', 'valign' => 'middle', 'h' => 197, 'role' => 'price', 'bind' => 'offer', 'name' => 'Offer text']);

$p->text('25 to 31 March', 72, 926, 560, ['size' => 38, 'weight' => 700, 'valign' => 'middle', 'h' => 96, 'role' => 'contact', 'bind' => 'date', 'name' => 'Dates']);
$p->button('Shop now', 708, 926, 300, 96, 'ink', 'bg', ['size' => 34]);

return $t->done();
