<?php
declare(strict_types=1);

/** A controlled API error. Never leaks SQL or stack traces. */
final class AAException extends RuntimeException
{
    public int $status;
    public ?string $field;

    public function __construct(string $message, int $status = 400, ?string $field = null)
    {
        parent::__construct($message);
        $this->status = $status;
        $this->field = $field;
    }
}

function aa_fail(string $message, ?string $field = null, int $status = 400): never
{
    throw new AAException($message, $status, $field);
}

function aa_deny(): never
{
    throw new AAException('You do not have permission to do that.', 403);
}

function aa_json(array $payload, int $status = 200): never
{
    if ($status === 419) {
        // Apache's mod_php turns the non-standard 419 set through
        // http_response_code() into a 500 response. Send the status line
        // explicitly so browsers see 419 and can refresh their CSRF token.
        header('HTTP/1.1 419 Page Expired', true, 419);
    } else {
        http_response_code($status);
    }
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function aa_ok(array $extra = []): never
{
    aa_json(array_merge(['ok' => true], $extra));
}

function aa_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return $_POST;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        aa_fail('Invalid request body.', null, 400);
    }
    return $data;
}

function aa_post(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        aa_fail('Method not allowed.', null, 405);
    }
}

function aa_get(): void
{
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        aa_fail('Method not allowed.', null, 405);
    }
}

function aa_str(array $in, string $key, int $min = 0, int $max = 100000, bool $trim = true): string
{
    $v = $in[$key] ?? '';
    if (!is_scalar($v)) {
        aa_fail('Invalid value.', $key);
    }
    $v = (string) $v;
    if ($trim) {
        $v = trim($v);
    }
    $len = mb_strlen($v);
    if ($len < $min) {
        aa_fail($min === 1 ? 'This field is required.' : 'This value is too short.', $key);
    }
    if ($len > $max) {
        aa_fail('This value is too long.', $key);
    }
    return $v;
}

/**
 * Read a scalar request value without trimming (passwords and enum flags).
 * Arrays/objects are rejected cleanly instead of triggering PHP warnings.
 */
function aa_raw_str(array $in, string $key, string $default = ''): string
{
    $v = $in[$key] ?? $default;
    if (!is_scalar($v)) {
        aa_fail('Invalid value.', $key);
    }
    return (string) $v;
}

function aa_int(array $in, string $key, ?int $min = null, ?int $max = null): int
{
    $v = $in[$key] ?? null;
    if (is_int($v)) {
        $n = $v;
    } elseif (is_string($v) && preg_match('/^-?\d+$/', $v)) {
        $n = (int) $v;
    } elseif (is_float($v) && floor($v) === $v) {
        $n = (int) $v;
    } else {
        aa_fail('Invalid number.', $key);
    }
    if ($min !== null && $n < $min) {
        aa_fail('Number is too small.', $key);
    }
    if ($max !== null && $n > $max) {
        aa_fail('Number is too large.', $key);
    }
    return $n;
}

function aa_bool(array $in, string $key): bool
{
    $v = $in[$key] ?? false;
    return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on';
}

function aa_is_date(string $v): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return false;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, new DateTimeZone('UTC'));
    return $d !== false && $d->format('Y-m-d') === $v;
}

function aa_client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/** Same-origin check. Browsers always send Origin on cross-origin POSTs. */
function aa_check_origin(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return;
    }
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $parts = parse_url($origin);
    if (!is_array($parts) || !isset($parts['host'])) {
        aa_fail('Invalid origin.', null, 403);
    }
    $originHost = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (!hash_equals(strtolower($host), strtolower($originHost))) {
        aa_fail('Cross-origin request refused.', null, 403);
    }
}

function aa_log_error(Throwable $e): void
{
    $dir = dirname(__DIR__) . '/storage/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    $line = sprintf("[%s] %s: %s in %s:%d\n", gmdate('c'), get_class($e), $e->getMessage(), $e->getFile(), $e->getLine());
    @file_put_contents($dir . '/error.log', $line, FILE_APPEND | LOCK_EX);
}
