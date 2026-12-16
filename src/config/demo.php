<?php

// デモ・手元で試すときの設定（P1 #41）。ダミーデータ（DatabaseSeeder）だけが使う。
return [

    // ダミーの 2 つのプロジェクトのメンバーに入れる人の GitHub の数字の ID（カンマ区切り）。
    // 自分の ID は https://api.github.com/users/自分の GitHub 名 の id。空ならだれも足さない
    'member_github_ids' => array_values(array_filter(
        array_map('intval', explode(',', (string) env('DEMO_GITHUB_IDS', ''))),
        fn (int $id) => $id > 0,
    )),

];
