# Laravel Lazy Session

[![Latest Version on Packagist](https://img.shields.io/packagist/v/f4llenz/laravel-lazy-session.svg?style=flat-square)](https://packagist.org/packages/f4llenz/laravel-lazy-session)
[![GitHub Tests Action Status](https://github.com/f4llenz/laravel-lazy-session/actions/workflows/run-tests.yml/badge.svg)](https://github.com/f4llenz/laravel-lazy-session/actions?query=workflow%3Arun-tests+branch%3Amain)

A database session driver for Laravel that does not write unchanged sessions.

## The problem

Laravel's `database` session driver writes the session at the end of every request, even when nothing changed. This has two costs:

- Each poll, beacon or JSON request sends an `UPDATE` with the full session payload.
- When two requests overlap, a request that changed nothing can overwrite what the other one saved.

This package adds a `lazy-database` driver:

| At the end of the request | `database` writes | `lazy-database` writes |
|---|---|---|
| The session data changed | the full row | the full row |
| Only the user ID, IP address or user agent changed | the full row | that column and `last_activity` |
| Nothing changed | the full row | nothing, or only `last_activity` once per touch interval |

## Installation

You need PHP 8.2 or higher, Laravel 12 or 13, and Laravel's `sessions` table.

```bash
composer require f4llenz/laravel-lazy-session
```

Set the driver in `.env`:

```dotenv
SESSION_DRIVER=lazy-database
```

The driver uses the same table and the same `config/session.php` settings as `database`. You can switch in both directions without signing users out.

## Usage

### Touch interval

An unchanged session still needs a fresh `last_activity`, or it would expire. By default the driver updates that column when it is 300 seconds old. To change this, add a key to `config/session.php`:

```php
'touch_interval' => 300,
```

The driver never uses more than half the session lifetime. With `0`, it updates `last_activity` on every request, but still leaves the payload alone.

### Read-only session

Use this middleware on a route that reads the session but must never save it, such as a beacon or a polling route:

```php
use F4llen\LazySession\Middleware\ReadOnlySession;
use Illuminate\Session\Middleware\StartSession;

Route::post('/beacon', BeaconController::class)
    ->withoutMiddleware(StartSession::class)
    ->middleware(ReadOnlySession::class);
```

Authentication and the CSRF check work as usual. Flash data stays for the next normal request. The response has no session cookie, and the request does not keep the session alive. The middleware works with every session driver.

Remove `StartSession` as shown, or the session is still saved. Do not sign users in or out, or regenerate the session, on such a route: Laravel deletes the old session at once, and the new one would not be saved.

## Queries per request

| Requests | `database`: queries (writes) | `lazy-database`: queries (writes) |
|---|---|---|
| First page of a new visitor | 3 (1) | 2 (1) |
| Page with a new URL | 2 (1) | 2 (1) |
| Same page again | 2 (1) | 1 (0) |
| Poll, guest | 2 (1) | 1 (0) |
| Request that changes the session | 2 (1) | 2 (1) |
| Beacon (read-only middleware) | 2 (1) | 1 (0) |
| Guest polls every 30 s for 10 min | 40 (20) | 22 (2) |
| Poll, signed-in user | 3 (1) | 2 (0) |
| User polls every 30 s for 10 min | 60 (20) | 42 (2) |

Measured with PHP 8.4.23, Laravel 13.49.0 and SQLite. `composer benchmark` runs [the script](benchmarks/queries.php) again. It sends each request to a new application with minimal routes, counts all queries, and simulates the clock. The third query of a signed-in user loads the user. These are query counts, not response times.

## What changes for your app

Laravel declined this behavior for the framework twice, in [#29410](https://github.com/laravel/framework/pull/29410) and [#63178](https://github.com/laravel/framework/pull/63178). Taylor Otwell's reason in the second: "I feel like we tried this once and it had breaking implications that weren't worth it." The behavior does change, so check these points before you switch:

- **`last_activity` can be late** by up to the touch interval. A "who is online" list that reads this column needs a window longer than the interval. A list of users active in the last minute will miss users. The `user_id`, `ip_address` and `user_agent` columns are never late.
- **An idle session can expire early** by up to the touch interval. With the defaults, a session ends after 115 to 120 idle minutes, not exactly 120.
- **Code that checks for the driver name `database` does not see this driver.** Laravel Jetstream does this: its browser sessions list stays empty, and "log out other browser sessions" does not delete the rows. If you use such a package, keep `SESSION_DRIVER=database` and replace the driver itself in a service provider's `boot` method:

  ```php
  Session::extend('database', fn ($app) => $app['session']->driver('lazy-database')->getHandler());
  ```

- **Encrypted sessions keep their old key longer.** After you rotate `APP_KEY`, an unchanged session is not encrypted again. Keep the old key in `APP_PREVIOUS_KEYS` for as long as you want those sessions to work.

## What it does not solve

- Two overlapping requests that both change the session still conflict: the last one wins, as with the `database` driver. Use [session blocking](https://laravel.com/docs/session#session-blocking) for those routes.
- A page with a new URL still writes, because Laravel stores the previous URL in the session.
- Every request still reads the session.
- Other drivers, such as `redis` and `file`, do not change.

## Testing

```bash
composer test
```

The tests use SQLite in memory. To use another database, set Laravel's `DB_*` variables. The tests drop the `users` and `sessions` tables, so use an empty database:

```bash
DB_CONNECTION=mysql DB_DATABASE=testing DB_USERNAME=root DB_PASSWORD=password composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Credits

- [F4llen](https://github.com/f4llenz)
- [Laravel](https://github.com/laravel/framework): the handler follows its `DatabaseSessionHandler`

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
