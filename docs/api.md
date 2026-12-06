# API 仕様

画面（Vue）とサーバ（Laravel）の**約束事**（タスク C2）。画面はここに書いた JSON だけを頼りに作り、サーバはここに書いた JSON を返す。決め方・層の分け方は [architecture.md](architecture.md)。

> **このファイルはひな形**です。「共通のルール」は案、「エンドポイント」の `GET /api/projects` は**書き方の例**なので、C2 の担当が直してかまいません。

## 書き方のルール
- エンドポイントごとに「URL・メソッド・認証・入力・出力・エラー」を書く。
- 出力の例は `src/resources/api-examples/<リソース>/<名前>.json` に置き、ここからリンクする。**JSON をこのファイルに直接書かない**（モックとテストがファイルを読むため。二重に書くとずれる）。
- JSON の形を変えるときは、このファイル・例の JSON・Resource・テストを**同じ PR** で直す。

## 共通のルール（案）
| 項目 | 決まり |
|---|---|
| URL | `/api/…`。リソースは複数形の名詞（`/api/projects/{project}/karis`） |
| 形式 | リクエストもレスポンスも JSON。キーは `snake_case` |
| 1件・一覧 | `{ "data": {...} }`・`{ "data": [...] }`（Laravel の `JsonResource` の標準の形） |
| 日時 | ISO 8601（`2026-12-08T21:00:00+09:00`）。まだないものは `null` |
| ID | 数値。お客様の回答 URL だけは推測されにくいトークン（文字列） |
| 入力の誤り | `422`。Laravel 標準の `{ "message": "...", "errors": { "項目": ["..."] } }` |
| そのほかの誤り | `401` 未ログイン、`403` 権限なし、`404` ない |
| 一覧の件数が多いとき | （未決）ページ分けするか。するなら `?page=` と Laravel 標準の `links`・`meta` |

## 認証（未決 → 12/8 までに決める）
- 開発者：ログインが必要。方式の候補
  - **Sanctum の SPA 用 cookie 認証**（案）：画面とサーバが同じドメインなら一番簡単。画面は最初に `/sanctum/csrf-cookie` を呼ぶ
  - トークン認証：画面が毎回 `Authorization: Bearer …` を付ける
- お客様：ログインしない。`/api/answers/{token}` のように質問ごとのトークンで答える（期限つき）。

## エンドポイント一覧
| メソッド | URL | 説明 | 認証 | 例 | 画面 | 作る人 |
|---|---|---|---|---|---|---|
| GET | `/api/projects` | 自分が関わるプロジェクトの一覧 | 開発者 | [projects/index](../src/resources/api-examples/projects/index.json) | F2 | B2 |
|  |  |  |  |  |  |  |

## エンドポイントの詳細

### GET `/api/projects`（書き方の例）
- **説明**：ログインしている開発者が関わるプロジェクトの一覧。新しい順。
- **認証**：開発者
- **入力**：なし
- **出力**：`200` [projects/index.json](../src/resources/api-examples/projects/index.json)
  | キー | 型 | 意味 |
  |---|---|---|
  | `id` | 数値 | プロジェクトの ID |
  | `name` | 文字列 | プロジェクト名 |
  | `kari_count` | 数値 | 仮置きの数 |
  | `open_question_count` | 数値 | 回答待ちの質問の数 |
  | `last_imported_at` | 日時 / null | 最後に取込んだ日時。まだなら null |
- **エラー**：`401`
