# ストアの商品写真

`/store` で出す商品写真の置き場。**git管理**なので、コミットすれば `deploy.sh`（`git pull`）でそのまま本番へ届く。

## 置き方

```
backend/public/images/store/{商品のslug}/01.jpg
backend/public/images/store/{商品のslug}/02.jpg
```

`config/store.php` の `images` には **backend/public/ からの相対パス**を書く。

```php
'images' => [
    'images/store/gt750-carb-01/01.jpg',
    'images/store/gt750-carb-01/02.jpg',
],
```

表示は `asset()` 経由。config に書いても実ファイルが無いものは自動的に飛ばし、1枚も無ければプレースホルダになる。

## 決めごと

- **長辺1200px・JPEG品質80程度**に縮小してから置く（原寸の写真を置かない）
- 拡張子は **`.jpg`**。リポジトリ全体で `*.png` を無視しているため、PNGは原則置かない
  （このフォルダだけ `.gitignore` に例外を入れてあるが、容量の点でもJPEGが前提）
- 1枚目が一覧カードのサムネイルになる
