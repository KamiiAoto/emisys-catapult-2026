# 開発の進め方

チームのメンバー向け。はじめての準備は [README の「動かしてみる」](README.md#動かしてみる)、書き方と Issue・PR の決まりは [AGENTS.md](AGENTS.md) を見る。タスクは [GitHub Projects](https://github.com/users/KamiiAoto/projects/1) で管理する（使い方は [docs/project-board.md](docs/project-board.md)）。

## フォルダ構成
```
.
├── compose.yaml        # 開発環境（app / queue / web / node / db）
├── Makefile            # よく使うコマンド（make help で一覧）
├── docker/             # PHP の Dockerfile と nginx の設定
├── src/                # Laravel アプリ本体（Vue は src/resources/js/）
├── docs/               # 設計の文書（API・DB・目印・グラフ・公開など）
├── scripts/            # make progress の中身
├── AGENTS.md           # AI エージェント向けのルール（CLAUDE.md はここを読み込む）
└── .github/            # CI・PR / Issue のテンプレート
```

## よく使うコマンド
| やりたいこと | コマンド |
|---|---|
| 起動 / 停止 | `docker compose up -d` / `docker compose down` |
| artisan | `docker compose exec app php artisan <コマンド>` |
| composer | `docker compose exec app composer <コマンド>` |
| npm | `docker compose exec node npm <コマンド>` |
| **終える前のチェック（5 つまとめて）** | `make check`（テスト・Pint・PHPStan・ESLint・ビルド。CI と同じ） |
| **書き方を自動で直す** | `make fix`（Pint と ESLint の自動修正） |
| テスト | `docker compose exec app php artisan test` |
| コードの整形 | `docker compose exec app ./vendor/bin/pint` |
| PHP の静的解析 | `docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=1G` |
| JS / Vue の Lint | `docker compose exec node npm run lint`（自動修正は `npm run lint:fix`） |
| ログを見る | `docker compose logs -f web app queue node` |
| 担当ごとの進み具合（毎週火曜の MTG の報告） | `make progress`（Docker ではなく手元の `gh` で動く。`project` の権限が要る：`gh auth refresh -h github.com -s project`） |
| デモの最初の状態に戻す | `make demo`（手元の DB を消してダミーデータを入れ直す。**データが消える**ので確かめてから進む。自分をメンバーに入れるには、先に `src/.env` の `DEMO_GITHUB_IDS` に自分の GitHub の数字の ID（名前ではない）を書いておく） |
| DB を空にしてやり直す | `docker compose down -v`（**データが消える**） |

Codex など Claude Code 以外の AI を使う人は、自分の AI の設定で `make check`・`make fix` と、上の表の「テスト」〜「JS / Vue の Lint」の 4 つのコマンドだけを許可しておく（許可しないと、チェックのたびに確認で止まる）。`docker compose exec` を丸ごと許可しない（`docker compose exec app php artisan migrate:fresh` のように、DB を消すコマンドも確認なしで通ってしまうため）。

## 開発の流れ（ブランチ）
```
main     ──────────────●────────────────●──────→  節目ごとに develop を取り込む（動くことが確認できた版）
                       ↑ PR             ↑ PR
develop  ──●───●───●───●───●───●───●───●──────→  ふだんの開発の合流先（既定のブランチ）
           ↑PR ↑PR ↑PR     ↑PR
feature/…  ○───○   ○───○   ○───○                    1つの Issue ごとに develop から切る（例：feature/F1-login）
```
1. やることを Issue にする（テンプレートあり）。
2. **`develop` から**ブランチを切る：`feature/`（機能）・`fix/`（バグ直し）・`docs/`（文書）・`chore/`（設定など）＋ `タスクID-英小文字の短い説明`。例：`feature/F1-login`。タスク ID のない作業は `chore/英小文字の短い説明`（例：`chore/ci-cache`）
   ```bash
   git switch develop && git pull
   git switch -c feature/F1-login
   ```
3. 小さめにコミットして push し、**`develop` 宛て**に PR を出す（既定のブランチが `develop` なので、そのまま作れば宛先は `develop`）。出す前に `/review`（`.claude/skills/review/SKILL.md`）でセルフレビューし、必須を 0 にしてから出す。PR テンプレートの **「確かめ方」** を必ず書き（`/review` の結果もここに貼る）、説明には、必ず 1 つの Issue を `Closes #番号` で書く（Issue が無ければ先に作る）。1 つの PR で終わらない大きな Issue は、先にサブ Issue に分けて、PR はサブ Issue を `Closes` する（`Closes` はマージした瞬間に Issue を閉じるため。途中の PR もボードのカードに出るように）。
4. CI が緑 ＋ 1 人以上の承認で `develop` にマージ。
   - **ほかの PR のブランチから切った PR は、元の PR がマージされたら、`develop` を取り込んで push してから承認を頼む**（`git fetch && git merge origin/develop`）。取り込まないと、承認しても数秒で自動で外れることがある（理由は `The merge-base changed after approval.`。#76・#85 で起きた）。
   - PR の宛先が元の PR のブランチなら、先に宛先が `develop` に変わったことも確かめる（宛先が変わったときも承認は外れる）。
5. マイルストーンの節目（メンターミーティングの前など）に、`develop` → `main` の PR を出して取り込む。`main` は「いつでもデモできる版」。この PR だけは Issue を `Closes` しない（関係する Issue は「なし（develop → main の取り込み）」）。
   - この PR は **「Create a merge commit」でマージする**（Squash・Rebase にしない）。Squash・Rebase だと、GitHub が develop と main を別の履歴と見なし、次の取り込みで同じ変更が差分に出たり、不要なコンフリクトが起きたりする。
6. `main` と `develop` には直接 push しない（どちらも保護している）。

## 開発中につまずきやすいところ
起動やログインで困ったときは、[README の「困ったとき」](README.md#困ったとき)を見る。

- **画面の右上に「モック」と出る**：`src/.env` の `VITE_API_MOCK` が `true`（PR #109 より前に作った `.env` はこのまま）。本物の API にするには `false` にして `docker compose restart node`。
- **ログインしたのに、ダミーデータのプロジェクトが出ない**：ダミーデータ（`docker compose exec app php artisan db:seed`）のメンバーは、ダミーの人（`taro-dev`・`hanako-dev`。GitHub のログインでは入れない）と、`src/.env` の `DEMO_GITHUB_IDS` に書いた人だけ。`DEMO_GITHUB_IDS=自分の GitHub の ID` を書いて `make demo` で入れ直すのがかんたん。DB を消したくないときは、1 回ログインしてから、次で自分をダミーの 2 つのプロジェクト（会議室の予約アプリ・備品の貸し出し管理）のメンバーに足す。**ダミーデータだけを入れた手元の DB で使う**（ほかの人と使う DB・公開用では使わない）。人は名前でなく GitHub の数字の ID（`github_id`）で探す（名前は変えられるため。#90）。`自分の GitHub の ID` を、`https://api.github.com/users/自分の GitHub 名` の `id` の数に書き換える：
  ```bash
  docker compose exec app php artisan tinker --execute='App\Models\User::where("github_id", 自分の GitHub の ID)->firstOrFail()->projects()->syncWithoutDetaching(App\Models\Project::whereIn("name", ["会議室の予約アプリ", "備品の貸し出し管理"])->pluck("id"));'
  ```
- **取込みの PHP のコードを直したのに変わらない**：`docker compose restart queue`（動いているワーカーは古いコードのまま）。
