<?php

namespace ScottiMariano\SingleSession;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class SingleSessionServiceProvider extends ServiceProvider
{
    public function boot(Router $router): void
    {
        $router->aliasMiddleware('single-session', EnforceSingleSession::class);

        Event::listen(Login::class, [EnforceSingleSession::class, 'stamp']);

        // A request that reached the auth middleware after its session was displaced gets the reason too.
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler) {
            if (method_exists($handler, 'map')) {
                $handler->map(function (AuthenticationException $e) {
                    $request = request();

                    if ($e instanceof SessionDisplacedException || ! EnforceSingleSession::wasDisplaced($request)) {
                        return $e;
                    }

                    // Like Laravel's handler: only a request that is redirected needs, or may have, a login route.
                    $redirectTo = $request->expectsJson() ? null : $e->redirectTo($request);

                    return new SessionDisplacedException(__('single-session::messages.displaced'), $e->guards(), $redirectTo);
                });
            }
        });

        $this->loadTranslationsFrom(__DIR__.'/../lang', 'single-session');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'single-session-migrations');

        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/single-session'),
        ], 'single-session-translations');
    }
}
