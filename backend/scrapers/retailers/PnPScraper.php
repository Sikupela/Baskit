<?php
/**
 * PnPScraper — Scrapes picknpay.co.za
 *
 * Strategy:
 *  1. Primary: PnP uses a GraphQL API (Apollo) powering their website.
 *     We call the same GraphQL endpoint the browser hits.
 *  2. Fallback: HTML product listing pages with DOMDocument parsing
 *
 * PnP Smart Shopper deals are captured as promotions.
 * They also have a "Pick n Pay No Name" house brand — flagged accordingly.
 */

namespace BasketZA\Scrapers\Retailers;

use BasketZA\Scrapers\Base\BaseScraper;
use DOMDocument;
use DOMXPath;
use Exception;

class PnPScraper extends BaseScraper
{
    protected string $retailerSlug    = 'pnp';
    protected string $name            = 'Pick n Pay';
    protected string $baseUrl         = 'https://www.picknpay.co.za';
    protected int    $requestDelayMs  = 1400;

    private const GRAPHQL_URL = 'https://www.picknpay.co.za/api/2.0/rest/V1/products';
    private const CATALOG_API = 'https://www.picknpay.co.za/api/2.0/rest/V1/catalog';

    private const DEPARTMENTS = [
        'fresh-produce'         => '/fresh-produce',
        'meat-seafood'          => '/meat-poultry-and-seafood',
        'dairy-eggs'            => '/dairy-and-eggs',
        'bakery'                => '/bakery-and-bread',
        'frozen'                => '/frozen',
        'pantry'                => '/pantry-and-dry-goods',
        'breakfast'             => '/breakfast-cereals-and-spreads',
        'beverages'             => '/beverages',
        'snacks'                => '/snacks-and-sweets',
        'household'             => '/household-and-cleaning',
        'health-beauty'         => '/health-and-beauty',
        'baby'                  => '/baby',
        'pet'                   => '/pet-food-and-accessories',
        'alcohol'               => '/alcohol',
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
        // PnP REST API endpoint with category filter
        return self::CATALOG_API . '?category_url_key=' . ltrim($path, '/') . '&pageSize=100&currentPage=1';
    }

    // ═══════════════════════════════════════════════════
    //  JSON API SCRAPING
    // ═══════════════════════════════════════════════════

    protected function scrapeCategoryViaApi(string $category, string $apiEndpoint): array
    {
        $products   = [];
        $page       = 1;
        $totalPages = 1;

        while ($page <= $totalPages && $page <= 25) {
            $url  = preg_replace('/currentPage=\d+/', "currentPage={$page}", $apiEndpoint);
            $data = $this->fetchJson($url, [
                'Referer: ' . $this->baseUrl . '/browse',
                'X-Requested-With: XMLHttpRequest',
                'X-Store-Code: pnp',
            ]);

            $items      = $data['items'] ?? $data['products'] ?? [];
            $totalCount = (int)($data['total_count'] ?? count($items));
            $pageSize   = 100;
            $totalPages = (int)ceil($totalCount / $pageSize);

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
        $name = $item['name'] ?? null;
        if (!$name) return null;

        $price    = null;
        $wasPrice = null;
        $promo    = null;

        // PnP price structure
        $priceInfo = $item['price_info'] ?? $item['price'] ?? [];
        if (is_array($priceInfo)) {
            $price    = $priceInfo['final_price'] ?? $priceInfo['regular_price'] ?? null;
            $wasPrice = $priceInfo['regular_price'] ?? null;
            if ($price == $wasPrice) $wasPrice = null;
        } else {
            $price = $priceInfo;
        }

        // Smart Shopper promo
        $customAttrs = $item['custom_attributes'] ?? [];
        $promoAttr   = $this->findCustomAttr($customAttrs, 'smart_shopper_price');
        if ($promoAttr) {
            $wasPrice = $price;
            $price    = $promoAttr;
            $promo    = 'Smart Shopper';
        }

        // Pack size / unit
        $packSize = $this->findCustomAttr($customAttrs, 'pack_size')
                 ?? $this->findCustomAttr($customAttrs, 'volume_size')
                 ?? null;
        $uom      = $this->findCustomAttr($customAttrs, 'unit_of_measure') ?? null;
        $brand    = $this->findCustomAttr($customAttrs, 'brand_name')
                 ?? $item['manufacturer'] ?? null;
        $barcode  = $this->findCustomAttr($customAttrs, 'ean') ?? $item['sku'] ?? null;

        // House brand detection
        $isHouseBrand = $brand && stripos($brand, 'pick n pay') !== false;

        // Per-unit price
        $perUnit = $this->findCustomAttr($customAttrs, 'price_per_measure');

        return [
            'name'            => $this->normaliseProductName($name),
            'brand'           => $brand,
            'barcode'         => is_numeric($barcode) ? $barcode : null,
            'retailer_sku'    => $item['sku'],
            'price'           => (string)($price ?? 0),
            'was_price'       => $wasPrice ? (string)$wasPrice : null,
            'promo_label'     => $promo,
            'per_unit_price'  => $perUnit,
            'image_url'       => $item['thumbnail'] ?? $item['image'] ?? null,
            'category'        => $this->mapCategory($category),
            'sub_category'    => null,
            'pack_size'       => $packSize,
            'unit_of_measure' => $uom,
            'in_stock'        => ($item['is_salable'] ?? 1) == 1,
            'is_house_brand'  => $isHouseBrand,
            'detail_url'      => null,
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
        $xpath    = new DOMXPath($doc);

        // PnP product cards use data-product-id
        $cards = $xpath->query(
            '//li[contains(@class,"product-item")] | ' .
            '//div[contains(@class,"product-item-info")]'
        );

        foreach ($cards as $card) {
            $name  = $this->xpathText($xpath, './/*[contains(@class,"product-item-name")]', $card);
            $price = $this->xpathText($xpath, './/*[contains(@class,"price")] | .//*[@data-price-amount]', $card);
            $link  = $this->xpathAttr($xpath, './/a', 'href', $card);
            $img   = $this->xpathAttr($xpath, './/img', 'src', $card)
                   ?: $this->xpathAttr($xpath, './/img', 'data-src', $card);

            if (!$name) continue;

            $products[] = [
                'name'      => $this->normaliseProductName($name),
                'price'     => $price,
                'image_url' => $img ?: null,
                'detail_url'=> $link ?: null,
            ];
        }

        // JSON-LD fallback
        if (empty($products)) {
            return $this->extractJsonLd($html);
        }

        return $products;
    }

    public function parseProductPage(string $html, string $url): ?array
    {
        $products = $this->extractJsonLd($html);
        if (!empty($products)) return $products[0];

        $doc   = $this->loadDom($html);
        if (!$doc) return null;
        $xpath = new DOMXPath($doc);

        $name  = $this->xpathText($xpath, '//h1 | //*[@itemprop="name"]');
        $price = $this->xpathText($xpath, '//*[@data-price-amount] | //*[@itemprop="price"]/@content | //*[contains(@class,"price")]');
        $brand = $this->xpathText($xpath, '//*[@itemprop="brand"] | //*[contains(@class,"brand")]');
        $ean   = $this->extractBarcode($html);
        $img   = $xpath->evaluate('string(//meta[@property="og:image"]/@content)');

        if (!$name) return null;

        return [
            'name'      => $this->normaliseProductName($name),
            'brand'     => $brand ?: null,
            'barcode'   => $ean,
            'price'     => $price,
            'image_url' => $img ?: null,
        ];
    }

    // ═══════════════════════════════════════════════════
    //  HELPERS
    // ═══════════════════════════════════════════════════

    private function findCustomAttr(array $attrs, string $code): mixed
    {
        foreach ($attrs as $a) {
            if (($a['attribute_code'] ?? '') === $code) {
                return $a['value'] ?? null;
            }
        }
        return null;
    }

    private function extractJsonLd(string $html): array
    {
        $products = [];
        preg_match_all('/<script[^>]+type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/si', $html, $m);
        foreach ($m[1] as $block) {
            $data = json_decode(trim($block), true);
            if (!$data || ($data['@type'] ?? '') !== 'Product') continue;
            $offer = $data['offers'][0] ?? $data['offers'] ?? [];
            $products[] = [
                'name'      => $data['name'] ?? null,
                'brand'     => $data['brand']['name'] ?? null,
                'barcode'   => $data['gtin13'] ?? null,
                'price'     => (string)($offer['price'] ?? 0),
                'in_stock'  => ($offer['availability'] ?? '') !== 'https://schema.org/OutOfStock',
                'image_url' => is_array($data['image']) ? ($data['image'][0] ?? null) : ($data['image'] ?? null),
            ];
        }
        return array_filter($products, fn($p) => !empty($p['name']));
    }

    private function mapCategory(string $slug): string
    {
        return match($slug) {
            'fresh-produce'   => 'Produce',
            'meat-seafood'    => 'Meat & Seafood',
            'dairy-eggs'      => 'Dairy & Eggs',
            'bakery'          => 'Bakery',
            'frozen'          => 'Frozen',
            'pantry'          => 'Pantry',
            'breakfast'       => 'Breakfast',
            'beverages'       => 'Beverages',
            'snacks'          => 'Snacks',
            'household'       => 'Household',
            'health-beauty'   => 'Health & Beauty',
            'baby'            => 'Baby',
            'pet'             => 'Pet',
            'alcohol'         => 'Alcohol',
            default           => 'Other',
        };
    }

    private function loadDom(string $html): ?DOMDocument
    {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        @$doc->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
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
        if (!$nodes || !$nodes->length) return '';
        return $nodes->item(0)->getAttribute($attr) ?? '';
    }
}
