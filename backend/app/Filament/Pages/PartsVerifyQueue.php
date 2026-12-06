<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\BikeModel;
use App\Services\Admin\VerifyQueueService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * 確認待ちリスト（タイヤ）。
 *
 * スペック表記はあるが、まだ確認していない車種を「確認すると効く順」に並べる。
 * 内田がスペック表を見て、出典を2つ入れて「確認OK」を押すと model_fitments の
 * 確認済み行ができ、パーツマップの表示が「適合（MotoHub確認済み）」に変わる。
 *
 * ★ 推測で適合を作らない。ここで押したものだけが適合になる。
 * ★ スクレイプ元（bike_models.tire_size_*）は書き換えない。
 *   直したサイズは適合行にだけ入れる。
 */
final class PartsVerifyQueue extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-check-badge';

    protected static ?string $navigationGroup = 'パーツ';

    protected static ?string $navigationLabel = '確認待ちリスト';

    protected static ?string $title = '確認待ちリスト（タイヤ）';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.parts-verify-queue';

    /** 1画面に出す件数 */
    private const PER_PAGE = 20;

    public string $partType = 'tire';

    /** 車種名・型式での絞り込み */
    public string $search = '';

    /** メーカー公式の諸元ページを出せる車種だけに絞る */
    public bool $onlyMakerSpec = false;

    /** いま確認している車種（null なら確認画面は閉じている） */
    public ?int $confirmingId = null;

    /** 確認フォーム */
    public bool $useFront = true;

    public bool $useRear = true;

    public string $sizeFront = '';

    public string $sizeRear = '';

    public string $source1Name = '';

    public string $source1Url = '';

    public string $source2Name = '';

    public string $source2Url = '';

    /** 「対象外」の理由 */
    public ?int $excludingId = null;

    public string $excludeReason = '';

    /** @var array<string, mixed> */
    public array $queue = [];

    public function mount(): void
    {
        $this->loadQueue();
    }

    public function loadQueue(): void
    {
        $this->queue = app(VerifyQueueService::class)
            ->build($this->partType, self::PER_PAGE, $this->search, $this->onlyMakerSpec);
    }

    /** 検索語が変わったら引き直す（開いていた確認画面は閉じる）。 */
    public function updatedSearch(): void
    {
        $this->confirmingId = null;
        $this->excludingId = null;
        $this->loadQueue();
    }

    /** 「ホンダ公式ページあり」の切り替え。 */
    public function updatedOnlyMakerSpec(): void
    {
        $this->updatedSearch();
    }

    /** しぼり込みを全部外す（検索語とチェックの両方）。 */
    public function clearSearch(): void
    {
        $this->search = '';
        $this->onlyMakerSpec = false;
        $this->updatedSearch();
    }

    /**
     * 確認画面を開く（スペック表記のサイズを初期値に入れる）。
     *
     * ★ 出典は必ず空にする。前の車種の出典が残ったまま次の車種を保存すると、
     *   その車種を見ていない出典が「確認済み」として残ってしまう。
     */
    public function startConfirm(int $modelId): void
    {
        $row = $this->row($modelId);
        if ($row === null) {
            return;
        }

        $this->resetForm();

        $this->confirmingId = $modelId;
        $this->excludingId = null;

        $front = $row['targets']['front'] ?? null;
        $rear = $row['targets']['rear'] ?? null;

        $this->useFront = (bool) ($front['needed'] ?? false);
        $this->useRear = (bool) ($rear['needed'] ?? false);
        $this->sizeFront = (string) ($front['normalized'] ?? '');
        $this->sizeRear = (string) ($rear['normalized'] ?? '');
    }

    /** 確認フォームを初期値に戻す（車種をまたいで値を持ち越さない）。 */
    private function resetForm(): void
    {
        $this->useFront = true;
        $this->useRear = true;
        $this->sizeFront = '';
        $this->sizeRear = '';
        $this->source1Name = '';
        $this->source1Url = '';
        $this->source2Name = '';
        $this->source2Url = '';
    }

    public function cancelConfirm(): void
    {
        $this->confirmingId = null;
        $this->excludingId = null;
        $this->resetForm();
    }

    /** 確認OK。出典2つと確認日を残して適合行を作る。 */
    public function confirm(): void
    {
        $model = BikeModel::find($this->confirmingId);
        if ($model === null) {
            return;
        }

        $sizes = [];
        if ($this->useFront && trim($this->sizeFront) !== '') {
            $sizes['front'] = trim($this->sizeFront);
        }
        if ($this->useRear && trim($this->sizeRear) !== '') {
            $sizes['rear'] = trim($this->sizeRear);
        }

        try {
            $created = app(VerifyQueueService::class)->confirm($model, $this->partType, $sizes, [
                ['name' => $this->source1Name, 'url' => $this->source1Url],
                ['name' => $this->source2Name, 'url' => $this->source2Url],
            ]);
        } catch (\InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($created.'件を「適合」にしました')->success()->send();

        // ★ 出典は持ち越さない（次の車種は空の欄から入れ直す）
        $this->confirmingId = null;
        $this->resetForm();
        $this->loadQueue();
        $this->openNext();
    }

    /** 「あとで」。7日間リストの下に回す。 */
    public function snooze(int $modelId): void
    {
        $model = BikeModel::find($modelId);
        if ($model === null) {
            return;
        }

        app(VerifyQueueService::class)->snooze($model, $this->partType);
        Notification::make()->title('7日後にまた出します')->success()->send();

        $this->confirmingId = null;
        $this->loadQueue();
    }

    public function startExclude(int $modelId): void
    {
        $this->excludingId = $modelId;
        $this->confirmingId = null;
        $this->excludeReason = '';
    }

    /** 「対象外」。理由を残してリストから外す。 */
    public function exclude(): void
    {
        $model = BikeModel::find($this->excludingId);
        if ($model === null) {
            return;
        }

        if (trim($this->excludeReason) === '') {
            Notification::make()->title('理由を書いてください')->danger()->send();

            return;
        }

        app(VerifyQueueService::class)->exclude($model, $this->partType, $this->excludeReason);
        Notification::make()->title('対象外にしました')->success()->send();

        $this->excludingId = null;
        $this->excludeReason = '';
        $this->loadQueue();
    }

    /** 先頭の車種の確認画面を開く（キーボードの Enter／確認後の自動送り用）。 */
    public function openNext(): void
    {
        $first = $this->queue['rows'][0] ?? null;
        if ($first !== null) {
            $this->startConfirm((int) $first['id']);
        }
    }

    /** いま確認している車種を飛ばして次へ（キーボードの →）。 */
    public function skip(): void
    {
        $rows = $this->queue['rows'] ?? [];
        $index = 0;
        foreach ($rows as $i => $row) {
            if ((int) $row['id'] === $this->confirmingId) {
                $index = $i + 1;
                break;
            }
        }

        $next = $rows[$index] ?? null;
        if ($next !== null) {
            $this->startConfirm((int) $next['id']);
        }
    }

    /** @return array<string, mixed>|null */
    public function row(int $modelId): ?array
    {
        foreach ($this->queue['rows'] ?? [] as $row) {
            if ((int) $row['id'] === $modelId) {
                return $row;
            }
        }

        return null;
    }
}
