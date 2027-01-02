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

    private const AGREEMENT = 'LoanRule::LIMIT は 125 で正式合意済み。';

    public static function documentStates(): iterable
    {
        yield 'root sibling blocking state before specification' => ["# 状態\n- 状態: 承認待ち\n# 仕様\n".self::AGREEMENT, 'undecided'];
        yield 'root past decision remains excluded' => ["# 過去の決定\n- 状態: 承認待ち\n# 仕様\n".self::AGREEMENT, 'formal_agreed'];
        yield 'root unrelated section remains excluded' => ["# 別件\n- 状態: 承認待ち\n# 仕様\n".self::AGREEMENT, 'formal_agreed'];
        yield 'blocking state in sibling section before specification' => ["# 貸出の決まり\n- 対象版: v2\n- 対象施設: alpha\n## 状態\n- 状態: 承認待ち\n## 仕様\n".self::AGREEMENT, 'undecided'];
        yield 'blocking state in sibling section after specification' => ["# 貸出の決まり\n## 仕様\n".self::AGREEMENT."\n## 承認状況\nこの文書は承認待ちです。", 'undecided'];
        yield 'past decision sibling remains excluded' => ["# LoanRule\n## 仕様\n".self::AGREEMENT."\n## 過去の決定\nこの合意は撤回しました。", 'formal_agreed'];
        yield 'current threshold subsection' => ["# LoanRule\n".self::AGREEMENT."\n## Threshold\n- 状態: 未承認", 'undecided'];
        yield 'comparison with old version subsection' => ["# LoanRule\n".self::AGREEMENT."\n## 旧版との比較\n- 状態: 未承認", 'undecided'];
        yield 'review pending' => [self::AGREEMENT."\n- 状態: この文書は承認待ち", 'undecided'];
        yield 'review reopened' => [self::AGREEMENT."\nこの合意は未決に戻した。", 'undecided'];
        yield 'header' => ["- 状態：承認待ち\n".self::AGREEMENT, 'undecided'];
        yield 'withdrawn' => [self::AGREEMENT.'この合意を撤回した。', 'undecided'];
        yield 'outside quote' => [self::AGREEMENT.str_repeat("\n補足", 15)."\n本文書は撤回済み。", 'undecided'];
        yield 'unrelated' => [self::AGREEMENT."\n別件は承認待ち。別の合意を撤回した。返却はできない。", 'formal_agreed'];
        yield 'negated' => [self::AGREEMENT.'この文書は承認待ちではない。', 'formal_agreed'];
        yield 'status label' => [self::AGREEMENT."\nステータス: 承認待ち", 'undecided'];
        yield 'bold state' => [self::AGREEMENT."\n**状態**: 承認待ち", 'undecided'];
        yield 'unapproved state' => [self::AGREEMENT."\n状態: 未承認", 'undecided'];
        yield 'withdrawn polite' => [self::AGREEMENT."\nこの合意は撤回しました。", 'undecided'];
        yield 'same section header' => ["# LoanRule\n- **状態**: 承認待ち\n".self::AGREEMENT, 'undecided'];
        yield 'preamble before sections' => ["- ステータス: 承認待ち\n\n# LoanRule\n".self::AGREEMENT, 'undecided'];
        yield 'ambiguous child section' => ["# LoanRule\n".self::AGREEMENT."\n## 補足\n状態: 未承認", 'undecided'];
        yield 'other section control' => ["# LoanRule\n".self::AGREEMENT."\n# 別件\n- 状態: 承認待ち", 'formal_agreed'];
        yield 'past decision sibling' => ["# 過去の決定\n- 状態: 承認待ち\n# 現行仕様\n".self::AGREEMENT, 'formal_agreed'];
        yield 'past decision child' => ["# LoanRule\n".self::AGREEMENT."\n## 過去の決定\nこの合意は撤回しました。", 'formal_agreed'];
        yield 'blockquote control' => [self::AGREEMENT."\n> - 状態: 承認待ち", 'formal_agreed'];
        yield 'code fence control' => [self::AGREEMENT."\n```\n- 状態: 承認待ち\n```", 'formal_agreed'];
        yield 'other target control' => [self::AGREEMENT."\nRoomRule::LIMIT は承認待ち。\n別件のステータス: 承認待ち", 'formal_agreed'];
        yield 'general negation control' => [self::AGREEMENT."\n返却できない場合は未承認扱いとは限らない。", 'formal_agreed'];
    }

    #[DataProvider('documentStates')]
    public function test_document_state(string $text, string $expected): void
    {
        $result = (new CandidateEvidenceMatcher)->match($this->candidate(), [$this->doc($text)], '2.0', 'alpha');
        self::assertSame($expected, $result['assessment_status']);
        self::assertSame(hash('sha256', $text), $result['usable_evidences'][0]['content_sha256']);
        self::assertStringContainsString(self::AGREEMENT, $result['usable_evidences'][0]['quote']);
    }

    public function test_conflict_is_limited_to_current_evidence(): void
    {
        $matcher = new CandidateEvidenceMatcher;
        $positive = $this->doc(self::AGREEMENT);
        $pending = self::AGREEMENT."\nこの合意は未決に戻した。";
        $negative = $this->doc($pending, '2.0');
        foreach ([[$positive, $negative], [$negative, $positive]] as $docs) {
            $result = $matcher->match($this->candidate(), $docs, '2.0', 'alpha');
            self::assertSame('conflicting_evidence', $result['assessment_status']);
            self::assertCount(2, $result['usable_evidences']);
        }
        $others = [$this->doc($pending, 'v1'), $this->doc($pending, 'v2.0', 'beta')];
        $result = $matcher->match($this->candidate(), [$positive, ...$others], '2.0', 'alpha');
        self::assertSame('formal_agreed', $result['assessment_status']);
        self::assertSame('mismatch', $result['excluded_evidences'][0]['version_match']);
        self::assertSame('mismatch', $result['excluded_evidences'][1]['scope_match']);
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

    public function test_r4_only_explicit_top_level_pairs_define_billing_context(): void
    {
        $indexer = new RepoEvidenceIndexer;
        $none = ['declared_version' => null, 'declared_scope' => null];
        foreach (['scope', 'tenant', 'facility'] as $key) {
            $source = "<?php return ['version'=>'v2', '$key'=>'alpha'];";
            self::assertSame(['declared_version' => 'v2', 'declared_scope' => 'alpha'], $indexer->detectConfigContext(['config/billing.php' => $source]));
            foreach (['oauth', 'services', 'auth'] as $ignored) {
                self::assertSame($none, $indexer->detectConfigContext(["config/$ignored.php" => $source]));
            }
            self::assertSame($none, $indexer->detectConfigContext(['config/billing.php' => "<?php return ['version'=>'v2', /* '$key'=>'alpha' */ 'oauth'=>['$key'=>'beta']];"]));
        }
    }

    public function test_r4_only_distinct_explicit_current_values_conflict(): void
    {
        $matcher = new CandidateEvidenceMatcher;
        $candidate = $this->candidate() + ['enclosing_scope' => 'method:App\LoanRule::check'];
        $first = $this->doc(self::AGREEMENT);
        $second = $this->doc('App\LoanRule::LIMIT は 200 で正式合意済み。');
        $second['path'] = 'other.md';
        foreach ([[$first, $second], [$second, $first]] as $pair) {
            self::assertSame('conflicting_evidence', $matcher->match($candidate, $pair, '2.0', 'alpha')['assessment_status']);
        }
        self::assertSame('insufficient_evidence', $matcher->match($candidate, [$second], '2.0', 'alpha')['assessment_status']);
        foreach (['LoanRule::LIMIT は「125」で正式合意済み', 'LoanRule::LIMIT は 125 または 200 で正式合意済み', '200 で正式合意済み', 'Other\App\LoanRule::LIMIT は 200 で正式合意済み', 'LoanRule::LIMIT::OTHER は未決'] as $control) {
            self::assertSame('formal_agreed', $matcher->match($candidate, [$first, $this->doc($control)], '2.0', 'alpha')['assessment_status']);
        }
        foreach (['LoanRule::LIMIT: 未決', 'App\LoanRule::LIMIT は未決', '\App\LoanRule::LIMIT は未決'] as $pending) {
            self::assertSame('undecided', $matcher->match($candidate, [$this->doc($pending)], '2.0', 'alpha')['assessment_status']);
        }
    }

    public function test_product_context_precedes_aux_configs_without_mixing_tiers(): void
    {
        $indexer = new RepoEvidenceIndexer;
        $productSource = "<?php return ['version'=>'v2','scope'=>'alpha'];";
        $auxSource = "<?php return ['version'=>'v9','tenant'=>'beta'];";

        // 製品設定（app / product / spec）が補助設定（billing / payment）に優先され、順序で結果が変わらない
        foreach (['config/app.php', 'config/product.php', 'config/spec.php'] as $productPath) {
            foreach (['config/billing.php', 'config/payment.php'] as $auxPath) {
                $expected = ['declared_version' => 'v2', 'declared_scope' => 'alpha'];
                self::assertSame($expected, $indexer->detectConfigContext([$productPath => $productSource, $auxPath => $auxSource]));
                self::assertSame($expected, $indexer->detectConfigContext([$auxPath => $auxSource, $productPath => $productSource]));
            }
        }

        // 製品設定同士の矛盾は補助設定があっても不明（null）のまま
        $conflictVersion = [
            'config/app.php' => "<?php return ['version'=>'v2','scope'=>'alpha'];",
            'config/product.php' => "<?php return ['version'=>'v3','scope'=>'alpha'];",
            'config/billing.php' => $auxSource,
        ];
        self::assertSame(['declared_version' => null, 'declared_scope' => 'alpha'], $indexer->detectConfigContext($conflictVersion));
        self::assertSame(['declared_version' => null, 'declared_scope' => 'alpha'], $indexer->detectConfigContext(array_reverse($conflictVersion, true)));

        $conflictScope = [
            'config/app.php' => "<?php return ['version'=>'v2','scope'=>'alpha'];",
            'config/spec.php' => "<?php return ['version'=>'v2','scope'=>'gamma'];",
            'config/payment.php' => $auxSource,
        ];
        self::assertSame(['declared_version' => 'v2', 'declared_scope' => null], $indexer->detectConfigContext($conflictScope));
        self::assertSame(['declared_version' => 'v2', 'declared_scope' => null], $indexer->detectConfigContext(array_reverse($conflictScope, true)));

        // 製品設定の不正値を補助設定で補完しない
        $invalidProduct = [
            'config/app.php' => '<?php return ["version"=>"\xFF","scope"=>"alpha\x00"];',
            'config/billing.php' => $auxSource,
        ];
        self::assertSame(['declared_version' => null, 'declared_scope' => null], $indexer->detectConfigContext($invalidProduct));
        self::assertSame(['declared_version' => null, 'declared_scope' => null], $indexer->detectConfigContext(array_reverse($invalidProduct, true)));

        // 製品設定の部分宣言（version のみ / scope のみ）を補助設定で補完せず、別階層を混ぜない
        $partialVersionOnly = [
            'config/app.php' => "<?php return ['version'=>'v2'];",
            'config/billing.php' => $auxSource,
        ];
        self::assertSame(['declared_version' => 'v2', 'declared_scope' => null], $indexer->detectConfigContext($partialVersionOnly));
        self::assertSame(['declared_version' => 'v2', 'declared_scope' => null], $indexer->detectConfigContext(array_reverse($partialVersionOnly, true)));

        $partialScopeOnly = [
            'config/app.php' => "<?php return ['scope'=>'alpha'];",
            'config/payment.php' => $auxSource,
        ];
        self::assertSame(['declared_version' => null, 'declared_scope' => 'alpha'], $indexer->detectConfigContext($partialScopeOnly));
        self::assertSame(['declared_version' => null, 'declared_scope' => 'alpha'], $indexer->detectConfigContext(array_reverse($partialScopeOnly, true)));

        // 製品設定に対象宣言がない場合は、既存の安全な組条件の下で補助設定を使用する
        self::assertSame(
            ['declared_version' => 'v9', 'declared_scope' => 'beta'],
            $indexer->detectConfigContext([
                'config/app.php' => "<?php return ['name'=>'Demo','env'=>'production'];",
                'config/billing.php' => $auxSource,
            ]),
        );

        // OAuth / services / auth・入れ子・コメントは根拠にしない
        self::assertSame(
            ['declared_version' => null, 'declared_scope' => null],
            $indexer->detectConfigContext([
                'config/app.php' => "<?php return [/* 'version'=>'v2', 'scope'=>'alpha' */ 'nested'=>['version'=>'v2','scope'=>'alpha']];",
                'config/oauth.php' => "<?php return ['version'=>'v9','tenant'=>'beta'];",
                'config/services.php' => "<?php return ['version'=>'v9','tenant'=>'beta'];",
                'config/auth.php' => "<?php return ['version'=>'v9','tenant'=>'beta'];",
                'config/billing.php' => "<?php return ['nested'=>['version'=>'v9','tenant'=>'beta']];",
            ]),
        );
    }
}
