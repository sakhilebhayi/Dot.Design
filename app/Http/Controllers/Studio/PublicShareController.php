<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\DesignAsset;
use App\Models\DesignCanvas;
use App\Services\CanvasSvgExporter;
use App\Services\Design\ProjectAssets;
use App\Services\Design\ShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Share-link viewing. No account, no session, no cookie. Every failure (a malformed token, one that never existed, a
 * revoked or expired link) gets the same 404 page, so nobody can probe which links exist. Visits are counted without
 * recording who made them.
 */
class PublicShareController extends Controller
{
    public function __construct(
        private readonly ShareService $shares,
        private readonly CanvasSvgExporter $svg,
    ) {}

    public function show(Request $request, string $token): Response
    {
        if ($this->probing($request)) {
            return $this->tooMany();
        }

        $share = $this->shares->findActive($token);

        if ($share === null) {
            return $this->unavailable($request);
        }

        $this->shares->recordView($share);
        $document = $this->shares->publicDocument($share, $token);
        $urls = collect($document['assets'])->map(fn ($asset) => $asset['url'])->all();

        $pages = DesignCanvas::where('design_project_id', $share->design_project_id)->orderBy('page_number')->get()
            ->map(fn (DesignCanvas $page) => [
                'number' => (int) $page->page_number,
                'name' => $page->name,
                'svg' => $this->pageSvg($page, $urls),
            ])->all();

        return response()->view('design.share', [
            'icons' => $this->iconsUsed($document),
            'document' => $document,
            'pages' => $pages,
            'token' => $token,
            'canComment' => $share->permission === 'comment',
            'canDownload' => (bool) $share->download_allowed,
        ]);
    }

    /**
     * EA-8 (review R3-01): the library icons the shared design uses, so the viewer draws them (and its downloads) as the
     * editor does; without them every icon outside the built-in dozen fell back to a star. Only the used ones are sent.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private function iconsUsed(array $document): array
    {
        $names = [];
        $walk = function (array $elements) use (&$walk, &$names): void {
            foreach ($elements as $e) {
                if (is_array($e) && ($e['type'] ?? null) === 'icon' && is_string($e['icon'] ?? null)) {
                    $names[$e['icon']] = true;
                }
                if (is_array($e) && is_array($e['children'] ?? null)) {
                    $walk($e['children']);
                }
            }
        };

        foreach ((array) ($document['pages'] ?? []) as $page) {
            $walk((array) ($page['elements'] ?? []));
        }

        if ($names === []) {
            return [];
        }

        $file = resource_path('design/icons.json');
        $all = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($all) ? array_intersect_key($all, $names) : [];
    }

    /**
     * EA-4 P-02: a page's SVG is rendered once per revision and cached; only the short-lived signed picture URLs, which
     * change on every visit, are put in afterwards. The placeholder carries a key derived from APP_KEY, so text someone
     * typed into a design can never be turned into a URL.
     *
     * @param  array<int, string>  $urls
     */
    private function pageSvg(DesignCanvas $page, array $urls): string
    {
        $mark = '@@dd'.substr(hash_hmac('sha256', 'share-svg', (string) config('app.key')), 0, 16).':';
        $key = 'share-svg:v1:'.$page->id.':'.(int) $page->revision.':'.($page->updated_at?->getTimestamp() ?? 0).':'.sha1(implode(',', array_keys($urls)));

        $svg = Cache::remember($key, now()->addDay(), fn () => $this->svg->export(
            $page,
            fn ($assetId) => isset($urls[(int) $assetId]) ? $mark.(int) $assetId.'@@' : null,
        ));

        return (string) preg_replace_callback('/'.preg_quote($mark, '/').'(\d+)@@/', fn ($m) => htmlspecialchars($urls[(int) $m[1]] ?? '', ENT_QUOTES | ENT_XML1, 'UTF-8'), (string) $svg);
    }

    /** A short-lived signed URL for one picture of the shared project. The link must still be live. */
    public function asset(Request $request, string $token, int $asset, ProjectAssets $assets): Response
    {
        if ($this->probing($request)) {
            return $this->tooMany();
        }

        $share = $this->shares->findActive($token);

        if ($share === null) {
            return $this->unavailable($request);
        }

        $row = in_array($asset, $assets->referencedIds($share->project), true)
            ? DesignAsset::withoutGlobalScopes()->find($asset)
            : null;

        if ($row === null || ! $row->isStoredUpload() || ! in_array($row->mime_type, DesignAsset::SERVABLE_MIME_TYPES, true)
            || ! Storage::disk($row->disk)->exists($row->file_path)) {
            return $this->unavailable($request);
        }

        $response = Storage::disk($row->disk)->response($row->file_path, null, [
            'Content-Type' => $row->mime_type,
            'Content-Disposition' => 'inline',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);

        return $response;
    }

    public function comment(Request $request, string $token): JsonResponse
    {
        if ($this->probing($request)) {
            return response()->json(['message' => 'Too many attempts. Wait a few minutes and try again.'], 429);
        }

        $share = $this->shares->findActive($token);

        if ($share === null || $share->permission !== 'comment') {
            $this->recordMiss($request);

            return response()->json(['message' => 'This link is not available.'], 404);
        }

        // A ceiling on one link however many addresses a spammer comes from: the per-visitor throttle alone does not stop a botnet.
        $perLink = (int) config('design.studio.public_comments_per_link_per_day', 200);

        if (RateLimiter::tooManyAttempts('share-comments:'.$share->id, $perLink)) {
            return response()->json(['message' => 'This link has received a lot of comments today. Try again tomorrow, or contact the person who shared it.'], 429);
        }

        // A field real visitors never see. A bot that fills it gets the same answer as a person and nothing is stored.
        if (filled($request->input('website'))) {
            return response()->json(['status' => 'created'], 201);
        }

        $data = $request->validate([
            'guest_name' => ['required', 'string', 'min:1', 'max:60'],
            'body' => ['required', 'string', 'max:'.(int) config('design.studio.comments.max_length', 2000)],
            'page_id' => ['nullable', 'integer'],
            'element_id' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'x' => ['nullable', 'numeric', 'between:-40000,40000', 'required_with:y'],
            'y' => ['nullable', 'numeric', 'between:-40000,40000', 'required_with:x'],
        ]);

        $clean = fn (string $s): string => trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace(["\r\n", "\r"], "\n", $s)));
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $data['guest_name']));
        $body = $clean($data['body']);

        if ($name === '' || $body === '') {
            return response()->json(['message' => 'Your name and a comment are both needed.', 'errors' => ['body' => ['Write a comment.']]], 422);
        }

        if (isset($data['page_id']) && ! DesignCanvas::where('design_project_id', $share->design_project_id)->whereKey($data['page_id'])->exists()) {
            return response()->json(['message' => 'That page is not part of this design.', 'errors' => ['page_id' => ['Unknown page.']]], 422);
        }

        $comment = $this->shares->addGuestComment($share, ['guest_name' => $name, 'body' => $body] + $data);
        RateLimiter::hit('share-comments:'.$share->id, 86400);

        return response()->json(['status' => 'created', 'comment' => [
            'id' => $comment->id, 'guest_name' => $comment->guest_name, 'body' => $comment->body, 'created_at' => $comment->created_at?->toIso8601String(),
        ]], 201);
    }

    /**
     * Link probing control: a visitor who keeps asking for links that do not work is stopped, however the tokens vary
     * (the ordinary throttle is keyed by link, so a different guess each time would never meet it). Real viewers never
     * fail, so they never count. Only a hash of the address is used as the key and it lives for ten minutes.
     */
    private function probing(Request $request): bool
    {
        return RateLimiter::tooManyAttempts($this->probeKey($request), (int) config('design.studio.public_misses_per_ten_minutes', 30));
    }

    private function recordMiss(Request $request): void
    {
        RateLimiter::hit($this->probeKey($request), 600);
    }

    private function probeKey(Request $request): string
    {
        return 'share-probe:'.hash('sha256', (string) $request->ip());
    }

    private function tooMany(): Response
    {
        return response()->view('design.share-unavailable', ['message' => 'Too many attempts. Wait a few minutes and try again.'], 429);
    }

    private function unavailable(?Request $request = null): Response
    {
        if ($request !== null) {
            $this->recordMiss($request);
        }

        return response()->view('design.share-unavailable', ['message' => 'This link is not available. It may have expired, or the person who shared it turned it off.'], 404);
    }
}
