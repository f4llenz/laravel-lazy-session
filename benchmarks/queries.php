<?php

/*
 * Counts the queries of single requests with the `database` driver and with `lazy-database`.
 * Every request gets a new application, as it does under PHP-FPM. The clock is simulated.
 *
 * Usage: composer benchmark
 */

use F4llen\LazySession\LazySessionServiceProvider;
use F4llen\LazySession\Middleware\ReadOnlySession;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../vendor/autoload.php';

final class Visitor
{
    private ?string $cookie = null;

    public function __construct(private string $driver, private string $database) {}

    /** @return array{queries: int, writes: int} */
    public function send(string $method, string $uri): array
    {
        $app = $this->application();
        $cookieName = config('session.cookie');
        $count = ['queries' => 0, 'writes' => 0];

        DB::connection()->beforeExecuting(function (string $query) use (&$count): void {
            $count['queries']++;
            $count['writes'] += (int) ! str_starts_with($query, 'select');
        });

        $cookies = $this->cookie === null ? [] : [
            $cookieName => encrypt(CookieValuePrefix::create($cookieName, app('encrypter')->getKey()).$this->cookie, false),
        ];
        $response = $app->make(Kernel::class)->handle(Request::create($uri, $method, cookies: $cookies));

        if (! $response->isSuccessful()) {
            throw new RuntimeException("$method $uri returned {$response->getStatusCode()}.");
        }

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $cookieName) {
                $this->cookie = CookieValuePrefix::remove(decrypt($cookie->getValue(), false));
            }
        }

        return $count;
    }

    public function createTables(): void
    {
        $this->application();

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email');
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
        User::forceCreate(['email' => 'user@example.com', 'password' => 'secret']);
    }

    private function application(): Illuminate\Foundation\Application
    {
        $app = Application::create(options: ['extra' => ['providers' => [LazySessionServiceProvider::class]]]);

        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'app.debug' => true,
            'auth.providers.users.model' => User::class,
            'database.default' => 'benchmark',
            'database.connections.benchmark' => ['driver' => 'sqlite', 'database' => $this->database],
            'session.driver' => $this->driver,
            'session.lifetime' => 120,
            'session.lottery' => [0, 100],
        ]);

        $csrf = class_exists(PreventRequestForgery::class) ? PreventRequestForgery::class : ValidateCsrfToken::class;

        Route::middleware('web')->withoutMiddleware($csrf)->group(function (): void {
            Route::get('page/{number}', fn () => 'ok');
            Route::post('poll', fn () => 'ok');
            Route::post('poll-as-user', fn () => (string) auth()->id());
            Route::post('login', fn () => tap('ok', fn () => auth()->loginUsingId(1)));
            Route::post('change', fn () => tap('ok', fn () => session()->increment('count')));

            // The stock setup has no read-only middleware, so there the beacon is a normal route.
            $beacon = Route::post('beacon', fn () => 'ok');

            if ($this->driver === 'lazy-database') {
                $beacon->withoutMiddleware(StartSession::class)->middleware(ReadOnlySession::class);
            }
        });

        return $app;
    }
}

/** @return array<string, array{requests: int, queries: int, writes: int}> */
function measure(string $driver): array
{
    $database = tempnam(sys_get_temp_dir(), 'lazy-session-');
    Carbon::setTestNow(Carbon::createFromTimestamp(1_800_000_000));
    $results = [];

    $record = function (string $scenario, array ...$counts) use (&$results): void {
        $results[$scenario] = [
            'requests' => count($counts),
            'queries' => array_sum(array_column($counts, 'queries')),
            'writes' => array_sum(array_column($counts, 'writes')),
        ];
    };
    $poll = function (Visitor $visitor, string $uri): array {
        Carbon::setTestNow(Carbon::now()->addSeconds(30));

        return $visitor->send('POST', $uri);
    };

    try {
        (new Visitor($driver, $database))->createTables();

        $guest = new Visitor($driver, $database);
        $record('First page of a new visitor', $guest->send('GET', 'page/1'));
        $record('Page with a new URL', $guest->send('GET', 'page/2'));
        $record('Same page again', $guest->send('GET', 'page/2'));
        $record('Poll, guest', $guest->send('POST', 'poll'));
        $record('Request that changes the session', $guest->send('POST', 'change'));
        $record('Beacon (read-only middleware)', $guest->send('POST', 'beacon'));
        $record('Guest polls every 30 s for 10 min', ...array_map(fn () => $poll($guest, 'poll'), range(1, 20)));

        $user = new Visitor($driver, $database);
        $user->send('POST', 'login');
        $record('Poll, signed-in user', $user->send('POST', 'poll-as-user'));
        $record('User polls every 30 s for 10 min', ...array_map(fn () => $poll($user, 'poll-as-user'), range(1, 20)));
    } finally {
        unlink($database);
    }

    return $results;
}

$stock = measure('database');
$lazy = measure('lazy-database');

echo 'PHP '.PHP_VERSION.', Laravel '.Illuminate\Foundation\Application::VERSION.', SQLite'.PHP_EOL.PHP_EOL;
echo '| Requests | `database`: queries (writes) | `lazy-database`: queries (writes) |'.PHP_EOL;
echo '|---|---|---|'.PHP_EOL;

foreach ($stock as $scenario => $count) {
    echo "| $scenario | {$count['queries']} ({$count['writes']}) | {$lazy[$scenario]['queries']} ({$lazy[$scenario]['writes']}) |".PHP_EOL;
}
