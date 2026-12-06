# サンプル：お客様のプロジェクト（会議室の予約アプリ）

目印の読み取り（K1）・DB への反映（K2）・見張り（K3）のテストと、最終発表のデモで使う題材（Issue #8 [C4]）。
アプリとしては動かさない。中身は「読み取られるためのコード」で、Laravel や CI の対象ではない。

## 3 つの版
| フォルダ | 中身 | 何を確かめるのに使うか |
|---|---|---|
| `marked/` | 目印（`KARI(Q-xxx)`）を 10 個仕込んだ版 | 読み取りで 10 個すべて拾えるか（K1） |
| `unmarked/` | `marked/` から**目印の行だけ**を消した版。コードは 1 文字も変えていない | 「目印だけ消えてコードはそのまま（ハッシュが同じ）」の警告（K3）、`removed_at` が入るか（K2） |
| `fixed/` | 目印を消し、お客様の回答どおりに**中身も直した**版 | 「直った」と判定できるか（K3・X2） |

- `unmarked/` は手で書かず、`marked/` から `KARI(Q-数字3桁)` を含む行を消して作った。`marked/` を直したら、作り直すこと：
  ```bash
  cp -r marked unmarked   # 先に古い unmarked/ を消しておく
  find unmarked -type f -exec sed -i '/KARI(Q-[0-9]\{3\})/d' {} +
  ```
- `fixed/` は `unmarked/` に下の表の「直した中身」を当てたもの。
- この 3 つの関係は `src/tests/Unit/SampleProjectTest.php` で確かめている。

## 仕込んだ目印
行番号は `marked/` のもの。目印の書式は C3（`docs/marker.md`）で正式に決める。それまでは `コメント記号 KARI(Q-数字3桁): 説明` で書いている。

| ID | ファイル | 行 | コメント記号 | すぐ下の行（仮置きした値） | お客様の回答（想定） | `fixed/` で直した中身 |
|---|---|---|---|---|---|---|
| Q-001 | `app/ReservationRules.php` | 12 | `//` | `SLOT_MINUTES = 30` | 15 分刻み | `SLOT_MINUTES = 15` |
| Q-002 | `app/ReservationRules.php` | 15 | `//` | `OPEN_HOUR = 9` | 10 時〜20 時 | `OPEN_HOUR = 10` と、2 行下の `CLOSE_HOUR = 20` |
| Q-003 | `app/ReservationRules.php` | 20 | `//` | `MAX_DAYS_AHEAD = 30` | 60 日先まで | `MAX_DAYS_AHEAD = 60` |
| Q-004 | `app/CancellationPolicy.php` | 14 | `//` | 前日の 23:59 まで | 利用開始の 3 時間前まで | `modify('-3 hours')` |
| Q-005 | `app/CancellationPolicy.php` | 26 | `//` | 料金の 50% | 料金の 100% | `return $price;` |
| Q-006 | `app/PriceCalculator.php` | 12 | `//` | 1 時間 1,000 円 | 大会議室（部屋 1）だけ 2,000 円 | 部屋 1 なら 2,000 円 |
| Q-007 | `app/ReservationRules.php` | 23 | `//` | `MAX_ACTIVE_PER_CUSTOMER = 3` | 5 件まで | `MAX_ACTIVE_PER_CUSTOMER = 5` |
| Q-008 | `database/schema.sql` | 12 | `--` | `phone ... NULL` | 必須 | `phone ... NOT NULL` |
| Q-009 | `public/reserve.js` | 6 | `//` | 確認ダイアログを出さない | 出す | `needsConfirm = true` |
| Q-010 | `resources/views/complete.blade.php` | 5 | `{{-- --}}` | 仮の電話番号 | 03-1234-5678 | 電話番号を差し替え |

## C3（目印の書式）を決めるときに見てほしいところ
- **コメント記号が 3 種類ある**：`//`（PHP・JS）、`--`（SQL）、`{{-- --}}`（Blade。閉じ記号が後ろに付く）。
- **すぐ下の行だけでは足りないことがある**：Q-002 は直すと 2 行下の `CLOSE_HOUR` も変わる。どこまでを「目印の場所」とするか決める必要がある。
- **拾ってはいけないもの**：`app/Reservation.php` には目印がない。ただし説明に「目印（KARI）」という言葉があるので、書式どおりのものだけを拾うかを確かめられる。
- **Q-ID は Q-001〜Q-010 まで重複なし**。番号の付け方（誰が振るか、桁数）も C3 で決める。
