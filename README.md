# Laravel Lazy Session

[![Latest Version on Packagist](https://img.shields.io/packagist/v/f4llenz/laravel-lazy-session.svg?style=flat-square)](https://packagist.org/packages/f4llenz/laravel-lazy-session)
[![GitHub Tests Action Status](https://github.com/f4llenz/laravel-lazy-session/actions/workflows/run-tests.yml/badge.svg)](https://github.com/f4llenz/laravel-lazy-session/actions?query=workflow%3Arun-tests+branch%3Amain)

A database session driver for Laravel that skips writes when the session did not change.

Laravel's `database` session driver writes the full session row at the end of every request, even when nothing changed. Polls, beacons and JSON requests still send an `UPDATE` with the full payload, and a request that changed nothing can overwrite what an overlapping request saved.

This package adds a `lazy-database` driver that writes only what changed, plus a middleware for routes that read the session without saving it.

## Installation

You need PHP 8.2 or higher, Laravel 12 or 13, and Laravel's `sessions` table.

Install the package with Composer:

```bash
composer require f4llenz/laravel-lazy-session
```

Set the driver in `.env`:

```dotenv
SESSION_DRIVER=lazy-database
```

The driver uses the same table and `config/session.php` settings as `database`. You can switch in either direction without signing users out.

## How it works

| At the end of the request | `database` writes | `lazy-database` writes |
|---|---|---|
| The session data changed | the full row | the full row |
| Only the user ID, IP address or user agent changed | the full row | the changed columns and `last_activity` |
| Nothing changed | the full row | nothing, or only `last_activity` once per touch interval |

## Usage

### Touch interval

An unchanged session still needs a fresh `last_activity` timestamp, or it will expire. By default, the driver updates `last_activity` once it is 300 seconds old and leaves the payload alone.

To change this, add `touch_interval` (in seconds) to `config/session.php`:

```php
'touch_interval' => 300,
```

The driver caps this value at half the session lifetime. With `0`, it updates `last_activity` on every request while still leaving an unchanged payload alone.

### Read-only session

For routes that read the session without changing it, such as beacons or polling endpoints, replace `StartSession` with `ReadOnlySession`:

```php
use F4llen\LazySession\Middleware\ReadOnlySession;
use Illuminate\Session\Middleware\StartSession;

Route::post('/beacon', BeaconController::class)
    ->withoutMiddleware(StartSession::class)
    ->middleware(ReadOnlySession::class);
```

Authentication and CSRF checks work as usual, and flash data stays available for the next normal request. The response sends no session cookie and no `XSRF-TOKEN` cookie, and the request does not keep the session alive. This middleware works with every session driver.

Remove `StartSession` as shown, or Laravel will still save the session. The middleware skips only the automatic save: a call to `session()->save()` still writes, and expired sessions are still cleaned up. Do not sign users in or out, or regenerate the session, on a route using this middleware. The new session will not be saved, and actions that destroy the old session (such as login or `invalidate()`) delete it right away. A "remember me" cookie can also sign a user in as soon as the route checks who the user is, so keep `StartSession` on routes where that can happen to a guest session you need.

## Queries per request

| Requests | `database`: queries (writes) | `lazy-database`: queries (writes) |
|---|---|---|
| Page with a new URL | 2 (1) | 2 (1) |
| Same page again | 2 (1) | 1 (0) |
| Poll, signed-in user | 3 (1) | 2 (0) |
| Beacon (read-only middleware) | 2 (1) | 1 (0) |
| User polls every 30 s for 10 min | 60 (20) | 42 (2) |

Measured with PHP 8.4.23, Laravel 13.49.0 and SQLite. `composer benchmark` runs [the script](benchmarks/queries.php) for the full table. It sends each request to a new application with minimal routes, counts all queries, and simulates the clock. The third query of a signed-in user loads the user. The beacon row compares the normal middleware with `ReadOnlySession`, which saves the same write with the `database` driver. These are query counts, not response times.

## What changes for your app

Laravel declined this behavior for the framework twice, in [#29410](https://github.com/laravel/framework/pull/29410) and [#63178](https://github.com/laravel/framework/pull/63178). In the second pull request, Taylor Otwell wrote: "I feel like we tried this once and it had breaking implications that weren't worth it."

Switching changes a few behaviors, so check these points first:

- `last_activity` can be late by up to the touch interval. A "who is online" list reading that column needs a window longer than the interval; checking the last minute will miss active users. The `user_id`, `ip_address` and `user_agent` columns are still written right away when they change.
- An idle session can expire early by up to the touch interval. With the defaults, a session expires after 115 to 120 idle minutes, not 120.
- Code that checks for the driver name `database` does not see `lazy-database`. Laravel Jetstream does this, so its browser sessions list stays empty and "log out other browser sessions" does not delete the rows. If you use a package like that, keep `SESSION_DRIVER=database` and replace the driver in a service provider's `boot` method:

  ```php
  use Illuminate\Support\Facades\Session;

  Session::extend('database', fn ($app) => $app['session']->driver('lazy-database')->getHandler());
  ```

- Encrypted sessions keep their old key longer. After rotating `APP_KEY`, an unchanged session is not encrypted again, so keep the old key in `APP_PREVIOUS_KEYS` for as long as you want those sessions to stay valid.

## What it does not solve

- Two overlapping requests that both change the session still conflict: the last one wins, as with the `database` driver. Use [session blocking](https://laravel.com/docs/session#session-blocking) on those routes.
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
