<?php

interface RuntimeInformationProvider
{
    public function information(): array;
    public function internalStorageInformation(): array;
    public function productionWebServer(?string $serverSoftware = null, ?string $family = null): string;
}
