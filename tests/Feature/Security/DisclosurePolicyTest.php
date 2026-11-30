<?php

namespace Tests\Feature\Security;

use Illuminate\Support\Carbon;
use Tests\TestCase;

/** EA-1 S-07: a machine-readable disclosure contact (RFC 9116) that has not expired, and a written policy in the repository. */
class DisclosurePolicyTest extends TestCase
{
    public function test_security_txt_names_a_contact_and_has_not_expired(): void
    {
        $txt = (string) file_get_contents(public_path('.well-known/security.txt'));

        $this->assertMatchesRegularExpression('/^Contact: mailto:\S+@\S+$/m', $txt);
        $this->assertMatchesRegularExpression('/^Canonical: https:\/\/design\.infodot\.co\.za\/\.well-known\/security\.txt$/m', $txt);
        $this->assertSame(1, preg_match('/^Expires: (\S+)$/m', $txt, $m));
        $this->assertTrue(now()->addDays(30)->lt(Carbon::parse($m[1])), 'security.txt expires within 30 days: renew it');
    }

    public function test_the_repository_has_a_security_policy(): void
    {
        $this->assertFileExists(base_path('SECURITY.md'));
        $this->assertStringContainsString('privacy@infodot.co.za', (string) file_get_contents(base_path('SECURITY.md')));
    }
}
