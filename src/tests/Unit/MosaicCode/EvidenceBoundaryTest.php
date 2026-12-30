<?php

declare(strict_types=1);

namespace Tests\Unit\MosaicCode;

use App\MosaicCode\Evidence\CandidateEvidenceMatcher;
use App\MosaicCode\Evidence\RepoEvidenceIndexer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EvidenceBoundaryTest extends TestCase
{
    public function test_unrelated_settings(): void
    {
        $context = (new RepoEvidenceIndexer)->detectConfigContext(['config/services.php' => "<?php return ['github'=>['scope'=>'read:user','version'=>'v1']];"]);
        self::assertSame(['declared_version' => null, 'declared_scope' => null], $context);
    }

    private function doc(string $text, string $version = 'v2.0', string $scope = 'alpha'): array
    {
        return ['path' => $version.'.md', 'doc_kind' => 'spec', 'title' => '仕様', 'content' => $text, 'content_sha256' => hash('sha256', $text), 'declared_version' => $version, 'declared_scope' => $scope, 'metadata_json' => null];
    }

    private function candidate(): array
    {
        return ['file' => 'app/LoanRule.php', 'constant_name' => 'LIMIT', 'origin_info' => ['symbol' => 'self::LIMIT', 'value' => '125', 'status' => 'resolved_in_file']];
    }

    public static function cases(): iterable
    {
        yield 'qualified' => ['LoanRule::LIMIT は 125 で正式合意済み', true];
        yield 'other class without value' => ['RoomRule::LIMIT は正式合意済み', false];
        yield 'negation without value' => ['LoanRule::LIMITはまだ正式合意済みではない', false];
        yield 'ambiguous without value' => ['LIMIT は正式合意済み', false];
        yield 'different sentence without value' => ['LoanRule::LIMIT を参照。RoomRule::LIMIT は正式合意済み', false];
        yield 'question without value' => ['LoanRule::LIMIT は正式合意済み？', false];
        yield 'other class' => ['RoomRule::LIMIT は 125 で正式合意済み', false];
        yield 'negation' => ['LoanRule::LIMITはまだ 125 で正式合意済みではない', false];
        yield 'ambiguous' => ['LIMIT は 125 で正式合意済み', false];
        yield 'different sentence' => ['LoanRule::LIMIT を参照。RoomRule::LIMIT は 125 で正式合意済み', false];
        yield 'question' => ['LoanRule::LIMIT は 125 で正式合意済み？', false];
        yield 'decimal' => ['LoanRule::LIMIT は 0.125 で正式合意済み', false];
    }

    #[DataProvider('cases')]
    public function test_agreement(string $text, bool $agreed): void
    {
        $result = (new CandidateEvidenceMatcher)->match($this->candidate(), [$this->doc($text)], 'v2.0', 'alpha');
        self::assertSame($agreed, $result['assessment_status'] === 'formal_agreed');
    }

    public static function values(): iterable
    {
        yield 'absent' => ['125', 'LoanRule::LIMIT は正式合意済み', false];
        yield 'other number' => ['125', 'LoanRule::LIMIT は 126 で正式合意済み', false];
        yield 'same number' => ['125', 'LoanRule::LIMIT は 125 で正式合意済み', true];
        yield 'other string' => ['alpha', 'LoanRule::LIMIT は beta で正式合意済み', false];
        yield 'same string' => ['alpha', 'LoanRule::LIMIT は alpha で正式合意済み', true];
        yield 'quoted' => ['alpha', 'LoanRule::LIMIT = "alpha" で正式合意済み', true];
        yield 'prefix' => ['alpha', 'LoanRule::LIMIT は alphabet で正式合意済み', false];
        yield 'alternatives' => ['alpha', 'LoanRule::LIMIT は alpha または beta で正式合意済み', false];
        yield 'unrelated number' => ['125', '第125回 LoanRule::LIMIT は正式合意済み', false];
        yield 'different subject' => ['125', 'LoanRule::LIMIT を参照、別の値は125で正式合意済み', false];
    }

    #[DataProvider('values')]
    public function test_explicit_value(string $value, string $text, bool $expected): void
    {
        $candidate = $this->candidate();
        $candidate['origin_info']['value'] = $value;
        $result = (new CandidateEvidenceMatcher)->match($candidate, [$this->doc($text)], 'v2.0', 'alpha');
        self::assertSame($text, $result['usable_evidences'][0]['quote']);
        self::assertSame($expected, $result['assessment_status'] === 'formal_agreed');
    }

    public function test_literal_is_not_a_symbol(): void
    {
        $result = (new CandidateEvidenceMatcher)->match(['match_kind' => 'literal_direct', 'origin_info' => ['symbol' => '0.125', 'value' => '0.125']], [$this->doc('125 は正式合意済み')], 'v2.0', 'alpha');
        self::assertSame([], $result['usable_evidences']);
    }

    public function test_version_prefix(): void
    {
        $result = (new CandidateEvidenceMatcher)->match($this->candidate(), [$this->doc('LoanRule::LIMIT は 125 で正式合意済み')], '2.0', 'alpha');
        self::assertSame('formal_agreed', $result['assessment_status']);
    }

    public function test_partial_value_cannot_confirm_agreement(): void
    {
        $candidate = $this->candidate();
        $candidate['origin_info']['status'] = 'unresolved';
        $candidate['origin_info']['value'] = null;
        $result = (new CandidateEvidenceMatcher)->match($candidate, [$this->doc('LoanRule::LIMIT は 125 で正式合意済み')], '2.0', 'alpha');
        self::assertSame('insufficient_evidence', $result['assessment_status']);
    }

    public function test_version_prefix_does_not_merge_different_releases(): void
    {
        foreach (['v2.00', 'v2.0-beta', 'v2.0.1'] as $version) {
            $result = (new CandidateEvidenceMatcher)->match($this->candidate(), [$this->doc('LoanRule::LIMIT は 125 で正式合意済み', $version)], '2.0', 'alpha');
            self::assertSame('mismatch', $result['excluded_evidences'][0]['version_match']);
        }
    }

    public function test_invalid_context_is_unknown(): void
    {
        $context = (new RepoEvidenceIndexer)->detectConfigContext(['config/app.php' => '<?php return ["version"=>"\xFF","scope"=>"alpha\x00"];']);
        self::assertSame(['declared_version' => null, 'declared_scope' => null], $context);
    }

    public function test_unknown_target(): void
    {
        $text = 'LoanRule::LIMIT は 125 で正式合意済み';
        $result = (new CandidateEvidenceMatcher)->match($this->candidate(), [$this->doc($text, 'v1'), $this->doc($text, 'v2', 'beta')]);
        self::assertCount(2, $result['usable_evidences']);
        self::assertSame('insufficient_evidence', $result['assessment_status']);
    }
}
