<?php
declare(strict_types=1);

use IdempotencyKit\Core\{IdempotencyStore,TransactionalIdempotencyExecutor};
use IdempotencyKit\Laravel\{IdempotencyMiddleware,IdempotencyServiceProvider};
use Illuminate\Auth\{AuthServiceProvider,GenericUser};
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Foundation\Application;
use Illuminate\Http\{Request,Response};

require __DIR__.'/vendor/autoload.php';

final class FixtureTenant
{
    public function __invoke(GenericUser $user): ?string { return $user->tenant; }
}

// Synthetic request guard, exclusively for the isolated integration suite.
function fixtureApp(?IdempotencyStore $store, TransactionalIdempotencyExecutor $executor): Application
{
    $app = new Application(__DIR__);
    $app->instance('config', new Repository([
        'app'=>['key'=>str_repeat('k',32),'url'=>'http://localhost'],
        'auth'=>['defaults'=>['guard'=>'lab'],'guards'=>['lab'=>['driver'=>'fixture']]],
        'idempotencykit'=>['namespace'=>'relational-http-crash-test','tenant_resolver'=>FixtureTenant::class],
    ]));
    $app->register(AuthServiceProvider::class);
    $app->register(IdempotencyServiceProvider::class);
    if ($store) $app->instance(IdempotencyStore::class,$store);
    $app->instance(TransactionalIdempotencyExecutor::class,$executor);
    $app->boot();
    $app['auth']->viaRequest('fixture',static function(Request $request) {
        $name=$request->header('X-Test-User');
        if (!in_array($name,['crash-test-user','bob','no-tenant'],true)) return null;
        return new GenericUser(['id'=>$name,'tenant'=>$name==='no-tenant'?null:'crash-test-tenant']);
    });
    $app->make(Gate::class)->define('orders.create',static fn(GenericUser $user,Request $r)=>!$r->headers->has('X-Deny'));
    return $app;
}

function dispatchFixture(Application $app,Request $request): Response
{
    $app['auth']->forgetGuards();
    $app->instance('request',$request);
    $request->setUserResolver(fn($guard=null)=>$app['auth']->guard($guard)->user());
    return $app['router']->dispatch($request);
}
