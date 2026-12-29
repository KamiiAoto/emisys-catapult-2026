<?php

/*
 * 質問案を作る AI（A1 #178）。キーは .env だけに置く（docs/architecture.md）。
 * AI_PROVIDER・AI_MODEL・AI_API_KEY のどれかが空なら AI は呼ばず、7-1 は not_configured を返す
 * （ただし、送るコードの 1 行を 1 つに選べない仮置きは invalid_input。docs/api.md 7-1）
 */
return [
    // いま使えるのは groq だけ
    'provider' => env('AI_PROVIDER', ''),
    // 質問生成方式：既定は v1（従来の2項目契約）。structured（Decision Spec + 軽量 v3.1）は明示オプトイン
    'prompt_mode' => env('AI_PROMPT_MODE', 'v1'),
    // 例：openai/gpt-oss-120b（#56 で決めたモデル）
    'model' => env('AI_MODEL', ''),
    'api_key' => env('AI_API_KEY', ''),
    // 空や数でない値なら、既定の値を使う（空を 0 と読むと、上限 0 や 1 秒になってしまうため）
    'timeout_seconds' => is_numeric(env('AI_TIMEOUT_SECONDS')) ? (int) env('AI_TIMEOUT_SECONDS') : 30,
    // プロジェクトごと・日本時間の暦月ごとに、AI を呼んでよい回数（決定ログ 12/12）。0 なら呼ばない
    'monthly_limit' => is_numeric(env('AI_MONTHLY_LIMIT')) ? (int) env('AI_MONTHLY_LIMIT') : 100,
    // 日本時間の 1 日に、AI を呼んでよい回数。1 人の分と、アプリ全体の分（Groq の無料枠は、組織全体で 1 日 100 回）。0 なら呼ばない
    'daily_limit_per_user' => is_numeric(env('AI_DAILY_LIMIT_PER_USER')) ? (int) env('AI_DAILY_LIMIT_PER_USER') : 20,
    'daily_limit' => is_numeric(env('AI_DAILY_LIMIT')) ? (int) env('AI_DAILY_LIMIT') : 90,
];
