<?php

namespace Tests\Feature;

use Tests\TestCase;

/** EA-5 U-03: the legal and sign-in pages say which page they are in the <title>, like every signed-in page. */
class GuestPageTitlesTest extends TestCase
{
    public function test_legal_pages_name_themselves(): void
    {
        foreach (['policy.show' => 'Privacy', 'terms.show' => 'Terms', 'cookies' => 'Cookies'] as $route => $name) {
            $this->get(route($route))->assertOk()->assertSee("<title>{$name} | Dot.Design</title>", false);
        }
    }

    public function test_prose_reads_the_design_system_ink_in_every_theme(): void
    {
        // EA-5 U-01: Tailwind's .prose comes later in app.css; only the doubled class outranks its grey ink.
        $this->assertStringContainsString('.lt-prose, .lt-prose.prose { --tw-prose-body: var(--lt-ink-2);', (string) file_get_contents(resource_path('css/ds/pages.css')));
    }
}
