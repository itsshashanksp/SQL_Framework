<?php

require_once __DIR__ . '/SqliteInstallationInitializer.php';
require_once __DIR__ . '/../Qualification/StandaloneSqliteReadiness.php';

/** Explicit-only first-boot candidate; absent from every production entry point. */
final class StandaloneSetupComposer
{
    public function __construct(private readonly ?SqliteInstallationInitializer $initializer = null) {}

    public function initialize(string $deploymentProfile, string $backend, SqliteInstallationRequest $request): SqliteInstallationResult
    {
        if ($deploymentProfile !== StandaloneSqliteReadiness::DEPLOYMENT_PROFILE || $backend !== 'sqlite') {
            throw new SqliteInstallationException('standalone_setup_profile_invalid');
        }
        return ($this->initializer ?? new SqliteInstallationInitializer())->initialize($request);
    }
}
