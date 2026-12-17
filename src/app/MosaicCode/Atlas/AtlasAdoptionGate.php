<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

/**
 * Independent adoption & condition diagnosis gate facade (G3-P02-F1 / INV-ATLAS-02, 03, 06, 07).
 *
 * Delegates directly to sealed `AtlasAdoptionEvaluation::evaluate()` so no caller can bypass
 * strict runtime type validation, full rule-identity binding, rejection/conflict separation,
 * mandatory audits, or behavioral-vs-syntactic observation guards.
 */
final class AtlasAdoptionGate
{
    /**
     * Evaluate independent adoption/rejection records and behavioral/condition observations.
     *
     * @param  mixed  $adoption  AtlasAdoptionRecord|list<AtlasAdoptionRecord>|null
     * @param  mixed  $authorizedActors  list<string>
     * @param  mixed  $behavioralObservations  list<bool>
     * @param  mixed  $requiredAuditKeys  list<string>
     * @param  mixed  $auditFacts  list<AtlasFactRecord>
     */
    public function evaluate(
        mixed $evaluation,
        mixed $adoption,
        mixed $authorizedActors,
        mixed $behavioralObservations = [],
        mixed $requiredAuditKeys = [],
        mixed $auditFacts = [],
        mixed $requiresBehavioralObservation = false,
        mixed $observationsAreSyntacticOnly = false,
        mixed $expectedRule = null,
    ): AtlasAdoptionEvaluation {
        return AtlasAdoptionEvaluation::evaluate(
            evaluation: $evaluation,
            adoption: $adoption,
            authorizedActors: $authorizedActors,
            behavioralObservations: $behavioralObservations,
            requiredAuditKeys: $requiredAuditKeys,
            auditFacts: $auditFacts,
            requiresBehavioralObservation: $requiresBehavioralObservation,
            observationsAreSyntacticOnly: $observationsAreSyntacticOnly,
            expectedRule: $expectedRule,
        );
    }
}
