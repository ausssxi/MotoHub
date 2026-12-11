<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\PartPhoto;
use App\Services\Parts\PartNumberPageService;
use App\Services\Parts\PartPhotoStore;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * 品番の写真をまとめてアップロードする画面。
 *
 * ★ 紐付けはファイル名。「59100-35820.jpg」「59100-35820_2.jpg」のように品番で名前を付ける。
 *   読めなかったファイルは保存せず、理由つきで一覧に出す（取り違いを作らない）。
 * ★ 画像は WebP に変換して長辺をそろえる（PartPhotoStore）。元ファイルは保存しない。
 * ★ ここに入れるのは「自分で撮った写真」だけ。モール（楽天・Yahoo!・eBay）の画像は
 *   商品カードの中で参照するだけなので、ここには入れない。
 */
final class PartPhotos extends Page
{
    use WithFileUploads;

    protected static ?string $navigationIcon = 'heroicon-o-camera';

    protected static ?string $navigationGroup = 'パーツ';

    protected static ?string $navigationLabel = '品番の写真';

    protected static ?string $title = '品番の写真（まとめてアップロード）';

    protected static ?int $navigationSort = 4;

    protected static string $view = 'filament.pages.part-photos';

    private const PER_PAGE = 60;

    /** @var array<int, TemporaryUploadedFile> */
    public array $uploads = [];

    /** 品番での絞り込み */
    public string $search = '';

    /** 直前のアップロード結果（ファイル名 => 結果） */
    /** @var array<int, array<string, mixed>> */
    public array $results = [];

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    public int $total = 0;

    public function mount(): void
    {
        $this->load();
    }

    public function updatedSearch(): void
    {
        $this->load();
    }

    /** アップロードされたファイルを保存する。 */
    public function save(): void
    {
        if ($this->uploads === []) {
            Notification::make()->title('ファイルが選ばれていません')->warning()->send();

            return;
        }

        $store = app(PartPhotoStore::class);
        $page = app(PartNumberPageService::class);

        $results = [];
        $saved = 0;

        foreach ($this->uploads as $upload) {
            $name = (string) $upload->getClientOriginalName();
            $result = $store->store($upload->getRealPath(), $name);

            // 品番ページが開けるかも併せて出す（開けない品番は、まだ中身が無いだけ）
            $url = $result['code'] !== null ? ($page->pageUrls([$result['code']])[$result['code']] ?? null) : null;

            $results[] = [
                'name' => $name,
                'ok' => $result['ok'],
                'code' => $result['code'],
                'reason' => $result['reason'],
                'page_url' => $url,
            ];

            if ($result['ok']) {
                $saved++;
            }
        }

        $this->uploads = [];
        $this->results = $results;
        $this->load();

        Notification::make()
            ->title($saved.'枚を保存しました'.($saved === count($results) ? '' : '（'.(count($results) - $saved).'枚は保存していません）'))
            ->{$saved > 0 ? 'success' : 'warning'}()
            ->send();
    }

    /** 1枚消す（ファイルも消す）。 */
    public function remove(int $id): void
    {
        $photo = PartPhoto::find($id);
        if ($photo === null) {
            return;
        }

        app(PartPhotoStore::class)->delete($photo);
        $this->load();

        Notification::make()->title('写真を消しました')->success()->send();
    }

    private function load(): void
    {
        $search = trim($this->search);

        $query = PartPhoto::query()
            ->when($search !== '', fn ($q) => $q->where('code', 'like', '%'.$search.'%')
                ->orWhere('code_normalized', 'like', '%'.preg_replace('/[^0-9A-Za-z]/', '', $search).'%'))
            ->orderByDesc('id');

        $this->total = PartPhoto::count();

        $this->rows = $query->limit(self::PER_PAGE)->get()
            ->map(fn (PartPhoto $photo): array => [
                'id' => $photo->id,
                'code' => $photo->code,
                'thumb' => $photo->thumbUrl(),
                'url' => $photo->url(),
                'size' => $photo->width !== null ? $photo->width.'×'.$photo->height : '-',
                'kb' => $photo->bytes !== null ? number_format((int) round($photo->bytes / 1024)).' KB' : '-',
                'sort' => $photo->sort,
                'original_name' => $photo->original_name,
                'uploaded_at' => $photo->created_at?->format('Y/m/d H:i'),
            ])
            ->all();
    }
}
