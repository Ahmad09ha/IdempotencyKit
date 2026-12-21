<?php
declare(strict_types=1);

use IdempotencyKit\Core\CanonicalJson;
use IdempotencyKit\Core\IdempotencyClaimResult;
use IdempotencyKit\Core\IdempotencyClaimStatus;
use IdempotencyKit\Core\IdempotencyRecordState;
use IdempotencyKit\Core\IdempotencyStore;
use IdempotencyKit\Core\IdempotencyTelemetry;
use IdempotencyKit\Core\RequestFingerprinter;
use IdempotencyKit\Core\RequestIdentityHasher;
use IdempotencyKit\Core\StoredHttpResponse;
use IdempotencyKit\Core\TransactionalExecutionResult;
use IdempotencyKit\Core\TransactionalExecutionStatus;
use IdempotencyKit\Core\TransactionalIdempotencyExecutor;

require __DIR__ . '/../packages/core/vendor/autoload.php';

function same(mixed $actual, mixed $expected, string $name): void
{
    if ($actual !== $expected) {
        throw new RuntimeException("Failed: $name");
    }
}

function rejects(callable $operation, string $name): void
{
    try {
        $operation();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException("Expected rejection: $name");
}

function fixture(string $path): array
{
    $data = file_get_contents(__DIR__ . '/../../spec/' . $path);
    if ($data === false) {
        throw new RuntimeException('Missing shared fixture.');
    }
    return json_decode($data, true, 512, JSON_THROW_ON_ERROR);
}

$fixture = fixture('test-vectors/fingerprint-v1.json');
same($fixture['schemaVersion'], 1, 'fixture schema');
$count = 0;
foreach ($fixture['scopeCases'] as $case) {
    same(RequestIdentityHasher::computeScopeKey($case['scope']), $case['expected'], $case['name']);
    $count++;
}
foreach ($fixture['fingerprintCases'] as $case) {
    same(RequestFingerprinter::compute($case['request']), $case['expected'], $case['name']);
    $count++;
}
foreach ($fixture['invalidCases'] as $case) {
    rejects(fn() => isset($case['scope'])
        ? RequestIdentityHasher::computeScopeKey($case['scope'])
        : RequestFingerprinter::compute($case['request']), $case['name']);
    $count++;
}
echo "Passed $count shared fingerprint/scope vectors.\n";

// Security and language-specific boundary regressions.
same(CanonicalJson::canonicalize('{"10":1,"2":2,"0":3}'), '{"0":3,"10":1,"2":2}', 'numeric object keys');
same(CanonicalJson::canonicalize('{"\uE000":1,"\uD800\uDC00":2}'), '{"\ud800\udc00":2,"\ue000":1}', 'UTF-16 key ordering');
same(CanonicalJson::canonicalize('{"\u0000":1}'), '{"\u0000":1}', 'NUL object key');
same(CanonicalJson::canonicalize('[-0.00e1000000,9007199254740993,1.2300e+2]'), '[0,9007199254740993,123]', 'exact decimal');
same(CanonicalJson::canonicalize('1e-1000000'), '1e-1000000', 'negative exponent bound');
same(CanonicalJson::canonicalize(str_repeat('[', 32) . '0' . str_repeat(']', 32)),
    str_repeat('[', 32) . '0' . str_repeat(']', 32), 'maximum depth');
same(CanonicalJson::canonicalize('"' . str_repeat('a', 65534) . '"'),
    '"' . str_repeat('a', 65534) . '"', 'maximum body');
foreach ([
    '01', '1.', '1e', 'true false', '{"a":1,}', '[1,]', '{"0":1,"\u0030":2}',
    '1e1000001', '10e1000000', '0.1e-1000000', '0e99999999999999999999',
    '"\uD800"', '"\uDC00"', '"' . chr(255) . '"',
    str_repeat('[', 33) . str_repeat(']', 33),
    '"' . str_repeat('a', 65535) . '"',
] as $i => $body) {
    rejects(fn() => CanonicalJson::canonicalize($body), "invalid boundary $i");
}
$base = ['method' => 'POST', 'operationId' => 'orders.create', 'path' => '/orders'];
$one = $base + ['query' => [['name' => "\u{E000}", 'value' => 'a'], ['name' => "\u{10000}", 'value' => 'b']]];
$two = $base + ['query' => array_reverse($one['query'])];
same(RequestFingerprinter::compute($one), RequestFingerprinter::compute($two), 'UTF-16 query ordering');
rejects(fn() => RequestFingerprinter::compute($base + ['bodyJson' => []]), 'parsed body rejected');
rejects(fn() => RequestFingerprinter::compute(array_replace($base, ['method' => "POST\n"])), 'method newline');
rejects(fn() => RequestIdentityHasher::computeScopeKey([
    'namespace' => 'x', 'operationId' => 'y', 'principalId' => 'z', 'clientKey' => "key\n",
]), 'client key newline');

// The shared transactional fixture verifies outcomes, not actual database behavior.
$provider = fixture('fixtures/transactional-provider-v1.json');
same($provider['version'], 1, 'provider fixture version');
same(count($provider['statuses']), count(TransactionalExecutionStatus::cases()), 'transaction status count');
$seen = [];
$response = new StoredHttpResponse(201, 'application/json', "\x00\xFF", ['location' => '/orders/1']);
foreach ($provider['statuses'] as $entry) {
    $status = TransactionalExecutionStatus::from($entry['typescript']);
    same($status->name, $entry['dotnet'], 'status name');
    same(isset($seen[$status->value]), false, 'unique status');
    $seen[$status->value] = true;
    same($status->hasResponse(), $entry['response'], 'response presence');
    same($status === TransactionalExecutionStatus::Executed ? 'once' : 'never', $entry['callback'], 'callback contract');
    $result = new TransactionalExecutionResult($status, $status->hasResponse() ? $response : null);
    same($result->response, $status->hasResponse() ? $response : null, 'result payload');
    rejects(fn() => new TransactionalExecutionResult($status, $status->hasResponse() ? null : $response), 'invalid result payload');
}
foreach (['businessAndResponseOneTransaction', 'driverSessionProvidedToCallback',
    'validateResponseBeforeCommit', 'noAutomaticCallbackRetryOnAmbiguousCommit',
    'completedReplayRequiresFreshAuthorization', 'sqlDialectAndConcurrencyProviderSpecific'] as $invariant) {
    same($provider['invariants'][$invariant], true, $invariant);
}
same(interface_exists(IdempotencyStore::class), true, 'store contract load');
same(interface_exists(TransactionalIdempotencyExecutor::class), true, 'executor contract load');
foreach (IdempotencyRecordState::cases() as $state) {
    same($state->isCompleted(), $state === IdempotencyRecordState::Completed, 'completed state');
}
foreach (IdempotencyClaimStatus::cases() as $status) {
    $claim = new IdempotencyClaimResult($status,
        $status === IdempotencyClaimStatus::Acquired ? 'token' : null,
        $status === IdempotencyClaimStatus::Completed ? $response : null);
    same($claim->status, $status, 'claim status');
}
rejects(fn() => new IdempotencyClaimResult(IdempotencyClaimStatus::Acquired), 'missing token');
rejects(fn() => new IdempotencyClaimResult(IdempotencyClaimStatus::Completed), 'missing response');
rejects(fn() => new IdempotencyClaimResult(IdempotencyClaimStatus::Uncertain, 'token'), 'unexpected token');
rejects(fn() => new IdempotencyClaimResult(IdempotencyClaimStatus::InProgress, null, $response), 'unexpected response');

$events = [];
$unsubscribe = IdempotencyTelemetry::subscribe(function (array $event) use (&$events): void { $events[] = $event; });
$broken = IdempotencyTelemetry::subscribe(fn() => throw new RuntimeException('collector failed'));
$claim = new IdempotencyClaimResult(IdempotencyClaimStatus::Acquired, 'private-token');
same(IdempotencyTelemetry::observeClaim(fn() => $claim), $claim, 'collector cannot change result');
$replay = new TransactionalExecutionResult(TransactionalExecutionStatus::Replayed, $response);
same(IdempotencyTelemetry::observeTransaction(fn() => $replay), $replay, 'transaction result preserved');
$exception = new RuntimeException('private error');
try {
    IdempotencyTelemetry::observeClaim(fn() => throw $exception);
    throw new LogicException('Expected original failure');
} catch (RuntimeException $caught) {
    same($caught, $exception, 'original failure preserved');
}
IdempotencyTelemetry::recordStandardExecution(hrtime(true), false);
$unsubscribe();
$broken();
IdempotencyTelemetry::recordStandardExecution(hrtime(true), true);
same(array_column($events, 'outcome'), ['acquired', 'replayed', 'error', 'unconfirmed'], 'bounded outcomes');
foreach ($events as $event) {
    same(array_keys($event), ['stage', 'outcome', 'durationMs'], 'privacy-safe event keys');
    same($event['durationMs'] >= 0, true, 'duration');
}
echo "Passed PHP boundary, state, outcome and telemetry tests.\n";
