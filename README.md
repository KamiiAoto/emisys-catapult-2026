# karitore

お客様の回答を待つ間に**仮に決めた仕様（仮置き）**を、質問・回答・直すコードの場所までつなげて管理する Web アプリ。

> **この README は更新予定。** 製品名と紹介動画はまだ案で、画面の説明も開発に合わせて直す。

<!-- 紹介動画：PR の入力欄に添付してできた URL（https://github.com/user-attachments/assets/…）を、下の「準備中」の行と置き換えて 1 行だけで貼り、次の文を添える
紹介動画（案・約 30 秒・音なし）。流れを伝えるための演出を含む。実際にコードを直すのは開発者で、アプリが自動で書き換えることはない。
-->
紹介動画は準備中。

[公開中のアプリ](https://emisys-catapult-2026-develop-fixxpt.laravel.cloud) ・ [動かしてみる](#動かしてみる) ・ [文書](#文書) ・ [開発に参加する](CONTRIBUTING.md)

NEXT ENGINEER CATAPULT 2026 のチーム開発（メンター企業：株式会社エミシス、4 人チーム）。

## 解決したいこと
開発中に仕様が決まらないと、「ひとまずこの値」で作り進めることがある。これが増えると、どこが仮なのか分からなくなり、回答が来てもコードを直し忘れる。

karitore では、仮に決めた場所の上に、番号付きの目印を 1 行書いておく。

```php
// KARI(Q-001): 予約できる時間の単位が分からないので、ひとまず 30 分刻みにしている
public const SLOT_MINUTES = 30;
```

この番号で、仮に決めた理由・お客様への質問・回答・直す場所がつながる。

## できること
1. **見つける**：GitHub のリポジトリを取り込み、目印を集めて一覧にする。
2. **聞く**：お客様への質問の案を AI が作る。開発者が確かめて直し、お客様の回答ページに追加する（手で書いてもよい）。
3. **答えてもらう**：お客様は、プロジェクトに 1 つの URL を開き、付箋の形で並んだ質問に答えて、まとめて送る。ログインは要らない。
4. **直す**：回答と、直すコードの場所を並べて見られる。関係するコードのつながりは、グラフでたどれる。
5. **直し忘れない**：「回答済み・未修正」が一覧に残る。直したコードを取り込むと、差分から確かめられたものは「修正済み」になる。

## 仕組み
```mermaid
flowchart LR
    dev["開発者<br>（GitHub でログイン）"] --> app
    customer["お客様<br>（回答用の URL）"] --> app
    app["画面 Vue 3<br>API Laravel 13"] --> db[("MySQL 8.4")]
    app -- 取込みを頼む --> queue["キューのワーカー"]
    queue -- コードを読む --> github["GitHub"]
    queue --> db
    app -- 質問の案を頼む --> ai["AI"]
```

| | 使うもの |
|---|---|
| バックエンド | PHP 8.5 / Laravel 13 |
| フロントエンド | Vue 3（Vite、Tailwind CSS） |
| DB | MySQL 8.4 |
| 開発環境 | Docker（Compose） |
| CI | GitHub Actions（テスト・Pint・PHPStan・ESLint・ビルド） |
| 公開 | Laravel Cloud（`main` に取り込むと自動でデプロイ） |

## 動かしてみる
必要なもの：Git、Docker Desktop、make、GitHub のアカウント。

> Windows は WSL2 も要る。**clone も `make` も WSL の中で**行う（make が無ければ `sudo apt install make`）。

### はじめての準備
**1. 起動する**

```bash
git clone https://github.com/KamiiAoto/emisys-catapult-2026.git
cd emisys-catapult-2026
make setup
```

http://localhost:8080 を開いて、ログイン画面が出れば OK（最初はイメージの用意などで 5 分ほどかかる）。PC を再起動したあとなど、止まったときも `make setup` でよい。

> Windows（WSL）で 500 のエラーが出たら、`docker compose exec app chown -R www-data:www-data storage bootstrap/cache` を打って、開き直す。

**2. GitHub でログインできるようにする**

1. [GitHub の OAuth App を作る画面](https://github.com/settings/applications/new)で、手元用の App を作る。

   | 欄 | 値 |
   |---|---|
   | Application name | 自由（例：`karitore-local`） |
   | Homepage URL | `http://localhost:8080` |
   | Authorization callback URL | `http://localhost:8080/auth/github/callback` |

2. `src/.env`（`make setup` が作る）の次の 3 行に、値を書く。

   ```bash
   GITHUB_CLIENT_ID=      # 作った App の Client ID
   GITHUB_CLIENT_SECRET=  # 作った App の Client secret（表示は 1 回だけ）
   DEMO_GITHUB_IDS=       # 自分の GitHub の数字の ID。https://api.github.com/users/自分の GitHub 名 の id
   ```

3. 設定を読み直す。

   ```bash
   docker compose exec app php artisan config:clear
   ```

**3. 見本のデータを入れる**

```bash
make demo
```

**手元の DB を空にしてから**入れ直すので、確認に `y` と答える。http://localhost:8080 から GitHub でログインし、「会議室の予約アプリ」が一覧に出れば準備は終わり。

### 触ってみる
- **開発者の画面**：「会議室の予約アプリ」を開くと、目印 10 個分の仮置きと、それぞれの状態が見られる。
- **お客様の画面**：http://localhost:8080/answer#demo-token を開くと、ログインせずに質問に答えられる。
- **AI の質問案**：使うには `src/.env` の `AI_PROVIDER`・`AI_MODEL`・`AI_API_KEY` を入れる（値は [docs/deploy.md](docs/deploy.md)）。空のままでも、質問は手で書ける。

### 自分のコードで使う
試すだけなら、見本のリポジトリ（https://github.com/KamiiAoto/emisys-sample-reservation ）の URL をそのまま使える（1 と 6 は飛ばす）。

1. 仮に決めたコードのすぐ上の行に、目印を書いて GitHub に push する（書き方と、読める言語は [docs/marker.md](docs/marker.md)）。
2. 「プロジェクトを追加」で、リポジトリの URL を入れて作り、コードを取り込む。
3. 仮置きの一覧から 1 件を開き、質問を作って「回答ページに追加」を押す。
4. プロジェクトの画面で回答ページの URL をコピーし、お客様に渡す（アプリからお客様への通知は無い）。
5. 回答が届くと、「回答済み・未修正」になる。
6. 回答に合わせてコードを直し、目印を消して push し、もう一度取り込む。目印とその下の 1 行の変化から直したと分かれば「修正済み」になる。ならないときは、仮置きの画面で「修正済みにする」を押す。

## 画面
| 画面 | 使う人 | できること |
|---|---|---|
| プロジェクト一覧 | 開発者 | プロジェクトを作る。状態ごとの仮置きの数を見る |
| プロジェクト | 開発者 | コードを取り込む。メンバーを足す。回答ページの URL をコピーする・作り直す |
| 仮置き一覧 | 開発者 | 状態や警告で絞り込む。次に使う目印の番号を見る |
| 仮置き詳細 | 開発者 | 直す場所・理由・履歴・コード構造グラフを見る。質問を作る |
| 質問詳細 | 開発者 | 回答を見る。質問を取り下げる |
| 回答ページ | お客様 | 付箋を動かしたり束ねたりしながら質問に答え、まとめて送る |

## 困ったとき
| 起きたこと | すること |
|---|---|
| 8080 / 5173 番が使用中 | その番号を使っているほかのアプリを止める（番号を変えると、ログインや画面の表示が動かなくなる） |
| 3307 番が使用中 | `compose.yaml` の `db` の `ports` の左側の番号を変える |
| `storage` に書けない（Linux・WSL） | `docker compose exec app chown -R www-data:www-data storage bootstrap/cache` |
| 画面が真っ白 | `docker compose logs node` で Vite が起動しているか見る |
| `.env` を変えたのに反映されない | `docker compose exec app php artisan config:clear` |
| ログインしたのに見本のプロジェクトが出ない | `DEMO_GITHUB_IDS` が数字の ID か確かめ、`make demo` をもう一度打つ |
| 「取り込み中」のまま終わらない | `docker compose logs queue` で止まった理由を見る |

## 文書
| 読みたいこと | 場所 |
|---|---|
| 開発の進め方・コマンド・ブランチ | [CONTRIBUTING.md](CONTRIBUTING.md) |
| AI エージェント向けのルール | [AGENTS.md](AGENTS.md) |
| 層と境界のルール | [docs/architecture.md](docs/architecture.md) |
| API | [docs/api.md](docs/api.md) |
| DB | [docs/db.md](docs/db.md) |
| 目印の書き方 | [docs/marker.md](docs/marker.md) |
| コード構造グラフ | [docs/graph.md](docs/graph.md) |
| 公開の手順と安全対策 | [docs/deploy.md](docs/deploy.md) |
