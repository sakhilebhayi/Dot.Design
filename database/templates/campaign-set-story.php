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
    'slug' => 'campaign-set-story', 'name' => 'Campaign set: story',
    'description' => 'The story of a five-piece campaign set, for Instagram, Facebook and WhatsApp status: headline, offer sticker over the picture, dates and a button, kept clear of the app buttons at the top and bottom.',
    'category' => 'social', 'kind' => 'instagram-story',
    'standard' => ['stages' => ['grow'], 'processes' => ['planning-and-running-a-marketing-campaign']],
    'industries' => ['retail', 'food', 'general'], 'purposes' => ['sale', 'advertise'], 'objectives' => ['sales', 'footfall'],
    'styles' => ['bold'], 'platforms' => ['instagram', 'facebook', 'whatsapp'], 'format_key' => 'instagram-story', 'popularity' => 61,
])->palette(new Palette('#f7f0e4', '#13392b', '#b83c14', '#eadcc4', '#e9a91f'))->type(new TypePair('fraunces', 'dm-sans', 700, 500));

$p = $t->page();
$p->bg('bg');

$p->rect(0, 1884, 1080, 12, 'accent', ['name' => 'Stripe 1']);
$p->rect(0, 1896, 1080, 12, 'extra', ['name' => 'Stripe 2']);
$p->rect(0, 1908, 1080, 12, 'ink', ['name' => 'Stripe 3']);

$p->text('Your Business', 90, 280, 900, ['size' => 36, 'weight' => 700, 'ls' => 0.12, 'case' => 'upper', 'role' => 'logo', 'bind' => 'business_name', 'name' => 'Business name']);
$p->text("Month-end\nspecials", 90, 336, 900, ['font' => 'head', 'size' => 150, 'lh' => 0.95, 'ls' => -0.01, 'role' => 'headline', 'bind' => 'headline', 'name' => 'Headline']);
$p->text('Stock up on what you use every week', 90, 680, 520, ['size' => 42, 'lh' => 1.25, 'role' => 'subhead', 'bind' => 'subheadline', 'name' => 'Supporting line']);

$p->photo(90, 940, 900, 400, 'photo_1', 'plain', ['radius' => 32, 'name' => 'Product picture']);
$p->ellipse(640, 650, 320, 320, 'accent', ['name' => 'Offer sticker']);
$p->text("Up to\n25% off", 687, 697, 226, ['font' => 'head', 'size' => 54, 'lh' => 1.1, 'color' => 'bg', 'align' => 'center', 'valign' => 'middle', 'h' => 226, 'role' => 'price', 'bind' => 'offer', 'name' => 'Offer text']);

$p->text('25 to 31 March', 90, 1372, 500, ['size' => 44, 'weight' => 700, 'valign' => 'middle', 'h' => 96, 'role' => 'contact', 'bind' => 'date', 'name' => 'Dates']);
$p->button('Shop now', 620, 1368, 370, 104, 'ink', 'bg', ['size' => 40]);

return $t->done();
