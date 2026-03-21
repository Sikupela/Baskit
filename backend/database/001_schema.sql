-- ============================================================
-- basketZA — PostgreSQL Database Schema
-- ============================================================

CREATE EXTENSION IF NOT EXISTS "uuid-ossp";
CREATE EXTENSION IF NOT EXISTS "pg_trgm";   -- fuzzy product search

-- ──────────────────────────────────────────────────────────────
-- USERS & PROFILES
-- ──────────────────────────────────────────────────────────────
CREATE TABLE users (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    email           VARCHAR(255) UNIQUE NOT NULL,
    password_hash   VARCHAR(255) NOT NULL,
    name            VARCHAR(120),
    created_at      TIMESTAMPTZ DEFAULT NOW(),
    updated_at      TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE user_profiles (
    user_id             UUID PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    latitude            NUMERIC(9,6),
    longitude           NUMERIC(9,6),
    location_label      VARCHAR(120),           -- "Christiana, NW"
    monthly_budget      NUMERIC(10,2),          -- ZAR
    payday_day          SMALLINT CHECK (payday_day BETWEEN 1 AND 31),
    prefer_generic      BOOLEAN DEFAULT FALSE,  -- house brands preferred
    preferred_retailers UUID[],                 -- array of retailer UUIDs
    notification_prefs  JSONB DEFAULT '{"price_drops":true,"weekly_deals":true,"payday_reminders":true}',
    updated_at          TIMESTAMPTZ DEFAULT NOW()
);

-- ──────────────────────────────────────────────────────────────
-- RETAILERS
-- ──────────────────────────────────────────────────────────────
CREATE TABLE retailers (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name            VARCHAR(100) NOT NULL,
    slug            VARCHAR(60) UNIQUE NOT NULL,    -- 'checkers', 'pick-n-pay'
    logo_url        VARCHAR(500),
    website_url     VARCHAR(500),
    has_delivery    BOOLEAN DEFAULT FALSE,
    delivery_fee    NUMERIC(8,2),
    delivery_min    NUMERIC(8,2),                  -- minimum order for delivery
    is_active       BOOLEAN DEFAULT TRUE,
    created_at      TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE retailer_locations (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    retailer_id     UUID NOT NULL REFERENCES retailers(id) ON DELETE CASCADE,
    branch_name     VARCHAR(150),
    latitude        NUMERIC(9,6) NOT NULL,
    longitude       NUMERIC(9,6) NOT NULL,
    address         TEXT,
    town            VARCHAR(100),
    province        VARCHAR(60),
    phone           VARCHAR(30),
    hours           JSONB,                          -- {"mon":"08:00-20:00", ...}
    has_delivery    BOOLEAN DEFAULT FALSE,
    is_active       BOOLEAN DEFAULT TRUE,
    created_at      TIMESTAMPTZ DEFAULT NOW()
);

-- Haversine-distance helper (returns km)
CREATE OR REPLACE FUNCTION haversine(
    lat1 NUMERIC, lon1 NUMERIC,
    lat2 NUMERIC, lon2 NUMERIC
) RETURNS NUMERIC AS $$
DECLARE
    r   NUMERIC := 6371;
    dlat NUMERIC := RADIANS(lat2 - lat1);
    dlon NUMERIC := RADIANS(lon2 - lon1);
    a   NUMERIC;
BEGIN
    a := SIN(dlat/2)^2 + COS(RADIANS(lat1)) * COS(RADIANS(lat2)) * SIN(dlon/2)^2;
    RETURN r * 2 * ASIN(SQRT(a));
END;
$$ LANGUAGE plpgsql IMMUTABLE;

-- ──────────────────────────────────────────────────────────────
-- PRODUCT CATALOG
-- ──────────────────────────────────────────────────────────────
CREATE TABLE categories (
    id          SMALLSERIAL PRIMARY KEY,
    name        VARCHAR(80) NOT NULL,
    slug        VARCHAR(60) UNIQUE NOT NULL,
    icon        VARCHAR(10),                -- emoji
    sort_order  SMALLINT DEFAULT 0
);

CREATE TABLE brands (
    id          UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    name        VARCHAR(120) NOT NULL,
    is_generic  BOOLEAN DEFAULT FALSE,      -- house/no-name brand
    created_at  TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE products (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    category_id     SMALLINT REFERENCES categories(id),
    brand_id        UUID REFERENCES brands(id),
    name            VARCHAR(200) NOT NULL,
    generic_name    VARCHAR(200),           -- "Full Cream Milk 2L" (for matching)
    barcode         VARCHAR(30),
    unit            VARCHAR(30),            -- "kg", "L", "each", "g"
    unit_size       NUMERIC(8,3),           -- 2.0 for "2L"
    image_url       VARCHAR(500),
    is_active       BOOLEAN DEFAULT TRUE,
    created_at      TIMESTAMPTZ DEFAULT NOW()
);

-- Full-text + trigram index for product search
CREATE INDEX idx_products_search ON products
    USING gin(to_tsvector('english', name || ' ' || COALESCE(generic_name,'')));
CREATE INDEX idx_products_trigram ON products USING gin(name gin_trgm_ops);

-- ──────────────────────────────────────────────────────────────
-- PRICES
-- ──────────────────────────────────────────────────────────────
CREATE TABLE prices (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    product_id      UUID NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    retailer_id     UUID NOT NULL REFERENCES retailers(id) ON DELETE CASCADE,
    price           NUMERIC(10,2) NOT NULL,         -- ZAR
    was_price       NUMERIC(10,2),                  -- original before sale
    on_promotion    BOOLEAN DEFAULT FALSE,
    promo_label     VARCHAR(100),                   -- "2 for R50", "Week special"
    promo_ends      DATE,
    in_store        BOOLEAN DEFAULT TRUE,
    online          BOOLEAN DEFAULT FALSE,
    scraped_at      TIMESTAMPTZ DEFAULT NOW(),
    valid_until     TIMESTAMPTZ,
    UNIQUE (product_id, retailer_id)
);

CREATE INDEX idx_prices_product    ON prices(product_id);
CREATE INDEX idx_prices_retailer   ON prices(retailer_id);
CREATE INDEX idx_prices_promo      ON prices(on_promotion) WHERE on_promotion = TRUE;

-- Price history for trend analysis
CREATE TABLE price_history (
    id              BIGSERIAL PRIMARY KEY,
    product_id      UUID NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    retailer_id     UUID NOT NULL REFERENCES retailers(id) ON DELETE CASCADE,
    price           NUMERIC(10,2) NOT NULL,
    recorded_at     DATE NOT NULL DEFAULT CURRENT_DATE,
    UNIQUE (product_id, retailer_id, recorded_at)
);

CREATE INDEX idx_price_history_lookup ON price_history(product_id, retailer_id, recorded_at DESC);

-- ──────────────────────────────────────────────────────────────
-- SHOPPING LISTS
-- ──────────────────────────────────────────────────────────────
CREATE TABLE shopping_lists (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id         UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name            VARCHAR(120) DEFAULT 'My List',
    is_active       BOOLEAN DEFAULT TRUE,
    created_at      TIMESTAMPTZ DEFAULT NOW(),
    updated_at      TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE list_items (
    id                  UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    list_id             UUID NOT NULL REFERENCES shopping_lists(id) ON DELETE CASCADE,
    product_id          UUID REFERENCES products(id),
    custom_name         VARCHAR(200),               -- if no product match
    quantity            NUMERIC(8,2) NOT NULL DEFAULT 1,
    preferred_brand_id  UUID REFERENCES brands(id),
    preferred_retailer  UUID REFERENCES retailers(id),
    delivery_eligible   BOOLEAN DEFAULT TRUE,
    in_store_only       BOOLEAN DEFAULT FALSE,
    is_checked          BOOLEAN DEFAULT FALSE,
    sort_order          SMALLINT DEFAULT 0,
    created_at          TIMESTAMPTZ DEFAULT NOW()
);

CREATE INDEX idx_list_items_list ON list_items(list_id);

-- ──────────────────────────────────────────────────────────────
-- OPTIMIZATION RESULTS (cached)
-- ──────────────────────────────────────────────────────────────
CREATE TABLE optimization_results (
    id                  UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    list_id             UUID NOT NULL REFERENCES shopping_lists(id) ON DELETE CASCADE,
    user_id             UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    strategy            VARCHAR(30) NOT NULL,        -- 'single','split','delivery'
    total_cost          NUMERIC(10,2),
    savings_vs_worst    NUMERIC(10,2),
    store_count         SMALLINT,
    result_payload      JSONB NOT NULL,             -- full result stored as JSON
    computed_at         TIMESTAMPTZ DEFAULT NOW(),
    expires_at          TIMESTAMPTZ DEFAULT NOW() + INTERVAL '30 minutes'
);

CREATE INDEX idx_optim_list ON optimization_results(list_id, strategy, expires_at DESC);

-- ──────────────────────────────────────────────────────────────
-- PURCHASE HISTORY
-- ──────────────────────────────────────────────────────────────
CREATE TABLE purchase_history (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id         UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    retailer_id     UUID REFERENCES retailers(id),
    total_spent     NUMERIC(10,2),
    item_count      SMALLINT,
    purchased_at    TIMESTAMPTZ DEFAULT NOW(),
    month_year      CHAR(7) GENERATED ALWAYS AS
                        (TO_CHAR(purchased_at, 'YYYY-MM')) STORED
);

CREATE TABLE purchase_items (
    id                  UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    purchase_id         UUID NOT NULL REFERENCES purchase_history(id) ON DELETE CASCADE,
    product_id          UUID REFERENCES products(id),
    product_name        VARCHAR(200),
    quantity            NUMERIC(8,2),
    unit_price          NUMERIC(10,2),
    retailer_id         UUID REFERENCES retailers(id)
);

-- ──────────────────────────────────────────────────────────────
-- ALERTS & NOTIFICATIONS
-- ──────────────────────────────────────────────────────────────
CREATE TABLE price_alerts (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id         UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    product_id      UUID NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    target_price    NUMERIC(10,2),           -- alert when below this
    retailer_id     UUID REFERENCES retailers(id),
    is_active       BOOLEAN DEFAULT TRUE,
    triggered_at    TIMESTAMPTZ,
    created_at      TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE notifications (
    id              UUID PRIMARY KEY DEFAULT uuid_generate_v4(),
    user_id         UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    type            VARCHAR(40),            -- 'price_drop','deal','payday_reminder'
    title           VARCHAR(200),
    body            TEXT,
    payload         JSONB,
    is_read         BOOLEAN DEFAULT FALSE,
    created_at      TIMESTAMPTZ DEFAULT NOW()
);

CREATE INDEX idx_notif_user ON notifications(user_id, is_read, created_at DESC);

-- ──────────────────────────────────────────────────────────────
-- SESSION TOKENS
-- ──────────────────────────────────────────────────────────────
CREATE TABLE sessions (
    token           VARCHAR(128) PRIMARY KEY,
    user_id         UUID NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    created_at      TIMESTAMPTZ DEFAULT NOW(),
    expires_at      TIMESTAMPTZ DEFAULT NOW() + INTERVAL '30 days',
    user_agent      TEXT,
    ip_address      INET
);

CREATE INDEX idx_sessions_user ON sessions(user_id);

-- ──────────────────────────────────────────────────────────────
-- SEED: CATEGORIES
-- ──────────────────────────────────────────────────────────────
INSERT INTO categories (name, slug, icon, sort_order) VALUES
    ('Meat & Protein',      'meat-protein',     '🥩', 1),
    ('Dairy',               'dairy',            '🥛', 2),
    ('Staples & Carbs',     'staples-carbs',    '🌾', 3),
    ('Fruit & Vegetables',  'fruit-veg',        '🥦', 4),
    ('Bakery',              'bakery',           '🍞', 5),
    ('Frozen Foods',        'frozen',           '🧊', 6),
    ('Snacks',              'snacks',           '🍿', 7),
    ('Beverages',           'beverages',        '🥤', 8),
    ('Condiments & Sauces', 'condiments',       '🧂', 9),
    ('Pantry Items',        'pantry',           '🥫',10),
    ('Prepared Foods',      'prepared',         '🍱',11),
    ('Desserts',            'desserts',         '🍰',12);

-- ──────────────────────────────────────────────────────────────
-- SEED: RETAILERS
-- ──────────────────────────────────────────────────────────────
INSERT INTO retailers (name, slug, has_delivery, delivery_fee, delivery_min) VALUES
    ('Checkers',          'checkers',        TRUE,  35.00, 250.00),
    ('Pick n Pay',        'pick-n-pay',      TRUE,  35.00, 200.00),
    ('Woolworths',        'woolworths',      TRUE,  50.00, 350.00),
    ('Shoprite',          'shoprite',        FALSE, NULL,  NULL),
    ('Spar',              'spar',            FALSE, NULL,  NULL),
    ('Makro',             'makro',           TRUE,  75.00, 500.00),
    ('Food Lovers Market','food-lovers',     FALSE, NULL,  NULL),
    ('Roots Butchery',    'roots-butchery',  FALSE, NULL,  NULL);
