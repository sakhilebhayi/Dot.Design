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
    'slug' => 'campaign-set-poster-a4', 'name' => 'Campaign set: A4 poster',
    'description' => 'The printed A4 poster of a five-piece campaign set, for a shop window or counter: headline, picture with the offer sticker, dates, a button and how to reach you.',
    'category' => 'marketing', 'kind' => 'poster',
    'standard' => ['stages' => ['grow'], 'processes' => ['planning-and-running-a-marketing-campaign']],
    'industries' => ['retail', 'food', 'general'], 'purposes' => ['sale', 'advertise'], 'objectives' => ['sales', 'footfall'],
    'styles' => ['bold'], 'platforms' => ['print'], 'format_key' => 'a4-portrait', 'popularity' => 60,
])->palette(new Palette('#f7f0e4', '#13392b', '#b83c14', '#eadcc4', '#e9a91f'))->type(new TypePair('fraunces', 'dm-sans', 700, 500));

$p = $t->page();
$p->bg('bg');

$p->rect(0, 806, 595, 12, 'accent', ['name' => 'Stripe 1']);
$p->rect(0, 818, 595, 12, 'extra', ['name' => 'Stripe 2']);
$p->rect(0, 830, 595, 12, 'ink', ['name' => 'Stripe 3']);

$p->text('Your Business', 40, 40, 400, ['size' => 11, 'weight' => 700, 'ls' => 0.14, 'case' => 'upper', 'role' => 'logo', 'bind' => 'business_name', 'name' => 'Business name']);
$p->text("Month-end\nspecials", 40, 62, 350, ['font' => 'head', 'size' => 62, 'lh' => 0.95, 'ls' => -0.01, 'role' => 'headline', 'bind' => 'headline', 'name' => 'Headline']);
$p->text('Stock up on what you use every week', 40, 214, 300, ['size' => 15, 'lh' => 1.3, 'role' => 'subhead', 'bind' => 'subheadline', 'name' => 'Supporting line']);

$p->photo(40, 300, 515, 340, 'photo_1', 'plain', ['radius' => 12, 'name' => 'Product picture']);
$p->ellipse(405, 170, 150, 150, 'accent', ['name' => 'Offer sticker']);
$p->text("Up to\n25% off", 427, 192, 106, ['font' => 'head', 'size' => 24, 'lh' => 1.1, 'color' => 'bg', 'align' => 'center', 'valign' => 'middle', 'h' => 106, 'role' => 'price', 'bind' => 'offer', 'name' => 'Offer text']);

$p->text('25 to 31 March', 40, 664, 240, ['size' => 18, 'weight' => 700, 'role' => 'contact', 'bind' => 'date', 'name' => 'Dates']);
$p->button('Shop now', 40, 702, 180, 46, 'ink', 'bg', ['size' => 15]);
$p->contactList([['phone', '012 345 6789', 'phone', 'phone'], ['globe', 'yourbusiness.co.za', 'website', 'website']], 320, 668, 235, 12, 'ink', 'accent');

return $t->done();
