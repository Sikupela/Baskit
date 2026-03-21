<?php
/**
 * WoolworthsScraper — Scrapes woolworths.co.za
 *
 * Woolworths has a well-structured API used by their app.
 * All products include WW house brand flags and nutritional data.
 */

namespace BasketZA\Scrapers\Retailers;

use BasketZA\Scrapers\Base\BaseScraper;
use DOMDocument;
use DOMXPath;

class WoolworthsScraper extends BaseScraper
{
    protected string $retailerSlug   = 'woolworths';
    protected string $name           = 'Woolworths';
    protected string $baseUrl        = 'https://www.woolworths.co.za';
    protected int    $requestDelayMs = 1800;  // WW is particularly rate-limit sensitive

    private const API_BASE = 'https://www.woolworths.co.za/cat';

    private const DEPARTMENTS = [
        'fresh-food-fruit'        => '/Fresh-Food/Fresh-Fruit',
        'fresh-food-veg'          => '/Fresh-Food/Fresh-Vegetables',
        'fresh-food-meat'         => '/Fresh-Food/Meat-Poultry-Fish',
        'fresh-food-dairy'        => '/Fresh-Food/Dairy-Eggs-Deli',
        'food-bakery'             => '/Food/Bakery-Bread',
        'food-frozen'             => '/Food/Frozen',
        'food-beverages'          => '/Food/Beverages',
        'food-pantry'             => '/Food/Pantry',
        'food-snacks'             => '/Food/Snacks-Confectionery',
        'health-beauty'           => '/Beauty/Skincare',
        'home'                    => '/Home/Home-Cleaning-Laundry',
        'baby'                    => '/Kids/Baby',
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
        $path = self::DEPARTMENTS[$category] ?? null;
        if (!$path) return null;
        // WW uses a JSON search API with refinements
        return $this->baseUrl . '/search/api/product/search/v3'
            . '?collapseColor=true&sortBy=popularity&isFromUrlRefinement=false'
            . '&start=0&count=100'
            . '&prefixText=' . urlencode(ltrim($path, '/'));
    }

    protected function scrapeCategoryViaApi(string $category, string $apiEndpoint): array
    {
        $products = [];
        $start    = 0;
        $count    = 100;
        $total    = 1;

        while ($start < $total && $start < 2000) {
            $url  = preg_replace('/&start=\d+/', "&start={$start}", $apiEndpoint);
            $data = $this->fetchJson($url, [
                'Referer: ' . $this->baseUrl,
                'Accept: application/json, text/plain, */*',
            ]);

            $total = (int)($data['searchResultsCount'] ?? count($data['products'] ?? []));
            $items = $data['products'] ?? [];

            foreach ($items as $item) {
                $p = $this->mapWoolworthsProduct($item, $category);
                if ($p) $products[] = $p;
            }

            $this->log("  WW API start={$start} [{$category}]: " . count($items) . " items");
            $start += $count;
        }

        return $products;
    }

    private function mapWoolworthsProduct(array $item, string $category): ?array
    {
        $name = $item['displayName'] ?? $item['name'] ?? null;
        if (!$name) return null;

        $prices  = $item['price'] ?? [];
        $price   = $prices['sellingPrice'] ?? $prices['regularPrice'] ?? null;
        $wasPrice = null;
        $promo   = null;

        if (isset($prices['wasPrice']) && $prices['wasPrice'] > $price) {
            $wasPrice = $prices['wasPrice'];
            $promo    = 'On Promotion';
        }

        // WW multi-buy promo
        if (!empty($item['multiBuyPromotion'])) {
            $mb = $item['multiBuyPromotion'];
            $promo = ($mb['quantity'] ?? '') . ' for R' . ($mb['value'] ?? '');
        }

        $images = $item['images'] ?? [];
        $imgUrl = is_array($images) ? ($images[0]['imageExternalLink'] ?? null) : null;

        return [
            'name'            => $this->normaliseProductName($name),
            'brand'           => $item['brandName'] ?? ($item['isWoolworthsBrand'] ? 'Woolworths' : null),
            'barcode'         => $item['productId'] ?? null,
            'retailer_sku'    => $item['productId'] ?? $item['code'] ?? null,
            'price'           => (string)($price ?? 0),
            'was_price'       => $wasPrice ? (string)$wasPrice : null,
            'promo_label'     => $promo,
            'per_unit_price'  => $item['pricePerUnit'] ?? null,
            'image_url'       => $imgUrl,
            'category'        => $this->mapCategory($category),
            'sub_category'    => $item['subType'] ?? null,
            'pack_size'       => $item['packageSize'] ?? null,
            'unit_of_measure' => $item['unitOfMeasure'] ?? null,
            'in_stock'        => !($item['outOfStock'] ?? false),
            'detail_url'      => null,
        ];
    }

    public function parseListingPage(string $html, string $url): array { return []; }
    public function parseProductPage(string $html, string $url): ?array { return null; }

    private function mapCategory(string $slug): string
    {
        return match(true) {
            str_contains($slug, 'fruit') => 'Produce',
            str_contains($slug, 'veg')   => 'Produce',
            str_contains($slug, 'meat')  => 'Meat & Seafood',
            str_contains($slug, 'dairy') => 'Dairy & Eggs',
            str_contains($slug, 'bakery')=> 'Bakery',
            str_contains($slug, 'frozen')=> 'Frozen',
            str_contains($slug, 'bev')   => 'Beverages',
            str_contains($slug, 'pantry')=> 'Pantry',
            str_contains($slug, 'snack') => 'Snacks',
            str_contains($slug, 'health')=> 'Health & Beauty',
            str_contains($slug, 'home')  => 'Household',
            str_contains($slug, 'baby')  => 'Baby',
            default => 'Other',
        };
    }
}


// ═══════════════════════════════════════════════════════════════════════════
//  SHOPRITE SCRAPER
// ═══════════════════════════════════════════════════════════════════════════

namespace BasketZA\Scrapers\Retailers;

use BasketZA\Scrapers\Base\BaseScraper;

/**
 * ShopriteScraper — scrapes shoprite.co.za
 *
 * Shoprite (sibling brand to Checkers) shares similar infrastructure
 * but has a slightly different API structure and focuses on lower-income
 * market with different category emphasis. Shared with Checkers Group.
 */
class ShopriteScraper extends BaseScraper
{
    protected string $retailerSlug   = 'shoprite';
    protected string $name           = 'Shoprite';
    protected string $baseUrl        = 'https://www.shoprite.co.za';
    protected int    $requestDelayMs = 1300;

    private const DEPARTMENTS = [
        'fresh-produce'    => '/fresh-produce',
        'meat'             => '/meat-fish-poultry',
        'dairy'            => '/dairy-eggs-deli',
        'bakery'           => '/bakery-bread',
        'frozen'           => '/frozen',
        'beverages'        => '/beverages',
        'pantry'           => '/dry-goods-condiments',
        'household'        => '/cleaning-household',
        'snacks'           => '/snacks-sweets',
        'breakfast'        => '/breakfast-cereals',
        'baby'             => '/baby-care',
        'personal-care'    => '/personal-care',
    ];

    public function getCategoryUrls(): array
    {
        $urls = [];
        foreach (self::DEPARTMENTS as $slug => $path) {
            $urls[$slug] = $this->baseUrl . '/c' . $path;
        }
        return $urls;
    }

    public function getJsonApiEndpoint(string $category): ?string
    {
        $path = self::DEPARTMENTS[$category] ?? null;
        if (!$path) return null;
        return $this->baseUrl . '/api/v1/page/pdp-listing/c' . $path
            . '?store=national&lang=en&pageSize=100&currentPage=0&format=json';
    }

    protected function scrapeCategoryViaApi(string $category, string $apiEndpoint): array
    {
        $products   = [];
        $page       = 0;
        $totalPages = 1;

        while ($page < $totalPages && $page < 20) {
            $url  = preg_replace('/currentPage=\d+/', "currentPage={$page}", $apiEndpoint);
            $data = $this->fetchJson($url, ['Referer: ' . $this->baseUrl]);

            $results    = $data['searchPageData'] ?? [];
            $totalPages = (int)($results['pagination']['totalPages'] ?? 1);
            $items      = $results['products'] ?? [];

            foreach ($items as $item) {
                // Shoprite shares Checkers API structure
                $price = $item['price']['value'] ?? null;
                $promos = $item['promotions'] ?? [];
                $wasPrice = null;
                $promoLabel = null;

                // Shoprite Xtra Savings equivalent
                foreach ($promos as $promo) {
                    if (!empty($promo['conditionLimitPrice'])) {
                        $wasPrice   = $price;
                        $price      = $promo['conditionLimitPrice'];
                        $promoLabel = $promo['description'] ?? 'Special';
                    }
                }

                $products[] = [
                    'name'         => $this->normaliseProductName($item['name'] ?? ''),
                    'brand'        => $item['manufacturer'] ?? null,
                    'barcode'      => $item['ean'] ?? null,
                    'retailer_sku' => $item['code'] ?? null,
                    'price'        => (string)($price ?? 0),
                    'was_price'    => $wasPrice ? (string)$wasPrice : null,
                    'promo_label'  => $promoLabel,
                    'image_url'    => $item['images'][0]['url'] ?? null,
                    'category'     => $this->mapCategory($category),
                    'in_stock'     => !($item['outOfStock'] ?? false),
                    'detail_url'   => null,
                ];
            }
            $page++;
        }

        return $products;
    }

    public function parseListingPage(string $html, string $url): array { return []; }
    public function parseProductPage(string $html, string $url): ?array { return null; }

    private function mapCategory(string $slug): string
    {
        return match($slug) {
            'fresh-produce' => 'Produce',
            'meat'          => 'Meat & Seafood',
            'dairy'         => 'Dairy & Eggs',
            'bakery'        => 'Bakery',
            'frozen'        => 'Frozen',
            'beverages'     => 'Beverages',
            'pantry'        => 'Pantry',
            'household'     => 'Household',
            'snacks'        => 'Snacks',
            'breakfast'     => 'Breakfast',
            'baby'          => 'Baby',
            'personal-care' => 'Health & Beauty',
            default         => 'Other',
        };
    }
}


// ═══════════════════════════════════════════════════════════════════════════
//  MAKRO SCRAPER
// ═══════════════════════════════════════════════════════════════════════════

namespace BasketZA\Scrapers\Retailers;

use BasketZA\Scrapers\Base\BaseScraper;

/**
 * MakroScraper — scrapes makro.co.za (Massmart / Walmart SA)
 *
 * Makro is bulk-buy focused. Their site uses an Elastic/SAP Commerce
 * backend. Key differentiator: pack sizes are larger (e.g. 5kg rice vs 2kg)
 * so the optimizer must normalise to price-per-unit for fair comparison.
 */
class MakroScraper extends BaseScraper
{
    protected string $retailerSlug   = 'makro';
    protected string $name           = 'Makro';
    protected string $baseUrl        = 'https://www.makro.co.za';
    protected int    $requestDelayMs = 1600;

    private const API_BASE = 'https://www.makro.co.za/search/resources/store/20051/productview/byCategory';

    private const DEPARTMENTS = [
        'food-dry-goods'       => '2000000000000107902',  // Makro uses internal category IDs
        'food-beverages'       => '2000000000000107903',
        'food-frozen'          => '2000000000000107904',
        'food-dairy'           => '2000000000000107905',
        'food-fresh'           => '2000000000000107906',
        'cleaning'             => '2000000000000107910',
        'personal-care'        => '2000000000000107911',
        'baby'                 => '2000000000000107912',
        'pet'                  => '2000000000000107913',
    ];

    public function getCategoryUrls(): array
    {
        $urls = [];
        foreach (self::DEPARTMENTS as $slug => $catId) {
            $urls[$slug] = $this->baseUrl . '/shop/category/' . $slug;
        }
        return $urls;
    }

    public function getJsonApiEndpoint(string $category): ?string
    {
        $catId = self::DEPARTMENTS[$category] ?? null;
        if (!$catId) return null;
        return self::API_BASE . "/{$catId}?pageSize=96&pageNumber=1&sortBy=Top+Sellers&currency=ZAR&langId=-10&storeId=20051";
    }

    protected function scrapeCategoryViaApi(string $category, string $apiEndpoint): array
    {
        $products   = [];
        $page       = 1;
        $totalPages = 1;

        while ($page <= $totalPages && $page <= 15) {
            $url  = preg_replace('/pageNumber=\d+/', "pageNumber={$page}", $apiEndpoint);
            $data = $this->fetchJson($url, [
                'Referer: ' . $this->baseUrl,
                'X-Requested-With: XMLHttpRequest',
            ]);

            $total      = (int)($data['recordSetTotal'] ?? 0);
            $pageSize   = 96;
            $totalPages = $total ? (int)ceil($total / $pageSize) : 1;
            $items      = $data['catalogEntryView'] ?? $data['products'] ?? [];

            foreach ($items as $item) {
                $price    = null;
                $wasPrice = null;

                // Makro price structure
                if (!empty($item['price'])) {
                    foreach ($item['price'] as $priceEntry) {
                        if (($priceEntry['usage'] ?? '') === 'Offer') {
                            $price = $priceEntry['value'] ?? null;
                        }
                        if (($priceEntry['usage'] ?? '') === 'Display') {
                            $wasPrice = $priceEntry['value'] ?? null;
                        }
                    }
                }
                if (!$price) $price = $item['listPrice'] ?? $item['offerPrice'] ?? null;

                // Per-unit pricing important for Makro bulk items
                $perUnit = null;
                if ($price && !empty($item['x_measurements']['unitOfMeasure'])) {
                    $uom     = $item['x_measurements']['unitOfMeasure'];
                    $qty     = (float)($item['x_measurements']['baseQuantity'] ?? 1);
                    $perUnit = $qty > 0 ? round((float)$price / $qty, 2) . "/{$uom}" : null;
                }

                $products[] = [
                    'name'            => $this->normaliseProductName($item['name'] ?? ''),
                    'brand'           => $item['manufacturer'] ?? null,
                    'barcode'         => $item['partNumber'] ?? null,
                    'retailer_sku'    => $item['partNumber'] ?? $item['uniqueID'] ?? null,
                    'price'           => (string)($price ?? 0),
                    'was_price'       => ($wasPrice && $wasPrice > $price) ? (string)$wasPrice : null,
                    'promo_label'     => ($wasPrice && $wasPrice > $price) ? 'Special' : null,
                    'per_unit_price'  => $perUnit,
                    'image_url'       => $item['thumbnail'] ?? $item['fullImage'] ?? null,
                    'category'        => $this->mapCategory($category),
                    'pack_size'       => $item['x_measurements']['baseQuantity'] ?? null,
                    'unit_of_measure' => $item['x_measurements']['unitOfMeasure'] ?? null,
                    'in_stock'        => ($item['buyable'] ?? '1') === '1',
                    'detail_url'      => null,
                ];
            }
            $page++;
        }

        return $products;
    }

    public function parseListingPage(string $html, string $url): array { return []; }
    public function parseProductPage(string $html, string $url): ?array { return null; }

    private function mapCategory(string $slug): string
    {
        return match($slug) {
            'food-fresh'       => 'Produce',
            'food-dairy'       => 'Dairy & Eggs',
            'food-frozen'      => 'Frozen',
            'food-dry-goods'   => 'Pantry',
            'food-beverages'   => 'Beverages',
            'cleaning'         => 'Household',
            'personal-care'    => 'Health & Beauty',
            'baby'             => 'Baby',
            'pet'              => 'Pet',
            default            => 'Other',
        };
    }
}


// ═══════════════════════════════════════════════════════════════════════════
//  SPAR SCRAPER
// ═══════════════════════════════════════════════════════════════════════════

namespace BasketZA\Scrapers\Retailers;

use BasketZA\Scrapers\Base\BaseScraper;

/**
 * SparScraper — scrapes spar.co.za
 *
 * SPAR SA is franchise-based; national pricing available via their e-commerce.
 * Uses an Oracle ATG Commerce backend with REST endpoints.
 */
class SparScraper extends BaseScraper
{
    protected string $retailerSlug   = 'spar';
    protected string $name           = 'SPAR';
    protected string $baseUrl        = 'https://www.spar.co.za';
    protected int    $requestDelayMs = 1400;

    private const DEPARTMENTS = [
        'fresh-produce'     => '/fresh-produce',
        'meat'              => '/meat-seafood',
        'dairy'             => '/dairy-eggs',
        'bakery'            => '/bakery',
        'frozen'            => '/frozen-foods',
        'beverages'         => '/cold-beverages',
        'pantry'            => '/dry-groceries',
        'snacks'            => '/snacks',
        'household'         => '/household',
        'health-beauty'     => '/health-and-beauty',
        'baby'              => '/baby',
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
        $path = self::DEPARTMENTS[$category] ?? null;
        if (!$path) return null;
        // SPAR has a REST endpoint for browse pages
        return $this->baseUrl . '/browse' . $path . '?format=json&q=&pageSize=100&page=0&sort=relevance';
    }

    protected function scrapeCategoryViaApi(string $category, string $apiEndpoint): array
    {
        $products   = [];
        $page       = 0;
        $totalPages = 1;

        while ($page < $totalPages && $page < 20) {
            $url  = preg_replace('/&page=\d+/', "&page={$page}", $apiEndpoint);
            $data = $this->fetchJson($url, ['Referer: ' . $this->baseUrl]);

            $totalPages = (int)($data['pagination']['totalPages'] ?? 1);
            $items      = $data['products'] ?? $data['results'] ?? [];

            foreach ($items as $item) {
                $price   = $item['price']['value'] ?? $item['price'] ?? null;
                $was     = $item['basePrice']['value'] ?? null;

                $products[] = [
                    'name'         => $this->normaliseProductName($item['name'] ?? ''),
                    'brand'        => $item['brandName'] ?? null,
                    'barcode'      => $item['barcode'] ?? $item['ean'] ?? null,
                    'retailer_sku' => $item['code'] ?? null,
                    'price'        => (string)($price ?? 0),
                    'was_price'    => ($was && $was > $price) ? (string)$was : null,
                    'promo_label'  => ($was && $was > $price) ? 'SPAR Special' : null,
                    'image_url'    => $item['thumbnail'] ?? null,
                    'category'     => $this->mapCategory($category),
                    'in_stock'     => ($item['stock']['stockLevelStatus'] ?? '') !== 'outOfStock',
                    'detail_url'   => null,
                ];
            }
            $page++;
        }

        return $products;
    }

    public function parseListingPage(string $html, string $url): array { return []; }
    public function parseProductPage(string $html, string $url): ?array { return null; }

    private function mapCategory(string $slug): string
    {
        return match($slug) {
            'fresh-produce'  => 'Produce',
            'meat'           => 'Meat & Seafood',
            'dairy'          => 'Dairy & Eggs',
            'bakery'         => 'Bakery',
            'frozen'         => 'Frozen',
            'beverages'      => 'Beverages',
            'pantry'         => 'Pantry',
            'snacks'         => 'Snacks',
            'household'      => 'Household',
            'health-beauty'  => 'Health & Beauty',
            'baby'           => 'Baby',
            default          => 'Other',
        };
    }
}
