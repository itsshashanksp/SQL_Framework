<?php

require_once __DIR__ . '/MigrationException.php';
require_once __DIR__ . '/MigrationSourceSet.php';

final class CanonicalMigrationVerifier
{
    /** @return array<string,string> */
    public function compare(array $source, array $destination): array
    {
        $result = [];
        foreach (MigrationSourceSet::DOMAINS as $domain) {
            if (!array_key_exists($domain, $source) || !array_key_exists($domain, $destination)
                || $this->canonical($source[$domain]) !== $this->canonical($destination[$domain])) {
                throw new MigrationException('verification_mismatch_' . $domain);
            }
            $result[$domain] = 'equal';
        }
        return $result;
    }

    private function canonical(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (array_is_list($value)) return array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) $value[$key] = $this->canonical($item);
        return $value;
    }
}
