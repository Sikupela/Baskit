<?php
/**
 * basketZA API Entry Point
 * File: public/index.php
 *
 * Apache/.htaccess: RewriteRule ^(.*)$ index.php [QSA,L]
 * Nginx:            try_files $uri /index.php;
 */

declare(strict_types=1);

// ── Autoload ──
spl_autoload_register(function (string $class): void {
    $map = [
        'BasketZA\\Config\\Database'            => __DIR__ . '/../config/Database.php',
        'BasketZA\\Api\\Router'                 => __DIR__ . '/../api/Router.php',
        'BasketZA\\Api\\Request'                => __DIR__ . '/../api/Router.php',
        'BasketZA\\Api\\Response'               => __DIR__ . '/../api/Router.php',
        'BasketZA\\Middleware\\Auth'             => __DIR__ . '/../api/middleware/Auth.php',
        'BasketZA\\Optimizer\\BasketOptimizer'  => __DIR__ . '/../optimizer/BasketOptimizer.php',
        'BasketZA\\Optimizer\\PaydayEngine'     => __DIR__ . '/../optimizer/PaydayEngine.php',
        'BasketZA\\Controllers\\AuthController'     => __DIR__ . '/../api/controllers/Controllers.php',
        'BasketZA\\Controllers\\ProductController'  => __DIR__ . '/../api/controllers/Controllers.php',
        'BasketZA\\Controllers\\ListController'     => __DIR__ . '/../api/controllers/Controllers.php',
        'BasketZA\\Controllers\\OptimizeController' => __DIR__ . '/../api/controllers/Controllers.php',
        'BasketZA\\Controllers\\PaydayController'   => __DIR__ . '/../api/controllers/Controllers.php',
        'BasketZA\\Controllers\\RetailerController' => __DIR__ . '/../api/controllers/Controllers.php',
        'BasketZA\\Controllers\\AlertController'    => __DIR__ . '/../api/controllers/Controllers.php',
    ];

    if (isset($map[$class])) {
        require_once $map[$class];
    }
});

// ── CORS (adjust origins for production) ──
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowed = ['http://localhost:3000', 'https://basketza.co.za'];

if (in_array($origin, $allowed, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Credentials: true');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── Error handling ──
set_exception_handler(function (Throwable $e): never {
    error_log('[basketZA] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    \BasketZA\Api\Response::error(
        getenv('APP_ENV') === 'production' ? 'Internal server error' : $e->getMessage(),
        500
    );
});

// ── Use namespaces ──
use BasketZA\Api\{Router, Request};
use BasketZA\Controllers\{
    AuthController, ProductController, ListController,
    OptimizeController, PaydayController, RetailerController, AlertController
};

// ════════════════════════════════════════════════════════════
// ROUTES
// ════════════════════════════════════════════════════════════
$router = new Router();

// Auth
$router->add('POST',   '/api/auth/register',    [AuthController::class, 'register']);
$router->add('POST',   '/api/auth/login',        [AuthController::class, 'login']);
$router->add('POST',   '/api/auth/logout',       [AuthController::class, 'logout']);
$router->add('GET',    '/api/auth/me',           [AuthController::class, 'me']);
$router->add('PUT',    '/api/auth/profile',      [AuthController::class, 'updateProfile']);

// Products
$router->add('GET',    '/api/products/search',          [ProductController::class, 'search']);
$router->add('GET',    '/api/products/categories',      [ProductController::class, 'categories']);
$router->add('GET',    '/api/products/{id}/prices',     [ProductController::class, 'prices']);

// Shopping lists
$router->add('GET',    '/api/lists',                             [ListController::class, 'index']);
$router->add('POST',   '/api/lists',                             [ListController::class, 'create']);
$router->add('GET',    '/api/lists/{id}',                        [ListController::class, 'show']);
$router->add('POST',   '/api/lists/{id}/items',                  [ListController::class, 'addItem']);
$router->add('DELETE', '/api/lists/{list_id}/items/{item_id}',   [ListController::class, 'removeItem']);
$router->add('PATCH',  '/api/lists/{id}/items/{item_id}',        [ListController::class, 'updateItem']);

// Optimization — CORE IP
$router->add('POST',   '/api/optimize/list/{id}',   [OptimizeController::class, 'optimizeList']);
$router->add('POST',   '/api/optimize/quick',        [OptimizeController::class, 'quickOptimize']);

// Payday
$router->add('GET',    '/api/payday/plan',          [PaydayController::class, 'plan']);

// Retailers
$router->add('GET',    '/api/retailers',            [RetailerController::class, 'nearby']);
$router->add('GET',    '/api/retailers/{slug}/deals',[RetailerController::class, 'deals']);

// Alerts
$router->add('GET',    '/api/alerts',               [AlertController::class, 'index']);
$router->add('POST',   '/api/alerts/price-watch',   [AlertController::class, 'setPriceWatch']);
$router->add('PATCH',  '/api/alerts/{id}/read',     [AlertController::class, 'markRead']);

// ── Dispatch ──
$router->dispatch(Request::method(), Request::uri());
