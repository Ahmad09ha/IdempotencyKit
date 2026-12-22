<?php
declare(strict_types=1);

namespace IdempotencyKit\Http;

use IdempotencyKit\Core\{IdempotencyStore, RequestFingerprinter, RequestIdentityHasher, StoredHttpResponse, TransactionalIdempotencyExecutor};
use InvalidArgumentException;
use Throwable;

/** One instance per protected operation. Caller scope comes from verified server state. */
final readonly class HttpIntegration
{
    public function __construct(
        private IdempotencyStore|TransactionalIdempotencyExecutor $provider,
        private string $namespace,
        private string $operationId,
        private int $retentionMs = 86400000,
        private int $leaseMs = 30000,
    ) {
        RequestIdentityHasher::requireNonBlank($namespace, 'namespace');
        RequestIdentityHasher::requireNonBlank($operationId, 'operationId');
        if ($leaseMs < 1 || $leaseMs > 86400000 || $retentionMs < 1 || $retentionMs > 31536000000) {
            throw new InvalidArgumentException('Invalid lease or retention.');
        }
    }

    /**
     * @param array<string,string|list<string>> $headers Preserve repeated values.
     * @param list<array{name:string,value:string}> $query Decoded query pairs, including repeats.
     * @param callable():bool $authorize Fresh application permission check on every attempt.
     * @param callable $handler Returns StoredHttpResponse. Transactional handlers receive the provider session.
     */
    public function handle(?string $principalId, ?string $tenantId, callable $authorize, string $method,
        string $path, array $query, array $headers, string $rawBody, callable $handler): StoredHttpResponse
    {
        if ($principalId === null || trim($principalId) === '') return self::problem(401,'AUTH_REQUIRED');
        try {
            if ($authorize() !== true) return self::problem(403,'OPERATION_FORBIDDEN');
        } catch (Throwable) {
            return self::problem(503,'AUTHORIZATION_UNAVAILABLE');
        }
        if (!in_array(strtoupper($method),['POST','PUT','PATCH'],true)) return self::problem(405,'METHOD_UNSUPPORTED');
        $values = [];
        foreach ($headers as $name => $value) {
            $name = strtolower((string)$name);
            if (!in_array($name,['idempotency-key','content-type','content-encoding'],true)) continue;
            if (isset($values[$name])) return self::problem(400,'INVALID_REQUEST');
            if (is_array($value) && array_is_list($value) && count($value) === 1) $value = $value[0];
            if (!is_string($value)) return self::problem(400,'INVALID_REQUEST');
            $values[$name] = $value;
        }
        $key = $values['idempotency-key'] ?? '';
        if ($key === '') return self::problem(400,'KEY_REQUIRED');
        if (strtolower($values['content-encoding'] ?? 'identity') !== 'identity') {
            return self::problem(415,'CONTENT_ENCODING_UNSUPPORTED');
        }
        $type = $values['content-type'] ?? '';
        if (($rawBody !== '' || isset($values['content-type'])) && !self::jsonType($type)) {
            return self::problem(415,'JSON_REQUIRED');
        }
        if (strlen($rawBody) > 65536) return self::problem(413,'BODY_TOO_LARGE');
        try {
            $scope = RequestIdentityHasher::computeScopeKey(['namespace'=>$this->namespace,
                'operationId'=>$this->operationId,'principalId'=>$principalId,'tenantId'=>$tenantId,'clientKey'=>$key]);
            $fp = RequestFingerprinter::compute(['method'=>$method,'operationId'=>$this->operationId,
                'path'=>$path,'query'=>$query,'bodyJson'=>$rawBody === '' ? null : $rawBody]);
        } catch (InvalidArgumentException) {
            return self::problem(400,'INVALID_REQUEST');
        }
        $provider = $this->provider;
        if ($provider instanceof TransactionalIdempotencyExecutor) {
            try {
                $out = $provider->execute($scope,$fp,
                    static fn(object $session) => self::capture($handler($session)), $this->retentionMs);
                return self::outcome($out->status->value,$out->response);
            } catch (Throwable) {
                return self::problem(503,'TRANSACTION_UNAVAILABLE');
            }
        }
        try {
            $claim = $provider->tryClaim($scope,$fp,$this->leaseMs);
            if ($claim->status->value !== 'acquired') return self::outcome($claim->status->value,$claim->response);
        } catch (Throwable) {
            return self::problem(503,'STORAGE_UNAVAILABLE');
        }
        $owner = $claim->ownerToken;
        if (!$owner) return self::problem(503,'OWNER_MISSING');
        try {
            $response = self::capture($handler());
            if ($provider->tryComplete($scope,$fp,$owner,$response,$this->retentionMs)) return $response;
        } catch (Throwable) {
            // Business work may have committed independently. Do not rerun the handler.
        }
        try { $provider->tryMarkUncertain($scope,$fp,$owner); } catch (Throwable) {}
        return self::problem(503,'EXECUTION_UNCERTAIN');
    }

    private static function outcome(string $status, ?StoredHttpResponse $response): StoredHttpResponse
    {
        return match ($status) {
            'completed','executed','replayed' => self::capture($response),
            'in_progress' => self::problem(409,'IN_PROGRESS',['retry-after'=>'1']),
            'uncertain' => self::problem(409,'OUTCOME_UNCERTAIN'),
            'fingerprint_mismatch' => self::problem(422,'FINGERPRINT_MISMATCH'),
            default => self::problem(503,'INVALID_STATE'),
        };
    }

    private static function jsonType(string $type): bool
    {
        return strlen($type) <= 128 && !preg_match('/[^\x20-\x7e\t]/',$type)
            && strtolower(trim(explode(';',$type,2)[0])) === 'application/json';
    }

    private static function capture(StoredHttpResponse $r): StoredHttpResponse
    {
        if ($r->statusCode < 200 || $r->statusCode > 299 || in_array($r->statusCode,[204,205,206],true)
            || !self::jsonType($r->contentType) || strlen($r->body) > 262144 || !json_validate($r->body)) {
            throw new InvalidArgumentException('Unsupported JSON response.');
        }
        $safe = [];
        foreach ($r->headers as $name => $value) {
            $name = strtolower((string)$name);
            if (!in_array($name,['location','etag','content-language'],true)) continue;
            if (isset($safe[$name]) || !is_string($value) || strlen($value)>4096 || preg_match('/[^\x20-\x7e\t]/',$value)) {
                throw new InvalidArgumentException('Invalid replay header.');
            }
            $safe[$name] = $value;
        }
        return new StoredHttpResponse($r->statusCode,$r->contentType,$r->body,$safe);
    }

    private static function problem(int $status,string $code,array $headers=[]): StoredHttpResponse
    {
        return new StoredHttpResponse($status,'application/problem+json',
            json_encode(['status'=>$status,'code'=>'IDEMPOTENCY_'.$code],JSON_THROW_ON_ERROR),$headers);
    }
}
