<?php

namespace App\Ai;

use App\Models\Kari;

/**
 * 仮置きから、お客様向けの質問文と選択肢の案を作る（docs/api.md 7-1・docs/ai.md）。
 *
 * どの実装を使うかは AppServiceProvider が config/ai.php から選ぶ（QuestionGeneratorFactory）。
 * AI の設定がなければ NotConfiguredQuestionGenerator（いつも not_configured）。
 * テストでは、固定の答えを返す偽物に差し替える（docs/ai.md 4.1）。
 */
interface QuestionGenerator
{
    /**
     * 案を作る。失敗しても例外にせず、status に理由を入れて返す。
     * 外部に送ってよいのは説明（description）と目印の下の 1 行（snippet）だけ（docs/ai.md 2.3）
     */
    public function generate(Kari $kari): GeneratedQuestion;
}
