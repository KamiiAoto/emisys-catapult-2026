---
name: issue
description: このリポジトリの GitHub Issue を、チームでそろえた形（タイトル・テンプレート・ラベル・Projects の設定）で作る。Issue を作るよう頼まれたときに使う。
---

# Issue を作る

AGENTS.md の「Issue・PR・コミットの書き方」に従う。

## 手順
1. 種類を決める：**タスク**（作る機能・やること）か **バグ** か。
2. 中身を集める。足りなければ作る前に頼んだ人に聞く（推測で埋めない）。
   - タスク：タスクID（タスク一覧の C1・B3 など。なければ省く）、目的、作業内容、**完了条件**、依存
   - バグ：起きたこと、期待していたこと、再現手順、環境
3. 下書きを見せて確認をもらってから作る。
4. 作る（本文はテンプレートの見出しをそのまま使う。書くことがない見出しは「なし」）：
   ```sh
   gh issue create -R KamiiAoto/emisys-catapult-2026 \
     --title "[C1] DB 設計を確定する" \
     --label enhancement \
     --body-file /tmp/issue.md
   ```
   - タイトル：タスクは `[タスクID] 〜する`、バグは `[バグ] 起きたこと`
   - ラベル：タスク `enhancement`、バグ `bug`、文書だけ `documentation`
5. GitHub Projects に入れて、項目を設定する（`gh` に `project` の権限が要る。なければ `gh auth refresh -h github.com -s project`）：
   ```sh
   gh project item-add 1 --owner KamiiAoto --url <Issue の URL> --format json --jq .id   # → ITEM_ID
   P=PVT_kwHODts-1c4BuvUE
   # 区切り（Iteration）
   gh project item-edit --project-id $P --id $ITEM_ID --field-id PVTIF_lAHODts-1c4BuvUEzhsyUt4 --iteration-id <下の表>
   # 担当領域
   gh project item-edit --project-id $P --id $ITEM_ID --field-id PVTSSF_lAHODts-1c4BuvUEzhsyUuA --single-select-option-id <下の表>
   ```
   | 区切り | iteration-id |
   |---|---|
   | ① 約束事（〜12/8） | 987f814f |
   | ② 並行で作る（〜12/15） | 8a4d68a2 |
   | ③ つなぐ・MVP（〜12/22） | 1d19ab73 |
   | ④ 仕上げ（〜12/29） | 79ff1622 |
   | ⑤ 予備（〜1/1） | 65b41406 |
   | ⑥ 発表準備（〜1/15） | 02356db4 |

   | 担当領域 | option-id |
   |---|---|
   | 約束事 | fce03d33 |
   | フロント | 82c951ab |
   | バックエンド | 527fdb50 |
   | DB | 78c0b39c |
   | 判別処理（仮置きプログラム） | 20395e75 |
   | 結合 | ac70d442 |
   | 発表 | d03d6c66 |

   権限がなくて設定できないときは、Issue にそう書き添えて、頼んだ人に伝える（リーダーが設定する）。
6. 作った Issue の URL と、設定した区切り・担当領域を報告する。
