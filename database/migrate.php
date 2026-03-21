#!/usr/bin/env php
<?php
/**
 * BasketZA Migration Runner
 * Usage:
 *   php migrate.php                    — run all pending migrations
 *   php migrate.php status             — show migration status
 *   php migrate.php rollback 002       — roll back migration 002 (if rollback exists)
 *   php migrate.php fresh              — DROP and rebuild (⚠️ dev only)
 */

$dbHost = getenv('DB_HOST') ?: 'localhost';
$dbName = getenv('DB_NAME') ?: 'basketza';
$dbUser = getenv('DB_USER') ?: 'basketza';
$dbPass = getenv('DB_PASS') ?: '';
$migrDir = __DIR__ . '/migrations';

try {
    $pdo = new PDO("pgsql:host=$dbHost;dbname=$dbName", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Exception $e) {
    echo "❌ DB connection failed: " . $e->getMessage() . PHP_EOL;
    exit(1);
}

$cmd = $argv[1] ?? 'migrate';

switch ($cmd) {
    case 'migrate':
        runMigrations($pdo, $migrDir);
        break;
    case 'status':
        showStatus($pdo, $migrDir);
        break;
    case 'fresh':
        if (getenv('APP_ENV') === 'production') {
            echo "❌ Cannot run 'fresh' in production!\n";
            exit(1);
        }
        freshMigrate($pdo, $migrDir);
        break;
    default:
        echo "Unknown command: $cmd\n";
        exit(1);
}

function runMigrations(PDO $pdo, string $dir): void
{
    // Ensure migrations table exists
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        version    VARCHAR(20) PRIMARY KEY,
        applied_at TIMESTAMPTZ DEFAULT NOW()
    )");

    $applied = $pdo->query("SELECT version FROM schema_migrations ORDER BY version")
        ->fetchAll(PDO::FETCH_COLUMN);
    $applied = array_flip($applied);

    $files = glob($dir . '/*.sql');
    sort($files);

    $ran = 0;
    foreach ($files as $file) {
        preg_match('/(\d+)_/', basename($file), $m);
        $version = $m[1] ?? null;
        if (!$version || isset($applied[$version])) continue;

        echo "⏳ Running migration {$version}: " . basename($file) . " ... ";
        $sql = file_get_contents($file);

        try {
            $pdo->exec($sql);
            echo "✅\n";
            $ran++;
        } catch (Exception $e) {
            echo "❌ FAILED: " . $e->getMessage() . "\n";
            exit(1);
        }
    }

    if ($ran === 0) {
        echo "✅ All migrations already applied.\n";
    } else {
        echo "✅ {$ran} migration(s) applied.\n";
    }
}

function showStatus(PDO $pdo, string $dir): void
{
    try {
        $applied = $pdo->query("SELECT version, applied_at FROM schema_migrations ORDER BY version")
            ->fetchAll();
        $applied = array_column($applied, 'applied_at', 'version');
    } catch (Exception) {
        $applied = [];
    }

    $files = glob($dir . '/*.sql');
    sort($files);

    echo "\n=== Migration Status ===\n";
    foreach ($files as $file) {
        preg_match('/(\d+)_/', basename($file), $m);
        $ver = $m[1] ?? '???';
        $status = isset($applied[$ver]) ? "✅ applied " . $applied[$ver] : "⏳ pending";
        echo "  [{$ver}] " . basename($file) . " — {$status}\n";
    }
    echo "\n";
}

function freshMigrate(PDO $pdo, string $dir): void
{
    echo "⚠️  Dropping all tables (dev fresh)...\n";
    $pdo->exec("DROP SCHEMA public CASCADE; CREATE SCHEMA public;");
    echo "🔄 Re-running all migrations...\n";
    runMigrations($pdo, $dir);
}
