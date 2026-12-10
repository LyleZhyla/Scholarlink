<?php
/**
 * ScholarLink Cross-Platform Database Migration Runner (Windows XAMPP & Linux LAMPP)
 *
 * Usage:
 *   php tools/migrate.php --status    Show applied and pending migrations
 *   php tools/migrate.php --baseline  Record all existing migrations/*.sql as already applied
 *   php tools/migrate.php             Apply all pending migrations/*.sql in order
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: CLI only.');
}

require __DIR__ . '/../includes/db_connect.php';

$args = array_slice($argv, 1);
$isStatus   = in_array('--status', $args, true);
$isBaseline = in_array('--baseline', $args, true);

$pdo->exec("
    CREATE TABLE IF NOT EXISTS `schema_migrations` (
        `MigrationName` varchar(255) NOT NULL,
        `AppliedAt` datetime NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`MigrationName`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");

$applied = array_flip(
    $pdo->query('SELECT MigrationName FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN)
);

$dir = realpath(__DIR__ . '/../migrations');
if ($dir === false) {
    fwrite(STDERR, "ERROR: migrations/ directory not found.\n");
    exit(1);
}

$files = glob($dir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
sort($files, SORT_STRING);

$pending = [];
foreach ($files as $path) {
    $name = basename($path);
    if (!isset($applied[$name])) {
        $pending[] = [$name, $path];
    }
}

if ($isStatus) {
    echo 'Applied: ' . count($applied) . ' | Pending: ' . count($pending) . "\n";
    foreach ($files as $path) {
        $name = basename($path);
        echo (isset($applied[$name]) ? '  [applied] ' : '  [pending] ') . $name . "\n";
    }
    exit(0);
}

if ($isBaseline) {
    $ins = $pdo->prepare('INSERT IGNORE INTO schema_migrations (MigrationName) VALUES (?)');
    foreach ($pending as [$name]) {
        $ins->execute([$name]);
    }
    echo 'Baseline complete: marked ' . count($pending) . " existing migration(s) as applied.\n";
    exit(0);
}

if (!$pending) {
    echo "Database is up to date. No pending migrations.\n";
    exit(0);
}

/**
 * Split a SQL script into individual statements while respecting single/double quotes,
 * backticks, and -- / # / block comments.
 */
function splitSqlStatements(string $sql): array {
    $statements = [];
    $buf = '';
    $len = strlen($sql);
    $quote = null;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if ($inLineComment) {
            if ($ch === "\n") {
                $inLineComment = false;
                $buf .= "\n";
            }
            continue;
        }
        if ($inBlockComment) {
            if ($ch === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }
        if ($quote !== null) {
            $buf .= $ch;
            if ($ch === '\\' && $next !== '') {
                $buf .= $next;
                $i++;
            } elseif ($ch === $quote) {
                if ($next === $quote) {
                    $buf .= $next;
                    $i++;
                } else {
                    $quote = null;
                }
            }
            continue;
        }

        if ($ch === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
            $inLineComment = true;
            $i++;
            continue;
        }
        if ($ch === '#') {
            $inLineComment = true;
            continue;
        }
        if ($ch === '/' && $next === '*') {
            $inBlockComment = true;
            $i++;
            continue;
        }
        if ($ch === "'" || $ch === '"' || $ch === '`') {
            $quote = $ch;
            $buf .= $ch;
            continue;
        }
        if ($ch === ';') {
            $trimmed = trim($buf);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }

    $trimmed = trim($buf);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }
    return $statements;
}

$ins = $pdo->prepare('INSERT INTO schema_migrations (MigrationName) VALUES (?)');
foreach ($pending as [$name, $path]) {
    echo "Applying $name ... ";
    $sql = file_get_contents($path);
    if ($sql === false) {
        fwrite(STDERR, "FAILED (could not read file)\n");
        exit(1);
    }
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql); // Strip UTF-8 BOM if saved on Windows
    try {
        foreach (splitSqlStatements($sql) as $stmt) {
            $pdo->exec($stmt);
        }
        $ins->execute([$name]);
        echo "OK\n";
    } catch (Throwable $e) {
        fwrite(STDERR, "FAILED: " . $e->getMessage() . "\n");
        exit(1);
    }
}

echo 'Done! Applied ' . count($pending) . " migration(s).\n";
