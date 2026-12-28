<?php

use F4llen\LazySession\Middleware\ReadOnlySession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware('web')->group(function () {
        Route::post('start', fn () => tap('ok', fn () => session()->flash('status', 'saved')))->withoutMiddleware(csrfMiddleware());
        Route::post('login', fn () => tap('in', fn () => auth()->login(createUser())))->withoutMiddleware(csrfMiddleware());

        Route::withoutMiddleware(StartSession::class)->middleware(ReadOnlySession::class)->group(function () {
            Route::post('beacon', function () {
                session()->put('value', 'lost');

                return session('status').'|'.auth()->id();
            });
            Route::get('beacon', fn () => 'ok');
            Route::post('blocking-beacon', fn () => 'ok')->block();
        });
    });

    // The CSRF middleware skips its check in unit tests.
    $this->app['env'] = 'production';
});

it('reads the session but never writes it', function (string $driver) {
    config(['session.driver' => $driver]);
    $id = sessionIdFrom($this->visit('POST', 'start'));
    $row = sessionRow($id);
    $this->travel(1)->hours();

    $statements = sessionStatements(function () use ($id) {
        $this->visit('POST', 'beacon', $id, ['HTTP_X_CSRF_TOKEN' => sessionData($id)['_token']])->assertContent('saved|');
    });

    expect(array_unique($statements))->toBe(['select'])
        ->and(sessionRow($id))->toEqual($row);
})->with(['lazy-database', 'database']);

it('starts the session before the CSRF check', function () {
    $id = sessionIdFrom($this->visit('POST', 'start'));

    $this->visit('POST', 'beacon', $id, ['HTTP_X_CSRF_TOKEN' => 'wrong'])->assertStatus(419);
});

it('knows the signed-in user', function () {
    $id = sessionIdFrom($this->visit('POST', 'login'));

    $this->visit('POST', 'beacon', $id, ['HTTP_X_CSRF_TOKEN' => sessionData($id)['_token']])->assertContent('|1');
});

it('sends no session or CSRF cookie', function () {
    $id = sessionIdFrom($this->visit('POST', 'start'));

    $this->visit('GET', 'beacon', $id)->assertOk()
        ->assertCookieMissing(config('session.cookie'))
        ->assertCookieMissing('XSRF-TOKEN');
});

it('does not create a session for a new visitor', function () {
    $this->visit('GET', 'beacon')->assertOk();

    expect(DB::table('sessions')->count())->toBe(0);
});

it('supports session blocking', function () {
    config(['cache.default' => 'array']);
    $id = sessionIdFrom($this->visit('POST', 'start'));

    $this->visit('POST', 'blocking-beacon', $id, ['HTTP_X_CSRF_TOKEN' => sessionData($id)['_token']])->assertOk();
});
