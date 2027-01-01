# コード構造グラフ仕様（G0）

- 対象 Issue：[G0 #11](https://github.com/KamiiAoto/emisys-catapult-2026/issues/11)（関連：[G1 #29](https://github.com/KamiiAoto/emisys-catapult-2026/issues/29), [G2 #37](https://github.com/KamiiAoto/emisys-catapult-2026/issues/37), [G3 #38](https://github.com/KamiiAoto/emisys-catapult-2026/issues/38), [G5 #39](https://github.com/KamiiAoto/emisys-catapult-2026/issues/39), [G6 #63](https://github.com/KamiiAoto/emisys-catapult-2026/issues/63)）
- 照合基準：`develop` コミット `53eb9cc83a57a3f02e2576c1f8accf26cf192f2b`（C4 サンプル・PHP 8.5・MySQL 8.4・PHPStan L5・ESLint 反映済み）
- 文書の位置づけ：**12月8日の班内レビューに向けた仕様案**。本書の「確定事項」「提案」「未決事項」を区別して記載する。物理 DB 設計（C1）および公開 API 仕様（C2）は各担当と協議して確定し、本書で無断確定しない。

| 区分 | 現時点の扱い |
|---|---|
| **確定事項** | C4 サンプル（`src/samples/reservation-app/`、4版・各7ファイル）が `develop` にマージ済み（Issue #8 closed）。開発・CI 環境は PHP 8.5 / Laravel 13 / MySQL 8.4 / PHPStan L5 / ESLint。C3 の目印仕様（PR #54）がマージ済み。G2（#37）は単体照合、G6（#63）は照合結果の DB 保存を担当する。GitHub OAuth・GitHub API による取込み方針が決定済み。 |
| **提案（本書で合意を求める内容）** | 12/22 最小版の対象範囲（C4 の `app/*.php`）、ノード型・辺型、グラフ契約・不変条件、DB 保存案、KARI 照合契約案（`direct` / `enclosing_fallback` 区別および `out_of_scope` / `unmatched` 分離）、部分グラフ表示の受け渡し案。 |
| **未決事項（他担当・全体合意待ち）** | C1（#5・PR #66）の確定 ER 図、C2（#6・PR #62）の公開 API 仕様、K2・K3 の詳細な状態管理・警告判定、ZIP 取込みを予備として残すか（Q1）、Q3（仮置きタイミング）、解析対象言語の正式範囲、`CONSTANT` ノードを初期範囲に含めるか否か、使用する PHP 構文解析ライブラリの正式採用。 |
### 担当間の確認状況（12/8）

- A担当（C1・D1）から、グラフ用の4テーブル構成、取込み単位の kari_locations との接続、端点整合性、公開制御、旧版履歴の保持について実装可能との回答を得た。
- A担当から node_key・edge_key の決定性、保存状態と解析被覆の分離、ambiguous の候補集合管理について正式な賛同と承認を得た。物理設計の詳細は G1 で協議する。
- C1では4テーブルの名前と接続関係をER図に反映し、物理カラム・制約の詳細はG1の実装時に協議する。
- A担当は、12/22最小版のノード型・辺型と、構文解析ライブラリを別PRで追加する方針にも賛同している。
- G2（#37）は12/15までのDB非依存の単体照合、G6（#63）は12/22までの照合結果のDB保存を担当する。
- C担当（C2・F4）から、G5とF4の担当分担、および coverage と truncated、out_of_scope と unmatched の区別について合意を得た。
- C3の目印仕様（PR #54）はマージ済み。
- B担当（C3・K1〜K3）から、同一取込み版での照合、場所単位の照合、K2・K3との責務分離について実装可能との回答を得た。
- marker_present = false の場所も照合対象に含め、目印の消失表示はF4が担当する方針に合意した。
- 修正反映後のB担当による正式な承認、およびC2との公開API仕様の確定は引き続き必要とする。

参照：
- [A担当の回答](https://github.com/KamiiAoto/emisys-catapult-2026/pull/55#issuecomment-7504153650)
- [C担当の承認](https://github.com/KamiiAoto/emisys-catapult-2026/pull/55#pullrequestreview-6241924498)
- [G2 #37](https://github.com/KamiiAoto/emisys-catapult-2026/issues/37)
- [G6 #63](https://github.com/KamiiAoto/emisys-catapult-2026/issues/63)
- [B担当の回答](https://github.com/KamiiAoto/emisys-catapult-2026/pull/55#issuecomment-7520042000)
- [A担当の再承認](https://github.com/KamiiAoto/emisys-catapult-2026/pull/55#pullrequestreview-6253198414)
---

## 1. 目的と 12/22 最小版（MVP）の対象範囲

### 1.1 目的
お客様のプロジェクトのソースコードからファイル・クラス・関数・メソッドの構造と参照関係を抽出し、以下を他担当と並行して実装できる共通の土台とする。

- 仮置き（KARI）がコードのどの実装要素に属しているかの特定（G2：DB 非依存の単体照合）
- 照合結果と取込みごとの仮置きの場所を紐づけ、DB に保存する（G6：永続化・参照整合性の検証）
- 仮置きに関連する呼び出し元・呼び出し先などの部分グラフ表示（G5）
- 目印のない仮置き候補を調査するための根拠構造の提供（G3）

> **重要な前提**：構造グラフはコードの静的構造を表すものであり、**仮置きの真偽や業務仕様の確定を単独で行うものではない**。

### 1.2 12/22 までの最小版（提案）
12月22日の MVP までの最小版として、**C4 サンプル（`src/samples/reservation-app/`）の PHP 静的構造解析**を提案する。

- **初期解析対象（提案）**：C4 サンプルの `app/*.php`（4ファイル：`app/Reservation.php`, `app/ReservationRules.php`, `app/CancellationPolicy.php`, `app/PriceCalculator.php`）
  - 正式な対象範囲（他言語を含めるか等）は班内合意で確定する。
  - C4 サンプルには PHP 以外に SQL（`database/schema.sql`）、JS（`public/reserve.js`）、Blade（`resources/views/complete.blade.php`）が含まれるため、初期対象を `app/*.php` とする場合はこれらを**無言で無視せず「解析対象外」として明示記録する**。
- **最小版の対象外**：実行時にしか決まらない動的呼び出し、任意言語の完全な意味解析、実行時の到達保証。
- **構文解析と AI の役割分離**：
  - G1 は構文解析（静的解析）により事実としての構造グラフを生成する（AI は使わない）。
  - 解析ライブラリの採用（例：`composer.lock` に推移依存として含まれる `nikic/php-parser` の正式採用可否など）は、`AGENTS.md` の規則に従い理由を示した PR で協議する。

### 1.3 ノード型と関係型（辺の型）

| ノード型 | 12/22 最小版 | 意味 |
|---|---|---|
| `FILE` | **必須** | プロジェクトルートからの相対パスで特定されるソースファイル |
| `CLASS` | **必須** | クラス定義 |
| `FUNCTION` | **必須** | トップレベル（独立）の関数定義 |
| `METHOD` | **必須** | クラスに所属するメソッド定義 |
| クラス定数（`CONSTANT`）・式・制御構造・機能単位 | 拡張予約 | 最小版では未実装であることを明示する。クラス定数（例：`Q-001` の `SLOT_MINUTES`）の扱いは 3.1 節・4.2 節で明示的に分離する（提案：初期範囲に `CONSTANT` を含めず、包含する `CLASS` ノードへの粗粒度接続として区別して扱う）。 |

| 関係型（辺の型） | 方向 | 12/22 最小版 | 意味・扱い |
|---|---|---|---|
| `CONTAINS` | 親 → 直接の子 | **必須** | 構文上の包含関係（例：`FILE → CLASS`、`CLASS → METHOD`、`FILE → FUNCTION`） |
| `CALLS` | 呼出し元 → 呼出し先 | **必須** | 静的に解決できた関数・メソッド呼び出し（例：同一クラス内の `$this->...` や型付き引数経由の呼出し） |
| `IMPORTS` | 参照側 → 解決先 | 拡張 | `use` / `import` 等の静的な取り込み関係 |
| `REFERENCES` | 利用側 → 定義側 | 拡張 | 定数・プロパティ・型などの参照関係（`CALLS` と混同しない） |
| データフロー・制御構造・要求対応 | 各定義に従う | 拡張 | データの流れや実行順序・業務要求との対応。`CALLS` と別型として管理する |

---

## 2. グラフ契約と不変条件

### 2.1 グラフの基本性質（DAG 化しない）
- 1 つの取込み版に対して生成する元グラフは、**型付き有向多重グラフ**とする。
- **元グラフを無理に DAG（非巡回有向グラフ）化しない**。
  - 再帰呼び出し（自己辺）や相互呼び出し（循環）は実コードの事実であり、削除しない。
  - 同じ 2 ノード間に複数の呼び出し箇所がある場合は、呼び出し位置（`site`）ごとに別々の多重辺として保持する。
- 画面表示や順序付けのために非巡回グラフ（DAG）が必要な場合は、元グラフを破壊せず、辺の型を指定した別ビュー（強連結成分の縮約など）として生成し、元のノード・辺への対応を保持する。
- 異なる関係型（例：`CONTAINS` と `CALLS`）を無条件に混ぜて「依存がある」と解釈しない。探索時は許可する辺の型と方向を明示する。

### 2.2 同一版の識別とソース位置
- **同一版の識別（`snapshot`）**：
  - `project_id`・`import_id`（A/B 担当が管理する取込み ID）
  - `revision`（取得元の版識別子。Git ならコミット SHA、ZIP 等なら版ラベル）
  - `manifest_sha256`（入力対象ファイル一覧と各ファイル内容ハッシュを正規化して計算した SHA-256）
  - 永続化では、版情報を `imports` 側で管理し、`graph_runs.import_id` から参照する。論理契約上の `snapshot` の構成は維持し、DB に同じ情報を重複保存する必要はない。
  - Git 以外の取込み方法でも、バイト列ベースで不変な取込み版を一意に特定できるようにする。マニフェストの対象範囲・正規化規則は A/B/D 担当で協議する。
- **相対パスと行範囲**：
  - `path` は取込みルートからの相対パス（区切りは `/`）。絶対パス、`..` を含むパス、シンボリックリンクによるルート外参照は拒否する。
  - `start_line`・`end_line` は **1 始まり・両端を含む整数**とし、`1 <= start_line <= end_line <= ファイル行数` を満たす。
- **安全性**：解析対象ファイルの内容を解析器内で実行しない（読み取り専用スナップショットとして扱う）。

### 2.3 事実と候補の分離・未解決参照
- 辺および解析要素の確度 `status` は、構文解析で確定した **`confirmed`**（`origin: "parser"`）と、AI 等による未承認提案である **`candidate`** を厳密に分離する。
  - `confirmed` は「宣言された静的解析規則の範囲で解決できた」という意味であり、「実行時に必ず呼ばれる」ことまでは意味しない。
  - AI による候補（G3 等）は解析事実とは別の候補レコードとして保持し、人間の承認前に `confirmed` へ昇格させない。
- 動的なメソッド名や外部ライブラリなど静的に解決できない呼び出しは、**架空ノードへ誤結合せず `unresolved_references` に記録する**。

### 2.4 対象外・未解析・失敗および解析被覆の区別
解析の成否と対象範囲を混同しないため、出力に必ず `coverage` を含める。

| 区分 | 記録先 | 意味 |
|---|---|---|
| **対象外** | `excluded_paths` / `unsupported` | `vendor/` 等の除外ディレクトリ、または初期対象外言語（例：`.sql`, `.js`, `.blade.php`）。理由を添えて明示する。 |
| **未解決参照** | `unresolved_references` | 対象ファイル内の構文は読めたが、呼び出し先等を静的に特定できなかった参照。 |
| **失敗・打切り** | `diagnostics` | 構文エラー、読取不能、不正文字コード、ファイル数・サイズ・時間・件数の上限到達。 |

- `coverage.status` は以下の 3 値で厳密に区別する。
  - **`complete_for_declared_scope`**：宣言した解析対象範囲・対応構文について、失敗・打切り・未解析なしで抽出が完了した状態。**「実コードの実行時挙動や業務意味、未記録仮置きの完全な抽出」を意味しない**（解析被覆と実コード完全性の区別）。明示した対象外言語の記録とは両立しうるが、要求範囲内の解析失敗・打切り・未解決参照がある場合は `complete_for_declared_scope` にしない。
  - **`partial`**：一部のファイル失敗、未解決参照、上限による打切り等があり、部分的結果のみ得られた状態。
  - **`failed`**：入力不正・致命的障害等により有効なグラフを生成できなかった状態。空グラフを成功と誤認しない。

### 2.5 主な不変条件（維持すべき検証基準）
1. **ID の一意性と決定性**：ノード・辺の論理識別子（永続化時の `node_key`・`edge_key`）は `graph_run` 内でそれぞれ一意とし、同一入力・同一抽出器版に対して決定的に生成する。DB 内部の連番主キーとは分離する。行移動や改名後の ID 連続性は自動保証せず、別版の同名ノードを自動同一視しない。
2. **参照整合性**：辺の `source` と `target` は同一 `graph_run` 内に実在するノードを参照する。DB では `(graph_run_id, id)` を用いた複合外部キーによって端点の整合性を保証する案とする。欠損端点・別 run 参照・重複論理識別子・不正な行範囲・未知の列挙値・文字列 `"false"` の真偽値扱い等の型不整合は拒否する。
3. **上限と打切り**：ファイル数・総バイト数・ノード数・辺数・探索深さ・実行時間の上限を設定可能とし、上限到達時は無言省略せず `partial` / `failed` または `truncated: true` として記録する。

---

## 3. C4 サンプルに基づく入出力例（説明用の契約案）

> **注意**：以下の JSON 出力例は、最新 `develop`（`53eb9cc8`）の C4 サンプル（`src/samples/reservation-app/`）のソースを手作業で照合して作成した**説明用の契約案**であり、実解析器（G1）による生成結果ではない。ID やハッシュは説明用の短縮表記。

### 3.1 C4 の `Q-001` に関する 4 版の実ソース照合とノード粒度
対象ファイル：`app/ReservationRules.php` および呼び出し先 `app/Reservation.php`（`Reservation::minutes` は 4 版すべて **23–26行**、`class Reservation` は **11–27行**）。

- **`Q-001` の対象要素と初期ノード粒度の関係**：
  - `Q-001` の対象コード（13行目：`public const SLOT_MINUTES = 30;`）は **クラス定数（`CONSTANT`）** である。
  - 初期ノード型（`FILE / CLASS / FUNCTION / METHOD`）に `CONSTANT` を含めない場合、`SLOT_MINUTES` を直接表すノードは存在しない。
  - そのため本仕様案では、**包含する `CLASS` ノード（`ReservationRules`）への粗粒度フォールバック接続（`match_level: "enclosing_fallback"`, `precision: "class"`）** として接続し、**直接対象ノードへの接続（`match_level: "direct"`：例としてメソッド本体内行→`METHOD`、あるいは拡張で `CONSTANT` ノードを導入した場合の `SLOT_MINUTES` 直接接続）と明確に区別する**。
  - なお、班内合意で「直接対象ノードが存在しない要素は包含フォールバックせず未接続にする」方針を採る場合は、`status: "unmatched"`（`reason: "target_granularity_not_in_mvp"`）として扱う（6 章で確認）。

| C4 の版 | `app/ReservationRules.php` の実ソース確認（`53eb9cc8`） | G1・G2 で期待する扱い（案） |
|---|---|---|
| **`marked`** | ファイル 1–56行、`class ReservationRules` 10–56行。<br>**12行目**：目印コメント `// KARI(Q-001): ...`<br>**13行目**：対象コード行 `public const SLOT_MINUTES = 30;`（クラス定数）<br>`errors()` 31–55行（35行目で `$reservation->minutes()` 呼出し） | `FILE`・`CLASS`・`METHOD` と `CONTAINS` / `CALLS` を生成。B 担当から受けた対象コード行（13行目）とハッシュが同一版で一致すれば、包含する `ReservationRules` に **`match_level: "enclosing_fallback"`, `precision: "class"`** で接続する（`CONSTANT` を直接表す接続と混同しない）。拡張で `CONSTANT` ノードを採る場合は `SLOT_MINUTES` へ `match_level: "direct"`, `precision: "constant"` で接続する。 |
| **`unmarked`** | ファイル 1–52行、`class ReservationRules` 10–52行。<br>目印4行を削除（コード変更なし）。**12行目**：`public const SLOT_MINUTES = 30;`<br>`errors()` 27–51行（31行目で呼出し） | 構造・辺型は維持し、行範囲を新版へ更新。K2 が目印のみの消失を確認し、`marker_present = false` として記録した場所も G2 の照合対象とする。G6 は新版の場所との照合結果を保存し、旧版（`marked`）のリンク履歴も保持する。警告判定は K3 の責務とする。 |
| **`fixed`** | ファイル 1–52行、`class ReservationRules` 10–52行。<br>**12行目**：`public const SLOT_MINUTES = 15;`（値が 30 → 15 に変更。同ファイル内で Q-002/003/007 も変更あり）<br>`errors()` 27–51行（31行目で呼出し） | 構造・辺型は維持。定数変更はソース上の事実だが、複数仮置きが同時に変わっているためファイル単位の差分で解決扱いしない。回答内容との照合・修正完了判定は B 担当の規則に従う。 |
| **`refactored`** | ファイル 1–59行、`class ReservationRules` 10–59行。<br>見出しコメント追加、`Q-001` 目印は消滅し **14行目**で `public const SLOT_LENGTH_MINUTES = 30;` へ改名（値 30 は残存）。<br>`errors()` 34–58行（38行目で呼出し） | 改名・行ずれを新版構造として記録。証拠なしに旧版リンクを新版へ自動付け替えしない。未回答時の消失警告は B 担当の責務。 |

> **目印行と対象コード行の区別**：`marked/app/ReservationRules.php` では **12行目が目印コメント行**、**13行目が仮置き対象のコード行**である。マージ済みの C3 仕様（PR #54、`docs/marker.md`）に従い、`line` は対象コード行（13）を表す。G2 の単体照合では、この行番号を使用し、推測で加減算しない。

### 3.2 G1 出力例（`marked` 版の `ReservationRules.php`・`Reservation.php` 抜粋＋対象外 `database/schema.sql` 対照）

```json
{
  "schema_version": "0.1",
  "snapshot": {
    "project_id": "sample-reservation-app",
    "import_id": "imp-marked-001",
    "revision": "53eb9cc8:marked",
    "manifest_sha256": "<sha256-of-normalized-manifest>"
  },
  "extractor": {
    "language": "php",
    "version": "0.1-proposal"
  },
  "nodes": [
    {"id": "n-file-rules", "type": "FILE", "name": "app/ReservationRules.php", "path": "app/ReservationRules.php", "start_line": 1, "end_line": 56},
    {"id": "n-cls-rules", "type": "CLASS", "name": "Sample\\ReservationApp\\ReservationRules", "path": "app/ReservationRules.php", "start_line": 10, "end_line": 56},
    {"id": "n-m-errors", "type": "METHOD", "name": "Sample\\ReservationApp\\ReservationRules::errors", "path": "app/ReservationRules.php", "start_line": 31, "end_line": 55},
    {"id": "n-file-res", "type": "FILE", "name": "app/Reservation.php", "path": "app/Reservation.php", "start_line": 1, "end_line": 27},
    {"id": "n-cls-res", "type": "CLASS", "name": "Sample\\ReservationApp\\Reservation", "path": "app/Reservation.php", "start_line": 11, "end_line": 27},
    {"id": "n-m-ctor", "type": "METHOD", "name": "Sample\\ReservationApp\\Reservation::__construct", "path": "app/Reservation.php", "start_line": 13, "end_line": 20},
    {"id": "n-m-minutes", "type": "METHOD", "name": "Sample\\ReservationApp\\Reservation::minutes", "path": "app/Reservation.php", "start_line": 23, "end_line": 26}
  ],
  "edges": [
    {"id": "e1", "source": "n-file-rules", "target": "n-cls-rules", "type": "CONTAINS", "status": "confirmed", "origin": "parser"},
    {"id": "e2", "source": "n-cls-rules", "target": "n-m-errors", "type": "CONTAINS", "status": "confirmed", "origin": "parser"},
    {"id": "e3", "source": "n-file-res", "target": "n-cls-res", "type": "CONTAINS", "status": "confirmed", "origin": "parser"},
    {"id": "e4", "source": "n-cls-res", "target": "n-m-ctor", "type": "CONTAINS", "status": "confirmed", "origin": "parser"},
    {"id": "e5", "source": "n-cls-res", "target": "n-m-minutes", "type": "CONTAINS", "status": "confirmed", "origin": "parser"},
    {"id": "e6", "source": "n-m-errors", "target": "n-m-minutes", "type": "CALLS", "status": "confirmed", "origin": "parser", "site": {"path": "app/ReservationRules.php", "line": 35}}
  ],
  "coverage": {
    "status": "partial",
    "requested_paths": ["app/ReservationRules.php", "app/Reservation.php", "database/schema.sql"],
    "parsed_paths": ["app/ReservationRules.php", "app/Reservation.php"],
    "excluded_paths": [],
    "unsupported": [
      {"path": "database/schema.sql", "reason": "non_php_out_of_mvp_scope"}
    ],
    "unresolved_references": [
      {"path": "app/ReservationRules.php", "line": 39, "expression": "$reservation->startsAt->format('G')", "reason": "external_builtin_type"}
    ],
    "diagnostics": []
  }
}
```

> **対照例（`Q-008`：`database/schema.sql`）の位置づけ**：`marked/database/schema.sql` には 12行目に `-- KARI(Q-008)`、13行目に `phone VARCHAR(20) NULL,` がある。PHP 最小版（`app/*.php`）では `database/schema.sql` を解析対象外（`unsupported`）として明示記録し、G2 で `Q-008` のリンクを照会された場合は解析対象内での照合失敗（`unmatched`）と混同せず、**`status: "out_of_scope"`（`reason: "unsupported_language"`）** を返す。`Q-009`（`.js`）・`Q-010`（`.blade.php`）も同様に対照例として使用できる。

### 3.3 G2（KARI 照合）入出力例（`Q-001`・`Q-008`・対象内照合失敗の 3 対照）

入力例（B 担当の KARI 位置情報を B/D 境界アダプタで正規化した契約案：`Q-001`）：
```json
{
  "project_id": "sample-reservation-app",
  "import_id": "imp-marked-001",
  "code": "Q-001",
  "file": "app/ReservationRules.php",
  "target_line": 13,
  "snippet": "public const SLOT_MINUTES = 30;",
  "snippet_hash": "32deb8b1ce7ca289678f60f48118d0bf40813709d648f2a75bba1c8ee9855d71"
}
```

出力例 1（`Q-001`：クラス定数に対して包含 `CLASS` へ粗粒度接続した場合）：
```json
{
  "import_id": "imp-marked-001",
  "code": "Q-001",
  "status": "linked",
  "match_level": "enclosing_fallback",
  "node_ids": ["n-cls-rules"],
  "precision": "class",
  "basis": "enclosing_class_fallback_for_constant",
  "reason": null
}
```

出力例 2（`Q-008`：解析対象外言語のため未解析）：
```json
{
  "import_id": "imp-marked-001",
  "code": "Q-008",
  "status": "out_of_scope",
  "match_level": null,
  "node_ids": [],
  "precision": null,
  "basis": "declared_scope_exclusion",
  "reason": "unsupported_language"
}
```

出力例 3（解析対象内 `app/*.php` だが、対応ノード・抜粋照合に失敗した場合）：
```json
{
  "import_id": "imp-marked-001",
  "code": "Q-001",
  "status": "unmatched",
  "match_level": null,
  "node_ids": [],
  "precision": null,
  "basis": "in_scope_lookup_failed",
  "reason": "snippet_hash_mismatch"
}
```

---

## 4. 他担当との接続契約（協議案）

### 4.1 A 担当（C1・D1：DB 設計・永続化）との接続

A 担当から、以下の4論理エンティティ構成で実装可能との回答を得た。C1（#5）ではテーブル名と接続関係を ER 図に反映し、物理カラム型・外部キー・一意制約等の詳細は G1 の実装時に協議する。

| 論理エンティティ | 主な保持項目（案） | 必要な不変条件・制約 |
|---|---|---|
| `graph_runs` | `id`, `import_id`（A 管理の `imports` を参照）, `extractor_version`, `status`, `coverage_status`, `coverage_detail` | 取込み版と解析実行を紐づけ、検証完了前の途中結果を公開しない。 |
| `graph_nodes` | `id`, `graph_run_id`, `node_key`, `type`, `name`, `path`, `start_line`, `end_line` | `(graph_run_id, node_key)` の一意性を保証する。 |
| `graph_edges` | `id`, `graph_run_id`, `edge_key`, `source_node_id`, `target_node_id`, `type`, `status`, `origin`, `site_path`, `site_line` | `(graph_run_id, edge_key)` の一意性と、複合外部キーによる同一 run 内の端点整合性を保証する。 |
| `graph_kari_links` | `graph_run_id`, `kari_location_id`, `node_id`（未接続時は NULL 可）, `status`, `match_level`, `precision`, `basis`, `reason` | 同一取込みの KARI とノードだけを結ぶ。旧版リンクの履歴を保持する。 |

- `project_id`・`revision`・`manifest_sha256` は `imports` 側の情報から取得する。論理契約上の `snapshot` は維持する。
- DB 内部の連番主キーと、決定的な論理識別子 `node_key`・`edge_key` を分離する。
- `graph_runs.status` は作成中・完了・失敗を区別する。検証済みデータの保存完了後にのみ公開可能とする。具体的な列挙値と原子的公開の実装方式は G1 で決める。
- 保存・実行状態の `status` と解析被覆状態の `coverage_status` は分離する。保存が完了しても解析被覆が `partial` であれば、その状態を明示する。`failed` の結果を有効なグラフとして公開しない。
- `coverage_detail` は JSON として保存する案とする。
- `ambiguous` の場合は候補ノードごとに行を保存する案とする。ただし、同一の `graph_run_id`・`kari_location_id` に対する候補集合として扱い、確定リンクと混同しない。候補集合内の重複防止や状態整合性については、G2 で論理照合結果の契約を定め、G1・G6 で永続化時の制約を協議する。
- `graph_kari_links` の参照先ノードが同一 run に属すること、および `graph_run` と `kari_location` が同一取込みに属することを保証する。G2 では入力の版整合性を検証し、G6 では DB 保存時に同一取込みであることを必ず再検証する。
- `graph_kari_links.status` の保存対象は `linked` / `ambiguous` / `out_of_scope` / `unmatched` の4値とする。G2 が返す `stale` は永続化対象外とし、既存のリンク履歴を書き換えない。
- `imports` と `kari_locations` のライフサイクル管理は A/B 担当が所有し、D 側は再実装しない。
- G3 等の AI 候補は上記テーブルの確定事実（`confirmed`）と混ぜず、別レコードとして保存する。保存方式の詳細は G3 で決める。

**G6（#63）の自動取込み接続**

- K2 が取込みを成功として保存したあと、同じ取込みの一時ソースから G1 のグラフを生成し、G2 の照合結果を保存する。解析範囲は既存 G1 と同じ `app/*.php`。範囲外は解析対象外として記録する。
- 解析前後に K2 の取込みマニフェストを照合し、違う内容のソースを公開しない。G2 の結果は同じ抽出結果のノードと、同じ取込みの `kari_location_id` にだけ対応付ける。保存時も同じ取込みであることを再確認する。旧版のリンクは書き換えない。
- グラフの公開とリンクの保存は別トランザクションとする。リンク保存に失敗しても成功済みの取込みは戻さない。公開済みグラフにリンク行がない場所は「まだ照合していない」とし、G2 が照合した結果の `unmatched` と区別する。

### 4.2 B 担当（C3・K1〜K3：KARI 読取り・状態管理）との接続案

- **受け渡し項目**：G2 は B 担当の出力（`code, file, line, snippet, snippet_hash`）を B/D 境界アダプタで受け取る。C3 の公開 JSON へ新しい必須キーを追加要求せず、DB 非依存で照合する。G6 では照合結果を `kari_location_id` および取込み情報と対応付けて永続化する。
- **照合規則**：同一の `project_id` / `import_id`（同一版）を前提に、相対パス・対象行・抜粋ハッシュを照合し、対象行を含む最も粒度の細かい実装ノード（`METHOD` / `FUNCTION` → `CLASS` → `FILE`）を選ぶ。
  - 直接対象ノードが存在する場合（`METHOD` / `FUNCTION` 内、または拡張採用時の `CONSTANT`）は `match_level: "direct"`、初期ノード型にない要素（クラス定数等）を親ノードで受ける場合は `match_level: "enclosing_fallback"` とし、両者を混同しない。
  - マージ済みの C3 仕様（PR #54）に従い、`line` は目印コメントではなく対象コード行の行番号として扱う。行番号を推測で加算・減算しない。
  - 同じ `code` が複数箇所に存在する場合も、G2 では各場所を独立した照合対象とし、G6 では各 `kari_location_id` に対応付けて保存する。目印 ID の重複と、単一箇所に対するグラフ照合候補の複数性を混同しない。
  - G2 では入力の版整合性を検証し、異なる版の照合結果を確定リンクとして扱わない。G6 では `graph_run` と `kari_location` が同一取込みに属することを再検証し、一致しない場合は永続化を拒否する。
- **リンク状態（`status`：5 値で明確に分離）**：
  - `linked`：同一版・ハッシュ一致で一意のノードに紐づいた（`match_level` で `direct` と `enclosing_fallback` を区別）
  - `ambiguous`：解析対象内で同順位の候補ノードが複数あり一意に決まらない。候補集合を保持し、確定リンクとは扱わない。
  - `out_of_scope`：**解析対象外**（`unsupported_language`：`Q-008` の `.sql` 等、または `excluded_path`：`vendor/` 等）のため対象ファイルのグラフが存在しない
  - `unmatched`：**解析対象内であるにもかかわらず対応ノードを特定できなかった**（`no_containing_node` / `line_out_of_range` / `snippet_hash_mismatch` / `parse_failed`、または包含フォールバックを禁止する運用を選んだ場合の `target_granularity_not_in_mvp`）
    - `stale`：グラフと KARI の取込み版が一致しない。G2 の論理照合結果として返すが、G6 では永続化を拒否する。`graph_kari_links.status` には保存しない。
- **責務分離**：KARI レコードの作成・取込みごとの場所の記録・消失や変更の突き合わせは K2、警告の判定は K3 の責務とする。質問・回答状態の管理は既存の担当契約に従い、D 側は KARI の状態を直接変更しない。
  - 読み取り不能や警告による判定不能を、仮置きの消失と独自に判断しない。
  - `marker_present = false` の場所も照合対象に含める。K2 が今回の取込みでコードの存在を確認した場所を、G6 の接続処理を通じて G2 の共通照合ロジックに渡す。目印の有無によって照合規則を変更しない。F4 では `locations.marker_present` に基づいて目印の消失を表示する。
  - 逆向き `CALLS` 探索で影響候補を提示できるが、全修正箇所の保証にはしない。

### 4.3 G5（部分グラフAPI・描画部品）とC2・F4の接続案

G5（#39）はD担当（田中）が、部分グラフAPIと独立したVue描画部品を作る。C担当（青木）はF4（#17）で、仮置き詳細画面に部品を組み込む。URL・HTTPメソッド・認可・エラー形式はC2（#6）の方針に合わせる。描画部品に渡すデータと表示領域の条件は、D担当からF4担当へ共有する。

- **入力パラメータ（案）**：開始ノード（または対象の `kari_location`）、取得する辺の型、探索方向（呼び出し元 / 呼び出し先 / 両方向）、深さ上限、最大ノード・辺件数、対象 `snapshot`（または `import_id`）。
- **返却情報（案）**：`snapshot`、`center`、`nodes[]`、`edges[]`、`link`、`coverage`、`truncated`。
  - **重要**：`coverage`（静的解析の被覆状況・対象外・未解決参照数）と `truncated`（画面表示の深さ・件数上限による探索打切り）を**必ず別フィールドで返し、画面でも区別して表示する**。
  - 確定辺（`confirmed`）と候補辺（`candidate`）は表示上明確に区別する。
  - `link` についても `match_level`（直接接続か包含フォールバックか）および `out_of_scope`（対象外言語）と `unmatched`（照合失敗）を画面上で区別できる情報を渡す。
- 内部のグラフ表現と公開 JSON 形式は分離し、Laravel の `JsonResource` 等で変換する（公開 JSON 例の配置や検証方式は C2・C6 の合意後に合わせる）。

```json
{
  "snapshot": {"import_id": "imp-marked-001", "revision": "53eb9cc8:marked"},
  "center": "pub-cls-rules",
  "nodes": [
    {"id": "pub-cls-rules", "type": "CLASS", "name": "ReservationRules", "path": "app/ReservationRules.php", "start_line": 10, "end_line": 56}
  ],
  "edges": [],
  "link": {
    "code": "Q-001",
    "status": "linked",
    "match_level": "enclosing_fallback",
    "precision": "class",
    "node_ids": ["pub-cls-rules"]
  },
  "coverage": {"status": "partial", "unsupported_count": 1, "unresolved_reference_count": 1},
  "truncated": false
}
```
※上例は深さ 0 の説明用抜粋であり、公開 API の正式レスポンス形状は C2 と合意して確定する。

---

## 5. 最小限の受入検証観点（G1・G2・G6 実装時の確認項目・未実行）

| ID | 検証観点 | 期待結果 |
|---|---|---|
| G0-T01 | C4 `marked` 版の `app/*.php` 抽出 | `FILE`/`CLASS`/`METHOD` と `CONTAINS`/`CALLS`（例：`ReservationRules::errors → Reservation::minutes` 35行目）が期待範囲で生成される |
| G0-T02 | 自己呼び出し・相互呼び出し（循環） | 循環・自己辺を削除せず保持し、探索は無限ループせず停止する |
| G0-T03 | 同一2ノード間の複数呼出し箇所・未解決呼出し | 呼出し位置ごとに多重辺を保持し、未解決参照は架空ノードを作らず `unresolved_references` に記録する |
| G0-T04 | 対象外言語（`database/schema.sql` 等）・構文エラー・上限超過 | 無言除外や虚偽の `complete_for_declared_scope` にせず、`unsupported` / `partial` / `failed` と診断を記録する |
| G0-T05 | 欠損端点・重複 ID・別版参照・範囲外行・パス越境（`..` 等） | 検証段階で拒否する |
| G0-T06 | 同一スナップショットの再抽出 | 正規化後のノード・辺構造が決定的に一致する |
| G0-T07 | KARI 照合（`Q-001`・`Q-008`・対象内不一致・同順位複数・版ずれ） | `linked`（`direct` / `enclosing_fallback` 区別）・`out_of_scope`・`unmatched`・`ambiguous`・`stale` を正しく区別する |
| G0-T08 | `unmarked`・`fixed`・`refactored` の再取込み | 旧版リンク履歴を消さず、改名（`SLOT_LENGTH_MINUTES`）を無根拠に自動付け替えしない |
| G0-T09 | DB 主キーと論理識別子の分離 | DB 内部の連番 ID が異なっても、同一入力・同一抽出器版では `node_key`・`edge_key` が決定的に一致する |
| G0-T10 | DB 保存時の参照整合性（G1・G6） | G1 では別 `graph_run` のノードを端点とする辺を拒否する。G6 では取込み版の異なる KARI との接続および `stale` の永続化を拒否し、既存のリンク履歴を変更しない |
| G0-T11 | 保存状態と解析被覆の分離 | 作成中・失敗のグラフを有効な結果として公開せず、保存完了した `partial` は不完全な結果として明示する |
| G0-T12 | 同一 `code` の複数箇所（G2・G6） | G2 では各場所を独立して照合し、G6 では各 `kari_location_id` に対応付けて保存し、他の場所のリンクを上書きしない |
| G0-T13 | `ambiguous` の候補集合管理（G2・G6） | G2 では複数候補を確定リンクと区別して返し、G6 では候補集合を保持して保存する。候補集合内の重複を防止する |
| G0-T14 | 目印のみ消失した場所の照合（G2・G6） | K2 が `marker_present = false` として記録した場所も通常の照合規則で処理する。同一取込み版・対象行・抜粋ハッシュの整合性を検証し、G6 で新版の照合結果を保存する。旧版のリンク履歴は保持する |
---

## 6. 12/8 班内レビューでの確認事項と G0 受入条件

### 班員への確認事項

- **A 担当（C1・D1）**
  - [x] 4 論理エンティティ構成で imports・kari_locations と接続可能であること。
  - [x] 同一 graph_run 内の端点整合性・公開制御・旧版履歴の保持方針。
  - [x] node_key・edge_key の決定性、保存状態と解析被覆の分離、ambiguous の候補集合管理に関する補足事項に合意。
  - [x] 物理カラム型・外部キー・一意制約等の詳細を G1 で協議する方針に合意。

- **B 担当（C3・K1〜K3）**
  - [ ] 初期のグラフ解析対象を C4 の app/*.php とする方針の確認。
  - [ ] CONSTANT を初期範囲に含めない場合の enclosing_fallback / unmatched の選択。
  - [ ] 5 種類のリンク状態の正式確認。
  - [x] 同一取込み版での照合、場所単位の照合、K2・K3 との責務分離について実装可能との回答を得た。
  - [x] marker_present = false の場所も照合対象に含める方針に合意。
  - [ ] 修正反映後の B 担当による正式な承認。
    
- **D 担当（G5）・C 担当（C2・F4）**
  - [x] D 担当が部分グラフ API と独立した描画部品を用意し、C 担当が F4 の詳細画面に組み込む分担に合意。
  - [x] API と描画部品の受け渡しで、coverage（解析被覆）と truncated（表示打切り）、out_of_scope（対象外）と unmatched（照合失敗）を区別できることを確認。
        
- **全員（12/22 最小版の合意）**
  - [ ] 12/22 最小版のノード型を FILE / CLASS / FUNCTION / METHOD、関係型を CONTAINS / CALLS とし、CONSTANT や IMPORTS / REFERENCES は拡張枠とする方針の確認（A 担当は賛同済み）。
  - [ ] PHP 構文解析ライブラリの正式追加 PR を別途出す方針の確認（A 担当は賛同済み）。

担当間の合意・分担の参照先：
- [A 担当の回答](https://github.com/KamiiAoto/emisys-catapult-2026/pull/55#issuecomment-7504153650)
- [C 担当の承認](https://github.com/KamiiAoto/emisys-catapult-2026/pull/55#pullrequestreview-6241924498)
- [C3 目印仕様（マージ済み）](https://github.com/KamiiAoto/emisys-catapult-2026/pull/54)
- [B担当の回答](https://github.com/KamiiAoto/emisys-catapult-2026/pull/55#issuecomment-7520042000)
- [G2 単体照合（#37）](https://github.com/KamiiAoto/emisys-catapult-2026/issues/37)
- [G6 DB 保存（#63）](https://github.com/KamiiAoto/emisys-catapult-2026/issues/63)
- [A担当の再承認](https://github.com/KamiiAoto/emisys-catapult-2026/pull/55#pullrequestreview-6253198414)
 
### G0（#11）の受入条件
Issue #11 の完了条件に従い、**本書の内容について A 担当（DB）および B 担当（仮置きプログラム）の両名から「この仕様で実装できる」と合意が得られたこと**をもって G0 の受入条件とする（本 PR は仕様レビュー用の初稿であり、合意完了まで Issue #11 は閉じない）。

---

## 7. 全体コード構造マップと G8 逆方向影響探索（PR #218 実装同期）

既存の仮置き詳細の部分グラフ（`GET /api/karis/{kari}/graph`、G5）とは別に、リポジトリ全体から確認すべき箇所を俯瞰する読取り専用ビュー（`GET /api/projects/{project}/structure-map` / `StructureMapPage.vue`）を実装した。

### 7.1 保存済みデータの再利用と fail-closed
- 取込み完了後（`ImportedGraphLinker`）に保存された `graph_runs` / `graph_nodes` / `graph_edges` / `graph_kari_links` / `graph_review_candidates` のみを読み取り、閲覧時にソースファイルを再解析しない（`source_parsed_on_read: false`）。
- 最新の取込みが `processing` / `failed` / `not_generated` の場合は空グラフと明示状態を返し、**旧版を最新版として表示しない（fail-closed）**。過去版は `import_id` を明示指定した場合のみ返す。
- `candidate_scan_status` が `not_analyzed` の場合は `candidates: null` とし、解析済み 0 件（`candidates: []`）と区別する。

### 7.2 出現位置の区別・ファイル構造表示
- 既知 KARI の選択・ハイライト・詳細表示・詳細画面遷移はすべて `location_id` をキーに識別する（同じ `code` が複数箇所に出現する場合も互いに混同せず、同一 `code` の全出現を切り替えられる）。
- `FILE` ノード直下に **複数クラス** または **トップレベル関数（`FUNCTION`）のみ** が存在する場合も全クラス・全関数を描画し、ノード選択時に親クラスを必要に応じて展開して該当 SVG 要素へスクロール移動する。

### 7.3 既存 G8（`GraphExplorer`）による影響可能性表示と呼出方向／影響方向の分離
- `ProjectStructureMapQuery` は、保存済みの `graph_nodes`・`graph_edges` から `GraphResult` を構築し、既存 `App\MosaicCode\Graph\Traversal\GraphExplorer` を `TraversalMode::BackwardReachability`・`TraversalDirection::Backward`・`RelationType::Calls` で実行する。
- **呼出方向と影響方向を混同しない**：
  - **呼出方向（`CALLS` 辺の向き）**: `caller_to_callee`（呼出元 → 呼出先）。例：C4 `CancellationPolicy::fee()` が `$this->canCancel()` を呼ぶため、辺は `fee() → canCancel()`。
  - **影響方向（G8 逆方向到達性）**: `callee_to_caller`（被呼出側の変更 → 呼出元への影響可能性）。例：C4 で **`Q-004`（`canCancel()`）を選ぶと、逆方向到達により `Q-005`（`fee()`, `depth: 1`）への影響可能性を明示する**。
- クラス定数（例：`Q-001` の `SLOT_MINUTES`）は `enclosing_fallback` で `CLASS` に粗粒度接続するため、`METHOD` 単位の `CALLS` 辺は直接付与されず、存在しない影響辺は捏造しない。

### 7.4 未リンク比較候補（`counts_as_new`）の注意点
- G3 抽出器は `self::定数` の比較式を出現単位（`start_offset` / `end_offset` / `operator` / `side`）で抽出し、G7 参照検証（`g7_verified = true`）を通過した候補のみを `candidates` に表示する。
- 既存 KARI との重複判定は目印直後の 1 行に記録された定数名・行番号で行うため、**`counts_as_new = true` は「未リンクの比較候補」であり、新規仮置きの確定ではない**。
- 例：C4 `marked/app/ReservationRules.php` では、`// KARI(Q-002): 営業時間を聞いていないので、ひとまず 9 時〜18 時にしている` の直下にある `OPEN_HOUR` だけが既知 KARI `Q-002` の重複として紐付く。続く `CLOSE_HOUR` は同じ `Q-002` の説明範囲に含まれる定数だが `knownConstByFile` に乗らないため `counts_as_new = true` で計上される。したがって **`Q-002` の `CLOSE_HOUR` は新規仮置きの実例としては扱わない**。

### 7.5 G3 統合候補・根拠文書照合・読取り専用 `a1-input`（PR-A 実装同期）
- **統合候補表現（4 構造＋計算式）**：従来の `self::定数` 直接比較に加え、変数経由（`local_var_hop`）・設定値経由（`config_hop`）・リテラル直接（`literal_direct`）・計算式（`calc_direct` / `calc_var_hop` / `calc_config_hop` / `calc_literal`）を `graph_review_candidates` に共通列（由来・経由変数・比較式・根拠状態）で保存する。いずれも未承認候補（`confirmed_kari = false`）として確定グラフから分離する。
- **G7 参照検証の維持（C4 `marked` の拒否 2 件の内訳）**：C4 `marked` の抽出 9 件のうち、以下 2 件は既知 KARI の目印行／経由代入行と一致するため G7 が **`review_existing_overlap`（`g7_verified = false`）** として正しく除外し、`counts.g7_rejected_count = 2` に分離計上する（表示用 `candidates` 7 件には混入しない）：
  1. `app/CancellationPolicy.php:27`（`$price * 0.5` / `calc_literal`）→ `Q-005`（`same_line_kari_overlap`）
  2. `app/PriceCalculator.php:15`（`$yenPerHour` 経由行 13 / `calc_var_hop`）→ `Q-006`（`same_via_line_kari_overlap`）
- **階層付き PHP 解析の既定範囲維持（オプトイン）**：`#218` で解析範囲を協議中のため、**既定の解析範囲は `app/*.php` を維持**する（`config/graph.php` の `allow_nested_app_php` = 既定 `false`）。`GRAPH_ALLOW_NESTED_APP_PHP=true` を明示した場合のみ `app/**/*.php` を解析し、`coverage.scope` に実際の適用範囲を記録する。
- **根拠文書照合と G7 の分離**：同一取込み版から抽出した仕様書・README・PR/Issue/議事メモを `import_evidence_documents` に保存し、シンボル／クラス／設定パスで照合する（数値のみでの誤照合を防ぐ）。対象版・対象スコープの不一致文書は `excluded_evidences` に分離する。設定ファイルの由来確認（`config_origin_check`）は G7 の PHP コード位置検証とは独立して保持する。
- **読取り専用 `a1-input`**：`GET /api/projects/{project}/structure-map/candidates/{candidate}/a1-input` は構造化入力 JSON のみを返し、外部 AI API は呼び出さず（`external_ai_called: false`）、候補の自動確定も行わない（`auto_confirmed: false`）。`reference_precedents.status` は照合結果に応じて `matched` / `no_match` を返す。共有範囲は API 仕様 5-11 に従う。

### 7.6 構造特徴・役割推定・参考事例再利用（PR-B 実装同期）
- **AST 構造特徴**：取込み時に `StructuralContextAnalyzer` が `structural_features_json` / `unresolved_relations_json` / `canonical_form` を `graph_review_candidates`（`000009`）へ保存する。業務名・具体値に過度に依存せず、演算・比較構造・値形状・計算役割などの特徴を保持する。
- **役割推定と自動確定の禁止**：`LocalRoleClassifier` が近傍＋特徴量スコアで役割を推定し、低信頼・教師なしは `unknown` を維持する。`auto_confirmed = false` / `confirmed_kari = false` / `requires_human_confirmation = true` を強制し、仮置き認定・除外を自動化しない。
- **出典分離とオプトイン**：開発者確認済み事例（`role_source = "human"`）と初期人工教師データ（`role_source = "synthetic_pretrain"`、`PretrainedRoleModelSeeder`）を厳密に区別する。人工教師は `config('graph.include_pretrained_roles')`（`GRAPH_INCLUDE_PRETRAINED_ROLES`、既定 `false`）または `?include_pretrained=1` を明示したときのみ補助利用する。
- **プロジェクト間プライバシー境界**：人の事例は `is_shared_pattern = false`（既定）でプロジェクト専用とし、他プロジェクトへ無断共有しない。明示共有された事例に対しても非所有者は評価記録（`feedback`）のみ可能で、本体編集・役割訂正は所有プロジェクトのみ許可する。

### 7.7 目印なし候補の明示採用と再取込み照合（PR-C 実装同期）
- **明示採用と由来分離**：`POST /api/projects/{project}/structure-map/candidates/{candidate}/adopt` は G7 検証済みかつ最新成功取込み版の候補のみを採用可能とし（古い版は `409 version_mismatch`、再採用は `200` 冪等）、`source_type = "candidate_adopted"`（`C-xxx`）として目印付き（`Q-xxx` / `marker`）と区別する。
- **誤警告防止**：`candidate_adopted` は元々目印を持たないため、`KariWarnings` と `KariDetail.vue` は `marker_only_removed` / `marker_removed`（「目印のコメントが消えています」）を表示しない。
- **候補単位の重複分離と再取込み照合**：再取込み時は `reconcileAdoptedKaris()` が由来・定義ファイル・比較演算子・辺方向で照合し、一意一致なら新 `KariLocation` を追加して `matched` / `changed_matched`、複数一致なら `ambiguous_hold`、未発見なら `not_found_hold` として明示保留する（旧版の位置を現行コードと誤認しない）。同一行にある別候補（例：`OPEN_HOUR` 採用時の `CLOSE_HOUR` / `0`）は独立したまま残る。
- 直前の成功取込みで公開された候補と目印なしの位置を各1件に限定し、版・コード・引用ハッシュ・使用行を確認する。初回は採用元、以後は照合成功時の候補を使う。値・引用・使用行・比較式のいずれかが変われば `changed_matched`。直前版で保留または証跡不足なら `not_found_hold` とし、以前の一致まで遡らない。
- 採用は同一トランザクションでプロジェクト行、最新成功取込み行の順に排他し、G6 の公開と同じ取込み行を確保してから公開版を読む。採用済み判定・採番・位置・リンク・履歴の保存まで排他を維持する。
- **仕様確定とコード反映の分離**：顧客回答による `answered` と、開発者が修正・再取込みを確認して明示的に立てる `fixed` は独立して管理する。`impact_guide` は読取り専用（`auto_code_modified = false`）であり、AI によるコード自動変更は行わない。
