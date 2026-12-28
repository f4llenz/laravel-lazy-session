<?php

namespace F4llen\LazySession;

use Illuminate\Session\SessionManager;
use Illuminate\Support\ServiceProvider;

class LazySessionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->callAfterResolving('session', function (SessionManager $session): void {
            $session->extend('lazy-database', fn ($app) => new LazyDatabaseSessionHandler(
                $app['db']->connection($app['config']['session.connection']),
                $app['config']['session.table'],
                (int) $app['config']['session.lifetime'],
                $app,
                (int) $app['config']->get('session.touch_interval', LazyDatabaseSessionHandler::DEFAULT_TOUCH_INTERVAL),
                $app['config']['session.encrypt'] ? $app['encrypter'] : null,
            ));
        });
    }
}
