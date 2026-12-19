<?php
declare(strict_types=1);

/** One PDO connection per request. Prepared statements only. */
function aa_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $cfg = aa_config()['db'];
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $cfg['host'], (int) $cfg['port'], $cfg['name'], $cfg['charset']);
    try {
        $pdo = new PDO($dsn, (string) $cfg['user'], (string) $cfg['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        aa_log_error($e);
        throw new AAException('The database is unavailable. Check backend/config.local.php.', 500);
    }
    return $pdo;
}

function aa_config(): array
{
    static $config = null;
    if ($config === null) {
        // The final archive ships without backend/config.php; in that case
        // the example defaults + backend/config.local.php + AA_* env are used.
        $file = dirname(__DIR__) . '/config.php';
        $config = is_file($file) ? require $file : require __DIR__ . '/config_fallback.php';
    }
    return $config;
}

function aa_now(): string
{
    return gmdate('Y-m-d H:i:s');
}

/** Today's date in the configured application timezone (stage scheduling). */
function aa_today(): string
{
    $tz = new DateTimeZone(aa_config()['app']['timezone'] ?? 'UTC');
    return (new DateTimeImmutable('now', $tz))->format('Y-m-d');
}

function aa_tz(): DateTimeZone
{
    return new DateTimeZone(aa_config()['app']['timezone'] ?? 'UTC');
}

/** Convert a database UTC datetime to the app zone, as "Y-m-d\TH:i". */
function aa_local_input(?string $utc): string
{
    if (!$utc) {
        return '';
    }
    $d = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    return $d->setTimezone(aa_tz())->format('Y-m-d\TH:i');
}

/** Convert a browser "datetime-local" value (app zone) to a UTC database value. */
function aa_utc_input(string $local): string
{
    $d = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $local, aa_tz());
    if ($d === false) {
        $d = new DateTimeImmutable($local, aa_tz());
    }
    return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function aa_iso(?string $utc): ?string
{
    if (!$utc) {
        return null;
    }
    $d = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    return $d->format('Y-m-d\TH:i:s\Z');
}

function aa_one(string $sql, array $params = []): ?array
{
    $st = aa_db()->prepare($sql);
    $st->execute($params);
    $row = $st->fetch();
    return $row === false ? null : $row;
}

function aa_all(string $sql, array $params = []): array
{
    $st = aa_db()->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function aa_scalar(string $sql, array $params = []): mixed
{
    $st = aa_db()->prepare($sql);
    $st->execute($params);
    return $st->fetchColumn();
}

function aa_exec(string $sql, array $params = []): int
{
    $st = aa_db()->prepare($sql);
    $st->execute($params);
    return $st->rowCount();
}

function aa_in(array $ids): string
{
    return implode(',', array_fill(0, count($ids), '?'));
}

function aa_tx(callable $fn): mixed
{
    $db = aa_db();
    if ($db->inTransaction()) {
        // Nested call: use a savepoint so the outer transaction can still
        // roll back everything atomically (e.g. review application -> create).
        static $depth = 0;
        $depth++;
        $sp = 'aa_sp_' . $depth;
        $db->exec('SAVEPOINT ' . $sp);
        try {
            $result = $fn($db);
            $db->exec('RELEASE SAVEPOINT ' . $sp);
            $depth--;
            return $result;
        } catch (Throwable $e) {
            $db->exec('ROLLBACK TO SAVEPOINT ' . $sp);
            $depth--;
            throw $e;
        }
    }
    $db->beginTransaction();
    try {
        $result = $fn($db);
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
