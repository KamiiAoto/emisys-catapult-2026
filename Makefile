# よく使うコマンドをまとめる（Windows は WSL の中で使う。make が無ければ `sudo apt install make`）。
# check・fix・setup は Docker のコンテナの中で動かす。progress は手元の gh で動く。
# -T：端末が無くても動くように（AI のエージェントや CI から呼ぶとき）

APP  := docker compose exec -T app
NODE := docker compose exec -T node

# コンテナが止まっていたら、ここで理由を出して止める（4 つとも「落ちた」と出て、原因が分からなくなるのを防ぐ）
# </dev/null：exec が打った人の入力を先に読んでしまわないように（make demo の [y/N] をパイプでも渡せるように）
RUNNING = @$(APP) true </dev/null >/dev/null 2>&1 && $(NODE) true </dev/null >/dev/null 2>&1 || { \
	echo "✗ コンテナが動いていません。make setup（または docker compose up -d）を先に打ってください"; exit 1; }

.PHONY: help setup check fix demo progress

help: ## 使えるコマンドの一覧
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "  make %-10s %s\n", $$1, $$2}'

setup: ## はじめての準備・コンテナの起動（何度打ってもよい）
	@test -f src/.env || cp src/.env.example src/.env
	@# --wait：DB が接続を受け付けるまで待つ（compose.yaml の healthcheck）。待たないと migrate が落ちる
	docker compose up -d --build --wait
	$(APP) composer install
	@# APP_KEY が空のときだけ作る（作り直すと、今のセッションや暗号化した値が読めなくなる）。
	@# 空かどうかは Laravel と同じ読み方で決める（src/app/Console/Commands/EnsureAppKey.php）
	$(APP) php artisan app:ensure-key
	$(APP) php artisan migrate
	@echo "→ http://localhost:8080 を開いてください（node の初回の npm install に 1 分ほどかかる）"

check: ## 終える前に通すチェック（テスト・Pint・PHPStan・ESLint・ビルド）。CI と同じ
	$(RUNNING)
	@failed=""; \
	echo "== テスト"; $(APP) php artisan test || failed="$${failed} テスト"; \
	echo "== Pint（PHP の書き方）"; $(APP) ./vendor/bin/pint --test || failed="$${failed} Pint"; \
	echo "== PHPStan（PHP の静的解析）"; $(APP) ./vendor/bin/phpstan analyse --no-progress --memory-limit=1G || failed="$${failed} PHPStan"; \
	echo "== ESLint（JavaScript / Vue）"; $(NODE) npm run lint || failed="$${failed} ESLint"; \
	echo "== ビルド（Vite。import の書き間違いなど）"; $(NODE) npm run build || failed="$${failed} ビルド"; \
	if [ -z "$${failed}" ]; then echo "✓ 5 つとも通りました"; exit 0; fi; \
	echo "✗ 落ちたもの：$${failed}"; \
	case "$${failed}" in *Pint*|*ESLint*) echo "  Pint・ESLint は make fix で直せることが多い";; esac; \
	exit 1

fix: ## 書き方を自動で直す（Pint と ESLint の --fix）
	$(RUNNING)
	@failed=""; \
	echo "== Pint"; $(APP) ./vendor/bin/pint || failed="$${failed} Pint"; \
	echo "== ESLint --fix"; $(NODE) npm run lint:fix || failed="$${failed} ESLint"; \
	if [ -n "$${failed}" ]; then echo "✗ 自動で直しきれなかったもの：$${failed}（上のメッセージを見て手で直す）"; exit 1; fi

demo: ## 手元の DB を消して、デモの最初の状態（ダミーデータ）に戻す
	$(RUNNING)
	@# DB の中身をすべて消すので、打った人に確かめる（AGENTS.md「やらないこと」）。確かめずに進めるときは make demo YES=1
	@if [ "$(YES)" != "1" ]; then \
		printf "手元の DB の中身をすべて消して、ダミーデータを入れ直します。よいですか？ [y/N] "; read ans; \
		case "$$ans" in y|Y) ;; *) echo "やめました"; exit 1;; esac; \
	fi
	$(APP) php artisan migrate:fresh --seed
	@echo "→ もう一度 GitHub でログインしてください（ログインの記録も消えたため）"

progress: ## 担当ごとの進み具合（毎週火曜の MTG の報告用）
	@bash scripts/progress.sh
