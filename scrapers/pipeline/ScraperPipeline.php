<?php
/**
 * ScraperPipeline — Orchestrates all retailer scrapers
 *
 * Features:
 *  - Concurrent scraping (per-retailer PHP processes)
 *  - Priority queuing (highest-staleness scrapes run first)
 *  - Health monitoring + Slack/email alerts
 *  - Scrape scheduling aligned to retailer deal cycles
 *  - Automatic price change detection + user alert triggering
 */

namespace BasketZA\Scrapers\Pipeline;

use PDO;
use Exception;

class ScraperPipeline
{
    private PDO   $db;
    private array $config;

    // Scraper class map — order matters (priority)
    private const SCRAPERS = [
        'checkers'    => \BasketZA\Scrapers\Retailers\CheckersScraper::class,
        'pnp'         => \BasketZA\Scrapers\Retailers\PnPScraper::class,
        'shoprite'    => \BasketZA\Scrapers\Retailers\ShopriteScraper::class,
        'woolworths'  => \BasketZA\Scrapers\Retailers\WoolworthsScraper::class,
        'makro'       => \BasketZA\Scrapers\Retailers\MakroScraper::class,
        'spar'        => \BasketZA\Scrapers\Retailers\SparScraper::class,
    ];

    // Scrape schedule — aligned to deal refresh cycles
    // Checkers/PnP/Shoprite reset Wednesday; Makro on Sundays
    private const SCHEDULE = [
        'checkers'   => ['times' => ['06:00', '14:00', '22:00'], 'days' => null],
        'pnp'        => ['times' => ['06:30', '14:30', '22:30'], 'days' => null],
        'shoprite'   => ['times' => ['07:00', '15:00', '23:00'], 'days' => null],
        'woolworths' => ['times' => ['07:30', '15:30'],           'days' => null],
        'makro'      => ['times' => ['08:00', '20:00'],           'days' => null],
        'spar'       => ['times' => ['08:30', '16:30'],           'days' => null],
    ];

    public function __construct(PDO $db, array $config = [])
    {
        $this->db     = $db;
        $this->config = array_merge([
            'proxies'         => [],
            'max_concurrent'  => 2,
            'notify_slack'    => false,
            'slack_webhook'   => null,
            'notify_email'    => false,
            'alert_email'     => null,
            'dry_run'         => false,
        ], $config);
    }

    // ═══════════════════════════════════════════════════
    //  PUBLIC INTERFACE
    // ═══════════════════════════════════════════════════

    /**
     * Run all scrapers (called by cron 3x/day)
     */
    public function runAll(array $retailerSlugs = []): array
    {
        $slugs = $retailerSlugs ?: array_keys(self::SCRAPERS);
        $this->log("Pipeline starting for: " . implode(', ', $slugs));

        // Sort by staleness — scrape most-outdated data first
        $slugs = $this->sortByStaleness($slugs);

        $results = [];
        foreach ($slugs as $slug) {
            try {
                if (!$this->isDue($slug)) {
                    $this->log("  Skipping {$slug} — not due yet");
                    continue;
                }

                $result = $this->runSingle($slug);
                $results[$slug] = $result;

                // Trigger price alerts based on changes detected
                $this->processPriceChanges($slug, $result);

            } catch (Exception $e) {
                $this->log("  FAILED [{$slug}]: " . $e->getMessage(), 'error');
                $results[$slug] = ['error' => $e->getMessage()];
                $this->sendAlert("Scraper failed: {$slug}", $e->getMessage());
            }

            // Brief pause between retailers
            sleep(2);
        }

        $this->log("Pipeline complete. " . count($results) . " retailers processed.");
        return $results;
    }

    /**
     * Run a single retailer scraper
     */
    public function runSingle(string $slug): array
    {
        $class = self::SCRAPERS[$slug] ?? null;
        if (!$class) throw new Exception("Unknown retailer: {$slug}");

        if ($this->config['dry_run']) {
            $this->log("  [DRY RUN] Would scrape {$slug}");
            return ['retailer' => $slug, 'dry_run' => true];
        }

        $proxies  = $this->config['proxies'];
        $scraper  = new $class($this->db, $proxies);
        $result   = $scraper->run();

        $this->log("  ✅ {$slug}: {$result['scraped']} products, {$result['saved']} saved in {$result['duration_s']}s");
        return $result;
    }

    // ═══════════════════════════════════════════════════
    //  SCHEDULING
    // ═══════════════════════════════════════════════════

    /**
     * Check if a retailer scrape is due based on last run + schedule
     */
    public function isDue(string $slug): bool
    {
        $lastRun = $this->getLastRunTime($slug);
        if (!$lastRun) return true;  // Never run

        $schedule = self::SCHEDULE[$slug] ?? ['times' => ['06:00', '18:00']];
        $now      = new \DateTime();
        $dayOfWeek = (int)$now->format('N'); // 1=Mon, 7=Sun

        // Check day restriction
        if (!empty($schedule['days']) && !in_array($dayOfWeek, $schedule['days'])) {
            return false;
        }

        // Find nearest scheduled time in the past
        foreach (array_reverse($schedule['times']) as $time) {
            [$h, $m]    = explode(':', $time);
            $scheduled  = new \DateTime("today {$h}:{$m}");
            if ($scheduled > $now) continue; // Future slot — skip

            // Due if last run was before this scheduled slot
            return $lastRun < $scheduled->getTimestamp();
        }

        return false;
    }

    private function getLastRunTime(string $slug): ?int
    {
        $stmt = $this->db->prepare("
            SELECT EXTRACT(EPOCH FROM started_at)::INT
            FROM scrape_runs
            WHERE retailer_slug = ?
            ORDER BY started_at DESC
            LIMIT 1
        ");
        $stmt->execute([$slug]);
        $ts = $stmt->fetchColumn();
        return $ts ? (int)$ts : null;
    }

    private function sortByStaleness(array $slugs): array
    {
        $staleness = [];
        foreach ($slugs as $slug) {
            $last = $this->getLastRunTime($slug);
            $staleness[$slug] = $last ? (time() - $last) : PHP_INT_MAX;
        }
        arsort($staleness);
        return array_keys($staleness);
    }

    // ═══════════════════════════════════════════════════
    //  PRICE CHANGE DETECTION + USER ALERTS
    // ═══════════════════════════════════════════════════

    private function processPriceChanges(string $slug, array $scrapeResult): void
    {
        if (empty($scrapeResult['saved'])) return;

        // Find products where price changed vs 24h ago
        $stmt = $this->db->prepare("
            SELECT
                p.id             AS product_id,
                p.name,
                pr.current_price  AS new_price,
                ph.price          AS old_price,
                r.slug            AS retailer,
                r.name            AS retailer_name,
                (pr.current_price - ph.price) / ph.price * 100 AS pct_change
            FROM prices pr
            JOIN products p ON p.id = pr.product_id
            JOIN retailer_locations rl ON rl.id = pr.retailer_location_id
            JOIN retailers r ON r.id = rl.retailer_id
            JOIN price_history ph ON ph.product_id = pr.product_id
                AND ph.retailer_location_id = pr.retailer_location_id
                AND ph.recorded_on = CURRENT_DATE - 1
            WHERE r.slug = ?
            AND pr.last_scraped_at > NOW() - INTERVAL '2 hours'
            AND pr.current_price != ph.price
            AND ABS((pr.current_price - ph.price) / ph.price * 100) >= 2
        ");
        $stmt->execute([$slug]);
        $changes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($changes)) return;

        $this->log("  💰 {$slug}: " . count($changes) . " price changes detected");

        // Fire price alerts for watching users
        $this->triggerPriceAlerts($changes);

        // Log significant price drops for the deals feed
        $drops = array_filter($changes, fn($c) => $c['pct_change'] < -5);
        if (!empty($drops)) {
            $this->recordDeals($slug, $drops);
        }
    }

    private function triggerPriceAlerts(array $changes): void
    {
        $alertStmt = $this->db->prepare("
            SELECT pa.user_id, pa.id AS alert_id, pa.target_price
            FROM price_alerts pa
            WHERE pa.product_id = ?
            AND pa.is_active = TRUE
            AND pa.triggered_at IS NULL
        ");
        $notifyStmt = $this->db->prepare("
            INSERT INTO notifications (user_id, type, title, body, data)
            VALUES (?, 'price_alert', ?, ?, ?)
        ");
        $markStmt = $this->db->prepare("
            UPDATE price_alerts SET triggered_at = NOW() WHERE id = ?
        ");

        foreach ($changes as $change) {
            $alertStmt->execute([$change['product_id']]);
            $alerts = $alertStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($alerts as $alert) {
                // Only trigger if new price <= target price
                if ($alert['target_price'] && $change['new_price'] > $alert['target_price']) {
                    continue;
                }

                $pct    = abs(round($change['pct_change'], 1));
                $title  = "Price drop: {$change['name']}";
                $body   = "Now R{$change['new_price']} at {$change['retailer_name']} ({$pct}% cheaper)";
                $data   = json_encode([
                    'product_id'    => $change['product_id'],
                    'retailer'      => $change['retailer'],
                    'old_price'     => $change['old_price'],
                    'new_price'     => $change['new_price'],
                    'pct_change'    => $change['pct_change'],
                ]);

                $notifyStmt->execute([$alert['user_id'], $title, $body, $data]);
                $markStmt->execute([$alert['alert_id']]);
            }
        }
    }

    private function recordDeals(string $slug, array $drops): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO retailer_deals
                (retailer_id, product_id, original_price, deal_price,
                 savings_pct, label, valid_from, valid_until)
            SELECT
                r.id,
                :product_id,
                :old_price,
                :new_price,
                ABS(:pct_change),
                :label,
                CURRENT_DATE,
                CURRENT_DATE + 7
            FROM retailers r WHERE r.slug = :slug
            ON CONFLICT (retailer_id, product_id, valid_from) DO UPDATE
                SET deal_price = EXCLUDED.deal_price,
                    savings_pct = EXCLUDED.savings_pct
        ");

        foreach ($drops as $drop) {
            $stmt->execute([
                ':product_id' => $drop['product_id'],
                ':old_price'  => $drop['old_price'],
                ':new_price'  => $drop['new_price'],
                ':pct_change' => $drop['pct_change'],
                ':label'      => round(abs($drop['pct_change'])) . '% OFF',
                ':slug'       => $slug,
            ]);
        }
    }

    // ═══════════════════════════════════════════════════
    //  HEALTH MONITORING
    // ═══════════════════════════════════════════════════

    public function getHealthStatus(): array
    {
        $stmt = $this->db->prepare("
            SELECT
                retailer_slug,
                MAX(started_at)                   AS last_run,
                AVG(duration_seconds)             AS avg_duration,
                SUM(products_saved)               AS total_products_saved,
                COUNT(*)                          AS total_runs,
                SUM(CASE WHEN errors != '[]' THEN 1 ELSE 0 END) AS error_runs
            FROM scrape_runs
            WHERE started_at > NOW() - INTERVAL '7 days'
            GROUP BY retailer_slug
        ");
        $stmt->execute();
        $stats = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $health = [];
        foreach ($stats as $row) {
            $minsSinceRun = $row['last_run']
                ? round((time() - strtotime($row['last_run'])) / 60)
                : null;

            $health[$row['retailer_slug']] = [
                'last_run'       => $row['last_run'],
                'mins_since_run' => $minsSinceRun,
                'status'         => $minsSinceRun === null ? 'never_run'
                                  : ($minsSinceRun > 720 ? 'stale' : 'ok'),
                'avg_duration_s' => round((float)$row['avg_duration'], 1),
                'total_saved'    => (int)$row['total_products_saved'],
                'error_rate'     => $row['total_runs']
                                  ? round($row['error_runs'] / $row['total_runs'] * 100, 1) . '%'
                                  : '0%',
            ];
        }

        return $health;
    }

    // ═══════════════════════════════════════════════════
    //  ALERTING
    // ═══════════════════════════════════════════════════

    private function sendAlert(string $subject, string $body): void
    {
        if ($this->config['notify_slack'] && $this->config['slack_webhook']) {
            $payload = json_encode(['text' => "🚨 *{$subject}*\n{$body}"]);
            $ch = curl_init($this->config['slack_webhook']);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 5,
            ]);
            curl_exec($ch);
            curl_close($ch);
        }

        if ($this->config['notify_email'] && $this->config['alert_email']) {
            mail(
                $this->config['alert_email'],
                "[basketZA] {$subject}",
                $body,
                'From: alerts@basketza.co.za'
            );
        }
    }

    private function log(string $msg, string $level = 'info'): void
    {
        $ts    = date('Y-m-d H:i:s');
        $emoji = match($level) { 'error' => '🔴', 'warn' => '🟡', default => '🟢' };
        echo "[{$ts}] {$emoji} [Pipeline] {$msg}" . PHP_EOL;
    }
}


// ═══════════════════════════════════════════════════════════════════════════
//  CRON ENTRY POINT
// ═══════════════════════════════════════════════════════════════════════════

/**
 * CLI entry point for cron:
 *   php scraper-pipeline.php [retailer_slug|all] [--dry-run]
 *
 * Crontab:
 *   0 6,14,22 * * * /usr/bin/php /var/www/basketza/scrapers/pipeline/ScraperPipeline.php all >> /var/log/basketza/scraper.log 2>&1
 */
if (PHP_SAPI === 'cli' && basename(__FILE__) === basename($argv[0] ?? '')) {
    require_once __DIR__ . '/../../vendor/autoload.php';

    $target  = $argv[1] ?? 'all';
    $dryRun  = in_array('--dry-run', $argv);

    $dbHost  = getenv('DB_HOST') ?: 'localhost';
    $dbName  = getenv('DB_NAME') ?: 'basketza';
    $dbUser  = getenv('DB_USER') ?: 'basketza';
    $dbPass  = getenv('DB_PASS') ?: '';

    $db = new PDO("pgsql:host={$dbHost};dbname={$dbName}", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $proxies = [];  // Load from config/proxies.json in production

    $pipeline = new ScraperPipeline($db, [
        'proxies'        => $proxies,
        'dry_run'        => $dryRun,
        'notify_slack'   => (bool)getenv('SLACK_NOTIFY'),
        'slack_webhook'  => getenv('SLACK_WEBHOOK'),
    ]);

    if ($target === 'all') {
        $results = $pipeline->runAll();
    } elseif ($target === 'health') {
        $health = $pipeline->getHealthStatus();
        echo json_encode($health, JSON_PRETTY_PRINT) . PHP_EOL;
        exit(0);
    } else {
        $results = $pipeline->runAll([$target]);
    }

    $failed = array_filter($results, fn($r) => isset($r['error']));
    exit(empty($failed) ? 0 : 1);
}
