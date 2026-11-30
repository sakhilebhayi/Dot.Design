<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

/** EA-1 D-02: the published policy names what the product does, and every link in it leads somewhere. */
class PrivacyPolicyContentTest extends TestCase
{
    private function policy(): string
    {
        return (string) file_get_contents(resource_path('markdown/policy.md'));
    }

    public function test_it_names_the_ai_provider_and_the_transfer_abroad(): void
    {
        $this->assertStringContainsString('Anthropic', $this->policy());
        $this->assertStringContainsString('outside South Africa', $this->policy());
    }

    public function test_it_covers_share_links_integrations_retention_and_self_service_rights(): void
    {
        foreach (['share link', 'Dot.Notify', 'Dot.Files', 'Dot.Analytics', '90 days', '2 years', 'download a copy', 'delete your Dot.Design account'] as $phrase) {
            $this->assertStringContainsStringIgnoringCase($phrase, $this->policy(), $phrase);
        }
    }

    public function test_every_internal_link_in_it_resolves(): void
    {
        preg_match_all('/\]\((\/[^)\s]*)\)/', $this->policy(), $m);

        $this->assertNotContains('/contact', $m[1], 'there is no /contact page');

        foreach ($m[1] as $path) {
            $this->get($path)->assertOk();
        }
    }
}
