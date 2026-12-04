<?php

require_once __DIR__ . '/ActivationAuthorityRecord.php';
require_once dirname(__DIR__) . '/Publication/ExclusiveFilePublisher.php';

/** Inactive version-2 authority preparation; it never changes SQLite. */
final class ActivationAuthorityPublisher
{
    public function prepare(array $values,string $authenticationKey): string
    {return ActivationAuthorityRecord::signedJson($values,$authenticationKey);}

    public function publish(string $path,array $values,string $authenticationKey): array
    {
        $json=$this->prepare($values,$authenticationKey);
        return (new ExclusiveFilePublisher())->publish($path,$json);
    }
}
