<?php

declare(strict_types=1);

namespace App\Ai;

use App\Ai\Structured\CompactV31QuestionPromptBuilder;
use App\Ai\Structured\DecisionQuestionComposer;
use App\Ai\Structured\DecisionSpecBuilder;
use App\Ai\Structured\QuestionPurposeRouter;
use App\Ai\Structured\StructuredQuestionPromptBuilder;
use App\Ai\Structured\StructuredQuestionValidator;
use App\Enums\AiRequestStatus;
use App\Http\Requests\StoreQuestionRequest;
use App\Models\AiRequest;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use stdClass;

/**
 * AI に送る前の入力の確認・月と 1 日の上限・AI の返事の検証をして、GeneratedQuestion にする（A1 #178）。
 * 通信は QuestionDraftTransport に任せる。返事は信用せず、形・件数・文字数をここで全部確かめる（docs/ai.md 4.3）
 */
final readonly class ValidatedQuestionGenerator implements QuestionGenerator
{
    /** これより長い生の返事は、JSON として読む前に捨てる */
    public const MAX_RAW_BYTES = 1024 * 1024;

    public function __construct(
        private QuestionDraftTransport $transport,
        private int $monthlyLimit,
        private string $provider,
        private string $model,
        private string $promptVersion,
        private bool $structuredMode = false,
        ?StructuredQuestionPromptBuilder $structuredPromptBuilder = null,
        private StructuredQuestionValidator $structuredValidator = new StructuredQuestionValidator,
        private QuestionPurposeRouter $purposeRouter = new QuestionPurposeRouter,
        private CompactV31QuestionPromptBuilder $compactV31PromptBuilder = new CompactV31QuestionPromptBuilder,
        private DecisionSpecBuilder $decisionSpecBuilder = new DecisionSpecBuilder,
        private DecisionQuestionComposer $decisionComposer = new DecisionQuestionComposer,
        private ?DailyAiLimit $dailyLimit = null,
    ) {
        unset($structuredPromptBuilder);
    }

    public function generate(QuestionGenerationInput $input, int $projectId): GeneratedQuestion
    {
        if ($this->structuredMode) {
            return $this->generateStructured($input, $projectId);
        }

        // どの場所の 1 行を送るかは、呼ぶ前に決まっている（App\Queries\KariInput）。ここでは文だけを確かめる
        if (! $this->nonBlank($input->description)
            || ! $this->nonBlank($input->snippet) || preg_match('/\R/u', $input->snippet) !== 0) {
            return new GeneratedQuestion(AiRequestStatus::InvalidInput);
        }

        if (! $this->reserve($projectId)) {
            return new GeneratedQuestion(AiRequestStatus::BudgetExceeded);
        }

        try {
            $reply = $this->transport->request(['description' => $input->description, 'snippet' => $input->snippet]);
        } catch (JsonException) {
            // 送る前に止まったので、上限には数えない（invalid_input の行は数えない）
            $this->release($projectId);

            return new GeneratedQuestion(AiRequestStatus::InvalidInput);
        } catch (QuestionDraftTimeout) {
            return $this->result(AiRequestStatus::Timeout);
        } catch (QuestionDraftOversized) {
            return $this->result(AiRequestStatus::InvalidOutput);
        } catch (RuntimeException $e) {
            // 公開先で 401（キー）・404（モデル名）・429（使いすぎ）を見分けるため、番号の入った文だけを残す。
            // 例外ごと残すと、頼みの中身（キーの入ったヘッダ）まで入るおそれがある（#194）
            Log::warning('AI の質問案の生成に失敗しました', [
                'provider' => $this->provider, 'model' => $this->model,
                'project_id' => $projectId, 'reason' => $e->getMessage(),
            ]);

            return $this->result(AiRequestStatus::ProviderError);
        }

        if (strlen($reply->content) > self::MAX_RAW_BYTES) {
            return $this->result(AiRequestStatus::InvalidOutput, $reply);
        }

        try {
            $response = json_decode($reply->content, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->result(AiRequestStatus::InvalidOutput, $reply);
        }

        // json_decode は重なったキーの後のほうだけを残すので、キーの数の確かめより前に見る
        if (self::hasDuplicateKeys($reply->content)) {
            return $this->result(AiRequestStatus::InvalidOutput, $reply);
        }

        if (! $response instanceof stdClass
            || ! $this->hasKeys($response, ['draft_question', 'suggested_options', 'warnings'])
            || ! is_string($response->draft_question) || ! $this->nonBlank($response->draft_question, 10000)
            || ! is_array($response->suggested_options)
            || count($response->suggested_options) > StoreQuestionRequest::MAX_OPTIONS
            || ! is_array($response->warnings)) {
            return $this->result(AiRequestStatus::InvalidOutput, $reply);
        }

        $options = $rawOptions = $warnings = [];
        foreach ($response->suggested_options as $option) {
            if (! $option instanceof stdClass || ! $this->hasKeys($option, ['label', 'value', 'kind'])
                || ! is_string($option->label) || ! $this->nonBlank($option->label, 1000)
                || ! is_string($option->value) || ! $this->nonBlank($option->value)
                || $option->kind !== 'suggested') {
                return $this->result(AiRequestStatus::InvalidOutput, $reply);
            }
            $options[] = $option->label;
            $rawOptions[] = ['label' => $option->label, 'value' => $option->value, 'kind' => 'suggested'];
        }
        foreach ($response->warnings as $warning) {
            if (! is_string($warning) || ! $this->nonBlank($warning)) {
                return $this->result(AiRequestStatus::InvalidOutput, $reply);
            }
            $warnings[] = $warning;
        }

        return new GeneratedQuestion(
            AiRequestStatus::Candidate,
            body: $response->draft_question,
            options: $options,
            warnings: $warnings,
            provider: $this->provider,
            model: $this->model,
            promptVersion: $this->promptVersion,
            inputTokens: $reply->inputTokens,
            outputTokens: $reply->outputTokens,
            response: ['draft_question' => $response->draft_question, 'suggested_options' => $rawOptions, 'warnings' => $warnings],
        );
    }

    /**
     * 構造化方式：Decision Spec 構築 → 経路振り分け:
     * - developer_only（合意済み・根拠不足・技術値）→ 外部 AI なし・上限消費なし・no_question
     * - direct_template（単純な決定事項）          → 外部 AI なし・上限消費なし・直接質問案組み立て
     * - use_ai（複雑・相反）                       → 月次上限確認 → v3.1（識別子非露出）で AI 生成
     */
    private function generateStructured(QuestionGenerationInput $input, int $projectId): GeneratedQuestion
    {
        if ($input->structuredInput === null) {
            return new GeneratedQuestion(
                AiRequestStatus::NoQuestion,
                warnings: ['構造または根拠文書が取得できないため、AI による顧客質問の自動生成を行いませんでした。人の確認のうえ、必要に応じて手で下書きを作成してください。'],
                provider: $this->provider,
                model: $this->model,
                promptVersion: $this->promptVersion,
                response: [
                    'outcome' => 'no_question',
                    'purpose' => QuestionPurposeRouter::PURPOSE_DEVELOPER_REVIEW_REQUIRED,
                    'generation_source' => 'suppressed',
                    'external_ai_called' => false,
                    'auto_excluded' => false,
                    'requires_human_confirmation' => true,
                ],
                noQuestionReason: '構造または根拠が取得できないため、開発者の確認事項として留めました（自動除外なし）。必要に応じて既存の手書き経路で質問を作成してください。',
            );
        }

        $predictedRole = isset($input->structuredInput['predicted_role']) && is_string($input->structuredInput['predicted_role'])
            ? $input->structuredInput['predicted_role']
            : null;
        $decisionSpec = $this->decisionSpecBuilder->build($input->structuredInput, $predictedRole, $input->decisionOverrides);

        if ($decisionSpec['route_mode'] === 'developer_only') {
            $routing = $this->purposeRouter->route($input->structuredInput);
            $warnings = $routing['warning'] !== null ? [$routing['warning']] : [];

            return new GeneratedQuestion(
                AiRequestStatus::NoQuestion,
                warnings: $warnings,
                provider: $this->provider,
                model: $this->model,
                promptVersion: $this->promptVersion,
                response: [
                    'outcome' => 'no_question',
                    'purpose' => $routing['purpose'],
                    'generation_source' => 'suppressed',
                    'external_ai_called' => false,
                    'decision_spec' => $decisionSpec,
                    'auto_excluded' => false,
                    'requires_human_confirmation' => true,
                ],
                noQuestionReason: $routing['reason'],
            );
        }

        // 単純な決定事項は外部 AI を呼ばず、利用枠も消費せずに直接質問案を組み立てる
        if ($decisionSpec['route_mode'] === 'direct_template') {
            $direct = $this->decisionComposer->composeDirect($decisionSpec, $input->structuredInput);
            if ($direct->outcome !== 'question_needed') {
                return new GeneratedQuestion(
                    AiRequestStatus::InvalidOutput,
                    warnings: $direct->warnings,
                    provider: DecisionQuestionComposer::DIRECT_PROVIDER,
                    model: DecisionQuestionComposer::DIRECT_MODEL,
                    promptVersion: DecisionQuestionComposer::DIRECT_PROMPT_VERSION,
                    response: [
                        ...$direct->toArray(),
                        'generation_source' => 'decision_direct_template',
                        'external_ai_called' => false,
                        'decision_spec' => $decisionSpec,
                    ],
                );
            }
            $options = array_map(static fn (array $opt): string => $opt['label'], $direct->suggestedOptions);

            return new GeneratedQuestion(
                AiRequestStatus::Candidate,
                body: $direct->draftQuestion,
                options: $options,
                warnings: $direct->warnings,
                provider: DecisionQuestionComposer::DIRECT_PROVIDER,
                model: DecisionQuestionComposer::DIRECT_MODEL,
                promptVersion: DecisionQuestionComposer::DIRECT_PROMPT_VERSION,
                inputTokens: null,
                outputTokens: null,
                response: [
                    ...$direct->toArray(),
                    'generation_source' => 'decision_direct_template',
                    'external_ai_called' => false,
                    'decision_spec' => $decisionSpec,
                ],
            );
        }

        // 複雑・相反ケースのみ外部 AI 利用枠を消費し、軽量・識別子非露出版 v3.1 で生成する
        if (! $this->reserve($projectId)) {
            return new GeneratedQuestion(AiRequestStatus::BudgetExceeded);
        }

        $usedPromptVersion = CompactV31QuestionPromptBuilder::PROMPT_VERSION;
        try {
            $prompt = $this->compactV31PromptBuilder->build($input->structuredInput, $predictedRole);
            $reply = $this->transport instanceof GroqQuestionDraftTransport
                ? $this->transport->requestPrompt($prompt)
                : $this->transport->request(['description' => $prompt->systemInstruction, 'snippet' => $prompt->userPayloadJson]);
        } catch (JsonException) {
            $this->release($projectId);

            return new GeneratedQuestion(AiRequestStatus::InvalidInput);
        } catch (QuestionDraftTimeout) {
            return $this->result(AiRequestStatus::Timeout);
        } catch (QuestionDraftOversized) {
            return $this->result(AiRequestStatus::InvalidOutput);
        } catch (RuntimeException $e) {
            Log::warning('AI の質問案の生成に失敗しました', [
                'provider' => $this->provider, 'model' => $this->model,
                'project_id' => $projectId, 'reason' => $e->getMessage(),
            ]);

            return $this->result(AiRequestStatus::ProviderError);
        }

        $validated = $this->structuredValidator->validate(
            rawJson: $reply->content,
            structuredInput: $input->structuredInput,
            provider: $this->provider,
            model: $this->model,
            promptVersion: $usedPromptVersion,
            externalAiCalled: true,
        );

        $meta = [
            ...$validated->toArray(),
            'generation_source' => 'ai_v3_1',
            'external_ai_called' => true,
            'decision_spec' => $decisionSpec,
        ];

        if ($validated->outcome === 'no_question') {
            return new GeneratedQuestion(
                AiRequestStatus::NoQuestion,
                warnings: $validated->warnings,
                provider: $this->provider,
                model: $this->model,
                promptVersion: $usedPromptVersion,
                inputTokens: $reply->inputTokens,
                outputTokens: $reply->outputTokens,
                response: $meta,
                noQuestionReason: $validated->noQuestionReason,
            );
        }

        if ($validated->outcome === 'generation_failed') {
            return new GeneratedQuestion(
                AiRequestStatus::InvalidOutput,
                warnings: $validated->warnings,
                provider: $this->provider,
                model: $this->model,
                promptVersion: $usedPromptVersion,
                inputTokens: $reply->inputTokens,
                outputTokens: $reply->outputTokens,
                response: $meta,
            );
        }

        $options = array_map(static fn (array $opt): string => $opt['label'], $validated->suggestedOptions);

        return new GeneratedQuestion(
            AiRequestStatus::Candidate,
            body: $validated->draftQuestion,
            options: $options,
            warnings: $validated->warnings,
            provider: $this->provider,
            model: $this->model,
            promptVersion: $usedPromptVersion,
            inputTokens: $reply->inputTokens,
            outputTokens: $reply->outputTokens,
            response: $meta,
        );
    }

    /**
     * 月の上限の枠を 1 つ取る。取れなければ false（budget_exceeded）。
     * 数える行（ai_requests）は返事の後にしか書かれないので、返事を待っている間の分はキャッシュの数で数える。
     * 数は、その月の行の数から始め、AI を呼ぶたびに 1 足す（減らすのは、送らずに終わったときだけ）
     */
    private function reserve(int $projectId): bool
    {
        if ($this->monthlyLimit <= 0) {
            return false;
        }

        [$start, $key] = $this->budgetWindow($projectId);
        $rows = AiRequest::query()
            ->whereHas('kari', fn ($query) => $query->where('project_id', $projectId))
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->addMonth())
            ->whereNotIn('status', [
                AiRequestStatus::NotConfigured->value,
                AiRequestStatus::InvalidInput->value,
                AiRequestStatus::BudgetExceeded->value,
            ])
            ->where(function ($query): void {
                // 直接生成（外部 AI 不使用）は月次 API 利用枠を消費しない
                $query->whereNull('provider')
                    ->orWhere('provider', '!=', DecisionQuestionComposer::DIRECT_PROVIDER);
            })
            ->where(function ($query): void {
                // 事前判定で AI を呼ばずに返した no_question は月次上限に数えない
                $query->where('status', '!=', AiRequestStatus::NoQuestion->value)
                    ->orWhereNotNull('input_tokens')
                    ->orWhereNotNull('output_tokens')
                    ->orWhere('response->external_ai_called', true);
            })
            ->count();
        if ($rows >= $this->monthlyLimit) {
            return false;
        }

        Cache::add($key, $rows, $start->addMonth()->addDay());
        $taken = (int) Cache::increment($key);
        if (max($taken, $rows + 1) > $this->monthlyLimit) {
            Cache::decrement($key);

            return false;
        }
        // 月の枠が取れたら、1 日の枠（利用者ごと・全体）も取る。取れなければ、月の枠を返す
        if ($this->dailyLimit?->reserve() === false) {
            Cache::decrement($key);

            return false;
        }

        return true;
    }

    private function release(int $projectId): void
    {
        Cache::decrement($this->budgetWindow($projectId)[1]);
        $this->dailyLimit?->release();
    }

    /** @return array{CarbonImmutable, string} その月の始まり（日本時間）と、数を置くキャッシュのキー */
    private function budgetWindow(int $projectId): array
    {
        $start = CarbonImmutable::now('Asia/Tokyo')->startOfMonth();

        return [$start, 'ai-budget:'.$projectId.':'.$start->format('Y-m')];
    }

    /** 返事を受け取れたときは、使えなくてもトークン数は残す（上限と費用を見るため） */
    private function result(AiRequestStatus $status, ?QuestionDraftReply $reply = null): GeneratedQuestion
    {
        return new GeneratedQuestion(
            $status,
            provider: $this->provider,
            model: $this->model,
            promptVersion: $this->promptVersion,
            inputTokens: $reply?->inputTokens,
            outputTokens: $reply?->outputTokens,
        );
    }

    /** @param list<string> $expected */
    private function hasKeys(stdClass $object, array $expected): bool
    {
        $keys = array_keys(get_object_vars($object));

        return count($keys) === count($expected) && array_diff($expected, $keys) === [];
    }

    /**
     * 見える文字が 1 つでもあるか。7-2 で手で書いた文と同じく、見えない文字（Str::INVISIBLE_CHARACTERS）と、
     * 空白・制御文字・書式の文字（\p{Z}・\p{C}）だけの文は空とみなす
     */
    private function nonBlank(string $value, ?int $max = null): bool
    {
        $visible = preg_replace('/['.Str::INVISIBLE_CHARACTERS.']/u', '', $value) ?? '';

        return preg_match('/[^\s\p{Z}\p{C}]/u', $visible) === 1
            && ($max === null || mb_strlen($value) <= $max);
    }

    /** 同じオブジェクトの中に同じキーが 2 つあるか。$json は json_decode で読めた文字列だけを渡す */
    private static function hasDuplicateKeys(string $json): bool
    {
        preg_match_all('/"(?:[^"\\\\]++|\\\\.)*+"|[{}\[\]:]/u', $json, $matches);
        $tokens = $matches[0];
        /** @var list<array<array-key, true>|null> $stack オブジェクトなら見たキー、配列なら null */
        $stack = [];
        foreach ($tokens as $i => $token) {
            if ($token === '{') {
                $stack[] = [];
            } elseif ($token === '[') {
                $stack[] = null;
            } elseif ($token === '}' || $token === ']') {
                array_pop($stack);
            } elseif ($token[0] === '"' && ($tokens[$i + 1] ?? null) === ':' && $stack !== [] && end($stack) !== null) {
                $key = (string) json_decode($token);
                $top = array_key_last($stack);
                if (isset($stack[$top][$key])) {
                    return true;
                }
                $stack[$top][$key] = true;
            }
        }

        return false;
    }
}
