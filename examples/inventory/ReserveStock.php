<?php
declare(strict_types=1);

/**
 * NOVA AI ONE | Idempotent stock reservations
 *
 * PHP 8.2+ with mysqli/mysqlnd and MariaDB (InnoDB).
 * Export DB_USER, DB_PASSWORD, DB_NAME and optionally DB_HOST / DB_PORT.
 * Run php ReserveStock.php against a scratch database with permission to
 * create temporary tables. Test data disappears on disconnect.
 *
 * Scope: one line per transaction. Authenticate incoming events upstream.
 * Preserve reservation keys across retries. Handle cancellations separately.
 * AI-assisted example using synthetic data.
 */
namespace Nova\Inventory;

use DomainException;
use InvalidArgumentException;
use mysqli;
use mysqli_sql_exception;
use RuntimeException;
use Throwable;

enum Reservation
{
    case Applied;
    case Replay;
}

/**
 * Reserve one order line. Supply a dedicated connection with strict mysqli
 * reporting and no active transaction. Use a stable, store-scoped line key.
 */
function reserve(mysqli $db, string $lineKey, string $sku, int $units): Reservation
{
    foreach ([$lineKey, $sku] as $id) {
        if (!preg_match('/\A[A-Za-z0-9:._-]{1,128}\z/', $id)) {
            throw new InvalidArgumentException('Invalid line key or SKU');
        }
    }
    if ($units < 1 || $units > 2147483647) {
        throw new InvalidArgumentException('Invalid unit count');
    }

    $db->begin_transaction();
    try {
        // Claim the line before touching stock. InnoDB arbitrates concurrent claims.
        try {
            $db->execute_query(
                'INSERT INTO reservations (line_key, sku, units) VALUES (?, ?, ?)',
                [$lineKey, $sku, $units]
            );
        } catch (mysqli_sql_exception $error) {
            if ($error->getCode() !== 1062) {
                throw $error;
            }

            $prior = $db->execute_query(
                'SELECT sku, units FROM reservations WHERE line_key = ? LOCK IN SHARE MODE',
                [$lineKey]
            )->fetch_assoc();

            if (!$prior || $prior['sku'] !== $sku || (int) $prior['units'] !== $units) {
                throw new DomainException('Line key reused with different details');
            }

            $db->rollback();
            return Reservation::Replay;
        }

        $db->execute_query(
            'UPDATE inventory SET available = available - ?
             WHERE sku = ? AND available >= ?',
            [$units, $sku, $units]
        );
        if ($db->affected_rows !== 1) {
            throw new DomainException('Unknown SKU or insufficient stock');
        }

        $db->commit();
        return Reservation::Applied;
    } catch (Throwable $error) {
        $db->rollback(); // A rejected line can be retried after replenishment.
        throw $error;
    }
}

// Run directly for a disposable integration test. Including this file runs no SQL.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(
    getenv('DB_HOST') ?: '127.0.0.1',
    getenv('DB_USER') ?: throw new RuntimeException('Set DB_USER'),
    getenv('DB_PASSWORD') ?: '',
    getenv('DB_NAME') ?: throw new RuntimeException('Set DB_NAME'),
    (int) (getenv('DB_PORT') ?: 3306)
);

$db->query('CREATE TEMPORARY TABLE inventory (
    sku VARBINARY(128) PRIMARY KEY,
    available INT NOT NULL CHECK (available >= 0)
) ENGINE=InnoDB');
$db->query('CREATE TEMPORARY TABLE reservations (
    line_key VARBINARY(128) PRIMARY KEY,
    sku VARBINARY(128) NOT NULL,
    units INT NOT NULL CHECK (units > 0)
) ENGINE=InnoDB');
$db->query("INSERT INTO inventory VALUES ('SW-24', 5)");

function check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException("FAIL: $label");
    }
    echo "PASS: $label\n";
}

function rejects(callable $operation, string $expected): bool
{
    try {
        $operation();
    } catch (Throwable $error) {
        if (!$error instanceof $expected) {
            throw $error;
        }
        return true;
    }
    return false;
}

$key = 'store1:order42:line1';
$next = 'store1:order42:line2';
check(reserve($db, $key, 'SW-24', 3) === Reservation::Applied, 'first delivery');
check(reserve($db, $key, 'SW-24', 3) === Reservation::Replay, 'repeat delivery');
check(rejects(fn() => reserve($db, $key, 'SW-24', 2), DomainException::class), 'changed quantity');
check(rejects(fn() => reserve($db, $key, 'SW-48', 3), DomainException::class), 'changed SKU');
check(rejects(fn() => reserve($db, $next, 'SW-24', 0), InvalidArgumentException::class), 'zero units');
check(rejects(fn() => reserve($db, $next, 'SW-24', 3), DomainException::class), 'insufficient stock');
check((int) $db->query('SELECT available FROM inventory')->fetch_row()[0] === 2, 'stock reduced once');
$db->query('UPDATE inventory SET available = available + 1');
check(reserve($db, $next, 'SW-24', 3) === Reservation::Applied, 'retry after restock');
check((int) $db->query('SELECT available FROM inventory')->fetch_row()[0] === 0, 'exact depletion');
