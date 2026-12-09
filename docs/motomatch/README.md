# MOTO MATCH 向けデータ提供（仕様）

MotoHub（https://motohub.jp）から MOTO MATCH（https://motomatch.biridian.com/）へ、
**車種の一覧**と**週次の集計**を JSON で提供します。

- 提供するのは **集計値だけ**です。個々の中古車（出品）のデータは含みません。
  出品情報は各掲載元（グーバイク・BDS 等）のものなので、MotoHub から再配布しません。
- 同梱のサンプル
  - `models-sample.json` … 車種一覧（5車種ぶん）
  - `weekly-stats-sample.json` … 週次の集計（5車種ぶん・年式別の内訳つき）
  - `merged-sample.json` … 統合された車種（旧ID → 統合先ID。5件ぶん）
  - サンプルの5車種: CB400スーパーフォア / CT125ハンターカブ / レブル250 / Z900RS / SR400

---

## 1. 認証

APIキーを**ヘッダー**で送ってください。

```
X-API-Key: <発行したキー>
```

- キーは MotoHub 側で発行し、個別にお渡しします（平文は発行時の1回だけ表示されます）。
- キーが無い・無効な場合は `401` を返します。
- レート制限があります（超過時は `429`）。必要な頻度が合わない場合はご相談ください。

## 2. エンドポイント

### 2-1. 車種一覧

```
GET https://motohub.jp/api/v1/models?page=1&per_page=100
```

| 項目 | 内容 |
|---|---|
| `bike_model_id` | 車種ID（MotoHub内で一意・不変） |
| `manufacturer` | メーカー名 |
| `name` | 車種名（表示用の表記） |
| `url` | 車種ページのURL |
| `updated_at` | その車種データの更新日時（ISO 8601・JST） |

- `page` / `per_page` でページ送り（`per_page` の上限は 500、既定 100）。総数は `meta.total`。
- **統合済みの車種は含みません**（表記の違いで二重に存在していた車種をまとめたもの。
  URLが別の車種へ転送されるため、一覧には出しません）。→ 付け替えは **2-2** をご覧ください。

### 2-2. 統合された車種（旧ID → 統合先ID）

```
GET https://motohub.jp/api/v1/models/merged?page=1&per_page=100
GET https://motohub.jp/api/v1/models/merged?since=2026-12-01   # その日以降に統合されたぶんだけ
```

| 項目 | 内容 |
|---|---|
| `bike_model_id` | 統合された車種のID（**旧ID**。今後 2-1 の一覧には出てきません） |
| `name` | その旧IDの車種名 |
| `merged_into_id` | **統合先の車種ID**（こちらに付け替えてください） |
| `merged_into_name` | 統合先の車種名 |
| `merged_into_url` | 統合先の車種ページのURL |
| `merged_at` | 統合した日時（ISO 8601・JST） |

**車種は統合されることがあります。**
同じ車種が表記の違い（例: 英語名とカタカナ名）で二重に登録されていた場合、MotoHub 側で1つにまとめます。
**統合された車種IDは 2-1 の一覧から消えます。**お手数ですが、この一覧で `merged_into_id` の車種へ
付け替えてください（旧IDの車種ページは統合先へ 301 で転送されます）。

- 統合先がさらに統合された場合は、**最終的な統合先**を返します（辿り直しは不要です）。
- 古い `merged_at` は目安です（この項目を用意する前に統合したぶんは、当時の更新日時で代用しています）。
- 週次の取得のついでに `since=前回取得日` で引いていただくのが軽いと思います。

### 2-3. 週次の集計

```
GET https://motohub.jp/api/v1/models/weekly-stats?page=1&per_page=100
GET https://motohub.jp/api/v1/models/weekly-stats?bike_model_id=181,590   # 車種を指定
GET https://motohub.jp/api/v1/models/weekly-stats?years=0                 # 年式別を省く
```

| 項目 | 内容 |
|---|---|
| `bike_model_id` | 車種ID |
| `aggregated_on` | 集計日（その週の月曜・`YYYY-MM-DD`） |
| `listing_count` | 掲載台数（掲載中のもの） |
| `price_sample_count` | 価格の集計に使った台数（下記の除外条件を満たした台数） |
| `price_min` / `price_median` / `price_max` | 価格の最安・中央値・最高（円） |
| `years[]` | 年式別の内訳（`model_year` / `listing_count` / `price_min` / `price_median` / `price_max`） |
| `year_unknown_count` | 年式が不明な出品の台数 |

**価格について**

- 金額は**諸費用込みの総額**（`total_price`）です。本体価格ではありません。通貨は円（`JPY`）。
- 1万円以下・5,000万円以上は入力ミスや業販の特殊値として**集計から除外**しています。
  そのため `listing_count` と `price_sample_count` は一致しないことがあります。
- MotoHub のサイト上に出ている相場と同じ条件で計算しています。

**年式について**

- 年式は、出品に年式の記載があるものだけを集計しています（全体の約7割）。
  記載が無いものは `years[]` に入らず、`year_unknown_count` に計上されます。
  **`years[]` の台数合計は `price_sample_count` と一致しません。**
- 1台しかない年式は内訳に出しません（最安=中央値=最高になり相場として意味がないため）。

## 3. 更新のタイミング

- `aggregated_on` は**その週の月曜**です。週の途中で何度取得しても同じ値を返します。
- 週に1回（月曜以降）取得していただければ十分です。

## 4. お願い

- 取得は1日あたり数回までにしてください（レート制限があります）。
- 掲載時は出典として「MotoHub（https://motohub.jp）」の表記と、該当車種ページへのリンクを
  お願いします（`url` をそのままお使いください）。
- 項目の追加・変更のご要望は MotoHub 側で検討します（info@motohub.jp）。
