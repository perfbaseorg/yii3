<?php

declare(strict_types=1);

namespace Perfbase\Yii3\Buffer;

use PDO;
use PDOStatement;
use Psr\SimpleCache\CacheInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * One row per trace, in a yiisoft/db connection. Every step is a single
 * statement: no transaction and no lock is held while a trace is sent.
 *
 * The statements go to the connection's PDO, because yiisoft/db hands a
 * command's full SQL, values and all, to its logger and profiler: that would
 * put a copy of each trace into the application's logs.
 */
class DatabaseBuffer extends TraceBuffer
{
    public const TABLE = '{{%perfbase_traces}}';

    /** How much payload is fetched at once: MySQL holds a whole result in memory. */
    private const FETCH_BYTES = 2097152;

    private const SAVEPOINT = 'perfbase_trace';

    /** The condition for a row that no run holds. */
    private const FREE = '(claim IS NULL OR claimed_until <= :now)';

    /** @var \Closure(): ConnectionInterface */
    private \Closure $connect;

    /**
     * @param array<string, mixed> $settings
     * @param \Closure(): ConnectionInterface $connect
     */
    public function __construct(
        array $settings,
        \Closure $connect,
        bool $debug = false,
        bool $logErrors = true,
        ?CacheInterface $cache = null,
        ?string $markerDirectory = null
    ) {
        parent::__construct($settings, $debug, $logErrors, $cache, $markerDirectory);
        $this->connect = $connect;
    }

    /**
     * The statements that make the table, for the migration and for those who
     * create it another way.
     *
     * @return array<int, string>
     */
    public function createTableSql(): array
    {
        $driver = $this->db()->getDriverName();
        $types = [
            'mysql' => ['BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY', 'LONGTEXT'],
            'pgsql' => ['BIGSERIAL PRIMARY KEY', 'TEXT'],
            'sqlite' => ['INTEGER PRIMARY KEY AUTOINCREMENT', 'TEXT'],
        ];

        if (!isset($types[$driver])) {
            throw new BufferException('The "database" sending mode supports MySQL, MariaDB, PostgreSQL and SQLite');
        }

        [$id, $payload] = $types[$driver];
        $table = $this->table();
        // Index names are one per database on PostgreSQL and SQLite.
        $name = preg_replace('/\W/', '_', $this->location());

        return [
            "CREATE TABLE $table (id $id, uuid VARCHAR(36) NOT NULL, payload $payload NOT NULL,"
            . ' extension_version VARCHAR(64) NOT NULL, wire_version SMALLINT NOT NULL,'
            . ' created_at VARCHAR(20) NOT NULL, size INTEGER NOT NULL,'
            . ' claim VARCHAR(32) NULL, claimed_until BIGINT NULL)',
            "CREATE INDEX idx_{$name}_claim ON $table (claim)",
            // The order of sending.
            "CREATE INDEX idx_{$name}_order ON $table (created_at, id)",
        ];
    }

    public function dropTableSql(): string
    {
        return 'DROP TABLE ' . $this->table();
    }

    /** The table's name, with the connection's prefix in place of `{{%` `}}`. */
    public function location(): string
    {
        $table = $this->settings['table'] ?? '';
        $table = is_string($table) && $table !== '' ? $table : self::TABLE;

        $db = $this->db();
        $quoter = $db->getQuoter();

        // yiisoft/db 2 has this on the quoter; 1.x names it on the schema.
        foreach ([$quoter, $db->getSchema()] as $owner) {
            $resolve = [$owner, 'getRawTableName'];
            if (is_callable($resolve)) {
                $name = $resolve($table);

                return is_string($name) ? $name : $table;
            }
        }

        return $table;
    }

    public function db(): ConnectionInterface
    {
        return ($this->connect)();
    }

    protected function isolated(\Closure $store): void
    {
        $pdo = $this->pdo();

        if (!$pdo->inTransaction()) {
            $store();
            return;
        }

        // A savepoint: on PostgreSQL a failed statement would otherwise spoil the app's transaction.
        $pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
        try {
            $store();
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
            throw $e;
        }
        $pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
    }

    protected function write(array $header, string $payload): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table()
            . ' (uuid, payload, extension_version, wire_version, created_at, size)'
            . ' VALUES (:uuid, :payload, :extension_version, :wire_version, :created_at, :size)',
            [
                ':uuid' => $header['id'],
                // Text, because a MySQL BLOB holds only 64 kB and PostgreSQL returns streams.
                ':payload' => base64_encode($payload),
                ':extension_version' => $header['v'],
                ':wire_version' => $header['w'],
                ':created_at' => $header['t'],
                ':size' => strlen($payload),
            ]
        );
    }

    public function count(): int
    {
        return (int) $this->statement('SELECT COUNT(*) FROM ' . $this->table())->fetchColumn();
    }

    public function bytes(): int
    {
        return (int) $this->statement('SELECT SUM(size) FROM ' . $this->table())->fetchColumn();
    }

    public function newest(): ?string
    {
        $rows = $this->query('SELECT payload FROM ' . $this->table() . ' ORDER BY created_at DESC, id DESC LIMIT 1', []);
        $payload = $rows === [] ? false : base64_decode((string) $rows[0]['payload'], true);

        return $payload === false ? null : $payload;
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $candidates = $this->query(
            'SELECT id, size FROM ' . $this->table() . ' WHERE ' . self::FREE
            . ' ORDER BY created_at, id LIMIT ' . self::BATCH_TRACES,
            [':now' => $now]
        );

        if ($candidates === []) {
            return null;
        }

        $ids = [];
        $bytes = self::BODY_BYTES;
        $groups = [];
        $group = 0;
        $groupBytes = 0;
        foreach ($candidates as $row) {
            $size = (int) $row['size'];
            $bytes += self::bytesInRequest($size);
            if ($ids !== [] && $bytes > self::BATCH_BYTES) {
                break;
            }

            if ($groupBytes > 0 && $groupBytes + $size > self::FETCH_BYTES) {
                $group++;
                $groupBytes = 0;
            }
            $groupBytes += $size;
            $ids[] = $groups[$group][] = (int) $row['id'];
        }

        // The condition is checked again on each row, so another run cannot claim it too.
        $this->execute(
            'UPDATE ' . $this->table() . ' SET claim = :token, claimed_until = :until'
            . ' WHERE id IN (' . implode(',', $ids) . ') AND ' . self::FREE,
            [':token' => $token, ':until' => $now + self::CLAIM_SECONDS, ':now' => $now]
        );

        $traces = [];
        $damaged = [];
        foreach ($groups as $group) {
            $rows = $this->query(
                'SELECT * FROM ' . $this->table() . ' WHERE id IN (' . implode(',', $group) . ')'
                . ' AND claim = :token ORDER BY created_at, id',
                [':token' => $token]
            );

            // Each row is dropped once decoded, so no payload is held as text and bytes.
            while (($row = array_shift($rows)) !== null) {
                $payload = base64_decode((string) $row['payload'], true);

                $trace = [
                    'key' => (int) $row['id'],
                    'id' => (string) $row['uuid'],
                    'w' => (int) $row['wire_version'],
                    'v' => (string) $row['extension_version'],
                    't' => (string) $row['created_at'],
                    'payload' => $payload,
                ];

                if (
                    $payload === false
                    || $payload === ''
                    || strlen($payload) !== (int) $row['size']
                    || $trace['id'] === ''
                    || $trace['v'] === ''
                    || $trace['w'] <= 0
                    || self::header($trace) === null
                ) {
                    $damaged[] = (int) $row['id'];
                    continue;
                }

                $traces[] = $trace;
            }
        }

        $this->delete($damaged);

        return ['traces' => $traces, 'damaged' => count($damaged)];
    }

    public function release(string $token): void
    {
        $this->execute(
            'UPDATE ' . $this->table() . ' SET claim = NULL, claimed_until = NULL WHERE claim = :token',
            [':token' => $token]
        );
    }

    public function delete(array $keys): void
    {
        if ($keys !== []) {
            $this->execute('DELETE FROM ' . $this->table() . ' WHERE id IN (' . implode(',', array_map('intval', $keys)) . ')');
        }
    }

    public function expire(int $before): int
    {
        return $this->execute(
            'DELETE FROM ' . $this->table() . ' WHERE created_at < :before AND ' . self::FREE,
            [':before' => gmdate('Y-m-d\TH:i:s\Z', $before), ':now' => time()]
        );
    }

    public function clear(): int
    {
        return $this->execute('DELETE FROM ' . $this->table());
    }

    private function table(): string
    {
        return $this->db()->getQuoter()->quoteTableName($this->location());
    }

    private function pdo(): PDO
    {
        $db = $this->db();

        if (!$db instanceof PdoConnectionInterface) {
            throw new BufferException('The database connection of perfbase is not a PDO connection');
        }

        return self::opened($db->getActivePdo());
    }

    /** yiisoft/db 1.x declares the PDO object as nullable, 2.x does not. */
    private static function opened(?PDO $pdo): PDO
    {
        return $pdo ?? throw new BufferException('The database connection of perfbase is not open');
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function statement(string $sql, array $parameters = []): PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);

        // Also for an application that has switched PDO's exceptions off.
        if ($statement === false) {
            throw new \PDOException('A statement could not be prepared');
        }

        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        if (!$statement->execute()) {
            throw new \PDOException('A statement failed');
        }

        return $statement;
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function execute(string $sql, array $parameters = []): int
    {
        return $this->statement($sql, $parameters)->rowCount();
    }

    /**
     * @param array<string, int|string> $parameters
     * @return array<int, array<string, mixed>>
     */
    private function query(string $sql, array $parameters): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->statement($sql, $parameters)->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }
}
