<?php

declare(strict_types=1);

namespace Database\Templates\Support;

/** Assembles one template record: metadata, pages, auto-derived slots. */
final class Template
{
    /** @var array<int,array<string,mixed>> */
    private array $pages = [];

    private ?Palette $pal = null;

    private ?TypePair $type = null;

    public readonly float $w;

    public readonly float $h;

    /** @param array<string,mixed> $meta */
    private function __construct(private array $meta, private ?float $margin)
    {
        [$w, $h] = Formats::size($meta['format_key']);
        $this->w = $w;
        $this->h = $h;
    }

    /**
     * @param  array{standard?:array<string,mixed>,slot_labels?:array<string,string>,slot_help?:array<string,string>,slug:string,name:string,description:string,category:string,kind:string,industries:array,purposes:array,styles:array,platforms:array,format_key:string,popularity?:int,margin?:float}  $meta
     */
    public static function start(array $meta): self
    {
        $margin = $meta['margin'] ?? null;
        $labels = $meta['slot_labels'] ?? [];
        $help = $meta['slot_help'] ?? [];
        unset($meta['margin'], $meta['slot_labels'], $meta['slot_help']);
        $meta['__labels'] = $labels;
        $meta['__help'] = $help;
        $meta += ['objectives' => ['awareness'], 'status' => 'published'];
        $meta['standard'] = self::standard($meta['status'], $meta['standard'] ?? []);
        Vocab::check($meta);

        return new self($meta, $margin);
    }

    /**
     * The template standard (connected template library T1), the same shape as Dot.Sheet's and Dot.Forms'. A definition
     * names only what differs: the processes it serves, a jurisdiction, a notice. Every curated design shows example words
     * and pictures that the business replaces, so sample_data is true.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function standard(string $status, array $overrides): array
    {
        return array_merge([
            'version' => '1.0',
            'status' => $status,
            'owner' => 'InfoDot library',
            'reviewed_on' => '2026-12-13',
            'review_due_on' => '2027-12-13',
            'jurisdiction' => 'any',
            'qa_status' => 'tested',
            'processes' => [],
            'stages' => [],
            'notice' => null,
            'sample_data' => true,
        ], $overrides);
    }

    public function palette(Palette $p): self
    {
        $this->pal = $p;

        return $this;
    }

    public function type(TypePair $t): self
    {
        $this->type = $t;

        return $this;
    }

    /** A new page on the template canvas (or a custom size). */
    public function page(?float $w = null, ?float $h = null, ?float $margin = null): Page
    {
        $idx = count($this->pages) + 1;
        $page = Page::make($w ?? $this->w, $h ?? $this->h, $this->pal, $this->type, $margin ?? $this->margin, 'p'.$idx.'e');
        $this->pages[] = ['page' => $page, 'name' => null];

        return $page;
    }

    public function name(Page $page, string $name): void
    {
        foreach ($this->pages as &$p) {
            if ($p['page'] === $page) {
                $p['name'] = $name;
            }
        }
    }

    public function done(): array
    {
        $pages = [];
        foreach ($this->pages as $i => $p) {
            $pages[] = $p['page']->toArray($p['name'] ?? 'Page '.($i + 1));
        }
        $slots = [];
        $walk = function (array $els) use (&$walk, &$slots): void {
            foreach ($els as $e) {
                if (isset($e['bind']) && ! isset($slots[$e['bind']])) {
                    $key = $e['bind'];
                    $isImage = in_array($key, Sample::IMAGE_SLOTS, true);
                    $slots[$key] = [
                        'key' => $key, 'label' => $this->meta['__labels'][$key] ?? Sample::SLOT_LABELS[$key] ?? $key, 'type' => $isImage ? 'image' : 'text',
                        'help' => $this->meta['__help'][$key] ?? Sample::SLOT_HELP[$key] ?? '',
                    ] + ($isImage ? [] : ['default' => $e['text'] ?? '']);
                }
                if (isset($e['children'])) {
                    $walk($e['children']);
                }
            }
        };
        foreach ($pages as $p) {
            $walk($p['elements']);
        }

        $meta = $this->meta;
        unset($meta['__labels'], $meta['__help']);

        return $meta + [
            'width' => $this->w, 'height' => $this->h, 'pages' => $pages, 'slots' => array_values($slots),
        ] + ['popularity' => 50];
    }
}
