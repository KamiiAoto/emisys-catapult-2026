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
- 層と境界のルールは `docs/architecture.md` に従う（API はモデルを直接返さず `JsonResource` を通す、など）。合わないところは黙って外さず、先に PR でルールのほうを直す。
- 秘密情報（API キー、パスワード）をコードやコミットに入れない。`.env` に書き、`.env.example` には項目名だけを足す。

## ブランチ
- 作業は **`develop` から**切ったブランチで行う。名前は `feature/`・`fix/`・`docs/`・`chore/` ＋ `タスクID-英小文字の短い説明`（例：`feature/C1-db-design`）。タスク ID のない作業は `chore/英小文字の短い説明`。PR の宛先は **`develop`**。
- `main` へは、節目に `develop` からの PR でだけ取り込む。この PR は **Merge commit** でマージする（Squash・Rebase にしない）。

## 変更したら
- 機能を足したらテスト（`src/tests/Feature/`）も足す。
- ファイルを編集したら `make fix`（Pint と ESLint の自動修正）。
- 終える前に `make check` を通す（CI でも同じものが走る）。中では次の 5 つを順に全部動かし、どれかが落ちたら失敗で終わる：
  - `docker compose exec app php artisan test`（テスト）
  - `docker compose exec app ./vendor/bin/pint --test`（PHP の書き方）
  - `docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=1G`（PHP の静的解析。型の食い違いなど）
  - `docker compose exec node npm run lint`（JavaScript / Vue の Lint）
  - `docker compose exec node npm run build`（Vite のビルド。存在しないファイルの import など、Lint では見つからないもの）
- `make fix`・`make check` が「コンテナが動いていません」で止まったら、先に `make setup` を打つ（何度打ってもよい）。
- `make` はリポジトリの一番上で打つ（Windows は WSL の中で）。`make` が使えない環境では、上の 5 つを直接打つ。`make help` で使えるコマンドの一覧が出る。
- PR を出す前に `/review`（`.claude/skills/review/SKILL.md`。ほかの AI はこのファイルを読んで同じ手順を踏む）でセルフレビューし、**必須を 0 にしてから出す**。結果は PR の「確かめ方」に貼る。
- PR の説明は `.github/pull_request_template.md` に沿って書き、**「確かめ方」** に実際に確かめた手順を書く。

## やらないこと
- `main`・`develop` への直接 push、force push。
- 頼まれていない大きなリファクタリングや、ライブラリの追加（足すときは PR で理由を書く）。
- `docker compose down -v` など DB の中身を消す操作を、確認なしに行う。

## Issue・PR・コミットの書き方
誰がどの AI で作っても同じ形になるように、次にそろえる。Claude Code なら `/issue`・`/pr` でこの手順どおりに作れる（`.claude/skills/`）。

| | 形 | 例 |
|---|---|---|
| Issue のタイトル | `[タスクID] 〜する`（ID がなければ省く）。バグは `[バグ] 起きたこと` | `[C1] DB 設計を確定する` |
| Issue の本文 | `.github/ISSUE_TEMPLATE/` のテンプレートの見出しをそのまま使う（タスク：目的・作業内容・完了条件・依存・参考） | |
| ラベル | 種類（タスク → `enhancement`、バグ → `bug`、文書だけ → `documentation`）と、担当（`担当A`〜`担当D`、全員でやるものは `全員`）の2つを付ける。担当の人は Assignees にも入れる | `enhancement` ＋ `担当B` |
| ブランチ | `feature/`・`fix/`・`docs/`・`chore/` ＋ `タスクID-英小文字の短い説明`。タスク ID のない作業（設定・CI など）は `chore/英小文字の短い説明` | `feature/C1-db-design`、`chore/ci-cache` |
| コミット | 日本語で1行目に「何をしたか」（〜する、50字くらいまで）。必要なら1行空けて理由 | `仮置き一覧の API を追加する` |
| PR のタイトル | Issue と同じ `[タスクID] 〜する` | `[B3] 仮置き API を追加する` |
| PR の本文 | `.github/pull_request_template.md` の見出しをそのまま使う。`develop` 宛ての PR は**必ずどれか 1 つの Issue を `Closes #番号`** する（Issue が無ければ先に作る）。1 つの PR で終わらない大きな Issue は、先に**サブ Issue に分け**、PR はサブ Issue を `Closes` する（途中の PR もボードのカードに出るように）。親 Issue は、サブ Issue がすべて閉じたら閉じる。`develop` → `main` の取り込みの PR だけは例外で、関係する Issue は「なし（develop → main の取り込み）」と書く | `Closes #67` |

- 文章は日本語で、短く具体的に書く。テンプレートの見出しは消さない・名前を変えない（書くことがなければ「なし」）。
- `gh` で作るときは、テンプレートの見出しを本文に含める（`gh issue create --template タスク` でも可）。
- Issue は GitHub Projects（https://github.com/users/KamiiAoto/projects/1）に入れ、「区切り」「担当領域」を設定する。担当領域は、**触るコードの場所**で選ぶ（AI・コード構造グラフ・公開も新しい領域は作らず、仕様を決める → 約束事、単体で作る → バックエンド／判別処理、画面に出す → フロント、組み込む・公開する → 結合。詳しくは `.claude/skills/issue/SKILL.md`）。権限がなくて設定できなければ、そのことを PR や Issue に書けばリーダーが設定する。
