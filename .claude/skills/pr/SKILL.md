---
name: pr
description: このリポジトリの Pull Request を、チームでそろえた形（ブランチ名・コミット・タイトル・テンプレート・サブ Issue を Closes）で作る。PR を作る・出すよう頼まれたときに使う。
---

# PR を作る

AGENTS.md の「Issue・PR・コミットの書き方」に従う。

## develop → main の取り込み（節目のとき）
「main に取り込む」「main へ出す」と頼まれたときは、下の「手順」ではなくこちらに従う。新しいブランチは切らない。
1. `develop` が CI で通っていることを確かめる（`gh run list -R KamiiAoto/emisys-catapult-2026 --branch develop --limit 1`）。
2. PR を作る。宛先は **`main`**、元は **`develop`**：
   ```sh
   gh pr create -R KamiiAoto/emisys-catapult-2026 --base main --head develop \
     --title "develop を main に取り込む（区切り②）" --body-file /tmp/pr.md
   ```
   - 本文：`.github/pull_request_template.md` の見出しをそのまま使う。関係する Issue は「なし（develop → main の取り込み）」と書き、`Closes` は書かない（取り込んだ Issue は develop へのマージで閉じている）
   - 「何をしたか」には、前の取り込みから入った PR の番号を並べる
3. マージは **Merge commit** で行う（Squash・Rebase にしない。AGENTS.md の「ブランチ」）。マージは頼まれたときだけ。

## 手順
1. ブランチを確かめる。`main`・`develop` の上にいたら、`develop` から切り直す：
   `feature/`・`fix/`・`docs/`・`chore/` ＋ `タスクID-英小文字の短い説明`（例：`feature/B3-kari-api`）。タスク ID のない作業は `chore/英小文字の短い説明`
2. `/review`（`.claude/skills/review/SKILL.md`）でセルフレビューする。必須が 0 になるまで直してから進む。結果は本文の「確かめ方」に貼る（`make check` もこの中で通す）。
3. コミット：日本語で1行目に「何をしたか」（〜する、50字くらいまで）。必要なら1行空けて理由。
4. push して PR を作る。宛先は **`develop`**：
   ```sh
   gh pr create -R KamiiAoto/emisys-catapult-2026 --base develop \
     --title "[B3] 仮置き API を追加する" --body-file /tmp/pr.md
   ```
   - タイトル：Issue と同じ `[タスクID] 〜する`
   - 本文：`.github/pull_request_template.md` の見出しをそのまま使う。必ず 1 つの Issue を **`Closes #番号`** と書く。この PR で Issue の完了条件を満たさない（途中の PR）なら、先に `/issue` の「サブ Issue に分ける」でサブ Issue を作り、その番号を `Closes` する。どの Issue か分からなければ頼んだ人に聞く。Issue が無ければ、先に `/issue` で作る（作ってよいか頼んだ人に聞く）（`develop` → `main` の取り込みは、上の節に従う）
   - 「確かめ方」には、**実際に実行して確かめたこと**だけを書く。やっていないことにチェックを付けない
   - 「レビューで見てほしいところ」には、自信がない部分を正直に書く
5. CI（`gh pr checks`）の結果と PR の URL を報告する。CI が落ちたら原因を見て直す。
