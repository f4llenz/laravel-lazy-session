<?php

namespace F4llen\LazySession;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Arr;
use Stringable;

/**
 * The framework's database session handler without the needless writes.
 *
 * - Changed data: the full write of the framework's handler.
 * - Unchanged data, but another user, IP address or user agent: only those columns and `last_activity`.
 * - Nothing changed: only `last_activity`, and only when the stored value is `$touchInterval` seconds old.
 *
 * `read()` and `write()` follow `Illuminate\Session\DatabaseSessionHandler`,
 * copyright (c) Taylor Otwell, MIT license.
 */
class LazyDatabaseSessionHandler extends DatabaseSessionHandler
{
    public const DEFAULT_TOUCH_INTERVAL = 300;

    protected int $touchInterval;

    protected ?string $storedId = null;

    /**
     * The row as this handler last read or wrote it, or null when there was no usable row.
     *
     * @var array<string, mixed>|null
     */
    protected ?array $stored = null;

    /**
     * @param  string  $table
     * @param  int  $minutes
     * @param  int  $touchInterval  in seconds; capped at half the session lifetime
     * @param  Encrypter|null  $encrypter  required when the session store encrypts its data
     */
    public function __construct(
        ConnectionInterface $connection,
        $table,
        $minutes,
        ?Container $container = null,
        int $touchInterval = self::DEFAULT_TOUCH_INTERVAL,
        protected ?Encrypter $encrypter = null,
    ) {
        parent::__construct($connection, $table, $minutes, $container);

        $this->touchInterval = min($touchInterval, intdiv($minutes * 60, 2));
    }

    /**
     * {@inheritdoc}
     */
    public function read($sessionId): string|false
    {
        $session = $this->getQuery()->find($sessionId);

        $this->exists = $session !== null;
        $this->storedId = $sessionId;
        $this->stored = null;

        // The connection can be set to return rows as arrays.
        $session = (object) $session;

        if (! isset($session->payload) || $this->expired($session)) {
            return '';
        }

        $this->stored = (array) $session;

        return base64_decode($session->payload);
    }

    /**
     * {@inheritdoc}
     */
    public function write($sessionId, $data): bool
    {
        // This can sign in a remembered user, which deletes the row, so it must run before the checks below.
        $values = $this->getDefaultPayload($data);

        if (! $this->exists && ($sessionId !== $this->storedId || $this->stored !== null)) {
            $this->read($sessionId);
        }

        $stored = $sessionId === $this->storedId ? $this->stored : null;

        if ($stored !== null && $this->isSameData($data, base64_decode($stored['payload']))) {
            $values = $this->changedColumns($values, $stored);
        }

        if (! $this->exists) {
            $this->performInsert($sessionId, $values);
        } elseif ($values !== []) {
            $this->performUpdate($sessionId, $values);
        }

        $this->storedId = $sessionId;
        $this->stored = array_merge($stored ?? [], $values);

        return $this->exists = true;
    }

    /**
     * Encryption gives a different result each time, so encrypted data is compared decrypted.
     */
    protected function isSameData(string $data, string $storedData): bool
    {
        if ($data === $storedData || $this->encrypter === null) {
            return $data === $storedData;
        }

        try {
            return $this->encrypter->decrypt($data) === $this->encrypter->decrypt($storedData);
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * Get the columns to write for a session with unchanged data.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    protected function changedColumns(array $values, array $stored): array
    {
        $changed = array_filter(
            Arr::except($values, ['payload', 'last_activity']),
            fn ($value, $column) => ! $this->isSameValue($value, $stored[$column] ?? null),
            ARRAY_FILTER_USE_BOTH,
        );

        $age = $values['last_activity'] - $stored['last_activity'];

        if ($changed === [] && $age < $this->touchInterval) {
            return [];
        }

        return [...$changed, 'last_activity' => $values['last_activity']];
    }

    /**
     * The database can return a user ID as another type than the user provider does.
     */
    protected function isSameValue(mixed $value, mixed $stored): bool
    {
        if ($value === null || $stored === null) {
            return $value === $stored;
        }

        return (is_scalar($value) || $value instanceof Stringable) && (string) $value === (string) $stored;
    }
}
