# DB 設計

- タスク：C1（Issue #5）。マイグレーション・モデルは D1（Issue #12）でこの文書どおりに作る。
- 2026-12-07 のチーム MTG で決めた形（案 v2）に、12/08 に決まったこと（PR #54・#55・#56 でのやりとり、取込みは GitHub の OAuth）を重ねた版。
- **19 の表**：アプリの本体 10 表＋AI の呼び出し記録 1 表＋コード構造グラフ 4 表＋G3/G7 未確認候補 1 表＋根拠文書索引 1 表＋参考事例 2 表。
- グラフの 4 表の列は G1（#29）で決めた（§3）。PR #218 で G3/G7 の未確認候補を確定グラフと分離して保存する `graph_review_candidates` 表と `graph_runs.candidate_scan_status` 列を追加し、PR-A で由来・経由変数・比較式・根拠状態列と `import_evidence_documents` 表を追加し、PR-B で構造特徴列（`000009`）と `review_precedents` / `review_precedent_feedbacks` 表（`000004` / `000005` / `000008`）を追加した。
- 変えたいところがあれば、黙って外さずに、先にこの文書を直す PR を出す（`docs/architecture.md` と同じ）。

## 1. ER 図
```mermaid
erDiagram
    users ||--o{ project_user : ""
    projects ||--o{ project_user : ""
    projects ||--o{ imports : "取り込む"
    projects ||--o{ karis : "持つ"
    imports ||--o{ karis : "初めて見つけた"
    imports ||--o{ kari_locations : "その回に見つけた目印"
    imports |o--o{ kari_status_histories : "その回に変わった状態"
    karis ||--o{ kari_locations : "場所の記録"
    karis ||--o{ kari_status_histories : "状態の履歴"
    karis ||--o{ questions : "持つ"
    questions ||--o{ question_options : "選択肢"
    questions ||--o{ answers : "受け取る"
    question_options |o--o{ answers : "選ばれる"
    karis ||--o{ ai_requests : "AI を呼んだ記録"
    questions |o--o{ ai_requests : "作った案"
    ai_requests |o--o{ questions : "今の下書きに使っている案"
    imports ||--o{ graph_runs : "その版の地図"
    imports ||--o{ import_evidence_documents : "同版の根拠文書索引"
    graph_runs ||--o{ graph_nodes : "点"
    graph_runs ||--o{ graph_edges : "辺"
    graph_nodes ||--o{ graph_edges : "両端"
    graph_runs ||--o{ graph_kari_links : ""
    graph_runs ||--o{ graph_review_candidates : "G3/G7 未確認候補"
    graph_nodes |o--o{ graph_review_candidates : "包含ノード（任意）"
    kari_locations ||--o{ graph_kari_links : "目印の場所"
    graph_nodes |o--o{ graph_kari_links : "結び付いた点"

    users {
        bigint id PK
        string name "名前"
        string email UK "GitHub のメアド（空でもよい）"
        string remember_token "ログインしたまま用（空でもよい）"
        bigint github_id UK "GitHub のユーザー ID"
        string github_login "GitHub のユーザー名"
        text github_token "リポジトリを読むトークン（暗号化して保存。空でもよい＝公開リポジトリだけ読める）"
    }
    project_user {
        bigint project_id PK,FK
        bigint user_id PK,FK
        datetime created_at "メンバーになった日時"
    }
    projects {
        bigint id PK
        string name "プロジェクト名"
        text description "説明（空でもよい）"
        string repository_url "GitHub のリポジトリの URL（空でもよい。取り込むときに入れられる）"
        bigint created_by FK "users"
        text answer_token "お客様用の回答 URL のトークン（暗号化して保存。後から見せるため）"
        char answer_token_hash UK "回答 URL のトークンの SHA-256（URL から探すため）"
    }
    imports {
        bigint id PK
        bigint project_id FK
        bigint imported_by FK "users（この人のトークンで読む）"
        string source_type "git（zip は予備。§8）"
        string source "URL かファイル名"
        string commit_sha "読んだコミット（空でもよい）"
        char manifest_sha256 "取り込んだファイル一覧の指紋（途中・失敗のときは空）"
        string status "processing／succeeded／failed"
        json warnings "K1 の warnings と、K2 が足す警告（途中・失敗のときは空）"
        text error_message "失敗した理由（空でもよい）"
        string declared_version "取込み設定から検出した対象版（PR-A・空可）"
        string declared_scope "取込み設定から検出した対象スコープ（PR-A・空可）"
        datetime created_at "取り込んだ日時"
    }
    karis {
        bigint id PK
        bigint project_id FK
        string code "Q-001（project_id と組で一意）"
        text description "目印の説明（最新で上書き。説明のない目印なら空）。候補採用は採用時に入れた説明で、取込みでは変わらない"
        text reason "理由（画面で入力。入れるまで空）"
        text alternatives "ほかの候補（画面で入力。入れるまで空）"
        string status "unasked／asked／answered／fixed"
        bigint first_import_id FK "初めて見つけた取込み（空にできない）"
        string source_type "marker（既定）／candidate_adopted（PR-C）"
        bigint source_candidate_id "採用元 graph_review_candidates.id（PR-C・空可）"
        bigint source_import_id "採用時の import_id（PR-C・空可）"
        string source_commit_sha "採用時の commit_sha（PR-C・空可）"
        bigint adopted_by FK "採用者 users.id（PR-C・空可）"
        datetime adopted_at "採用日時（PR-C・空可）"
        string reconcile_status "matched／changed_matched／ambiguous_hold／not_found_hold（PR-C・空可）"
        text reconcile_note "再取込み照合の説明（PR-C・空可）"
        bigint reconcile_import_id "直近照合の import_id（PR-C・空可）"
        string reconcile_commit_sha "直近照合の commit_sha（PR-C・空可）"
    }
    kari_locations {
        bigint id PK
        bigint import_id FK
        bigint kari_id FK
        string file_path "一番上からの相対パス（/ 区切り・1024 文字まで）"
        int line "拾ったコード行の行番号"
        text snippet "拾ったコード行"
        char snippet_hash "SHA-256"
        text description "その回の目印の説明（説明のない目印なら空）。候補採用は karis.description の写し"
        boolean marker_present "false は目印だけ消えた（候補採用はいつも false）"
    }
    kari_status_histories {
        bigint id PK
        bigint kari_id FK
        string from_status "前（最初は空）"
        string to_status "後"
        string cause "import／question_sent／question_withdrawn／answered／manual"
        bigint changed_by FK "users（自動のときは空）"
        bigint import_id FK "状態を変えた取込み（取込みで変わったときだけ）"
        text note "メモ（空でもよい）"
        datetime created_at "変えた日時"
    }
    questions {
        bigint id PK
        bigint kari_id FK
        bigint ai_request_id FK "今の下書きに使っている AI 案（手で書いたら空）"
        text ai_body "AI の案（そのまま残す。手で書いたら空）"
        text body "質問の文（下書きの間は直せる。送るまでは空でもよい）"
        text dev_note "開発者向けメモ（空でもよい）"
        string status "draft／sent／closed"
        bigint created_by FK "users"
        bigint sent_by FK "users（送信＝承認。送るまで空）"
        datetime sent_at "送信日時（送るまで空）"
        char answer_token_hash UK "使わない（質問ごとの URL をやめた。#231。前の値が残っている行がある）"
        datetime answer_token_expires_at "質問の期限（送るまで空）"
    }
    question_options {
        bigint id PK
        bigint question_id FK "下書きの間から持つ"
        string label "A／B／C"
        text body "選択肢の文（AI の label）"
        int sort_order "並び順"
    }
    answers {
        bigint id PK
        bigint question_id FK "1 つの質問に 1 行（unique）"
        bigint question_option_id FK "選んだ選択肢（空でもよい）"
        text body "自由記述（空でもよい）"
        string respondent_name "回答者の名前（任意）"
        datetime created_at "回答日"
    }
    ai_requests {
        bigint id PK
        bigint kari_id FK
        bigint question_id FK "どの質問のために呼んだか（下書きが無いときに失敗したら空）"
        bigint requested_by FK "users"
        string status "candidate／not_configured／invalid_input／invalid_output／timeout／provider_error／budget_exceeded"
        string provider "使ったサービス（AI に送らなかったときは空）"
        string model "使ったモデル（AI に送らなかったときは空）"
        string prompt_version "プロンプトの版（AI に送らなかったときは空）"
        char input_hash "AI に渡した入力の指紋（入力が不正で作れなかったときは空）"
        int input_tokens "入力トークン数（返事がなかったときは空）"
        int output_tokens "出力トークン数（返事がなかったときは空）"
        json response "AI の返事全体（返事がなかったときは空）"
        datetime created_at "呼んだ日時"
    }
    graph_runs {
        bigint id PK
        bigint import_id FK
        string status "processing／succeeded／failed"
        string extractor_version
        string coverage_status "解析が終わるまで空"
        json coverage_detail "解析結果・診断（空でもよい）"
        string candidate_scan_status "not_analyzed／completed／partial（PR #218）"
    }
    graph_nodes {
        bigint id PK
        bigint graph_run_id FK
        string node_key "run と組で一意"
        string type
        string name
        string path
        int start_line
        int end_line
    }
    graph_edges {
        bigint id PK
        bigint graph_run_id FK
        string edge_key "run と組で一意"
        string type
        string status
        string origin
        string site_path "空でもよい"
        int site_line "空でもよい"
        bigint source_node_id FK "(graph_run_id, id) で参照"
        bigint target_node_id FK "(graph_run_id, id) で参照"
    }
    graph_kari_links {
        bigint id PK
        bigint graph_run_id FK
        bigint kari_location_id FK
        bigint node_id FK "(graph_run_id, id) で参照・空でもよい"
        string match_level "空でもよい"
        string precision "空でもよい"
        string basis
        string reason "空でもよい"
        string status "linked／ambiguous／out_of_scope／unmatched（stale は G2 が返すだけで保存しない）"
    }
    graph_review_candidates {
        bigint id PK
        bigint graph_run_id FK
        bigint node_id FK "(graph_run_id, id) で参照・空でもよい"
        string file_path "相対パス（1024 文字まで）"
        char file_path_sha256 "SHA-256（索引・照合用）"
        int start_line
        int end_line
        int start_offset "元ソースの開始バイト位置"
        int end_offset "元ソースの終了バイト位置"
        string constant_name "self:: 定数名（非定数候補は空可）"
        string match_kind "direct／local_var_hop／config_hop／literal_direct／calc_*（PR-A）"
        string origin_kind "class_const／config_key／literal_int 等（PR-A）"
        string origin_symbol "由来シンボル（PR-A・空可）"
        string origin_value "由来値（PR-A・空可）"
        string origin_status "resolved_in_class／resolved_in_config 等（PR-A）"
        string origin_file "由来ファイル（PR-A・空可）"
        int origin_start_line "由来開始行（PR-A・空可）"
        int origin_end_line "由来終了行（PR-A・空可）"
        int origin_start_offset "由来開始オフセット（PR-A・空可）"
        int origin_end_offset "由来終了オフセット（PR-A・空可）"
        char origin_content_sha256 "由来ファイル SHA-256（PR-A・空可）"
        string via_variable "経由変数名（PR-A・空可）"
        int via_start_line "経由代入の開始行（PR-A・空可）"
        int via_end_line "経由代入の終了行（PR-A・空可）"
        int via_start_offset "経由代入の開始オフセット（PR-A・空可）"
        int via_end_offset "経由代入の終了オフセット（PR-A・空可）"
        string operator "比較／計算演算子"
        string side "left／right"
        text comparison_expression "比較・計算式の抜粋（PR-A・空可）"
        string enclosing_scope "包含スコープID（空でもよい）"
        text snippet "対象行の引用"
        char content_sha256 "対象ファイルの SHA-256"
        string status "review_candidate"
        string evidence_status "insufficient 等（PR-A）"
        string uncertainty_reason "保留理由（PR-A・空可）"
        string literal_guard_fingerprint "対象文と外側分岐経路を含むリテラル再照合用 literal_guard_v3 SHA-256（空可・API 非公開）"
        string origin_expression_fingerprint "数値式は従来の origin_expression_v1、その他の宣言式は非評価ASTの origin_expression_v2 SHA-256（空可・API 非公開）"
        boolean is_candidate_only "常に true"
        boolean confirmed_kari "抽出時は false。採用した候補の行だけ true（再取込みで作り直した行は false）"
        boolean g7_verified "G7 参照検証通過"
        string g7_outcome "candidate／rejected 等"
        string g7_classification "G7 分類（空でもよい）"
        char g7_request_binding "G7 要求バインディング（空でもよい）"
        string overlaps_kari_code "重複する既知KARI番号（空でもよい）"
        string overlap_reason "重複理由（空でもよい）"
        boolean counts_as_new "未リンク比較候補として計上するか"
        string origin "抽出器識別子"
    }
    import_evidence_documents {
        bigint id PK
        bigint import_id FK
        string path "相対パス（1024 文字まで）"
        char path_sha256 "パスの SHA-256"
        string doc_kind "spec／readme／pr_record 等"
        string title "文書タイトル"
        text content "本文"
        char content_sha256 "本文の SHA-256"
        string declared_version "文書が宣言する対象版（空可）"
        string declared_scope "文書が宣言する対象スコープ（空可）"
        json metadata_json "抽出メタデータ（空可）"
    }
```
- `created_at`・`updated_at` はどの表にも Laravel が付ける（図には意味のあるものだけ書いた）。
- グラフの 4 表の文字数と、どの run を読むかは、§3 の「グラフの 4 表の列と、読む側の決まり」に書いた。

## 2. 表の役割
| 表 | 何を持つか | 主に使う Issue |
|---|---|---|
| `users` | 開発者（お客様はログインしないので入らない）。GitHub でログインした人と、そのトークン | B1 #20 |
| `project_user` | プロジェクトのメンバー。役割は持たない。作った人も入れる | B2 #21 |
| `projects` | お客様の案件。取り込む GitHub のリポジトリと、お客様用の回答 URL | B2 #21・#231 |
| `imports` | 取込み 1 回ごとの記録（成功も失敗も残す） | K2 #30 |
| `karis` | 仮置き（目印の番号 1 つ、または採用した候補 1 つにつき 1 行） | B3 #22 |
| `kari_locations` | 取込みごとの、目印（候補採用は、採用した候補）の場所・抜粋・ハッシュ | K2 #30・K3 #31 |
| `kari_status_histories` | 仮置きの状態を、いつ・誰が・なぜ変えたか | B3 #22 |
| `questions` | お客様への質問（AI の案と、送った文） | B4 #23・A2 #32 |
| `question_options` | 質問の選択肢。下書きの間から持ち、下書きの間だけ直せる（AI の元の案は `ai_requests.response` に残す） | B4 #23 |
| `answers` | お客様の回答（選んだ選択肢＋自由記述） | B5 #24 |
| `ai_requests` | AI を呼んだ記録（古くなった判定・費用の上限） | A1 #28・A2 #32 |
| `graph_runs`・`graph_nodes`・`graph_edges`・`graph_kari_links` | 取込みごとのコード構造グラフと、目印との結び付き | G1 #29・G6 #63 |
| `graph_review_candidates` | G3 抽出・G7 参照検証の結果（確定事実 `confirmed` と分離して保存する未確認候補） | PR #218（G3/G5）・PR-A |
| `import_evidence_documents` | 同一取込み版から抽出した仕様書・README・PR/Issue 記録等の根拠文書索引 | PR-A |
| `review_precedents` | 構造認識・確認方法の参考事例（人の事例は既定プロジェクト専用、人工教師とは `role_source` で分離） | PR-B |
| `review_precedent_feedbacks` | 参考事例への評価履歴（`helpful` / `not_helpful`、追記専用） | PR-B |

## 3. 制約（外部キーと一意）
外部キーは、どれも**消せないようにする**（`restrict`）。MVP ではプロジェクトを消さない（2026-12-07 の決定）。

| 表 | 一意・主キー・索引 | ひとこと |
|---|---|---|
| `users` | `unique(github_id)`、`unique(email)`、索引 `github_login` | 1 つの GitHub のアカウントに 1 人。パスワードの列は持たない（§7）。`email` は空（NULL）でもよい（GitHub に確かめたメールが 1 つもない人がいるため。NULL は一意の比べる対象にならないので、何行あってもよい）。`github_login` は表示用で、次にログインするまで古い名前のままになる。GitHub のユーザー名は変えられ、ほかの人が後から使うこともあるので一意にしない。メンバーを名前で足すとき（API 5-4）は `github_login` では探さず、GitHub にその名前の今の持ち主の id を聞き、`github_id` で探す（Issue #90・PR #92。索引 `github_login` は残っているが、探すのには使っていない） |
| `project_user` | 主キー `(project_id, user_id)` | プロジェクトを作ったときに、作った人の行も作る |
| `projects` | `unique(answer_token_hash)` | 回答 URL はプロジェクトに 1 つ。作ったときに入れる。2 列とも空にできるのは、列を足す前からある行（マイグレーションで作る）と、本番の切り替え中に前の版が作った行（詳細を開いたときに作る）のため |
| `karis` | `unique(project_id, code)`、索引 `(project_id, status)` | 番号はプロジェクトの中で一意。`first_import_id` は空にできない（仮置きは必ず取込みから生まれる） |
| `kari_status_histories` | 索引 `(kari_id, created_at)` | 状態を変える処理は 1 か所（例：`Kari::changeStatus()`）にまとめ、そこで必ず 1 行足す。`import_id` は、`cause = import` のときに入れる。列を足す前からある行と、切り替え中に前の版が書いた行は、`import` でも空 |
| `kari_locations` | 索引 `(import_id, kari_id)`。一意なし | 同じ取込みに同じ仮置きが 2 行ありうる（同じ番号が 2 か所＝`duplicate_code`） |
| `questions` | `unique(answer_token_hash)` | 終わっていない質問（`draft`・`sent`）は仮置き 1 つにつき 1 つまで。DB の一意制約では書けないので、作る・送る API で仮置きの行をロックしてから確かめる（`lockForUpdate`）。`ai_request_id` は AI で作る・作り直すと新しい `ai_requests` に書き換え、失敗したときは変えない |
| `answers` | `unique(question_id)` | 質問は 1 往復なので、二重登録は DB で止める。選択肢がその質問のものかは、B5 の入力チェックで確かめる |
| `graph_nodes` | `unique(graph_run_id, node_key)`、`unique(graph_run_id, id)` | 後者は、辺とリンクから組で参照するため |
| `graph_edges` | `unique(graph_run_id, edge_key)`、外部キー `(graph_run_id, source_node_id)` → `graph_nodes(graph_run_id, id)`（target も同じ） | 別の地図の点と結べない |
| `graph_kari_links` | `unique(graph_run_id, kari_location_id, node_id)`、外部キー `(graph_run_id, node_id)` → `graph_nodes(graph_run_id, id)` | 「同じ取込みの目印とだけ結ぶ」は外部キーで守れないので、G6 で確かめる。`ambiguous` は候補の点ごとに 1 行 |
| `graph_review_candidates` | `unique(graph_run_id, file_path_sha256, start_offset, end_offset)`（`grc_run_span_unique`）、外部キー `graph_run_id` → `graph_runs(id)`（`restrictOnDelete`）、複合外部キー `(graph_run_id, node_id)` → `graph_nodes(graph_run_id, id)`（`restrictOnDelete`・`node_id` は NULL 可） | 同一行・同一定数の別比較式も `start_offset` / `end_offset` で別行として保持する。`literal_guard_fingerprint` は外側分岐を含むリテラル再照合用の版付き SHA-256。NULL／既知旧版だけは同一ファイル SHA-256・同一出現・由来・scope・比較条件の一対一一致を確認できる場合に限り復旧し、未知版・証拠不足は保留する。API には公開しない。別の run のノードとは結べない。`confirmed_kari` は抽出時は `false` で、開発者が仮置きに採用した行だけ `true` になる。採用しても候補の行は確定グラフには混ぜない（仮置きを作り、`node_id` があれば `graph_kari_links` でノードと結ぶ） |
| `import_evidence_documents` | `unique(import_id, path_sha256)`、外部キー `import_id` → `imports(id)`（`cascadeOnDelete`） | 同一取込み版ごとの根拠文書を保存し、表示時のディスク再スキャンを不要にする |
| `review_precedents` | 索引 `(match_kind, usage_shape, evidence_pattern)`・`(project_id, is_shared_pattern)`・`(value_role, usage_shape)` | `is_shared_pattern` の既定値は `false`（人の事例の無断他案件共有を防ぐ）。`role_source` で `human` と `synthetic_pretrain` を区別 |
| `review_precedent_feedbacks` | 索引 `(review_precedent_id, verdict)`、外部キー `review_precedent_id` → `review_precedents(id)`（`cascadeOnDelete`） | 追記専用（`updated_at` なし）。3 状態や正式値と独立 |

### グラフの 4 表の列と、読む側の決まり（G1 #29）
「空可」と書いたもの以外は必須。

| 表 | 列（文字数） |
|---|---|
| `graph_runs` | `extractor_version`(50)、`coverage_status`(40・空可)、`coverage_detail`(JSON・空可)、`candidate_scan_status`(20・既定 `not_analyzed`) |
| `graph_nodes` | `type`(20)、`name`・`path`(1024)、`start_line`・`end_line`（1 始まり。両端を含む） |
| `graph_edges` | `type`・`status`・`origin`(20)、`site_path`(1024・空可)、`site_line`（空可） |
| `graph_kari_links` | `match_level`・`precision`(20・空可)、`basis`(64)、`reason`(64・空可) |

- `type`・`origin`・`match_level`・`basis` などに入る値の意味は `docs/graph.md` に従う。
- `node_key`・`edge_key` には、元の文字列の SHA-256（16 進小文字 64 桁）を入れる。同じ行で同じメソッドを 2 回呼んでも別の辺になるよう、出現順も元の文字列に入れる。MySQL の照合順序は大文字と小文字を区別しないので、パスをそのまま入れると `app/Foo.php` と `app/foo.php` が重複になるため。
- **保存の順**：`processing` の行を先に確定する → 解析と検証は DB に書かずに済ませる → 1 つのトランザクションで点・辺・被覆を保存し、最後に `succeeded` にする。失敗したら取り消して `failed` にし、理由を `coverage_detail` の `diagnostics` に残す。MySQL は JSON のキーを並べ替えて持つので、`coverage_detail` を比べるときはキーの順に頼らない。保存の処理は、抽出器（#102）の後の PR で入れる。
- `coverage_status` は、解析が終わるまで空。終わったら `complete_for_declared_scope`／`partial`／`failed`。`status`（保存まで終わったか）とは分ける。解析は終わったが保存に失敗したときは、`status` だけが `failed` になる。
- グラフが失敗しても、取込み（`imports`）は成功のままにする。グラフがなくても一覧や質問は使えるため。
- **読む側が使う run**：その取込みの `succeeded` のうち、`extractor_version` が `legacy` でなく、被覆が `complete_for_declared_scope` か `partial` で、`coverage_detail` があり、id が一番大きいもの（`GraphRun::latestPublished()`）。`partial` は不完全だと分かるように返す。リンクの行がない間は `unmatched` ではなく「まだ照合していない」。
- **公開する run の `coverage_detail` の形**：`SampleGraphExtractor` が返す `coverage` をそのまま入れる（`SampleGraphWriter`）。保存する側は必ず次の形で書く。読む側（G5 の 6-5、PR #121）は、この形でない run を見つけると 500 を返すことがある（古い run には戻らない）。
  - `unsupported` と `unresolved_references` を、一覧で持つ（空の一覧でもよい）。
  - `status` を持つなら、列の `coverage_status` と同じ値。
  - `complete_for_declared_scope` なら、`unresolved_references` は空（抽出器は、未解決を 1 件でも記録したら `partial` にする）。
  - `diagnostics` は `complete_for_declared_scope` でも空とは限らない（例：同じ名前の関数が 2 つあり、それを呼ぶ所がないとき）。読む側は `diagnostics` を見ないので、これで壊れた run にはならない。
- **リンクの重複と排他**：`node_id` が空の行どうしの重複と、`linked`・`ambiguous` の混在は、一意制約では止まらない。G6（#63）の保存では、公開処理と同じ `imports` → `graph_runs` の順で行ロックを取り、同じ取込みで、その run のリンクがまだないことを確かめてからまとめて入れる。リンク保存の失敗時はこの保存だけを取り消し、成功済みの取込みは戻さない。
- **列を足す前からある行**：値が分からないので、`extractor_version`・`type`・`basis` などは `legacy`、名前とパスは空文字、行は 0 にし、読む側は使わない。この既定値は前からある行のためのもので、新しく保存するときは必ず値を入れる。同じ候補のリンクが既に重複しているときは、マイグレーションを始める前に止まる（自動では消さない）。

## 4. 取込みのルール（K2・K3）
`docs/marker.md`（PR #54）の決まりと同じ。

1. 取り込むたびに `imports` に 1 行足す。失敗しても行は残す（`status = failed`、`error_message` に理由）。
2. GitHub から、取り込む人（`imported_by`）のトークンでリポジトリを読む（§7）。読んだコミットを `commit_sha` に入れる。コードを読み終えた後に取込みが失敗しても残す（どのコミットで失敗したかが分かるように。`docs/api.md` 5-7）。
3. K1 の `markers` にある場所は、判定に関係なく `kari_locations` に `marker_present = true` で 1 行ずつ足す（同じ番号が 2 か所なら 2 行）。DB にない番号は `karis` を作る（`first_import_id` は今回、`status = unasked`、履歴に `cause = import`・`import_id` は今回）。`karis.description` は最新で上書きする。
   - 列に入らない長さは、保存する前に切り詰める：`snippet`・`description` は 65,535 バイト（MySQL の TEXT。UTF-8 の文字の途中では切らない）、`file_path` は 1,024 字。`snippet_hash` は K1 が全文から作った物をそのまま入れるので、前回との突き合わせは全文で比べたのと同じになる（#113 のレビュー）。
   - 警告（`no_snippet`・`code` のある `invalid_format`）にしか出てこない新しい番号も、`karis` を作る（要確認を画面に出すため。`docs/marker.md` 6 章）。場所の行（`kari_locations`）は作らないので、API の `locations` は `[]` になる。
4. 目印の仮置きごとに（候補採用は対象外で、場所は再取込みの照合で決める。`docs/graph.md` 7.7）、前回（その仮置きの `kari_locations` が最後に記録された取込み）と突き合わせる。**上から順に見て、最初に当てはまった判定にする。要確認は正常な突き合わせより先に見る**（`docs/marker.md` §6 の表と同じ順）。
   1. 前回の場所のファイルが `unreadable_file` → **要確認**（`markers` にこの番号がなくても「消えた」にしない）。
   2. この番号の警告（`duplicate_code`・`no_snippet`・`code` のある `invalid_format`）がある → **要確認**。正常な目印が 1 か所あっても、こちらを先にする。`code` のある `unsupported_file` は、`markers` にこの番号が無いときだけ **要確認** にする（#212）。
   3. `markers` に 1 か所だけある → 変わらず／場所が移った／中身が変わった。
   4. どこにもない → 前回と同じファイルの、前回の行の前後 10 行で、前回の `snippet_hash` と同じ行を探す。
      - ちょうど 1 か所 → その場所を `marker_present = false` で記録する（**目印だけ消えた**）。
      - 2 か所以上 → **要確認**。行は作らず、`imports.warnings` に `removal_unclear`（`code`・`file`・`line` 付き）を K2 が足す。
      - 0 か所 → 行を作らない（**目印ごと消えた**）。
5. 前回 2 か所以上に記録されていた番号（`duplicate_code`）で、今回どこにもないときは、前回の**すべての場所**の前後 10 行で探し、見つかった行を合わせて 4 の数え方にする（同じ行は 1 回だけ数える。K2 #30 で決めた）。`removal_unclear` の `file`・`line` は、前回の最初の場所。
6. `warnings` は `imports.warnings` にそのまま入れる（K1 の `invalid_format`・`no_snippet`・`duplicate_code`・`unreadable_file`・`unsupported_file` と、K2 が足す `removal_unclear`）。`unsupported_file` は、`code` が付いていても `karis` を作らない（#212）。
7. `manifest_sha256`（取り込んだファイル一覧の指紋）は `App\Support\ImportManifest` で作る。G1 も同じクラスで計算し直して比べる（Issue #29 の 12/12 の案・5 節）。対象は全ファイル（読まないフォルダとシンボリックリンクは K1 と同じく入れない）。相対パスのバイト順に、1 ファイルごとに `パス + "\0" + 中身の SHA-256（16 進小文字） + "\n"` をつなぎ、全体の SHA-256 を取る。中身は元のバイト列のまま。読めないファイルは、中身のハッシュの代わりに空文字を入れる。
8. 分かっている限界：ファイルを移動すると「目印ごと消えた」になる。値を定数に切り出すと、目印と値が離れる（サンプルの `refactored/` の Q-006）。グラフで精度を上げる。X2 #44 は 9 で、回答の後に直ったかの判定に使っている。
9. **回答の後に直ったか（X2 #44）**：取込みのたびに、`answered` の仮置きで、4 の判定が「目印ごと消えた」になったものだけを見る。
   - 基準：最後に `answered` になった時（`kari_status_histories` の `to_status = answered` の一番新しい行の `created_at`）より前の、最後に成功した取込み（`commit_sha` があるもの）。「修正済み」を取り消したときも `answered` になるので、取り消した時の取込みが新しい基準になる（同じ差分で、また「修正済み」に戻さない）。
   - 基準のコミットから今回のコミットまでの差分を、GitHub の compare API で聞く（取込みのジョブが、読み取り〈K1〉の後、DB のロックを持つ前に）。聞くのは、今回の取込みで目印が見つからなかった仮置きの基準だけ。同じコミットの基準はまとめて 1 回にし、1 回の取込みで 3 回まで（新しい基準から順に。取込みのジョブの時間切れに収まるように）。返事の `merge_base_commit` が基準のコミットのとき（基準から今回までの差分のとき）だけ使う。
   - 基準の取込みの `marker_present = true` の場所（`file_path`・`line`）のどれかの行が、差分で消された・書き換えられていれば、`fixed` にし、履歴に `cause = import`・`import_id` は今回・`changed_by` は空・`note` に理由を足す。
   - 自動では変えないとき：基準に目印が無い（回答の前に消えていた）／場所のファイルを消した・中身の差分が返らない（大きい・バイナリ）／差分のファイルが 300 以上（GitHub が切り詰める）／基準のコミットが今の履歴に無い（force push の後など。`merge_base_commit` が基準のコミットでない）／聞く回数の上限（3 回）を超えた基準／GitHub に聞けなかった。取込みそのものは失敗にしない。
   - 限界：仮置きの行をほかのファイルへ動かした・回答の後のリファクタリングで行を書き換えたときも、前の場所では書き換えに見えるので「修正済み」になる。違っていたら、開発者が 6-4 で取り消す。
   - 限界：行を直す取込みと、目印を消す取込みを分けると、目印を消した取込みでは 4 の判定が「目印だけ消えた」になるので、「修正済み」にならない。6-4 で取り消した後に本当に直しても、取り消した時の取込み（新しい基準）に目印が無ければ、「修正済み」にならない。どちらも、開発者が 6-4 で「修正済み」にする。

## 5. この形で答えられること
「目印」「中身が変わった」「コードが変わったか」の行は、目印の仮置き（`karis.source_type = marker`）だけの話。候補採用（`candidate_adopted`）の今の場所は「候補採用の今の場所」の行で見る。「要確認」は候補採用にも付くことがある（前回の場所のファイルが `unreadable_file` にあるときなど）。

| 知りたいこと | 取り方 |
|---|---|
| 今の目印の場所 | 最新の成功した取込みの `kari_locations`（`marker_present = true`） |
| 目印が消えた仮置き | 最新の成功した取込みに `marker_present = true` の行がなく、要確認でもない（§4 の 4 を順に見た結果。行がないだけでは「消えた」にしない） |
| 目印だけ消えた | 最新の成功した取込みに `marker_present = false` の行がある |
| 候補採用の今の場所 | 最新の成功した取込みの `kari_locations`。行が無ければ、対応を確認できていないか、まだ照合していない（`karis.reconcile_status`・`reconcile_import_id`） |
| 要確認 | 最新の取込みの `imports.warnings` に、その番号の警告（`duplicate_code`・`no_snippet`・`invalid_format`・`removal_unclear`）がある／前回の場所のファイルが `unreadable_file` にある／最新に `marker_present = true` の行がなく、その番号の `unsupported_file` がある |
| 中身が変わった | 前回と最新の `snippet_hash` が違う（要確認の番号は除く） |
| 回答のあとにコードが変わったか | 回答日時より前の最後の取込みのコミットと、最新の取込みのコミットの git の差分（§4 の 9。X2）。直ったと分かったものは `fixed` になっている |
| 回答済みなのに未修正 | `karis.status = answered` |
| 誰がいつ状態を変えたか | `kari_status_histories` |
| 質問をいつ送り、誰が承認したか | `questions.sent_at`・`sent_by` |
| AI の案が古くなったか | `questions.ai_request_id` がさす `ai_requests.input_hash` と、今の仮置きの情報の指紋が違う（下書きだけ） |
| AI の費用・回数（上限） | `ai_requests` のトークン数・件数を数える |
| 仮置きがコードのどの関数にあるか | 同じ取込みの、読む側が使う `graph_runs`（§3）の `graph_kari_links` |
| 次に使える番号 | そのプロジェクトの `karis.code` の最大＋1（目印の `Q-` と候補採用の `C-` は別々に数える） |

## 6. 仮置きの状態の流れ
```mermaid
stateDiagram-v2
    [*] --> unasked: 取込みで新しい番号を見つけた／候補を採用した
    unasked --> asked: 質問を送信
    asked --> unasked: 質問を取り下げ
    asked --> answered: お客様が回答
    answered --> fixed: 開発者が「修正済み」に／取込みで直ったと分かった（X2）
    fixed --> answered: 開発者が取り消す（押し間違い・直っていなかった）
    fixed --> [*]
```
- 質問は 1 往復で終わる：回答が入ったら質問は `closed` になり、その質問にはもう答えられない。回答 URL はプロジェクトのものなので、残りの質問に使える。
- 終わっていない質問（`draft`・`sent`）は、仮置き 1 つにつき 1 つまで。2 つ目を作るには、1 つ目を取り下げるか、答えてもらう。
- お客様の回答は、`answers` を足す・質問を `closed`・仮置きを `answered`・履歴を足す、の 4 つを 1 つのトランザクションで行う。
- AI で作っている間に下書きが変わったときの扱い（後から返った案で上書きしない条件）は A1・A2 で決める。DB は `questions.ai_request_id` と `updated_at` で確かめられる形にしてある。
- 回答 URL はプロジェクトに 1 つで、期限は無い。メンバーは後からいつでも見られ、作り直すと古い URL は使えなくなる（#219・#231。「送ったときの返事でだけ見せる」とした 2026-12-08 の決定を変えた）。後から見せるため、`projects.answer_token` に Laravel の `encrypted` キャストで暗号化して持つ。`APP_KEY` が変わると読めなくなるので、そのときは作り直す（ハッシュで探すので、配った URL はそのまま開ける）。
- 履歴の `cause`：`import`（取込みで作った・取込みで直ったと分かった＝§4 の 9）／`question_sent`（送信）／`question_withdrawn`（取り下げ）／`answered`（お客様の回答）／`manual`（開発者の操作：修正済みにする・取り消す・候補を採用する）。`import`・`answered` のときは `changed_by` が空。
- AI の案を採らないときは、作り直す（新しい `ai_requests`）か、手で書く。「却下」は記録せず、「送信＝承認」とする。

## 7. GitHub でのログインと取込み（OAuth）
**ログインは GitHub だけ**にし、そのときに受け取ったトークンで GitHub API からリポジトリを読む（どちらも 2026-12-08 の決定）。

- 「GitHub でログイン」を押すと GitHub の画面に移り、許可すると戻ってくる。初めての人は `users` を自動で作り、2 回目からは `github_id` で同じ人を探す。
- `users.name`・`email`・`github_login` は、ログインのたびに GitHub の値で上書きする。
  - `name`：GitHub の名前（表示名）は空のことがある（設定していない人がいる）。空なら `github_login` を入れる（`name` は空にできない列なので、入れないとログインで失敗する）。
  - `email`：GitHub の主なメアドで、確かめ済みのもの（OAuth の scope に `user:email` が要る）。確かめ済みのメールが 1 つもない人は空（NULL）になる。API では `""` で返す。
    - 2 回目からのログインで GitHub からメールが来なかったときは、前に保存したメールを残す（GitHub の `/user/emails` が一時的に失敗しても、Socialite はメールを空にして返すので、「メールが無い人」と見分けられないため）。
    - ほかの人の行に同じメールが残っていたら、その行のメールを空にしてから保存する（GitHub の確かめ済みのメールは 1 つのアカウントにしか付かないので、残っている方はその人が手放した古いメール。`unique(email)` のまま、メールで探す API 5-4 も 1 人に決まる。2026-12-10、B1 #20）。
- パスワードは持たない。パスワードのログイン・新規登録・パスワード再設定の画面と API は作らない。Laravel の初めのマイグレーションにある `users.password`・`email_verified_at` と `password_reset_tokens` 表は、D1 で外す（`sessions` 表は使うので残す）。
- 開発者は `users.github_id`・`github_login`・`github_token` に保存される。
- `github_token` は Laravel の `encrypted` キャストで暗号化して保存し、API では絶対に返さない（モデルの `$hidden` に入れる）。
- 取込みは、取り込む人（`imports.imported_by`）のトークンで読む。その人がリポジトリを読めなければ失敗し、`error_message` に理由が入る。
- 公開リポジトリなら、トークンがなくても読める（デモで、このリポジトリ自身を取り込むとき）。
- 取り込むブランチは、MVP ではリポジトリの既定のブランチにする（`projects` に列を足さない）。
- OAuth の権限（scope）は `repo` と `user:email`（2026-12-09 の決定。`docs/api.md` 4 章）。`repo` は非公開のリポジトリを読むためで、書き込みもできる権限だが、このトークンで GitHub に書き込む処理は作らない。
- OAuth には Laravel Socialite を使う想定。ライブラリを足すので、B1 の PR で理由を書く（AGENTS.md）。
- GitHub の OAuth App は、**手元用（`http://localhost:8080/auth/github/callback`）と公開用（`https://….laravel.cloud/auth/github/callback`）の 2 つを作る**（`docs/deploy.md`）。手元用は各自が自分の GitHub で作ってよい。

## 8. まだ決まっていないこと
| 決まっていないこと | 影響する所 | どこで決まる |
|---|---|---|
| zip を予備に残すか | `imports.source_type` | Q1 |
| push での自動取込みを足すとき、`imports` に「きっかけ（手動／push）」の列を足す | `imports` | M3 以降。足すときにマイグレーションを 1 本 |
| Q5（使う AI・費用の負担・上限・キーの管理者） | `ai_requests` で数えられる形にしてある | C5 #9（PR #56） |
| AI の候補の表（グラフの確定した事実と混ぜない） | グラフの表 | G3 #38 |

## 9. API 仕様（`docs/api.md`、PR #62）とそろえること
`docs/api.md` は「DB に同じ意味の列があるものは、列名と同じにする」としているので、次をそろえたい。

| 項目 | `docs/api.md`（PR #62） | この文書 |
|---|---|---|
| 取込みが失敗した理由 | `failure_reason`（DB に列がない、と未決） | `imports.error_message`（2026-12-08 の決定）。API の名前も `error_message` に |
| プロジェクトの説明 | 外した | `projects.description` を持つ（2026-12-08 の決定。プロジェクト一覧の画面の構想にある） |
| メンバーを足せる人 | 作った人だけ（未決） | そのプロジェクトのメンバーなら誰でも（2026-12-08 の決定） |
| 「目印だけ消えたか判断できない」をどこから出すか | 未決 | K2 が `imports.warnings` に `removal_unclear` を足す（§4 の 4） |
| 非公開のリポジトリのトークン | どの画面で入れるか未決 | 画面では入れない。GitHub でログインしたときのトークンを使う（§7） |
| 登録・ログイン（4-1・4-2） | メールとパスワード | GitHub でログインだけ（§7）。4-1 登録はなくなり、4-2 は GitHub へ移る入口と、戻ってくる先の 2 つになる。4-3 ログアウト・4-4 ログイン中の人はそのまま |
| 「修正済み」の取消し（6-4） | なし | 開発者が取り消せる（`fixed` → `answered`。2026-12-08 の決定、§6）。6-4 で `answered` も送れるように |
| 取り下げ（7-6）の履歴の `cause` | `manual` | `question_withdrawn`（2026-12-08 の決定、§6。開発者の操作と見分けるため） |
| 送る前の選択肢 | 7-2・7-3 で直せる | そのまま。DB も下書きの間から `question_options` に持つ（§3） |
| `ai_stale`（7-5） | `ai_requests.input_hash` と比べる | `questions.ai_request_id` がさす `ai_requests` と比べる（§5） |
| メンバーを足す（5-4） | 登録済みの開発者をメールで探す | 足したい人が一度 GitHub でログインしていれば、メールか GitHub のユーザー名で探せる（PR #62 cc34b49 で C2 が決めた）。ユーザー名のときは `github_login` では探さず、GitHub にその名前の今の持ち主の id を聞いて `github_id` で探す（Issue #90・PR #92、§3） |
| GitHub から戻ってきたとき（4-2）の `name`・`email` | GitHub の値で上書き | GitHub の名前が空なら `github_login` を入れる。確かめ済みのメールがなければ `email` は空（API では `""`）。メンバーをメールで探すとき（5-4）、空のメールでは見つからない（§7） |
| 公開先のログイン（4 章） | OAuth App の戻り先 URL を公開先にする | 手元用と公開用の 2 つの OAuth App を作る（§7・`docs/deploy.md`） |

## 10. 変更の履歴
| 日付 | 何を変えたか |
|---|---|
| 2026-12-05 | 手書きの 5 表（ユーザー・プロジェクト・仮置き・質問・回答） |
| 2026-12-07 | 案 v2（10 表）。チーム MTG で決定 |
| 2026-12-08 | PR #54・#55・#56 のやりとりと 12/08 の決定を反映して 15 表に（`ai_requests` とグラフの 4 表、`imports.error_message`、`projects.description` など）。取込みは GitHub の OAuth にし、`users` に GitHub の列を足した。この文書を `docs/db.md` として初めてリポジトリに入れた |
| 2026-12-08 | ログインを GitHub だけにした。`users` からパスワードの列を外し、ログインの流れを §7 に書いた。API 仕様への影響を §9 に足した |
| 2026-12-09 | PR #66 の担当D のレビューを受けて直した。`questions.ai_request_id` を足した（`ai_stale` の判定に使う案を 1 つに決める）。選択肢は下書きの間から `question_options` に持つ。終わっていない質問（`draft`・`sent`）は仮置き 1 つにつき 1 つまで。`answers` に `unique(question_id)`。回答の更新は 1 つのトランザクション。§4 の突き合わせを `docs/marker.md` §6（6d019f3）の順にそろえた（`unreadable_file`・同じ番号の警告を先に見る） |
| 2026-12-09 | `graph_edges` に `edge_key`（`graph_run_id` と組で一意）を足した。PR #55 §4.1 の、DB の連番 ID と論理識別子を分ける案に合わせた |
| 2026-12-09 | `users.github_login` に索引を足した（API 5-4 でユーザー名でも探す、と PR #62 で決まったため）。§9 の表をそれに合わせた |
| 2026-12-09 | GitHub でのログインの抜けを直した（§7）。GitHub の名前が空なら `github_login` を入れる。`users.email` は空でもよい（確かめ済みのメールがない人）。OAuth App は手元用と公開用の 2 つを作る |
| 2026-12-09 | D1（#12）のマイグレーションと照らし合わせて、ER 図の説明に「空でもよい」とその理由を足した（23 列）。`answer_token_hash` の型を `char`（SHA-256）にした。`/schema-check` の照合で見つかったもの |
| 2026-12-09 | §4 の 3 に、警告にしか出てこない新しい番号も仮置きを作る（場所の行はない）と書いた。PR #62 の担当B のレビューを受けて（`docs/marker.md` 6 章と同じ） |
| 2026-12-09 | `graph_kari_links.status` から `stale` を外した。`stale` は G2 が返すだけで、G6 は保存を断る（PR #55 a6f7a44 で担当D が決めた）。列は文字列なのでマイグレーションは変えない |
| 2026-12-13 | `ai_requests.question_id` の説明を直した。下書きがあるときに AI が失敗しても、その下書きの ID を入れる（どの質問のために呼んだかを残す）。PR #93 のレビューで、実装と「失敗なら空」が食い違っていたため。列は空を許したままなのでマイグレーションは変えない |
| 2026-12-15 | グラフの 4 表に列を足し、候補の重複を止める一意制約、読む側が使う run の決まり、前からある行の扱いを書いた（Issue #29 の 12/12 の案。担当D の実装から DB の分を切り出したもの） |
| 2026-12-15 | §4 の 5（前回 2 か所以上に記録されていた番号の比べ方）を K2 #30 で決めた。列は変えない |
| 2026-12-15 | §4 の 3 に、列に入らない長さの切り詰め方を書いた（K2 #113 のレビュー。列は変えない） |
| 2026-12-15 | §4 の 7 に `manifest_sha256` の作り方を書いた（Issue #29 の案に合わせた。K2 #113）。列は変えない |
| 2026-12-15 | §7 と §9 の表から、OAuth App を 2 つ作る理由（戻り先を 1 つしか持てない）を外した（2026-08-14 から複数持てる。#125 のレビュー）。2 つ作るのは同じ。§4 の 2 に、コードを読み終えた後に失敗しても `commit_sha` を残すことを書いた（`RunImport::markFailed()` のコメントとそろえた）。列は変えない |
| 2026-12-15 | レビューでもらった任意の直しを入れた（Issue #94）。メンバーを名前で足すときは `github_login` ではなく `github_id` で探すことを §3・§9 に書いた（PR #92）。§3 の読む側が使う run に `extractor_version` が `legacy` でない条件を足した（PR #112、`GraphRun::latestPublished()` と同じ）。列は変えない |
| 2026-12-16 | §3 に、公開する run の `coverage_detail` が持つ形（`unsupported`・`unresolved_references` の一覧など）を書いた。G5 の読む側（PR #121）がこの形を求め、満たさない run は 500 になるため（#121 のレビュー）。`complete_for_declared_scope` でも `diagnostics` が空とは限らないことも書いた。列は変えない |
| 2026-12-19 | §4 に 9（X2 #44・PR #158・担当B：回答の後に git の差分で直ったかを判定し、`fixed` にする）を足し、§4 の 8・§5・§6 をそろえた。列は変えない |
| 2026-12-23 | PR #218 の実装に合わせて、`graph_review_candidates` 表（G3/G7 未確認候補の分離保存）と `graph_runs.candidate_scan_status` 列（`not_analyzed` / `completed` / `partial`）を ER 図・表の役割・制約に追記 |
| 2026-12-24 | PR #218 レビュー対応として、`docs/db.md` を実マイグレーション（一意制約 4 列 `grc_run_span_unique`、存在しない索引の削除、複合外部キー `(graph_run_id, node_id)`、`candidate_scan_status` 20 文字）に同期 |
| 2026-12-23 | PR-A（G3 統合候補・根拠文書照合）として、`graph_review_candidates` の由来・経由変数・比較式・根拠状態列（`000002`）、`imports.declared_version` / `declared_scope` および `import_evidence_documents` 表（`000003`）を ER 図・表の役割・制約に追記 |
| 2026-12-24 | #231（#219 のサブ Issue）で、回答 URL を質問ごとからプロジェクトに 1 つへ変えた。`projects` に `answer_token`・`answer_token_hash` を足した（§1・§3・§6）。`questions.answer_token_hash` は残すが使わない。`answer_token_expires_at` は質問の期限として使い続ける |
| 2026-12-25 | §4 の 6 に、K1 #212 で足した警告 `unsupported_file` の扱い（仮置きは作らず、読める場所に目印が無いときだけ要確認にする）を、§4 の 4・6 と §5 に書いた。列は変えない |
| 2026-12-23 | PR-B（構造認識・事例学習）として、`graph_review_candidates` の構造コンテキスト列（`000009`）、`review_precedents`（`000004` / `000005` / `000008`、`is_shared_pattern` 既定 `false`）と `review_precedent_feedbacks` を追記 |
| 2026-12-23 | PR-C（候補採用・再取込み照合）として、`karis` に由来列（`000006`: `source_type` 等）と再取込み照合状態列（`000007`: `reconcile_status` 等）を追記 |
| 2026-12-30 | `kari_status_histories` に、状態を変えた取込みの `import_id`（空でもよい）を足した（§1・§3・§4 の 3 と 9。#282）。取込みごとの「修正済みになった仮置き」の数を、日時からの推測ではなく、この列で数える。`import_id` が空の行は埋めないので、列を足す前の取込みの数は 0 になる |
| 2027-01-02 | #228 で入った候補採用の仮置きに、§4 の 4・§5・§6 と表の説明を合わせた。列は変えない |
| 2027-01-02 | #313 の再照合用指紋 `literal_guard_fingerprint` と `origin_expression_fingerprint` を `graph_review_candidates` に追加（`2027_01_01_000001`）。既存の `canonical_form` は維持し、旧行は自動補完しない。式は評価せず、変更だけを照合する |
