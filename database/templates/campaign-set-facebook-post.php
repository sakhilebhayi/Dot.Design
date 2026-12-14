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
    'slug' => 'campaign-set-facebook-post', 'name' => 'Campaign set: Facebook post',
    'description' => 'The Facebook post of a five-piece campaign set: the headline and dates on the left, the picture on the right with the offer sticker on its edge, and a button.',
    'category' => 'social', 'kind' => 'facebook-post',
    'standard' => ['stages' => ['grow'], 'processes' => ['planning-and-running-a-marketing-campaign']],
    'industries' => ['retail', 'food', 'general'], 'purposes' => ['sale', 'advertise'], 'objectives' => ['sales', 'footfall'],
    'styles' => ['bold'], 'platforms' => ['facebook', 'linkedin'], 'format_key' => 'facebook-post', 'popularity' => 60,
])->palette(new Palette('#f7f0e4', '#13392b', '#b83c14', '#eadcc4', '#e9a91f'))->type(new TypePair('fraunces', 'dm-sans', 700, 500));

$p = $t->page();
$p->bg('bg');

$p->rect(0, 594, 1200, 12, 'accent', ['name' => 'Stripe 1']);
$p->rect(0, 606, 1200, 12, 'extra', ['name' => 'Stripe 2']);
$p->rect(0, 618, 1200, 12, 'ink', ['name' => 'Stripe 3']);

$p->text('Your Business', 64, 56, 520, ['size' => 22, 'weight' => 700, 'ls' => 0.12, 'case' => 'upper', 'role' => 'logo', 'bind' => 'business_name', 'name' => 'Business name']);
$p->text("Month-end\nspecials", 64, 96, 560, ['font' => 'head', 'size' => 84, 'lh' => 0.95, 'ls' => -0.01, 'role' => 'headline', 'bind' => 'headline', 'name' => 'Headline']);
$p->text('Stock up on what you use every week', 64, 300, 420, ['size' => 26, 'lh' => 1.25, 'role' => 'subhead', 'bind' => 'subheadline', 'name' => 'Supporting line']);
$p->text('25 to 31 March', 64, 416, 400, ['size' => 26, 'weight' => 700, 'role' => 'contact', 'bind' => 'date', 'name' => 'Dates']);
$p->button('Shop now', 64, 470, 240, 72, 'ink', 'bg', ['size' => 26]);

$p->photo(700, 48, 452, 522, 'photo_1', 'plain', ['radius' => 24, 'name' => 'Product picture']);
$p->ellipse(500, 330, 220, 220, 'accent', ['name' => 'Offer sticker']);
$p->text("Up to\n25% off", 532, 362, 155, ['font' => 'head', 'size' => 36, 'lh' => 1.1, 'color' => 'bg', 'align' => 'center', 'valign' => 'middle', 'h' => 155, 'role' => 'price', 'bind' => 'offer', 'name' => 'Offer text']);

return $t->done();
