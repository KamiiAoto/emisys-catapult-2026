---
name: pr
description: このリポジトリの Pull Request を、チームでそろえた形（ブランチ名・コミット・タイトル・テンプレート・Closes）で作る。PR を作る・出すよう頼まれたときに使う。
---

# PR を作る

AGENTS.md の「Issue・PR・コミットの書き方」に従う。

## 手順
1. ブランチを確かめる。`main`・`develop` の上にいたら、`develop` から切り直す：
   `feature/`・`fix/`・`docs/`・`chore/` ＋ `タスクID-英小文字の短い説明`（例：`feature/B3-kari-api`）
2. 終える前のチェックを通す（AGENTS.md の「変更したら」）。通らなければ直してから進む。
3. コミット：日本語で1行目に「何をしたか」（〜する、50字くらいまで）。必要なら1行空けて理由。
4. push して PR を作る。宛先は **`develop`**：
   ```sh
   gh pr create -R KamiiAoto/emisys-catapult-2026 --base develop \
     --title "[B3] 仮置き API を追加する" --body-file /tmp/pr.md
   ```
   - タイトル：Issue と同じ `[タスクID] 〜する`
   - 本文：`.github/pull_request_template.md` の見出しをそのまま使う。**`Closes #番号`** を必ず書く（Issue がなければ「なし」と書き、頼んだ人に Issue を作るか聞く）
   - 「確かめ方」には、**実際に実行して確かめたこと**だけを書く。やっていないことにチェックを付けない
   - 「レビューで見てほしいところ」には、自信がない部分を正直に書く
5. CI（`gh pr checks`）の結果と PR の URL を報告する。CI が落ちたら原因を見て直す。
