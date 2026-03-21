<?php
/**
 * API Controllers — all route handlers for basketZA
 *
 * AuthController      — /api/auth/*
 * ProductController   — /api/products/*
 * ListController      — /api/lists/*
 * OptimizeController  — /api/optimize/*   ← core IP
 * PaydayController    — /api/payday/*
 * RetailerController  — /api/retailers/*
 * AlertController     — /api/alerts/*
 */

declare(strict_types=1);

namespace BasketZA\Controllers;

use BasketZA\Api\{Request, Response};
use BasketZA\Config\Database;
use BasketZA\Middleware\Auth;
use BasketZA\Optimizer\{BasketOptimizer, PaydayEngine};

// ══════════════════════════════════════════════════════════════
// AUTH
// ══════════════════════════════════════════════════════════════

class AuthController
{
    /** POST /api/auth/register */
    public static function register(): never
    {
        $email = trim((string)Request::input('email'));
        $name  = trim((string)Request::input('name', ''));
        $pass  = (string)Request::input('password');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('Invalid email address');
        }
        if (strlen($pass) < 8) {
            Response::error('Password must be at least 8 characters');
        }

        $db = Database::getInstance();

        if ($db->fetchScalar("SELECT id FROM users WHERE email = :e", [':e' => $email])) {
            Response::error('Email already registered', 409);
        }

        $userId = $db->fetchScalar(
            "INSERT INTO users (email, name, password_hash)
             VALUES (:email, :name, :hash) RETURNING id",
            [':email' => $email, ':name' => $name, ':hash' => Auth::hashPassword($pass)]
        );

        // Create default profile
        $db->execute(
            "INSERT INTO user_profiles (user_id) VALUES (:uid)",
            [':uid' => $userId]
        );

        $token = Auth::createSession((string)$userId);

        Response::created(['token' => $token, 'user_id' => $userId, 'email' => $email]);
    }

    /** POST /api/auth/login */
    public static function login(): never
    {
        $email = trim((string)Request::input('email'));
        $pass  = (string)Request::input('password');

        $db  = Database::getInstance();
        $row = $db->fetchOne(
            "SELECT id, password_hash, name FROM users WHERE email = :e",
            [':e' => $email]
        );

        if (!$row || !Auth::verifyPassword($pass, $row['password_hash'])) {
            Response::error('Invalid email or password', 401);
        }

        $token = Auth::createSession((string)$row['id']);

        Response::ok(['token' => $token, 'user_id' => $row['id'], 'name' => $row['name']]);
    }

    /** POST /api/auth/logout */
    public static function logout(): never
    {
        $token = Request::bearerToken() ?? '';
        Auth::revoke($token);
        Response::ok(['message' => 'Logged out']);
    }

    /** GET /api/auth/me */
    public static function me(): never
    {
        $user = Auth::require();
        $db   = Database::getInstance();
        $profile = $db->fetchOne(
            "SELECT * FROM user_profiles WHERE user_id = :uid",
            [':uid' => $user['user_id']]
        );
        Response::ok(['user' => $user, 'profile' => $profile]);
    }

    /** PUT /api/auth/profile */
    public static function updateProfile(): never
    {
        $user = Auth::require();
        $db   = Database::getInstance();

        $fields = ['latitude','longitude','location_label','monthly_budget',
                   'payday_day','prefer_generic'];
        $sets   = [];
        $params = [':uid' => $user['user_id']];

        foreach ($fields as $f) {
            $val = Request::input($f);
            if ($val !== null) {
                $sets[]    = "$f = :$f";
                $params[":$f"] = $val;
            }
        }

        if (!empty($sets)) {
            $db->execute(
                "UPDATE user_profiles SET " . implode(', ', $sets) . ", updated_at = NOW()
                  WHERE user_id = :uid",
                $params
            );
        }

        Response::ok(['updated' => true]);
    }
}

// ══════════════════════════════════════════════════════════════
// PRODUCTS
// ══════════════════════════════════════════════════════════════

class ProductController
{
    /** GET /api/products/search?q=milk&limit=10 */
    public static function search(): never
    {
        Auth::require();
        $q      = trim((string)Request::get('q', ''));
        $limit  = min(50, (int)Request::get('limit', 20));
        $catId  = Request::get('category');

        if (strlen($q) < 2) {
            Response::error('Search query must be at least 2 characters');
        }

        $db     = Database::getInstance();
        $params = [':q' => $q, ':ql' => "%{$q}%", ':limit' => $limit];
        $catSql = '';

        if ($catId) {
            $catSql = 'AND p.category_id = :cat';
            $params[':cat'] = $catId;
        }

        $products = $db->fetchAll(
            "SELECT p.id, p.name, p.generic_name, p.unit, p.unit_size,
                    c.name AS category, b.name AS brand, b.is_generic,
                    (SELECT MIN(pr.price) FROM prices pr WHERE pr.product_id = p.id) AS min_price,
                    (SELECT MAX(pr.price) FROM prices pr WHERE pr.product_id = p.id) AS max_price
               FROM products p
               LEFT JOIN categories c ON c.id = p.category_id
               LEFT JOIN brands     b ON b.id = p.brand_id
              WHERE p.is_active = TRUE
                AND (p.name ILIKE :ql OR p.generic_name ILIKE :ql
                     OR to_tsvector('english', p.name) @@ plainto_tsquery(:q))
                $catSql
              ORDER BY ts_rank(to_tsvector('english', p.name), plainto_tsquery(:q)) DESC
              LIMIT :limit",
            $params
        );

        Response::ok(['products' => $products, 'count' => count($products)]);
    }

    /** GET /api/products/{id}/prices */
    public static function prices(array $params): never
    {
        Auth::require();
        $productId = $params['id'];
        $db        = Database::getInstance();

        $prices = $db->fetchAll(
            "SELECT pr.retailer_id, r.name AS retailer_name, r.slug,
                    pr.price, pr.was_price, pr.on_promotion, pr.promo_label,
                    pr.promo_ends, pr.in_store, pr.online, pr.scraped_at
               FROM prices    pr
               JOIN retailers r  ON r.id = pr.retailer_id
              WHERE pr.product_id = :pid
              ORDER BY pr.price ASC",
            [':pid' => $productId]
        );

        // Price history (last 30 days)
        $history = $db->fetchAll(
            "SELECT retailer_id, price, recorded_at
               FROM price_history
              WHERE product_id = :pid
                AND recorded_at >= CURRENT_DATE - 30
              ORDER BY recorded_at ASC",
            [':pid' => $productId]
        );

        Response::ok(['prices' => $prices, 'history' => $history]);
    }

    /** GET /api/products/categories */
    public static function categories(): never
    {
        Auth::require();
        $db = Database::getInstance();
        $cats = $db->fetchAll("SELECT * FROM categories ORDER BY sort_order");
        Response::ok(['categories' => $cats]);
    }
}

// ══════════════════════════════════════════════════════════════
// SHOPPING LISTS
// ══════════════════════════════════════════════════════════════

class ListController
{
    /** GET /api/lists */
    public static function index(): never
    {
        $user = Auth::require();
        $db   = Database::getInstance();

        $lists = $db->fetchAll(
            "SELECT l.id, l.name, l.is_active, l.created_at,
                    COUNT(li.id) AS item_count
               FROM shopping_lists l
               LEFT JOIN list_items li ON li.list_id = l.id
              WHERE l.user_id = :uid
              GROUP BY l.id
              ORDER BY l.created_at DESC",
            [':uid' => $user['user_id']]
        );

        Response::ok(['lists' => $lists]);
    }

    /** POST /api/lists */
    public static function create(): never
    {
        $user = Auth::require();
        $name = trim((string)Request::input('name', 'My List'));
        $db   = Database::getInstance();

        $id = $db->fetchScalar(
            "INSERT INTO shopping_lists (user_id, name) VALUES (:uid, :name) RETURNING id",
            [':uid' => $user['user_id'], ':name' => $name]
        );

        Response::created(['id' => $id, 'name' => $name]);
    }

    /** GET /api/lists/{id} */
    public static function show(array $params): never
    {
        $user   = Auth::require();
        $listId = $params['id'];
        $db     = Database::getInstance();

        $list = $db->fetchOne(
            "SELECT * FROM shopping_lists WHERE id = :id AND user_id = :uid",
            [':id' => $listId, ':uid' => $user['user_id']]
        );
        if (!$list) Response::notFound('Shopping list');

        $items = $db->fetchAll(
            "SELECT li.*,
                    p.name AS product_name, p.unit, p.unit_size, p.generic_name,
                    c.name AS category,
                    b.name AS brand,
                    (SELECT MIN(pr.price) FROM prices pr WHERE pr.product_id = li.product_id) AS min_price
               FROM list_items li
               LEFT JOIN products   p ON p.id = li.product_id
               LEFT JOIN categories c ON c.id = p.category_id
               LEFT JOIN brands     b ON b.id = p.brand_id
              WHERE li.list_id = :lid
              ORDER BY li.sort_order, li.created_at",
            [':lid' => $listId]
        );

        Response::ok(['list' => $list, 'items' => $items]);
    }

    /** POST /api/lists/{id}/items */
    public static function addItem(array $params): never
    {
        $user    = Auth::require();
        $listId  = $params['id'];
        $db      = Database::getInstance();

        // Verify list belongs to user
        $list = $db->fetchOne(
            "SELECT id FROM shopping_lists WHERE id = :id AND user_id = :uid",
            [':id' => $listId, ':uid' => $user['user_id']]
        );
        if (!$list) Response::notFound('Shopping list');

        $productId   = Request::input('product_id');
        $customName  = Request::input('custom_name');
        $qty         = (float)(Request::input('qty', 1));
        $brandId     = Request::input('preferred_brand_id');
        $retailerId  = Request::input('preferred_retailer');
        $inStoreOnly = (bool)Request::input('in_store_only', false);
        $deliverable = (bool)Request::input('delivery_eligible', true);

        $id = $db->fetchScalar(
            "INSERT INTO list_items
                (list_id, product_id, custom_name, quantity,
                 preferred_brand_id, preferred_retailer, in_store_only, delivery_eligible)
             VALUES (:lid, :pid, :cn, :qty, :bid, :rid, :iso, :de)
             RETURNING id",
            [
                ':lid' => $listId,
                ':pid' => $productId,
                ':cn'  => $customName,
                ':qty' => $qty,
                ':bid' => $brandId,
                ':rid' => $retailerId,
                ':iso' => $inStoreOnly ? 'true' : 'false',
                ':de'  => $deliverable ? 'true' : 'false',
            ]
        );

        Response::created(['item_id' => $id]);
    }

    /** DELETE /api/lists/{list_id}/items/{item_id} */
    public static function removeItem(array $params): never
    {
        $user   = Auth::require();
        $db     = Database::getInstance();

        // Verify ownership
        $ok = $db->fetchScalar(
            "SELECT li.id FROM list_items li
               JOIN shopping_lists sl ON sl.id = li.list_id
              WHERE li.id = :iid AND sl.user_id = :uid",
            [':iid' => $params['item_id'], ':uid' => $user['user_id']]
        );
        if (!$ok) Response::notFound('Item');

        $db->execute("DELETE FROM list_items WHERE id = :id", [':id' => $params['item_id']]);
        Response::ok(['deleted' => true]);
    }

    /** PATCH /api/lists/{id}/items/{item_id} */
    public static function updateItem(array $params): never
    {
        $user = Auth::require();
        $db   = Database::getInstance();

        $ok = $db->fetchScalar(
            "SELECT li.id FROM list_items li
               JOIN shopping_lists sl ON sl.id = li.list_id
              WHERE li.id = :iid AND sl.user_id = :uid",
            [':iid' => $params['item_id'], ':uid' => $user['user_id']]
        );
        if (!$ok) Response::notFound('Item');

        $updates = [];
        $parms   = [':id' => $params['item_id']];

        foreach (['quantity','is_checked','sort_order','preferred_retailer'] as $f) {
            $v = Request::input($f);
            if ($v !== null) {
                $updates[] = "$f = :$f";
                $parms[":$f"] = $v;
            }
        }

        if (!empty($updates)) {
            $db->execute("UPDATE list_items SET " . implode(',', $updates) . " WHERE id = :id", $parms);
        }

        Response::ok(['updated' => true]);
    }
}

// ══════════════════════════════════════════════════════════════
// OPTIMIZE  — Core IP endpoint
// ══════════════════════════════════════════════════════════════

class OptimizeController
{
    /**
     * POST /api/optimize/list/{id}
     *
     * Body (optional):
     *   strategy       string  'single'|'split'|'delivery'|'all'  default 'all'
     *   budget         float   ZAR budget constraint
     *   max_stores     int     max stores in split (default 3)
     *   delivery_info  bool    include delivery options
     */
    public static function optimizeList(array $params): never
    {
        $user   = Auth::require();
        $listId = $params['id'];
        $db     = Database::getInstance();

        // Load list items
        $list = $db->fetchOne(
            "SELECT * FROM shopping_lists WHERE id = :id AND user_id = :uid",
            [':id' => $listId, ':uid' => $user['user_id']]
        );
        if (!$list) Response::notFound('Shopping list');

        $rawItems = $db->fetchAll(
            "SELECT li.id, li.product_id, li.custom_name, li.quantity,
                    COALESCE(p.name, li.custom_name) AS name,
                    li.delivery_eligible, li.in_store_only
               FROM list_items li
               LEFT JOIN products p ON p.id = li.product_id
              WHERE li.list_id = :lid AND li.is_checked = FALSE",
            [':lid' => $listId]
        );

        if (empty($rawItems)) {
            Response::error('Shopping list is empty');
        }

        // Check for fresh cached result
        $cached = $db->fetchOne(
            "SELECT result_payload FROM optimization_results
              WHERE list_id = :lid AND expires_at > NOW()
              ORDER BY computed_at DESC LIMIT 1",
            [':lid' => $listId]
        );

        if ($cached && !Request::input('force_refresh')) {
            $payload = json_decode($cached['result_payload'], true);
            $payload['from_cache'] = true;
            Response::ok($payload);
        }

        // Build items array for optimizer
        $items = array_map(fn($r) => [
            'id'       => $r['product_id'] ?? $r['id'],
            'name'     => $r['name'],
            'qty'      => (float)$r['quantity'],
            'priority' => 5, // default; could load from item metadata
        ], $rawItems);

        // Build price map: [product_id => [retailer_id => price]]
        $productIds = array_filter(array_column($rawItems, 'product_id'));
        $priceMap   = self::buildPriceMap($productIds, $db);

        // Options
        $options = [
            'max_stores' => (int)Request::input('max_stores', 3),
        ];

        if (Request::input('delivery_info')) {
            $options['delivery_retailers'] = self::loadDeliveryInfo($db);
        }

        // Run optimizer
        $optimizer = new BasketOptimizer(
            storeVisitPenalty: 15.0,
            maxStores: $options['max_stores'],
            minItemsPerStore: 3
        );

        $budget = Request::input('budget') ? (float)Request::input('budget') : null;

        $result = $budget
            ? $optimizer->optimiseForBudget($items, $priceMap, $budget, $options)
            : $optimizer->optimise($items, $priceMap, $options);

        // Enrich with retailer names
        $result = self::enrichWithRetailerNames($result, $db);

        // Cache result
        $db->execute(
            "INSERT INTO optimization_results
                (list_id, user_id, strategy, total_cost, savings_vs_worst, store_count, result_payload)
             VALUES (:lid, :uid, :strat, :cost, :sav, :stores, :payload)",
            [
                ':lid'     => $listId,
                ':uid'     => $user['user_id'],
                ':strat'   => $result['best_strategy'] ?? 'all',
                ':cost'    => $result['best_total']    ?? 0,
                ':sav'     => $result['max_savings']   ?? 0,
                ':stores'  => $result['strategies']['split']['store_count'] ?? 1,
                ':payload' => json_encode($result),
            ]
        );

        Response::ok($result);
    }

    /**
     * POST /api/optimize/quick
     * Optimize a custom item list without saving to DB.
     * Body: { items: [{id, name, qty}], prices: {item_id: {retailer_id: price}} }
     */
    public static function quickOptimize(): never
    {
        Auth::require();

        $items    = Request::input('items', []);
        $prices   = Request::input('prices', []);
        $budget   = Request::input('budget') ? (float)Request::input('budget') : null;
        $maxStores= (int)Request::input('max_stores', 3);

        if (empty($items)) Response::error('No items provided');

        $optimizer = new BasketOptimizer(15.0, $maxStores, 3);
        $result    = $budget
            ? $optimizer->optimiseForBudget($items, $prices, $budget)
            : $optimizer->optimise($items, $prices, ['max_stores' => $maxStores]);

        Response::ok($result);
    }

    // ── Helpers ──

    private static function buildPriceMap(array $productIds, $db): array
    {
        if (empty($productIds)) return [];

        $placeholders = implode(',', array_fill(0, count($productIds), '?'));

        $rows = $db->fetchAll(
            "SELECT product_id, retailer_id, price
               FROM prices
              WHERE product_id IN ($placeholders)
                AND (valid_until IS NULL OR valid_until > NOW())",
            array_values($productIds)
        );

        $map = [];
        foreach ($rows as $row) {
            $map[$row['product_id']][$row['retailer_id']] = (float)$row['price'];
        }
        return $map;
    }

    private static function loadDeliveryInfo($db): array
    {
        $rows = $db->fetchAll(
            "SELECT id, delivery_fee, delivery_min
               FROM retailers WHERE has_delivery = TRUE AND is_active = TRUE"
        );
        $info = [];
        foreach ($rows as $r) {
            $info[$r['id']] = ['fee' => (float)$r['delivery_fee'], 'min_order' => (float)$r['delivery_min']];
        }
        return $info;
    }

    private static function enrichWithRetailerNames(array $result, $db): array
    {
        // Collect all retailer IDs referenced in the result
        $rIds = [];

        $collectIds = function (array $node) use (&$rIds, &$collectIds) {
            foreach ($node as $k => $v) {
                if ($k === 'retailer_id' && is_string($v)) $rIds[$v] = true;
                if (is_array($v)) $collectIds($v);
            }
        };
        $collectIds($result);

        if (empty($rIds)) return $result;

        $placeholders = implode(',', array_fill(0, count($rIds), '?'));
        $retailers    = $db->fetchAll(
            "SELECT id, name, slug, has_delivery, delivery_fee FROM retailers WHERE id IN ($placeholders)",
            array_keys($rIds)
        );

        $rMap = [];
        foreach ($retailers as $r) { $rMap[$r['id']] = $r; }

        // Recursive replace retailer_id with enriched object
        $enrich = function (array $node) use (&$enrich, $rMap): array {
            foreach ($node as $k => &$v) {
                if ($k === 'retailer_id' && isset($rMap[$v])) {
                    $node['retailer'] = $rMap[$v];
                }
                if (is_array($v)) $v = $enrich($v);
            }
            return $node;
        };

        return $enrich($result);
    }
}

// ══════════════════════════════════════════════════════════════
// PAYDAY
// ══════════════════════════════════════════════════════════════

class PaydayController
{
    /** GET /api/payday/plan */
    public static function plan(): never
    {
        $user = Auth::require();
        $db   = Database::getInstance();

        $profile = $db->fetchOne(
            "SELECT payday_day, monthly_budget FROM user_profiles WHERE user_id = :uid",
            [':uid' => $user['user_id']]
        );

        if (!$profile || !$profile['payday_day']) {
            Response::error('Please set your payday day in your profile first');
        }

        // Sum spent this month from purchase history
        $spent = (float)($db->fetchScalar(
            "SELECT COALESCE(SUM(total_spent), 0)
               FROM purchase_history
              WHERE user_id = :uid AND month_year = TO_CHAR(NOW(), 'YYYY-MM')",
            [':uid' => $user['user_id']]
        ) ?? 0);

        $engine = new PaydayEngine();
        $plan   = $engine->generatePlan(
            (int)$profile['payday_day'],
            (float)($profile['monthly_budget'] ?? 3000),
            $spent
        );

        Response::ok($plan);
    }
}

// ══════════════════════════════════════════════════════════════
// RETAILERS
// ══════════════════════════════════════════════════════════════

class RetailerController
{
    /** GET /api/retailers?lat=-27.8&lon=25.1 */
    public static function nearby(): never
    {
        Auth::require();

        $lat = Request::get('lat') ? (float)Request::get('lat') : null;
        $lon = Request::get('lon') ? (float)Request::get('lon') : null;

        $db = Database::getInstance();

        if ($lat && $lon) {
            $locations = $db->fetchAll(
                "SELECT rl.id, rl.branch_name, rl.latitude, rl.longitude,
                        rl.address, rl.hours, rl.has_delivery,
                        r.id AS retailer_id, r.name, r.slug, r.has_delivery AS chain_delivery,
                        r.delivery_fee,
                        ROUND(haversine(:lat, :lon, rl.latitude, rl.longitude)::numeric, 2) AS distance_km
                   FROM retailer_locations rl
                   JOIN retailers r ON r.id = rl.retailer_id
                  WHERE rl.is_active = TRUE
                    AND haversine(:lat2, :lon2, rl.latitude, rl.longitude) <= 25
                  ORDER BY distance_km ASC
                  LIMIT 20",
                [':lat' => $lat, ':lon' => $lon, ':lat2' => $lat, ':lon2' => $lon]
            );

            Response::ok(['locations' => $locations, 'user_lat' => $lat, 'user_lon' => $lon]);
        }

        // No coords — return all retailers
        $retailers = $db->fetchAll(
            "SELECT id, name, slug, has_delivery, delivery_fee, delivery_min
               FROM retailers WHERE is_active = TRUE ORDER BY name"
        );
        Response::ok(['retailers' => $retailers]);
    }

    /** GET /api/retailers/{slug}/deals */
    public static function deals(array $params): never
    {
        Auth::require();
        $db   = Database::getInstance();
        $slug = $params['slug'];

        $deals = $db->fetchAll(
            "SELECT p.id, p.name, p.generic_name, p.unit, p.unit_size,
                    pr.price, pr.was_price, pr.promo_label, pr.promo_ends,
                    c.name AS category,
                    ROUND(((pr.was_price - pr.price) / pr.was_price * 100)::numeric, 1) AS discount_pct
               FROM prices    pr
               JOIN products  p ON p.id = pr.product_id
               JOIN retailers r ON r.id = pr.retailer_id
               LEFT JOIN categories c ON c.id = p.category_id
              WHERE r.slug = :slug
                AND pr.on_promotion = TRUE
                AND (pr.promo_ends IS NULL OR pr.promo_ends >= CURRENT_DATE)
              ORDER BY discount_pct DESC NULLS LAST
              LIMIT 30",
            [':slug' => $slug]
        );

        Response::ok(['deals' => $deals, 'retailer' => $slug]);
    }
}

// ══════════════════════════════════════════════════════════════
// ALERTS
// ══════════════════════════════════════════════════════════════

class AlertController
{
    /** GET /api/alerts */
    public static function index(): never
    {
        $user = Auth::require();
        $db   = Database::getInstance();

        $notifications = $db->fetchAll(
            "SELECT * FROM notifications
              WHERE user_id = :uid
              ORDER BY created_at DESC
              LIMIT 50",
            [':uid' => $user['user_id']]
        );

        Response::ok(['notifications' => $notifications]);
    }

    /** POST /api/alerts/price-watch */
    public static function setPriceWatch(): never
    {
        $user      = Auth::require();
        $productId = Request::input('product_id');
        $target    = Request::input('target_price') ? (float)Request::input('target_price') : null;
        $retailer  = Request::input('retailer_id');

        if (!$productId) Response::error('product_id required');

        $db = Database::getInstance();
        $id = $db->fetchScalar(
            "INSERT INTO price_alerts (user_id, product_id, target_price, retailer_id)
             VALUES (:uid, :pid, :price, :rid) RETURNING id",
            [':uid' => $user['user_id'], ':pid' => $productId,
             ':price' => $target, ':rid' => $retailer]
        );

        Response::created(['alert_id' => $id]);
    }

    /** PATCH /api/alerts/{id}/read */
    public static function markRead(array $params): never
    {
        $user = Auth::require();
        $db   = Database::getInstance();

        $db->execute(
            "UPDATE notifications SET is_read = TRUE
              WHERE id = :id AND user_id = :uid",
            [':id' => $params['id'], ':uid' => $user['user_id']]
        );

        Response::ok(['updated' => true]);
    }
}
