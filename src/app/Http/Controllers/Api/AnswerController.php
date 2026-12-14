<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AnswerFormResource;
use App\Support\AnswerLink;

/**
 * お客様の回答（docs/api.md 8 章）。ログインしないで使うので、見せてよいかはリンクの文字だけで決まる
 */
class AnswerController extends Controller
{
    /**
     * 8-1 質問を見る。無いリンクは 404、使えないリンクは 410（理由つき）
     */
    public function show(string $token): AnswerFormResource
    {
        $question = AnswerLink::find($token);
        AnswerLink::ensureUsable($question);

        return new AnswerFormResource($question);
    }
}
