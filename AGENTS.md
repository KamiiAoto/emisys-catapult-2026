# AI エージェント向けのルール

このリポジトリで AI エージェント（Claude Code、Codex、Cursor など）に作業してもらうときのルール。人間のメンバーもこれに従う。気づいたことがあれば PR で直す。

## 環境
- **PHP・Composer・Node はすべて Docker の中で動かす**。手元の PC に PHP などを入れるよう提案しない。
  - artisan / composer：`docker compose exec app ...`
  - npm：`docker compose exec node ...`
- Laravel 本体は `src/`、Vue のコンポーネントは `src/resources/js/` にある。
- バージョンを変えるときは `compose.yaml`・`docker/php/Dockerfile`・`.github/workflows/ci.yml` の 3 か所をそろえる。

## 書き方
- PHP は Laravel の流儀に従う（ルーティング → コントローラ → モデル。DB の変更は必ずマイグレーションで）。
- 整形は Pint（`docker compose exec app ./vendor/bin/pint`）。静的解析は PHPStan（Larastan、レベル 5）、フロントは ESLint。
- Vue は `<script setup>` の Composition API で書く。
- 秘密情報（API キー、パスワード）をコードやコミットに入れない。`.env` に書き、`.env.example` には項目名だけを足す。

## ブランチ
- 作業は **`develop` から**切ったブランチで行う。名前は `feature/`・`fix/`・`docs/`・`chore/` ＋ `タスクID-英小文字の短い説明`（例：`feature/C1-db-design`）。タスク ID のない作業は `chore/英小文字の短い説明`。PR の宛先は **`develop`**。
- `main` へは、節目に `develop` からの PR でだけ取り込む。この PR は **Merge commit** でマージする（Squash・Rebase にしない）。

## 変更したら
- 機能を足したらテスト（`src/tests/Feature/`）も足す。
- 終える前に次を通す（CI でも同じものが走る）：
  - `docker compose exec app php artisan test`（テスト）
  - `docker compose exec app ./vendor/bin/pint --test`（PHP の書き方）
  - `docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=1G`（PHP の静的解析。型の食い違いなど）
  - `docker compose exec node npm run lint`（JavaScript / Vue の Lint。`npm run lint:fix` で自動修正）
- PR の説明は `.github/pull_request_template.md` に沿って書き、**「確かめ方」** に実際に確かめた手順を書く。

## やらないこと
- `main`・`develop` への直接 push、force push。
- 頼まれていない大きなリファクタリングや、ライブラリの追加（足すときは PR で理由を書く）。
- `docker compose down -v` など DB の中身を消す操作を、確認なしに行う。
