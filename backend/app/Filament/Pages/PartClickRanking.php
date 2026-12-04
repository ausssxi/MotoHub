<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Services\Admin\PartClickReportService;
use Filament\Pages\Page;

/**
 * 部品クリックのランキング（直近7日・30日）。
 *
 * 「適合なし」の行が、確認待ちリストで先に確認すると効く場所。
 */
final class PartClickRanking extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-cursor-arrow-rays';

    protected static ?string $navigationGroup = 'パーツ';

    protected static ?string $navigationLabel = '部品クリック';

    protected static ?string $title = '部品クリック（車種×部品）';

    protected static ?int $navigationSort = 2;

    protected static string $view = 'filament.pages.part-click-ranking';

    /** @var array<int, array<string, mixed>> */
    public array $week = [];

    /** @var array<int, array<string, mixed>> */
    public array $month = [];

    public function mount(): void
    {
        $service = app(PartClickReportService::class);
        $this->week = $service->ranking(7);
        $this->month = $service->ranking(30);
    }
}
