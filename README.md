# Baskit 🛒

**SA grocery price comparison & basket optimiser**

Compare prices across Checkers, Pick n Pay, Woolworths, Shoprite, Makro and SPAR — and find the cheapest combination of stores for your weekly shop.

---

## What it does

- **Scrapes** live prices from all major SA retailers 3× per day
- **Optimises** your shopping list across up to 3 stores using a greedy + simulated annealing algorithm
- **Tracks** price history and fires alerts when watched items drop
- **Plans** around your payday with deal-cycle awareness (Wednesday specials, Makro fortnightly)

## Repository structure

```
Baskit/
├── frontend/
│   └── index.html              ← Full 5-screen mobile app prototype (open in browser)
│
└── backend/
    ├── public/
    │   └── index.php           ← Entry point — all API routes defined here
    ├── api/
    │   ├── Router.php          ← Regex router + Request/Response helpers
    │   ├── controllers/
    │   │   └── Controllers.php ← Auth, Products, Lists, Optimize, Payday, Retailers, Alerts
    │   └── middleware/
    │       └── Auth.php        ← Bearer token auth (Argon2id, 96-char hex tokens)
    ├── config/
    │   └── Database.php        ← PDO singleton
    ├── optimizer/
    │   ├── BasketOptimizer.php ← v1: greedy + local search + prune
    │   ├── PaydayEngine.php    ← Payday timing + SA deal cycle intelligence
    │   └── v2/
    │       └── BasketOptimizerV2.php  ← v2: + unit normalisation + simulated annealing + multi-objective scoring
    ├── scrapers/
    │   ├── base/
    │   │   └── BaseScraper.php ← Rate limiting, circuit breaker, token bucket, robots.txt
    │   ├── retailers/
    │   │   ├── CheckersScraper.php   ← Contentstack/Algolia JSON API + HTML fallback
    │   │   ├── PnPScraper.php        ← Magento REST API + HTML fallback
    │   │   └── Retailers.php         ← Woolworths, Shoprite, Makro, SPAR scrapers
    │   └── pipeline/
    │       └── ScraperPipeline.php   ← Orchestration, scheduling, price-change alerts
    ├── database/
    │   ├── migrations/
    │   │   ├── 001_initial_schema.sql   ← Full schema: 17 tables, indexes, views, functions
    │   │   └── 002_performance_and_views.sql  ← Materialized views, partitioning, pg_cron
    │   ├── 001_schema.sql       ← Legacy schema (superseded by migrations/)
    │   ├── 002_seed_data.sql    ← Seed: retailers, locations, sample prices
    │   └── migrate.php          ← CLI migration runner
    └── tests/
        └── OptimizerTest.php   ← Algorithm test suite
```

## Quick start

### Requirements
- PHP 8.2+
- PostgreSQL 15+
- Extensions: `uuid-ossp`, `pg_trgm`, `unaccent`, `btree_gin`

### Setup

```bash
# 1. Clone
git clone https://github.com/YOUR_USERNAME/Baskit.git
cd Baskit/backend

# 2. Configure environment
cp .env.example .env
# Edit .env with your DB credentials

# 3. Run migrations
php database/migrate.php

# 4. Start dev server
php -S localhost:8000 -t public/

# 5. Run scrapers manually (cron runs 3×/day in production)
php scrapers/pipeline/ScraperPipeline.php all
```

### Environment variables

```env
DB_HOST=localhost
DB_PORT=5432
DB_NAME=baskit
DB_USER=baskit
DB_PASS=your_password
APP_ENV=development
SLACK_WEBHOOK=https://hooks.slack.com/... (optional)
```

## API endpoints (20 routes)

| Method | Path | Description |
|--------|------|-------------|
| POST | `/api/auth/register` | Create account |
| POST | `/api/auth/login` | Get bearer token |
| GET  | `/api/products/search?q=` | Search products |
| GET  | `/api/products/{id}/prices` | All retailer prices for a product |
| GET  | `/api/lists` | Get user's shopping lists |
| POST | `/api/lists/{id}/items` | Add item to list |
| POST | `/api/optimize/list/{id}` | Optimise a list (split/single/delivery) |
| POST | `/api/optimize/quick` | Ad-hoc optimisation with inline items |
| GET  | `/api/payday/plan` | Full payday plan with calendar + alerts |
| GET  | `/api/retailers?lat=&lon=` | Nearby retailers with distance |
| GET  | `/api/alerts` | User price alerts |
| POST | `/api/alerts/price-watch` | Watch a product for price drops |

## Frontend prototype

Open `frontend/index.html` directly in any browser — no server needed. Fully interactive with all 5 screens:

- **Home** — savings hero, deals carousel, nearby stores
- **My List** — budget tracker, item checking, category filters
- **Compare** — split optimizer result, retailer price bars
- **Payday** — interactive calendar, shopping alerts, insights
- **Profile** — preferences, retailer toggles, account settings

## Scraper cron (production)

```cron
# Runs 3× daily, aligned to retailer deal-cycle resets
0 6,14,22 * * * php /var/www/baskit/backend/scrapers/pipeline/ScraperPipeline.php all >> /var/log/baskit/scraper.log 2>&1
```

## Algorithm

The basket optimiser runs in up to 7 phases:

1. **Unit normalisation** — price-per-100g/ml for fair bulk comparison
2. **Greedy init** — assign each item to cheapest retailer O(N×M)
3. **Consolidation** — eliminate stores with fewer than `min_items` items
4. **Local search** — iterative item swaps until no improvement (up to 500 passes)
5. **Simulated annealing** — for baskets with 20+ items, escape local optima
6. **Multi-objective scoring** — Cost 60% + Convenience 20% + Trust 10% + Promos 10%
7. **Budget mode** — drop lowest-priority items, try house-brand substitution first

---

Built with PHP 8.2 · PostgreSQL 15 · vanilla HTML/CSS/JS
