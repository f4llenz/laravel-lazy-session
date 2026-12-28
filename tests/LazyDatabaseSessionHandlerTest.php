<?php

use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

it('does not write an unchanged session before the touch interval has passed', function () {
    $id = storeSession('data', secondsAgo: 299);
    $handler = lazyHandler(touchInterval: 300);

    $statements = sessionStatements(fn () => $handler->write($id, $handler->read($id)));

    expect($statements)->toBe(['select'])
        ->and(sessionRow($id)->last_activity)->toEqual(now()->getTimestamp() - 299);
});

it('refreshes only last_activity when the touch interval has passed', function () {
    $id = storeSession('data', secondsAgo: 300);
    $handler = lazyHandler(touchInterval: 300);

    $statements = sessionStatements(function () use ($handler, $id) {
        $handler->write($id, $handler->read($id));
        $handler->write($id, 'data');
    });

    expect($statements)->toBe(['select', 'update last_activity'])
        ->and(sessionRow($id)->last_activity)->toEqual(now()->getTimestamp());
});

it('does not overwrite newer data when it refreshes last_activity', function () {
    $id = storeSession('old', secondsAgo: 300);
    $slow = lazyHandler();
    $data = $slow->read($id);

    $fast = lazyHandler();
    $fast->read($id);
    $fast->write($id, 'new');

    expect(sessionStatements(fn () => $slow->write($id, $data)))->toBe(['update last_activity'])
        ->and(lazyHandler()->read($id))->toBe('new');
});

it('refreshes last_activity on every write with an interval of 0', function () {
    $id = storeSession('data');
    $handler = lazyHandler(touchInterval: 0);

    expect(sessionStatements(fn () => $handler->write($id, $handler->read($id))))->toBe(['select', 'update last_activity']);
});

it('caps the touch interval at half the session lifetime', function (int $lifetime, int $touchInterval, int $expected) {
    $handler = lazyHandler($lifetime, $touchInterval);

    $before = storeSession('data', secondsAgo: $expected - 1);
    $after = storeSession('data', secondsAgo: $expected);

    expect(sessionStatements(fn () => $handler->write($before, $handler->read($before))))->toBe(['select'])
        ->and(sessionStatements(fn () => $handler->write($after, $handler->read($after))))->toBe(['select', 'update last_activity']);
})->with([
    'long lifetime' => [120, 300, 300],
    'exactly twice the interval' => [10, 300, 300],
    'short lifetime' => [5, 300, 150],
    'one minute' => [1, 300, 30],
]);

it('writes changed data at once', function () {
    $id = storeSession('data');
    $handler = lazyHandler();

    $statements = sessionStatements(function () use ($handler, $id) {
        $handler->read($id);
        $handler->write($id, 'changed');
    });

    expect($statements)->toBe(['select', FULL_UPDATE])
        ->and(lazyHandler()->read($id))->toBe('changed');
});

it('compares a second write in one request with the first', function () {
    $id = storeSession('data');
    $handler = lazyHandler();
    $handler->read($id);

    $statements = sessionStatements(function () use ($handler, $id) {
        $handler->write($id, 'changed');
        $handler->write($id, 'changed');
        $handler->write($id, 'data');
    });

    expect($statements)->toBe([FULL_UPDATE, FULL_UPDATE])
        ->and(lazyHandler()->read($id))->toBe('data');
});

it('replaces the data of an expired session', function () {
    $id = storeSession('expired', secondsAgo: 121 * 60);
    $handler = lazyHandler();

    expect($handler->read($id))->toBe('');

    $handler->write($id, 'expired');

    expect(lazyHandler()->read($id))->toBe('expired');
});

it('inserts a new session without a second read', function () {
    $id = Str::random(40);
    $handler = lazyHandler();

    $statements = sessionStatements(function () use ($handler, $id) {
        expect($handler->read($id))->toBe('');
        $handler->write($id, 'data');
    });

    expect($statements)->toBe(['select', 'insert'])
        ->and(lazyHandler()->read($id))->toBe('data');
});

it('reads the row again when the store says that the session does not exist', function () {
    $id = storeSession('data');
    $handler = lazyHandler();
    $handler->read($id);
    $handler->setExists(false);

    expect(sessionStatements(fn () => $handler->write($id, 'data')))->toBe(['select'])
        ->and(lazyHandler()->read($id))->toBe('data');
});

it('updates a new session that another request inserted first', function () {
    $id = Str::random(40);
    $slow = lazyHandler();
    $slow->read($id);

    $fast = lazyHandler();
    $fast->read($id);
    $fast->write($id, 'first');

    $slow->write($id, 'second');

    expect(DB::table('sessions')->count())->toBe(1)
        ->and(lazyHandler()->read($id))->toBe('second');
});

it('does not bring back a session that another request deleted', function (int $secondsAgo) {
    $id = storeSession('data', $secondsAgo);
    $slow = lazyHandler();
    $data = $slow->read($id);

    lazyHandler()->destroy($id);
    $slow->write($id, $data);

    expect(sessionRow($id))->toBeNull();
})->with([0, 300]);

it('writes a changed column at once, without the payload', function (string $column, Closure $change) {
    $id = storeSession('data');
    $handler = lazyHandler();
    $data = $handler->read($id);
    $change();

    expect(sessionStatements(fn () => $handler->write($id, $data)))
        ->toBe(['update '.collect([$column, 'last_activity'])->sort()->implode(',')]);

    expect(sessionStatements(fn () => $handler->write($id, $data)))->toBe([]);
})->with([
    'IP address' => ['ip_address', fn () => app()->instance('request', Request::create('/', server: ['REMOTE_ADDR' => '192.0.2.1']))],
    'user agent' => ['user_agent', fn () => app()->instance('request', Request::create('/', server: ['HTTP_USER_AGENT' => 'Other']))],
    'user ID' => ['user_id', fn () => auth()->setUser(createUser())],
]);

it('does not write a user ID that did not change', function () {
    auth()->setUser(createUser());
    $id = storeSession('data');
    $handler = lazyHandler();

    expect(sessionStatements(fn () => $handler->write($id, $handler->read($id))))->toBe(['select'])
        ->and(sessionRow($id)->user_id)->toEqual(1);
});

it('garbage collects by last_activity', function () {
    $expired = storeSession('data', secondsAgo: 7200);
    $active = storeSession('data', secondsAgo: 7199);

    expect(lazyHandler()->gc(7200))->toBe(1)
        ->and(sessionRow($expired))->toBeNull()
        ->and(sessionRow($active))->not->toBeNull();
});

it('reads a session when the connection returns rows as arrays', function () {
    $id = storeSession('data');
    Event::listen(StatementPrepared::class, fn ($event) => $event->statement->setFetchMode(PDO::FETCH_ASSOC));
    $handler = lazyHandler();

    expect($handler->read($id))->toBe('data')
        ->and(sessionStatements(fn () => $handler->write($id, 'data')))->toBe([]);
});
