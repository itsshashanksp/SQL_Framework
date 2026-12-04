<?php

require_once __DIR__ . '/ExternalGenerationReader.php';
require_once __DIR__ . '/ExternalGenerationAdvanceRequest.php';
require_once __DIR__ . '/ExternalGenerationAdvanceResult.php';

/** Writer capability is deliberately separate from the runtime reader type. */
interface ExternalGenerationProvider extends ExternalGenerationReader
{
    public function compareAndAdvance(
        ExternalGenerationAdvanceRequest $request,
        string $writerAuthorization
    ): ExternalGenerationAdvanceResult;
}
