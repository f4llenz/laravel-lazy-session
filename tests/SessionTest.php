<?php

use F4llen\LazySession\LazyDatabaseSessionHandler;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;

beforeEach(function () {
    Route::middleware('web')->group(function () {
        Route::get('page', fn () => 'page');
        Route::get('other-page', fn () => url()->previous());
        Route::post('poll', fn () => 'polled')->withoutMiddleware(csrfMiddleware());
        Route::post('put/{value}', fn (string $value) => session()->put('value', $value))->withoutMiddleware(csrfMiddleware());
        Route::post('during', fn () => ($this->during)())->withoutMiddleware(csrfMiddleware());
        Route::post('flash', fn () => session()->flash('status', 'saved'))->withoutMiddleware(csrfMiddleware());
        Route::post('status', fn () => session('status', 'none'))->withoutMiddleware(csrfMiddleware());
        Route::post('login', fn () => tap('in', fn () => auth()->login(createUser())))->withoutMiddleware(csrfMiddleware());
        Route::post('remember', fn () => tap('in', fn () => auth()->login(createUser(), remember: true)))->withoutMiddleware(csrfMiddleware());
        Route::post('user', fn () => (string) auth()->id())->withoutMiddleware(csrfMiddleware());
        Route::post('logout', function () {
            auth()->logout();
            session()->invalidate();
            session()->regenerateToken();
        })->withoutMiddleware(csrfMiddleware());
        Route::post('regenerate/{destroy}', fn (bool $destroy) => tap('ok', fn () => session()->regenerate($destroy)))->withoutMiddleware(csrfMiddleware());
    });
});

function newSession(): string
{
    return sessionIdFrom(test()->visit('POST', 'poll'));
}

it('registers the driver with the settings of the database driver', function () {
    config(['session.table' => 'other_sessions', 'session.connection' => null]);

    expect(Session::driver('lazy-database')->getHandler())->toBeInstanceOf(LazyDatabaseSessionHandler::class)
        ->and(sessionTable(Session::driver('lazy-database')->getHandler()))->toBe('other_sessions');
});

it('can take the place of the database driver', function () {
    Session::extend('database', fn ($app) => $app['session']->driver('lazy-database')->getHandler());

    expect(Session::driver('database')->getHandler())->toBeInstanceOf(LazyDatabaseSessionHandler::class);
});

it('reads the touch interval from the session config', function () {
    config(['session.touch_interval' => 60]);
    $id = newSession();

    $this->travel(59)->seconds();
    expect(sessionStatements(fn () => $this->visit('POST', 'poll', $id)))->toBe(['select']);

    $this->travel(1)->seconds();
    expect(sessionStatements(fn () => $this->visit('POST', 'poll', $id)))->toBe(['select', 'update last_activity']);
});

it('creates a session for a new visitor', function () {
    $statements = sessionStatements(function () use (&$id) {
        $id = newSession();
    });

    expect($statements)->toBe(['select', 'insert'])
        ->and(sessionData($id))->toHaveKey('_token');
});

it('keeps the ID and data of an unchanged session', function () {
    $id = newSession();
    $data = sessionData($id);

    $statements = sessionStatements(function () use ($id) {
        expect(sessionIdFrom($this->visit('POST', 'poll', $id)))->toBe($id);
    });

    expect($statements)->toBe(['select'])
        ->and(sessionData($id))->toBe($data);
});

it('writes a changed value at once', function () {
    $id = newSession();

    expect(sessionStatements(fn () => $this->visit('POST', 'put/a', $id)))->toBe(['select', FULL_UPDATE])
        ->and(sessionStatements(fn () => $this->visit('POST', 'put/a', $id)))->toBe(['select'])
        ->and(sessionData($id)['value'])->toBe('a');
});

it('ages flash data', function () {
    $id = newSession();

    expect(sessionStatements(fn () => $this->visit('POST', 'flash', $id)))->toBe(['select', FULL_UPDATE]);

    $statements = sessionStatements(fn () => $this->visit('POST', 'status', $id)->assertContent('saved'));
    expect($statements)->toBe(['select', FULL_UPDATE]);

    $statements = sessionStatements(fn () => $this->visit('POST', 'status', $id)->assertContent('none'));
    expect($statements)->toBe(['select']);
});

it('remembers the previous URL', function () {
    $id = newSession();

    expect(sessionStatements(fn () => $this->visit('GET', 'page', $id)))->toBe(['select', FULL_UPDATE])
        ->and(sessionStatements(fn () => $this->visit('GET', 'page', $id)))->toBe(['select']);

    $this->visit('GET', 'other-page', $id)->assertContent(url('page'));
});

it('logs in and out', function () {
    $guest = newSession();
    $user = sessionIdFrom($this->visit('POST', 'login', $guest));

    expect($user)->not->toBe($guest)
        ->and(sessionRow($guest))->toBeNull()
        ->and(sessionRow($user)->user_id)->toEqual(1);

    expect(sessionStatements(fn () => $this->visit('POST', 'user', $user)->assertContent('1')))->toBe(['select']);

    $after = sessionIdFrom($this->visit('POST', 'logout', $user));

    expect($after)->not->toBe($user)
        ->and(sessionRow($user))->toBeNull()
        ->and(sessionRow($after)->user_id)->toBeNull();

    $this->visit('POST', 'user', $user)->assertContent('');
});

it('keeps the guest data when saving the session signs in a remembered user', function () {
    $response = $this->visit('POST', 'remember');
    $recaller = auth()->guard()->getRecallerName();
    $cookies = [$recaller => $response->getCookie($recaller)->getValue()];
    $id = newSession();
    $this->visit('POST', 'put/draft', $id);

    $response = $this->visit('POST', 'poll', $id, cookies: $cookies);

    expect(sessionIdFrom($response))->toBe($id)
        ->and(sessionData($id)['value'])->toBe('draft');
});

it('stores the data under a regenerated ID', function (int $destroy) {
    $old = newSession();
    $this->visit('POST', 'put/a', $old);

    $new = sessionIdFrom($this->visit('POST', "regenerate/$destroy", $old));

    expect($new)->not->toBe($old)
        ->and(sessionData($new)['value'])->toBe('a')
        ->and(sessionRow($old) === null)->toBe((bool) $destroy);
})->with([0, 1]);

it('does not overwrite newer data in a request that changed nothing', function (int $age) {
    $id = newSession();
    $this->travel($age)->seconds();

    $this->during = function () use ($id) {
        $this->during = null;
        saveInOtherRequest($id, 'newer');
    };
    $this->visit('POST', 'during', $id);

    expect(sessionData($id)['value'])->toBe('newer');
})->with(['recent session' => 0, 'session due for a refresh' => 300]);

it('still lets the last of two changes win', function () {
    $id = newSession();

    $this->during = function () use ($id) {
        saveInOtherRequest($id, 'newer');
        session()->put('other', 'changed');
    };
    $this->visit('POST', 'during', $id);

    expect(sessionData($id))->toHaveKey('other', 'changed')->not->toHaveKey('value');
});

it('keeps an active user signed in with a short lifetime', function () {
    config(['session.lifetime' => 2, 'session.lottery' => [1, 1]]);
    $id = sessionIdFrom($this->visit('POST', 'login'));

    foreach (range(1, 10) as $request) {
        $this->travel(59)->seconds();
        $this->visit('POST', 'user', $id)->assertContent('1');
    }
});

it('can expire a session up to one touch interval early', function () {
    config(['session.lifetime' => 10, 'session.touch_interval' => 60]);
    $id = sessionIdFrom($this->visit('POST', 'login'));

    $this->travel(59)->seconds();
    $this->visit('POST', 'user', $id)->assertContent('1');

    $this->travel(600 - 59)->seconds();
    $this->visit('POST', 'user', $id)->assertContent('1');

    $this->travel(601)->seconds();
    $this->visit('POST', 'user', $id)->assertContent('');
});

it('supports encrypted sessions', function () {
    config(['session.encrypt' => true]);
    $id = newSession();
    $payload = sessionRow($id)->payload;

    expect(sessionStatements(fn () => $this->visit('POST', 'poll', $id)))->toBe(['select'])
        ->and(sessionRow($id)->payload)->toBe($payload)
        ->and(sessionStatements(fn () => $this->visit('POST', 'put/secret', $id)))->toBe(['select', FULL_UPDATE])
        ->and(base64_decode(sessionRow($id)->payload))->not->toContain('secret')
        ->and(unserialize(decrypt(base64_decode(sessionRow($id)->payload)))['value'])->toBe('secret');
});

it('does not encrypt an unchanged session again after a key rotation', function () {
    config(['session.encrypt' => true]);
    $id = newSession();
    $payload = sessionRow($id)->payload;

    config(['app.previous_keys' => [config('app.key')], 'app.key' => 'base64:'.base64_encode(str_repeat('n', 32))]);
    $this->app->forgetInstance('encrypter');

    expect(sessionStatements(fn () => $this->visit('POST', 'poll', $id)))->toBe(['select'])
        ->and(sessionRow($id)->payload)->toBe($payload);
});

it('replaces an encrypted session that it cannot decrypt', function () {
    config(['session.encrypt' => true]);
    $id = storeSession('not encrypted');

    expect(sessionStatements(fn () => $this->visit('POST', 'poll', $id)))->toBe(['select', FULL_UPDATE])
        ->and(unserialize(decrypt(base64_decode(sessionRow($id)->payload))))->toHaveKey('_token');
});

it('supports JSON serialization', function () {
    config(['session.serialization' => 'json']);
    $id = newSession();
    $this->visit('POST', 'put/a', $id);

    expect(sessionStatements(fn () => $this->visit('POST', 'poll', $id)))->toBe(['select'])
        ->and(json_decode(base64_decode(sessionRow($id)->payload), true)['value'])->toBe('a');
});

it('shares its sessions with the database driver', function () {
    $id = newSession();
    config(['session.driver' => 'database']);
    $this->visit('POST', 'put/a', $id);

    expect(session()->getHandler())->toBeInstanceOf(DatabaseSessionHandler::class)
        ->not->toBeInstanceOf(LazyDatabaseSessionHandler::class);

    config(['session.driver' => 'lazy-database']);

    expect(sessionStatements(fn () => $this->visit('POST', 'put/a', $id)))->toBe(['select']);
});

function sessionTable(LazyDatabaseSessionHandler $handler): string
{
    return (fn () => $this->table)->call($handler);
}

/**
 * Change the session as a request does that starts and ends while the current one runs.
 */
function saveInOtherRequest(string $id, string $value): void
{
    $data = sessionData($id);
    $handler = lazyHandler();
    $handler->read($id);
    $handler->write($id, serialize([...$data, 'value' => $value]));
}
