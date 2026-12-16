<?php

namespace App\Queries;

use App\Models\Kari;

/**
 * 仮置きの警告（docs/api.md 2 章「仮置きの警告」）を 1 か所で計算する。
 * 仮置き一覧・詳細の warnings（B3）と、プロジェクトの warning_count（B2）は、ここを呼ぶ。
 *
 * 警告の付け方は K3（#31）で決まる（docs/api.md 2 章・未決）。それまでは何も付けない。
 * 元になる記録（kari_locations の marker_present・imports.warnings の removal_unclear など）は K2（ImportApplier）が残す。
 */
final class KariWarnings
{
    /**
     * @return list<string>
     */
    public static function of(Kari $kari): array
    {
        return [];
    }
}
