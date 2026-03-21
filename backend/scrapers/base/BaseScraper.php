<?php
/**
 * BaseScraper — Abstract foundation for all SA retailer scrapers
 *
 * Features:
 *  - Exponential backoff with jitter
 *  - Rotating User-Agent pool (mobile + desktop)
 *  - Proxy support (residential proxies for production)
 *  - Circuit-breaker pattern per domain
 *  - Request fingerprint randomisation
 *  - robots.txt compliance cache
 *  - Rate limiting with token-bucket algorithm
 */

namespace BasketZA\Scrapers\Base;

use PDO;
use Exception;
use RuntimeException;

abstract class BaseScraper
{
    // ---------- Config ----------
    protected string  $retailerSlug;
    protected string  $baseUrl;
    protected string  $name;

    protected int     $requestDelayMs   = 1200;   // min ms between requests
    protected int     $maxRetries       = 4;
    protected int     $timeoutSeconds   = 20;
    protected bool    $respectRobots    = true;
    protected bool    $useProxy         = false;
    protected string  $encoding         = 'UTF-8';

    // ---------- State ----------
    private array     $tokenBucket      = [];     // domain => [tokens, last_refill]
    private array     $circuitBreakers  = [];     // domain => [failures, open_until]
    private array     $robotsCache      = [];
    private array     $sessionCookies   = [];
    protected ?PDO    $db               = null;
    protected array   $proxyList        = [];
    protected int     $proxyIndex       = 0;
    protected array   $metrics          = [
        'requests'  => 0,
        'success'   => 0,
        'cached'    => 0,
        'failed'    => 0,
        'retried'   => 0,
    ];

    // ---------- User-Agent pools ----------
    private const DESKTOP_UAS = [
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/121.0.0.0 Safari/537.36 Edg/121.0.0.0',
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
        'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:123.0) Gecko/20100101 Firefox/123.0',
    ];
    private const MOBILE_UAS = [
        'Mozilla/5.0 (iPhone; CPU iPhone OS 17_3 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.3 Mobile/15E148 Safari/604.1',
        'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.6261.90 Mobile Safari/537.36',
        'Mozilla/5.0 (Linux; Android 13; Samsung Galaxy S23) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/122.0.0.0 Mobile Safari/537.36',
    ];

    private const CIRCUIT_THRESHOLD  = 5;    // failures before opening
    private const CIRCUIT_RESET_SECS = 120;  // seconds before half-open attempt
    private const BUCKET_CAPACITY    = 10;   // max burst tokens per domain
    private const BUCKET_REFILL_RATE = 1.5;  // tokens per second

    public function __construct(PDO $db, array $proxies = [])
    {
        $this->db        = $db;
        $this->proxyList = $proxies;
    }

    // ═══════════════════════════════════════════════════
    //  ABSTRACT — must implement in each retailer class
    // ═══════════════════════════════════════════════════

    /** Return list of category URLs to crawl */
    abstract protected function getCategoryUrls(): array;

    /** Parse a product listing page; return array of product stubs */
    abstract protected function parseListingPage(string $html, string $url): array;

    /** Parse a product detail page; return fully enriched product */
    abstract protected function parseProductPage(string $html, string $url): ?array;

    /** Return the API/JSON endpoint for a given category if available */
    abstract protected function getJsonApiEndpoint(string $category): ?string;

    // ═══════════════════════════════════════════════════
    //  PUBLIC INTERFACE
    // ═══════════════════════════════════════════════════

    /**
     * Full scrape run — crawl all categories, collect products, persist prices
     * Returns a ScrapeResult summary
     */
    public function run(array $options = []): array
    {
        $startTime = microtime(true);
        $categories = $this->getCategoryUrls();
        $allProducts = [];
        $errors = [];

        $this->log("Starting scrape run for {$this->name}. Categories: " . count($categories));

        foreach ($categories as $category => $url) {
            try {
                $products = $this->scrapeCategory($category, $url);
                $allProducts = array_merge($allProducts, $products);
                $this->log("  [{$category}] {$this->name}: " . count($products) . " products");
            } catch (Exception $e) {
                $errors[] = ['category' => $category, 'error' => $e->getMessage()];
                $this->log("  [{$category}] ERROR: " . $e->getMessage(), 'error');
            }
        }

        // Deduplicate by barcode / name+retailer
        $allProducts = $this->deduplicateProducts($allProducts);

        // Persist to database
        $saved = $this->persistProducts($allProducts);

        $duration = round(microtime(true) - $startTime, 2);

        $result = [
            'retailer'    => $this->retailerSlug,
            'started_at'  => date('c', (int)$startTime),
            'duration_s'  => $duration,
            'categories'  => count($categories),
            'scraped'     => count($allProducts),
            'saved'       => $saved,
            'errors'      => $errors,
            'metrics'     => $this->metrics,
        ];

        $this->recordScrapeRun($result);
        return $result;
    }

    // ═══════════════════════════════════════════════════
    //  CORE HTTP ENGINE
    // ═══════════════════════════════════════════════════

    /**
     * HTTP GET with retry, backoff, circuit-breaker, and token-bucket throttling
     */
    protected function fetch(
        string $url,
        array  $headers    = [],
        bool   $isMobile   = false,
        bool   $isJson     = false
    ): string {
        $domain = parse_url($url, PHP_URL_HOST);

        // Circuit breaker check
        if ($this->isCircuitOpen($domain)) {
            throw new RuntimeException("Circuit open for {$domain} — too many failures");
        }

        // Token bucket throttle
        $this->consumeToken($domain);

        // Robots check (first request per domain)
        if ($this->respectRobots && !isset($this->robotsCache[$domain])) {
            $this->loadRobots($domain);
        }
        if (!$this->isAllowed($url)) {
            throw new RuntimeException("robots.txt disallows: {$url}");
        }

        $attempt  = 0;
        $lastErr  = null;

        while ($attempt < $this->maxRetries) {
            $attempt++;
            $this->metrics['requests']++;

            // Jitter: human-like delay
            $delayMs = $this->requestDelayMs + random_int(-200, 400);
            if ($attempt > 1) {
                $delayMs = $this->requestDelayMs * (2 ** ($attempt - 1)) + random_int(0, 500);
                $this->metrics['retried']++;
            }
            usleep($delayMs * 1000);

            try {
                $response = $this->curlGet($url, $headers, $isMobile, $isJson);
                $this->circuitSuccess($domain);
                $this->metrics['success']++;
                return $response;
            } catch (Exception $e) {
                $lastErr = $e;
                $this->log("  Attempt {$attempt} failed for {$url}: " . $e->getMessage(), 'warn');
                $this->circuitFailure($domain);
            }
        }

        $this->metrics['failed']++;
        throw new RuntimeException("Max retries exceeded for {$url}: " . $lastErr?->getMessage());
    }

    /**
     * JSON API fetch — returns decoded array
     */
    protected function fetchJson(string $url, array $extraHeaders = []): array
    {
        $headers = array_merge([
            'Accept: application/json',
            'X-Requested-With: XMLHttpRequest',
        ], $extraHeaders);

        $body = $this->fetch($url, $headers, false, true);
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException("JSON decode failed: " . json_last_error_msg());
        }

        return $data;
    }

    // ═══════════════════════════════════════════════════
    //  CURL IMPLEMENTATION
    // ═══════════════════════════════════════════════════

    private function curlGet(
        string $url,
        array  $extraHeaders,
        bool   $isMobile,
        bool   $isJson
    ): string {
        $ch = curl_init();

        $ua       = $this->pickUserAgent($isMobile);
        $proxy    = $this->pickProxy();
        $headers  = $this->buildHeaders($ua, $isJson, $extraHeaders);

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_ENCODING       => 'gzip, deflate, br',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2TLS,
            CURLOPT_COOKIEFILE     => '/tmp/basketza_cookies.txt',
            CURLOPT_COOKIEJAR      => '/tmp/basketza_cookies.txt',
        ]);

        if ($proxy) {
            curl_setopt($ch, CURLOPT_PROXY, $proxy['host'] . ':' . $proxy['port']);
            if (!empty($proxy['auth'])) {
                curl_setopt($ch, CURLOPT_PROXYUSERPWD, $proxy['auth']);
            }
        }

        $body    = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err     = curl_error($ch);
        curl_close($ch);

        if ($err) {
            throw new RuntimeException("cURL error: {$err}");
        }

        if ($httpCode === 429) {
            throw new RuntimeException("Rate limited (429)");
        }
        if ($httpCode === 403) {
            throw new RuntimeException("Access denied (403) — may need new proxy/session");
        }
        if ($httpCode >= 400) {
            throw new RuntimeException("HTTP {$httpCode} for {$url}");
        }

        return $body;
    }

    // ═══════════════════════════════════════════════════
    //  TOKEN BUCKET
    // ═══════════════════════════════════════════════════

    private function consumeToken(string $domain): void
    {
        $now = microtime(true);

        if (!isset($this->tokenBucket[$domain])) {
            $this->tokenBucket[$domain] = ['tokens' => self::BUCKET_CAPACITY, 'last' => $now];
        }

        $bucket   = &$this->tokenBucket[$domain];
        $elapsed  = $now - $bucket['last'];
        $refilled = $elapsed * self::BUCKET_REFILL_RATE;
        $bucket['tokens'] = min(self::BUCKET_CAPACITY, $bucket['tokens'] + $refilled);
        $bucket['last']   = $now;

        if ($bucket['tokens'] < 1) {
            $waitMs = (int)((1 - $bucket['tokens']) / self::BUCKET_REFILL_RATE * 1000);
            $this->log("  Token bucket empty for {$domain}, waiting {$waitMs}ms", 'warn');
            usleep($waitMs * 1000);
            $bucket['tokens'] = 0;
        } else {
            $bucket['tokens']--;
        }
    }

    // ═══════════════════════════════════════════════════
    //  CIRCUIT BREAKER
    // ═══════════════════════════════════════════════════

    private function isCircuitOpen(string $domain): bool
    {
        if (!isset($this->circuitBreakers[$domain])) return false;
        $cb = $this->circuitBreakers[$domain];
        if ($cb['open_until'] > time()) return true;
        // Half-open: allow one probe
        return false;
    }

    private function circuitFailure(string $domain): void
    {
        if (!isset($this->circuitBreakers[$domain])) {
            $this->circuitBreakers[$domain] = ['failures' => 0, 'open_until' => 0];
        }
        $this->circuitBreakers[$domain]['failures']++;
        if ($this->circuitBreakers[$domain]['failures'] >= self::CIRCUIT_THRESHOLD) {
            $this->circuitBreakers[$domain]['open_until'] = time() + self::CIRCUIT_RESET_SECS;
            $this->log("Circuit OPENED for {$domain}", 'error');
        }
    }

    private function circuitSuccess(string $domain): void
    {
        if (isset($this->circuitBreakers[$domain])) {
            $this->circuitBreakers[$domain]['failures']  = 0;
            $this->circuitBreakers[$domain]['open_until'] = 0;
        }
    }

    // ═══════════════════════════════════════════════════
    //  ROBOTS.TXT
    // ═══════════════════════════════════════════════════

    private function loadRobots(string $domain): void
    {
        try {
            $robotsUrl = "https://{$domain}/robots.txt";
            $body = $this->fetch($robotsUrl, [], false, false);
            $this->robotsCache[$domain] = $this->parseRobots($body);
        } catch (Exception) {
            $this->robotsCache[$domain] = ['disallowed' => []];
        }
    }

    private function parseRobots(string $body): array
    {
        $disallowed = [];
        $isOurs = false;
        foreach (explode("\n", $body) as $line) {
            $line = trim($line);
            if (stripos($line, 'User-agent: *') === 0 || stripos($line, 'User-agent: BasketZA') === 0) {
                $isOurs = true;
            } elseif (stripos($line, 'User-agent:') === 0) {
                $isOurs = false;
            }
            if ($isOurs && stripos($line, 'Disallow:') === 0) {
                $path = trim(substr($line, 9));
                if ($path) $disallowed[] = $path;
            }
        }
        return ['disallowed' => $disallowed];
    }

    private function isAllowed(string $url): bool
    {
        $domain = parse_url($url, PHP_URL_HOST);
        $path   = parse_url($url, PHP_URL_PATH) ?? '/';

        if (!isset($this->robotsCache[$domain])) return true;
        foreach ($this->robotsCache[$domain]['disallowed'] as $blocked) {
            if ($blocked && str_starts_with($path, $blocked)) return false;
        }
        return true;
    }

    // ═══════════════════════════════════════════════════
    //  HELPERS
    // ═══════════════════════════════════════════════════

    private function pickUserAgent(bool $isMobile): string
    {
        $pool = $isMobile ? self::MOBILE_UAS : self::DESKTOP_UAS;
        return $pool[array_rand($pool)];
    }

    private function pickProxy(): ?array
    {
        if (!$this->useProxy || empty($this->proxyList)) return null;
        $proxy = $this->proxyList[$this->proxyIndex % count($this->proxyList)];
        $this->proxyIndex++;
        return $proxy;
    }

    private function buildHeaders(string $ua, bool $isJson, array $extra): array
    {
        $base = [
            "Accept: " . ($isJson
                ? 'application/json, text/plain, */*'
                : 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8'),
            "Accept-Language: en-ZA,en;q=0.9,af;q=0.7",
            "Accept-Encoding: gzip, deflate, br",
            "Cache-Control: no-cache",
            "Pragma: no-cache",
            "DNT: 1",
            "Sec-Fetch-Dest: " . ($isJson ? 'empty' : 'document'),
            "Sec-Fetch-Mode: " . ($isJson ? 'cors' : 'navigate'),
            "Sec-Fetch-Site: same-origin",
            "Sec-CH-UA-Platform: \"Windows\"",
            "Upgrade-Insecure-Requests: 1",
        ];
        return array_merge($base, $extra);
    }

    protected function extractPrice(string $raw): ?float
    {
        // Handles: "R 12.99", "R12,99", "12.99", "1 299.00"
        $cleaned = preg_replace('/[^\d.,]/', '', $raw);
        $cleaned = preg_replace('/\s/', '', $cleaned);

        // SA format: 1 299,99 — comma as decimal, spaces as thousands
        if (preg_match('/^[\d\s]+,\d{2}$/', $cleaned)) {
            $cleaned = str_replace([' ', ','], ['', '.'], $cleaned);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})*(,\d{2})?$/', $cleaned)) {
            $cleaned = str_replace('.', '', $cleaned);
            $cleaned = str_replace(',', '.', $cleaned);
        }

        $price = (float) $cleaned;
        return ($price > 0 && $price < 100000) ? $price : null;
    }

    protected function normaliseProductName(string $name): string
    {
        $name = html_entity_decode($name, ENT_QUOTES, 'UTF-8');
        $name = preg_replace('/\s+/', ' ', trim($name));
        // Remove trailing category breadcrumbs in name
        $name = preg_replace('/\s*\|\s*.*$/', '', $name);
        return $name;
    }

    protected function extractBarcode(string $html): ?string
    {
        // EAN-13 / UPC-A
        if (preg_match('/(?:barcode|ean|upc)["\s:=]+["\']?(\d{8,14})["\']?/i', $html, $m)) {
            return $m[1];
        }
        if (preg_match('/\b(6\d{12})\b/', $html, $m)) {
            // South African EAN: starts with 6xx
            return $m[1];
        }
        return null;
    }

    // ═══════════════════════════════════════════════════
    //  CATEGORY SCRAPING
    // ═══════════════════════════════════════════════════

    private function scrapeCategory(string $category, string $url): array
    {
        $products  = [];
        $page      = 1;
        $maxPages  = 50;

        // Try JSON API first
        $apiEndpoint = $this->getJsonApiEndpoint($category);
        if ($apiEndpoint) {
            return $this->scrapeCategoryViaApi($category, $apiEndpoint);
        }

        while ($page <= $maxPages) {
            $pageUrl  = $this->paginateUrl($url, $page);
            $html     = $this->fetch($pageUrl);
            $stubs    = $this->parseListingPage($html, $pageUrl);

            if (empty($stubs)) break;

            foreach ($stubs as $stub) {
                // Skip if we have a fresh price in DB (< 6h old)
                if ($this->hasFreshPrice($stub['retailer_sku'] ?? null)) {
                    $this->metrics['cached']++;
                    $products[] = $stub;
                    continue;
                }

                if (!empty($stub['detail_url'])) {
                    try {
                        $detail = $this->parseProductPage(
                            $this->fetch($stub['detail_url']),
                            $stub['detail_url']
                        );
                        if ($detail) {
                            $stub = array_merge($stub, $detail);
                        }
                    } catch (Exception $e) {
                        $this->log("  Detail fetch failed: " . $e->getMessage(), 'warn');
                    }
                }
                $stub['category'] = $category;
                $products[] = $stub;
            }

            // Check for next page
            if (!$this->hasNextPage($html, $page)) break;
            $page++;
        }

        return $products;
    }

    protected function scrapeCategoryViaApi(string $category, string $apiEndpoint): array
    {
        // Subclasses override for retailer-specific pagination
        return [];
    }

    protected function paginateUrl(string $base, int $page): string
    {
        if ($page === 1) return $base;
        $sep = str_contains($base, '?') ? '&' : '?';
        return "{$base}{$sep}page={$page}";
    }

    protected function hasNextPage(string $html, int $currentPage): bool
    {
        // Generic: look for pagination next link
        return (bool) preg_match('/<a[^>]+(?:next|volgende|aria-label="Next")[^>]*>/i', $html);
    }

    // ═══════════════════════════════════════════════════
    //  DEDUPLICATION
    // ═══════════════════════════════════════════════════

    private function deduplicateProducts(array $products): array
    {
        $seen = [];
        $out  = [];
        foreach ($products as $p) {
            $key = $p['barcode'] ?? ($this->retailerSlug . '|' . strtolower($p['name'] ?? ''));
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[]      = $p;
            }
        }
        return $out;
    }

    // ═══════════════════════════════════════════════════
    //  DATABASE PERSISTENCE
    // ═══════════════════════════════════════════════════

    private function hasFreshPrice(?string $sku): bool
    {
        if (!$sku) return false;
        $stmt = $this->db->prepare("
            SELECT 1 FROM prices p
            JOIN retailer_locations rl ON rl.id = p.retailer_location_id
            JOIN retailers r ON r.id = rl.retailer_id
            WHERE r.slug = ? AND p.retailer_sku = ?
            AND p.last_scraped_at > NOW() - INTERVAL '6 hours'
            LIMIT 1
        ");
        $stmt->execute([$this->retailerSlug, $sku]);
        return (bool) $stmt->fetchColumn();
    }

    private function persistProducts(array $products): int
    {
        $saved   = 0;
        $stmts   = $this->prepareUpsertStatements();

        $this->db->beginTransaction();
        try {
            foreach ($products as $p) {
                if (empty($p['name']) || empty($p['price'])) continue;

                // Upsert product master
                $productId = $this->upsertProduct($stmts, $p);
                if (!$productId) continue;

                // Upsert current price
                $this->upsertPrice($stmts, $productId, $p);
                $saved++;
            }
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            $this->log("Persist failed: " . $e->getMessage(), 'error');
        }

        return $saved;
    }

    private function prepareUpsertStatements(): array
    {
        return [
            'product' => $this->db->prepare("
                INSERT INTO products (name, brand, barcode, category, sub_category, pack_size,
                                      unit_of_measure, image_url, retailer_product_id, retailer_slug)
                VALUES (:name, :brand, :barcode, :category, :sub_category, :pack_size,
                        :unit_of_measure, :image_url, :retailer_product_id, :retailer_slug)
                ON CONFLICT (barcode) WHERE barcode IS NOT NULL
                    DO UPDATE SET name = EXCLUDED.name, brand = EXCLUDED.brand,
                                  image_url = COALESCE(EXCLUDED.image_url, products.image_url),
                                  updated_at = NOW()
                ON CONFLICT (retailer_product_id, retailer_slug) WHERE retailer_product_id IS NOT NULL
                    DO UPDATE SET name = EXCLUDED.name, updated_at = NOW()
                RETURNING id
            "),
            'price' => $this->db->prepare("
                INSERT INTO prices (product_id, retailer_location_id, current_price,
                                    was_price, on_promotion, promo_label,
                                    promo_ends_at, retailer_sku, per_unit_price,
                                    in_stock, last_scraped_at)
                SELECT :product_id,
                       rl.id,
                       :current_price,
                       :was_price,
                       :on_promotion,
                       :promo_label,
                       :promo_ends_at,
                       :retailer_sku,
                       :per_unit_price,
                       :in_stock,
                       NOW()
                FROM retailer_locations rl
                JOIN retailers r ON r.id = rl.retailer_id
                WHERE r.slug = :retailer_slug
                  AND rl.is_flagship = TRUE
                LIMIT 1
                ON CONFLICT (product_id, retailer_location_id)
                    DO UPDATE SET current_price    = EXCLUDED.current_price,
                                  was_price        = EXCLUDED.was_price,
                                  on_promotion     = EXCLUDED.on_promotion,
                                  promo_label      = EXCLUDED.promo_label,
                                  promo_ends_at    = EXCLUDED.promo_ends_at,
                                  per_unit_price   = EXCLUDED.per_unit_price,
                                  in_stock         = EXCLUDED.in_stock,
                                  last_scraped_at  = NOW(),
                                  updated_at       = NOW()
            "),
            'history' => $this->db->prepare("
                INSERT INTO price_history (product_id, retailer_location_id, price, recorded_on)
                SELECT :product_id, rl.id, :price, CURRENT_DATE
                FROM retailer_locations rl
                JOIN retailers r ON r.id = rl.retailer_id
                WHERE r.slug = :retailer_slug AND rl.is_flagship = TRUE
                LIMIT 1
                ON CONFLICT DO NOTHING
            "),
        ];
    }

    private function upsertProduct(array $stmts, array $p): ?int
    {
        $stmts['product']->execute([
            ':name'                => $this->normaliseProductName($p['name']),
            ':brand'               => $p['brand']         ?? null,
            ':barcode'             => $p['barcode']        ?? null,
            ':category'            => $p['category']       ?? 'Other',
            ':sub_category'        => $p['sub_category']   ?? null,
            ':pack_size'           => $p['pack_size']      ?? null,
            ':unit_of_measure'     => $p['unit_of_measure'] ?? null,
            ':image_url'           => $p['image_url']      ?? null,
            ':retailer_product_id' => $p['retailer_sku']   ?? null,
            ':retailer_slug'       => $this->retailerSlug,
        ]);
        return $stmts['product']->fetchColumn() ?: null;
    }

    private function upsertPrice(array $stmts, int $productId, array $p): void
    {
        $price = $this->extractPrice((string)($p['price'] ?? 0));
        if (!$price) return;

        $wasPrice = isset($p['was_price']) ? $this->extractPrice((string)$p['was_price']) : null;

        $stmts['price']->execute([
            ':product_id'      => $productId,
            ':current_price'   => $price,
            ':was_price'       => $wasPrice,
            ':on_promotion'    => ($wasPrice && $wasPrice > $price) ? 1 : 0,
            ':promo_label'     => $p['promo_label'] ?? null,
            ':promo_ends_at'   => $p['promo_ends_at'] ?? null,
            ':retailer_sku'    => $p['retailer_sku'] ?? null,
            ':per_unit_price'  => $p['per_unit_price'] ?? null,
            ':in_stock'        => $p['in_stock'] ?? 1,
            ':retailer_slug'   => $this->retailerSlug,
        ]);

        $stmts['history']->execute([
            ':product_id'   => $productId,
            ':price'        => $price,
            ':retailer_slug' => $this->retailerSlug,
        ]);
    }

    private function recordScrapeRun(array $result): void
    {
        $stmt = $this->db->prepare("
            INSERT INTO scrape_runs (retailer_slug, started_at, duration_seconds,
                                     products_found, products_saved, errors, metrics)
            VALUES (:retailer_slug, :started_at, :duration_seconds,
                    :products_found, :products_saved, :errors, :metrics)
        ");
        $stmt->execute([
            ':retailer_slug'    => $result['retailer'],
            ':started_at'       => $result['started_at'],
            ':duration_seconds' => $result['duration_s'],
            ':products_found'   => $result['scraped'],
            ':products_saved'   => $result['saved'],
            ':errors'           => json_encode($result['errors']),
            ':metrics'          => json_encode($result['metrics']),
        ]);
    }

    // ═══════════════════════════════════════════════════
    //  LOGGING
    // ═══════════════════════════════════════════════════

    protected function log(string $msg, string $level = 'info'): void
    {
        $ts    = date('Y-m-d H:i:s');
        $emoji = match($level) {
            'error' => '🔴',
            'warn'  => '🟡',
            default => '🟢',
        };
        echo "[{$ts}] {$emoji} [{$this->name}] {$msg}" . PHP_EOL;
        // In production, route to monolog/syslog
    }
}
