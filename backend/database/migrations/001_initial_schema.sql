-- =============================================================================
-- basketZA — Complete PostgreSQL Schema
-- Migration: 001_initial_schema.sql
-- =============================================================================

BEGIN;

-- ---------------------------------------------------------------------------
-- Extensions
-- ---------------------------------------------------------------------------
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";
CREATE EXTENSION IF NOT EXISTS "pg_trgm";    -- fuzzy text search
CREATE EXTENSION IF NOT EXISTS "unaccent";   -- accent-insensitive search
CREATE EXTENSION IF NOT EXISTS "btree_gin";  -- GIN indexes on scalars

-- ---------------------------------------------------------------------------
-- Schema versioning
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS schema_migrations (
    version     VARCHAR(20) PRIMARY KEY,
    applied_at  TIMESTAMPTZ DEFAULT NOW()
);

-- ---------------------------------------------------------------------------
-- USERS
-- ---------------------------------------------------------------------------
CREATE TABLE users (
    id                 BIGSERIAL PRIMARY KEY,
    uuid               UUID DEFAULT uuid_generate_v4() UNIQUE NOT NULL,
    email              VARCHAR(255) UNIQUE NOT NULL,
    password_hash      VARCHAR(255) NOT NULL,
    display_name       VARCHAR(100),
    is_active          BOOLEAN DEFAULT TRUE,
    email_verified     BOOLEAN DEFAULT FALSE,
    last_login_at      TIMESTAMPTZ,
    created_at         TIMESTAMPTZ DEFAULT NOW(),
    updated_at         TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE user_profiles (
    user_id                  BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    monthly_budget           NUMERIC(10,2),
    payday_day               SMALLINT CHECK (payday_day BETWEEN 1 AND 31),
    location_lat             DECIMAL(9,6),
    location_lng             DECIMAL(9,6),
    location_suburb          VARCHAR(100),
    location_province        VARCHAR(50),
    prefer_house_brands      BOOLEAN DEFAULT FALSE,
    prefer_delivery          BOOLEAN DEFAULT FALSE,
    max_stores               SMALLINT DEFAULT 3,
    delivery_eligible        BOOLEAN DEFAULT FALSE,
    preferred_retailers      TEXT[],   -- e.g. {'checkers','pnp'}
    dietary_preferences      TEXT[],   -- e.g. {'halal','vegetarian'}
    push_token               VARCHAR(255),
    notification_prefs       JSONB DEFAULT '{"price_alerts":true,"payday":true,"deals":true}'::jsonb,
    updated_at               TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE sessions (
    id            BIGSERIAL PRIMARY KEY,
    user_id       BIGINT REFERENCES users(id) ON DELETE CASCADE,
    token         CHAR(96) UNIQUE NOT NULL,
    device_info   JSONB,
    ip_address    INET,
    created_at    TIMESTAMPTZ DEFAULT NOW(),
    expires_at    TIMESTAMPTZ DEFAULT NOW() + INTERVAL '30 days',
    last_used_at  TIMESTAMPTZ DEFAULT NOW()
);

CREATE INDEX idx_sessions_token ON sessions(token);
CREATE INDEX idx_sessions_user  ON sessions(user_id) WHERE expires_at > NOW();

-- ---------------------------------------------------------------------------
-- RETAILERS
-- ---------------------------------------------------------------------------
CREATE TABLE retailers (
    id              BIGSERIAL PRIMARY KEY,
    slug            VARCHAR(50) UNIQUE NOT NULL,
    name            VARCHAR(100) NOT NULL,
    logo_url        VARCHAR(500),
    website_url     VARCHAR(500),
    color_hex       CHAR(7),
    has_delivery    BOOLEAN DEFAULT FALSE,
    delivery_fee    NUMERIC(8,2),
    delivery_min_order NUMERIC(10,2),
    delivery_eta_mins  SMALLINT,
    deal_cycle_day  SMALLINT,    -- day of week (1=Mon, 7=Sun) for weekly deal reset
    deal_cycle_type VARCHAR(20) DEFAULT 'weekly',  -- weekly, fortnightly, monthly
    scraper_class   VARCHAR(100),
    is_active       BOOLEAN DEFAULT TRUE,
    created_at      TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE retailer_locations (
    id              BIGSERIAL PRIMARY KEY,
    retailer_id     BIGINT REFERENCES retailers(id) ON DELETE CASCADE,
    store_code      VARCHAR(50),
    name            VARCHAR(150),
    address         TEXT,
    suburb          VARCHAR(100),
    city            VARCHAR(100),
    province        VARCHAR(50),
    postal_code     VARCHAR(10),
    lat             DECIMAL(9,6),
    lng             DECIMAL(9,6),
    phone           VARCHAR(20),
    trading_hours   JSONB,   -- {"mon":"08:00-20:00", ...}
    is_flagship     BOOLEAN DEFAULT FALSE,   -- one flagship per retailer for national prices
    is_active       BOOLEAN DEFAULT TRUE,
    created_at      TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (retailer_id, store_code)
);

CREATE INDEX idx_retailer_locations_geo ON retailer_locations USING GIST (
    point(lng, lat)
);
CREATE INDEX idx_retailer_locations_retailer ON retailer_locations(retailer_id) WHERE is_active;

-- ---------------------------------------------------------------------------
-- PRODUCTS
-- ---------------------------------------------------------------------------
CREATE TABLE categories (
    id          BIGSERIAL PRIMARY KEY,
    slug        VARCHAR(100) UNIQUE NOT NULL,
    name        VARCHAR(100) NOT NULL,
    parent_id   BIGINT REFERENCES categories(id),
    icon_name   VARCHAR(50),
    sort_order  SMALLINT DEFAULT 0
);

CREATE TABLE products (
    id                    BIGSERIAL PRIMARY KEY,
    uuid                  UUID DEFAULT uuid_generate_v4() UNIQUE NOT NULL,
    name                  VARCHAR(500) NOT NULL,
    brand                 VARCHAR(200),
    barcode               VARCHAR(20) UNIQUE,
    category_id           BIGINT REFERENCES categories(id),
    category              VARCHAR(100),       -- denormalised for speed
    sub_category          VARCHAR(100),
    pack_size             NUMERIC(10,3),
    unit_of_measure       VARCHAR(20),        -- g, kg, ml, l, units
    image_url             VARCHAR(1000),
    thumbnail_url         VARCHAR(1000),
    description           TEXT,
    is_generic            BOOLEAN DEFAULT FALSE,
    is_house_brand        BOOLEAN DEFAULT FALSE,
    house_brand_of        BIGINT REFERENCES products(id),  -- national brand equivalent
    dietary_flags         TEXT[],             -- {'halal','vegetarian','vegan','kosher'}
    allergens             TEXT[],
    retailer_product_id   VARCHAR(100),       -- retailer's own SKU/product code
    retailer_slug         VARCHAR(50),        -- which retailer this product_id belongs to
    search_vector         TSVECTOR,
    created_at            TIMESTAMPTZ DEFAULT NOW(),
    updated_at            TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (retailer_product_id, retailer_slug)
);

-- Full-text search with SA English + Afrikaans support
CREATE INDEX idx_products_search   ON products USING GIN(search_vector);
CREATE INDEX idx_products_name_trgm ON products USING GIN(name gin_trgm_ops);
CREATE INDEX idx_products_barcode   ON products(barcode) WHERE barcode IS NOT NULL;
CREATE INDEX idx_products_brand     ON products(brand) WHERE brand IS NOT NULL;
CREATE INDEX idx_products_category  ON products(category);

-- Auto-update search vector on insert/update
CREATE OR REPLACE FUNCTION products_search_vector_update() RETURNS TRIGGER AS $$
BEGIN
    NEW.search_vector :=
        setweight(to_tsvector('english', COALESCE(NEW.name, '')), 'A') ||
        setweight(to_tsvector('english', COALESCE(NEW.brand, '')), 'B') ||
        setweight(to_tsvector('english', COALESCE(NEW.category, '')), 'C');
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trig_products_search_update
    BEFORE INSERT OR UPDATE OF name, brand, category
    ON products
    FOR EACH ROW EXECUTE FUNCTION products_search_vector_update();

-- ---------------------------------------------------------------------------
-- PRICES
-- ---------------------------------------------------------------------------
CREATE TABLE prices (
    id                    BIGSERIAL PRIMARY KEY,
    product_id            BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    retailer_location_id  BIGINT NOT NULL REFERENCES retailer_locations(id) ON DELETE CASCADE,
    current_price         NUMERIC(10,2) NOT NULL,
    was_price             NUMERIC(10,2),          -- original price if on promo
    on_promotion          BOOLEAN DEFAULT FALSE,
    promo_label           VARCHAR(200),           -- e.g. "Xtra Savings", "2 for R20"
    promo_ends_at         DATE,
    retailer_sku          VARCHAR(100),
    per_unit_price        NUMERIC(10,4),          -- price per 100g/ml
    in_stock              BOOLEAN DEFAULT TRUE,
    last_scraped_at       TIMESTAMPTZ DEFAULT NOW(),
    created_at            TIMESTAMPTZ DEFAULT NOW(),
    updated_at            TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (product_id, retailer_location_id)
);

CREATE INDEX idx_prices_product     ON prices(product_id);
CREATE INDEX idx_prices_location    ON prices(retailer_location_id);
CREATE INDEX idx_prices_promo       ON prices(on_promotion) WHERE on_promotion = TRUE;
CREATE INDEX idx_prices_scraped     ON prices(last_scraped_at);
CREATE INDEX idx_prices_low         ON prices(current_price, product_id);

-- Daily price snapshots (for trend analysis)
CREATE TABLE price_history (
    id                   BIGSERIAL PRIMARY KEY,
    product_id           BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    retailer_location_id BIGINT NOT NULL REFERENCES retailer_locations(id) ON DELETE CASCADE,
    price                NUMERIC(10,2) NOT NULL,
    was_price            NUMERIC(10,2),
    on_promotion         BOOLEAN DEFAULT FALSE,
    recorded_on          DATE NOT NULL DEFAULT CURRENT_DATE,
    UNIQUE (product_id, retailer_location_id, recorded_on)
);

CREATE INDEX idx_price_history_product ON price_history(product_id, recorded_on DESC);
CREATE INDEX idx_price_history_date    ON price_history(recorded_on);

-- ---------------------------------------------------------------------------
-- DEALS / PROMOTIONS
-- ---------------------------------------------------------------------------
CREATE TABLE retailer_deals (
    id              BIGSERIAL PRIMARY KEY,
    retailer_id     BIGINT REFERENCES retailers(id) ON DELETE CASCADE,
    product_id      BIGINT REFERENCES products(id) ON DELETE CASCADE,
    original_price  NUMERIC(10,2),
    deal_price      NUMERIC(10,2) NOT NULL,
    savings_pct     NUMERIC(5,2),
    savings_amount  NUMERIC(10,2) GENERATED ALWAYS AS (original_price - deal_price) STORED,
    label           VARCHAR(200),           -- "30% OFF", "2 for R20"
    deal_type       VARCHAR(50) DEFAULT 'price_drop',  -- price_drop, multi_buy, xtra_savings
    image_url       VARCHAR(1000),
    valid_from      DATE NOT NULL DEFAULT CURRENT_DATE,
    valid_until     DATE,
    is_active       BOOLEAN GENERATED ALWAYS AS (
                        valid_until IS NULL OR valid_until >= CURRENT_DATE
                    ) STORED,
    created_at      TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (retailer_id, product_id, valid_from)
);

CREATE INDEX idx_deals_retailer  ON retailer_deals(retailer_id) WHERE is_active;
CREATE INDEX idx_deals_product   ON retailer_deals(product_id) WHERE is_active;
CREATE INDEX idx_deals_savings   ON retailer_deals(savings_pct DESC) WHERE is_active;
CREATE INDEX idx_deals_valid     ON retailer_deals(valid_until);

-- ---------------------------------------------------------------------------
-- SHOPPING LISTS
-- ---------------------------------------------------------------------------
CREATE TABLE shopping_lists (
    id           BIGSERIAL PRIMARY KEY,
    uuid         UUID DEFAULT uuid_generate_v4() UNIQUE NOT NULL,
    user_id      BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name         VARCHAR(200) DEFAULT 'My List',
    budget       NUMERIC(10,2),
    is_active    BOOLEAN DEFAULT TRUE,
    last_optimised_at TIMESTAMPTZ,
    created_at   TIMESTAMPTZ DEFAULT NOW(),
    updated_at   TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE list_items (
    id               BIGSERIAL PRIMARY KEY,
    list_id          BIGINT NOT NULL REFERENCES shopping_lists(id) ON DELETE CASCADE,
    product_id       BIGINT REFERENCES products(id) ON DELETE SET NULL,
    custom_name      VARCHAR(500),   -- fallback if product_id is null (custom items)
    quantity         NUMERIC(8,3) DEFAULT 1,
    unit             VARCHAR(20),
    priority         SMALLINT DEFAULT 5 CHECK (priority BETWEEN 1 AND 10),
    substitutable    BOOLEAN DEFAULT FALSE,  -- allow house brand swap
    in_store_only    BOOLEAN DEFAULT FALSE,
    delivery_eligible BOOLEAN DEFAULT TRUE,
    is_checked       BOOLEAN DEFAULT FALSE,
    notes            VARCHAR(500),
    added_at         TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (list_id, product_id)
);

CREATE INDEX idx_list_items_list    ON list_items(list_id) WHERE is_checked = FALSE;
CREATE INDEX idx_list_items_product ON list_items(product_id);

-- ---------------------------------------------------------------------------
-- OPTIMIZATION RESULTS (cached)
-- ---------------------------------------------------------------------------
CREATE TABLE optimization_results (
    id            BIGSERIAL PRIMARY KEY,
    list_id       BIGINT NOT NULL REFERENCES shopping_lists(id) ON DELETE CASCADE,
    params_hash   CHAR(64) NOT NULL,  -- SHA-256 of (list_id + options + prices_timestamp)
    result        JSONB NOT NULL,
    algorithm     VARCHAR(30),
    duration_ms   INTEGER,
    expires_at    TIMESTAMPTZ DEFAULT NOW() + INTERVAL '30 minutes',
    created_at    TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (list_id, params_hash)
);

CREATE INDEX idx_optim_list    ON optimization_results(list_id) WHERE expires_at > NOW();
CREATE INDEX idx_optim_expires ON optimization_results(expires_at);

-- Cleanup job: run via pg_cron or scheduled task
-- DELETE FROM optimization_results WHERE expires_at < NOW();

-- ---------------------------------------------------------------------------
-- PURCHASE HISTORY
-- ---------------------------------------------------------------------------
CREATE TABLE purchase_history (
    id             BIGSERIAL PRIMARY KEY,
    user_id        BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    list_id        BIGINT REFERENCES shopping_lists(id) ON DELETE SET NULL,
    strategy_used  VARCHAR(20),     -- single, split, delivery
    store_count    SMALLINT,
    total_spent    NUMERIC(10,2),
    total_saved    NUMERIC(10,2),
    purchased_at   TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE purchase_items (
    id                  BIGSERIAL PRIMARY KEY,
    purchase_id         BIGINT NOT NULL REFERENCES purchase_history(id) ON DELETE CASCADE,
    product_id          BIGINT REFERENCES products(id),
    retailer_id         BIGINT REFERENCES retailers(id),
    quantity            NUMERIC(8,3),
    price_paid          NUMERIC(10,2),
    was_on_promo        BOOLEAN DEFAULT FALSE
);

CREATE INDEX idx_purchases_user ON purchase_history(user_id, purchased_at DESC);
CREATE INDEX idx_purchase_items ON purchase_items(purchase_id);

-- ---------------------------------------------------------------------------
-- PRICE ALERTS
-- ---------------------------------------------------------------------------
CREATE TABLE price_alerts (
    id             BIGSERIAL PRIMARY KEY,
    user_id        BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    product_id     BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    target_price   NUMERIC(10,2),   -- NULL = alert on any drop
    retailer_id    BIGINT REFERENCES retailers(id),  -- NULL = any retailer
    is_active      BOOLEAN DEFAULT TRUE,
    triggered_at   TIMESTAMPTZ,
    created_at     TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (user_id, product_id, retailer_id)
);

CREATE INDEX idx_alerts_product ON price_alerts(product_id) WHERE is_active = TRUE;
CREATE INDEX idx_alerts_user    ON price_alerts(user_id);

-- ---------------------------------------------------------------------------
-- NOTIFICATIONS
-- ---------------------------------------------------------------------------
CREATE TABLE notifications (
    id           BIGSERIAL PRIMARY KEY,
    user_id      BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    type         VARCHAR(50) NOT NULL,  -- price_alert, payday, deal, system
    title        VARCHAR(200) NOT NULL,
    body         TEXT,
    data         JSONB,
    is_read      BOOLEAN DEFAULT FALSE,
    sent_at      TIMESTAMPTZ DEFAULT NOW(),
    read_at      TIMESTAMPTZ
);

CREATE INDEX idx_notifs_user   ON notifications(user_id, is_read, sent_at DESC);
CREATE INDEX idx_notifs_unread ON notifications(user_id) WHERE is_read = FALSE;

-- ---------------------------------------------------------------------------
-- SCRAPER INFRASTRUCTURE
-- ---------------------------------------------------------------------------
CREATE TABLE scrape_runs (
    id               BIGSERIAL PRIMARY KEY,
    retailer_slug    VARCHAR(50) NOT NULL,
    started_at       TIMESTAMPTZ NOT NULL,
    duration_seconds NUMERIC(8,2),
    products_found   INTEGER DEFAULT 0,
    products_saved   INTEGER DEFAULT 0,
    errors           JSONB DEFAULT '[]'::jsonb,
    metrics          JSONB DEFAULT '{}'::jsonb,
    created_at       TIMESTAMPTZ DEFAULT NOW()
);

CREATE INDEX idx_scrape_runs_retailer ON scrape_runs(retailer_slug, started_at DESC);

CREATE TABLE scraper_health (
    retailer_slug    VARCHAR(50) PRIMARY KEY,
    last_success_at  TIMESTAMPTZ,
    last_error_at    TIMESTAMPTZ,
    last_error_msg   TEXT,
    consecutive_fails SMALLINT DEFAULT 0,
    status           VARCHAR(20) DEFAULT 'unknown',  -- ok, degraded, down
    updated_at       TIMESTAMPTZ DEFAULT NOW()
);

-- ---------------------------------------------------------------------------
-- GEOGRAPHICAL HELPERS
-- ---------------------------------------------------------------------------

-- Haversine distance in km between two lat/lng points
CREATE OR REPLACE FUNCTION haversine_km(
    lat1 FLOAT, lng1 FLOAT,
    lat2 FLOAT, lng2 FLOAT
) RETURNS FLOAT AS $$
DECLARE
    r     FLOAT := 6371;  -- Earth radius km
    dlat  FLOAT;
    dlng  FLOAT;
    a     FLOAT;
BEGIN
    dlat := radians(lat2 - lat1);
    dlng := radians(lng2 - lng1);
    a    := sin(dlat/2)^2 + cos(radians(lat1)) * cos(radians(lat2)) * sin(dlng/2)^2;
    RETURN r * 2 * asin(sqrt(a));
END;
$$ LANGUAGE plpgsql IMMUTABLE;

-- ---------------------------------------------------------------------------
-- VIEWS
-- ---------------------------------------------------------------------------

-- Latest price per product per retailer (de-duped to flagship stores)
CREATE VIEW v_latest_prices AS
SELECT
    p.id                AS product_id,
    p.name,
    p.brand,
    p.category,
    p.barcode,
    p.pack_size,
    p.unit_of_measure,
    r.slug              AS retailer_slug,
    r.name              AS retailer_name,
    pr.current_price,
    pr.was_price,
    pr.on_promotion,
    pr.promo_label,
    pr.per_unit_price,
    pr.in_stock,
    pr.last_scraped_at
FROM products p
JOIN prices pr ON pr.product_id = p.id
JOIN retailer_locations rl ON rl.id = pr.retailer_location_id AND rl.is_flagship = TRUE
JOIN retailers r ON r.id = rl.retailer_id AND r.is_active = TRUE;

-- Active deals (current week)
CREATE VIEW v_active_deals AS
SELECT
    rd.id,
    r.slug              AS retailer_slug,
    r.name              AS retailer_name,
    r.logo_url,
    p.id                AS product_id,
    p.name              AS product_name,
    p.image_url,
    rd.original_price,
    rd.deal_price,
    rd.savings_pct,
    rd.savings_amount,
    rd.label,
    rd.deal_type,
    rd.valid_until
FROM retailer_deals rd
JOIN retailers r ON r.id = rd.retailer_id
JOIN products p  ON p.id = rd.product_id
WHERE rd.is_active = TRUE
ORDER BY rd.savings_pct DESC;

-- User list overview with latest optimization
CREATE VIEW v_list_overview AS
SELECT
    sl.id,
    sl.uuid,
    sl.name,
    sl.budget,
    sl.user_id,
    COUNT(li.id)                          AS item_count,
    COUNT(li.id) FILTER (WHERE li.is_checked = FALSE) AS unchecked_count,
    sl.last_optimised_at,
    or_.result->>'best_total'             AS last_best_total,
    or_.result->>'best_strategy'          AS last_best_strategy,
    sl.updated_at
FROM shopping_lists sl
LEFT JOIN list_items li ON li.list_id = sl.id
LEFT JOIN optimization_results or_ ON or_.list_id = sl.id
    AND or_.expires_at > NOW()
WHERE sl.is_active = TRUE
GROUP BY sl.id, or_.result;

-- ---------------------------------------------------------------------------
-- ROW LEVEL SECURITY (Production — enable after testing)
-- ---------------------------------------------------------------------------
-- ALTER TABLE shopping_lists ENABLE ROW LEVEL SECURITY;
-- CREATE POLICY lists_owner ON shopping_lists
--     USING (user_id = current_setting('app.user_id')::BIGINT);

-- ---------------------------------------------------------------------------
-- SEED: retailers
-- ---------------------------------------------------------------------------
INSERT INTO retailers (slug, name, color_hex, has_delivery, delivery_fee, delivery_min_order, delivery_eta_mins, deal_cycle_day, scraper_class) VALUES
('checkers',    'Checkers',        '#e31e24', TRUE,  35.00, 200.00, 60,  3, 'CheckersScraper'),
('pnp',         'Pick n Pay',      '#e31e24', TRUE,  35.00, 200.00, 60,  3, 'PnPScraper'),
('shoprite',    'Shoprite',        '#e31e24', FALSE, NULL,  NULL,   NULL, 3, 'ShopriteScraper'),
('woolworths',  'Woolworths',      '#000000', TRUE,  40.00, 300.00, 90,  3, 'WoolworthsScraper'),
('spar',        'SPAR',            '#007a47', TRUE,  30.00, 150.00, 45,  3, 'SparScraper'),
('makro',       'Makro',           '#cc0000', FALSE, NULL,  NULL,   NULL, 7, 'MakroScraper'),
('foodlovers',  'Food Lovers Market', '#8cc63f', FALSE, NULL, NULL, NULL, 3, NULL)
ON CONFLICT (slug) DO NOTHING;

-- Flagship locations (one per retailer for national price tracking)
INSERT INTO retailer_locations (retailer_id, store_code, name, suburb, city, province, is_flagship)
SELECT id, slug || '-national', name || ' (National)', 'National', 'National', 'National', TRUE
FROM retailers
ON CONFLICT (retailer_id, store_code) DO NOTHING;

-- ---------------------------------------------------------------------------
-- SEED: categories
-- ---------------------------------------------------------------------------
INSERT INTO categories (slug, name, icon_name, sort_order) VALUES
('produce',          'Fruit & Vegetables',  'leaf',        1),
('meat-seafood',     'Meat & Seafood',       'beef',        2),
('dairy-eggs',       'Dairy & Eggs',         'egg',         3),
('bakery',           'Bakery',               'bread',       4),
('frozen',           'Frozen Foods',         'snowflake',   5),
('pantry',           'Pantry & Staples',     'jar',         6),
('beverages',        'Beverages',            'cup',         7),
('snacks',           'Snacks',               'cookie',      8),
('breakfast',        'Breakfast',            'sunrise',     9),
('household',        'Household',            'home',        10),
('health-beauty',    'Health & Beauty',      'heart',       11),
('baby',             'Baby',                 'baby',        12),
('pet',              'Pet',                  'paw',         13),
('alcohol',          'Alcohol',              'wine',        14)
ON CONFLICT (slug) DO NOTHING;

INSERT INTO schema_migrations (version) VALUES ('001') ON CONFLICT DO NOTHING;

COMMIT;
