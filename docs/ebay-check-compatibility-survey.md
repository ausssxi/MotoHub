# 調査：eBayの適合チェック（check_compatibility）は使えるか

2026-12-06 に本番キーで実測。**結論：いまは使えません**（バイクには適合表が無い）。
実装はしていません。将来eBay側が対応したときのために、調べ方と結果を残します。

---

## 結論

| 調べたこと | 結果 |
|---|---|
| check_compatibility API 自体 | **使える**（車の部品では `200 {"compatibilityStatus":"NOT_COMPATIBLE"}`） |
| うちが集めたバイク部品の出品（4件） | **使えない**。`400 errorId 11505 "The item is not valid for compatibility validation."` |
| バイクのカテゴリで適合フィルタ | **使えない**。`400 errorId 12503 "There is no compatibility information found…"` |
| eBayのカタログにあるバイク車種 | **引けない**（Make/Model の値一覧が 400 で返らない） |
| 「適合確認済み（eBay適合表）」として出せる品番 | **0%**（日本専用車だけでなく、米国で売られている Rebel 500 でも同じ） |

eBay US の適合表（parts compatibility）は**車・トラック向け**で、
バイク・スクーターの部品には適合表そのものが無い、というのが実測の結論です。

## 実測の内訳

### 1. API自体は動く（車の部品）

```
GET  /buy/browse/v1/item_summary/search?q=brake pads&category_ids=33559
POST /buy/browse/v1/item/{item_id}/check_compatibility
     {"compatibilityProperties":[{"name":"Year","value":"2018"},
                                 {"name":"Make","value":"Honda"},
                                 {"name":"Model","value":"Civic"}]}
→ 200 {"compatibilityStatus":"NOT_COMPATIBLE"}
```

呼び出しの形・スコープ（`api_scope`）・キーに問題は無い。

### 2. うちのバイク部品の出品では弾かれる

スーパーカブ110 / JOG / クロスカブ110 / レブル250 の実際の出品（保存済みの item_id）で試した結果、
4件とも同じエラー：

```
400 {"errors":[{"errorId":11505,"domain":"API_BROWSE",
     "message":"The item is not valid for compatibility validation."}]}
```

＝ その出品に適合表（出品者が登録する Year/Make/Model の表）が無い。

### 3. バイクのカテゴリには適合表が無い

| カテゴリ | 結果 |
|---|---|
| 6028 Parts & Accessories（親） | `12506 does not support fitment` |
| 10063 Motorcycle & Scooter Parts & Accessories | `12503 no compatibility information` |
| 177926 Brake Shoes（末端） | `12503` |
| 177927 Brake Calipers & Brackets（末端） | `12503` |
| 177925 Brake Pads（末端） | `12503` |
| 33559 車のブレーキ | **OK（車は適合表がある）** |

車種を米国で売られている **Rebel 500** に変えても `12503`。
日本専用車かどうかの問題ではなく、**バイクのカテゴリ全体に適合表が無い**。

### 4. 車種カタログも引けない

```
GET /commerce/taxonomy/v1/category_tree/0/get_compatibility_property_values
    ?category_id=10063&compatibility_property=Make        → 400
    ?category_id=10063&compatibility_property=Model&filter=Make:Honda → 400
```

バイクのカテゴリでは Make / Model の値一覧が返らないので、
「eBay側に車種として登録があるか」を一覧にすることもできない
（レブル250・スーパーカブ110 などの日本専用車に限らず、Grom や YZF-R3 でも同じ）。

## 呼び出し回数（将来使えるようになった場合）

check_compatibility は **1出品×1車種ごとに1回**。

- 表示している出品（いまの設定で最大600件）を1日1回確認 → **600回/日**
- collect（約1,950回/日）＋ refresh（約2,400回/日）と合わせても **約4,950回/日** で、
  eBayの5,000回/日にぎりぎり収まらない。やるなら refresh の間隔を落とすか、
  「新しく入った出品だけ1回確認して結果を保存する」形にする（確認結果は出品が終わるまで変わらない）。
- 後者なら1日あたり数十回で足りる。

## ついでに見つかったこと（別件・未対応）

**いま検索に使っているカテゴリ 6028 は「Parts & Accessories」で、車の部品も含む親カテゴリ**でした。
バイク専用は **10063（Motorcycle & Scooter Parts & Accessories、約41万件）**です。

6028 のままだと車の部品が混ざります（実例：ホンダ **S2000**（車）のノックセンサー `30530-PCX-003` が
「PCX」に当たって入りかけた）。`config/ebay.php` の `category_id` を 10063 に変えると、
検索の段階で車の部品が落ちます。**変更していません**（別タスク）。

## 再現のしかた

`storage/app/` に置いた一時スクリプトで実測しました（後片付け済み）。
同じことをするときは、`EbayBrowseClient::token()` でトークンを取り、上のURLを順に叩くだけです。
APIは1回ずつ2秒空けて、合計30回ほどで足ります。
