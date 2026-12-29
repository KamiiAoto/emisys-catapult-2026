<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Kari;

final class AdoptionEvidence
{
    /** 採用版または直前の照合成功版に残った候補と引用を一対一で検証する。 */
    public static function candidate(Kari $kari, Import $import, GraphRun $run): ?GraphReviewCandidate
    {
        if ($kari->project_id !== $import->project_id || $run->import_id !== $import->id) {
            return null;
        }
        $query = $run->reviewCandidates()->where('g7_verified', true)->where('g7_outcome', 'candidate')
            ->where('overlaps_kari_code', $kari->code);
        if ($kari->source_import_id === $import->id && $kari->source_commit_sha === $import->commit_sha) {
            $query->whereKey($kari->source_candidate_id)->where('overlap_reason', 'adopted_as_kari');
        } elseif ($kari->reconcile_import_id === $import->id && $kari->reconcile_commit_sha === $import->commit_sha
            && in_array($kari->reconcile_status, ['matched', 'changed_matched'], true)) {
            $query->where('overlap_reason', 'adopted_reconciled');
        } else {
            return null;
        }
        $candidates = $query->limit(2)->get();
        $locations = $kari->locations()->where('import_id', $import->id)->where('marker_present', false)->limit(2)->get();
        if ($candidates->count() !== 1 || $locations->count() !== 1) {
            return null;
        }
        $candidate = $candidates->sole();
        $location = $locations->sole();

        return $candidate->file_path === $location->file_path && $candidate->start_line === $location->line
            && hash('sha256', $candidate->snippet) === $location->snippet_hash ? $candidate : null;
    }
}
