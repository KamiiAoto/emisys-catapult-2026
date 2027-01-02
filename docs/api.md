# API 仕様

画面（Vue）とサーバ（Laravel）の約束事（タスク C2）。中身は C2 の担当が決める。層の分け方は [architecture.md](architecture.md)。

画面とサーバが、待たずに並行して作れるようにする。画面ごとに、呼ぶ API の URL・メソッド・送る JSON・返る JSON の例を書く。

- タスク：C2（Issue #6）。項目の名前は、DB 設計（C1・Issue #5・PR #66 の `docs/db.md`）の列名に合わせた。
- **例の JSON は、そのまま画面のモック（F0）に使える**ように、全体で同じサンプル（`src/samples/reservation-app/`＝会議室の予約アプリ・目印 10 個）にそろえてある。
- まだ決まっていないことは、最後の「決まっていないこと」にまとめた。本文では **（未決）** と書く。

## 例の JSON の置き場所
- 出力の例は `src/resources/api-examples/<リソース>/<名前>.json` に置き、ここからリンクする（画面のモックとバックのテストが同じファイルを読むため）。
- JSON の形を変えるときは、このファイル・例の JSON・Resource・テストを同じ PR で直す。
- テストは `assertMatchesApiExample('<リソース>/<名前>', $response)` で、キーと型だけを比べる（値は比べない）。この仕組みは PR #57 で用意している。入るまでは [architecture.md](architecture.md) の2章のとおり、各テストで `assertJsonStructure` などを使う。
- 例の `null` は「`null` だけ」の意味になる（PR #57 の形チェックの決まり）。そのため、例は次の形で書いた。
  - 文字の項目は、値が無いときも `null` にせず、空文字 `""` で返す（1章）。`null` になるのは、日時と、指す先が無いときの ID と、入れ子のオブジェクトと、1章の「値が無いとき」に挙げた項目。
  - 1件を返す API で `null` になる項目があるものは、状態ごとに例のファイルを分けた（`show-draft`・`show-sent` など）。テストでは `assertMatchesApiExample(['questions/show', 'questions/show-sent', 'questions/show-draft'], $response)` のように、ありうる形を全部渡す。
  - 一覧の例には、`null` の要素と、値が入った要素を並べた。仮置きの一覧の例（`karis/index.json`）は目印の仮置きだけで、候補採用の行は無い。
  - 空になりうる配列（`warnings`・`options` など）も、形を確かめる例には1件以上入れた（例が `[]` だと、レスポンスも `[]` のときしか通らないため）。`imports/store.json` の `warnings` だけは `[]` のまま（受け付けた直後は必ず空。形は `imports/show.json` にある）。

| 例のファイル | 使う API |
|---|---|
| [`auth/me.json`](../src/resources/api-examples/auth/me.json) | 4-4 ログイン中の人 |
| [`projects/index.json`](../src/resources/api-examples/projects/index.json) | 5-1 プロジェクトの一覧 |
| [`projects/show.json`](../src/resources/api-examples/projects/show.json) | 5-3 詳細（取り込んだ後） |
| [`projects/show-not-imported.json`](../src/resources/api-examples/projects/show-not-imported.json) | 5-2 作る・5-3 詳細（まだ取り込んでいない） |
| [`projects/answer-link.json`](../src/resources/api-examples/projects/answer-link.json) | 5-8 お客様用の回答リンクを作り直す |
| [`projects/structure-map.json`](../src/resources/api-examples/projects/structure-map.json) | 5-9 プロジェクト全体のコード構造マップ（生成済み `succeeded`） |
| [`projects/structure-map-not-imported.json`](../src/resources/api-examples/projects/structure-map-not-imported.json) | 5-9 プロジェクト全体のコード構造マップ（未取込み `not_imported`） |
| [`projects/structure-map-a1-input.json`](../src/resources/api-examples/projects/structure-map-a1-input.json) | 5-10 候補に対する構造化 A1 入力（読取り専用） |
| [`precedents/index.json`](../src/resources/api-examples/precedents/index.json) | 5-11 確認方法の参考事例一覧 |
| [`precedents/match.json`](../src/resources/api-examples/precedents/match.json) | 5-11 他プロジェクトの共有事例との照合 |
| [`members/store.json`](../src/resources/api-examples/members/store.json) | 5-4 メンバーを足す |
| [`imports/store.json`](../src/resources/api-examples/imports/store.json) | 5-5 取り込む（受け付けた直後） |
| [`imports/index.json`](../src/resources/api-examples/imports/index.json) | 5-6 取込みの履歴 |
| [`imports/show.json`](../src/resources/api-examples/imports/show.json) | 5-7 取込みの結果 |
| [`karis/index.json`](../src/resources/api-examples/karis/index.json) | 6-1 仮置きの一覧 |
| [`karis/show.json`](../src/resources/api-examples/karis/show.json) | 6-2 詳細・6-3 理由を直す・6-4 修正済みにする・取り消す（場所あり・回答あり） |
| [`karis/show-unanswered.json`](../src/resources/api-examples/karis/show-unanswered.json) | 6-2 詳細（場所あり・未回答） |
| [`karis/show-no-location.json`](../src/resources/api-examples/karis/show-no-location.json) | 6-2〜6-4 詳細（場所記録なし、`impact_guide: null`） |
| [`karis/adopt.json`](../src/resources/api-examples/karis/adopt.json) | 5-12 候補を採用した直後・6-2 詳細（候補採用・未照合） |
| [`karis/reconcile1.json`](../src/resources/api-examples/karis/reconcile1.json)・[`reconcile2.json`](../src/resources/api-examples/karis/reconcile2.json)・[`reconcile3.json`](../src/resources/api-examples/karis/reconcile3.json) | 6-2 詳細（候補採用・再取込みで照合した後） |
| [`karis/graph.json`](../src/resources/api-examples/karis/graph.json) | 6-5 コード構造グラフ（生成済み・照合済み `linked`） |
| [`karis/graph-ambiguous.json`](../src/resources/api-examples/karis/graph-ambiguous.json) | 6-5 コード構造グラフ（生成済み・複数候補 `ambiguous`） |
| [`karis/graph-unmatched.json`](../src/resources/api-examples/karis/graph-unmatched.json) | 6-5 コード構造グラフ（生成済み・照合失敗 `unmatched`／対象外 `out_of_scope`） |
| [`karis/graph-link-pending.json`](../src/resources/api-examples/karis/graph-link-pending.json) | 6-5 コード構造グラフ（生成済み・照合未実施 `link: null`） |
| [`karis/graph-not-generated.json`](../src/resources/api-examples/karis/graph-not-generated.json) | 6-5 コード構造グラフ（未生成 `not_generated`） |
| [`karis/graph-processing.json`](../src/resources/api-examples/karis/graph-processing.json) | 6-5 コード構造グラフ（解析中 `processing`） |
| [`karis/graph-failed.json`](../src/resources/api-examples/karis/graph-failed.json) | 6-5 コード構造グラフ（生成失敗 `failed`） |
| [`questions/show-draft.json`](../src/resources/api-examples/questions/show-draft.json) | 7-1 AI で作る・7-2 手で書く・7-3 下書きを直す・7-5 詳細（送る前） |
| [`questions/show-sent.json`](../src/resources/api-examples/questions/show-sent.json) | 7-5 詳細（送った後）・7-6 取り下げる |
| [`questions/show.json`](../src/resources/api-examples/questions/show.json) | 7-5 詳細（回答の後） |
| [`questions/send.json`](../src/resources/api-examples/questions/send.json) | 7-4 送る |
| [`questions/generate-failed.json`](../src/resources/api-examples/questions/generate-failed.json) | 7-1 AI で作れなかったとき（503） |
| [`answer/show.json`](../src/resources/api-examples/answer/show.json) | 8-1 質問を見る |
| [`answer/store.json`](../src/resources/api-examples/answer/store.json) | 8-2 回答する |

## 目次
1. 共通の決まり
2. 状態の一覧
3. 画面と API の対応表
4. ログイン（F1・B1）
5. プロジェクトと取込み（F2・B2・K2）
6. 仮置き（F3・F4・B3）
7. 質問（F4・F5・B4・A2）
8. お客様の回答（F6・B5・B6）
9. 決まっていないこと
10. 変更の履歴

---

## 1. 共通の決まり

| 項目 | 決まり |
|---|---|
| URL の頭 | `/api`（例：`/api/projects`）。お客様の回答フォームも `/api/answer` |
| 送る・返す形 | JSON。リクエストに `Accept: application/json` を付ける |
| 項目名 | スネークケース（`created_at`）。DB に同じ意味の列があるものは、列名と同じにする |
| 日時 | ISO 8601・日本時間（`2026-12-08T10:00:00+09:00`）。Laravel の既定（`2026-12-08T01:00:00.000000Z`）と形が違うので、Resource で `->toIso8601String()` を使い、`config/app.php` の `timezone` を `Asia/Tokyo` にする |
| 値が無いとき | 文字の項目は空文字 `""`。日時と、入れ子のオブジェクトは `null`。ID は、指す先が無いときは `null`（例：G5 #121 のグラフで、候補が複数あるときの `center`）。件数は、途中や失敗で数え終わっていないときも `0`（5-7 の `marker_count` など）。ただし、次の項目は `null` になる：仮置きの履歴の最初の行の `from_status`（前の状態が無い）、仮置きの `source_commit_sha`・`reconcile_*`・`impact_guide` の中（6-1・6-2）、質問の `decision_spec` の中の `provisional_value`・`context_hash`（7-1・7-5）、5-9 の構造マップ・5-10 の A1 入力・5-11 の参考事例の一部（5-9 と 5-10 では、件数・行番号・配列も `null` になることがある。5-11 では、訂正履歴の配列 `role_correction_history` が、役割を一度も訂正していないと `null`。例の JSON を見る） |
| 並び順 | 一覧は、決まりが無ければ新しい順（作った日時の降順）。違うものは各 API に書く |
| ID | 整数（指す先が無いときは `null`。上の「値が無いとき」） |
| 返す形 | 1件でも一覧でも `{ "data": ... }` で包む（Laravel の API Resource の形）。一覧に添える情報は `meta` に入れる（6-1）。一覧はページ分けしない（数十件の想定） |
| ログイン | GitHub でログインする（4章）。ログインした後は Laravel Sanctum の SPA 認証（クッキー）。お客様の回答フォームだけはログインなし（8章） |
| 権限 | 開発者は、自分がメンバーのプロジェクトだけ見られる・変えられる。URL にプロジェクトが無い API（`/api/karis/{kari}`・`/api/karis/{kari}/graph`・`/api/questions/{question}`・`/api/imports/{import}`）は、親のプロジェクトをたどってメンバーか確かめ、違えば 403。メンバーの中に役割の違いは無い（DB の `project_user` は役割を持たない）。「メンバーを足す」（5-4）も、メンバーなら誰でもできる（2026-12-08 の決定）。メンバーか確かめる仕組み（Policy）は、認証と同じ担当A が作る |

### エラーの返し方

| 状態コード | いつ | 返る JSON |
|---|---|---|
| 401 | ログインしていない | `{ "message": "Unauthenticated." }` |
| 403 | メンバーでないプロジェクトを触った | `{ "message": "This action is unauthorized." }` |
| 404 | 無い ID・無い回答用のリンク | Laravel の既定の文 |
| 409 | 今の状態ではできない（下の表） | `{ "message": "この質問は、もう送ってあります。" }` など。5-12 と、7-1・7-3・7-4 の一部は `reason` 付き（`{ "message": "...", "reason": "draft_changed" }`。下の表） |
| 410 | お客様が、もう答えられない質問に回答した（期限切れ・回答済み・取り下げ） | `{ "message": "...", "reason": "expired" }`（8-2） |
| 419 | CSRF のトークンが合わない・セッションが切れた | Laravel の既定。画面は `GET /sanctum/csrf-cookie` を取り直して1回だけやり直す |
| 422 | 入力が足りない・形が違う | Laravel の既定の形（下） |
| 429 | お客様の回答の API（8 章）を、同じ IP から 1 分に 300 回より多く呼んだ | Laravel の既定（`{ "message": "Too Many Attempts." }`）。`Retry-After` ヘッダーに、待つ秒数が入る |
| 503 | AI で質問を作れなかった（7-1） | `{ "message": "...", "ai_status": "timeout" }` |
| 503 | GitHub に問い合わせられなかった（5-4。`ai_status` は無い） | `{ "message": "GitHub と通信できませんでした。少し待ってから、もう一度追加してください。" }` |
| 503 | グラフの読取り上限を超えた（6-5。暫定ガード **（未決）**） | `{ "message": "グラフが大きすぎるため表示できません。" }` |

画面は `message` の文字ではなく、状態コード（409 と 410 は、その下の `reason`。503 は `ai_status`）で場合を分ける。409 で `reason` が無いときは、下の表の `reason` が「—」の場面。

409（今の状態ではできない）になる場面：

| API | 場面 | `reason` |
|---|---|---|
| 5-5 取込み | 同じプロジェクトの取込みが `processing` の間に、もう一度取り込んだ | — |
| 5-8 回答リンクを作り直す | 画面が見ていたリンクが、今のリンクと違う（ほかのメンバーが先に作り直した） | — |
| 5-12 候補を採用する | 最新の成功した取込みの、今のグラフの候補ではない（取り込み直した後に、前の画面の候補を採用しようとした、など） | `version_mismatch` |
| 6-4 修正済みにする・取り消す | `fixed` にするとき、仮置きが `answered` ではない。`answered` に戻すとき、仮置きが `fixed` ではない | — |
| 7-1 AI で作る・7-2 手で書く | 仮置きが `unasked` ではない（もう質問を送った・回答が来た）。7-2 は、同じ仮置きに下書きがもうあるときも | — |
| 7-1 AI で作る | 画面が見ていた下書きと、今の下書きが違う（下書きがあるかどうかが違う、も含む）。AI は呼ばない | `draft_changed` |
| 7-1 AI で作る | AI の返事を待つ間に、下書きか仮置きの情報が変わった。案は下書きに入れない | `changed_during_generation` |
| 7-3 下書きを直す・7-4 送る | 質問がもう `draft` ではない | — |
| 7-4 送る | 仮置きが `unasked` ではない（下書きがある間は `unasked` のままのはずだが、念のため確かめる） | — |
| 7-3 下書きを直す・7-4 送る | 画面が見ていた下書きと、今の下書きが違う（7-3 は `draft_version` を送ったときだけ） | `draft_changed` |
| 7-4 送る | AI の案が古い（`ai_stale` が `true`）のに、古いまま送ると確かめていない（`accept_stale` が `true` でない） | `ai_stale` |
| 7-6 取り下げる | 質問が `sent` ではない | — |

422 の形：

```json
{
  "message": "名前は必ず入力してください。",
  "errors": {
    "name": ["名前は必ず入力してください。"]
  }
}
```

画面は `errors` の項目名を見て、入力欄の下にメッセージを出す。

---

## 2. 状態の一覧

### 仮置きの状態（`kari.status`）

| 値 | 画面に出す言葉 | 意味 | 次に進むきっかけ |
|---|---|---|---|
| `unasked` | 未質問 | 仮置きはある（目印がある、または目印なし候補を採用した）が、まだお客様に聞いていない | 質問を送る（7-4） |
| `asked` | 回答待ち | 質問を送り、回答を待っている | お客様が回答する（8-2） |
| `answered` | 回答済み・未修正 | 回答は来たが、コードはまだ仮のまま | 開発者が直して「修正済み」にする（6-4）。取込みで直ったと分かれば、サーバが「修正済み」にする（5-5。X2 #44） |
| `fixed` | 修正済み | 回答どおりにコードを直した | （終わり）。押し間違い・直っていなかったときは、開発者が取り消す（6-4） |

状態の移り方（これ以外の変え方はしない）。変わるたびに、いつ・誰が・何から何へ変えたかを残す（必須条件1 履歴保持）。6-2 の `history` で返し、きっかけは `cause` に入る。

| 今の状態 | 出来事 | 次の状態 | `cause` |
|---|---|---|---|
| （無し） | 取込みで新しい番号が見つかった | `unasked` | `import` |
| （無し） | 開発者が目印なし候補を採用した（5-12） | `unasked` | `manual` |
| `unasked` | 質問を送った（7-4） | `asked` | `question_sent` |
| `asked` | お客様が回答した（8-2） | `answered` | `answered` |
| `asked` | 質問を取り下げた（7-6） | `unasked` | `question_withdrawn` |
| `answered` | 開発者が「修正済み」にした（6-4） | `fixed` | `manual` |
| `answered` | 取込みで、回答の後に仮置きの行が書き換えられ、目印も消えたと分かった（5-5。X2 #44。下の決まり） | `fixed` | `import` |
| `fixed` | 開発者が「修正済み」を取り消した（6-4） | `answered` | `manual` |

- `cause` は DB 設計（PR #66 §6）の5つ：`import`（取込みで作った・取込みで直ったと分かった）・`question_sent`（送った）・`question_withdrawn`（取り下げた）・`answered`（お客様が回答した）・`manual`（開発者の操作＝修正済みにする・取り消す・候補を採用する）。取り下げを `manual` と分けるのは、履歴で取り下げを見分けるため（2026-12-08 の決定）。

- 取込みで「修正済み」にする決まり（X2 #44。`docs/db.md` §4 の 9）：回答済みの仮置きだけを見る（候補採用の仮置きは、目印の記録が無いので、取込みでは「修正済み」にならない。GitHub に差分を聞く回数には入る）。回答した時より前の最後の取込みのコミットから、今回の取込みのコミットまでの git の差分（GitHub の compare）で、仮置きの行が消された・書き換えられていて、今回の取込みで目印ごと消えた（目印だけ消えた・要確認ではない）ときにする。`changed_by` は空で、`note` に理由が入る。今回の取込みで目印が残っている仮置きの分は、GitHub に聞かない。差分が分からないとき（GitHub に聞けなかった・ファイルの中身の差分が返らなかった・基準のコミットが今の履歴に無い〈force push の後など〉・1 回の取込みで聞く回数の上限を超えた）は、自動では変えない。違っていたら、開発者が 6-4 で取り消す。
- 質問は1往復で終わる（2026-12-07 の決定）。回答が来た仮置きに、もう一度質問を作ることは MVP ではできない。
- 1つの仮置きに、終わっていない質問（`draft`・`sent`）は1つまで。

### 仮置きの警告（`kari.warnings`）

状態とは別に、取込みの記録から計算して付ける印（K3）。1つの仮置きに複数付くことがある。何も無ければ `[]`。`fixed` の仮置きには付けない。値の一覧と判定のしかたは K3（#31）で決めた（下の表と、表の下の決まり）。並びは表の順。

| 値 | 画面に出す言葉 | 付く条件（DB 設計の「この形で答えられること」） |
|---|---|---|
| `marker_removed` | 目印が消えた | 最新の成功した取込みに、この仮置きの `marker_present` が `true` の記録が無く、下の `duplicate_code`〜`removal_unclear` の 6 つのどれにも当たらず、前の場所の近く（前後 10 行）に前と同じコードも無い。記録が無いだけでは「消えた」にしない（PR #54 の突き合わせの順） |
| `marker_only_removed` | 目印だけ消えた | 最新の成功した取込みに、`marker_present` が `false` の記録がある（コードは前と同じ） |
| `snippet_changed` | コードが変わった | 前回と最新の取込みで、すぐ下の1行（抜粋）が違う |
| `duplicate_code` | 目印の番号が重複 | 最新の成功した取込みで、同じ番号の目印が2か所以上にある |
| `no_snippet` | 目印の下にコードがない | 最新の成功した取込みの警告に、この番号の `no_snippet` がある |
| `invalid_format` | 目印の書き方が違う | 最新の成功した取込みの警告に、この番号（`code`）の付いた `invalid_format` がある |
| `unreadable_file` | ファイルを読めない | 前回の場所のファイルが、最新の成功した取込みの警告で `unreadable_file` になっている。`/` で終わる `file`（読めないフォルダ）は、そのフォルダの下のファイルがすべて当たる（`docs/marker.md` 6章「前回の取り込みとの突き合わせ」の 1）。目印があるか分からないので、消えた・移った・変わったを決めない |
| `unsupported_file` | 読めない種類のファイルに目印がある | 最新の成功した取込みで、この仮置きの `marker_present` が `true` の記録が無く、警告にこの番号（`code`）の付いた `unsupported_file` がある。読める場所に目印があれば付けない（#212） |
| `removal_unclear` | 目印の場所が分からない | 最新の成功した取込みの警告（`imports.warnings`）に、この番号の `removal_unclear` がある。K2 が、目印が見つからず、前と同じコードの行が前の場所の近く（前後 10 行）に2か所以上あったときに足す（PR #66 §4 の 4） |

K3 で決めたこと（#31）：

- 候補採用の仮置き（`source_type` が `candidate_adopted`。5-12）には、もともと目印が無いので、`marker_removed`・`marker_only_removed`・`snippet_changed` は付けない。再取込みの結果は `reconcile_status`（6-2）で見る。
- 「最新」はプロジェクトの最後に成功した取込み。「前回」は、最新より前で、この仮置きの場所が最後に記録された取込み（`docs/marker.md` 6 章）。
- `marker_removed` は、前回の記録があるときだけ付ける。一度も場所の記録が無い仮置き（警告にだけ出てきた番号）には付けない。
- `snippet_changed` は、最新の場所の抜粋のハッシュが、前回のどれとも違うときに付ける。前回 2 か所（`duplicate_code`）で今回 1 か所に戻り、残った方が前回のどちらかと同じなら付けない。
- 取込みがまだ1回も成功していないプロジェクトの仮置きには、何も付けない。
- `warning_count`（5-1）は、この警告が1つ以上ある仮置きの数（`fixed` は数えない）。

画面は、状態と組み合わせて出し分ける。

- `unasked`・`asked` に `marker_removed`・`marker_only_removed` が付いた → 「目印が消えています。」と、目印を書き直すことを出す。直す場所が分からなくなるので、強く出す。
- `asked` に `snippet_changed` が付いた → 送った質問と合っているかを確かめてもらう。
- `answered` に `marker_removed`・`marker_only_removed`・`snippet_changed` が付いた → 直した後かもしれない。「修正済みにする」（6-4）を勧める（git の差分で直ったと分かったものは、取込みで `fixed` になっているので、ここには残らない。X2）。
- 「要確認」の6つ（`duplicate_code`・`no_snippet`・`invalid_format`・`unreadable_file`・`unsupported_file`・`removal_unclear`）が付いた仮置きは、消えた・移った・変わったの判定をしない。正常な目印が1か所あっても、要確認を先にする（PR #54 の突き合わせの順。`unsupported_file` だけは、正常な目印があれば付かない）。要確認の理由が2つ以上あるときは全部付ける。画面は「コードを確認してください」と出す。
- 「回答済みなのに未修正」は、状態の `answered` で分かるので警告にはしない。

### 質問の状態（`question.status`）

| 値 | 画面に出す言葉 | 意味 |
|---|---|---|
| `draft` | 下書き | AI の案、または手で書いた文を、確認・編集している。まだ送っていない |
| `sent` | 回答待ち | 送った（お客様の回答フォームに出る） |
| `closed` | 回答済み・取り下げ | 終わった。`answer` が `null` でなければ「回答済み」、`null` なら「取り下げ」と出す（`answer` を返さない一覧（6-1）では、仮置きの状態が `unasked` なら「取り下げ」） |

### 取込みの状態（`import.status`）

| 値 | 意味 |
|---|---|
| `processing` | 取り込んでいる途中 |
| `succeeded` | 終わった |
| `failed` | 失敗した |

### コード構造グラフの生成状態（`data.status`）

仮置きのコード構造グラフ（6-5）の生成状態。取込みの状態と同じく、どの状態でも HTTP 200 で返す。

| 値 | 画面に出す言葉 | 意味 |
|---|---|---|
| `not_generated` | この取り込みのグラフは、まだありません。 | この取込み版の公開可能なグラフがまだ無い（`snapshot` は `null`） |
| `processing` | グラフを作っています… | この取込み版のグラフを生成している途中 |
| `failed` | グラフを作れませんでした。 | グラフの生成に失敗した（仮置きがあるファイルが、対象外か、読み取れなかったかが分かる時は、`error_message` をその理由の文にする。通信エラーの 4xx/5xx とは分ける） |
| `succeeded` | なし（グラフを出す。`link` が `null` なら「この仮置きがグラフのどこに当たるかは、まだ調べていません。」） | 公開可能なグラフがある。仮置きとの照合が未実施なら `link` は `null`、実施済みなら `link.status`（`linked`・`ambiguous`・`unmatched`・`out_of_scope`）で区別する |

---

## 3. 画面と API の対応表

画面は `docs/wireframes/` の紙芝居、作る人は Issue の担当ラベルに合わせた。

| 画面 | 画面の Issue | 使う API | API の Issue |
|---|---|---|---|
| ログイン | F1 #14 | `GET /auth/github`・`GET /auth/github/callback`（`/api` ではない）・`POST /api/logout`・`GET /api/me` | B1 #20 |
| プロジェクト一覧・作成 | F2 #15 | `GET /api/projects`・`POST /api/projects`・`GET /api/projects/{project}`・`POST /api/projects/{project}/members` | B2 #21 |
| 〃（お客様用の回答リンク） | #232 | `GET /api/projects/{project}`・`POST /api/projects/{project}/answer-link` | #231 |
| 〃（取込み・もう一度取り込む） | F2 #15 | `POST /api/projects/{project}/imports`・`GET /api/projects/{project}/imports`・`GET /api/imports/{import}` | K2 #30 |
| 仮置き一覧 | F3 #16 | `GET /api/projects/{project}/karis` | B3 #22・K3 #31 |
| 仮置き詳細 | F4 #17 | `GET /api/karis/{kari}`・`PATCH /api/karis/{kari}`・`PATCH /api/karis/{kari}/status` | B3 #22 |
| 〃（質問を手で書く・直す・送る） | F4 #17 | `POST /api/karis/{kari}/questions`・`PATCH /api/questions/{question}`・`POST /api/questions/{question}/send` | B4 #23・B6 #25 |
| 〃（AI で質問を作る） | A2 #32 | `POST /api/karis/{kari}/questions/generate` | A1 #28 |
| 質問詳細 | F5 #18 | `GET /api/questions/{question}`・`POST /api/questions/{question}/close` | B4 #23・B6 #25 |
| お客様の回答フォーム | F6 #19 | `GET /api/answer`・`POST /api/answer/questions/{question}` | B5 #24・B6 #25・#231・#244 |
| コード構造グラフ | F4 #17（部品は G5 #39） | `GET /api/karis/{kari}/graph` | G5 #39 |
| コード構造マップ（全体） | `StructureMapPage.vue` | `GET /api/projects/{project}/structure-map` | PR #218（G3/G5） |
| 候補の構造化 A1 入力 | — | `GET /api/projects/{project}/structure-map/candidates/{candidate}/a1-input` | PR-A（G3統合候補・根拠照合） |
| 参考事例・役割推定・評価・訂正 | `StructureMapPage.vue` | `GET /api/projects/{project}/precedents`・`GET / POST /api/projects/{project}/structure-map/candidates/{candidate}/precedents`・`PATCH /api/projects/{project}/precedents/{precedent}` | PR-B（構造認識・事例学習） |
| 候補採用（目印なし → 既存 KARI） | `StructureMapPage.vue` / `KarisPage.vue` / `KariDetail.vue` | `POST /api/projects/{project}/structure-map/candidates/{candidate}/adopt` | PR-C（候補採用・再取込み照合） |

---

## 4. ログイン（F1・B1）

**ログインは GitHub だけ**（2026-12-08 の決定。DB 設計 PR #66 §7）。パスワードのログイン・新規登録・パスワード再設定の画面と API は作らない。ログインしたときに受け取った GitHub のトークンで、取込み（5-5）がリポジトリを読む。

画面は `http://localhost:8080` から Laravel が配る（画面と API が同じアドレス。5173 は Vite が部品を配るだけ）。そのうえで：

- ログインは、ブラウザが GitHub の画面へ移って戻ってくる流れなので、4-1・4-2 は `/api` ではない web のルート（`routes/web.php`）。JSON は返さない。
- 戻ってきた後は、セッションのクッキーでログインした状態になる。そのあとの API は、同じクッキーを付けて呼ぶ（axios なら `withCredentials: true` と `withXSRFToken: true`）。POST などの前に、1回 `GET /sanctum/csrf-cookie` を呼んでクッキーを受け取る。
- サーバ側で要る設定（B1）：`bootstrap/app.php` の `$middleware->statefulApi()`、`.env` の `SANCTUM_STATEFUL_DOMAINS=localhost:8080`、GitHub の OAuth App の ID と秘密の値（Laravel Socialite を使う想定。DB 設計 §7）。
- 公開先（Laravel Cloud）では、`SANCTUM_STATEFUL_DOMAINS` を公開先のアドレスにする。
- GitHub の OAuth App は、手元用と公開用の 2 つを作る（作り方と値を入れる所は `docs/deploy.md`）。
- OAuth の権限（scope）は `repo` と `user:email`（2026-12-09 の決定。B1 #20）。`repo` は非公開のリポジトリを読むため（5-5）、`user:email` は確かめ済みのメールを読むため。`repo` は書き込みもできる権限だが、このトークンで GitHub に書き込む処理は作らない。

### 4-1. GitHub でログインする（入口）　`GET /auth/github`

ログイン画面の「GitHub でログイン」ボタンは、このアドレスへ移るリンクにする（axios で呼ばない）。サーバは GitHub のログイン・許可の画面へ移す（302）。

### 4-2. GitHub から戻ってくる　`GET /auth/github/callback`

GitHub で許可すると、ブラウザがここに戻ってくる。画面からは呼ばない。

- 初めての人は `users` を作り、2回目からは `github_id` で同じ人を探す。`name`・`email`・`github_login` は、ログインのたびに GitHub の値で上書きする（DB 設計 §7）。
  - GitHub の名前（表示名）が空の人は、`name` に `github_login` を入れる。
  - 確かめ済みのメールが 1 つも無い人は、`email` が空になる（DB では NULL、API では `""`）。
- ログインした状態にして、プロジェクト一覧（`/projects`）へ移す（302）。
- 許可しなかった・失敗したときは、ログイン画面（`/login?error=github`）へ移す。画面は `error` があれば「GitHub でログインできませんでした」と出す。

### 4-3. ログアウト　`POST /api/logout`

返る（204）：本文なし。

### 4-4. ログイン中の人　`GET /api/me`

返る（200）：例＝[`auth/me.json`](../src/resources/api-examples/auth/me.json)。ログインしていなければ 401。画面を開いたときに、ログイン画面へ戻すかを決めるのに使う。

- `github_login`：GitHub のユーザー名。GitHub のトークン（`github_token`）は、どの API でも返さない。

---

## 5. プロジェクトと取込み（F2・B2・K2）

### 5-1. プロジェクトの一覧　`GET /api/projects`

自分がメンバーのプロジェクトだけ返す。

返る（200）：例＝[`projects/index.json`](../src/resources/api-examples/projects/index.json)。2件目は、取込み元の URL も取込みもまだ無いプロジェクト。

- `description`：プロジェクトの説明。一覧のカードに出す。無ければ `""`（2026-12-08 の決定）。
- `repository_url`：取込み元の GitHub の URL。まだ無ければ `""`。
- `created_by`：作った人（記録として残す）。作った人もメンバーに入る。
- `kari_counts`：状態ごとの仮置きの数。一覧のカードに出す。
- `warning_count`：警告が1つ以上ある仮置きの数。
- `last_imported_at`：最後に成功した取込みの日時。まだ無ければ `null`。画面は、古ければ目立たせる（何日で「古い」とするかは F2 で決める）。

### 5-2. プロジェクトを作る　`POST /api/projects`

送る：
```json
{
  "name": "会議室の予約アプリ",
  "description": "社内の会議室を、空いている時間から予約するアプリ",
  "repository_url": "https://github.com/example/reservation-app"
}
```

返る（201）：5-3 の、まだ取り込んでいない形（`members` は作った人だけ）。例＝[`projects/show-not-imported.json`](../src/resources/api-examples/projects/show-not-imported.json)。`description` と `repository_url` は省いてよい（省くと `""`。`repository_url` は 5-5 で取り込むときに入れられる）。お客様用の回答リンク（`answer_url`）も、このときに作る。

### 5-3. プロジェクトの詳細　`GET /api/projects/{project}`

返る（200）：5-1 の1件分に `answer_url` と `members` を足した形。例＝[`projects/show.json`](../src/resources/api-examples/projects/show.json)（取り込んだ後）・[`projects/show-not-imported.json`](../src/resources/api-examples/projects/show-not-imported.json)（まだ取り込んでいない＝`last_imported_at` が `null`）。

- `answer_url`：お客様用の回答リンク（8 章）。プロジェクトに 1 つで、5-8 で作り直すまで変わらない。サーバの `APP_KEY` が変わって読めなくなったときは `""`（5-8 で作り直せば、また見られる）。一覧（5-1）には入れない。まだ無いプロジェクト（本番の切り替え中に前の版が作ったもの）は、この API を呼んだときに作る。
- `members`：メンバー（`id`・`name`・`email`・`github_login`）。作った人も入る。確かめ済みのメールが無い人は `email` が `""`（4-2）。

プロジェクトを消す API は作らない（2026-12-07 の決定。MVP ではプロジェクトを消せない）。

### 5-4. メンバーを足す　`POST /api/projects/{project}/members`

一度 GitHub でログインしたことがある開発者を、GitHub のユーザー名かメールアドレスで足す。そのプロジェクトのメンバーなら誰でも足せる（2026-12-08 の決定）。

送る（どちらか1つ）：
```json
{ "github_login": "hanako-dev" }
```
```json
{ "email": "hanako@example.com" }
```

返る（201）：例＝[`members/store.json`](../src/resources/api-examples/members/store.json)（足した人）

- 両方送った・どちらも無いときは 422。
- 見つからない（まだ一度も GitHub でログインしていない）・もうメンバーの人は 422（送った方の項目名で `errors.github_login` か `errors.email`）。画面は、返った文をそのまま出す。
- `github_login` で足すときは、DB の `users.github_login` では探さない。GitHub に、その名前の今の持ち主を聞き（`GET /users/{名前}`。足す人が GitHub でログインしたときのトークンで聞く）、返ってきた `id` で `users.github_id` を探す（Issue #90）。GitHub ではユーザー名を変えられ、空いた古い名前を別の人が取れる。`users.github_login` は次にログインするまで古い名前のままなので、名前で探すと別の人に権限を渡すことがある。
  - 名前を変えた人も、今の名前で足せる。古い名前で足すと、今その名前を持っている人が足される（その人がまだ karitore にログインしていなければ 422）。
  - 大文字と小文字は区別しない（GitHub が区別せずに答えるため）。
  - 返る `github_login`・`name` は、足した人が次にログインするまで古いままのことがある（足すときには書き換えない）。
- `github_login` で足せないときの 422（`errors.github_login`）は、次の 2 つ。
  - GitHub にその名前の人がいない（組織・Bot の名前も含む。GitHub が `type` を `Organization`・`Bot` で返す名前）：「その名前の GitHub ユーザーは見つかりませんでした。ユーザー名を確認してください。」
    - `dependabot[bot]` のように `[bot]` が付く本物の Bot の名前は、GitHub に聞く前に、下の名前の形の 422（「GitHub のユーザー名は、英数字とハイフンで 39 字までです。」）になる。上の「いない」の 422 になる Bot は、名前が形に合うものだけ。
  - GitHub にはいるが、まだ一度も karitore にログインしていない：「この人は、まだこのアプリにログインしていません。先にログインしてもらってください。」
- `github_login` が GitHub のユーザー名の形（英数字とハイフン、39 字まで）でなければ、GitHub に聞かずに 422（`errors.github_login`）。
- GitHub に問い合わせられない（障害・回数の上限・つながらない）ときは、足さずに 503（`{ "message": "..." }`）。少し待てば足せるので、422 とは分ける。
  - GitHub が 200 で答えても、返事の形が読めない（`id` が正の整数でない・`type` が無いか、`User`・`Organization`・`Bot` のどれでもない）ときも 503。`id` が読めないときは、`type` によらず 503（`Organization`・`Bot` でも 422 にしない）。知らない `type` を「いない」（422）にすると、GitHub の返事が変わったときに、いる人を断ってしまうため。
- メールは GitHub の主なメールアドレス（DB 設計 §7）。GitHub で公開していないメールでも、本人がログインしていれば探せる。
- 限界：メールで足すときは、その人がログインしたときに保存したメールで探す（今のメールは GitHub に聞けない）。ログインした後に GitHub でメールを変えた人は、次にログインするまで古いメールで見つかる。
- 確かめ済みのメールが無い人（`email` が `""`、4-2）は、メールでは探せない。GitHub のユーザー名で足す。

### 5-5. コードを取り込む　`POST /api/projects/{project}/imports`

お客様のプロジェクトのコードを読み、目印（`KARI(Q-001)` など）を探して DB に反映する（読み取りは K1、反映は K2）。同じプロジェクトを何度も取り込む前提で、「もう一度取り込む」ボタンも同じ API を呼ぶ。時間がかかるので、すぐに 202 を返し、結果は 5-7 で見る。

取込みは、GitHub の URL から GitHub API でコードを読む（2026-12-08 のチーム MTG で決まった）。zip を予備に残すかは **（未決）**（Q1）。画面から送る物と返る物は、コードの読み方では変わらない。

- 読むときは、取り込む人（ログイン中の人＝`imported_by`）が GitHub でログインしたときのトークンを使う（4章・DB 設計 §7）。**画面でトークンを入れる欄は作らない**。
- 取り込む人がリポジトリを読めないときは、取込みが `failed` になり、`error_message` に理由が入る（5-7）。公開リポジトリは、トークンが無くても読める。
- 取り込むブランチは、MVP ではリポジトリの既定のブランチ。
- 回答済みの仮置きは、git の差分で直ったと分かれば `fixed` にする（2章の決まり。X2 #44）。差分は取り込む人のトークンで GitHub に聞き、聞けなくても取込みは失敗にしない。

- GitHub の URL から取り込む場合：送るものなし。プロジェクトの `repository_url` から取り込む。`repository_url` を送ると、プロジェクトの `repository_url` をその値に書き換えてから取り込む。
  ```json
  { "repository_url": "https://github.com/example/reservation-app" }
  ```
  プロジェクトにも、送った物にも URL が無ければ 422（`errors.repository_url`）。
- zip を送る場合：`multipart/form-data` で `file` に zip を入れる。zip を予備に残すか（Q1）が決まるまでは、`file` を送ると 422（`errors.file`）にする（K2 #30。黙って URL から取り込まないように）。
- GitHub の URL は `https://github.com/持ち主/名前`（末尾の `.git`・`/` は付いていてもよい）。ほかの形は 422（`errors.repository_url`）。
- 取込みはキューのジョブで動く。15 分たっても `processing` のままの取込みは、ジョブが止まったとみなして、次に取り込むときに `failed` にする（ずっと 409 にならないように）。

返る（202）：例＝[`imports/store.json`](../src/resources/api-examples/imports/store.json)（`status` が `processing`）

### 5-6. 取込みの履歴　`GET /api/projects/{project}/imports`

返る（200）：5-7 の形の一覧（新しい順）。例＝[`imports/index.json`](../src/resources/api-examples/imports/index.json)（途中・終わった2件・失敗した1件）。

### 5-7. 取込みの結果　`GET /api/imports/{import}`

画面は、`status` が `processing` でなくなるまで2秒ごとに呼ぶ。

返る（200）：例＝[`imports/show.json`](../src/resources/api-examples/imports/show.json)。途中・失敗も同じ形（[`imports/store.json`](../src/resources/api-examples/imports/store.json)）。

- `source_type`：`git`（GitHub の URL から。GitHub API で読んだときも `git`＝DB 設計の `imports.source_type` の値）か `zip`。`source`：URL かファイル名。`commit_sha`：GitHub から読んだコミット。GitHub からコードを読み終えた（zip を受け取って展開した）後に取込みが失敗しても残る（どのコミットで失敗したかが分かるように。K2 #113）。`zip` のときと、GitHub からコードを読み終える（zip を受け取って展開する）前に失敗したとき、時間切れで失敗にしたときは `""`。
- `marker_count`：その回に見つかった目印の数。`new_kari_count`：その回に初めて見つかった番号（新しく作った仮置き）の数。その回の候補を採用した仮置き（5-12）も数えるので、後から増えることがある。`fixed_kari_count`：その回に、取込みで「修正済み」になった仮置きの数（後で取り消しても減らない）。途中・失敗は 0。
- `warnings`：読み取りの警告（DB の `imports.warnings`）。形は `docs/marker.md`（PR #54）の「警告」と同じ（`type`・`file`・`line`。`code` は、番号が読めた警告にだけ付く）。並びもそのまま（`file` の順・同じファイルの中は `line` の順）。K1 の `invalid_format`・`no_snippet`・`duplicate_code`・`unreadable_file`・`unsupported_file` と、K2 が足す `removal_unclear`（`code`・`file`・`line` 付き）が入る（DB 設計 §4 の 6）。`unsupported_file` は、1 つのファイルで同じ番号につき 1 つだけ入る。この警告だけでは仮置きを作らない（#212）。画面は、プロジェクトの画面に「書式に合わない目印があります」のように出す。
- `error_message`：失敗した理由（画面にそのまま出す文。DB の `imports.error_message`）。失敗でなければ `""`。

### 5-8. お客様用の回答リンクを作り直す　`POST /api/projects/{project}/answer-link`

リンクを、見せてはいけない人に渡してしまったときに使う。メンバーでなければ 403。

送る：`{ "answer_url": "（5-3 で受け取った値そのまま。`""` のときは `""`）" }`。画面が見ていたリンクで、省くと 422。今のリンクと違えば、作り直さずに 409（ほかのメンバーが作ったばかりのリンクを止めないため）。

返る（200）：新しいリンク。例＝[`projects/answer-link.json`](../src/resources/api-examples/projects/answer-link.json)。前のリンクは、この時から 404 になる。質問・期限・回答は変わらず、新しいリンクで続きに答えられる。

画面がすること：

- 前のリンクが使えなくなることを確かめてから呼ぶ。呼ぶ前に始まっていた 5-3 の返事が後から届いても、前のリンクに戻さない。
- 失敗したとき（409・返事が届かなかったときも）は、5-3 を呼び直して今のリンクを出す。返事だけが届かず、作り直せていることもあるため。
- リンクをコピーするときは、5-3 を呼んで今のリンクか確かめ、違えば「コピーしました」と出さずに、新しいリンクに替える。

### 5-9. プロジェクト全体のコード構造マップ　`GET /api/projects/{project}/structure-map`

保存済みの構造グラフ（`graph_runs` / `graph_nodes` / `graph_edges` / `graph_kari_links`）と G7 検証済み候補（`graph_review_candidates`）を読み取り専用で返す。表示ごとのソース再解析は行わない（`source_parsed_on_read: false`）。既存の 6-5 部分グラフ API（`GET /api/karis/{kari}/graph`）は変更せず維持する。

- 権限：プロジェクトのメンバーのみ（`ProjectPolicy::view`。未ログインは 401、非メンバーは 403、存在しないプロジェクトは 404）。
- クエリパラメータ：
  - `import_id`（任意）：正の整数。過去版を明示的に表示するときだけ指定する。省略時は最新の取込み版を返す。不正な値や他プロジェクトの `import_id` は 422（`errors.import_id`）。
- 返る（200）：
  - 生成済み（`analysis_status: "succeeded"`）：[`projects/structure-map.json`](../src/resources/api-examples/projects/structure-map.json)
  - 未取込み（`analysis_status: "not_imported"`）：[`projects/structure-map-not-imported.json`](../src/resources/api-examples/projects/structure-map-not-imported.json)
  - 処理中・生成失敗・未生成（`processing` / `failed` / `not_generated`）：いずれも HTTP 200 で `nodes: []`・`edges: []`・`karis: null`・`candidates: null` を返し、旧版を最新版として返さない（fail-closed）。
- 主な仕様：
  - **未解析と 0 件の区別**：`candidate_scan.status` が `"not_analyzed"` のとき `candidates` と `counts.candidate_*` は `null`。解析済みで 0 件のときだけ `[]` / `0` を返す。
  - **出現単位の識別**：既知 KARI は `location_id` で一意に区別する（同一 `code` が複数箇所にあっても別出現として保持）。G3 候補は `start_offset` / `end_offset` / `operator` / `side` ごとに元位置を保持する。
  - **G7 検証済み候補の扱い**：`g7_verified = true` の候補のみ `candidates` に含め、未通過分は `counts.g7_rejected_count` に分離計上する。`counts_as_new = true` は「既存 KARI の目印直後の 1 行と照合して未リンクの比較候補」を意味し、新規仮置き確定ではない（例：C4 の `CLOSE_HOUR` は `Q-002` の説明「9 時〜18 時」に含まれる関連定数であり、新規仮置きの実例ではない）。
  - **ノード型**：`FILE` / `CLASS` / `FUNCTION` / `METHOD`。`FUNCTION` の `displayName` は `<関数名>()`。複数クラス・トップレベル関数のみのファイルも全ノードを返す。
  - **G8 逆方向影響可能性（`backward_impact`）**：各 `nodes[]` と `karis[]` に、既存 `App\MosaicCode\Graph\Traversal\GraphExplorer` を保存済みグラフへ適用した逆方向 `CALLS` 到達性結果を付与する。`call_direction: "caller_to_callee"`（呼出方向：呼出元 → 呼出先）と `impact_direction: "callee_to_caller"`（影響方向：被呼出側変更 → 呼出元）を明示的に分離する。
  - **`Q-004` → `Q-005`（C4 例）**：`CancellationPolicy::fee()` が `$this->canCancel()` を呼ぶため、`CALLS` 辺は `fee() → canCancel()`。`Q-004`（`canCancel()`）の `backward_impact.impacted_karis` には `Q-005`（`fee()`, `depth: 1`）が含まれる。
  - **PR-A 拡張（G3 統合候補・根拠文書照合）**：`candidates[]` に由来・経由変数・比較式・根拠状態（`db_id` / `match_kind` / `origin_info` / `via` / `comparison` / `evidence_status` / `uncertainty_reason` / `evidence_match`）を追加した。`declared_context` と `counts.candidate_by_kind`・`counts.candidate_by_assessment` も返す。設定ファイルの由来確認（`config_origin_check`）は G7 の PHP コード位置検証とは独立して扱う。既定の解析範囲は `#218` と同じく **`app/*.php`** のまま維持し、階層付き `app/**/*.php` は `GRAPH_ALLOW_NESTED_APP_PHP=true`（`config('graph.allow_nested_app_php')`）のオプトインで有効化する。

### 5-10. 候補の構造化 A1 入力　`GET /api/projects/{project}/structure-map/candidates/{candidate}/a1-input`

指定した G7 検証済み候補（`graph_review_candidates.id`）について、同一取込み版の根拠文書（`import_evidence_documents`）と保存済みグラフの呼出関係から構造化 A1 入力 JSON を返す。**読取り専用であり、外部 AI API は呼び出さず、候補を自動確定しない（`external_ai_called: false`・`auto_confirmed: false`）。**

- 権限：プロジェクトのメンバーのみ（`ProjectPolicy::view`。未ログインは 401、非メンバーは 403、存在しないプロジェクトは 404）。
- 対象候補がこのプロジェクトに属さない場合、または G7 検証未通過の場合は 422（`errors.candidate`）。
- 返る（200）：[`projects/structure-map-a1-input.json`](../src/resources/api-examples/projects/structure-map-a1-input.json)
- `reference_precedents.status` は照合結果に応じて `matched` / `no_match` を返す。共有範囲は API 仕様 5-11 に従う。

### 5-11. 参考事例・役割推定・評価・訂正（PR-B）

確認方法のパターン（`review_precedents`）と評価履歴（`review_precedent_feedbacks`）を扱う。**自動確定・自動除外・他プロジェクトへの無断共有は行わない。**

- `GET /api/projects/{project}/precedents`（`ProjectPolicy::view`）：自プロジェクトの人の事例＋明示共有（`is_shared_pattern: true`）の人の事例を返す。人工初期教師データ（`role_source: "synthetic_pretrain"`）は既定で含めず、`GRAPH_INCLUDE_PRETRAINED_ROLES=true` または `?include_pretrained=1` を明示したときのみ含める。例＝[`precedents/index.json`](../src/resources/api-examples/precedents/index.json)
- `GET /api/projects/{project}/structure-map/candidates/{candidate}/precedents`（`ProjectPolicy::view`）：指定候補に対する類似事例・`next_checks` を返す（`facts_transferable: false` / `auto_confirmed: false` / `auto_excluded: false`）。
- `POST /api/projects/{project}/structure-map/candidates/{candidate}/precedents`（`ProjectPolicy::update`）：構造特徴と独立 3 状態（`candidate_disposition` / `spec_decision_status` / `code_reflection_status`）を保存する。人の事例の `is_shared_pattern` は**既定 `false`（プロジェクト専用）**。
- `PATCH /api/projects/{project}/precedents/{precedent}`（`ProjectPolicy::update`）：
  - `feedback`（`helpful` / `not_helpful`）：追記専用で評価履歴に保存し、3 状態・正式値には影響しない。`feedback.source_candidate_id` は省略・null 可。指定時は `graph_review_candidates → graph_runs → imports` で URL の評価元プロジェクトへの帰属を検証する。存在しない候補・別プロジェクトの候補は 422。評価・事例本体・順位補正は変わらない。
  - `value_role` 等の本体更新：所有プロジェクトの人の事例のみ許可（非所有者の共有事例編集は 403、非共有の他プロジェクト事例は 404）。役割変更時は `role_correction_history` に履歴を追記する。共有先が本体変更や訂正メモと評価を同時指定した場合は 403 で、評価も保存しない。

照合結果の `matched_precedents[].can_edit` は真偽値。閲覧中のプロジェクトが所有する人の事例だけが true。共有先と人工教師は false で、評価は可能。本体訂正は API でも 403。構造マップ・構造化 A1 入力にも同じ値を返す。[照合例](../src/resources/api-examples/precedents/match.json) の `query_structure` は照合元の候補、`recent_history` は評価元自身の履歴であり、共有元の情報は含まない。

一覧・登録（201）・更新の `data` は同じ許可リストを使う。一覧だけが配列。`visibility` は URL のプロジェクトを基準に `own` / `shared` / `synthetic` を区別する。

- `shared` は事例 ID、代替表示名、共有・人工フラグ、役割と構造特徴、根拠・版の関係分類、確認方法（`effective_evidence_types`、`conditions_to_verify`、`question_pattern`）、評価集計のみ。確認方法は共有されるため具体値や内部情報を記入しない。
- `own` では元タイトル、プロジェクト・元候補・作成者 ID、具体的な版と範囲、独立 3 状態、内部メモ、訂正履歴、作成・更新日時、当該プロジェクトの `feedbacks` を返す。
- `feedback_summary` の件数と順位補正は全評価を使う。`recent_history` は閲覧プロジェクト自身の直近 5 件まで。類似検索・構造マップ・構造化 A1 入力にも適用する。共有元の判断や訂正履歴は転用せず、役割推定の近傍にも代替表示名を使う。

### 5-12. 目印なし候補の明示採用　`POST /api/projects/{project}/structure-map/candidates/{candidate}/adopt`（PR-C）

開発者が G7 検証済み（`g7_verified: true` かつ `g7_outcome: "candidate"`）の目印なし候補を明示的に採用し、既存の仮置き管理・質問作成経路（`C-xxx` / `source_type: "candidate_adopted"`）へ引き渡す。**自動採用・自動送付は行わない。**

- 権限：プロジェクトのメンバーのみ（`ProjectPolicy::update`）。
- 送る：`{ "description": "仮置きの説明（必須）", "reason": "採用理由（任意）" }`（どちらも 2,000 字まで。超えると 422）
- 状態コード：
  - `201`：新規採用（`C-xxx` を採番し、`karis`・`kari_locations`・`graph_kari_links`・履歴を作成。元の `graph_review_candidates` は `overlaps_kari_code` を付与し二重計上を防止）
  - `200`：同一候補の再採用、または再取込み後の別 ID が同一案件・対象版で一意に `adopted_reconciled` と確認できた場合。既存の仮置きを返し、説明・履歴・採用時の証跡を変更しない
  - `409`（`reason: "version_mismatch"`）：最新成功取込みの公開対象グラフ以外の候補
  - `422`：別プロジェクト候補、G7 未検証候補、または `adopted_reconciled` の対応証跡が不足・不一致・複数の場合
- 6-1（`karis/index`）に `source_type`・`source_candidate_id`・`source_commit_sha`、6-2（`karis/show`）に `source_*`・`reconcile_status` / `reconcile_note` / `reconcile_import_id` / `reconcile_commit_sha`・`impact_guide`（読取り専用、`auto_code_modified: false`）を追加。それぞれの意味は 6-1・6-2 に書く。
- 5-9（`structure-map`）の各 `candidates[]` に `adopted_kari_id`（未採用は `null`）を追加。

同一の C-001 を追跡する応答例（試験用の値）。[初回採用 30](../src/resources/api-examples/karis/adopt.json) → [60 に変更](../src/resources/api-examples/karis/reconcile1.json) → [60 のまま](../src/resources/api-examples/karis/reconcile2.json) → [90 に変更](../src/resources/api-examples/karis/reconcile3.json)。採用時の `source_candidate_id`・`source_import_id`・`source_commit_sha` は固定。現行版の候補を確認できないとき、候補由来の `impact_guide` は `null`。過去の位置は履歴として扱う。

---

## 6. 仮置き（F3・F4・B3）

1つの番号（`Q-001`）の目印は、コードの中に1か所だけ（2026-12-07 の決定）。場所は取込みのたびに記録されるので、API は「その仮置きが最後に見つかった取込みの記録」を `locations` で返す。ふつうは1件。同じ番号が2か所以上にあるとき（警告 `duplicate_code`）だけ、2件以上になる。

仮置きの作られ方は2つある。どちらで作ったかは `source_type` に入る（6-1）。

- 目印：取込みのときに新しい番号（`Q-001`）が見つかったら、サーバが自動で作る。目印の番号を画面から作る API は無い（2026-12-08 の決定）。
- 候補採用：コード構造マップの目印なし候補を、開発者が画面で採用する（5-12）。番号は `C-001` から、サーバが付ける。

### 6-1. 仮置きの一覧　`GET /api/projects/{project}/karis`

絞り込み（URL の後ろに付ける・どれも省いてよい）：

| パラメータ | 例 | 意味 |
|---|---|---|
| `status` | `?status=asked,answered` | その状態のものだけ（カンマで複数） |
| `warning` | `?warning=1` | 警告が1つ以上あるものだけ |
| `q` | `?q=Q-001` | 番号か説明に、その文字を含むものだけ |

並び順は番号の文字の順。候補採用の `C-001`・`C-002`… が先で、目印の `Q-001`・`Q-002`… が後。

返る（200）：例＝[`karis/index.json`](../src/resources/api-examples/karis/index.json)（サンプルの 10 個）。

- `source_type`：仮置きの作られ方。`marker`（目印）か `candidate_adopted`（候補採用）。後から変わらない。取込みの `source_type`（5-7）とは別の物。
- `source_candidate_id`・`source_commit_sha`：採用した候補の ID と、そのときのコミット。採用したときのまま変わらない。`marker` なら `null`。
- `description`：目印のコメントに書かれた説明（`// KARI(Q-001): 予約できる時間の単位が…` の `:` の後ろ）。取込みのたびに最新に書き換わる。無ければ `""`。候補採用では、採用するときに入れた説明（5-12）で、取込みでは変わらない。
- `locations`：場所の記録（`file_path`・`line`・すぐ下の1行の `snippet`）。`line` は、目印の行ではなく、すぐ下のコードの行。`import_id` が最新の取込みより古ければ、今は見つかっていない（前に見つかった場所）。`marker_present` が `false` なら、目印は消えたがコードは同じ場所にある。抜粋のハッシュは、サーバの中で判定に使うだけなので返さない。
  - 候補採用には目印が無いので、`marker_present` はいつも `false`（消えたという意味ではない）。`line` は候補の式がある行で、`snippet` はその行（「すぐ下の1行」ではない）。最新の取込みで対応を確認できなかったときと、まだ照合していないとき（グラフを作っている途中・作れなかった）は、`import_id` が古いまま残る。そのため、候補採用では、`import_id` が古いだけで「今は見つかっていない」とは決められない。どちらかは 6-2 の `reconcile_import_id` で見分ける（`null` か、最新の成功した取込みより古ければ、まだ照合していない）。
- 長すぎる値は、保存するときに切り詰める（DB 設計 §4 の 3。K2 #113）：`description`・`snippet` は 65,535 バイト（UTF-8 の文字の途中では切らない）、`file_path` は 1,024 字。
- `latest_question`：一番新しい質問の `id` と状態。まだ質問を作っていなければ `null`。
- `first_seen_at`：初めて見つけた取込みの日時。候補採用では、採用した候補があった取込みの日時（採用した日時は 6-2 の `adopted_at`）。
- `meta.next_code`：次に使える目印の番号（`C-001` などは数えない。`Q-999` があれば、途中の番号が空いていても `""`）。画面に「次は Q-011」と出す（番号はアプリが発行しない。開発者か AI が、この番号でコードに目印を書く。2026-12-08 の決定）。

### 6-2. 仮置きの詳細　`GET /api/karis/{kari}`

返る（200）：6-1 の1件分から `latest_question` を除き、`project_id`・`reason`・`alternatives`・`questions`・`history`・`source_import_id`・`adopted_at`・`reconcile_status`・`reconcile_note`・`reconcile_import_id`・`reconcile_commit_sha`・`impact_guide` を足した形。例＝[`karis/show.json`](../src/resources/api-examples/karis/show.json)（目印）・[`karis/reconcile1.json`](../src/resources/api-examples/karis/reconcile1.json)（候補採用）

- `reason`：そう仮に決めた理由。`alternatives`：ほかの候補。どちらも文章（文字）で、画面で入力する（6-3）。まだ入れていなければ `""`。候補採用では、採用したときの `reason`（5-12）が最初に入る。外部の AI には送らない（7-1）。直すと、AI の案の下書きは古い扱い（`ai_stale`）になる（6-3）。
- `questions`：この仮置きについて作った質問（新しい順）。`answered` は回答が来たか。中身は 7-5 で見る。
- `history`：状態の変わり方（新しい順）。`cause` は2章の表のとおり。開発者が画面で変えたとき（`manual`・`question_sent`・`question_withdrawn`）だけ `changed_by` が入り、`import`・`answered` は `null`。最初の行は `from_status` が `null`。
- `source_import_id`・`adopted_at`：採用した候補があった取込みと、採用した日時。`marker` なら `null`。

**再取込みの照合（`reconcile_*`）**：候補採用の仮置きを、取込みのたびに、直前に成功した取込みの場所と照らした結果。`marker` の仮置きと、採用してからまだ照合していない仮置きは、4つとも `null`。

| `reconcile_status` | 付くとき |
|---|---|
| `matched` | 対応する箇所が1つだけ見つかり、前と同じ |
| `changed_matched` | 対応する箇所が1つだけ見つかったが、前と違うところがある |
| `ambiguous_hold` | 対応しそうな箇所が2つ以上あり、1つに決められない |
| `not_found_hold` | 対応する箇所を確認できない（見つからない、または、直前に成功した取込みで対応を確認できていない） |

- どこまでを「同じ」とするか、保留の後にどう戻すかなどの細かい条件は、#311〜#313 で直す予定なので、ここには書かない。
- `reconcile_note`：結果の説明。画面にそのまま出す文。
- `reconcile_import_id`・`reconcile_commit_sha`：最後に照合した取込みと、そのコミット。最新の成功した取込みより古ければ、最新のコードとはまだ照合していない（グラフを作っている途中か、作れなかった）。

**直すときに見る場所の案内（`impact_guide`）**：読み取り専用。読むたびに作り、コードは変えない。

- 全体が `null` になるとき：`marker` は、場所の記録が無いときだけ。候補採用は、最新の成功した取込みで、対応する候補を確認できないとき（`reconcile_status` が `ambiguous_hold`・`not_found_hold` のとき、グラフがまだ無いか作れなかったときなど。`matched`・`changed_matched` でも `null` のことがある）。
- `origin_symbol`・`origin_value`・`origin_location`：値の元の名前（`self::OPEN_HOUR` のような定数・設定のキー。式に直接書いた値なら、その値。数を変数に入れてから計算に使っているなら、`$yenPerHour` のような変数名）・今の値（文字）・場所（`ファイル:行`）。`marker` の仮置きでは、3つとも `null`。候補採用で `origin_value` が `null` になるのは、主に次の2つ。①定数や設定は見つかったが、中身が数や文字でない式（`env(...)` や `60 * 24` など）のとき（`origin_location` は、その定数や設定を書いた行）。②定数や設定が見つからないとき（`origin_location` は、値を使っている行。変数に入れてから使っているなら、変数に入れた行）。
- `use_location`：その値を使っている場所（`ファイル:行`）。`locations` の先頭の1件。
- `comparison_expression`：候補採用なら、その値を使っている比較か計算の式。`marker` なら、`locations` の `snippet` と同じ1行。
- `enclosing_node`：その場所を含む関数などの名前。コード構造グラフのノードに結び付けられていなければ `null`。当てはまるノードが複数あるとき（6-5 の `ambiguous`）は、そのうちの1つ（全部は 6-5 で見る）。
- `related_callers`・`related_callees`：それを直接呼んでいる物・それが直接呼んでいる物の名前。無ければ `[]`。
- `answer_summary`：一番新しい回答（選んだ選択肢の文と自由記述を、空白でつないだ物。短くはしない）。回答が無ければ `null`。
- `auto_code_modified` はいつも `false`。`note` はいつも同じ案内の文。

`fixed` になっても、`reconcile_*` と `impact_guide` の返し方は変わらない（`fixed` を理由に `null` にはしない）。`marker` の `impact_guide` は、最後に見つかった場所の記録から作るので、直す前のコードを指すことがある。候補採用は、`fixed` の後も取込みのたびに照合が続く（仮置きの `status` は変わらない）。取込みで自動で `fixed` になることは無いので、6-4 で変える。

### 6-3. 理由とほかの候補を直す　`PATCH /api/karis/{kari}`

送る（直したい項目だけ）：
```json
{
  "reason": "お客様に聞く前に画面を作る必要があったので、よくある 30 分刻みで仮に作った",
  "alternatives": "15 分刻み・60 分刻み"
}
```

返る（200）：6-2 の形。番号（`code`）と説明（`description`）は、この API では直せない（目印の仮置きは、コードから読み取る物。候補採用の仮置きは、採用したときに決まる）。

- AI の案の下書きがある仮置きで理由・ほかの候補を直すと、その下書きの `ai_stale` が `true` になる（7-5）。

### 6-4. 修正済みにする・取り消す　`PATCH /api/karis/{kari}/status`

開発者が、回答どおりにコードを直した後で押す。押し間違えた・直っていなかったときは、同じ API で取り消す（`fixed` → `answered`。2026-12-08 の決定）。取込みで自動で「修正済み」になった（X2）ものも、同じ API で取り消せる。質問を送ったとき・回答が来たとき・質問を取り下げたときは、サーバが自動で状態を変える（7-4・8-2・7-6）。

送る：
```json
{ "status": "fixed", "note": "15 分刻みに直した" }
```
```json
{ "status": "answered", "note": "押し間違えたので戻す" }
```

返る（200）：6-2 の形（`history` に `cause` が `manual` の行が1行増える）。`note` は省いてよい。

| 送る `status` | できるとき | ほかのとき |
|---|---|---|
| `fixed`（修正済みにする） | 仮置きが `answered` | 409 |
| `answered`（取り消す） | 仮置きが `fixed` | 409 |

`unasked`・`asked` は送れない（422）。

### 6-5. 仮置きのコード構造グラフ　`GET /api/karis/{kari}/graph`

指定した仮置きの場所（`location_id`）と同じ取込み版の、公開可能なコード構造グラフ（部分グラフ）を返す。権限は 1 章のとおり、仮置きの親プロジェクトのメンバーのみ（違えば 403、仮置きが無ければ 404）。

クエリパラメータ：

| パラメータ | 必須か | 既定値 | 範囲・形式 | 意味 |
|---|---|---|---|---|
| `location_id` | 必須 | — | 正の整数 | 対象とする仮置きの場所（6-2 の `locations[].id`）。無い・形式が違う・この仮置きに属さないときは 422（`errors.location_id`） |
| `direction` | 省いてよい | `both` | `incoming`・`outgoing`・`both` | 探索方向 |
| `edge_types` | 省いてよい | `CONTAINS,CALLS` | カンマ区切り（重複不可） | 含める辺の型 |
| `depth` | 省いてよい | `2` | `0`〜`3` **（未決）** | 探索する深さ（暫定上限） |
| `max_nodes` | 省いてよい | `20` | `1`〜`50` **（未決）** | 表示ノード数の上限（暫定上限）。複数候補（`ambiguous`）の候補数より小さい値は 422（`errors.max_nodes`） |
| `max_edges` | 省いてよい | `40` | `1`〜`100` **（未決）** | 表示辺数の上限（暫定上限） |

返る（200）：生成状態（`data.status`）は 2 章の表のとおり、未生成・解析中・生成失敗・生成済みのいずれも HTTP 200 で返す。

- 生成済み・照合済み（`linked`）：[`karis/graph.json`](../src/resources/api-examples/karis/graph.json)
- 生成済み・複数候補（`ambiguous`）：[`karis/graph-ambiguous.json`](../src/resources/api-examples/karis/graph-ambiguous.json)
- 生成済み・照合失敗（`unmatched`）／解析対象外（`out_of_scope`）：[`karis/graph-unmatched.json`](../src/resources/api-examples/karis/graph-unmatched.json)
- 生成済み・照合未実施（`link` が `null`）：[`karis/graph-link-pending.json`](../src/resources/api-examples/karis/graph-link-pending.json)
- 未生成（`not_generated`）：[`karis/graph-not-generated.json`](../src/resources/api-examples/karis/graph-not-generated.json)
- 解析中（`processing`）：[`karis/graph-processing.json`](../src/resources/api-examples/karis/graph-processing.json)
- 生成失敗（`failed`）：[`karis/graph-failed.json`](../src/resources/api-examples/karis/graph-failed.json)

主な項目の決まり：

- `status`：グラフの生成状態（`not_generated`・`processing`・`failed`・`succeeded`）。`link.status`・`coverage.status` とは分離する。
- `error_message`：`status` が `failed` のときに画面へ出す文。それ以外は `""`（1 章）。HTTP 401/403/404/422/5xx の通信・API 失敗とは区別し、画面部品では通信失敗を `error`、生成失敗を `data.status` と `data.error_message` で扱う。
- `snapshot`：対象の取込みとグラフ実行の情報（`import_id`・`graph_run_id`・`revision`）。`not_generated` のときは `null`。非 Git 取込み時の `revision` 表記（`sha256:{manifest_sha256}`）は暫定 **（未決）**。
- ID（`snapshot.import_id`・`snapshot.graph_run_id`・`center`・`nodes[].id`・`edges[].id`・`edges[].source`・`edges[].target`・`link.node_ids[]`）：すべて DB の整数 ID。DB 内部の決定的な `node_key`・`edge_key` は返さない。
- `link`：仮置きとの照合結果。照合未実施（G6 未実施）のときは `null` とし、照合失敗（`unmatched`）や解析対象外（`out_of_scope`）と区別する。複数候補（`ambiguous`）のときは `center` を `null` とし、`link.node_ids` に全候補を返す。ファイルの数か大きさの上限で読まなかったファイルは、グラフにする範囲の外なら `out_of_scope`、範囲の中なら `unmatched` で返す。
- `coverage` と `truncated`：`coverage`（解析被覆：`partial`・`complete_for_declared_scope`・対象外件数・未解決参照件数）と `truncated`（表示上限による打切り：`true`・`false`）は独立した項目として返す。`status` が `succeeded` 以外のときは `coverage` は `null`。
- 公開 run の選択：同一 `import_id` の公開可能 run（`status = 'succeeded'`、非 `legacy`、被覆情報あり）のうち最新のものを返す。公開可能 run がある間は、後続の `processing` / `failed` / `legacy` run で置き換えない。
- 暫定の防御制限 **（未決）**：未知キー・重複キー・2048 バイト超のクエリは 422（`errors.query`）、単一 run の読取り上限（ノード 5000・辺 20000・リンク 500）超過は 503 を返す。

---

## 7. 質問（F4・F5・B4・A2）

質問は AI が作る（2026-12-07 の決定）。開発者が仮置きの画面で「質問を作る」を押すと、AI が仮置きの情報から、お客様向けの質問文と選択肢の案を作る。開発者が確認・編集してから送る。AI で作れなかったときは、開発者が手で書く。

- AI の案（`ai_body`）は、そのまま残す。開発者が確認・編集して、お客様に送る文が `body`。お客様に見せるのは `body` と選択肢だけ。
- `dev_note`：開発者向けのメモ。お客様には見せない。
- 回答フォームには、選択肢のほかに、いつも自由記述の欄を出す（選択肢が0個でも答えられる）。選択肢に「その他」は入れない（自由記述の欄がその役目をする）。お客様は、選択肢と自由記述のどちらか、または両方で答える。
- この章が指す `docs/ai.md`（2.3・4.4 など）は、PR #56（C5 #9）で足す文書。#56 が develop に入るまでは、develop には無いので、PR #56 で読む。

### 7-1. AI で質問を作る・作り直す　`POST /api/karis/{kari}/questions/generate`

サーバは、仮置きの説明（`description`）とコードの 1 行（`snippet`）を外部の AI に送って案を作り、下書きとして保存する。外部の AI に送るのは、この 2 つだけ（`docs/ai.md` 2.3）。仮置きの情報の 6 項目（番号・説明・理由・ほかの候補・コードの 1 行・ファイル）は、指紋（`input_hash`）を作るためにアプリの中だけで使う。AI を呼ぶのは、このボタンを押したときだけ（取込みのたびには呼ばない）。AI の返事を待ってから返すので、画面は「作成中」を出して待つ **（未決）**。M3 から使う（A2）。

送る：画面に下書きが出ているときだけ、その下書きの `draft_version`（7-5）。出ていないときは送るものなし。

```json
{ "draft_version": "3b1f0c9e…（7-5 で受け取った値そのまま）" }
```

`draft_version` を送るときは、空でない文字にする（`null`・`""`・文字でないときは 422。`errors` の項目名は `draft_version`）。

- その仮置きに下書きが無いとき：下書きを作る。返る（201）。
- 下書きがあるとき：`ai_body`・`body`・選択肢を、新しい案で置き換える（手で直した文は消える。画面で確かめてから呼ぶ）。`dev_note` は残す。返る（200）。
- サーバは、うまく作れたときだけ、下書きの `questions.ai_request_id`（今の下書きに入っている AI 案の記録）を新しい `ai_requests` に書き換える。失敗したときは変えない（DB 設計 PR #66 §3）。

確かめる順（先に当たったもので返す）：

1. `draft_version` の形が違う → 422
2. 仮置きが `unasked` でない → 409（`reason` なし）
3. 画面が見ていた下書きと、今の下書きが違う → 409（`reason` が `draft_changed`）。「違う」は次のどれか：`draft_version` を送ったのに今は下書きが無い／送らなかったのに今は下書きがある／値が違う。AI は呼ばず、`ai_requests` の行も作らない（上限に数えない）
4. AI を呼ぶ。作れなかったら 503（下の「AI で作れなかったとき」）。送るコードの 1 行を 1 つに選べないときは、AI を呼ばずに 503（`ai_status` が `invalid_input`）
5. 仮置き→質問の順にロックして、仮置きが `unasked` でなくなっていたら 409（`reason` なし。待つ間にほかの人が送った）
6. AI を呼ぶ前に覚えておいた 3 つ（下）のどれかが変わっていたら 409（`reason` が `changed_during_generation`）
7. 下書きを作る（201）・置き換える（200）

AI の返事を待つ間に変わったとき（上書きしない条件）：

- サーバは、AI を呼ぶ前に次の 3 つを覚えておく。①下書きがあるか（あればその ID）②下書きの `draft_version` ③仮置きの情報の指紋（`ai_requests.input_hash` に入れる物）。指紋と、外部の AI に送る 2 つは、同じ 1 回の読み取りから作る（`docs/ai.md` 4.4）。AI と通信している間は、ロックを持たない。
- AI の返事が来たら、ロックした後で 3 つを作り直して比べる。たとえば次のときに変わる：ほかの人が下書きの文か選択肢を直した（7-3）・作り始めた時は無かった下書きを手で作った（7-2）・ほかの作り直しの案が先に入った・仮置きの情報を直した（6-3）・取り込み直して説明・ファイル・コードの 1 行が変わった。メモ（`dev_note`）だけを直したときは変わらない（`draft_version` に入れないため）ので、案を入れる（メモは残る）。
- 比べるのは中身で、更新日時は使わない。途中で変わっても、同じ中身に戻っていれば、変わっていないと見る（上書きしても消える文が無いため）。ほかの作り直しの案が先に入ったときは `ai_request_id` が変わるので、中身が同じでも見つかる。
- 同じ仮置きで作る頼みが重なったとき：先に 5・6 の確かめを通って保存を終えた方の案が入り、もう一方は 409（`changed_during_generation`）。AI から先に返った方とは限らない（返事の後に、ロックを取れた順で決まる）。どちらを先に押したかも見ない（先に押した方が後から保存しようとしても、入った案を上書きしない）。
- 5・6 の 409 のときも、AI は呼んだので `ai_requests` の行は残す（上限に数える）。下書きと、下書きの `ai_request_id` は変えない。

画面がすること（409 のとき）：6-2 を呼び直し、`questions` に `status` が `draft` の質問があれば、その ID で 7-5 を呼んで今の下書きを見せる。そのうえで、`draft_changed` なら「ほかの人が下書きを変更したため、AI では作りませんでした。今の下書きを確認してください。」、`changed_during_generation` なら「作っている間に内容が変わったため、AI の案は入れていません。」と出す。もう一度作るかは、開発者が選ぶ。作り直しの確認の窓を出している間に、画面の下書きの `draft_version` が変わったときは、7-1 を呼ばずに `draft_changed` の文を出す。

返る形：例＝[`questions/show-draft.json`](../src/resources/api-examples/questions/show-draft.json)。作った直後は `body` が `ai_body` と同じで、`ai_stale` は `false`。

- `ai_warnings`：AI が付けた注意（あいまいな所・足りない前提）。開発者が送る前に読む。無ければ `[]`。

AI で作れなかったとき（503）：例＝[`questions/generate-failed.json`](../src/resources/api-examples/questions/generate-failed.json)。下書きは作られない・変わらない。画面は「AI で質問を作れませんでした」と理由を出し、自分で書く欄を開く。保存は、下書きが無ければ 7-2（作る）、下書きがあれば 7-3（直す）で行う（下書きがあるときに 7-2 を呼ぶと 409 になるため）。

- `ai_status`：作れなかった理由。値は `docs/ai.md`（PR #56）の「処理状態」と同じ 6 つ（A1 #178 で決めた）。どれでも `ai_requests` に 1 行残る。
  - `not_configured`：AI の設定（`AI_PROVIDER`・`AI_MODEL`・`AI_API_KEY`）がそろっていない。外へは送らない。
  - `invalid_input`：送る説明かコードの 1 行が空・見えない文字だけ・コードが 2 行以上、または場所を 1 つに選べない。外へは送らない。`ai_requests.input_hash` は空にする。
    - 送る 1 行は、その仮置きが最後に見つかった取込み（`succeeded` だけ）の場所から取る。取り込み直して見つからなくなった仮置きは、前に見つかった取込みの 1 行になる。
    - その取込みに場所が 2 か所以上あるとき・目印だけが消えているとき（候補採用は当たらない）・場所が無いときは、選べないとする（どれか 1 つを選ぶことはしない）。このときは、AI の設定が無くても `not_configured` ではなくこの値になる。
  - `budget_exceeded`：次の 3 つのどれかの回数が上限に達した。プロジェクトごとの月（`AI_MONTHLY_LIMIT`。既定 100）、利用者ごとの 1 日（`AI_DAILY_LIMIT_PER_USER`。既定 20）、アプリ全体の 1 日（`AI_DAILY_LIMIT`。既定 90）。月も日も日本時間で区切る。1 日の分は、AI に送った回数をキャッシュで数える（失敗した返事も 1 回。送らずに終わった分は数えない）。月の分で数えるのは `ai_requests` のうち `not_configured`・`invalid_input`・`budget_exceeded` 以外の行と、AI の返事を待っている頼み。外へは送らない。
  - `timeout`：`AI_TIMEOUT_SECONDS`（既定 30 秒）待っても返事が来ない。
  - `provider_error`：AI の API につながらない・エラーを返した・返事に本文がない。理由（「HTTP 401」などの番号）は、`ai_requests` ではなくアプリのログに warning で残す（#194）。401 はキー、404 はモデル名、429 は使いすぎ。
  - `invalid_output`：返事の形が違う。キーは `draft_question`・`suggested_options`・`warnings` の 3 つちょうど（重なったキーも違反）。質問文は 1〜10000 文字、選択肢は 0〜26 個で、1 つずつ `label`（1〜1000 文字）・`value`・`kind`（`suggested`）の 3 つちょうど。見えない文字・空白だけの文は空とみなす。生の返事が 1 MiB を超えたら読まない。

### 7-2. 質問を手で書く（下書き）　`POST /api/karis/{kari}/questions`

AI を使わずに下書きを作る。

送る：
```json
{
  "body": "キャンセルの期限を過ぎてから予約を取り消した場合、キャンセル料はいくらにしますか？\n今は仮に「料金の 50％」で作っています。",
  "dev_note": "CancellationPolicy の料金の計算を直す。100％ なら掛け算は要らない",
  "options": [
    { "body": "料金の 50％（今の仮の形）" },
    { "body": "料金の 100％" },
    { "body": "キャンセル料は取らない" }
  ]
}
```

| 項目 | 必須か | 省いた時 | 意味 |
|---|---|---|---|
| `body` | 必須 | — | お客様に送る文 |
| `dev_note` | 省いてよい | `""` | 開発者向けのメモ |
| `options` | 省いてよい | `[]` | 選択肢。並べた順に、サーバが `label` を `A`・`B`・`C`… と振る |

上限：`body` と `dev_note` は 10000 文字、`options` は 26 個（`label` を `A`〜`Z` の 1 文字で振るため）、選択肢の文（`options[].body`）は 1000 文字。上限を超えたとき、または必須の質問文（`body`）・各選択肢の文（`options[].body`）が空のときは 422（`errors` の項目名は `body`・`dev_note`・`options`・`options.0.body` など）。`dev_note` の空（`""`）と、選択肢 0 個（`options` が `[]`）は送れる。

返る（201）：7-5 の送る前の形で、`ai_body` が `""`・`ai_warnings` が `[]`・`ai_stale` が `false`。同じ仮置きに下書きがもうあれば 409（直すのは 7-3）。画面はこのとき、書きかけの入力を消さずに残して、今の下書き（7-5）も見せ、どちらを使うかを開発者が選ぶ（7-3 の 409 と同じ）。

### 7-3. 下書きを直す　`PATCH /api/questions/{question}`

送る：7-2 と同じ項目のうち直したいものと、`draft_version`（省いてよい）。`options` を送ると、選択肢は丸ごと入れ替わる。`ai_body` は直せない。上限は 7-2 と同じ。

- 7-2 と違い、下書きの間は `body` を空（`""`）にできる。空のまま送ろうとすると、7-4 で 422 になる。
- `draft_version`：画面が見ていた下書きの値（7-5）。送ったときに今の値と違えば、直さずに 409（`reason` が `draft_changed`）。省くと確かめずに直す（後から保存した方が残る）。画面（F4）はいつも送る（ほかの人の直しを、黙って上書きしないため）。形の決まりは 7-1 と同じ。
- メモ（`dev_note`）は `draft_version` に入れない（7-5）ので、メモだけを直す頼み同士が重なっても 409 にならず、後から保存した方が残る（文か選択肢の直しが先に保存されたときは、`draft_version` が変わるので、後から送ったメモの直しは 409 になる）。MVP では、これを既知の限界とする。
- 画面は 409（`draft_changed`）のとき、書きかけの入力を消さずに残し、「ほかの人が先に下書きを変更しました。」と出して、今の下書き（7-5）も見られるようにする。どちらを残すかは開発者が選ぶ。

返る（200）：7-5 の送る前の形（例＝[`questions/show-draft.json`](../src/resources/api-examples/questions/show-draft.json)）。確かめる順は、形が違う（422）→ `draft` 以外（送った後）は直せない＝409（`reason` なし）→ `draft_version` が違う＝409（`draft_changed`）。比べるのは、仮置き→質問の順にロックした後。

### 7-4. 送る　`POST /api/questions/{question}/send`

送ることが、開発者の承認になる。サーバは、送った人（`sent_by`）と日時（`sent_at`）を記録し、質問を `sent`、仮置きを `asked` にする。質問は、プロジェクトの回答リンク（5-3 の `answer_url`）を開いたお客様の画面に出る。リンクは質問ごとには作らない（#231）。**メールは送らない**。開発者がリンクをコピーして、ふだんの連絡手段でお客様に送る。

送る：

```json
{ "draft_version": "3b1f0c9e…（7-5 で受け取った値そのまま）", "accept_stale": false }
```

| 項目 | 必須か | 省いた時 | 意味 |
|---|---|---|---|
| `draft_version` | 必須 | — | 開発者が画面で見て、送ると決めた下書きの値（7-5）。承認した中身と、今の下書きが同じかを確かめる |
| `accept_stale` | 省いてよい | `false` | `true` にすると、AI の案が古く（`ai_stale` が `true`）ても送る。画面の確かめで、開発者がそのまま追加することを選んだときだけ `true` にする |

返る（200）：この質問の期限（`answer_url_expires_at`。送ってから 14 日。リンクの期限ではない）。例＝[`questions/send.json`](../src/resources/api-examples/questions/send.json)。回答リンクは返さない（5-3 で見られる）。

確かめる順（先に当たったもので返す）。2〜6 は、仮置き→質問の順にロックした後で確かめる（確かめてから送るまでの間に、ほかの人が変えられないようにするため）。

1. `draft_version` が無い・空・文字でない、または `accept_stale` が真偽値でない → 422（`errors` の項目名は `draft_version`・`accept_stale`）
2. もう `draft` でない → 409（`reason` なし）
3. 仮置きが `unasked` でない → 409（`reason` なし。下書きがある間は `unasked` のままのはずだが、念のため確かめる）
4. `draft_version` が今の下書きの値と違う → 409（`reason` が `draft_changed`）
5. `body` が空 → 422
6. `requires_regeneration` が `true`、または `ai_stale` が `true` で、`accept_stale` が `true` でない → 409（`reason` が `ai_stale`）

取込み（K2・#113）も、反映するときに、そのプロジェクトの仮置きの行を最初にロックする。場所の行を足すことと、取込みを `succeeded` にすることは同じトランザクションで行い、指紋は `succeeded` の取込みの場所だけから作る。そのため、比べてから送るまでの間に、取込みが仮置きの情報を変えることはない（7-1 の 5〜7 も同じ）。取込みは質問の行をロックしないので、仮置き→質問の順とぶつからない。

画面（F4）がすること：

- 送る前に 7-3 で保存するときは、7-3 にも `draft_version` を送る。7-4 には、保存の返事の `draft_version` を送る。
- 「回答ページに追加」を押したとき（保存したなら、その返事で）`ai_stale` が `true` なら、7-4 を呼ぶ前に「このまま回答ページに追加しますか？ AI の案を作った後に、仮置きの情報が変わりました。」と確かめる。送るなら `accept_stale` を `true` にする。作り直すなら 7-1。
- 409（`draft_changed`）のときは、7-5 を呼び直して今の中身を見せ、「下書きか仮置きの情報が変わったため、回答ページに追加していません。質問を確認して、もう一度「回答ページに追加」を押してください。」と出す。追加の確認の窓を出している間に、画面の下書きの `draft_version` が変わったときも、7-4 を呼ばずに同じ文を出す（まだ見ていない中身を、承認したことにしないため）。
- 409（`ai_stale`）は、上の確かめが抜けたときの守り。画面は 7-5 を呼び直して、同じ確かめを出す。
- そのまま追加することを選んだ後で、下書きか仮置きの情報がまた変わったときは、`draft_version` が変わるので 4 で止まる。画面は読み直して、もう一度確かめる。

- 回答リンクは、送った後もプロジェクトの詳細（5-3）で見られる。渡し直したいときは同じリンクを送る（「送ったときの返事でだけ見せる」とした 2026-12-08 の決定を、#219・#231 で変えた）。
- 期限が切れたときは、質問を取り下げて（7-6）、作り直して送る。
- 画面は、返事を受け取った後で 7-5 を呼び直して、質問の表示を新しくする。

### 7-5. 質問の詳細　`GET /api/questions/{question}`

返る（200）：送る前＝[`questions/show-draft.json`](../src/resources/api-examples/questions/show-draft.json)、送った後＝[`questions/show-sent.json`](../src/resources/api-examples/questions/show-sent.json)、回答の後＝[`questions/show.json`](../src/resources/api-examples/questions/show.json)。取り下げた質問は、送った後と同じ形で `status` が `closed`。

- 質問詳細の画面（F5）の「いつ送ったか」＝`sent_at`、「いつ返事が来たか」＝`answer.created_at`、「何を質問したか」＝`body`（AI の案は `ai_body`）。
- `answer`：回答。まだなら `null`。`option_label`・`option_body` は選ばれた選択肢（選ばなかったときは `""`）、`body` は自由記述（書かなかったときは `""`）、`respondent_name` は回答した人の名前（書かなかったときは `""`）。
- `sent_by`・`sent_at`・`answer_url_expires_at`（この質問の期限）：送る前は `null`。
- `ai_stale`：AI の案が古くなったか（`true`・`false`）。AI が案を作った後で、仮置きの情報（7-1 で指紋を作る 6 項目。外部の AI に送らない番号・理由・ほかの候補・ファイルも入る）が変わると `true`。判定は DB 設計のとおり（`questions.ai_request_id` がさす `ai_requests` の `input_hash` と、今の仮置きの情報から計算した指紋が違う。PR #66 §5）。`true` になるのは下書き（`draft`）だけ。AI を使っていない下書き（7-2）と、送った後の質問は `false`。画面（F4）は `true` のとき「仮置きの情報が変わりました」と出し、作り直す（7-1）かどうかを開発者が選ぶ。A2（#32）で使う。
- `draft_version`：下書きの中身を表す文字。画面は中身を読まず、7-1・7-3・7-4 にそのまま送り返す。7-1・7-2・7-3 の返事（7-5 の形）にも入る。これらの返事の中身と `draft_version` は、保存したのと同じトランザクションの中で、ロックを持ったまま読み直して作る（保存の後にほかの人が直した中身を返すと、画面が見ていない中身の値で 7-4 を送れてしまうため）。送った後・取り下げた後は `""`。
  - 作り方：次の 5 つを決まった順の JSON にし、UTF-8 のバイト列を SHA-256 にした 16 進の文字（`docs/ai.md` 4.4 の `input_hash` と同じやり方）。①質問の ID ②`body` ③選択肢の文を、並べた順に（選択肢の ID と `label` は入れない。7-3 は選択肢を丸ごと作り直すので、ID が変わるため）④`ai_request_id`（無ければ `null`）⑤仮置きの情報の指紋（AI の案が入った下書き＝`ai_request_id` があるときだけ。無いときは `""`）。⑤は `ai_stale` で比べる指紋と同じ作り方（番号・説明・理由・ほかの候補・ファイル・コードの 1 行。行番号は入れない）で、A1 で決まりが変わったら一緒に変わる。ただし、場所はファイル・行の順に並べて入れる。また、仮置きの説明（`karis.description`）は取り込みのたびに、その番号の目印のうちファイル・行の順で最初の物（いちばん上の目印）の説明で上書きされる（DB 設計 §4 の 3 は「最新で上書き」まで。どの目印の説明かは今の実装＝`ImportApplier`）。そのため、1 つのファイルに同じ番号の場所が 2 か所以上あると、取り込み直しで上下が入れ替わっただけで値が変わり、`ai_stale` が `true` になることがある（9 章）。変わるのは、入れ替わった 2 か所のコードの 1 行（`snippet`）が違うときと、入れ替わりでいちばん上の目印が変わり、その説明が前と違うときの 2 つ。どちらでもなければ、上下が入れ替わっても変わらない。場所が 1 か所なら、行番号だけが動いても変わらない。
  - 入れない物：`dev_note`（お客様に見せない・7-1 でも残すため）。手で書いた下書きの、仮置きの情報（`ai_stale` がいつも `false` なので、比べる意味がないため）。
  - 番号ではないので、大小は比べない。前と同じ中身に戻れば、前と同じ値に戻る。DB に列は足さない（返すたびに中身から作る）。
  - 画面は、仮置きの情報を直した（6-3）後と、取り込み直した後に、7-5 を呼び直す（AI の案の下書きは、値が変わるため）。
- **PR-D 拡張（`AI_PROMPT_MODE=structured` 時のみオプトイン。既定は `v1`）**：
  - 最新成功取込み・公開runの採用証跡が一意で、業務対象と決定事項を特定できる中立文は、文書なしでも質問対象にできる。採用判断は `decision_spec.adopted` とし、根拠状態は `insufficient_evidence` のまま。曖昧・旧版・照合不能は開発者確認。[抑止例](../src/resources/api-examples/questions/generate-suppressed.json)
  - 構造化案の版には値・根拠・取込み・公開run等の指紋を含む。生成中の変更は409。根拠変更や後続の質問抑止で `requires_regeneration: true` の場合は7-4で `accept_stale` を指定しても409。理由だけの変更とv1は従来の再確認を維持。
  - 外部利用枠は両方式共通で既定月100回/案件、日20回/人・90回/全体（日本時間）。直接生成・事前抑止は消費なし。v3.1は固定語彙による業務条件と確認方法を送る。実案件の外部送信・課金・本番運用は未承認。
  - 7-1 `POST /api/karis/{kari}/questions/generate` は任意の `decision_overrides`（`subject` / `decision_item` / `unit` / `scope`）を受け付ける。
  - `AI_PROMPT_MODE=v1`（既定）の外部送信範囲（`description`・`snippet` の 2 項目）および月次上限は変更しない。
  - `AI_PROMPT_MODE=structured` では Decision Spec を構築し、単純な未決事項（単位あり）は直接生成（`generation_source: "decision_direct_template"`・`external_ai_called: false`・月次上限非消費）、複雑・相反・単位不明（`unit === ""`）は軽量 AI `v3.1`（`ai_v3_1`）、上記例外以外の根拠不足（`insufficient_evidence`）・正式合意済み（`formal_agreed`）・技術パラメータ（`technical_non_spec`）は顧客質問を作らず `200` / `ai_status: "no_question"`（開発者確認）を返す。
  - 既存の AI 下書きがある仮置きに対して後続で `no_question` が返った場合、再確認前の送信を `ai_stale: true`（7-4 で `409 ai_stale`）として抑止する。手書き下書き（`manual`）の `ai_stale` は常に `false` のまま維持する。
  - 7-5 の応答に `generation_source`（`manual` / `decision_direct_template` / `ai_v1` / `ai_v2` / `ai_v3_1`）・`external_ai_called`・`generation_provider`・`generation_prompt_version`・`decision_spec` を追加（API 契約拡張）。
- 回答リンクは返さない（5-3 で見る）。

### 7-6. 質問を取り下げる　`POST /api/questions/{question}/close`

送った質問を、回答を待たずに終わりにする（聞き方を間違えた・聞く必要がなくなった）。送るものなし。サーバは、質問を `closed`、仮置きを `asked` から `unasked` に戻し（`history` の `cause` は `question_withdrawn`）、お客様の回答フォームから消す（DB 設計の論点9）。

返る（200）：7-5 の送った後の形で、`status` が `closed`。`sent` 以外は 409。

---

## 8. お客様の回答（F6・B5・B6）

お客様はログインしない。プロジェクトに 1 つの回答リンク（`/answer#文字`。5-3）を開いて、送られた質問に続けて答える（#219・#231）。`#` の後ろは推測されにくい文字列（リンクの文字）。リンクに期限は無く、作り直す（5-8）まで使える。期限は質問ごとで、送ってから 14 日（2026-12-12 に決定。B6 #25）。切れたら、開発者が取り下げて（7-6）作り直して送ると、同じリンクに出る。

リンクの文字は、ログインの代わりの鍵になる。サーバのアクセスログに残らないように、URL のパスに入れない（#244）：

- 画面のアドレスは `/answer#文字`。ブラウザは `#` から後ろをサーバへ送らない。
- 画面は `#` の後ろを読み取り、8-1・8-2 のどちらにも `X-Answer-Token` ヘッダーに入れて送る。ヘッダーが無い・文字が違うときは 404。
- 前の形（`/answer/{token}`・`/api/answer/{token}`・`/api/answer/{token}/questions/{question}`）と、途中のアプリが `#` を `%23` に変えた `/answer%23文字` は 404。渡した URL は、`/answer/` を `/answer#` に書き換えれば開ける（文字は変わっていない）。

ほかの決まり：

- リンクを知っている人は、そのプロジェクトの答えられる質問を全部見られる。渡す相手を間違えたら、作り直す（5-8）。
- `answer_url` は `.env` の `APP_URL` ＋ `/answer#文字` で作る。
- お客様は `/answer` を直接開くので、`routes/web.php` に、Vue の画面を返すルートを置く。
- 8-1 と 8-2 は、合わせて、同じ IP から 1 分に 300 回まで（#36）。超えたら 429。画面は、まだ送っていない回答を残し、1 分ほど待つように出す。
- 回答の POST も CSRF のクッキーを使う（画面を開いた時に `GET /sanctum/csrf-cookie` を呼ぶ）。

### 8-1. 質問を見る　`GET /api/answer`

プロジェクトの、今答えられる質問（`sent` で、期限内のもの）を、送った順に全部返す。下書き・回答済み・取り下げ・期限切れは入れない。1 つも無ければ、エラーではなく `questions` が空の配列で、画面は「現在、回答が必要な質問はありません。」と出す。画面は、回答を送った後と、ほかのタブやアプリから画面に戻ったときに、この API を呼び直す（開いた後に届いた質問を出し、ほかの人が答えた質問を「回答済み」にするため）。`gone_questions` は、送った後に答えられなくなった質問の ID と理由（`reason` は 8-2 の 410 と同じ `expired`・`answered`・`closed`）。画面に出していた質問が一覧から消えたとき、その質問に理由を出すために使う（端末の時計は、ずれていることがあるので使わない。質問文と回答の中身は返さない）。

この API と画面（`/answer`）では、セッションを使わない。上の 404 になる URL を開いたときも使わない（使うと、リンクの文字が `sessions` の表に平文で残るため）。

お客様に見せてよいものだけ返す（コードのファイル名・抜粋・AI の案・開発者向けのメモは返さない）。仮置きの理由・ほかの候補も、そのままは返さない。理由の文は開発者向けで専門用語が混ざりうるので、そのままは見せず、要る所は質問文と選択肢に書き直して、開発者が確かめて送る（2026-12-08 の決定・Issue #19）。外部の AI に送るのは説明とコードの 1 行だけ（7-1）なので、理由とほかの候補を質問に入れたいときは、開発者が下書きを直して入れる。

返る（200）：例＝[`answer/show.json`](../src/resources/api-examples/answer/show.json)。画面は、質問を期限ごと（3 日以内・1 週間以内・1 週間以上先）にまとめた一覧にし、行を押すと、選択肢と自由記述の欄（選択肢があれば「その他・補足」、無ければ「ご回答」）を出す。答えた質問をまとめて送るときは、8-2 を 1 つずつ呼ぶ。名前の欄は、送信のボタンの横に 1 つだけ置く。`expires_at` は質問ごとの期限。

無いリンク（作り直す前の古いリンクも）は 404。

### 8-2. 回答する　`POST /api/answer/questions/{question}`

答えられないとき：

| 状態コード | いつ | `reason` |
|---|---|---|
| 404 | 無いリンク。無い質問・ほかのプロジェクトの質問・下書き | — |
| 410 | 期限が切れた | `expired` |
| 410 | もう回答した（質問は1往復で終わり、答えられるのは 1 回だけ。2026-12-07 の決定） | `answered` |
| 410 | 開発者が質問を取り下げた | `closed` |

回答した・取り下げた質問は、期限が切れた後も `answered`・`closed` を返す（`expired` より先に見る）。

```json
{ "message": "この質問には、すでに回答をいただいています。", "reason": "answered" }
```

送る：
```json
{
  "question_option_id": 5,
  "body": "土日も同じ時間です。",
  "respondent_name": "山田"
}
```

- `question_option_id`（選んだ選択肢）と `body`（自由記述）のどちらか1つは必ず入れる。両方入れてもよい。`respondent_name` は省いてよい。
- 両方空は 422 で、`errors` の `question_option_id` と `body` の両方に同じ文が付く。画面は、選択肢が無い質問（選択肢の欄が出ない）でも、自由記述の欄の下に注意を出せる。
- その質問の選択肢ではない `question_option_id` は 422。
- 上限：`body` は 10000 文字、`respondent_name` は 255 文字。超えたら 422。
- サーバは、リンクと質問を先に確かめ（上の表の 404・410）、そのあとで中身を確かめる（422）。答えられない質問には、中身が足りなくても 422 でなく 404・410 を返す。

返る（201）：例＝[`answer/store.json`](../src/resources/api-examples/answer/store.json)（7-5 の `answer` と同じ形）。画面は、ページを開いてから送った内容を「回答済み」に出す（前に送った回答は、8-1 が返さないので出ない）。まとめて送った中に受け付けられない質問があっても、残りは送り、送れなかった質問に理由を出す。通信が切れて 8-2 の返事が届かなかったときは、8-1 を呼び直し、`answered` になっていれば送れた回答として出す。後になって `answered` と分かったときは、ほかの人の回答かもしれないので、開発担当者に確認してもらう文を出す。

サーバは、質問を `closed`、仮置きを `asked` から `answered`（回答済み・未修正）にして、`history` に `cause` が `answered` の行を足す。同じ質問への 2 回目の回答は 410。リンクはそのまま使え、残りの質問に答えられる。

- 仮置きが `asked` でないときも、回答は残して質問を `closed` にする（お客様の回答を失わないため）。仮置きの状態は変えず、`history` にも足さない。

---

## 9. 決まっていないこと

決まったら、この文書の該当する所を直す PR を出す。

| 決まっていないこと | 影響する所 | どこで決まる |
|---|---|---|
| zip を予備に残すか（GitHub の URL から GitHub API で読むことは決まった） | 5-5 の zip・5-7 の `source_type` | Q1 |
| AI の呼び出しを、画面が待つ形にするか（待つ時間の上限。今は `AI_TIMEOUT_SECONDS` の既定 30 秒）。待たない形にするなら、7-1 の 409（`changed_during_generation`）の伝え方も決め直す | 7-1 | C5 #9（PR #56）・A1 #28 |
| 仮置きの場所が 2 か所以上ある・読めない・欠けているとき、指紋をどの場所から取るか（外部の AI に送る 1 行の選び方は、7-1 の `invalid_input` に書いた）。今の実装（`KariInputHash`）は `succeeded` の取込みの場所だけを使う。今は、1 つのファイルに同じ番号の場所が 2 か所以上あると、取り込み直しで上下が入れ替わっただけで指紋が変わることがある（入れ替わった 2 か所のコードの 1 行が違うときと、入れ替わりでいちばん上の目印が変わり、その説明が前と違うとき。7-5） | 7-1・7-5 の `ai_stale`・`draft_version` | A1 #28（K2 #30 と） |
| コード構造グラフの細部（探索上限 `depth`/`max_nodes`/`max_edges` の最終値、読取り容量ガード超過時の 503 形式、クエリ厳密検証規約、非 Git 取込み時の `revision` 表記、`graph_runs.error_message` 列の追加要否） | 6-5 | C2・G1・G5 で調整 |
| エラーの文を日本語にする設定（`lang/ja`・`APP_LOCALE=ja`）を誰が入れるか | 422 の文 | チームで決める |

---

## 10. 変更の履歴

| 日付 | 何を変えたか |
|---|---|
| 2026-12-06 | 初版。画面とDBの図（キックオフのホワイトボード）と Issue #5〜#44 の本文から書いた |
| 2026-12-06 | 返る JSON を `src/resources/api-examples/` のファイルに移した（PR #4 の決まり）。状態で形が変わる例（質問の下書き・送った後、回答フォームの回答後、取込みの履歴）を足した。5-2 の返す形を 5-3 と同じにした。7-2 の「もう下書きでない」を 422 から 409 に直した（1章の表に合わせた） |
| 2026-12-08 | DB 設計（2026-12-07 のチーム MTG で決まった形）と、12/7・12/8 の決定に合わせて全体を直した。主な所：状態の名前（`unasked`・`asked`／質問は `draft`・`sent`・`closed`／取込みは `processing`・`succeeded`・`failed`）。質問は AI が作る形（7-1 を足し、「AI で言い換える」を外した。`ai_body`・`body`・`dev_note`）。自由記述の欄はいつも出す。質問は1往復で終わる（もう一度質問する流れを外し、取り下げ 7-6 を足した）。回答用のリンクは送った時にだけ返す（後からは見られない。発行し直す API は作らない）。回答フォームの選択肢に「その他」は入れない。警告に「要確認」を3つ（2 か所にある・目印の下にコードがない・目印だけ消えたか判断できない）。場所は1か所（`locations` は取込みの記録）。仮置き一覧に次の番号（`meta.next_code`）。プロジェクトの役割と説明を外し、`created_by`・`repository_url` にした。文字の項目は `null` でなく `""` で返す。例の JSON をサンプル（会議室の予約アプリ）に合わせて作り直した |
| 2026-12-08 | Issue #32（A2）の「AI の案が古くなったら知らせる（`input_hash` で判定）」に合わせて、質問の詳細に `ai_stale` を足した（7-5。9章の「決まっていないこと」から外した） |
| 2026-12-08 | 取込みは GitHub の URL から GitHub API で読む形にした（2026-12-08 のチーム MTG。5-5・5-7・9章）。zip を残すかは 9章に残した。画面から送る物・返る物は変えていない |
| 2026-12-08 | PR #62 の担当D（ryo-tanaka-phys）のレビューを受けて直した。2章の警告に、PR #54（6d019f3）の「要確認（書式が違う）」`invalid_format` と「要確認（読み取り不能）」`unreadable_file` を足し、要確認を正常な突き合わせより先にする順と、`marker_removed` の条件（記録が無いだけでは消えたにしない）を合わせた。7-1 で AI が失敗したとき、下書きが無ければ 7-2・あれば 7-3 で保存すると書いた。9章に、AI で作っている間の上書きの条件と、送るときに案の古さを確かめ直すかを足した |
| 2026-12-09 | DB 設計（PR #66 `docs/db.md`）と 12/08 の決定にそろえた。ログインは GitHub だけ（4-1・4-2 を `GET /auth/github`・`GET /auth/github/callback` に。登録とパスワードを外した。`auth/me.json` に `github_login`）。取込みはログインした人のトークンで読む（画面でトークンを入れない）。5-7 の `failure_reason` を `error_message` に。プロジェクトに `description` を戻した。メンバーはメンバーなら誰でも足せる・GitHub のユーザー名でも探せる（5-4）。「修正済み」を取り消せる（6-4 で `answered` も送れる）。取り下げの `cause` を `question_withdrawn` に。`removal_unclear` は K2 が `imports.warnings` に足した物から出す。`ai_stale` は `questions.ai_request_id` がさす案と比べる。回答フォームには仮置きの理由・ほかの候補を出さない（Issue #19）。9章から決まった物を外し、OAuth の権限を足した |
| 2026-12-09 | PR #62 の担当A（KamiiAoto）の Approve に書かれた DB 設計 §7 の直しと、PR #68 のレビューに合わせた。GitHub の名前が空なら `name` に `github_login` を入れる（4-2）。確かめ済みのメールが無い人は `email` が `""`（4-2・5-3）で、5-4 ではメールで探せない。OAuth App は手元用と公開用の 2 つを作る（4章・`docs/deploy.md`）。画面を返すルートを F0 の `Route::fallback` に合わせた（8章） |
| 2026-12-10 | OAuth の権限（scope）を `repo`・`user:email` に決めた（4章。B1 #20）。9章から外した |
| 2026-12-11 | PR #78 の担当A（KamiiAoto）の指摘に合わせて、5-4 に「`github_login` で 2 人以上見つかったら、足さずに 422」を足した |
| 2026-12-12 | Issue #90 に合わせて、5-4 で `github_login` で足すときは、GitHub に今の持ち主の `id` を聞いて `users.github_id` で探す形にした。#78 のレビューで足した「2 人以上見つかったら 422」は外した（名前で探さないので起きない）。422 の文を 2 つに分け、名前の形の 422 と、GitHub に問い合わせられないときの 503 を足した。メールで足すときの限界を書いた |
| 2026-12-12 | 回答リンクの期限を 14 日に決めた（8章。B6 #25）。9章から外した。8-1 の `reason` は、回答済み・取り下げを期限切れより先に見ると書いた |
| 2026-12-13 | PR #77・#93・#103 のレビューで続きに回した直しを入れた。2章の `unreadable_file` に、読めないフォルダ（`/` で終わる `file`）の下のファイルがすべて当たることを足した（`docs/marker.md`）。7-2 に上限を、7-3 に「下書きの間は `body` を空にできる」を足した（B4）。8-2 に、両方空の 422 の付き方・上限・確かめる順・仮置きが `asked` でないときの扱いを足した（B5） |
| 2026-12-14 | PR #106 の担当D（ryo-tanaka-phys）の指摘に合わせて、7-2 の 422 の条件を「上限を超えたとき、または必須の質問文・各選択肢の文が空のとき」に直し、`dev_note` の空と選択肢 0 個は送れると書いた（B4 #93 の入力の決まり） |
| 2026-12-14 | A2 #32 で、9章に残っていた 7-1 と 7-4 の 2 つを決めた。`docs/ai.md`（PR #56）4.4 節「A1・A2・B4接続契約の具体案」をもとにし、案で「別途合意」となっていた 3 つ（頼みが重なったときの順・同じ中身に戻ったとき・返し方）もここで決めた。7-5 に `draft_version` を足した。7-1・7-3・7-4 で `draft_version` を送り、画面が見ていた下書きと今が違えば 409（`draft_changed`）。7-1 は、AI の返事を待つ間に変わったら案を入れずに 409（`changed_during_generation`）。7-4 に `accept_stale` を足し、古い案を確かめていなければ 409（`ai_stale`）。1章の 409 に `reason` を足した。9章に、取込みのロックを足した |
| 2026-12-15 | 5-5 に、zip を送ったときの 422、GitHub の URL の形、長く `processing` のままの取込みの扱いを足した（K2 #30） |
| 2026-12-15 | Issue #39（G5）の合意に合わせて、6-5（`GET /api/karis/{kari}/graph`）・2章のグラフ生成状態（`data.status`）・状態別例 JSON（`karis/graph*.json`）・1章の権限一覧・3章の対応表を追加し、9章を未決の細部のみに整理した |
| 2026-12-15 | 2章の警告の判定のしかたを K3 #31 で決めた（「最新」「前回」の意味、`marker_removed`・`snippet_changed` の付け方）。9章から外した |
| 2026-12-15 | #108・#113 のレビューで頼まれた直しと、#121 のレビューで書いた直しを入れた。4章から OAuth App を 2 つ作る理由（戻り先を 1 つしか持てない）を外した（2026-08-14 から複数持てる。`docs/deploy.md`・`docs/db.md` も同じ）。5-7 の `commit_sha` を、コードを読み終えた後に失敗しても残る形に直した。6-1 に、長すぎる値の切り詰めを足した。1章の「値が無いとき」に、指す先が無い ID は `null`・数え終わっていない件数は `0` と足した |
| 2026-12-15 | PR #115 の担当D（ryo-tanaka-phys）と担当B（takum1912）のレビューに合わせて直した。7-1 で外部の AI に送るのは説明とコードの 1 行の 2 つだけと書き、指紋を作る 6 項目（アプリの中の入力）と分けた（`docs/ai.md` 2.3。7-5 の `ai_stale` も）。作る頼みが重なったときは、AI から先に返った方でなく、先に保存を終えた方の案が入る。7-3 に、メモ（`dev_note`）だけの直しが重なったときは後から保存した方が残る（既知の限界）と書いた。7-4 の確かめる順に「仮置きが `unasked` でない」を足した。7-5 に、7-1〜7-3 の返事の `draft_version` は保存と同じトランザクションの中で作ると書いた。9章の取込みのロックは、K2（#113）が仮置きの行をロックするので外し、7-4 に書いた。9章に、場所が 1 つに選べないときの入力の選び方を足した。8-1 の「理由は AI が質問文に入れる」を、外部の AI に送る 2 つに合わせて直した |
| 2026-12-16 | PR #127（担当A・KamiiAoto）で GitHub のユーザーの調べ方が変わったのに合わせて、5-4 を直した。GitHub が `type` を `Bot` で返す名前も、組織と同じく「いない」（422）。200 でも返事の形が読めない（`id` が正の整数でない・`type` が無いか知らない値）ときは 503 |
| 2026-12-16 | PR #128 の担当A（KamiiAoto）の Approve に書かれた提案 2 つを入れた。5-4 に、`[bot]` が付く本物の Bot の名前は名前の形の 422 になること、`id` が読めないときは `type` によらず 503 になることを足した |
| 2026-12-17 | 9章に「コード構造グラフの細部」の行を戻した（PR #121 の版にあった行。6-5 にまだ（未決）がある）。PR #115 の担当B（takum1912）の提案に合わせて、この表を日付の順に並べ直した（日付は書いた日のまま）。PR #115 の担当A（KamiiAoto）のコメント（12/17）で見つかった文書の 4 つを直した。1章の 409 の `reason` 付きに 7-3 を足し、409 の表に 7-4 の「仮置きが `unasked` ではない」を足した。7-5 と 9章に、1 つのファイルに同じ番号の場所が 2 か所以上あると、上下が入れ替わっただけで指紋が変わることを書いた。7章に、`docs/ai.md` は PR #56 の版（まだ develop に無い）と書いた |
| 2026-12-19 | X2 #44（PR #158・担当B）で、git の差分で直ったと分かった回答済みの仮置きを、取込みで `fixed` にする決まりを足した（2章の表と決まり・5-5・6-4）。API の形は変えていない |
| 2026-12-20 | PR #162 の担当D（ryo-tanaka-phys）の Approve に書かれた補足を入れた。7-5 と 9章の「上下が入れ替わっただけで指紋が変わる」に、変わる条件を書いた。変わるのは、入れ替わった 2 か所のコードの 1 行（`snippet`）が違うとき（補足のとおり）と、入れ替わりでいちばん上の目印が変わり、その説明が前と違うとき（仮置きの説明は、取り込みのたびにいちばん上の目印の説明で上書きされるため）の 2 つ。API の形は変えない |
| 2026-12-21 | A1 #178 で、7-1 の `ai_status` の 6 つの値を決め、それぞれになる場合を書いた（未決を外した）。9章の「失敗の理由の値」を外した |
| 2026-12-21 | A2 #134 で、7-1 の外部の AI に送るコードの 1 行の選び方を決めた。1 つに選べないときは、AI を呼ばずに `invalid_input` で記録して 503 を返す。9章の行は、指紋の話だけにした。API の形は変えない |
| 2026-12-24 | PR-D（Decision Spec・軽量生成 v3.1）として、7-1 の `decision_overrides`・`no_question` 応答と、7-5 の `generation_source` / `external_ai_called` / `generation_provider` / `generation_prompt_version` / `decision_spec` を追記（`AI_PROMPT_MODE=v1` が既定、`structured` は明示オプトイン） |
| 2026-12-23 | PR #218 のレビュー対応として、5-9（`GET /api/projects/{project}/structure-map`）と例 JSON（`projects/structure-map.json`・`projects/structure-map-not-imported.json`）を追加。`location_id` 区別、`FUNCTION` 表示、G8 逆方向 `CALLS` 影響可能性（`call_direction` / `impact_direction` 分離）、未リンク比較候補の位置づけ（新規仮置き確定ではない）を実装と同期 |
| 2026-12-24 | #231（#219 のサブ Issue）で、お客様用の回答リンクを、質問ごとからプロジェクトに 1 つへ変えた。5-3 に `answer_url` を、5-8 に作り直す API を足し、8-1 は答えられる質問の一覧、8-2 は `POST /api/answer/{token}/questions/{question}` にした。12/07 の「回答したらリンクは使えない」と 12/08 の「リンクは送ったときの返事でだけ見せる」を変えた。質問の期限（14 日）と、1 つの質問に 1 回だけ答えられることは変えていない |
| 2026-12-24 | #233（#219 のサブ Issue）で、回答ページを付箋のボードにした。8-1 に `gone_questions` を足した（画面に出していた質問が一覧から消えたとき、付箋に理由を出すため）。8-2 の両方空の 422 の文を、画面の欄の名前（「その他・補足」・「ご回答」）に合わせた |
| 2026-12-25 | #244（O3 #36 のサブ Issue）で、回答リンクの文字をサーバのアクセスログに残さないようにした。`answer_url` を `/answer/{token}` から `/answer#文字` に、8-1 を `GET /api/answer`、8-2 を `POST /api/answer/questions/{question}` に変え、文字は `X-Answer-Token` ヘッダーで送る。前の形の URL は 404 |
| 2026-12-25 | O3 #36 で、お客様の回答の API（8-1・8-2）に、同じ IP から 1 分に 300 回までの上限を付けた。超えたら 429 |
| 2026-12-25 | K1 #212 で、5-7 の `warnings` に `unsupported_file`（読まない種類のファイルに目印がある）と、2章の仮置きの警告に `unsupported_file`（要確認）を足した |
| 2026-12-23 | PR-A（G3 統合候補・根拠文書照合）として、5-9 の応答項目（`declared_context`・`counts.candidate_by_kind`・`counts.candidate_by_assessment`・候補の由来/比較/根拠照合フィールド。既定 `scope` は `#218` と同じく `"app/*.php"`、`app/**/*.php` は `GRAPH_ALLOW_NESTED_APP_PHP` でオプトイン）を拡張し、5-10（`GET /api/projects/{project}/structure-map/candidates/{candidate}/a1-input`）と例 JSON（`projects/structure-map-a1-input.json`）を追加 |
| 2026-12-23 | PR-B（構造認識・事例学習）として、5-9 に `role_classifier_meta`・`counts.candidate_by_predicted_role`・候補の `structural_features_json` / `unresolved_relations` / `canonical_form` / `role_prediction` / `precedent_match` を追加し、5-11（`/precedents` 一覧・候補照合・登録・評価・役割訂正）と例 JSON（`precedents/index.json`）を追加。人の事例は既定プロジェクト専用（`is_shared_pattern: false`）、人工初期教師データは既定 OFF のオプトイン |
| 2026-12-23 | PR-C（候補採用・再取込み照合）として、5-12（`POST /api/projects/{project}/structure-map/candidates/{candidate}/adopt`）、5-9 の `adopted_kari_id`、6-1 / 6-2 の `source_*`・`reconcile_*`・`impact_guide` を追加 |
| 2026-12-29 | #232（#219 のサブ Issue）で、7-4 の返事から `answer_url` を外した（回答リンクは 5-3 で見る）。リンクがまだ無いプロジェクトのリンクは、5-3 を呼んだときだけ作る。5-8 は、画面が見ていたリンク（`answer_url`）を送る形にし、今のリンクと違えば 409 にした |
| 2026-12-29 | 5-5〜5-7 の取込みの結果に、`fixed_kari_count`（その回に「修正済み」になった仮置きの数）を足した |
| 2026-12-29 | #287（#219 のサブ Issue）で、回答ページを、付箋のボードから、期限ごとの一覧で答える形に変えた（8 章の画面の説明）。API は変えていない |
| 2027-01-02 | #228 で入った候補採用の仮置きに、6章を合わせた。6-1・6-2 に `source_*`・`adopted_at`・`reconcile_*`・`impact_guide` の意味と `null` になるときを書き、仮置きの作られ方・並び順・2章の状態と警告・1章の「値が無いとき」と 409 の表・5-7 と 7-1 を直した。API は変えていない |
