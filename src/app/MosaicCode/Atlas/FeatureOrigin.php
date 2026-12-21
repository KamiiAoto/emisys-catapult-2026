<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

/**
 * Explicit provenance classification of structural features and facts (G3-P02 / Section 6).
 *
 * Strictly separates observed/confirmed facts from Atlas-inferred candidates and unanalyzed unknowns.
 */
enum FeatureOrigin: string
{
    case MosaicObservedStructure = 'mosaic_observed_structure';
    case WayfarerConfirmedRelation = 'wayfarer_confirmed_relation';
    case FixedSourceLocalObservation = 'fixed_source_local_observation';
    case ExternalRequirementOrSpec = 'external_requirement_or_spec';
    case SyntheticTestFeature = 'synthetic_test_feature';
    case AtlasInferredCandidate = 'atlas_inferred_candidate';
    case UnanalyzedOrUnknown = 'unanalyzed_or_unknown';

    /**
     * Whether this origin may participate as an observed feature during pattern matching.
     *
     * Unanalyzed unknowns and Atlas self-inferred candidates are NEVER treated as observed structure.
     */
    public function isObservedForPatternMatch(): bool
    {
        return match ($this) {
            self::MosaicObservedStructure,
            self::WayfarerConfirmedRelation,
            self::FixedSourceLocalObservation,
            self::ExternalRequirementOrSpec,
            self::SyntheticTestFeature => true,
            self::AtlasInferredCandidate,
            self::UnanalyzedOrUnknown => false,
        };
    }

    /**
     * Whether this origin may serve as an independent eligible fact for SA-01 guard/exception evaluation.
     *
     * Prevents self-support from Atlas candidates and prevents treating unanalyzed unknowns as facts.
     */
    public function isEligibleIndependentFactOrigin(): bool
    {
        return $this->isObservedForPatternMatch();
    }
}
