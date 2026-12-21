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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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

        if (! $this->reserve($kari)) {
            return new GeneratedQuestion(AiRequestStatus::BudgetExceeded);
        }

        try {
            $reply = $this->transport->request(['description' => $description, 'snippet' => $snippet]);
        } catch (JsonException) {
            // 送る前に止まったので、上限には数えない（invalid_input の行は数えない）
            $this->release($kari);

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
                'kari_id' => $kari->id, 'reason' => $e->getMessage(),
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
     * 月の上限の枠を 1 つ取る。取れなければ false（budget_exceeded）。
     * 数える行（ai_requests）は返事の後にしか書かれないので、返事を待っている間の分はキャッシュの数で数える。
     * 数は、その月の行の数から始め、AI を呼ぶたびに 1 足す（減らすのは、送らずに終わったときだけ）
     */
    private function reserve(Kari $kari): bool
    {
        if ($this->monthlyLimit <= 0) {
            return false;
        }

        [$start, $key] = $this->budgetWindow($kari);
        $rows = AiRequest::query()
            ->whereHas('kari', fn ($query) => $query->where('project_id', $kari->project_id))
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $start->addMonth())
            ->whereNotIn('status', [
                AiRequestStatus::NotConfigured->value,
                AiRequestStatus::InvalidInput->value,
                AiRequestStatus::BudgetExceeded->value,
            ])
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

        return true;
    }

    private function release(Kari $kari): void
    {
        Cache::decrement($this->budgetWindow($kari)[1]);
    }

    /** @return array{CarbonImmutable, string} その月の始まり（日本時間）と、数を置くキャッシュのキー */
    private function budgetWindow(Kari $kari): array
    {
        $start = CarbonImmutable::now('Asia/Tokyo')->startOfMonth();

        return [$start, 'ai-budget:'.$kari->project_id.':'.$start->format('Y-m')];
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
