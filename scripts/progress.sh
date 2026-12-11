#!/usr/bin/env bash
# 担当ごとの進み具合を出す（毎週火曜の MTG の報告用。`make progress` から呼ぶ）。
# GitHub Projects のボードを gh で読み、区切り①〜⑥（1/15 まで）の Issue を担当ごとに数える。
# - サブ Issue を持つ親のカードは数えない（docs/project-board.md「作業中は 1 人 2 件まで」と同じ）
# - 完了：Issue が閉じている（カードを「完了」の列に動かしただけの、開いた Issue は数えない）
# - 先週閉じた：直近の火曜日 0 時までの 1 週間（日本時間・前の火曜 0 時〜月曜の終わり）に閉じた数。週ごとに重ならない
# - 数えるのは区切り①〜⑥（ID で決める。あとから区切りを足しても、数える範囲は変わらない）
# - 担当は Assignees で決める（2 人以上なら、それぞれに数える）
# 要るもの：gh（`project` の権限つき）。jq は gh に入っているものを使う
set -euo pipefail

OWNER=KamiiAoto
PROJECT=1

# 区切り①〜⑥の ID（ボードの「区切り」の設定。gh api graphql で field(name:"区切り") の iterations を見る）
ITERATIONS='["987f814f","8a4d68a2","1d19ab73","79ff1622","65b41406","02356db4"]'

# 担当の並びと名前（.claude/skills/issue/SKILL.md の表と同じ）
MEMBERS=(
    "KamiiAoto|担当A 神井"
    "takum1912|担当B 東海"
    "soccershuya0925-cmyk|担当C 青木"
    "ryo-tanaka-phys|担当D 田中"
)

if ! command -v gh >/dev/null 2>&1; then
    echo "gh（GitHub CLI）が見つかりません。https://cli.github.com/ から入れてください。" >&2
    exit 1
fi

QUERY='query($owner:String!, $number:Int!, $endCursor:String) {
  user(login:$owner) { projectV2(number:$number) {
    items(first:100, after:$endCursor) {
      pageInfo { hasNextPage endCursor }
      nodes {
        status: fieldValueByName(name:"Status") { ... on ProjectV2ItemFieldSingleSelectValue { name } }
        iteration: fieldValueByName(name:"区切り") { ... on ProjectV2ItemFieldIterationValue { iterationId } }
        content { ... on Issue { number state closedAt subIssuesSummary { total } assignees(first:10) { nodes { login } } } }
      }
    }
  } }
}'

# 数える 1 週間を jq で計算する。終わりは直近の火曜日の 0 時（火曜に打てば、その日の 0 時）、始まりはその 7 日前。
# 火曜の MTG で打った日の分は次の週に回るので、毎週打っても同じ Issue を 2 回数えない。
# 日本時間は「UTC ＋ 9 時間」で出す（日本に夏時間は無い）。TZ とタイムゾーンのデータ（tzdata）に頼らないため。
# $until_jst は「日本時間の日時を UTC として読んだ値」、$since・$until は本当の時刻（closedAt と比べる）
WEEK='
  (now + 32400) as $jst
  | ($jst | gmtime) as $t
  | (($t[6] - 2 + 7) % 7) as $back
  | ([$t[0], $t[1], $t[2] - $back, 0, 0, 0, 0, 0] | mktime) as $until_jst
  | ($until_jst - 604800) as $since_jst
  | ($since_jst - 32400) as $since
  | ($until_jst - 32400) as $until'

# 1 件 1 行（担当・状態・先週閉じたか）にして出す
JQ="$WEEK"'
  | .data.user.projectV2.items.nodes[]
  | select(.content.number != null)
  | select(.iteration.iterationId | IN('"$ITERATIONS"'[]))
  | select(.content.subIssuesSummary.total == 0)
  | (.content.state == "CLOSED") as $closed
  | ($closed and ((.content.closedAt | fromdateiso8601) as $at | $at >= $since and $at < $until)) as $week
  | .content.assignees.nodes[].login as $who
  | (if $closed then "完了"
     elif (.status.name // "未着手") == "完了" then "未着手"
     else .status.name // "未着手" end) as $state
  | [$who, $state, (if $week then 1 else 0 end)]
  | @tsv'

if ! ROWS="$(gh api graphql --paginate -f query="$QUERY" -F owner="$OWNER" -F number="$PROJECT" --jq "$JQ" 2>&1)"; then
    echo "ボードを読めませんでした：" >&2
    echo "$ROWS" >&2
    echo "gh に project の権限が無いときは、次で足してください：gh auth refresh -h github.com -s project" >&2
    exit 1
fi

SPAN="$(gh api rate_limit --jq "$WEEK"' | "\($since_jst | gmtime | strftime("%m/%d"))（火）〜\($until_jst - 86400 | gmtime | strftime("%m/%d"))（月）"')"
echo "進み具合（区切り①〜⑥・親のカードは数えない・先週＝${SPAN}）"

for m in "${MEMBERS[@]}"; do
    login="${m%%|*}"
    name="${m#*|}"
    printf '%s\n' "$ROWS" | awk -F '\t' -v who="$login" -v name="$name" '
        $1 == who { all++; st[$2]++; week += $3 }
        END {
            pct = all ? int(st["完了"] * 100 / all + 0.5) : 0
            printf "%s  完了 %d / %d（%d%%）  先週閉じた %d  作業中 %d  レビュー待ち %d\n",
                name, st["完了"], all, pct, week, st["作業中"], st["レビュー待ち"]
        }'
done
