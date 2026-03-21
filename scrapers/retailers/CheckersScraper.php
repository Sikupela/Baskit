<?php
/**
 * CheckersScraper — Scrapes checkers.co.za (Shoprite Group)
 *
 * Strategy:
 *  1. Primary: Checkers uses a Contentstack/Algolia-backed product API
 *     (the same CDN that powers their PWA). We hit those JSON endpoints.
 *  2. Fallback: HTML category pages parsed with DOMDocument
 *
 * Checkers categories map to "departments" in their taxonomy.
 * Product pages use schema.org JSON-LD for structured data — very reliable.
 *
 * Note on promotions: Checkers Xtra Savings card deals are flagged with
 * a `promotion` object in their API. We capture both card & shelf prices.
 */

namespace BasketZA\Scrapers\Retailers;

use BasketZA\Scrapers\Base\BaseScraper;
use DOMDocument;
use DOMXPath;
use Exception;

class CheckersScraper extends BaseScraper
{
    protected string $retailerSlug    = 'checkers';
    protected string $name            = 'Checkers';
    protected string $baseUrl         = 'https://www.checkers.co.za';
    protected int    $requestDelayMs  = 1500;

    // Checkers PWA API — discovered via devtools
    private const API_BASE    = 'https://www.checkers.co.za/c';
    private const SEARCH_API  = 'https://www.checkers.co.za/search';
    private const PRODUCT_API = 'https://www.checkers.co.za/p';

    // SA-specific category slugs from their PWA taxonomy
    private const DEPARTMENTS = [
        'fresh-fruit-vegetables'    => '/fresh-produce/fruit-vegetables',
        'meat-poultry-fish'         => '/fresh-produce/meat-poultry-fish',
        'dairy-eggs'                => '/dairy-eggs-fridge',
        'bakery'                    => '/bakery-bread',
        'frozen'                    => '/frozen-foods',
        'beverages'                 => '/beverages',
        'pantry-staples'            => '/pantry-food',
        'breakfast-cereals'         => '/breakfast-cereals',
        'snacks-confectionery'      => '/snacks-confectionery',
        'cleaning-household'        => '/cleaning-household',
        'health-beauty'             => '/health-beauty',
        'baby'                      => '/baby',
        'alcohol'                   => '/liquor',
        'pet'                       => '/pet-food',
    ];

    public function getCategoryUrls(): array
    {
        $urls = [];
        foreach (self::DEPARTMENTS as $slug => $path) {
            $urls[$slug] = $this->baseUrl . $path;
        }
        return $urls;
    }

    public function getJsonApiEndpoint(string $category): ?string
    {
        // Checkers exposes a product listing JSON endpoint
        $path = self::DEPARTMENTS[$category] ?? null;
        if (!$path) return null;
        return $this->baseUrl . '/api/v1/page/pdp-listing' . $path . '?store=western-cape&q=&lang=en&pageSize=100&currentPage=0&format=json';
    }

    // ═══════════════════════════════════════════════════
    //  JSON API SCRAPING (primary path)
    // ═══════════════════════════════════════════════════

    protected function scrapeCategoryViaApi(string $category, string $apiEndpoint): array
    {
        $products   = [];
        $page       = 0;
        $pageSize   = 100;
        $totalPages = 1;

        while ($page < $totalPages && $page < 20) {
            $url  = preg_replace('/currentPage=\d+/', "currentPage={$page}", $apiEndpoint);
            $data = $this->fetchJson($url, [
                'Referer: ' . $this->baseUrl,
                'X-Region-Store: western-cape',
            ]);

            // Navigate the Checkers API structure
            $results    = $data['searchPageData'] ?? $data['results'] ?? [];
            $totalPages = (int)($results['pagination']['totalPages'] ?? 1);

            $items = $results['products'] ?? $results['results'] ?? [];
            foreach ($items as $item) {
                $product = $this->mapApiProduct($item, $category);
                if ($product) $products[] = $product;
            }

            $this->log("  API page {$page}/{$totalPages} [{$category}]: " . count($items) . " items");
            $page++;
        }

        return $products;
    }

    private function mapApiProduct(array $item, string $category): ?array
    {
        $name = $item['name'] ?? $item['title'] ?? null;
        if (!$name) return null;

        $price    = null;
        $wasPrice = null;
        $promo    = null;
        $promoEnd = null;

        // Price extraction — Checkers API nests prices in priceData
        if (isset($item['price'])) {
            $price = $item['price']['value'] ?? $item['price'] ?? null;
        }
        if (isset($item['priceData'])) {
            $price = $item['priceData']['price'] ?? $price;
        }

        // Xtra Savings card price
        if (isset($item['promotions']) && is_array($item['promotions'])) {
            foreach ($item['promotions'] as $p) {
                if (!empty($p['promotionType']) && str_contains(strtolower($p['promotionType']), 'xtra')) {
                    $wasPrice = $price;
                    $price    = $p['price']['value'] ?? $price;
                    $promo    = $p['description'] ?? 'Xtra Savings';
                    $promoEnd = $p['endDate'] ?? null;
                }
            }
        }

        // On-shelf promotion
        if (isset($item['potentialPromotions'][0])) {
            $pp = $item['potentialPromotions'][0];
            $wasPrice = $wasPrice ?? ($pp['originalPrice']['value'] ?? null);
            $promo    = $promo ?? ($pp['description'] ?? null);
        }

        // Per-unit price
        $perUnit = null;
        if (isset($item['pricePerMeasure'])) {
            $perUnit = $item['pricePerMeasure']['formattedValue']
                     ?? $item['pricePerMeasure']['value']
                     ?? null;
        }

        return [
            'name'            => $this->normaliseProductName($name),
            'brand'           => $item['manufacturer'] ?? $item['brand'] ?? null,
            'barcode'         => $item['ean'] ?? $item['barcode'] ?? null,
            'retailer_sku'    => $item['code'] ?? $item['productCode'] ?? null,
            'price'           => (string)($price ?? 0),
            'was_price'       => $wasPrice ? (string)$wasPrice : null,
            'promo_label'     => $promo,
            'promo_ends_at'   => $promoEnd ? date('Y-m-d', strtotime($promoEnd)) : null,
            'per_unit_price'  => $perUnit,
            'image_url'       => $item['images'][0]['url'] ?? $item['thumbnail'] ?? null,
            'category'        => $this->mapCategory($category),
            'sub_category'    => $item['categories'][1]['name'] ?? null,
            'pack_size'       => $item['packagingDetails'] ?? null,
            'unit_of_measure' => $item['unitOfMeasure'] ?? null,
            'in_stock'        => !($item['outOfStock'] ?? false),
            'detail_url'      => null,  // API provides full data; no detail crawl needed
        ];
    }

    // ═══════════════════════════════════════════════════
    //  HTML FALLBACK PARSING
    // ═══════════════════════════════════════════════════

    public function parseListingPage(string $html, string $url): array
    {
        $products = [];
        $doc      = $this->loadDom($html);
        if (!$doc) return [];
        $xpath = new DOMXPath($doc);

        // Product grid: Checkers uses data-product-code attributes
        $cards = $xpath->query('//div[contains(@class,"product-frame")] | //article[contains(@class,"product")]');

        foreach ($cards as $card) {
            $product = $this->extractCardProduct($xpath, $card);
            if ($product) $products[] = $product;
        }

        // Fallback: JSON-LD structured data on page
        if (empty($products)) {
            $products = $this->extractJsonLd($html);
        }

        return $products;
    }

    public function parseProductPage(string $html, string $url): ?array
    {
        // Checkers product pages embed full schema.org Product JSON-LD
        $products = $this->extractJsonLd($html);
        if (!empty($products)) return $products[0];

        // Fallback DOM parsing
        $doc   = $this->loadDom($html);
        if (!$doc) return null;
        $xpath = new DOMXPath($doc);

        $name  = $this->xpathText($xpath, '//h1[contains(@class,"product-title")] | //h1[@itemprop="name"]');
        $price = $this->xpathText($xpath, '//*[contains(@class,"price__value")] | //*[@itemprop="price"]/@content');
        $brand = $this->xpathText($xpath, '//*[contains(@class,"product-brand")] | //*[@itemprop="brand"]');
        $ean   = $this->extractBarcode($html);
        $img   = $xpath->evaluate('string(//meta[@property="og:image"]/@content)');

        if (!$name || !$price) return null;

        return [
            'name'         => $this->normaliseProductName($name),
            'brand'        => $brand ?: null,
            'barcode'      => $ean,
            'price'        => $price,
            'image_url'    => $img ?: null,
        ];
    }

    // ═══════════════════════════════════════════════════
    //  HELPERS
    // ═══════════════════════════════════════════════════

    private function extractCardProduct(DOMXPath $xpath, $card): ?array
    {
        $name  = $this->xpathText($xpath, './/h3 | .//h2 | .//*[contains(@class,"name")]', $card);
        $price = $this->xpathText($xpath, './/*[contains(@class,"price")] | .//*[@data-price]', $card);
        $sku   = $card->getAttribute('data-product-code') ?: $card->getAttribute('data-sku');
        $link  = $this->xpathAttr($xpath, './/a', 'href', $card);
        $img   = $this->xpathAttr($xpath, './/img', 'src', $card)
               ?: $this->xpathAttr($xpath, './/img', 'data-src', $card);

        if (!$name || !$price) return null;

        return [
            'name'         => $this->normaliseProductName($name),
            'price'        => $price,
            'retailer_sku' => $sku ?: null,
            'image_url'    => $img ?: null,
            'detail_url'   => $link ? ($this->baseUrl . ltrim($link, '/')) : null,
        ];
    }

    private function extractJsonLd(string $html): array
    {
        $products = [];
        preg_match_all('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/si', $html, $m);
        foreach ($m[1] as $block) {
            try {
                $data = json_decode(trim($block), true);
                if (!$data) continue;

                // Handle @graph arrays
                $items = isset($data['@graph']) ? $data['@graph'] : [$data];
                foreach ($items as $item) {
                    if (($item['@type'] ?? '') === 'Product') {
                        $offer = is_array($item['offers'] ?? null)
                            ? ($item['offers'][0] ?? $item['offers'])
                            : ($item['offers'] ?? []);
                        $products[] = [
                            'name'         => $item['name'] ?? null,
                            'brand'        => $item['brand']['name'] ?? $item['brand'] ?? null,
                            'barcode'      => $item['gtin13'] ?? $item['sku'] ?? null,
                            'price'        => (string)($offer['price'] ?? 0),
                            'in_stock'     => ($offer['availability'] ?? '') !== 'OutOfStock',
                            'image_url'    => is_array($item['image']) ? ($item['image'][0] ?? null) : ($item['image'] ?? null),
                        ];
                    }
                }
            } catch (Exception) { /* ignore malformed blocks */ }
        }
        return array_filter($products, fn($p) => !empty($p['name']) && !empty($p['price']));
    }

    private function mapCategory(string $slug): string
    {
        return match($slug) {
            'fresh-fruit-vegetables'   => 'Produce',
            'meat-poultry-fish'        => 'Meat & Seafood',
            'dairy-eggs'               => 'Dairy & Eggs',
            'bakery'                   => 'Bakery',
            'frozen'                   => 'Frozen',
            'beverages'                => 'Beverages',
            'pantry-staples'           => 'Pantry',
            'breakfast-cereals'        => 'Breakfast',
            'snacks-confectionery'     => 'Snacks',
            'cleaning-household'       => 'Household',
            'health-beauty'            => 'Health & Beauty',
            'baby'                     => 'Baby',
            'alcohol'                  => 'Alcohol',
            'pet'                      => 'Pet',
            default                    => 'Other',
        };
    }

    private function loadDom(string $html): ?DOMDocument
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        if (!@$doc->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'))) return null;
        libxml_clear_errors();
        return $doc;
    }

    private function xpathText(DOMXPath $x, string $q, $ctx = null): string
    {
        $nodes = $ctx ? $x->query($q, $ctx) : $x->query($q);
        return $nodes && $nodes->length > 0 ? trim($nodes->item(0)->textContent) : '';
    }

    private function xpathAttr(DOMXPath $x, string $q, string $attr, $ctx = null): string
    {
        $nodes = $ctx ? $x->query($q, $ctx) : $x->query($q);
        if (!$nodes || $nodes->length === 0) return '';
        return $nodes->item(0)->getAttribute($attr) ?? '';
    }
}
