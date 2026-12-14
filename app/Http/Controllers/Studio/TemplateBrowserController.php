<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\DesignTemplate;
use App\Models\Team;
use App\Models\User;
use App\Services\Design\BrandKitService;
use App\Services\Design\Formats;
use App\Services\Design\TemplateRepository;
use App\Services\InfoDot\CompanyJourney;
use App\Support\Ui\StartScreen;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The template browser page. `design.templates.index` and `design.templates.show` are one URL each for two audiences: a script
 * asking for JSON gets the list or the template (TemplateController, unchanged); a browser navigating there gets the page.
 * The decision is the request's Accept header, so every existing JSON caller (they all send `Accept: application/json`) is unaffected.
 */
class TemplateBrowserController extends Controller
{
    public function index(Request $request, TemplateController $json, StartScreen $start, BrandKitService $kits, TemplateRepository $templates): JsonResponse|View
    {
        if ($request->expectsJson()) {
            return app()->call([$json, 'index']);
        }

        // ?template= is the name an InfoDot process step uses (as in Docs, Sheet and Forms); ?open= is the browser's own.
        return $this->page($request, $start, $kits, $templates, $request->query('open') ?? $request->query('template'), $json);
    }

    /** A template's own address opens the browser with its detail dialog showing. */
    public function show(Request $request, string $template, TemplateController $json, StartScreen $start, BrandKitService $kits, TemplateRepository $templates): JsonResponse|View
    {
        if ($request->expectsJson()) {
            return app()->call([$json, 'show'], ['template' => $template]);
        }

        return $this->page($request, $start, $kits, $templates, $template, $json);
    }

    /** Platform labels for the filter (the stored values are lower-case words). */
    private const PLATFORMS = [
        'instagram' => 'Instagram', 'facebook' => 'Facebook', 'linkedin' => 'LinkedIn', 'x' => 'X', 'tiktok' => 'TikTok', 'youtube' => 'YouTube',
        'whatsapp' => 'WhatsApp', 'pinterest' => 'Pinterest', 'print' => 'Print', 'pdf' => 'PDF', 'presentation' => 'Presentation',
        'email' => 'Email', 'web' => 'Website', 'digital' => 'Digital', 'office' => 'Office',
    ];

    private function page(Request $request, StartScreen $start, BrandKitService $kits, TemplateRepository $templates, mixed $open, TemplateController $json): View
    {
        $groups = app(Formats::class)->grouped();
        $recent = $templates->recentFor($request->user());
        $forYou = $this->forYou($request->user(), $templates);
        if ($forYou !== null) {
            $recent = $recent->except($forYou['templates']->modelKeys());
        }
        $shown = $recent->merge($forYou['templates'] ?? []);
        $pages = $shown->isEmpty() ? [] : DesignTemplate::query()->whereIn('id', $shown->modelKeys())->get(['id', 'pages', 'width', 'height'])->keyBy('id')->all();
        $card = fn (DesignTemplate $t) => $templates->summary($t) + (isset($pages[$t->id]) ? ['preview' => $json->firstPage($pages[$t->id])] : []);
        $kit = $kits->defaultFor($request->user());

        return view('design.templates.index', [
            'boot' => [
                'open' => is_string($open) && $open !== '' ? $open : null,
                'categories' => (array) config('design_copy.template_categories'),
                'platforms' => self::PLATFORMS,
                'formats' => collect($groups)->map(fn ($g) => ['label' => $g['label'], 'items' => collect($g['formats'])->map(fn ($f) => ['key' => $f['key'], 'label' => $f['label'], 'size_label' => $f['size_label'], 'width' => $f['px']['width'], 'height' => $f['px']['height']])->all()])->all(),
                'fonts' => $start->fontManifest(),
                'previous' => $start->previousBrief($request->user()),
                'kit' => $kit === null ? null : [
                    'id' => $kit->id,
                    'name' => $kit->name,
                    'colors' => collect((array) $kit->colors)->map(fn ($c) => ['hex' => $c['hex'], 'name' => $c['name'] ?? null])->take(6)->values()->all(),
                    'tagline' => $kit->tagline,
                    'website' => $kit->website,
                    'contacts' => (array) ($kit->contacts ?? []),
                ],
                // "Recently used" (T5): the last templates this person started a design from, with their first page to draw.
                'recent' => $recent->map($card)->values()->all(),
                // "For your business" (T5): the templates for the business's InfoDot journey stage, and why; null when not known.
                'for_you' => $forYou === null ? null : ['reason' => $forYou['reason'], 'templates' => $forYou['templates']->map($card)->values()->all()],
                'goals' => collect((array) config('design_brief_flow.goals'))->map(fn ($g) => $g['purpose'])->all(),
                'urls' => [
                    'templates' => route('design.templates.index'),
                    'facets' => route('design.templates.facets'),
                    'template_base' => url('design/templates'),
                    'from_brief' => route('design.projects.from-brief'),
                    'start' => route('design.start'),
                ],
            ],
        ]);
    }

    /**
     * The business's stage from InfoDot and the templates for it, with the sentence that says why. Null in a personal
     * workspace, with Connect off, or whenever InfoDot does not give the stage.
     *
     * @return array{reason: string, templates: Collection<int, DesignTemplate>}|null
     */
    private function forYou(User $user, TemplateRepository $templates): ?array
    {
        $team = $user->currentTeam;
        if (! $team instanceof Team) {
            return null;
        }
        $journey = app(CompanyJourney::class)->for($user, $team);
        if ($journey === null) {
            return null;
        }

        $found = $templates->forStage($journey['stage'], $user);
        if ($found->isEmpty()) {
            return null;
        }

        $level = $journey['level'] !== null && $journey['level_name'] !== null ? ' (level '.$journey['level'].', '.$journey['level_name'].')' : '';

        return [
            'reason' => $team->name.' is in the '.$journey['stage_name'].' stage on InfoDot'.$level.': '
                .lcfirst(rtrim(CompanyJourney::STAGES[$journey['stage']], '.')).'. These templates fit that stage.',
            'templates' => $found,
        ];
    }
}
