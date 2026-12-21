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

/** A1 offline candidate. No default binding or live transport is provided. */
final readonly class ValidatedQuestionGenerator implements QuestionGenerator
{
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
            $raw = $this->transport->request(['description' => $description, 'snippet' => $snippet]);
        } catch (RuntimeException) {
            return $this->result(AiRequestStatus::ProviderError);
        }

        try {
            $response = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->result(AiRequestStatus::InvalidOutput);
        }

        if (! $response instanceof stdClass
            || ! $this->hasKeys($response, ['draft_question', 'suggested_options', 'warnings'])
            || ! is_string($response->draft_question) || ! $this->nonBlank($response->draft_question, 10000)
            || ! is_array($response->suggested_options)
            || count($response->suggested_options) > StoreQuestionRequest::MAX_OPTIONS
            || ! is_array($response->warnings)) {
            return $this->result(AiRequestStatus::InvalidOutput);
        }

        $options = $rawOptions = $warnings = [];
        foreach ($response->suggested_options as $option) {
            if (! $option instanceof stdClass || ! $this->hasKeys($option, ['label', 'value', 'kind'])
                || ! is_string($option->label) || ! $this->nonBlank($option->label, 1000)
                || ! is_string($option->value) || ! $this->nonBlank($option->value)
                || $option->kind !== 'suggested') {
                return $this->result(AiRequestStatus::InvalidOutput);
            }
            $options[] = $option->label;
            $rawOptions[] = ['label' => $option->label, 'value' => $option->value, 'kind' => 'suggested'];
        }
        foreach ($response->warnings as $warning) {
            if (! is_string($warning) || ! $this->nonBlank($warning)) {
                return $this->result(AiRequestStatus::InvalidOutput);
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

    private function result(AiRequestStatus $status): GeneratedQuestion
    {
        return new GeneratedQuestion(
            $status,
            provider: $this->provider,
            model: $this->model,
            promptVersion: $this->promptVersion,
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
