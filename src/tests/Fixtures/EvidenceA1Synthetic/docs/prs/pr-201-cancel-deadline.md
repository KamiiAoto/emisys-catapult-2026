# PR #201: キャンセル期限設定の切り出し

- 対象版: v2
- 対象範囲: alpha-site

`config/booking.php` の `booking.cancel_deadline_days` は暫定値 5 日で、正式な日数は未決。
`CancellationDeadline` で参照する。
