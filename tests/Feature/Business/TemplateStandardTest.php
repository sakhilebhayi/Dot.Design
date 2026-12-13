<?php

namespace Tests\Feature\Business;

use App\Models\DesignProject;
use App\Models\DesignTemplate;
use App\Services\Design\TemplateChecker;
use App\Services\Design\TemplateImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BusinessFixtures;
use Tests\TestCase;

/** The template standard (connected template library T1) on curated templates, and the recruitment poster (T2). */
class TemplateStandardTest extends TestCase
{
    use BusinessFixtures;
    use RefreshDatabase;

    /** @return list<array<string, mixed>> the library's definitions, as the importer reads them */
    private function library(): array
    {
        $read = app(TemplateImporter::class)->read();
        $this->assertSame([], $read['refused']);

        return $read['valid'];
    }

    public function test_every_library_template_carries_the_full_standard(): void
    {
        foreach ($this->library() as $definition) {
            $standard = $definition['standard'];
            $this->assertSame(DesignTemplate::STANDARD, array_keys($standard), $definition['slug']);
            $this->assertSame($definition['status'], $standard['status'], $definition['slug']);
            $this->assertSame('InfoDot library', $standard['owner']);
            $this->assertArrayHasKey($standard['jurisdiction'], DesignTemplate::JURISDICTIONS);
            $this->assertTrue($standard['sample_data'], $definition['slug'].': curated designs show example words and pictures');
        }
    }

    public function test_the_checker_refuses_a_standard_that_breaks_the_shape(): void
    {
        $definition = collect($this->library())->firstWhere('slug', 'recruitment-poster-tabs');
        $checker = app(TemplateChecker::class);

        $this->assertSame([], $checker->checkDefinition($definition));

        $bad = fn (array $change) => $checker->checkDefinition(['standard' => array_merge($definition['standard'], $change)] + $definition);
        $this->assertNotEmpty($bad(['status' => 'draft']), 'a status that differs from the template');
        $this->assertNotEmpty($bad(['jurisdiction' => 'UK']), 'a jurisdiction no platform shares');
        $this->assertNotEmpty($bad(['stages' => ['someday']]));
        $this->assertNotEmpty($bad(['processes' => ['Not A Slug']]));
        $this->assertNotEmpty($bad(['review_due_on' => '2026-01-01']), 'due before it was reviewed');
        $this->assertNotEmpty($bad(['notice' => '']));

        $missing = $definition['standard'];
        unset($missing['qa_status']);
        $this->assertNotEmpty($checker->checkDefinition(['standard' => $missing] + $definition));
    }

    public function test_import_stores_the_standard_once_and_reads_status_and_version_from_their_columns(): void
    {
        $importer = app(TemplateImporter::class);
        $importer->import($this->library());

        $poster = DesignTemplate::withoutGlobalScopes()->where('slug', 'recruitment-poster-tabs')->firstOrFail();
        $this->assertArrayNotHasKey('status', $poster->standard, 'status lives in its own column');
        $this->assertArrayNotHasKey('version', $poster->standard, 'version lives in its own column');

        $standard = $poster->standard();
        $this->assertSame(DesignTemplate::STANDARD, array_keys($standard));
        $this->assertSame('1.0', $standard['version']);
        $this->assertSame('published', $standard['status']);
        $this->assertSame(['writing-a-job-description-and-advert'], $standard['processes']);

        $poster->forceFill(['status' => 'retired'])->save();
        $this->assertSame('retired', $poster->fresh()->standard()['status'], 'an operator retiring a template is the status the standard reports');

        $this->assertSame('ZA', DesignTemplate::withoutGlobalScopes()->where('slug', 'quotation-clean')->firstOrFail()->standard()['jurisdiction']);
    }

    public function test_reseeding_a_live_template_from_before_the_standard_adds_it_and_bumps_the_version_once(): void
    {
        $importer = app(TemplateImporter::class);
        $importer->import($this->library());
        $quote = DesignTemplate::withoutGlobalScopes()->where('slug', 'quotation-clean')->firstOrFail();
        // As production holds it today: no standard, and the hash from before the column existed.
        $quote->forceFill(['standard' => null, 'content_hash' => sha1('before the standard'), 'version' => 3, 'uses' => 12])->save();

        $report = $importer->import($this->library());
        $this->assertContains('quotation-clean', $report['updated']);
        $quote = $quote->fresh();
        $this->assertSame('ZA', $quote->standard()['jurisdiction']);
        $this->assertSame(4, $quote->version);
        $this->assertSame(12, $quote->uses, 'usage is kept');

        $this->assertContains('quotation-clean', $importer->import($this->library())['unchanged'], 'a second seed changes nothing');
    }

    public function test_the_poster_gives_its_relabelled_slots_their_own_help(): void
    {
        $slots = collect(collect($this->library())->firstWhere('slug', 'recruitment-poster-tabs')['slots'])->keyBy('key');
        $this->assertSame('The last day you will take applications.', $slots['date']['help']);
        $this->assertSame('The name of your business, as customers know it.', $slots['business_name']['help'], 'unrelabelled slots keep the library help');
    }

    public function test_a_saved_template_has_no_standard(): void
    {
        $this->seedFixtureTemplates();
        $saved = DesignTemplate::withoutGlobalScopes()->firstOrFail();
        $saved->forceFill(['standard' => null])->save();

        $this->assertNull($saved->fresh()->standard());
    }

    public function test_the_template_list_and_detail_carry_the_standard(): void
    {
        app(TemplateImporter::class)->import($this->library());
        $user = $this->workspaceUser();

        $detail = $this->actingAs($user)->getJson(route('design.templates.show', 'quotation-clean'))->assertOk()->json();
        $this->assertSame('ZA', $detail['standard']['jurisdiction']);

        $rows = collect();
        foreach ([1, 2] as $page) {
            $list = $this->actingAs($user)->getJson(route('design.templates.index', ['per_page' => 48, 'page' => $page]))->assertOk()->json();
            $rows = $rows->merge($list['data'] ?? $list['templates'] ?? []);
        }
        $row = $rows->firstWhere('slug', 'recruitment-poster-tabs');
        $this->assertNotNull($row);
        $this->assertSame(['writing-a-job-description-and-advert'], $row['standard']['processes']);
    }

    public function test_a_link_naming_a_template_opens_it_in_the_browser_and_makes_nothing(): void
    {
        app(TemplateImporter::class)->import($this->library());
        $user = $this->workspaceUser();
        $projects = DesignProject::query()->count();

        $html = $this->actingAs($user)->get(route('design.templates.index', ['template' => 'recruitment-poster-tabs']), ['Accept' => 'text/html'])->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<script type="application/json" id="templates-boot">(.*?)</script>#s', $html, $m));
        $this->assertSame('recruitment-poster-tabs', json_decode($m[1], true)['open']);
        $this->assertSame($projects, DesignProject::query()->count());
    }

    public function test_the_recruitment_poster_asks_for_the_job_in_its_own_words(): void
    {
        $poster = collect($this->library())->firstWhere('slug', 'recruitment-poster-tabs');
        $labels = collect($poster['slots'])->pluck('label', 'key');

        $this->assertSame('Job title', $labels['subheadline']);
        $this->assertSame('What the job asks for', $labels['description']);
        $this->assertSame('Closing date', $labels['date']);
        $this->assertSame('How to apply', $labels['cta']);
        $this->assertSame('poster', $poster['kind']);
        $this->assertSame('a3-portrait', $poster['format_key']);
    }
}
