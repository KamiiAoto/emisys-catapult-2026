<?php

declare(strict_types=1);

namespace App\MosaicCode\Evidence;

/**
 * Matches a candidate's value origin, use site, and target version/scope against
 * evidence documents indexed from the SAME imported repository snapshot.
 *
 * Safeguards:
 * - Never matches bare numbers/values alone (prevents unrelated numeric collisions).
 * - Never conflates G7 code-position verification with config origin verification
 *   or documentation evidence.
 * - Flags version mismatches (e.g. v1 doc vs v2 repo) and scope mismatches explicitly
 *   so old/other-scope records are NEVER silently treated as current basis.
 * - Never auto-confirms a candidate as KARI (`confirmed_kari` remains false).
 */
final class CandidateEvidenceMatcher
{
    /**
     * @param  array<string, mixed>  $candidate
     * @param  list<array{
     *     path: string,
     *     doc_kind: string,
     *     title: string,
     *     content: string,
     *     content_sha256: string,
     *     declared_version: ?string,
     *     declared_scope: ?string,
     *     metadata_json: array<string, mixed>|null,
     * }>  $documents
     * @return array{
     *     assessment_status: 'formal_agreed'|'undecided'|'technical_non_spec'|'conflicting_evidence'|'insufficient_evidence',
     *     status_label: string,
     *     target_version_used: ?string,
     *     target_scope_used: ?string,
     *     usable_evidences: list<array<string, mixed>>,
     *     excluded_evidences: list<array<string, mixed>>,
     *     config_origin_check: array<string, mixed>,
     *     missing_information: list<string>,
     * }
     */
    public function match(
        array $candidate,
        array $documents,
        ?string $targetVersion = null,
        ?string $targetScope = null,
    ): array {
        $matchKind = (string) ($candidate['match_kind'] ?? 'direct');
        $file = (string) ($candidate['file'] ?? '');
        $originInfo = is_array($candidate['origin_info'] ?? null) ? $candidate['origin_info'] : [];
        $originSymbol = (string) ($originInfo['symbol'] ?? '');
        $originFile = is_array($originInfo['location'] ?? null) ? (string) ($originInfo['location']['file'] ?? '') : '';
        $originStatus = (string) ($originInfo['status'] ?? 'unresolved');
        $originValue = isset($originInfo['value']) ? (string) $originInfo['value'] : null;
        $constantName = isset($candidate['constant_name']) && is_string($candidate['constant_name']) ? $candidate['constant_name'] : null;
        $enclosingScope = isset($candidate['enclosing_scope']) && is_string($candidate['enclosing_scope']) ? $candidate['enclosing_scope'] : null;

        $classShort = $this->shortClassName($enclosingScope, $file);
        $leafSymbol = $matchKind === 'literal_direct' || is_numeric($originSymbol) ? '' : $this->extractLeafSymbol($originSymbol, $constantName);
        $qualifiedRef = ($classShort !== '' && $leafSymbol !== '') ? "{$classShort}::{$leafSymbol}" : '';

        // Separate config origin check (NEVER conflated with G7 code-position verification!)
        $isConfig = $matchKind === 'config_hop';
        $configOriginCheck = [
            'applicable' => $isConfig,
            'status' => $isConfig
                ? ($originStatus === 'resolved_in_config' ? 'verified_in_config' : 'unresolved')
                : 'not_applicable',
            'file' => $isConfig && $originFile !== '' ? $originFile : null,
            'line' => $isConfig && is_array($originInfo['location'] ?? null) ? ($originInfo['location']['start_line'] ?? null) : null,
            'key' => $isConfig ? $originSymbol : null,
            'value' => $isConfig ? $originValue : null,
            'sha256' => $isConfig ? ($originInfo['content_sha256'] ?? null) : null,
            'note' => $isConfig
                ? ($originStatus === 'resolved_in_config'
                    ? '設定ファイル内のキーと値を別途照合済み（G7 の PHP コード位置検証とは独立）。'
                    : '設定ファイル内の由来を一意に解決できていない（未解決）。')
                : '設定経由の候補ではないため対象外。',
        ];

        $subject = $isConfig ? $originSymbol : $qualifiedRef;
        $name = preg_quote($subject, '~');
        if (! $isConfig && $subject !== '' && preg_match('~^(?:class|method):([^:]+)~', (string) $enclosingScope, $class)) {
            $fqcn = ltrim($class[1], '\\');
            if (str_contains($fqcn, '\\')) {
                $name = '(?:'.$name.'|\\\\?'.preg_quote($fqcn.'::'.$leafSymbol, '~').')';
            }
        }
        $subjectPattern = '~(?<![A-Za-z0-9_:.\\\\])'.$name.'(?![A-Za-z0-9_.\\\\]|::)~';
        $agreementValues = [];
        $usable = [];
        $excluded = [];
        $hasVersionMismatch = false;
        $hasScopeMismatch = false;

        foreach ($documents as $doc) {
            if (! $isConfig && ($leafSymbol === '' || ! str_contains($doc['content'], $leafSymbol))) {
                continue;
            }
            $matchReasons = [];
            $hitLineNos = [];
            $lines = preg_split("/\r\n|\n|\r/", $doc['content']) ?: [];

            // Match strictly on symbols/classes/config path — NEVER on bare numeric values!
            $strong = [];
            $strongLineNos = [];
            $weak = [];
            foreach ($lines as $index => $line) {
                foreach (preg_split('/[。！\n;；]|(?<=？)/u', $line) ?: [] as $sentence) {
                    if ($subject !== '' && preg_match($subjectPattern, $sentence)) {
                        $strong[] = $sentence;
                        $hitLineNos[] = $index + 1;
                        $strongLineNos[] = $index + 1;
                    } elseif (strlen($leafSymbol) >= 3 && preg_match('/(?<![A-Za-z0-9_:.])'.preg_quote($leafSymbol, '/').'(?![A-Za-z0-9_])/', $sentence)) {
                        $weak[] = $sentence;
                        $hitLineNos[] = $index + 1;
                    }
                }
            }
            if ($strong !== []) {
                $matchReasons[] = $isConfig ? 'origin_symbol_match' : 'qualified_symbol_match';
            } elseif ($weak !== []) {
                $matchReasons[] = 'origin_symbol_match';
            }
            if ($isConfig && $originFile !== '' && str_contains($doc['content'], $originFile)) {
                $matchReasons[] = 'config_path_match';
                $this->collectMatchingLines($lines, $originFile, $hitLineNos);
            }
            if ($classShort !== '' && strlen($classShort) >= 3 && $this->containsIdentifier($doc['content'], $classShort)) {
                $matchReasons[] = 'use_class_match';
                $this->collectMatchingLines($lines, $classShort, $hitLineNos);
            }

            $hasStrongMatch = in_array('qualified_symbol_match', $matchReasons, true)
                || in_array('origin_symbol_match', $matchReasons, true)
                || (in_array('config_path_match', $matchReasons, true) && in_array('use_class_match', $matchReasons, true));

            if (! $hasStrongMatch) {
                continue;
            }

            $versionMatch = $this->compareVersion($targetVersion, $doc['declared_version']);
            $scopeMatch = $this->compareScope($targetScope, $doc['declared_scope']);
            if ($versionMatch === 'mismatch') {
                $hasVersionMismatch = true;
            }
            if ($scopeMatch === 'mismatch') {
                $hasScopeMismatch = true;
            }

            sort($hitLineNos);
            $hitLineNos = array_values(array_unique($hitLineNos));
            $firstHit = $hitLineNos[0] ?? 1;
            $lastHit = $hitLineNos !== [] ? min(count($lines), end($hitLineNos)) : min(count($lines), 1);
            $startLine = max(1, $firstHit);
            $endLine = max($startLine, min(count($lines), $lastHit + 2));
            if ($endLine - $startLine > 10) {
                $endLine = $startLine + 10;
            }
            $quote = implode("\n", array_slice($lines, $startLine - 1, $endLine - $startLine + 1));
            $stance = $this->classifyDocStance(implode("\n", array_merge($strong, $weak)));
            $agreement = null;
            if ($stance === 'agreed') {
                if ($originStatus !== 'unresolved' && $originValue !== null) {
                    $agreement = $this->explicitAgreementValue($strong, $name, $originValue);
                }
                if ($agreement === null || $agreement !== $originValue) {
                    $stance = 'unclear';
                }
            }

            if ($strong !== [] && in_array($stance, ['agreed', 'unclear'], true)
                && $this->hasBlockingDocumentState($doc['content'], array_values(array_unique($strongLineNos)))) {
                $stance = 'undecided';
            }

            $exclusionReason = null;
            if ($versionMatch === 'mismatch') {
                $exclusionReason = "version_mismatch (doc={$doc['declared_version']}, target={$targetVersion})";
            } elseif ($doc['declared_scope'] === null && RepoEvidenceIndexer::hasScopeDeclaration($doc['metadata_json'] ?? null)) {
                $exclusionReason = 'scope_invalid_or_conflicting';
            } elseif ($scopeMatch === 'mismatch') {
                $exclusionReason = "scope_mismatch (doc={$doc['declared_scope']}, target={$targetScope})";
            } elseif ($versionMatch === 'unspecified' && $targetVersion !== null) {
                $exclusionReason = 'version_unspecified';
            }

            $record = [
                'path' => $doc['path'],
                'doc_kind' => $doc['doc_kind'],
                'title' => $doc['title'],
                'line_start' => $startLine,
                'line_end' => $endLine,
                'quote' => $quote,
                'content_sha256' => $doc['content_sha256'],
                'declared_version' => $doc['declared_version'],
                'declared_scope' => $doc['declared_scope'],
                'version_match' => $versionMatch,
                'scope_match' => $scopeMatch,
                'match_reasons' => $matchReasons,
                'doc_stance' => $stance,
                'stance_is_heuristic' => true,
                'usable_for_current_target' => $exclusionReason === null,
                'exclusion_reason' => $exclusionReason,
            ];

            if ($exclusionReason === null) {
                $usable[] = $record;
                // A different value alone cannot confirm the candidate. Compare only exact current contexts.
                if ($agreement !== null && $stance !== 'undecided' && $versionMatch === 'match'
                    && $scopeMatch === 'match' && strcasecmp((string) $targetScope, (string) $doc['declared_scope']) === 0) {
                    $agreementValues[$agreement] = true;
                }
            } else {
                $excluded[] = $record;
            }
        }

        $assessmentStatus = 'insufficient_evidence';
        $stances = array_column($usable, 'doc_stance');
        if ($usable !== []) {
            $hasAgreed = false;
            foreach ($usable as $record) {
                if ($record['doc_stance'] === 'agreed' && $record['version_match'] === 'match'
                    && $record['scope_match'] === 'match' && strcasecmp((string) $targetScope, (string) $record['declared_scope']) === 0) {
                    $hasAgreed = true;
                }
            }
            $hasUndecided = in_array('undecided', $stances, true);
            $hasConflict = count($agreementValues) > 1 || in_array('conflicting', $stances, true);
            if ($hasConflict || ($hasAgreed && $hasUndecided)) {
                $assessmentStatus = 'conflicting_evidence';
            } elseif ($hasUndecided) {
                $assessmentStatus = 'undecided';
            } elseif (in_array('technical_non_spec', $stances, true)) {
                $assessmentStatus = 'technical_non_spec';
            } elseif ($hasAgreed) {
                $assessmentStatus = 'formal_agreed';
            }
        }

        $statusLabel = match ($assessmentStatus) {
            'conflicting_evidence' => '相反する根拠あり（確認必須）',
            'formal_agreed' => '正式合意済み（根拠あり・要確認）',
            'undecided' => '未決（根拠あり・確認候補）',
            'technical_non_spec' => '技術パラメータ（根拠あり・要確認）',
            default => '根拠不足（保留）',
        };

        $missing = [];
        if ($usable === []) {
            $missing[] = 'no_same_version_basis_doc';
        }
        if ($hasVersionMismatch) {
            $missing[] = 'old_or_other_version_doc_only_found';
        }
        if ($hasScopeMismatch) {
            $missing[] = 'other_scope_doc_found_excluded';
        }
        if ($isConfig && $originStatus !== 'resolved_in_config') {
            $missing[] = 'config_origin_unresolved';
        }
        if ($matchKind === 'local_var_hop') {
            $missing[] = 'var_correspondence_not_proven_by_g7';
        }
        if ($matchKind === 'literal_direct') {
            $missing[] = 'literal_intent_not_proven_by_ast';
        }
        if ($assessmentStatus === 'insufficient_evidence') {
            $missing[] = 'formal_spec_vs_tentative_unconfirmed';
        }
        if ($assessmentStatus === 'formal_agreed' || $assessmentStatus === 'technical_non_spec') {
            $missing[] = 'human_confirmation_before_closing';
        } else {
            $missing[] = 'decision_maker_confirmation_required';
        }

        return [
            'assessment_status' => $assessmentStatus,
            'status_label' => $statusLabel,
            'target_version_used' => $targetVersion,
            'target_scope_used' => $targetScope,
            'usable_evidences' => $usable,
            'excluded_evidences' => $excluded,
            'config_origin_check' => $configOriginCheck,
            'missing_information' => array_values(array_unique($missing)),
        ];
    }

    private function shortClassName(?string $enclosingScope, string $file): string
    {
        if ($enclosingScope !== null && str_starts_with($enclosingScope, 'method:')) {
            $rest = substr($enclosingScope, strlen('method:'));
            $fqcn = explode('::', $rest)[0];
            $parts = explode('\\', $fqcn);

            return (string) end($parts);
        }
        if ($enclosingScope !== null && str_starts_with($enclosingScope, 'class:')) {
            $fqcn = substr($enclosingScope, strlen('class:'));
            $parts = explode('\\', $fqcn);

            return (string) end($parts);
        }

        return pathinfo($file, PATHINFO_FILENAME);
    }

    private function extractLeafSymbol(string $originSymbol, ?string $constantName): string
    {
        if ($constantName !== null && $constantName !== '') {
            return $constantName;
        }
        if (str_starts_with($originSymbol, 'self::')) {
            return substr($originSymbol, strlen('self::'));
        }
        if (preg_match("/\['([^']+)'\]/", $originSymbol, $m) === 1) {
            return $m[1];
        }
        if (str_contains($originSymbol, '.')) {
            $parts = explode('.', $originSymbol);

            return (string) end($parts);
        }

        if (str_starts_with($originSymbol, '$') && strlen($originSymbol) >= 4) {
            return substr($originSymbol, 1);
        }

        return '';
    }

    private function containsIdentifier(string $content, string $identifier): bool
    {
        return preg_match('/(?<![A-Za-z0-9_])'.preg_quote($identifier, '/').'(?![A-Za-z0-9_])/i', $content) === 1;
    }

    /**
     * @param  list<string>  $lines
     * @param  list<int>  $hitLineNos
     */
    private function collectMatchingLines(array $lines, string $needle, array &$hitLineNos): void
    {
        foreach ($lines as $idx => $line) {
            if (stripos($line, $needle) !== false) {
                $hitLineNos[] = $idx + 1;
            }
        }
    }

    private function compareVersion(?string $targetVersion, ?string $docVersion): string
    {
        if ($docVersion === null || $docVersion === '' || $targetVersion === null || $targetVersion === '') {
            return 'unspecified';
        }

        $normalize = static fn (string $version): string => preg_replace('/\Av(?=\d+(?:\.\d+)*\z)/i', '', trim($version));

        return $normalize($targetVersion) === $normalize($docVersion) ? 'match' : 'mismatch';
    }

    private function compareScope(?string $targetScope, ?string $docScope): string
    {
        if ($docScope === null || $docScope === '' || $targetScope === null || $targetScope === '') {
            return 'unspecified';
        }
        if ($docScope === '共通基盤' || strtolower($docScope) === 'common' || strtolower($docScope) === 'shared') {
            return 'match';
        }

        return strtolower(trim($targetScope)) === strtolower(trim($docScope)) ? 'match' : 'mismatch';
    }

    /** @param list<string> $sentences */
    private function explicitAgreementValue(array $sentences, string $name, string $value): ?string
    {
        // 対象・値・合意を一つの文で解釈できる場合だけ採用する。
        if ($value === '' || trim($value) !== $value || preg_match('/[\p{C}「」"\x27`]/u', $value)) {
            return null;
        }
        $number = preg_match('/\A[+-]?\d+(?:\.\d+)?\z/', $value) === 1;
        $literal = $number ? '[+-]?\d+(?:\.\d+)?' : preg_quote($value, '~');
        $quoted = '(?:"'.$literal.'"|\x27'.$literal.'\x27|`'.$literal.'`|「'.$literal.'」)';
        $token = $number || preg_match('/\A[A-Za-z_][A-Za-z0-9_-]*\z/', $value)
            ? '(?:'.$quoted.'|'.$literal.')' : $quoted;
        $pattern = '~\A\s*(?:[-*]\s+)?(?:`'.$name.'`|'.$name.')\s*'
            .'(?:は|を|=|:|：)\s*(?:仮置きではなく、\s*)?(?:正式仕様として\s*)?'
            .'(?<value>'.$token.')\s*'.($number ? '(?:名|人|件|日|時間|時|分|秒|円)?\s*' : '')
            .'(?:で|に|として|と)?\s*(?:正式合意済み|確定済み|正式に確定|承認が完了)(?:している|です)?\s*\z~u';

        $found = null;
        foreach ($sentences as $sentence) {
            if ($this->classifyDocStance($sentence) !== 'agreed') {
                continue;
            }
            if (preg_match($pattern, $sentence, $matches) !== 1) {
                return null;
            }
            $literalValue = $matches['value'];
            if (in_array(mb_substr($literalValue, 0, 1), ['"', "'", '`', '「'], true)) {
                $literalValue = mb_substr($literalValue, 1, -1);
            }
            if ($found !== null && $found !== $literalValue) {
                return null;
            }
            $found = $literalValue;
        }

        return $found;
    }

    /**
     * @param  list<int>  $targetLineNos
     */
    private function hasBlockingDocumentState(string $content, array $targetLineNos = []): bool
    {
        // 対象文の広い否定語判定は、文書全体には適用しない。
        $reference = '(?:この|本)(?:文書|仕様書|合意|決定)\h*(?:は|を|が)';
        $label = '(?:(?:\*\*|__)(?:状態|ステータス)(?:\*\*|__)\h*[:：]|(?:状態|ステータス)\h*[:：](?:\*\*|__)?)\h*';
        $state = '(?:承認待ち|未承認|撤回(?:した|された|しました|されました|済み)?|未決(?:に戻(?:した|された|しました|されました|った|りました)|復帰)?)';
        $blockingPattern = '~\A\h*(?:[-*]\h+)?(?:'.$label.'(?:'.$reference.')?|'.$reference.')\h*'.$state.'(?:です)?\h*\z~u';

        $lines = preg_split("/\r\n|\n|\r/", $content) ?: [];
        $activeFence = null;
        $hasHeadings = false;
        /** @var array<int, array{id: int, title: string}> $headingStack */
        $headingStack = [];
        /** @var array<int, list<int>> $linePaths */
        $linePaths = [];
        /** @var array<int, string> $headingTitles */
        $headingTitles = [];
        /** @var list<array{line: int, path: list<int>}> $blockingLines */
        $blockingLines = [];

        foreach ($lines as $index => $line) {
            $lineNo = $index + 1;

            if ($activeFence !== null) {
                $linePaths[$lineNo] = array_column($headingStack, 'id');
                if (preg_match('/^ {0,3}'.preg_quote($activeFence[0], '/').'{'.$activeFence[1].',}\h*$/', $line) === 1) {
                    $activeFence = null;
                }

                continue;
            }

            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $fence) === 1) {
                $linePaths[$lineNo] = array_column($headingStack, 'id');
                $activeFence = [$fence[1][0], strlen($fence[1])];

                continue;
            }

            if (preg_match('/^ {0,3}(#{1,6})\h+(.*?)(?:\h+#+)?\h*$/u', $line, $heading) === 1) {
                $hasHeadings = true;
                $level = strlen($heading[1]);
                foreach (array_keys($headingStack) as $stackLevel) {
                    if ($stackLevel >= $level) {
                        unset($headingStack[$stackLevel]);
                    }
                }
                $headingStack[$level] = ['id' => $lineNo, 'title' => trim($heading[2])];
                ksort($headingStack);
                $headingTitles[$lineNo] = trim($heading[2]);
                $linePaths[$lineNo] = array_column($headingStack, 'id');

                continue;
            }

            $path = array_column($headingStack, 'id');
            $linePaths[$lineNo] = $path;

            if (preg_match('/^\h*>/', $line) === 1) {
                continue;
            }

            foreach (preg_split('/[。！;；]/u', $line) ?: [] as $sentence) {
                if (preg_match($blockingPattern, $sentence) === 1) {
                    $blockingLines[] = ['line' => $lineNo, 'path' => $path];
                    break;
                }
            }
        }

        if ($blockingLines === []) {
            return false;
        }

        if (! $hasHeadings || $targetLineNos === []) {
            return true;
        }

        foreach ($blockingLines as $blocking) {
            $statePath = $blocking['path'];
            foreach ($targetLineNos as $targetLineNo) {
                $hitPath = $linePaths[$targetLineNo] ?? [];
                if ($this->isBlockingSectionInScope($statePath, $hitPath, $headingTitles)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $statePath
     * @param  list<int>  $hitPath
     * @param  array<int, string>  $headingTitles
     */
    private function isBlockingSectionInScope(array $statePath, array $hitPath, array $headingTitles): bool
    {
        if ($statePath === $hitPath) {
            return true;
        }

        $stateLen = count($statePath);
        $hitLen = count($hitPath);

        // 文書冒頭（見出し前）や上位節の状態宣言は配下の節へ適用する。
        if ($stateLen < $hitLen && array_slice($hitPath, 0, $stateLen) === $statePath) {
            return true;
        }

        // 配下の子節は曖昧なため保留する。ただし過去・引用・別件などを明示する子節は除く。
        if ($hitLen < $stateLen && array_slice($statePath, 0, $hitLen) === $hitPath) {
            for ($i = $hitLen; $i < $stateLen; $i++) {
                $title = $headingTitles[$statePath[$i]] ?? '';
                if ($this->isExplicitlyExcludedSection($title)) {
                    return false;
                }
            }

            return true;
        }

        $commonLen = 0;
        $commonLimit = min($stateLen, $hitLen);
        while ($commonLen < $commonLimit && $statePath[$commonLen] === $hitPath[$commonLen]) {
            $commonLen++;
        }

        // 同じ親節（文書ルートを含む）の兄弟節は同一案件内の状態範囲として扱う。
        $rootSiblings = $commonLen === 0 && $stateLen === 1 && $hitLen === 1;
        if (($commonLen > 0 || $rootSiblings) && $commonLen < $stateLen && $commonLen < $hitLen) {
            $stateBranchTitle = $headingTitles[$statePath[$commonLen]] ?? '';
            $hitBranchTitle = $headingTitles[$hitPath[$commonLen]] ?? '';
            if (! $this->isExplicitlyExcludedSection($stateBranchTitle) && ! $this->isExplicitlyExcludedSection($hitBranchTitle)) {
                return true;
            }
        }

        return false;
    }

    private function isExplicitlyExcludedSection(string $title): bool
    {
        return preg_match('/\A(?:過去(?:の(?:決定|合意|仕様))?|変更履歴|履歴|旧版(?:の(?:決定|合意|仕様))?|参考(?:資料)?|引用|別件|アーカイブ|archive|history|legacy|old(?: decisions?| agreements?| specifications?)?)\z/iu', $title) === 1;
    }

    public function classifyDocStance(string $text): string
    {
        if (preg_match('/競合|矛盾|相反|記載が分かれ|食い違い/u', $text) === 1) {
            return 'conflicting';
        }
        if (preg_match('/純粋な技術パラメータ|業務仕様の暫定値ではない|技術的な内部パラメータ/u', $text) === 1) {
            return 'technical_non_spec';
        }
        $text = str_replace('仮置きではなく', '', $text);
        if (preg_match('/ではな|ではありませ|じゃな|未合意|未承認|未確定|まだ|ない|未決|承認待ち|回答待ち|未確認|暫定|仮置き|予定|検討|かどうか|疑問|[?？]|未受領|仮値|仮で|ひとまず|撤回|取消|取り消|保留|見込み|済みか/u', $text)) {
            return 'undecided';
        }
        if (preg_match('/正式合意済み|確定済み|正式に確定|承認が完了/u', $text)) {
            return 'agreed';
        }

        return 'unclear';
    }
}
