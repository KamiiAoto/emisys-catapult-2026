<?php

declare(strict_types=1);

namespace App\Ai;

use App\Enums\AiRequestStatus;
use App\Enums\ImportStatus;
use App\Http\Requests\StoreQuestionRequest;
use App\Models\AiRequest;
use App\Models\Kari;
use App\Queries\KariDetails;
use Carbon\CarbonImmutable;
use JsonException;
use RuntimeException;
use stdClass;

/**
 * AI に送る前の入力の確認・月の上限・AI の返事の検証をして、GeneratedQuestion にする（A1 #178）。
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
    ) {}

    public function generate(Kari $kari): GeneratedQuestion
    {
        $locations = KariDetails::lastSeen($kari->locations()
            ->whereHas('import', fn ($query) => $query->where('status', ImportStatus::Succeeded->value))
            ->get());
        $location = $locations->count() === 1 ? $locations->first() : null;
        $description = $kari->description ?? '';
        $snippet = $location->snippet ?? '';

        // Do not choose arbitrarily or pass a multi-line excerpt as a one-line snippet.
        if (! $location?->marker_present || ! $this->nonBlank($description)
            || ! $this->nonBlank($snippet) || preg_match('/\R/u', $snippet) !== 0) {
            return new GeneratedQuestion(AiRequestStatus::InvalidInput);
        }

        if ($this->limitReached($kari)) {
            return new GeneratedQuestion(AiRequestStatus::BudgetExceeded);
        }

        try {
            $reply = $this->transport->request(['description' => $description, 'snippet' => $snippet]);
        } catch (JsonException) {
            return new GeneratedQuestion(AiRequestStatus::InvalidInput);
        } catch (QuestionDraftTimeout) {
            return $this->result(AiRequestStatus::Timeout);
        } catch (RuntimeException) {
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

    private function limitReached(Kari $kari): bool
    {
        if ($this->monthlyLimit <= 0) {
            return true;
        }

        $start = CarbonImmutable::now('Asia/Tokyo')->startOfMonth();

        return AiRequest::query()
            ->whereHas('kari', fn ($query) => $query->where('project_id', $kari->project_id))
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->addMonth())
            ->whereNotIn('status', [
                AiRequestStatus::NotConfigured->value,
                AiRequestStatus::InvalidInput->value,
                AiRequestStatus::BudgetExceeded->value,
            ])
            ->count() >= $this->monthlyLimit;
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

    private function nonBlank(string $value, ?int $max = null): bool
    {
        return preg_match('/[^\s\p{Z}]/u', $value) === 1
            && ($max === null || mb_strlen($value) <= $max);
    }
}
