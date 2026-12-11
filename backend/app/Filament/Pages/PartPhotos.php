<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\Manufacturer;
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

    /** 品番ごとの情報（任意）。品番からメーカーは決められないので手で入れる */
    public string $maker = '';

    public string $partName = '';

    public string $note = '';

    /** 「あとから直す」対象の品番（正規化キー）。空なら編集していない */
    public string $editCode = '';

    public string $editMaker = '';

    public string $editPartName = '';

    public string $editNote = '';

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

        $meta = ['maker' => $this->maker, 'part_name' => $this->partName, 'note' => $this->note];

        $results = [];
        $saved = 0;

        foreach ($this->uploads as $upload) {
            $name = (string) $upload->getClientOriginalName();
            $result = $store->store($upload->getRealPath(), $name, $meta);

            // ★ 写真が1枚でもあれば品番ページは出る（pageUrls＝適合車種があるか では見ない）。
            //   開けるかどうかは page() で確かめる（結果はキャッシュされる）
            $url = $result['ok'] && $page->page((string) $result['code']) !== null
                ? route('parts.number', ['code' => $result['code']])
                : null;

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

    /**
     * 品番の情報（メーカー・部品名・説明）を直す画面を開く。
     *
     * ★ 品番ごとの情報なので、その品番の写真すべてに同じ値を入れる。
     *   画面側は「値が入っている最初の写真」を読むので、どれに入っていても同じだが、
     *   あとで1枚消しても残るように全部に入れる。
     */
    public function edit(string $normalizedCode): void
    {
        $this->editCode = $normalizedCode;

        $photos = PartPhoto::query()->forCode($normalizedCode)->get(['maker', 'part_name', 'note']);

        $this->editMaker = (string) ($photos->pluck('maker')->filter()->first() ?? '');
        $this->editPartName = (string) ($photos->pluck('part_name')->filter()->first() ?? '');
        $this->editNote = (string) ($photos->pluck('note')->filter()->first() ?? '');
    }

    public function cancelEdit(): void
    {
        $this->editCode = '';
        $this->editMaker = '';
        $this->editPartName = '';
        $this->editNote = '';
    }

    /** 品番の情報を保存する（その品番の写真すべてに入れる）。 */
    public function saveInfo(): void
    {
        if ($this->editCode === '') {
            return;
        }

        $count = app(PartPhotoStore::class)->updateInfo($this->editCode, [
            'maker' => $this->editMaker,
            'part_name' => $this->editPartName,
            'note' => $this->editNote,
        ]);

        $code = PartPhoto::where('code_normalized', $this->editCode)->value('code') ?? $this->editCode;

        $this->cancelEdit();
        $this->load();

        Notification::make()
            ->title($code.' の情報を直しました（写真'.$count.'枚）')
            ->body('品番ページの見出しは最長30分で入れ替わります（キャッシュ）。')
            ->success()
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

    /**
     * メーカーの入力補助（既にDBにあるメーカー名）。
     *
     * @return array<int, string>
     */
    public function getMakerOptionsProperty(): array
    {
        return Manufacturer::query()->orderBy('id')->pluck('name')->filter()->values()->all();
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
                'code_normalized' => $photo->code_normalized,
                'thumb' => $photo->thumbUrl(),
                'url' => $photo->url(),
                'size' => $photo->width !== null ? $photo->width.'×'.$photo->height : '-',
                'kb' => $photo->bytes !== null ? number_format((int) round($photo->bytes / 1024)).' KB' : '-',
                'sort' => $photo->sort,
                'maker' => $photo->maker,
                'part_name' => $photo->part_name,
                'original_name' => $photo->original_name,
                'uploaded_at' => $photo->created_at?->format('Y/m/d H:i'),
            ])
            ->all();
    }
}
