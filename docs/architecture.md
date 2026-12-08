# 層と境界のルール

DB・API・画面を別々の人が作っても、1か所の変更がほかの人の作業に広がらないようにするための約束（案）。合わないところがあれば PR で直してください。

## 1. API ⇄ DB：モデルをそのまま返さない
- API のレスポンスは `app/Http/Resources/` の `JsonResource` を通す。`return $model;` は書かない。
  - そのまま返すと DB の列名がそのまま JSON に出て、テーブルを変えたときに画面まで壊れる。
- テーブルを変えたら、まず Resource を直して JSON の形が変わらないようにする。

## 2. 例の JSON をモックとテストで共有する
- `docs/api.md` の例は `src/resources/api-examples/` にファイルで置き、画面のモックとバックのテストの両方がそれを読む。
- バックのテストでは `Tests\Concerns\AssertsApiExample` の `assertMatchesApiExample('<リソース>/<名前>', $response)` で、レスポンスが例と同じ形（キーと型）かを確かめる。値は比べない。
  - 例にないキーがあると落ちる。例の null は「null だけ」の意味。null になりうる値は、配列の中なら値が入った要素と null の要素を例に並べ、単体のレスポンスなら例のファイルを分けて `assertMatchesApiExample(['projects/show', 'projects/show-archived'], $response)` のように複数渡す（どれか1つと同じ形なら通る。詳しくはトレイトのコメント）。
  - 見るのは形だけ。ステータスコードは `$response->assertOk()` などで別に確かめる。
  - `{}` と `[]` を区別するため、レスポンス（`TestResponse`）か JSON の文字列を渡す。PHP の配列は渡せない。

## 3. そのほか
- 状態を変える処理（複数のテーブルや履歴にまたがるもの）は1か所に集め、2か所に書かない。
- AI など外部サービスはサーバ側から呼び、API キーは `.env` だけに置く。
