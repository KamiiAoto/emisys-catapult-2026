<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\MosaicCode\Candidate\CalculationCandidateExtractor;
use App\MosaicCode\Candidate\UnifiedComparisonExtractor;
use App\MosaicCode\Precedents\PrecedentStructureExtractor;
use App\MosaicCode\Precedents\StructuralContextAnalyzer;
use Illuminate\Console\Command;

/**
 * 学習用 PHP データセット（train/ のみ）を実際の AST 抽出経路に通し、
 * 再利用可能な事前学習済み初期モデル JSON（pretrained_model.json）を生成する。
 *
 * - eval/ のファイル・業務・ラベルは一切読み込まない（リーク防止）。
 * - unknown ラベルは既知役割の教師データへ強制変換せず件数のみ記録する。
 */
final class BuildPretrainedRoleDataset extends Command
{
    protected $signature = 'role:pretrain
        {--manifest=dataset/role_pretrain/manifest.json : Path relative to base_path}
        {--output=dataset/role_pretrain/pretrained_model.json : Output JSON path relative to base_path}';

    protected $description = 'Build pretrained initial structural role model artifact from synthetic train/ PHP only.';

    public function handle(
        UnifiedComparisonExtractor $compExtractor,
        CalculationCandidateExtractor $calcExtractor,
        StructuralContextAnalyzer $contextAnalyzer,
        PrecedentStructureExtractor $sigExtractor,
    ): int {
        $manifestPath = base_path((string) $this->option('manifest'));
        $outputPath = base_path((string) $this->option('output'));

        if (! is_file($manifestPath)) {
            $this->error("Manifest not found: {$manifestPath}");

            return self::FAILURE;
        }

        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $trainEntries = is_array($manifest['train'] ?? null) ? $manifest['train'] : [];
        $evalDomains = is_array($manifest['eval_domains'] ?? null) ? $manifest['eval_domains'] : [];
        $trainRoot = dirname($manifestPath).'/train';

        // Group manifest train labels by file
        $labelsByFile = [];
        foreach ($trainEntries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $domain = (string) ($entry['domain'] ?? '');
            if (in_array($domain, $evalDomains, true)) {
                $this->error("Leakage guard triggered: eval domain '{$domain}' found in train manifest.");

                return self::FAILURE;
            }
            $labelsByFile[(string) $entry['file']][] = $entry;
        }

        $examples = [];
        $roleCounts = [];
        $unknownSkipped = 0;

        ksort($labelsByFile, SORT_STRING);
        foreach ($labelsByFile as $relPath => $entries) {
            $absPath = $trainRoot.'/'.ltrim($relPath, '/');
            if (! is_file($absPath)) {
                $this->error("Train PHP file missing: {$absPath}");

                return self::FAILURE;
            }
            $source = (string) file_get_contents($absPath);
            $cands = array_merge(
                $compExtractor->extractFromSource($relPath, $source),
                $calcExtractor->extractFromSource($relPath, $source),
            );
            $contexts = $contextAnalyzer->analyzeSource($source, $cands);

            foreach ($entries as $entry) {
                $matchedIdx = null;
                foreach ($cands as $idx => $cand) {
                    if ($cand->matchKind === $entry['match_kind']
                        && $cand->operator === $entry['operator']
                        && $cand->originSymbol === $entry['token']
                        && $cand->startLine === (int) $entry['line']) {
                        $matchedIdx = $idx;
                        break;
                    }
                }
                if ($matchedIdx === null) {
                    $this->error("Train candidate not extracted: {$relPath}:{$entry['line']} {$entry['match_kind']} {$entry['operator']} {$entry['token']}");

                    return self::FAILURE;
                }

                $role = (string) $entry['role'];
                if ($role === 'unknown') {
                    $unknownSkipped++;

                    continue;
                }

                $cand = $cands[$matchedIdx];
                $ctx = $contexts[$matchedIdx];
                $payload = $cand->toArray();
                $sig = $sigExtractor->extract($payload);
                $sig['value_role'] = $role;

                $examples[] = [
                    'key' => sprintf('pretrain:%s:%d:%s:%s', $relPath, $cand->startLine, $cand->matchKind, $cand->operator),
                    'title' => sprintf('[人工教師:%s] %s L%d (%s)', (string) $entry['domain'], (string) $entry['template'], $cand->startLine, $role),
                    'domain' => (string) $entry['domain'],
                    'template' => (string) $entry['template'],
                    'is_synthetic' => true,
                    'role_source' => 'synthetic_pretrain',
                    'origin_kind' => $sig['origin_kind'],
                    'match_kind' => $sig['match_kind'],
                    'operator_family' => $sig['operator_family'],
                    'value_kind' => $sig['value_kind'],
                    'usage_shape' => $sig['usage_shape'],
                    'value_role' => $role,
                    'structural_features_json' => $ctx['features'],
                    'evidence_pattern' => 'insufficient_evidence',
                    'version_relation' => 'version_unspecified',
                    'effective_evidence_types' => ['人工教師パターン（実案件根拠なし）'],
                    'conditions_to_verify' => ['今回の対象版・対象業務の仕様書で実際の役割を確認してください'],
                    'question_pattern' => '正式な値・単位・適用条件をご教示ください。',
                ];
                $roleCounts[$role] = ($roleCounts[$role] ?? 0) + 1;
            }
        }

        ksort($roleCounts, SORT_STRING);
        $artifact = [
            'artifact_version' => 'pretrained_role_model_v1',
            'source_origin' => 'synthetic_pretrain',
            'dataset_version' => (string) ($manifest['dataset_version'] ?? 'unknown'),
            'train_domains' => array_values($manifest['train_domains'] ?? []),
            'eval_domains_excluded' => array_values($evalDomains),
            'total_train_labeled' => count($examples),
            'unknown_examples_excluded_from_positive_training' => $unknownSkipped,
            'role_counts' => $roleCounts,
            'examples' => $examples,
        ];

        file_put_contents(
            $outputPath,
            json_encode($artifact, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        );

        $this->info(sprintf(
            'Built %s: %d labeled examples (%d unknown kept unlabeled).',
            $outputPath,
            count($examples),
            $unknownSkipped,
        ));

        return self::SUCCESS;
    }
}
