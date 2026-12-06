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

## Issue・PR・コミットの書き方
誰がどの AI で作っても同じ形になるように、次にそろえる。Claude Code なら `/issue`・`/pr` でこの手順どおりに作れる（`.claude/skills/`）。

| | 形 | 例 |
|---|---|---|
| Issue のタイトル | `[タスクID] 〜する`（ID がなければ省く）。バグは `[バグ] 起きたこと` | `[C1] DB 設計を確定する` |
| Issue の本文 | `.github/ISSUE_TEMPLATE/` のテンプレートの見出しをそのまま使う（タスク：目的・作業内容・完了条件・依存・参考） | |
| ラベル | タスク → `enhancement`、バグ → `bug`、文書だけ → `documentation` | |
| ブランチ | `feature/`・`fix/`・`docs/`・`chore/` ＋ `タスクID-英小文字の短い説明` | `feature/C1-db-design` |
| コミット | 日本語で1行目に「何をしたか」（〜する、50字くらいまで）。必要なら1行空けて理由 | `仮置き一覧の API を追加する` |
| PR のタイトル | Issue と同じ `[タスクID] 〜する` | `[B3] 仮置き API を追加する` |
| PR の本文 | `.github/pull_request_template.md` の見出しをそのまま使い、**`Closes #番号`** を必ず書く | |

- 文章は日本語で、短く具体的に書く。テンプレートの見出しは消さない・名前を変えない（書くことがなければ「なし」）。
- `gh` で作るときは、テンプレートの見出しを本文に含める（`gh issue create --template タスク` でも可）。
- Issue は GitHub Projects（https://github.com/users/KamiiAoto/projects/1）に入れ、「区切り」「担当領域」を設定する。権限がなくて設定できなければ、そのことを PR や Issue に書けばリーダーが設定する。
