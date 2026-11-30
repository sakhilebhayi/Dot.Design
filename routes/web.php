<?php

use App\Http\Controllers\AiGenerationController;
use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Http\Controllers\ComponentController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\DesignAssetController;
use App\Http\Controllers\DesignCanvasController;
use App\Http\Controllers\DesignCanvasExportController;
use App\Http\Controllers\DesignProjectController;
use App\Http\Controllers\DesignTokenController;
use App\Http\Controllers\Studio\SearchController;
use App\Http\Controllers\TokenConsumptionRecordController;
use App\Http\Controllers\TokenSetController;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\RefuseBearerTokens;
use App\Support\Ui\HomeSummary;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Fortify\Features;
use Laravel\Jetstream\Jetstream;

Route::post('/auth/ecosystem', [EcosystemAuthController::class, 'handle'])
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])
    ->middleware('throttle:10,1')
    ->name('ecosystem.auth');

// Links minted before the token moved into a POST body carried it in the URL. They are no longer honoured:
// the visitor is sent to the normal sign-in page and the token in the URL is never read.
Route::get('/auth/ecosystem', [EcosystemAuthController::class, 'legacy']);

// Content-Security-Policy violation reports. Browsers post these without a CSRF token, and they carry no login, so the
// route is CSRF-exempt and session-less (no session row or cookie per report); throttled, and the controller keeps only
// the violated directive and the blocked host.
Route::post('/csp-report', CspReportController::class)
    ->withoutMiddleware([
        'Illuminate\Foundation\Http\Middleware\PreventRequestForgery',
        'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken',
        'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken',
        StartSession::class,
        ShareErrorsFromSession::class,
    ])
    ->middleware('throttle:60,1,csp-report')
    ->name('csp.report');

Route::get('/', function () {
    return view('welcome');
});

// Cookie Policy — Jetstream's termsAndPrivacyPolicy feature covers terms.show/policy.show
// natively. There's no Jetstream equivalent for a Cookie Policy, so this one is wired by hand,
// following the exact same Markdown-source convention.
Route::get('/cookies', function () {
    return view('cookies', [
        'cookies' => Str::markdown(file_get_contents(Jetstream::localizedMarkdownPath('cookies.md'))),
    ]);
})->name('cookies');

Route::middleware([
    RefuseBearerTokens::class,
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    // R-50: the studio is for companies that hold Dot.Design. Everything outside this group is never checked.
    EnsureCompanyEntitled::class,
])->group(function () {
    Route::get('/dashboard', function (Request $request) {
        // DesignProject and DesignAsset apply their workspace scope (app/Models/Concerns/HasWorkspaceScope.php), so every
        // query HomeSummary runs is already limited to what the signed-in person can see. R-51: one bounded read per list
        // (twelve ledger rows, five waiting rows), grouped counts instead of loading every design.
        $user = $request->user();

        return view('dashboard', ['home' => HomeSummary::build($user, $user->currentTeam?->id, $request->query('design'))]);
    })->name('dashboard');

    // Canvas / AI-creation tool domain -- previously had no per-ID routes at
    // all (see wiki.md §"0.3.2"'s note on this). Route-namespaced separately
    // from design-system/* below, matching the two-domains split documented
    // throughout wiki.md §1.
    //
    // "create" must be registered before the "{project}" resource-style
    // routes, otherwise it's swallowed by {project}'s implicit route-model
    // binding.
    Route::prefix('design')->name('design.')->group(function () {
        // R-52: the header search (JSON for the dropdown, the full results page for a browser). Scoped like every list.
        Route::get('search', SearchController::class)->middleware('throttle:60,1')->name('search');

        Route::get('projects', [DesignProjectController::class, 'index'])->name('projects.index');
        Route::get('projects/create', [DesignProjectController::class, 'create'])->name('projects.create');
        Route::post('projects', [DesignProjectController::class, 'store'])->name('projects.store');
        Route::delete('projects/{project}', [DesignProjectController::class, 'destroy'])->name('projects.destroy');

        // EA-4 F-02: the v1 canvas, server-export and mock-AI endpoints. No view or script uses them since R-45 (the
        // studio saves through PageStore and exports in the browser), so production does not register them; the tests
        // keep exercising the code until EA-6 removes the v1 layer.
        if (config('design.legacy_v1_api')) {
            Route::post('projects/{project}/canvases', [DesignCanvasController::class, 'store'])->name('projects.canvases.store');
            Route::put('projects/{project}/canvases/{canvas}', [DesignCanvasController::class, 'update'])->name('projects.canvases.update');
            Route::get('projects/{project}/canvases/{canvas}/export.svg', [DesignCanvasExportController::class, 'svg'])->name('projects.canvases.export.svg');
            Route::get('projects/{project}/canvases/{canvas}/export.png', [DesignCanvasExportController::class, 'png'])->name('projects.canvases.export.png');

            Route::post('projects/{project}/ai-generations', [AiGenerationController::class, 'store'])->name('projects.ai-generations.store');
        }

        Route::post('assets', [DesignAssetController::class, 'store'])
            ->middleware('throttle:design-uploads')
            ->name('assets.store');
        Route::get('assets/{asset}/file', [DesignAssetController::class, 'file'])->name('assets.file');
        Route::delete('assets/{asset}', [DesignAssetController::class, 'destroy'])->name('assets.destroy');
    });

    // R-45 studio routes (docs/R45_ARCHITECTURE.md section 6): one file per owner so parallel work does not collide.
    foreach (['backend', 'business', 'collab', 'ai', 'output', 'integrations', 'editorui', 'privacy', 'ppages', 'notifications'] as $studioRoutes) {
        require __DIR__.'/studio/'.$studioRoutes.'.php';
    }

    // Design-token / component-library domain (MVP scaffold).
    // Deliberately global/shared -- not scoped to the current user or team.
    // See database/migrations/2026_08_01_000001_create_design_system_tables.php
    // for the tenancy rationale.
    //
    // Because the catalog is shared by every user (and by the platforms that
    // consume it), reads are open to any authenticated user but every write
    // requires a platform operator (users.is_platform_operator).
    Route::prefix('design-system')->name('design-system.')->group(function () {
        Route::resource('token-sets', TokenSetController::class)
            ->parameters(['token-sets' => 'tokenSet'])
            ->only(['index', 'show']);

        Route::resource('components', ComponentController::class)
            ->only(['index', 'show']);

        Route::middleware('operator')->group(function () {
            Route::resource('token-sets', TokenSetController::class)
                ->parameters(['token-sets' => 'tokenSet'])
                ->only(['store', 'update', 'destroy']);

            Route::post('token-sets/{tokenSet}/tokens', [DesignTokenController::class, 'store'])
                ->name('token-sets.tokens.store');
            Route::put('token-sets/{tokenSet}/tokens/{token}', [DesignTokenController::class, 'update'])
                ->name('token-sets.tokens.update');
            Route::delete('token-sets/{tokenSet}/tokens/{token}', [DesignTokenController::class, 'destroy'])
                ->name('token-sets.tokens.destroy');

            Route::post('token-sets/{tokenSet}/consumers', [TokenConsumptionRecordController::class, 'store'])
                ->name('token-sets.consumers.store');
            Route::put('token-sets/{tokenSet}/consumers/{record}', [TokenConsumptionRecordController::class, 'update'])
                ->name('token-sets.consumers.update');
            Route::delete('token-sets/{tokenSet}/consumers/{record}', [TokenConsumptionRecordController::class, 'destroy'])
                ->name('token-sets.consumers.destroy');

            Route::resource('components', ComponentController::class)
                ->only(['store', 'update', 'destroy']);
        });
    });
});

// R-45 public studio routes (share-link viewer, public previews): no auth group, own throttling inside the file.
require __DIR__.'/studio/public.php';

// Public sign-up is closed (accounts are created by InfoDot at first sign-in). Keep the named route so any link or
// invitation email that points at it lands on the login page instead of failing.
if (! Features::enabled(Features::registration())) {
    Route::redirect('/register', '/login')->name('register');
}
