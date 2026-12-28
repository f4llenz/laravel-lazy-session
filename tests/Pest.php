<?php

use F4llen\LazySession\LazyDatabaseSessionHandler;
use F4llen\LazySession\Tests\TestCase;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(TestCase::class)->in(__DIR__);

function lazyHandler(int $lifetime = 120, int $touchInterval = 300, ?Encrypter $encrypter = null): LazyDatabaseSessionHandler
{
    return new LazyDatabaseSessionHandler(DB::connection(), 'sessions', $lifetime, app(), $touchInterval, $encrypter);
}

/**
 * Store a session with the framework's own handler, as if its last write was some seconds ago.
 */
function storeSession(string $data, int $secondsAgo = 0): string
{
    $id = Str::random(40);

    (new DatabaseSessionHandler(DB::connection(), 'sessions', 120, app()))->write($id, $data);
    DB::table('sessions')->where('id', $id)->update(['last_activity' => now()->getTimestamp() - $secondsAgo]);

    return $id;
}

function sessionRow(string $id): ?object
{
    return DB::table('sessions')->where('id', $id)->first();
}

function sessionData(string $id): array
{
    return unserialize(base64_decode(sessionRow($id)->payload));
}

function createUser(string $email = 'user@example.com'): User
{
    return User::forceCreate(['name' => 'User', 'email' => $email, 'password' => 'secret']);
}

/**
 * @return list<string> the statements on the sessions table: the verb, and for an update the columns it sets
 */
function sessionStatements(Closure $callback): array
{
    $statements = [];
    $recording = true;

    DB::connection()->beforeExecuting(function (string $query) use (&$statements, &$recording) {
        $query = str_replace(['"', '`'], '', $query);

        if (! $recording || ! preg_match('/\bsessions\b/', $query)) {
            return;
        }

        $statement = strtok($query, ' ');

        if (preg_match('/^update sessions set (.+) where /', $query, $matches)) {
            preg_match_all('/(\w+) = \?/', $matches[1], $columns);
            sort($columns[1]);
            $statement .= ' '.implode(',', $columns[1]);
        }

        $statements[] = $statement;
    });

    try {
        $callback();
    } finally {
        $recording = false;
    }

    return $statements;
}

const FULL_UPDATE = 'update ip_address,last_activity,payload,user_agent,user_id';

function sessionIdFrom(TestResponse $response): string
{
    return $response->assertSuccessful()->getCookie(config('session.cookie'))->getValue();
}

/**
 * Laravel 13 renamed the CSRF middleware.
 */
function csrfMiddleware(): string
{
    return class_exists(PreventRequestForgery::class) ? PreventRequestForgery::class : ValidateCsrfToken::class;
}
