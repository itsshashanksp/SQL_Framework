<?php

require_once __DIR__ . '/QualificationResult.php';

/** Aggregates evidence only. It has no activation, mutation, or service-control capability. */
final class ProductionReadinessEvaluator
{
    /** @param list<QualificationResult> $results */
    public function evaluate(array $results):array{return QualificationResult::combine($results)->toArray();}
}
