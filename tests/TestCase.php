<?php

namespace F4llen\LazySession\Tests;

use Closure;
use F4llen\LazySession\LazySessionServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    /** Runs in the middle of a request to `/during`, as a concurrent request would. */
    public ?Closure $during = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        $this->createTables();
    }

    protected function getPackageProviders($app)
    {
        return [
            LazySessionServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('auth.providers.users.model', User::class);
        config()->set('database.default', env('DB_CONNECTION', 'testing'));
        config()->set('session.driver', 'lazy-database');
        config()->set('session.lifetime', 120);
        config()->set('session.lottery', [0, 100]);
    }

    /**
     * Send a request as a separate PHP process would: with a new session store and a new guard.
     */
    public function visit(string $method, string $uri, ?string $sessionId = null, array $server = [], array $cookies = []): TestResponse
    {
        foreach (['session', 'session.store', StartSession::class, 'auth', 'auth.driver', 'redirect'] as $abstract) {
            $this->app->forgetInstance($abstract);
        }

        Facade::clearResolvedInstances();

        $this->defaultCookies = $sessionId === null ? $cookies : [config('session.cookie') => $sessionId, ...$cookies];

        return $this->call($method, $uri, cookies: $this->prepareCookiesForRequest(), server: $server);
    }

    private function createTables(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }
}
