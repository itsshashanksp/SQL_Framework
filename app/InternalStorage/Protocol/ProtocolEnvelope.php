<?php

require_once __DIR__ . '/ProtocolVersion.php';

final class DistributedStorageRequest
{
    private const FIELDS = ['protocolVersion', 'requestId', 'deploymentId', 'nodeId', 'storageOwnerId', 'authorityEpoch',
        'fencingToken', 'domain', 'operation', 'payload', 'expectedRevision', 'expectedGeneration', 'idempotencyKey', 'correlationId'];

    public function __construct(
        public readonly string $protocolVersion,
        public readonly string $requestId,
        public readonly string $deploymentId,
        public readonly string $nodeId,
        public readonly string $storageOwnerId,
        public readonly int $authorityEpoch,
        public readonly string $fencingToken,
        public readonly string $domain,
        public readonly string $operation,
        public readonly array $payload,
        public readonly ?int $expectedRevision,
        public readonly ?int $expectedGeneration,
        public readonly ?string $idempotencyKey,
        public readonly string $correlationId
    ) {
        foreach ([$requestId, $deploymentId, $nodeId, $storageOwnerId, $fencingToken, $correlationId] as $value) {
            if (preg_match('/^[a-f0-9]{64}$/D', $value) !== 1) throw new DistributedProtocolException('request_schema_invalid', false, false);
        }
        if ($authorityEpoch < 0 || $expectedRevision !== null && $expectedRevision < 0
            || $expectedGeneration !== null && $expectedGeneration < 0
            || preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $domain) !== 1
            || preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $operation) !== 1
            || $payload !== [] && array_is_list($payload)
            || $idempotencyKey !== null && preg_match('/^[a-f0-9]{64}$/D', $idempotencyKey) !== 1) {
            throw new DistributedProtocolException('request_schema_invalid', false, false);
        }
    }

    public static function fromArray(array $value): self
    {
        $keys=array_keys($value);sort($keys,SORT_STRING);$expected=self::FIELDS;sort($expected,SORT_STRING);
        if ($keys !== $expected) throw new DistributedProtocolException('request_schema_invalid', false, false);
        try {
            return new self($value['protocolVersion'], $value['requestId'], $value['deploymentId'], $value['nodeId'],
                $value['storageOwnerId'], $value['authorityEpoch'], $value['fencingToken'], $value['domain'], $value['operation'],
                $value['payload'], $value['expectedRevision'], $value['expectedGeneration'], $value['idempotencyKey'], $value['correlationId']);
        } catch (TypeError $exception) {
            throw new DistributedProtocolException('request_schema_invalid', false, false, $exception);
        }
    }

    public function toArray(): array
    {
        $result = [];
        foreach (self::FIELDS as $field) $result[$field] = $this->{$field};
        return $result;
    }

    public function digest(): string
    {
        $value = $this->toArray();
        unset($value['requestId'], $value['correlationId']);
        return hash('sha256', self::canonicalJson($value));
    }

    private static function canonicalJson(mixed $value): string
    {
        $normalize = function (mixed $item) use (&$normalize): mixed {
            if (!is_array($item)) return $item;
            if (!array_is_list($item)) ksort($item, SORT_STRING);
            foreach ($item as $key => $child) $item[$key] = $normalize($child);
            return $item;
        };
        return json_encode($normalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}

final class DistributedStorageResponse
{
    public function __construct(
        public readonly string $requestId,
        public readonly bool $success,
        public readonly array $result,
        public readonly int $authorityEpoch,
        public readonly int $storageGeneration,
        public readonly ?int $resourceRevision,
        public readonly ?string $errorCode,
        public readonly bool $retryable,
        public readonly bool $outcomeAmbiguous
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $requestId) !== 1 || $authorityEpoch < 0 || $storageGeneration < 0
            || $resourceRevision !== null && $resourceRevision < 0
            || $success === ($errorCode !== null)
            || $errorCode !== null && preg_match('/^[a-z0-9_]{1,96}$/D', $errorCode) !== 1) {
            throw new InvalidArgumentException('Invalid distributed protocol response.');
        }
    }

    public function toArray(): array
    {
        return ['requestId' => $this->requestId, 'success' => $this->success, 'result' => $this->result,
            'authorityEpoch' => $this->authorityEpoch, 'storageGeneration' => $this->storageGeneration,
            'resourceRevision' => $this->resourceRevision, 'errorCode' => $this->errorCode,
            'retryable' => $this->retryable, 'outcomeAmbiguous' => $this->outcomeAmbiguous];
    }
}
