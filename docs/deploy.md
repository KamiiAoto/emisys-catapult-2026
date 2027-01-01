# 公開（デプロイ）の手順：Laravel Cloud

[Laravel Cloud](https://cloud.laravel.com)（Laravel 公式のホスティング）で公開する。公開先：https://emisys-catapult-2026-develop-fixxpt.laravel.cloud （環境の名前は develop だが、`main` を公開している本番）。**`main` に取り込むと自動でデプロイ**される（Push to deploy）。

```
feature/… ──PR──▶ develop ──PR（節目ごと）──▶ main ──自動──▶ Laravel Cloud（本番）
```

- `main` は保護されていて、CI（Pint・PHPStan・テスト・ESLint・ビルド）が通り、1人が承認しないとマージできない → **CI を通ったものだけが公開される**。

## 公開し直すとき
1. `develop` から `main` への PR を出し、レビューを受けて取り込む。
2. Laravel Cloud の **Deployments** で、デプロイが「Deployed」になったことを確かめる。
3. 公開した URL を開いて、ログインと主な画面が動くことを確かめる。

## Laravel Cloud の設定（最初に1回、リポジトリの持ち主が行う）

| 項目 | 値 | 補足 |
|---|---|---|
| リポジトリ | `KamiiAoto/emisys-catapult-2026` | GitHub と連携して選ぶ |
| **ルートディレクトリ** | **`src`** | Laravel 本体が `src/` にあるため。アプリを作るときに、リポジトリのフォルダ一覧から選ぶ（モノレポの扱い）。ここを間違えるとビルドが失敗する |
| ブランチ | `main` | Push to deploy をオン |
| 地域 | Tokyo（アプリとデータベースの両方） | |
| PHP | 8.5 | **既定は 8.6 なので 8.5 に変える**（環境の General Settings → Runtime）。`docker/php/Dockerfile` と CI（`.github/workflows/ci.yml`）にそろえる。変えるときは3か所とも |
| Node | 22 | **既定は 26 なので 22 に変える**（同じ General Settings の Node version）。`compose.yaml` の node と CI にそろえる。ビルドの `npm ci`・`npm run build` で使う |
| データベース | Laravel MySQL 8.4 | 開発環境（`compose.yaml` の `mysql:8.4`）とそろえる |
| ビルドのコマンド | `composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader`<br>`npm ci --audit false`<br>`npm run build` | Vue の画面はここで作られ、Laravel から配信される |
| デプロイのコマンド | `php artisan migrate --force` | DB のテーブルを最新にする |

### 環境変数（Laravel Cloud の画面だけに入れる。リポジトリには入れない）
環境の **Settings → Environment variables** に2つの欄がある。

**Injected variables（Laravel Cloud が自動で入れる。編集できない）**
| 名前 | 中身 |
|---|---|
| `APP_URL` | 公開した URL（`https://….laravel.cloud`）。`"…"` で囲まれて表示されるが、Laravel が読むときに外れる |
| `DB_HOST`・`DB_PASSWORD` など | データベースをアプリにつなぐと入る |
| そのほか | `APP_NAME`・ログの設定など。画面の Reveal secrets で確かめられる |

**Custom environment variables（自分で入れる。`KEY=value` を1行ずつ）**
| 名前 | 値 |
|---|---|
| `APP_ENV` | `production`（Injected にあれば不要） |
| `APP_DEBUG` | `false`（Injected にあれば不要） |
| `APP_KEY` | `base64:…`（下を参照） |
| `APP_NAME` | `karitore`。画面の左上とタブに出る製品名。Injected の値（`emisys-catapult-2026`）をわざと上書きする（下を参照） |
| `SESSION_DRIVER`・`QUEUE_CONNECTION` | `database`（データベースをつなぐときの画面で勧められ、チェックを入れたままにすると入る）。期限の切れたセッションは自動では消えず、`sessions` の表に残る（理由と消し方は `config/session.php` の `lottery`） |
| `GITHUB_CLIENT_ID`・`GITHUB_CLIENT_SECRET` | GitHub でログインするための **公開用の** OAuth App の値（下を参照。`config/services.php` の `github`）。戻り先は `APP_URL` ＋ `/auth/github/callback` で決まるので、別の変数は要らない |
| `SANCTUM_STATEFUL_DOMAINS` | 公開先のアドレス（`https://` を付けない。例：`xxxx.laravel.cloud`）。画面からの API にログインのクッキーを使うため（`docs/api.md` 4章） |
| `DB_QUEUE_RETRY_AFTER` | `360`（`.env.example` と同じ）。ワーカーの時間切れ（300 秒）より長くする。短いと、長い取込みを別のワーカーが拾い直して 2 回動く |
| `AI_PROVIDER`・`AI_MODEL`・`AI_API_KEY` | 質問案の AI（A1）。`groq`・`openai/gpt-oss-120b`・Groq の API キー（`config/ai.php`）。どれかが空なら AI は呼ばず、7-1 は `not_configured` を返す（ただし、送るコードの 1 行を 1 つに選べない仮置きは `invalid_input`。`docs/api.md` 7-1）。キーは手元の `.env` の値を使い回さず、公開用に作る |
| `AI_TIMEOUT_SECONDS`・`AI_MONTHLY_LIMIT` | 空なら 30（秒）・100（プロジェクトごとの月の回数）。回数は、返事を待っている頼みもキャッシュで数えるので、`CACHE_STORE` は `database`（`.env.example` と同じ）か `redis` にする（`file`・`array` では、同時に来た頼みを数えそこねる） |
| `AI_DAILY_LIMIT_PER_USER`・`AI_DAILY_LIMIT` | 空なら 20（1 人の 1 日の回数）・90（アプリ全体の 1 日の回数）。日本時間の 0 時に 0 へ戻る。Groq の無料枠は組織全体で 1 日 100 回で、手元で使った分もそこに入る（手元と公開先の回数は、別々に数える） |

- `APP_KEY` は、Custom の欄にすでに入っていればそのままでよい。なければ手元で `docker compose exec app php artisan key:generate --show` を実行し、出てきた `base64:…` を貼る。開発用の `.env` の値は使い回さない。
- Custom に Injected と同じ名前を書くと上書きになる（画面に「You are overwriting … injected variable」と出る）。わざと変えるとき以外は書かない。`APP_NAME` と `SESSION_DRIVER=database` はわざと上書きしている（製品名を出すためと、セッションを DB に置く前提で作っているため）。
- `APP_NAME` を変えると、セッションとキャッシュの名前も変わる。全員がログインし直しになり、AI の 1 日の回数は、その日だけ 0 から数え直しになる。
- 値を変えたら、もう一度デプロイしないと反映されない。
- 公開先には `DEMO_GITHUB_IDS` を入れない。ダミーデータ（`DatabaseSeeder`）だけが使う値で、公開先ではシーダーを動かさない。

### キューのワーカー
取込み（K2 #30）はキューのジョブで動く。公開先でも、キューのワーカーを動かす（手元では compose の `queue` コンテナ）。無いと、取込みが `processing` のまま進まない（15 分たつと失敗にして、取り込み直せる）。

| 項目 | 値 |
|---|---|
| 置き場所 | アプリのクラスタの **Background processes** → New → **Queue worker** のタブ |
| 入れる値 | connection `database`、`--timeout` 300、`--tries` 1、Processes 1（ほかは画面のまま） |
| できるコマンド（画面の Preview） | `php artisan queue:work database --sleep=10 --timeout=300 --tries=1` |

- Laravel Cloud の **Managed queue** は使わない。同じジョブが 2 回届くことがあり、取込みの `tries = 1` の前提と合わない（2026-12-15 に決めた）。また、Managed queue の Flex（計算資源の種類）では 1 つのジョブが 90 秒までで、取込み（最長 300 秒）が収まらないこともある。
- 取込みは、zip を一時フォルダに展開して同じジョブの中で使い切るので、ワーカーとアプリでディスクを共有しなくてよい。
- 15 分を過ぎて止まった取込みは、同じプロジェクトで次の取込みを始めるときに失敗に直す（`ImportController::failStaleImports`）。スケジューラ（`schedule:run`）は要らない。

### GitHub の OAuth App（GitHub でログインするため）
GitHub の **Settings → Developer settings → OAuth Apps → New OAuth App** で作る。**手元用と公開用を別々に作る**。1 つの App に戻り先を複数入れることもできるが、分けておけば、手元の `.env` から secret が漏れても公開先は無事なため。

| | 手元用 | 公開用 |
|---|---|---|
| Homepage URL | `http://localhost:8080` | `APP_URL` と同じ |
| Authorization callback URL | `http://localhost:8080/auth/github/callback` | `APP_URL` ＋ `/auth/github/callback` |
| 値を入れる所 | 各自の `.env`（各自が自分の GitHub で作ってよい） | Laravel Cloud の Custom environment variables |

- Client secret は作ったときに 1 回だけ表示される。リポジトリ・Discord には貼らない。

## 安全対策の確認（O3 #36）
公開する前に、次を満たしているかを確かめる。コードを変えたら、ここも見直す。

| 項目 | 満たし方 | 確かめる場所 |
|---|---|---|
| API はログインが必須 | お客様の回答の 2 本（`GET /api/answer`・`POST /api/answer/questions/{question}`）のほかは、`auth:sanctum` の中に置く。プロジェクトの物は、メンバーでなければ 403 | `src/routes/api.php`、`OpenApiRoutesTest`、`ProjectPolicyTest` |
| 回答 URL は推測されにくい | `random_bytes(32)` から作る 64 文字 | `src/app/Support/AnswerLink.php` の `issue()`、`AnswerLinkApiTest` |
| 回答 URL を DB に平文で置かない | 探すのは SHA-256（`projects.answer_token_hash`）。メンバーに見せるための元の文字は、暗号化して `projects.answer_token` に入れる | `AnswerLink.php`、`src/app/Models/Project.php` |
| 回答 URL を止められる | 作り直すと、前の URL はその時から 404 になる。質問ごとに、期限は 14 日・回答は 1 回だけ | `AnswerLink.php` の `ensureUsable()`、`AnswerLinkApiTest`、`AnswerStoreApiTest` |
| 回答 URL の文字をログに残さない | `/answer#文字` の形にし、API へは `X-Answer-Token` ヘッダーで送る。Laravel Cloud の例外報告では、このヘッダーを伏せる | 下の「回答 URL とログ」、`src/bootstrap/app.php`、`CloudExceptionReportTest` |
| 回答の API の回数 | 2 本を合わせて、同じ IP から 1 分に 300 回まで。超えたら 429。同時に来た分だけ、300 回を少し超えることがある。CSRF が合わない POST は、数える前に 419 で断る（回答は保存されないが、`sessions` の行は増える）。`GET /sanctum/csrf-cookie` と、回答ページのほかの画面の URL には回数の上限が無く、クッキーなしで開くたびに `sessions` の行が 1 つ増える。増えた行は、期限が切れても自動では消えない（消し方は `src/config/session.php` の `lottery`） | `src/app/Providers/AppServiceProvider.php`、`AnswerLinkApiTest` |
| AI の呼び出し回数 | プロジェクトごとに月 100 回、1 人 1 日 20 回、アプリ全体で 1 日 90 回 | `src/config/ai.php`、`AiDailyLimitTest`、`A1GroqQuestionGeneratorTest` |
| 部品の脆弱性 | `composer audit --locked`・`npm audit` が 0 件 | 公開の前に打つ |
| キーは環境変数だけ | 本番のキーとパスワードは、Laravel Cloud の環境変数だけに置く。Git に入れるのは、`.env.example` の項目名と、手元の開発用 DB のパスワード（`.env.example`・`compose.yaml`）だけ。利用者の GitHub のトークンは、DB に暗号化して入れ、API では返さない | `src/config/ai.php`、`src/app/Models/User.php` |

## 回答 URL とログ
お客様用の回答 URL の文字は、ログインの代わりの鍵になる。`/answer#文字` の形にして、Laravel Cloud の Access logs（手元では nginx のログ）に残らないようにしている（#244。`docs/api.md` 8章）。Laravel Cloud の例外報告はリクエストのヘッダーも送るので、`X-Answer-Token` は伏せる設定にしている（`src/bootstrap/app.php`）。

- お客様のブラウザの履歴には残る。URL を知った人は、だれでも開ける。漏れたと思ったら、URL を作り直す（`docs/api.md` 5-8）。
- #244 より前に渡した `/answer/文字` の形の URL は開けない。`/answer/` を `/answer#` に書き換えて渡し直す。前の形で開かれた文字はログに残っているので、本番で使った URL は作り直す。

## 費用
- 最初の 1 か月（31 日）は無料（$5 分の利用クレジット付き）。その後は Starter プラン（月額＋使った分）。最新の料金は [料金ページ](https://laravel.com/cloud/pricing) で確認する。
- 使っていないときに止まる設定（アプリ・データベースのスケールトゥゼロ）をオンにすると安く済む。最初のアクセスが少し遅くなる。
- 本番のアプリはこの設定をオンにしている（2026-12-21）。止まるとキューのワーカーも一緒に止まり、実行中の取込みが途中で切られることがある。キューにジョブを積んだだけでは起きない。取込みが終わるまでは、プロジェクトの画面を開いたままにする（画面が 2 秒ごとに結果を聞きに行くので止まらない）。途中で切られた取込みは、15 分たてば取り込み直せる。

## うまくいかないとき
- **ビルドが失敗する**：ルートディレクトリが `src` になっているか。`npm run build` が手元（`docker compose exec node npm run build`）で通るか。
- **500 エラー**：Laravel Cloud の Logs を見る。`APP_KEY`・DB の接続・`migrate` の失敗が多い。
- **画面が真っ白**：ビルドのコマンドに `npm run build` が入っているか。
- **`php artisan db:show` で MySQL が `8.0.39` と出る**：DB の手前の中継が名乗る番号で、DB 本体は 8.4（Percona Server。MySQL 8.4 の互換版）。本当の版は、環境の Commands → Open console で `php artisan tinker --execute="dump(DB::selectOne('select version() v, @@version_comment c'));"` を打つと出る（2026-12-21 は `8.4.7-7`）。

## 検証環境（必要になったら）
`develop` 用の環境を Laravel Cloud に足せば、`develop` に取り込むたびに検証環境へ自動でデプロイできる。環境ごとに費用がかかるので、今は `main`（本番）だけにしている。
