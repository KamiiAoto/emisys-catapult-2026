<?php

declare(strict_types=1);

namespace App\MosaicCode\Precedents;

use App\Models\ReviewPrecedent;

/**
 * 人が確認した役割付き事例を教師データとするローカル役割推定器。
 *
 * - v1（比較用ベースライン）: `weighted_knn_cosine_v1`（完全・高い全体類似度に依存）
 * - v2（改善版）: `combined_feature_nb_knn_v2`
 *   AST で正規化した共通特徴（反転吸収・変数経由・条件分割・1-hop メソッド呼出し）を用い、
 *   複数の非完全一致事例から Laplace 平滑化対数オッズで特徴を組み合わせて推定する。
 * - 低信頼・根拠薄弱・候補間拮抗・未解決関係のみで裏付けがない場合は unknown を維持する。
 * - 推定だけで仮置き認定や顧客確認の要否を確定しない（補助情報のみ）。
 */
final class LocalRoleClassifier
{
    public const METHOD = 'combined_feature_nb_knn_v2';

    public const LEGACY_METHOD = 'weighted_knn_cosine_v1';

    public const TOP_K = 5;

    public const MIN_NEIGHBOR_SIMILARITY = 0.35;

    public const MIN_TOP_SIMILARITY = 0.50;

    public const MIN_MARGIN = 0.12;

    public const MIN_V2_COMBINED_LOG_ODDS = 0.65;

    public const MIN_V2_MARGIN = 0.10;

    /**
     * 役割識別に効くが汎用すぎる／メタ寄りの特徴（単独では推定根拠とみなさない）。
     *
     * @var list<string>
     */
    private const GENERIC_ONLY_PREFIXES = [
        'origin_kind:',
        'match_kind:',
        'value_shape:',
        'operand_side:',
        'op_exact:',
        'call_fan_in:',
        'call_fan_out:',
        'usage_shape:equality_flag',
        'cond_in_if',
        'flow_compound_condition',
        'peer_shape:var_or_prop',
        'peer_shape:method_call',
        'usage_has_callers',
        'usage_has_callees',
        'effect_sets_flag',
        'calc_in_return',
        'calc_has_numeric_return_type',
    ];

    /**
     * @var array<string, string>
     */
    private const ROLE_LABELS = [
        'upper_limit' => '上限',
        'lower_limit' => '下限',
        'time_boundary' => '時間境界（業務条件）',
        'technical_guard' => '技術的ガード（内部運用）',
        'step_unit' => '刻み・単位',
        'unit_rate' => '料金単価・単位レート',
        'business_multiplier' => '業務上の倍率・係数',
        'technical_conversion' => '技術的な換算係数',
        'unknown' => '役割不明',
    ];

    /**
     * @var array<string, string>
     */
    private const UNRESOLVED_LABELS = [
        'peer_method_body_unresolved' => '比較相手メソッド本体が別ファイル/外部のため未解析',
        'bool_var_consumer_not_found' => '分割された bool 変数の利用分岐を同一メソッド内で特定できず',
        'bool_var_reassigned' => 'bool 変数が途中で再代入されているため追跡保留',
        'helper_caller_effect_unresolved' => '述語メソッドの呼出元での分岐効果が未解析',
        'dynamic_call_unresolved' => '動的呼出しのため静的解決不可',
        'origin_unresolved' => '値の由来が未解決',
        'ast_parse_failed' => 'AST解析に失敗',
        'comparison_ast_node_not_found' => '対応する比較ASTノードを特定できず',
    ];

    public function __construct(
        private readonly StructuralRoleFeatureExtractor $featureExtractor = new StructuralRoleFeatureExtractor,
        private readonly PrecedentStructureExtractor $ruleExtractor = new PrecedentStructureExtractor,
    ) {}

    /**
     * 改善版 v2 による推定（v1 kNN と固定規則の比較結果も同時返却）。
     *
     * @param  array<string, mixed>  $candidate
     * @param  array{enclosing_node?: ?string, called_by?: list<string>, calls?: list<string>}  $usageRelations
     * @param  iterable<ReviewPrecedent>  $precedents
     * @return array<string, mixed>
     */
    public function predict(array $candidate, array $usageRelations, iterable $precedents): array
    {
        $precedentList = is_array($precedents) ? $precedents : iterator_to_array($precedents, false);
        $baselineRole = $this->ruleExtractor->extract($candidate)['value_role'];
        $queryVec = $this->featureExtractor->extract($candidate, $usageRelations);
        $unresolved = array_values(array_unique(array_filter(
            is_array($candidate['unresolved_relations'] ?? null) ? $candidate['unresolved_relations'] : [],
            static fn (mixed $v): bool => is_string($v) && $v !== '',
        )));
        $canonicalForm = is_string($candidate['canonical_form'] ?? null) ? $candidate['canonical_form'] : null;

        // Run previous v1 kNN model for direct comparison
        $v1Result = $this->predictV1($candidate, $usageRelations, $precedentList);

        // Gather labeled training precedents
        $training = [];
        $roleCounts = [];
        $featureRoleCounts = [];
        $featureWeightSums = [];
        $featureTotalHits = [];
        $totalDocs = 0;

        foreach ($precedentList as $p) {
            $role = (string) ($p->getAttribute('value_role') ?? 'unknown');
            if ($role === '' || $role === 'unknown') {
                continue;
            }
            $vec = $this->featureExtractor->fromPrecedent($p);
            $training[] = [
                'id' => (int) ($p->id ?? 0),
                'title' => (string) $p->title,
                'role' => $role,
                'vec' => $vec,
                'is_synthetic' => (bool) $p->is_synthetic,
                'role_source' => (string) ($p->getAttribute('role_source') ?? 'human'),
            ];
            $totalDocs++;
            $roleCounts[$role] = ($roleCounts[$role] ?? 0) + 1;
            foreach ($vec as $fk => $fw) {
                $featureRoleCounts[$fk][$role] = ($featureRoleCounts[$fk][$role] ?? 0) + 1;
                $featureWeightSums[$fk] = ($featureWeightSums[$fk] ?? 0.0) + $fw;
                $featureTotalHits[$fk] = ($featureTotalHits[$fk] ?? 0) + 1;
            }
        }

        if ($totalDocs === 0) {
            return $this->abstainV2(
                status: 'no_training_data',
                reason: '役割付きの教師事例がまだないため、unknown を維持します。',
                baselineRole: $baselineRole,
                v1Result: $v1Result,
                trainingCount: 0,
                queryVec: $queryVec,
                unresolved: $unresolved,
                canonicalForm: $canonicalForm,
                neighbors: [],
            );
        }

        // 1. Compute kNN cosine similarities on AST-normalized features
        $neighbors = [];
        foreach ($training as $row) {
            $rawSim = $this->cosineSimilarity($queryVec, $row['vec']);
            // Human-confirmed precedents receive a mild precedence multiplier (1.15x capped at 1.0)
            // over synthetic pretraining patterns, keeping both strictly distinguishable via role_source.
            $sourceBoost = $row['role_source'] === 'human' ? 1.15 : 1.0;
            $sim = min(1.0, $rawSim * $sourceBoost);
            if ($rawSim < 0.25) {
                continue;
            }
            $shared = [];
            foreach ($queryVec as $k => $qv) {
                if (isset($row['vec'][$k])) {
                    $shared[$k] = min($qv, $row['vec'][$k]);
                }
            }
            arsort($shared, SORT_NUMERIC);
            $neighbors[] = [
                'id' => $row['id'],
                'title' => $row['title'],
                'value_role' => $row['role'],
                'role_label' => self::label($row['role']),
                'similarity' => round($sim, 4),
                'raw_similarity' => round($rawSim, 4),
                'shared_keys' => array_keys(array_slice($shared, 0, 5, true)),
                'is_synthetic' => $row['is_synthetic'],
                'role_source' => $row['role_source'],
            ];
        }
        usort($neighbors, static function (array $a, array $b): int {
            if ($b['similarity'] !== $a['similarity']) {
                return $b['similarity'] <=> $a['similarity'];
            }

            return $b['id'] <=> $a['id'];
        });
        $topK = array_slice($neighbors, 0, self::TOP_K);
        $bestSim = $topK !== [] ? $topK[0]['similarity'] : 0.0;
        $bestRawSim = $topK !== [] ? max(array_column($topK, 'raw_similarity')) : 0.0;

        $nearestDisplay = array_map(
            fn (array $n): array => [
                'id' => $n['id'],
                'title' => $n['title'],
                'value_role' => $n['value_role'],
                'role_label' => $n['role_label'],
                'similarity' => round($n['similarity'], 3),
                'shared_features' => array_map(
                    fn (string $k): string => $this->featureExtractor->describeFeature($k),
                    $n['shared_keys'],
                ),
                'is_synthetic' => $n['is_synthetic'],
                'role_source' => $n['role_source'],
            ],
            array_slice($topK, 0, 3),
        );

        // 2. Check if query contains ANY informative non-generic structural cue
        $informativeKeys = [];
        foreach (array_keys($queryVec) as $k) {
            if (! $this->isGenericOnly($k)) {
                $informativeKeys[] = $k;
            }
        }
        $hasWeakEffectOnly = isset($queryVec['effect_sets_flag'])
            && ! isset($queryVec['effect_appends_list'])
            && ! isset($queryVec['effect_guard_return'])
            && ! isset($queryVec['effect_throws'])
            && ! isset($queryVec['flow_in_loop'])
            && ! isset($queryVec['mod_in_validation_branch'])
            && ! isset($queryVec['mod_in_periodic_action'])
            && ! isset($queryVec['peer_shape:count_call'])
            && ! isset($queryVec['peer_shape:clock_extract']);

        if ($informativeKeys === [] || $hasWeakEffectOnly) {
            return $this->abstainV2(
                status: 'low_confidence',
                reason: '判別に有効な構造特徴（分岐効果・演算・比較相手の型等）が不足しているため、unknown を維持します。',
                baselineRole: $baselineRole,
                v1Result: $v1Result,
                trainingCount: $totalDocs,
                queryVec: $queryVec,
                unresolved: $unresolved,
                canonicalForm: $canonicalForm,
                neighbors: $nearestDisplay,
            );
        }

        // 3. Smoothed Laplace log-odds additive score (combines partial features from MULTIPLE non-identical examples!)
        $distinctRoles = array_keys($roleCounts);
        $alpha = 0.5;
        $nbScores = [];
        $featureContributionsByRole = [];

        foreach ($distinctRoles as $role) {
            $posDocs = $roleCounts[$role];
            $negDocs = max(0, $totalDocs - $posDocs);
            $score = 0.0;
            $contribs = [];

            foreach ($queryVec as $fk => $weight) {
                if ($this->isGenericOnly($fk)) {
                    continue;
                }
                $posHit = $featureRoleCounts[$fk][$role] ?? 0;
                $totalHit = isset($featureRoleCounts[$fk]) ? array_sum($featureRoleCounts[$fk]) : 0;
                $negHit = max(0, $totalHit - $posHit);
                if ($totalHit === 0) {
                    continue;
                }
                $pPos = ($posHit + $alpha) / ($posDocs + 2.0 * $alpha);
                $pNeg = $negDocs > 0 ? ($negHit + $alpha) / ($negDocs + 2.0 * $alpha) : 0.5;
                $llr = $weight * log($pPos / $pNeg);
                $score += $llr;
                if ($llr > 0.05) {
                    $contribs[] = [
                        'key' => $fk,
                        'label' => $this->featureExtractor->describeFeature($fk),
                        'score' => round($llr, 3),
                        'support_count' => $posHit,
                    ];
                }
            }

            // Bernoulli NB absence term (damped 0.5x): if a role has a consistent signature feature
            // present in all its examples and absent in all others, its absence in the query reduces that role's log-odds.
            foreach ($featureRoleCounts as $fk => $countsByRole) {
                if (isset($queryVec[$fk]) || $this->isGenericOnly($fk)) {
                    continue;
                }
                $posHit = $countsByRole[$role] ?? 0;
                $totalHit = array_sum($countsByRole);
                $negHit = max(0, $totalHit - $posHit);
                if ($posDocs >= 2 && $posHit === $posDocs && $negHit === 0 && $negDocs > 0) {
                    $pPos = ($posHit + $alpha) / ($posDocs + 2.0 * $alpha);
                    $pNeg = ($negHit + $alpha) / ($negDocs + 2.0 * $alpha);
                    $avgWeight = $featureWeightSums[$fk] / max(1, $featureTotalHits[$fk]);
                    $score += 0.5 * $avgWeight * log((1.0 - $pPos) / (1.0 - $pNeg));
                }
            }
            usort($contribs, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
            $nbScores[$role] = $score;
            $featureContributionsByRole[$role] = $contribs;
        }

        // Convert kNN votes into normalized distribution
        $knnWeights = [];
        $knnTotal = 0.0;
        foreach ($topK as $n) {
            if ($n['similarity'] < self::MIN_NEIGHBOR_SIMILARITY) {
                continue;
            }
            $w = $n['similarity'] * $n['similarity'];
            $knnWeights[$n['value_role']] = ($knnWeights[$n['value_role']] ?? 0.0) + $w;
            $knnTotal += $w;
        }

        // Softmax over NB log-odds combined with kNN share
        $maxNb = max($nbScores);
        $expSum = 0.0;
        $nbProbs = [];
        foreach ($distinctRoles as $role) {
            $e = exp(max(-10.0, min(10.0, $nbScores[$role] - $maxNb)));
            $nbProbs[$role] = $e;
            $expSum += $e;
        }
        foreach ($distinctRoles as $role) {
            $nbProbs[$role] = $expSum > 0.0 ? $nbProbs[$role] / $expSum : 0.0;
        }

        $combined = [];
        foreach ($distinctRoles as $role) {
            $knnShare = $knnTotal > 0.0 ? (($knnWeights[$role] ?? 0.0) / $knnTotal) : 0.0;
            $combined[$role] = count($distinctRoles) === 1
                ? $knnShare
                : (0.60 * $nbProbs[$role] + 0.40 * $knnShare);
        }
        arsort($combined, SORT_NUMERIC);

        $ranked = array_keys($combined);
        $top1Role = $ranked[0];
        $top1Score = $combined[$top1Role];
        $top2Score = isset($ranked[1]) ? $combined[$ranked[1]] : 0.0;
        $margin = $top1Score - $top2Score;
        $top1LogOdds = $nbScores[$top1Role];

        $roleScores = [];
        foreach ($combined as $r => $sc) {
            $roleScores[] = [
                'role' => $r,
                'role_label' => self::label($r),
                'share' => round($sc, 3),
                'log_odds' => round($nbScores[$r], 3),
            ];
        }

        // Check unresolved-relation damping: if external method body is unresolved AND no strong supporting feature
        $hasCriticalUnresolved = in_array('peer_method_body_unresolved', $unresolved, true)
            || in_array('helper_caller_effect_unresolved', $unresolved, true);
        $topContribs = array_slice($featureContributionsByRole[$top1Role] ?? [], 0, 5);
        $strongContribCount = count(array_filter(
            $topContribs,
            static fn (array $c): bool => $c['score'] >= 0.45,
        ));

        if ($hasCriticalUnresolved && $strongContribCount === 0 && $bestSim < 0.75) {
            return $this->abstainV2(
                status: 'low_confidence',
                reason: '未解析の関係（外部メソッド本体または呼出元効果不明）があり裏付け特徴も不足しているため、unknown を維持します。',
                baselineRole: $baselineRole,
                v1Result: $v1Result,
                trainingCount: $totalDocs,
                queryVec: $queryVec,
                unresolved: $unresolved,
                canonicalForm: $canonicalForm,
                neighbors: $nearestDisplay,
                roleScores: $roleScores,
            );
        }

        if ($bestRawSim < self::MIN_NEIGHBOR_SIMILARITY
            || ($bestRawSim < 0.45 && $top1LogOdds < self::MIN_V2_COMBINED_LOG_ODDS)
            || ($top1LogOdds < 0.25 && $strongContribCount === 0)) {
            return $this->abstainV2(
                status: 'low_confidence',
                reason: sprintf('近傍類似度（%.2f）および特徴組合せ根拠（%.2f）が基準を下回るため、unknown を維持します。', $bestRawSim, $top1LogOdds),
                baselineRole: $baselineRole,
                v1Result: $v1Result,
                trainingCount: $totalDocs,
                queryVec: $queryVec,
                unresolved: $unresolved,
                canonicalForm: $canonicalForm,
                neighbors: $nearestDisplay,
                roleScores: $roleScores,
            );
        }

        if (count($distinctRoles) > 1 && $margin < self::MIN_V2_MARGIN) {
            return $this->abstainV2(
                status: 'low_confidence',
                reason: sprintf('候補役割間の差（%.2f）が小さく曖昧なため、unknown を維持します。', $margin),
                baselineRole: $baselineRole,
                v1Result: $v1Result,
                trainingCount: $totalDocs,
                queryVec: $queryVec,
                unresolved: $unresolved,
                canonicalForm: $canonicalForm,
                neighbors: $nearestDisplay,
                roleScores: $roleScores,
            );
        }

        $confidence = round(min(0.98, max(0.0, ($top1Score * 0.65) + ($bestSim * 0.35))), 3);
        if ($hasCriticalUnresolved) {
            $confidence = round($confidence * 0.85, 3);
        }
        // 単一役割では他の役割と比較できず、票の集中は高信頼の根拠にならない。
        $singleRole = count($distinctRoles) === 1;
        if ($singleRole) {
            $confidence = min($confidence, 0.69);
        }
        $confidenceStatus = $confidence >= 0.70 ? 'high' : 'medium';

        $matchedFeatures = array_map(
            static fn (array $c): string => $c['label'],
            $topContribs,
        );

        return [
            'method' => self::METHOD,
            'predicted_role' => $top1Role,
            'role_label' => self::label($top1Role),
            'confidence' => $confidence,
            'confidence_status' => $confidenceStatus,
            'top_similarity' => round($bestSim, 3),
            'combined_log_odds' => round($top1LogOdds, 3),
            'margin' => round($margin, 3),
            'baseline_role' => $baselineRole,
            'baseline_label' => self::label($baselineRole),
            'v1_knn_role' => $v1Result['predicted_role'],
            'v1_knn_label' => $v1Result['role_label'],
            'v1_confidence_status' => $v1Result['confidence_status'],
            'changed_from_baseline' => $top1Role !== $baselineRole,
            'changed_from_v1' => $top1Role !== $v1Result['predicted_role'],
            'training_count' => $totalDocs,
            'reason' => ($singleRole ? '教師事例が単一役割のため信頼度を抑えています。' : '').sprintf(
                'AST構造特徴の組合せ（事例 %d 件・寄与特徴 %d 個・最高類似度 %.2f）から「%s」と推定しました。補助情報のみのため自動認定しません。',
                $totalDocs,
                count($topContribs),
                $bestSim,
                self::label($top1Role),
            ),
            'canonical_form' => $canonicalForm,
            'unresolved_relations' => $this->formatUnresolved($unresolved),
            'matched_features' => $matchedFeatures,
            'feature_contributions' => $topContribs,
            'role_scores' => $roleScores,
            'nearest_examples' => $nearestDisplay,
            'feature_count' => count($queryVec),
            'auto_confirmed' => false,
            'confirmed_kari' => false,
            'requires_human_confirmation' => true,
        ];
    }

    /**
     * 比較用の旧モデル（weighted_knn_cosine_v1）。
     *
     * @param  array<string, mixed>  $candidate
     * @param  array{enclosing_node?: ?string, called_by?: list<string>, calls?: list<string>}  $usageRelations
     * @param  iterable<ReviewPrecedent>  $precedents
     * @return array<string, mixed>
     */
    public function predictV1(array $candidate, array $usageRelations, iterable $precedents): array
    {
        $baselineRole = $this->ruleExtractor->extract($candidate)['value_role'];
        // v1 intentionally uses surface feature extraction without AST structural_features_json override
        $v1Candidate = $candidate;
        unset($v1Candidate['structural_features_json']);
        $queryVec = $this->featureExtractor->extract($v1Candidate, $usageRelations);

        $neighbors = [];
        $trainingCount = 0;
        $trainingRoles = [];

        foreach ($precedents as $p) {
            $role = (string) ($p->getAttribute('value_role') ?? 'unknown');
            if ($role === '' || $role === 'unknown') {
                continue;
            }
            $trainingCount++;
            $trainingRoles[$role] = true;
            $pVec = $this->featureExtractor->fromPrecedent($p);
            $sim = $this->cosineSimilarity($queryVec, $pVec);
            if ($sim < self::MIN_NEIGHBOR_SIMILARITY) {
                continue;
            }
            $neighbors[] = [
                'id' => (int) ($p->id ?? 0),
                'value_role' => $role,
                'similarity' => round($sim, 4),
            ];
        }

        if ($trainingCount === 0) {
            return [
                'method' => self::LEGACY_METHOD,
                'predicted_role' => 'unknown',
                'role_label' => self::label('unknown'),
                'confidence_status' => 'no_training_data',
                'baseline_role' => $baselineRole,
            ];
        }

        if ($neighbors === []) {
            return [
                'method' => self::LEGACY_METHOD,
                'predicted_role' => 'unknown',
                'role_label' => self::label('unknown'),
                'confidence_status' => 'low_confidence',
                'baseline_role' => $baselineRole,
            ];
        }

        usort($neighbors, static fn (array $a, array $b): int => $b['similarity'] <=> $a['similarity']);
        $topK = array_slice($neighbors, 0, self::TOP_K);
        $bestSim = $topK[0]['similarity'];

        $votes = [];
        $total = 0.0;
        foreach ($topK as $n) {
            $w = $n['similarity'] * $n['similarity'];
            $votes[$n['value_role']] = ($votes[$n['value_role']] ?? 0.0) + $w;
            $total += $w;
        }
        arsort($votes, SORT_NUMERIC);
        $roles = array_keys($votes);
        $top1 = $roles[0];
        $top1Share = $total > 0.0 ? $votes[$top1] / $total : 0.0;
        $top2Share = isset($roles[1]) && $total > 0.0 ? $votes[$roles[1]] / $total : 0.0;
        $margin = $top1Share - $top2Share;

        if ($bestSim < self::MIN_TOP_SIMILARITY || $margin < self::MIN_MARGIN) {
            return [
                'method' => self::LEGACY_METHOD,
                'predicted_role' => 'unknown',
                'role_label' => self::label('unknown'),
                'confidence_status' => 'low_confidence',
                'baseline_role' => $baselineRole,
            ];
        }

        return [
            'method' => self::LEGACY_METHOD,
            'predicted_role' => $top1,
            'role_label' => self::label($top1),
            'confidence_status' => count($trainingRoles) > 1 && round(min(0.99, $bestSim * (0.5 + 0.5 * $top1Share)), 3) >= 0.72 ? 'high' : 'medium',
            'baseline_role' => $baselineRole,
        ];
    }

    public static function label(string $role): string
    {
        return self::ROLE_LABELS[$role] ?? $role;
    }

    /**
     * @param  list<string>  $codes
     * @return list<array{code: string, label: string}>
     */
    private function formatUnresolved(array $codes): array
    {
        return array_map(
            static fn (string $c): array => [
                'code' => $c,
                'label' => self::UNRESOLVED_LABELS[$c] ?? $c,
            ],
            $codes,
        );
    }

    private function isGenericOnly(string $key): bool
    {
        foreach (self::GENERIC_ONLY_PREFIXES as $prefix) {
            if ($key === $prefix || (str_ends_with($prefix, ':') && str_starts_with($key, $prefix))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, float>  $a
     * @param  array<string, float>  $b
     */
    private function cosineSimilarity(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        foreach ($a as $k => $va) {
            $normA += $va * $va;
            if (isset($b[$k])) {
                $dot += $va * $b[$k];
            }
        }
        foreach ($b as $vb) {
            $normB += $vb * $vb;
        }
        $denom = sqrt($normA) * sqrt($normB);

        return $denom > 0.0 ? $dot / $denom : 0.0;
    }

    /**
     * @param  array<string, mixed>  $v1Result
     * @param  array<string, float>  $queryVec
     * @param  list<string>  $unresolved
     * @param  list<array<string, mixed>>  $neighbors
     * @param  list<array<string, mixed>>  $roleScores
     * @return array<string, mixed>
     */
    private function abstainV2(
        string $status,
        string $reason,
        string $baselineRole,
        array $v1Result,
        int $trainingCount,
        array $queryVec,
        array $unresolved,
        ?string $canonicalForm,
        array $neighbors,
        array $roleScores = [],
    ): array {
        return [
            'method' => self::METHOD,
            'predicted_role' => 'unknown',
            'role_label' => self::label('unknown'),
            'confidence' => 0.0,
            'confidence_status' => $status,
            'top_similarity' => $neighbors !== [] ? $neighbors[0]['similarity'] : 0.0,
            'combined_log_odds' => 0.0,
            'margin' => 0.0,
            'baseline_role' => $baselineRole,
            'baseline_label' => self::label($baselineRole),
            'v1_knn_role' => $v1Result['predicted_role'],
            'v1_knn_label' => $v1Result['role_label'],
            'v1_confidence_status' => $v1Result['confidence_status'],
            'changed_from_baseline' => $baselineRole !== 'unknown',
            'changed_from_v1' => $v1Result['predicted_role'] !== 'unknown',
            'training_count' => $trainingCount,
            'reason' => $reason,
            'canonical_form' => $canonicalForm,
            'unresolved_relations' => $this->formatUnresolved($unresolved),
            'matched_features' => [],
            'feature_contributions' => [],
            'role_scores' => $roleScores,
            'nearest_examples' => $neighbors,
            'feature_count' => count($queryVec),
            'auto_confirmed' => false,
            'confirmed_kari' => false,
            'requires_human_confirmation' => true,
        ];
    }
}
