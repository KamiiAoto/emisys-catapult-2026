# 層と境界のルール

DB・API・画面を別々の人が作っても、**1か所の変更がほかの人の作業に広がらない**ようにするための約束。AI に書かせるときもこれに従う（`AGENTS.md` から参照）。

## 1. 全体の形

```
画面（Vue）
  │  docs/api.md の JSON だけを知っている（モックでも本物でも同じ形）
  ▼
ルーティング（routes/api.php）
  ▼
FormRequest（入力の検証）
  ▼
コントローラ（薄く：受け取って Service かモデルを呼び、Resource で返すだけ）
  ▼
Service（状態の変更・複数テーブルにまたがる処理）
  ▼
モデル（Eloquent）・DB
```

| 境界 | 約束事（ここだけ見れば作れる） | 持ち主 |
|---|---|---|
| 画面 ⇄ API | `docs/api.md` と `src/resources/api-examples/` の JSON | API 仕様（C2）の担当 |
| API ⇄ DB | `JsonResource`（DB の列名と JSON のキーをここで切り離す） | その API を作る人 |
| 仮置きプログラム ⇄ DB | 目印の書式と入出力（C3）。読み取りは JSON を返すだけで DB を触らない | 仮置きプログラム（K1〜K3）の担当 |
| AI など外部サービス ⇄ アプリ | `app/Contracts/` のインターフェース | AI（C5）の担当 |

## 2. API ⇄ DB：モデルをそのまま返さない

- **API のレスポンスは必ず `app/Http/Resources/` の `JsonResource` を通す。** `return $model;` や `return Model::all();` は書かない。
  - そのまま返すと DB の列名・隠すべき列・リレーションの形がそのまま JSON に出て、テーブルを変えたときに画面まで壊れる。
  - Resource の `toArray()` のキーは `docs/api.md` に合わせる。DB の列名と違ってよい。
- 入力の検証は `app/Http/Requests/` の `FormRequest` に書く。コントローラに `$request->validate()` を並べない。
- テーブルを変えたら、まず Resource を直して **JSON の形が変わらないようにする**。JSON の形を変えるときは `docs/api.md` と例の JSON を同じ PR で直し、画面の担当にレビューしてもらう。

## 3. 例の JSON を「モック」と「テスト」で共有する

`docs/api.md` に書いた JSON の例は、**`src/resources/api-examples/<リソース>/<名前>.json` にファイルとして置く**。

- **フロント**：モック（API を呼ぶ部品のモック版）はこのファイルを読んで返す。手で別のダミーを書かない。
- **バックエンド**：Feature テストで、本物の API のレスポンスがこのファイルと**同じ形**（キーと型）かを確かめる。

```php
use Tests\Concerns\AssertsApiExample;

class ProjectApiTest extends TestCase
{
    use AssertsApiExample, RefreshDatabase;

    public function test_一覧が仕様どおりの形で返る(): void
    {
        // ...ダミーデータを用意してログイン...
        $response = $this->getJson('/api/projects');

        $response->assertOk();
        $this->assertMatchesApiExample('projects/index', $response);
    }
}
```

- 比べるのは**形だけ**（キーの有無と、文字列・数値・真偽値・null・配列・オブジェクトの別）。値は比べない。
- 配列は、レスポンスの各要素が、例の要素の**どれか1つ**と同じ形なら通る。空の配列は形を問わない。
- null になりうる値（「未回答なら null」の日時など）は、**値が入っている要素と null の要素の両方を例に並べる**（`projects/index.json` の2件がその例）。
- 例で `null` の値は「何の型でもよい」の意味になる。
- こうしておくと、モックと本物が知らないうちにずれることがない。ずれたらテストが落ちる。

## 4. 状態の変更は Service に集める

仮置きの状態（未質問 → 質問中 → 回答済み・未修正 → 修正済み など）や、回答の登録のように**複数のテーブルや履歴にまたがる処理は `app/Services/` に書く**。

- コントローラ・取込み（K2）・見張り（K3）が、同じ Service を呼ぶ。状態を変えるコードを2か所に書かない。
- 「いつ・誰が変えたか」の履歴も Service の中で残す（呼ぶ側が忘れないように）。

## 5. 外部サービス（AI など）はインターフェースの裏に置く

- `app/Contracts/` にインターフェース（例：質問文を言い換える `Paraphraser`）、`app/Services/` に本物の実装を置き、`AppServiceProvider` で結びつける。
- テストと、AI がまだできていない間の開発では、**決まった文を返す偽物の実装**を結びつける。画面や API の担当は AI の完成を待たずに作れる。
- API キーはサーバ側の `.env` だけに置く。**画面（Vue）から AI を直接呼ばない。**

## 6. 認証

- 認証はミドルウェア（`routes/api.php` のグループ）でかける。コントローラの中でログインを確かめない。
- 方式（Sanctum の SPA 用 cookie 認証か、トークンか）は `docs/api.md` の「認証」で決める。画面の API を呼ぶ部品が方式に左右されるので、画面の担当と相談して早めに決める。
- お客様はログインしない。回答は質問ごとの推測されにくい URL（トークン）で受け付ける。
