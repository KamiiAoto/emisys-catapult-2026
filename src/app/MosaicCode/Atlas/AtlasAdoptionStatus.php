<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

/**
 * Independent adoption & condition diagnosis outcomes inherited from SA-01 `diagnose()`,
 * extended with EC-A01-R mandatory audit gating, explicit rejection, and adoption conflict (G3-P02-F1 / CE-05).
 */
enum AtlasAdoptionStatus: string
{
    case NotEstablished = 'NOT_ESTABLISHED';
    case Rejected = 'REJECTED';
    case AdoptionConflict = 'ADOPTION_CONFLICT';
    case HoldAudit = 'HOLD_AUDIT';
    case Unknown = 'UNKNOWN';
    case Satisfied = 'SATISFIED';
    case Violated = 'VIOLATED';
    case Conflict = 'CONFLICT';
}
