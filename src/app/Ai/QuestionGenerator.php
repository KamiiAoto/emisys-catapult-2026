<?php

namespace App\Ai;

use App\Models\Kari;
use Illuminate\Container\Attributes\Bind;

/**
 * 仮置きから、お客様向けの質問文と選択肢の案を作る（docs/api.md 7-1・docs/ai.md）。
 *
 * 本物の AI を呼ぶ実装は A1（#28）で作る。それまでは NotConfiguredQuestionGenerator（いつも not_configured）が使われる。
 * テストでは、固定の答えを返す偽物に差し替える（docs/ai.md 4.1）。
 */
#[Bind(NotConfiguredQuestionGenerator::class)]
interface QuestionGenerator
{
    /**
     * 案を作る。失敗しても例外にせず、status に理由を入れて返す。
     * 外部に送ってよいのは説明（description）と目印の下の 1 行（snippet）だけ（docs/ai.md 2.3）
     */
    public function generate(Kari $kari): GeneratedQuestion;
}
