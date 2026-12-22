<?php
declare(strict_types=1);

namespace IdempotencyKit\Laravel;

use Closure;
use IdempotencyKit\Core\{IdempotencyStore, StoredHttpResponse, TransactionalIdempotencyExecutor};
use IdempotencyKit\Http\HttpIntegration;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Throwable;

final readonly class IdempotencyMiddleware
{
    public const SESSION = 'idempotencykit.transaction';

    public function __construct(private Container $container, private Repository $config, private Gate $gate) {}

    public function handle(Request $request, Closure $next, string $operation, string $ability,
        string $mode = 'standard'): BaseResponse
    {
        try {
            $user = $request->user();
            if (!$user instanceof Authenticatable) return self::error(401, 'AUTH_REQUIRED');
            $id = $user->getAuthIdentifier();
            if ((!is_string($id) && !is_int($id)) || trim((string)$id) === '') return self::error(401, 'AUTH_REQUIRED');
            if (!$this->gate->forUser($user)->allows($ability, [$request])) {
                return self::error(403, 'OPERATION_FORBIDDEN');
            }
        } catch (Throwable) {
            return self::error(503, 'AUTHORIZATION_UNAVAILABLE');
        }
        try {
            $options = $this->config->get('idempotencykit');
            $tenant = null;
            if ($options['tenant_resolver'] !== null) {
                $tenant = ($this->container->make($options['tenant_resolver']))($user, $request);
                if ((!is_int($tenant) && !is_string($tenant)) || trim((string)$tenant) === '') {
                    throw new RuntimeException('Missing tenant.');
                }
            }
            $contract = match ($mode) {
                'standard' => IdempotencyStore::class,
                'transactional' => TransactionalIdempotencyExecutor::class,
                default => throw new RuntimeException('Invalid mode.'),
            };
            $provider = $this->container->make($contract);
            if (!$provider instanceof $contract || $request->attributes->has(self::SESSION)) {
                throw new RuntimeException('Invalid provider or nested session.');
            }
            $http = new HttpIntegration($provider, $options['namespace'], $operation,
                $options['retention_ms'], $options['lease_ms']);
            $pairs = [];
            $query = (string)$request->server->get('QUERY_STRING', '');
            foreach ($query === '' ? [] : explode('&', $query) as $part) {
                if ($part === '') continue;
                if (preg_match('/%(?![0-9a-f]{2})/i', $part)) return self::error(400, 'INVALID_REQUEST');
                [$name,$value] = array_pad(explode('=', $part, 2), 2, '');
                $pairs[] = ['name'=>urldecode($name), 'value'=>urldecode($value)];
            }
            // The current principal and Gate were checked before resolving storage.
            $result = $http->handle((string)$id, $tenant === null ? null : (string)$tenant, static fn()=>true,
                $request->getMethod(), $request->getPathInfo(), $pairs, $request->headers->all(),
                $request->getContent(), static function (?object $session = null) use ($request, $next) {
                    if ($session !== null) $request->attributes->set(self::SESSION, $session);
                    try {
                        $response = $next($request);
                        if (!$response instanceof BaseResponse || !is_string($body = $response->getContent())
                            || $response->headers->has('Content-Encoding')) {
                            throw new RuntimeException('Expected buffered JSON.');
                        }
                        $headers = [];
                        foreach (['location','etag','content-language','content-type'] as $name) {
                            $values = $response->headers->all($name);
                            if (count($values) > 1) throw new RuntimeException('Repeated response header.');
                            if ($values) $headers[$name] = $values[0];
                        }
                        return new StoredHttpResponse($response->getStatusCode(), $headers['content-type'] ?? '', $body, $headers);
                    } finally {
                        if ($session !== null) $request->attributes->remove(self::SESSION);
                    }
                });
            return new Response($result->body, $result->statusCode, ['Content-Type'=>$result->contentType] + $result->headers);
        } catch (Throwable) {
            return self::error(503, 'STORAGE_UNAVAILABLE');
        }
    }

    private static function error(int $status, string $code): Response
    {
        return new Response(json_encode(['status'=>$status,'code'=>'IDEMPOTENCY_'.$code], JSON_THROW_ON_ERROR),
            $status, ['Content-Type'=>'application/problem+json']);
    }
}
