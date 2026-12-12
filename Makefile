# よく使うコマンドをまとめる（Windows は WSL の中で使う）。
# make check・make fix・make setup は #81 で足す。

.PHONY: help progress

help: ## 使えるコマンドの一覧
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "  make %-10s %s\n", $$1, $$2}'

progress: ## 担当ごとの進み具合（毎週火曜の MTG の報告用）
	@bash scripts/progress.sh
