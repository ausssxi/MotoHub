<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\EbayPart;
use App\Models\EbaySyncRun;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * eBay品番の一覧（車種・品番・出品数・最終確認）と、誤った品番を隠すスイッチ。
 *
 * ★ ここに出るのは自動で集めた品番。適合データ（model_parts / model_fitments）とは別物。
 * ★ 「隠す」は消すのとは別。次の収集でまた出てこないよう、行は残して表示だけ止める。
 */
final class EbayParts extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-globe-alt';

    protected static ?string $navigationGroup = 'パーツ';

    protected static ?string $navigationLabel = 'eBay品番';

    protected static ?string $title = 'eBay品番（自動収集）';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.ebay-parts';

    private const PER_PAGE = 50;

    /** 車種名・品番での絞り込み */
    public string $search = '';

    /** 隠した品番も出すか */
    public bool $showHidden = false;

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    /** @var array<string, mixed> */
    public array $summary = [];

    /** @var array<int, array<string, mixed>> */
    public array $runs = [];

    public function mount(): void
    {
        $this->load();
    }

    public function updatedSearch(): void
    {
        $this->load();
    }

    public function updatedShowHidden(): void
    {
        $this->load();
    }

    /** 誤った品番を隠す／戻す。 */
    public function toggleHidden(int $id): void
    {
        $part = EbayPart::find($id);
        if ($part === null) {
            return;
        }

        $part->is_hidden = ! $part->is_hidden;
        $part->save();

        Notification::make()
            ->title($part->is_hidden ? '非表示にしました' : '表示に戻しました')
            ->success()
            ->send();

        $this->load();
    }

    public function load(): void
    {
        $search = trim($this->search);
        $fresh = EbayPart::freshSince();

        $parts = EbayPart::query()
            ->with(['bikeModel.manufacturer'])
            ->withCount([
                'sources as fresh_sources_count' => fn ($q) => $q->where('is_live', true)->where('checked_at', '>=', $fresh),
            ])
            ->when(! $this->showHidden, fn ($q) => $q->where('is_hidden', false))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function ($sub) use ($like) {
                    $sub->where('mpn_raw', 'like', $like)
                        ->orWhere('mpn', 'like', $like)
                        ->orWhere('brand', 'like', $like)
                        ->orWhereHas('bikeModel', fn ($m) => $m->where('display_name', 'like', $like)->orWhere('name', 'like', $like));
                });
            })
            ->orderByDesc('live_count')
            ->orderByDesc('last_seen_at')
            ->limit(self::PER_PAGE)
            ->get();

        $this->rows = $parts->map(fn (EbayPart $part) => [
            'id' => $part->id,
            'model' => trim(($part->bikeModel?->manufacturer?->name ?? '').' '
                .($part->bikeModel?->display_name ?: $part->bikeModel?->name ?? '（削除された車種）')),
            'url' => $part->bikeModel && $part->bikeModel->slug && $part->bikeModel->manufacturer?->slug
                ? route('bikes.model_parts', [$part->bikeModel->manufacturer->slug, $part->bikeModel->slug])
                : null,
            'mpn' => $part->mpn_raw,
            'brand' => $part->brand,
            'category' => $part->category,
            'category_label' => match ($part->category) {
                'genuine' => '純正',
                'genuine_format' => '純正品番（ブランド不明）',
                default => '社外',
            },
            'live_count' => $part->live_count,
            'fresh_count' => (int) $part->fresh_sources_count,
            'last_seen_at' => $part->last_seen_at?->format('Y/m/d H:i'),
            'is_hidden' => $part->is_hidden,
        ])->all();

        $this->summary = [
            'parts' => EbayPart::count(),
            'displayable' => EbayPart::displayable()->count(),
            'hidden' => EbayPart::where('is_hidden', true)->count(),
            'models' => EbayPart::distinct()->count('bike_model_id'),
        ];

        $this->runs = EbaySyncRun::query()
            ->orderByDesc('started_at')
            ->limit(6)
            ->get()
            ->map(fn (EbaySyncRun $run) => [
                'kind' => $run->kind,
                'dry_run' => $run->dry_run,
                'models' => $run->models,
                'new_parts' => $run->new_parts,
                'removed_parts' => $run->removed_parts,
                'ended_sources' => $run->ended_sources,
                'api_calls' => $run->api_calls,
                'note' => $run->note,
                'started_at' => $run->started_at?->format('Y/m/d H:i'),
            ])->all();
    }
}
