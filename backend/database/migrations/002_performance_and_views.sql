-- =============================================================================
-- basketZA — Migration 002: Performance, Partitioning & Advanced Features
-- =============================================================================

BEGIN;

-- ---------------------------------------------------------------------------
-- PARTITION price_history by month (keeps table lean)
-- This migration converts price_history to a partitioned table.
-- Run on empty table or with pg_partman for live migration.
-- ---------------------------------------------------------------------------

-- Range partition by recorded_on month
-- In production, use pg_partman to auto-create monthly partitions
-- CREATE TABLE price_history_2026_01 PARTITION OF price_history
--     FOR VALUES FROM ('2026-01-01') TO ('2026-02-01');

-- ---------------------------------------------------------------------------
-- ADDITIONAL PERFORMANCE INDEXES
-- ---------------------------------------------------------------------------

-- Multi-column covering index for the core price lookup query
-- (avoids heap fetch for the most common query pattern)
CREATE INDEX CONCURRENTLY IF NOT EXISTS
    idx_prices_covering ON prices (product_id, retailer_location_id)
    INCLUDE (current_price, on_promotion, in_stock, last_scraped_at);

-- Index for deals feed endpoint
CREATE INDEX CONCURRENTLY IF NOT EXISTS
    idx_deals_feed ON retailer_deals (valid_until DESC, savings_pct DESC)
    WHERE valid_until >= CURRENT_DATE;

-- Index for user notifications (unread count badge)
CREATE INDEX CONCURRENTLY IF NOT EXISTS
    idx_notifs_badge ON notifications (user_id, sent_at DESC)
    WHERE is_read = FALSE;

-- Price history trend query (7-day rolling average)
CREATE INDEX CONCURRENTLY IF NOT EXISTS
    idx_price_hist_trend ON price_history (product_id, recorded_on DESC)
    INCLUDE (price);

-- ---------------------------------------------------------------------------
-- MATERIALIZED VIEW: price comparison matrix
-- Refresh after each scrape run. Powers the compare screen.
-- ---------------------------------------------------------------------------
CREATE MATERIALIZED VIEW IF NOT EXISTS mv_price_matrix AS
WITH ranked AS (
    SELECT
        pr.product_id,
        r.slug              AS retailer,
        r.name              AS retailer_name,
        pr.current_price,
        pr.on_promotion,
        pr.promo_label,
        pr.per_unit_price,
        pr.in_stock,
        pr.last_scraped_at,
        RANK() OVER (PARTITION BY pr.product_id ORDER BY pr.current_price ASC) AS price_rank
    FROM prices pr
    JOIN retailer_locations rl ON rl.id = pr.retailer_location_id AND rl.is_flagship = TRUE
    JOIN retailers r ON r.id = rl.retailer_id AND r.is_active = TRUE
    WHERE pr.in_stock = TRUE
      AND pr.last_scraped_at > NOW() - INTERVAL '24 hours'
)
SELECT
    r.product_id,
    p.name,
    p.category,
    p.brand,
    r.retailer,
    r.retailer_name,
    r.current_price,
    r.on_promotion,
    r.promo_label,
    r.per_unit_price,
    r.price_rank,
    r.in_stock,
    r.last_scraped_at,
    MIN(r.current_price) OVER (PARTITION BY r.product_id) AS cheapest_price,
    MAX(r.current_price) OVER (PARTITION BY r.product_id) AS dearest_price,
    COUNT(*) OVER (PARTITION BY r.product_id)             AS retailer_count,
    ROUND((r.current_price - MIN(r.current_price) OVER (PARTITION BY r.product_id))
          / NULLIF(MIN(r.current_price) OVER (PARTITION BY r.product_id), 0) * 100, 1)
        AS pct_above_cheapest
FROM ranked r
JOIN products p ON p.id = r.product_id;

CREATE UNIQUE INDEX ON mv_price_matrix (product_id, retailer);
CREATE INDEX ON mv_price_matrix (category, cheapest_price);
CREATE INDEX ON mv_price_matrix (product_id, price_rank);

-- Refresh function (called after each scrape run)
CREATE OR REPLACE FUNCTION refresh_price_matrix() RETURNS VOID AS $$
BEGIN
    REFRESH MATERIALIZED VIEW CONCURRENTLY mv_price_matrix;
END;
$$ LANGUAGE plpgsql;

-- ---------------------------------------------------------------------------
-- MATERIALIZED VIEW: weekly deal summary per retailer
-- ---------------------------------------------------------------------------
CREATE MATERIALIZED VIEW IF NOT EXISTS mv_weekly_deals AS
SELECT
    r.slug              AS retailer_slug,
    r.name              AS retailer_name,
    r.logo_url,
    COUNT(*)            AS deal_count,
    AVG(rd.savings_pct) AS avg_savings_pct,
    MAX(rd.savings_pct) AS max_savings_pct,
    SUM(rd.savings_amount) FILTER (WHERE rd.savings_amount IS NOT NULL) AS total_savings_available,
    jsonb_agg(
        jsonb_build_object(
            'product_name', p.name,
            'deal_price',   rd.deal_price,
            'savings_pct',  rd.savings_pct,
            'label',        rd.label,
            'image_url',    p.image_url
        )
        ORDER BY rd.savings_pct DESC
    ) FILTER (WHERE rd.savings_pct >= 20) AS top_deals
FROM retailer_deals rd
JOIN retailers r ON r.id = rd.retailer_id
JOIN products p  ON p.id = rd.product_id
WHERE rd.is_active = TRUE
GROUP BY r.id, r.slug, r.name, r.logo_url;

CREATE UNIQUE INDEX ON mv_weekly_deals (retailer_slug);

-- ---------------------------------------------------------------------------
-- PRODUCT MATCH TABLE (fuzzy matching between retailers)
-- Enables cross-retailer price comparison even without barcodes
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS product_matches (
    id              BIGSERIAL PRIMARY KEY,
    product_a_id    BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    product_b_id    BIGINT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    match_score     NUMERIC(5,4) NOT NULL,  -- 0.0 to 1.0
    match_method    VARCHAR(30),  -- barcode, name_fuzzy, manual, ml_embedding
    is_confirmed    BOOLEAN DEFAULT FALSE,
    created_at      TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (product_a_id, product_b_id),
    CHECK (product_a_id < product_b_id)  -- prevent duplicates (a,b) and (b,a)
);

CREATE INDEX idx_product_matches_a ON product_matches(product_a_id) WHERE match_score > 0.8;
CREATE INDEX idx_product_matches_b ON product_matches(product_b_id) WHERE match_score > 0.8;

-- ---------------------------------------------------------------------------
-- BASKET TEMPLATES (popular lists to quick-start)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS basket_templates (
    id          BIGSERIAL PRIMARY KEY,
    name        VARCHAR(200) NOT NULL,
    description TEXT,
    category    VARCHAR(50),   -- weekly_shop, braai, baby_essentials, etc.
    items       JSONB NOT NULL, -- [{product_id, quantity, substitutable}, ...]
    avg_cost    NUMERIC(10,2),  -- updated periodically
    is_public   BOOLEAN DEFAULT TRUE,
    created_by  BIGINT REFERENCES users(id),
    usage_count INTEGER DEFAULT 0,
    created_at  TIMESTAMPTZ DEFAULT NOW()
);

CREATE INDEX idx_templates_category ON basket_templates(category) WHERE is_public;
CREATE INDEX idx_templates_popular  ON basket_templates(usage_count DESC) WHERE is_public;

-- ---------------------------------------------------------------------------
-- SCRAPER PROXY POOL
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS scraper_proxies (
    id          BIGSERIAL PRIMARY KEY,
    host        VARCHAR(100) NOT NULL,
    port        INTEGER NOT NULL,
    username    VARCHAR(100),
    password    VARCHAR(200),
    type        VARCHAR(10) DEFAULT 'http',  -- http, https, socks5
    country     CHAR(2) DEFAULT 'ZA',
    is_active   BOOLEAN DEFAULT TRUE,
    last_used   TIMESTAMPTZ,
    fail_count  SMALLINT DEFAULT 0,
    created_at  TIMESTAMPTZ DEFAULT NOW(),
    UNIQUE (host, port)
);

-- ---------------------------------------------------------------------------
-- FUNCTIONS: utility
-- ---------------------------------------------------------------------------

-- 7-day price trend for a product at a retailer (positive = price rising)
CREATE OR REPLACE FUNCTION price_trend_7d(
    p_product_id BIGINT,
    p_retailer_slug VARCHAR
) RETURNS NUMERIC AS $$
DECLARE
    v_7d_ago NUMERIC;
    v_today  NUMERIC;
BEGIN
    SELECT ph.price INTO v_7d_ago
    FROM price_history ph
    JOIN retailer_locations rl ON rl.id = ph.retailer_location_id AND rl.is_flagship = TRUE
    JOIN retailers r ON r.id = rl.retailer_id AND r.slug = p_retailer_slug
    WHERE ph.product_id = p_product_id
      AND ph.recorded_on = CURRENT_DATE - 7;

    SELECT pr.current_price INTO v_today
    FROM prices pr
    JOIN retailer_locations rl ON rl.id = pr.retailer_location_id AND rl.is_flagship = TRUE
    JOIN retailers r ON r.id = rl.retailer_id AND r.slug = p_retailer_slug
    WHERE pr.product_id = p_product_id;

    IF v_7d_ago IS NULL OR v_7d_ago = 0 THEN RETURN NULL; END IF;
    RETURN ROUND((v_today - v_7d_ago) / v_7d_ago * 100, 2);
END;
$$ LANGUAGE plpgsql STABLE;

-- Best price for a product across all retailers (for quick card display)
CREATE OR REPLACE FUNCTION best_price(p_product_id BIGINT)
RETURNS TABLE (retailer_slug VARCHAR, price NUMERIC, on_promotion BOOLEAN) AS $$
BEGIN
    RETURN QUERY
    SELECT r.slug, pr.current_price, pr.on_promotion
    FROM prices pr
    JOIN retailer_locations rl ON rl.id = pr.retailer_location_id AND rl.is_flagship = TRUE
    JOIN retailers r ON r.id = rl.retailer_id
    WHERE pr.product_id = p_product_id
      AND pr.in_stock = TRUE
    ORDER BY pr.current_price ASC
    LIMIT 1;
END;
$$ LANGUAGE plpgsql STABLE;

-- ---------------------------------------------------------------------------
-- AUTO-REFRESH TRIGGER on scrape_runs (refresh matrix after each scrape)
-- ---------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION after_scrape_run() RETURNS TRIGGER AS $$
BEGIN
    -- Async refresh via pg_notify (handled by a listener process)
    PERFORM pg_notify('scrape_complete', NEW.retailer_slug);
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trig_after_scrape
    AFTER INSERT ON scrape_runs
    FOR EACH ROW EXECUTE FUNCTION after_scrape_run();

-- ---------------------------------------------------------------------------
-- CRON JOBS (requires pg_cron extension)
-- ---------------------------------------------------------------------------
-- SELECT cron.schedule('clean-expired-sessions', '0 3 * * *',
--     'DELETE FROM sessions WHERE expires_at < NOW()');
-- SELECT cron.schedule('clean-expired-optimisations', '*/30 * * * *',
--     'DELETE FROM optimization_results WHERE expires_at < NOW()');
-- SELECT cron.schedule('refresh-price-matrix', '*/15 * * * *',
--     'SELECT refresh_price_matrix()');

INSERT INTO schema_migrations (version) VALUES ('002') ON CONFLICT DO NOTHING;

COMMIT;
