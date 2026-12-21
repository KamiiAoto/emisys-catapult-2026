---
name: issue
description: このリポジトリの GitHub Issue を、チームでそろえた形（タイトル・テンプレート・ラベル・Projects の設定・サブ Issue）で作る。Issue を作る・サブ Issue に分けるよう頼まれたときに使う。
---

# Issue を作る

AGENTS.md の「Issue・PR・コミットの書き方」に従う。

## 手順
1. 種類を決める：**タスク**（作る機能・やること）か **バグ** か。
2. 中身を集める。足りなければ作る前に頼んだ人に聞く（推測で埋めない）。
   - タスク：タスクID（タスク一覧の C1・B3 など。なければ省く）、目的、作業内容、**完了条件**、依存、**担当**（誰がやるか）
   - バグ：起きたこと、期待していたこと、再現手順、環境
3. 下書きを見せて確認をもらってから作る。
4. 作る（本文はテンプレートの見出しをそのまま使う。書くことがない見出しは「なし」）：
   ```sh
   gh issue create -R KamiiAoto/emisys-catapult-2026 \
     --title "[C1] DB 設計を確定する" \
     --label enhancement --label 担当A \
     --assignee KamiiAoto \
     --body-file /tmp/issue.md
   ```
   - タイトル：タスクは `[タスクID] 〜する`、バグは `[バグ] 起きたこと`
   - ラベル：種類（タスク `enhancement`、バグ `bug`、文書だけ `documentation`）と担当の2つ。担当の人は Assignees にも入れる

     | 担当ラベル | Assignees |
     |---|---|
     | `担当A` | `KamiiAoto` |
     | `担当B` | `takum1912` |
     | `担当C` | `soccershuya0925-cmyk` |
     | `担当D` | `ryo-tanaka-phys` |
     | `全員` | 4人とも |
5. GitHub Projects に入れて、項目を設定する（`gh` に `project` の権限が要る。なければ `gh auth refresh -h github.com -s project`）：
   ```sh
   ITEM_ID="$(gh project item-add 1 --owner KamiiAoto --url '<Issue の URL>' --format json --jq .id)"
   P='PVT_kwHODts-1c4BuvUE'
   # 区切り（Iteration）
   gh project item-edit --project-id "$P" --id "$ITEM_ID" --field-id 'PVTIF_lAHODts-1c4BuvUEzhsyUt4' --iteration-id '<下の表>'
   # 担当領域
   gh project item-edit --project-id "$P" --id "$ITEM_ID" --field-id 'PVTSSF_lAHODts-1c4BuvUEzhsyUuA' --single-select-option-id '<下の表>'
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
   | 判別処理 | 20395e75 |
   | 結合 | ac70d442 |
   | 発表 | d03d6c66 |

   担当領域は**触るコードの場所**で選ぶ。AI・コード構造グラフ・公開も、新しい領域は作らずにこの中から選ぶ：

   | 作業 | 担当領域 | 例 |
   |---|---|---|
   | 仕様・決まりを決める | 約束事 | C5 AI の使い方、G0 グラフの仕様 |
   | AI を単体で作る | バックエンド | A1 |
   | 仮置き・グラフを読み取る・判定する | 判別処理 | K1、G1〜G4 |
   | 画面に出す | フロント | G5 グラフの表示 |
   | 組み込む・つなぐ・公開する | 結合 | A2、I1、O1 |

   権限がなくて設定できないときは、Issue にそう書き添えて、頼んだ人に伝える（リーダーが設定する）。
6. 作った Issue の URL と、設定した区切り・担当領域を報告する。

## サブ Issue に分ける
1 つの PR で終わらない大きな Issue は、先にサブ Issue に分ける。`develop` 宛ての PR は必ずどれか 1 つの Issue を `Closes #番号` するので（AGENTS.md）、途中の PR はサブ Issue を `Closes` する。

1. サブ Issue を、上の手順 1〜5 で普通の Issue として作る。タイトルは親と同じタスク ID を付け、その PR でやる分だけを書く（例：`[C6] 途中の PR もボードに出るよう、サブ Issue を Closes する形にそろえる`）。本文の「参考」に `親 Issue：#番号` と書く。
2. 親に付ける。`sub_issue_id` は Issue の**番号ではなく ID**（`.id`）：
   ```sh
   CHILD_ID="$(gh api repos/KamiiAoto/emisys-catapult-2026/issues/<サブ Issue の番号> --jq .id)"
   gh api -X POST repos/KamiiAoto/emisys-catapult-2026/issues/<親の番号>/sub_issues -F sub_issue_id="$CHILD_ID"
   ```
3. 付いたかを確かめる：
   ```sh
   gh api repos/KamiiAoto/emisys-catapult-2026/issues/<親の番号>/sub_issues --jq '.[] | "#\(.number) \(.state) \(.title)"'
   ```
- 親 Issue は、サブ Issue がすべて閉じたら閉じる。最後のサブ Issue を閉じた人が、親の完了条件を確かめて閉じる（自動では閉じない）。
