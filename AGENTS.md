# AI エージェント向けのルール

このリポジトリで AI エージェント（Claude Code、Codex、Cursor など）に作業してもらうときのルール。人間のメンバーもこれに従う。気づいたことがあれば PR で直す。

## 環境
- **PHP・Composer・Node はすべて Docker の中で動かす**。手元の PC に PHP などを入れるよう提案しない。
  - artisan / composer：`docker compose exec app ...`
  - npm：`docker compose exec node ...`
- Laravel 本体は `src/`、Vue のコンポーネントは `src/resources/js/` にある。
- バージョンを変えるときは `compose.yaml`・`docker/php/Dockerfile`・`.github/workflows/ci.yml` の 3 か所をそろえる。

## 書き方
- PHP は Laravel の流儀に従う（ルーティング → コントローラ → Service → モデル。DB の変更は必ずマイグレーションで）。**層と境界のルールは `docs/architecture.md`** に従う。特に：
  - API は**モデルをそのまま返さず**、必ず `JsonResource` を通す。JSON の形は `docs/api.md` と `src/resources/api-examples/` の例で決まる。
  - API を作ったら、Feature テストで `assertMatchesApiExample()` を使い、例の JSON と同じ形かを確かめる。画面のモックも同じ例の JSON を読む。
  - 状態の変更は `app/Services/`、AI など外部サービスは `app/Contracts/` のインターフェースの裏に置く。
- 整形は Pint（`docker compose exec app ./vendor/bin/pint`）。CI で `pint --test` を通す。
- Vue は `<script setup>` の Composition API で書く。
- 秘密情報（API キー、パスワード）をコードやコミットに入れない。`.env` に書き、`.env.example` には項目名だけを足す。

## 変更したら
- 機能を足したらテスト（`src/tests/Feature/`）も足す。
- 終える前に `docker compose exec app php artisan test` と `./vendor/bin/pint --test` を通す。
- PR の説明は `.github/pull_request_template.md` に沿って書き、**「確かめ方」** に実際に確かめた手順を書く。

## やらないこと
- `main` への直接 push、force push。
- 頼まれていない大きなリファクタリングや、ライブラリの追加（足すときは PR で理由を書く）。
- `docker compose down -v` など DB の中身を消す操作を、確認なしに行う。
