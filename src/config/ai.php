<?php

/*
 * 質問案を作る AI（A1 #178）。キーは .env だけに置く（docs/architecture.md）。
 * AI_PROVIDER・AI_MODEL・AI_API_KEY のどれかが空なら AI は呼ばず、7-1 は not_configured を返す
 */
return [
    // いま使えるのは groq だけ
    'provider' => env('AI_PROVIDER', ''),
    // 例：openai/gpt-oss-120b（#56 で決めたモデル）
    'model' => env('AI_MODEL', ''),
    'api_key' => env('AI_API_KEY', ''),
    'timeout_seconds' => (int) env('AI_TIMEOUT_SECONDS', 30),
    // プロジェクトごと・日本時間の暦月ごとに、AI を呼んでよい回数（決定ログ 12/12）
    'monthly_limit' => (int) env('AI_MONTHLY_LIMIT', 100),
];
