<?php

interface ExternalGenerationReader
{
    public function readCurrent(string $deploymentId): ExternalGenerationRecord;
}
