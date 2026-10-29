<?php

namespace ProviderSimulator;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Durable SQLite ledger for simulated provider side effects.
 *
 * Writes use WAL mode and a busy timeout so concurrent FrankenPHP workers can
 * commit without sharing the application database.
 */
final class Ledger
{
    private PDO $pdo;

    /**
     * Open or create the ledger database.
     */
    public function __construct(string $path)
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('The simulator ledger directory could not be created.');
        }

        $this->pdo = new PDO('sqlite:'.$path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode=WAL');
        $this->pdo->exec('PRAGMA busy_timeout=5000');
        $this->pdo->exec('PRAGMA foreign_keys=ON');
        $this->migrate();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findCharge(string $idempotencyKey): ?array
    {
        return $this->findOne('charges', $idempotencyKey);
    }

    /**
     * Persist a payment once. A repeated key returns the original charge.
     *
     * @return array{row: array<string, mixed>, created: bool}
     */
    public function charge(string $idempotencyKey, int $amountCents, string $currency): array
    {
        return $this->insertOnce(
            'charges',
            $idempotencyKey,
            'pay_',
            [
                'amount_cents' => $amountCents,
                'currency' => $currency,
                'status' => 'succeeded',
            ],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findShipment(string $idempotencyKey): ?array
    {
        return $this->findOne('shipments', $idempotencyKey);
    }

    /**
     * Persist a shipment once. A repeated key returns the original shipment.
     *
     * @return array{row: array<string, mixed>, created: bool}
     */
    public function shipment(string $idempotencyKey, string $orderId): array
    {
        return $this->insertOnce(
            'shipments',
            $idempotencyKey,
            'shp_',
            [
                'order_id' => $orderId,
                'status' => 'created',
            ],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findNotification(string $idempotencyKey): ?array
    {
        return $this->findOne('notifications', $idempotencyKey);
    }

    /**
     * Persist a notification once. A repeated key returns the original row.
     *
     * @return array{row: array<string, mixed>, created: bool}
     */
    public function notification(string $idempotencyKey, string $orderId): array
    {
        return $this->insertOnce(
            'notifications',
            $idempotencyKey,
            'ntf_',
            [
                'order_id' => $orderId,
                'status' => 'sent',
            ],
        );
    }

    /**
     * Store a shipping quote. Quotes are not idempotent; each call is a new offer.
     *
     * @return array<string, mixed>
     */
    public function quote(int $amountCents, string $currency): array
    {
        $id = 'quo_'.bin2hex(random_bytes(8));
        $statement = $this->pdo->prepare(
            'insert into quotes (id, amount_cents, currency, created_at) values (:id, :amount_cents, :currency, :created_at)',
        );
        $statement->execute([
            'id' => $id,
            'amount_cents' => $amountCents,
            'currency' => $currency,
            'created_at' => gmdate('c'),
        ]);

        $row = $this->pdo->query('select * from quotes where id = '.$this->pdo->quote($id))->fetch();

        if (! is_array($row)) {
            throw new RuntimeException('The shipping quote could not be read after it was stored.');
        }

        return $row;
    }

    /**
     * Modes the ledger will store. Anything else is treated as normal.
     *
     * @var list<string>
     */
    public const MODES = [
        'normal',
        'slow',
        'unavailable',
        'rate_limited',
        'fail_first',
        'malformed',
        'response_lost',
    ];

    /**
     * Read one provider mode. Unknown providers return normal behavior.
     */
    public function mode(string $provider): string
    {
        $value = $this->setting($provider.'.mode');

        return in_array($value, self::MODES, true) ? $value : 'normal';
    }

    /**
     * Read how many fail-first responses are still owed.
     */
    public function failRemaining(string $provider): int
    {
        $value = $this->setting($provider.'.fail_remaining');

        if ($value === null || ! ctype_digit($value)) {
            return 0;
        }

        return (int) $value;
    }

    /**
     * Consume one fail-first failure. Returns false when none remain.
     */
    public function takeFailure(string $provider): bool
    {
        $this->pdo->exec('BEGIN IMMEDIATE');

        try {
            $remaining = $this->failRemaining($provider);

            if ($remaining <= 0) {
                $this->pdo->exec('COMMIT');

                return false;
            }

            $this->putSetting($provider.'.fail_remaining', (string) ($remaining - 1));
            $this->pdo->exec('COMMIT');

            return true;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }

            throw $exception;
        }
    }

    /**
     * Read the malformed response shape. The default is invalid JSON.
     */
    public function malformedKind(string $provider): string
    {
        return $this->setting($provider.'.malformed_kind') === 'missing_fields'
            ? 'missing_fields'
            : 'invalid_json';
    }

    /**
     * Read the Retry-After delay, in seconds, for rate-limited mode.
     */
    public function retryAfterSeconds(string $provider): int
    {
        $value = $this->setting($provider.'.retry_after_seconds');

        if ($value === null || ! ctype_digit($value)) {
            return 30;
        }

        return max(1, min(120, (int) $value));
    }

    /**
     * Read the slow-mode delay for a provider.
     */
    public function delayMilliseconds(string $provider): int
    {
        $value = $this->setting($provider.'.delay_ms');

        if ($value === null || ! ctype_digit($value)) {
            return 5000;
        }

        return (int) $value;
    }

    /**
     * Replace the mode and the settings that mode reads.
     */
    public function configure(
        string $provider,
        string $mode,
        int $delayMilliseconds,
        int $retryAfterSeconds = 30,
        int $failRemaining = 0,
        string $malformedKind = 'invalid_json',
    ): void {
        $this->putSetting($provider.'.mode', $mode);
        $this->putSetting($provider.'.delay_ms', (string) $delayMilliseconds);
        $this->putSetting($provider.'.retry_after_seconds', (string) $retryAfterSeconds);
        $this->putSetting($provider.'.fail_remaining', (string) max(0, $failRemaining));
        $this->putSetting($provider.'.malformed_kind', $malformedKind === 'missing_fields' ? 'missing_fields' : 'invalid_json');
    }

    /**
     * Queue one signed webhook body. The courier sends it when it is due.
     */
    public function enqueueWebhook(string $provider, string $eventId, string $body, int $availableAt): int
    {
        $statement = $this->pdo->prepare(
            'insert into webhook_deliveries (provider, event_id, body, available_at, attempts) values (:provider, :event_id, :body, :available_at, 0)',
        );
        $statement->execute([
            'provider' => $provider,
            'event_id' => $eventId,
            'body' => $body,
            'available_at' => $availableAt,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Claim due webhook rows and hold them for 30 seconds so a crash can retry.
     *
     * @return list<array<string, mixed>>
     */
    public function claimDueWebhooks(int $now, int $limit = 20): array
    {
        $limit = max(1, min(20, $limit));
        $this->pdo->exec('BEGIN IMMEDIATE');

        try {
            $statement = $this->pdo->prepare(
                'select * from webhook_deliveries where delivered_at is null and available_at <= :now order by available_at asc, id asc limit '.$limit,
            );
            $statement->execute(['now' => $now]);
            $rows = $statement->fetchAll();
            $rows = is_array($rows) ? $rows : [];
            $hold = $this->pdo->prepare(
                'update webhook_deliveries set attempts = attempts + 1, available_at = :available where id = :id',
            );

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $hold->execute([
                    'available' => $now + 30,
                    'id' => $row['id'],
                ]);
            }

            $this->pdo->exec('COMMIT');

            /** @var list<array<string, mixed>> $rows */
            return $rows;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }

            throw $exception;
        }
    }

    /**
     * Mark one webhook delivery as accepted by the application.
     */
    public function completeWebhook(int $id, string $deliveredAt): void
    {
        $statement = $this->pdo->prepare(
            'update webhook_deliveries set delivered_at = :delivered_at, last_error = null where id = :id',
        );
        $statement->execute([
            'delivered_at' => $deliveredAt,
            'id' => $id,
        ]);
    }

    /**
     * Return a failed delivery to the queue without storing the callback body.
     */
    public function releaseWebhook(int $id, int $availableAt, string $error): void
    {
        $statement = $this->pdo->prepare(
            'update webhook_deliveries set available_at = :available, last_error = :error where id = :id and delivered_at is null',
        );
        $statement->execute([
            'available' => $availableAt,
            'error' => substr($error, 0, 200),
            'id' => $id,
        ]);
    }

    /**
     * Remove simulated side effects and return every provider to normal mode.
     */
    public function reset(): void
    {
        $this->pdo->exec('delete from charges');
        $this->pdo->exec('delete from shipments');
        $this->pdo->exec('delete from notifications');
        $this->pdo->exec('delete from quotes');
        $this->pdo->exec('delete from webhook_deliveries');
        $this->pdo->exec('delete from settings');
    }

    /**
     * Summarize the durable side effects currently stored.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return [
            'charges' => $this->countOf('charges'),
            'shipments' => $this->countOf('shipments'),
            'notifications' => $this->countOf('notifications'),
            'quotes' => $this->countOf('quotes'),
            'webhook_deliveries' => [
                'pending' => $this->countWhere('webhook_deliveries', 'delivered_at is null'),
                'delivered' => $this->countWhere('webhook_deliveries', 'delivered_at is not null'),
            ],
            'providers' => [
                'payments' => $this->providerSnapshot('payments'),
                'shipping' => $this->providerSnapshot('shipping'),
                'notifications' => $this->providerSnapshot('notifications'),
            ],
        ];
    }

    /**
     * @return array{mode: string, delay_ms: int, retry_after_seconds: int, fail_remaining: int, malformed_kind: string}
     */
    private function providerSnapshot(string $provider): array
    {
        return [
            'mode' => $this->mode($provider),
            'delay_ms' => $this->delayMilliseconds($provider),
            'retry_after_seconds' => $this->retryAfterSeconds($provider),
            'fail_remaining' => $this->failRemaining($provider),
            'malformed_kind' => $this->malformedKind($provider),
        ];
    }

    /**
     * Create the ledger tables when they are missing.
     */
    private function migrate(): void
    {
        $this->pdo->exec(<<<'SQL'
            create table if not exists charges (
                idempotency_key text primary key,
                provider_reference text not null unique,
                amount_cents integer not null check (amount_cents >= 0),
                currency text not null,
                status text not null,
                created_at text not null
            )
        SQL);
        $this->pdo->exec(<<<'SQL'
            create table if not exists shipments (
                idempotency_key text primary key,
                provider_reference text not null unique,
                order_id text not null,
                status text not null,
                created_at text not null
            )
        SQL);
        $this->pdo->exec(<<<'SQL'
            create table if not exists notifications (
                idempotency_key text primary key,
                provider_reference text not null unique,
                order_id text not null,
                status text not null,
                created_at text not null
            )
        SQL);
        $this->pdo->exec(<<<'SQL'
            create table if not exists quotes (
                id text primary key,
                amount_cents integer not null check (amount_cents >= 0),
                currency text not null,
                created_at text not null
            )
        SQL);
        $this->pdo->exec(<<<'SQL'
            create table if not exists settings (
                key text primary key,
                value text not null
            )
        SQL);
        $this->pdo->exec(<<<'SQL'
            create table if not exists webhook_deliveries (
                id integer primary key autoincrement,
                provider text not null,
                event_id text not null,
                body text not null,
                available_at integer not null,
                attempts integer not null default 0,
                delivered_at text,
                last_error text
            )
        SQL);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findOne(string $table, string $idempotencyKey): ?array
    {
        $statement = $this->pdo->prepare("select * from {$table} where idempotency_key = :key");
        $statement->execute(['key' => $idempotencyKey]);
        $row = $statement->fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * Insert a side effect or return the row that already owns the key.
     *
     * The lookup and the insert share one immediate transaction so two
     * processes cannot both decide that the key is new. A unique constraint
     * still returns the winning row if the lock is lost.
     *
     * @param  array<string, int|string>  $columns
     * @return array{row: array<string, mixed>, created: bool}
     */
    private function insertOnce(string $table, string $idempotencyKey, string $referencePrefix, array $columns): array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');

        try {
            $existing = $this->findOne($table, $idempotencyKey);

            if ($existing !== null) {
                $this->pdo->exec('COMMIT');

                return ['row' => $existing, 'created' => false];
            }

            $reference = $referencePrefix.bin2hex(random_bytes(8));
            $createdAt = gmdate('c');
            $fields = ['idempotency_key', 'provider_reference', 'created_at', ...array_keys($columns)];
            $placeholders = array_map(static fn (string $field): string => ':'.$field, $fields);
            $parameters = [
                'idempotency_key' => $idempotencyKey,
                'provider_reference' => $reference,
                'created_at' => $createdAt,
                ...$columns,
            ];
            $statement = $this->pdo->prepare(sprintf(
                'insert into %s (%s) values (%s)',
                $table,
                implode(', ', $fields),
                implode(', ', $placeholders),
            ));
            $statement->execute($parameters);
            $this->pdo->exec('COMMIT');
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }

            $winner = $this->findOne($table, $idempotencyKey);

            if ($winner !== null) {
                return ['row' => $winner, 'created' => false];
            }

            throw $exception;
        }

        $stored = $this->findOne($table, $idempotencyKey);

        if ($stored === null) {
            throw new RuntimeException('The simulator could not read a row after inserting it.');
        }

        return ['row' => $stored, 'created' => true];
    }

    private function setting(string $key): ?string
    {
        $statement = $this->pdo->prepare('select value from settings where key = :key');
        $statement->execute(['key' => $key]);
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    private function putSetting(string $key, string $value): void
    {
        $statement = $this->pdo->prepare(
            'insert into settings (key, value) values (:key, :value) on conflict(key) do update set value = excluded.value',
        );
        $statement->execute([
            'key' => $key,
            'value' => $value,
        ]);
    }

    private function countOf(string $table): int
    {
        return $this->countWhere($table, '1 = 1');
    }

    /**
     * Count rows matching a fixed SQL condition. The condition is not caller input.
     */
    private function countWhere(string $table, string $condition): int
    {
        $count = $this->pdo->query('select count(*) from '.$table.' where '.$condition)->fetchColumn();

        return is_numeric($count) ? (int) $count : 0;
    }
}
