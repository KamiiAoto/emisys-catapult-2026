<?php

namespace App\Queries;

use App\Ai\QuestionGenerationInput;
use App\Models\Kari;
use App\Models\KariLocation;
use Illuminate\Database\Eloquent\Collection;

/**
 * 7-1 で AI に渡す物と、その指紋（ai_requests.input_hash）。場所を 1 回だけ読んで、両方をそこから作る（docs/ai.md 4.4・#134）。
 * 別々に読むと、間に取込みが入ったときに、AI に渡した 1 行と記録した指紋が違う時点の物になる。
 */
final readonly class KariInput
{
    /**
     * @param  ?QuestionGenerationInput  $toAi  送る 1 行を 1 つに選べないときは null（AI を呼ばずに invalid_input にする）
     */
    private function __construct(
        public string $hash,
        public ?QuestionGenerationInput $toAi,
    ) {}

    public static function read(Kari $kari): self
    {
        $locations = KariInputHash::locations($kari);

        return new self(KariInputHash::from($kari, $locations), self::toAi($kari, $locations));
    }

    /**
     * 最後に見つかった取込みで、目印のある場所がちょうど 1 つのときだけ選ぶ。2 つ以上あるときに、どれか 1 つを選ぶことはしない。
     * 文が空・2 行以上のときは、送る前に ValidatedQuestionGenerator が止める
     *
     * @param  Collection<int, KariLocation>  $locations
     */
    private static function toAi(Kari $kari, Collection $locations): ?QuestionGenerationInput
    {
        $location = $locations->count() === 1 ? $locations->first() : null;
        if ($location === null) {
            return null;
        }
        $isAdopted = ($kari->source_type ?? Kari::SOURCE_MARKER) === Kari::SOURCE_CANDIDATE_ADOPTED;
        if (! $location->marker_present && ! $isAdopted) {
            return null;
        }

        return new QuestionGenerationInput($kari->description ?? '', $location->snippet ?? '');
    }
}
