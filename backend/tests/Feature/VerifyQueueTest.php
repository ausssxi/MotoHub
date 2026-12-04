<?php

declare(strict_types=1);

use App\Models\BikeModel;
use App\Models\Manufacturer;
use App\Models\ModelFitment;
use App\Models\PartClick;
use App\Models\VerifyQueueState;
use App\Services\Admin\VerifyQueueService;

// ------------------------------------------------------------------
// 確認待ちリスト（タイヤ）。
//
// ★ 「適合」になるのは、この画面で確認ボタンを押したものだけ。
// ★ 出典2つと確認日を必ず残す。スクレイプ元（bike_models）は書き換えない。
// ------------------------------------------------------------------

function queueModel(array $attrs = []): BikeModel
{
    static $seq = 0;
    $seq++;

    $mfr = Manufacturer::where('slug', 'yamaha')->first()
        ?? Manufacturer::forceCreate(['name' => 'ヤマハ', 'slug' => 'yamaha']);

    return BikeModel::forceCreate(array_merge([
        'manufacturer_id' => $mfr->id,
        'name' => 'sr400-'.$seq,
        'display_name' => 'SR400 '.$seq,
        'slug' => 'sr400-'.$seq,
        'displacement' => 399,
        'tire_size_front' => '90/100-18M/C 54S',
        'tire_size_rear' => '110/90-18M/C 61S',
    ], $attrs));
}

function sources(): array
{
    return [
        ['name' => 'ヤマハ公式 主要諸元', 'url' => 'https://example.com/spec'],
        ['name' => '取扱説明書 p.12', 'url' => null],
    ];
}

it('スペック表記があって未確認の車種がリストに出る', function () {
    $model = queueModel();

    $rows = app(VerifyQueueService::class)->candidates('tire');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['id'])->toBe($model->id)
        ->and($rows[0]['targets']['front']['normalized'])->toBe('90/100-18')
        ->and($rows[0]['targets']['front']['raw'])->toBe('90/100-18M/C 54S');
});

it('確認OKで適合行ができ、パーツマップが「適合」に変わる', function () {
    $model = queueModel();

    $created = app(VerifyQueueService::class)->confirm($model, 'tire', [
        'front' => '90/100-18',
        'rear' => '110/90-18',
    ], sources());

    expect($created)->toBe(2);

    $fitment = ModelFitment::where('bike_model_id', $model->id)->where('task', 'tire_front')->sole();
    expect($fitment->recommended_part_no)->toBe('90/100-18')
        ->and($fitment->verified_at->isToday())->toBeTrue()
        ->and($fitment->source_1_name)->toBe('ヤマハ公式 主要諸元')
        ->and($fitment->source_2_name)->toBe('取扱説明書 p.12');

    // パーツマップの表示が「適合」に変わる
    $this->get(route('bikes.model_parts', ['yamaha', $model->slug]))
        ->assertOk()
        ->assertSee('適合（MotoHub確認済み）')
        ->assertSee('90/100-18');

    // 確認が済んだ車種はリストから消える
    expect(app(VerifyQueueService::class)->candidates('tire'))->toHaveCount(0);
});

it('出典が2つ未満だと保存できない', function () {
    $model = queueModel();

    expect(fn () => app(VerifyQueueService::class)->confirm($model, 'tire', ['front' => '90/100-18'], [
        ['name' => 'ヤマハ公式', 'url' => null],
        ['name' => '', 'url' => ''],
    ]))->toThrow(InvalidArgumentException::class);

    expect(ModelFitment::count())->toBe(0);
});

it('部位を1つも選ばないと保存できない', function () {
    $model = queueModel();

    expect(fn () => app(VerifyQueueService::class)->confirm($model, 'tire', [], sources()))
        ->toThrow(InvalidArgumentException::class);

    expect(ModelFitment::count())->toBe(0);
});

it('サイズを直して確認しても、スクレイプ元（bike_models）は書き換えない', function () {
    $model = queueModel();

    app(VerifyQueueService::class)->confirm($model, 'tire', ['front' => '90/90-18'], sources());

    expect($model->fresh()->tire_size_front)->toBe('90/100-18M/C 54S')              // 元データはそのまま
        ->and(ModelFitment::sole()->recommended_part_no)->toBe('90/90-18');          // 直した値は適合行へ
});

it('「あとで」で7日間リストの下に回る', function () {
    $sooner = queueModel(['display_name' => 'あとでにする車種']);
    $other = queueModel(['display_name' => 'ふつうの車種']);

    app(VerifyQueueService::class)->snooze($sooner, 'tire');

    $rows = app(VerifyQueueService::class)->candidates('tire');

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['id'])->toBe($other->id)       // 保留でないほうが上
        ->and($rows[1]['id'])->toBe($sooner->id)
        ->and($rows[1]['snoozed_until'])->toBe(now()->addDays(7)->format('Y/m/d'));

    expect(VerifyQueueState::sole()->snoozed_until->isSameDay(now()->addDays(7)))->toBeTrue();
});

it('「対象外」でリストから消える（理由を残す）', function () {
    $model = queueModel();

    app(VerifyQueueService::class)->exclude($model, 'tire', '年式で前後サイズが違う');

    expect(app(VerifyQueueService::class)->candidates('tire'))->toHaveCount(0)
        ->and(VerifyQueueState::sole()->exclude_reason)->toBe('年式で前後サイズが違う');
});

it('並び順は クリック数 → 掲載台数 → 車種名', function () {
    $clicked = queueModel(['display_name' => 'クリックされた車種']);
    $plain = queueModel(['display_name' => 'ふつうの車種']);

    PartClick::create([
        'bike_model_id' => $clicked->id, 'zone_key' => 'front_wheel', 'part_key' => 'tire_front',
        'mall' => 'rakuten', 'position' => 0, 'created_at' => now()->subDay(),
    ]);

    $rows = app(VerifyQueueService::class)->candidates('tire');

    expect($rows[0]['id'])->toBe($clicked->id)
        ->and($rows[0]['clicks'])->toBe(1)
        ->and($rows[1]['id'])->toBe($plain->id);
});

it('30日より古いクリックは並び順に効かない', function () {
    $old = queueModel(['display_name' => 'あ古いクリックの車種']);
    $plain = queueModel(['display_name' => 'いふつうの車種']);

    PartClick::create([
        'bike_model_id' => $old->id, 'zone_key' => 'front_wheel', 'part_key' => 'tire_front',
        'mall' => 'rakuten', 'position' => 0, 'created_at' => now()->subDays(40),
    ]);

    $rows = app(VerifyQueueService::class)->candidates('tire');

    expect($rows[0]['clicks'])->toBe(0)
        ->and($rows[0]['id'])->toBe($old->id)   // クリック0どうしなので車種名順
        ->and($rows[1]['id'])->toBe($plain->id);
});

it('進み具合と今日の件数を出せる', function () {
    $a = queueModel();
    queueModel();

    $before = app(VerifyQueueService::class)->build('tire');
    expect($before['total'])->toBe(2)
        ->and($before['done'])->toBe(0)
        ->and($before['today'])->toBe(0);

    app(VerifyQueueService::class)->confirm($a, 'tire', ['front' => '90/100-18', 'rear' => '110/90-18'], sources());

    $after = app(VerifyQueueService::class)->build('tire');
    expect($after['done'])->toBe(1)
        ->and($after['today'])->toBe(1);
});

it('ホンダ車には公式の諸元PDFへの候補リンクを出す（対応表にある車種だけ）', function () {
    $honda = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);

    // 対応表にある車種
    $cub = queueModel(['manufacturer_id' => $honda->id, 'slug' => 'super-cub-50', 'display_name' => 'あスーパーカブ50']);
    // 同じホンダでも対応表に無い車種
    $old = queueModel(['manufacturer_id' => $honda->id, 'slug' => 'ftr223', 'display_name' => 'いFTR223']);
    // 他メーカー
    $yamaha = queueModel(['display_name' => 'うSR400']);

    $rows = collect(app(VerifyQueueService::class)->candidates('tire'))->keyBy('id');

    expect($rows[$cub->id]['maker_spec']['url'])
        ->toBe('https://www.honda.co.jp/content/dam/site/www/SUPERCUB/cq_img/pdf/SUPERCUB_spec_sp.pdf')
        ->and($rows[$cub->id]['maker_spec']['label'])->toBe('ホンダ公式の諸元PDF')
        // 対応表に無い車種・他メーカーは今までの検索リンクのまま
        ->and($rows[$old->id]['maker_spec'])->toBeNull()
        ->and($rows[$yamaha->id]['maker_spec'])->toBeNull()
        ->and($rows[$old->id]['search_url'])->toStartWith('https://www.google.com/search?q=');
});

it('確認待ちリストの画面に諸元PDFのリンクが出る', function () {
    $honda = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);
    queueModel(['manufacturer_id' => $honda->id, 'slug' => 'cb125r', 'display_name' => 'CB125R']);

    $admin = App\Models\User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->get('/admin/parts-verify-queue')
        ->assertOk()
        ->assertSee('ホンダ公式の諸元PDF')
        ->assertSee('https://www.honda.co.jp/content/dam/site/www/CB125R/cq_img/pdf/CB125R_spec_sp.pdf', false);
});

it('画面に出す件数より多くても、進み具合は全件で数える', function () {
    queueModel();
    queueModel();
    queueModel();

    // 1件しか表示しなくても「確認済み」は増えない（確認していないものを確認済みに見せない）
    $queue = app(VerifyQueueService::class)->build('tire', 1);

    expect($queue['rows'])->toHaveCount(1)
        ->and($queue['remaining'])->toBe(3)
        ->and($queue['total'])->toBe(3)
        ->and($queue['done'])->toBe(0);
});

it('管理画面の確認待ちリストは管理者だけが開ける', function () {
    queueModel();

    $this->get('/admin/parts-verify-queue')->assertRedirect();   // 未ログインはログイン画面へ

    $admin = App\Models\User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin)->get('/admin/parts-verify-queue')->assertOk()->assertSee('確認待ちリスト');

    $user = App\Models\User::factory()->create(['is_admin' => false]);
    $this->actingAs($user)->get('/admin/parts-verify-queue')->assertForbidden();
});

it('画面の操作（確認OK）で適合行ができ、次の車種が開く', function () {
    $first = queueModel(['display_name' => 'あ先の車種']);
    $next = queueModel(['display_name' => 'い次の車種']);

    $admin = App\Models\User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin);

    Livewire\Livewire::test(App\Filament\Pages\PartsVerifyQueue::class)
        ->call('startConfirm', $first->id)
        // スペック表記のサイズが初期値に入る
        ->assertSet('sizeFront', '90/100-18')
        ->assertSet('sizeRear', '110/90-18')
        ->set('source1Name', 'ヤマハ公式 主要諸元')
        ->set('source1Url', 'https://example.com/spec')
        ->set('source2Name', '取扱説明書 p.12')
        ->call('confirm')
        // 確認が済んだら自動で次の車種へ
        ->assertSet('confirmingId', $next->id);

    expect(ModelFitment::where('bike_model_id', $first->id)->count())->toBe(2)
        ->and(ModelFitment::where('bike_model_id', $first->id)->first()->verified_at->isToday())->toBeTrue();
});

it('前の車種の出典が次の車種に引き継がれない（回帰）', function () {
    $a = queueModel(['display_name' => 'あ先に確認する車種']);
    $b = queueModel(['display_name' => 'い次の車種']);

    $admin = App\Models\User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin);

    $page = Livewire\Livewire::test(App\Filament\Pages\PartsVerifyQueue::class)
        ->call('startConfirm', $a->id)
        ->set('source1Name', 'ホンダ公式 スーパーカブ 主要諸元')
        ->set('source1Url', 'https://example.com/supercub')
        ->set('source2Name', 'スーパーカブ 取扱説明書 p.12')
        ->call('confirm');

    // 保存したら次の車種が開く。出典欄は空
    $page->assertSet('confirmingId', $b->id)
        ->assertSet('source1Name', '')
        ->assertSet('source1Url', '')
        ->assertSet('source2Name', '')
        ->assertSet('source2Url', '');

    // 手で別の車種を開き直しても空
    $page->call('cancelConfirm')
        ->call('startConfirm', $b->id)
        ->assertSet('source1Name', '')
        ->assertSet('source2Name', '');

    // 出典を入れずに保存しようとしても通らない（前の車種の出典が使われない）
    $page->call('confirm');
    expect(ModelFitment::where('bike_model_id', $b->id)->count())->toBe(0);

    // A車種の出典はそのまま残っている
    expect(ModelFitment::where('bike_model_id', $a->id)->first()->source_1_name)
        ->toBe('ホンダ公式 スーパーカブ 主要諸元');
});

it('出典欄に autocomplete="off" が付いている', function () {
    queueModel();

    $admin = App\Models\User::factory()->create(['is_admin' => true]);

    $html = Livewire\Livewire::actingAs($admin)
        ->test(App\Filament\Pages\PartsVerifyQueue::class)
        ->call('startConfirm', BikeModel::first()->id)
        ->html();

    // 出典の4欄＋サイズの2欄
    expect(substr_count($html, 'autocomplete="off"'))->toBeGreaterThanOrEqual(6);
});

it('車種名・型式でしぼり込める（進み具合の数は動かない）', function () {
    // name / slug（英字の車種名）も別々にする。どちらにも検索がかかるため
    queueModel(['display_name' => 'スーパーカブ50', 'name' => 'super-cub-50', 'slug' => 'super-cub-50', 'model_code' => '2BH-AA09']);
    queueModel(['display_name' => 'ハンターカブ CT125', 'name' => 'ct125', 'slug' => 'ct125', 'model_code' => '8BJ-JA55']);
    queueModel(['display_name' => 'SR400', 'name' => 'sr400', 'slug' => 'sr400', 'model_code' => 'RH03J']);

    $service = app(VerifyQueueService::class);

    expect($service->candidates('tire', 30, 'ハンター'))->toHaveCount(1)
        ->and($service->candidates('tire', 30, '8BJ-JA55'))->toHaveCount(1)
        ->and($service->candidates('tire', 30, 'カブ'))->toHaveCount(2)
        ->and($service->candidates('tire', 30, 'ヤマハ SR400'))->toHaveCount(1)
        ->and($service->candidates('tire', 30, 'ここにない車種'))->toHaveCount(0)
        // ワイルドカードを入れても全件にならない
        ->and($service->candidates('tire', 30, '%'))->toHaveCount(0);

    // 絞り込んでも「残り」「対象」は全体のまま
    $queue = $service->build('tire', 30, 'ハンター');
    expect($queue['rows'])->toHaveCount(1)
        ->and($queue['matched'])->toBe(1)
        ->and($queue['remaining'])->toBe(3)
        ->and($queue['total'])->toBe(3)
        ->and($queue['done'])->toBe(0);
});

it('「公式PDFあり」で、対応表にある車種だけに絞れる', function () {
    $honda = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);

    $cub = queueModel(['manufacturer_id' => $honda->id, 'slug' => 'super-cub-50', 'name' => 'super-cub-50', 'display_name' => 'スーパーカブ50']);
    $ct = queueModel(['manufacturer_id' => $honda->id, 'slug' => 'ct125', 'name' => 'ct125', 'display_name' => 'ハンターカブ CT125']);
    queueModel(['manufacturer_id' => $honda->id, 'slug' => 'ftr223', 'name' => 'ftr223', 'display_name' => 'FTR223']);   // 対応表に無い
    queueModel(['slug' => 'sr400', 'name' => 'sr400', 'display_name' => 'SR400']);                                        // 他メーカー

    $service = app(VerifyQueueService::class);

    $ids = collect($service->candidates('tire', 30, '', true))->pluck('id')->sort()->values()->all();
    expect($ids)->toBe(collect([$cub->id, $ct->id])->sort()->values()->all())
        // 全部にPDFリンクが付いている
        ->and(collect($service->candidates('tire', 30, '', true))->every(fn ($r) => $r['maker_spec'] !== null))->toBeTrue()
        // 絞らなければ4台
        ->and($service->candidates('tire', 30))->toHaveCount(4);

    // 検索と併用できる。進み具合の数は全体のまま
    $queue = $service->build('tire', 30, 'ハンター', true);
    expect($queue['matched'])->toBe(1)
        ->and($queue['rows'][0]['id'])->toBe($ct->id)
        ->and($queue['remaining'])->toBe(4)
        ->and($queue['total'])->toBe(4);
});

it('対応表が空なら「公式PDFあり」は0件（全件が通らない）', function () {
    queueModel();
    config(['maker_spec_links' => []]);

    expect(app(VerifyQueueService::class)->candidates('tire', 30, '', true))->toHaveCount(0);
});

it('画面の「ホンダ公式PDFあり」で絞れる', function () {
    $honda = Manufacturer::where('slug', 'honda')->first()
        ?? Manufacturer::forceCreate(['name' => 'ホンダ', 'slug' => 'honda']);
    queueModel(['manufacturer_id' => $honda->id, 'slug' => 'cb125r', 'name' => 'cb125r', 'display_name' => 'CB125R']);
    queueModel(['manufacturer_id' => $honda->id, 'slug' => 'ftr223', 'name' => 'ftr223', 'display_name' => 'FTR223']);

    $admin = App\Models\User::factory()->create(['is_admin' => true]);

    Livewire\Livewire::actingAs($admin)
        ->test(App\Filament\Pages\PartsVerifyQueue::class)
        ->assertSee('ホンダ公式PDFあり')
        ->assertSee('FTR223')
        ->set('onlyMakerSpec', true)
        ->assertSee('CB125R')
        ->assertDontSee('FTR223')
        ->call('clearSearch')
        ->assertSee('FTR223');
});

it('画面の検索ボックスでしぼり込める', function () {
    queueModel(['display_name' => 'スーパーカブ50']);
    queueModel(['display_name' => 'ハンターカブ CT125']);

    $admin = App\Models\User::factory()->create(['is_admin' => true]);

    Livewire\Livewire::actingAs($admin)
        ->test(App\Filament\Pages\PartsVerifyQueue::class)
        ->assertSee('スーパーカブ50')
        ->set('search', 'ハンター')
        ->assertSee('ハンターカブ CT125')
        ->assertDontSee('スーパーカブ50')
        ->call('clearSearch')
        ->assertSee('スーパーカブ50');
});

it('画面の操作でも、出典が2つ無いと保存されない', function () {
    $model = queueModel();

    $admin = App\Models\User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin);

    Livewire\Livewire::test(App\Filament\Pages\PartsVerifyQueue::class)
        ->call('startConfirm', $model->id)
        ->set('source1Name', 'ヤマハ公式 主要諸元')
        ->call('confirm')
        // 保存されず、確認画面は開いたまま
        ->assertSet('confirmingId', $model->id);

    expect(ModelFitment::count())->toBe(0);
});

it('画面の操作で「あとで」「対象外」ができる（理由なしは外さない）', function () {
    $model = queueModel();

    $admin = App\Models\User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin);

    Livewire\Livewire::test(App\Filament\Pages\PartsVerifyQueue::class)
        ->call('snooze', $model->id);

    expect(VerifyQueueState::sole()->snoozed_until->isSameDay(now()->addDays(7)))->toBeTrue();

    Livewire\Livewire::test(App\Filament\Pages\PartsVerifyQueue::class)
        ->call('startExclude', $model->id)
        ->call('exclude')                       // 理由なし
        ->assertSet('excludingId', $model->id); // 外さず、入力欄は開いたまま

    expect(VerifyQueueState::sole()->excluded_at)->toBeNull();

    Livewire\Livewire::test(App\Filament\Pages\PartsVerifyQueue::class)
        ->call('startExclude', $model->id)
        ->set('excludeReason', '年式で前後サイズが違う')
        ->call('exclude')
        ->assertSet('excludingId', null);

    expect(VerifyQueueState::sole()->excluded_at)->not->toBeNull()
        ->and(app(VerifyQueueService::class)->candidates('tire'))->toHaveCount(0);
});

it('部品クリックのランキング画面が出る（適合なしが分かる）', function () {
    $model = queueModel();
    PartClick::create([
        'bike_model_id' => $model->id, 'zone_key' => 'front_wheel', 'part_key' => 'tire_front',
        'mall' => 'rakuten', 'position' => 0, 'created_at' => now()->subHours(2),
    ]);

    $admin = App\Models\User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->get('/admin/part-click-ranking')
        ->assertOk()
        ->assertSee('フロントタイヤ')
        ->assertSee('適合なし');
});
