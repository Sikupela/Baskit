-- ============================================================
-- basketZA — Seed Data: Brands, Products, Prices (ZAR)
-- ============================================================

-- ──────────────────────────────────────────────────────────────
-- BRANDS
-- ──────────────────────────────────────────────────────────────
INSERT INTO brands (id, name, is_generic) VALUES
    ('b0000001-0000-0000-0000-000000000001', 'Woolworths',       FALSE),
    ('b0000001-0000-0000-0000-000000000002', 'Checkers',         FALSE),
    ('b0000001-0000-0000-0000-000000000003', 'Pick n Pay',       FALSE),
    ('b0000001-0000-0000-0000-000000000004', 'Shoprite',         FALSE),
    ('b0000001-0000-0000-0000-000000000005', 'Clover',           FALSE),
    ('b0000001-0000-0000-0000-000000000006', 'Sasko',            FALSE),
    ('b0000001-0000-0000-0000-000000000007', 'Spar',             FALSE),
    ('b0000001-0000-0000-0000-000000000008', 'Freshpak',         FALSE),
    ('b0000001-0000-0000-0000-000000000009', 'Simba',            FALSE),
    ('b0000001-0000-0000-0000-000000000010', 'Koo',              FALSE),
    ('b0000001-0000-0000-0000-000000000011', 'All Gold',         FALSE),
    ('b0000001-0000-0000-0000-000000000012', 'Ouma',             FALSE),
    ('b0000001-0000-0000-0000-000000000013', 'Black Cat',        FALSE),
    ('b0000001-0000-0000-0000-000000000014', 'Nola',             FALSE),
    ('b0000001-0000-0000-0000-000000000015', 'No Name',          TRUE),
    ('b0000001-0000-0000-0000-000000000016', 'Housebrand',       TRUE),
    ('b0000001-0000-0000-0000-000000000017', 'Spar Value',       TRUE),
    ('b0000001-0000-0000-0000-000000000018', 'PnP Value',        TRUE);

-- ──────────────────────────────────────────────────────────────
-- PRODUCTS (representative SA grocery catalog)
-- ──────────────────────────────────────────────────────────────
-- Format: (id, category_id, brand_id, name, generic_name, unit, unit_size)

INSERT INTO products (id, category_id, brand_id, name, generic_name, unit, unit_size) VALUES
-- MEAT & PROTEIN (cat 1)
('p001','p0000001-0000-0000-0000-000000000001', 1, NULL, 'Chicken Breast Fillet',   'Chicken Breast',  'kg',   1.0),
('p002','p0000001-0000-0000-0000-000000000002', 1, NULL, 'Chicken Drumsticks',      'Chicken Pieces',  'kg',   1.0),
('p003','p0000001-0000-0000-0000-000000000003', 1, NULL, 'Beef Mince',              'Beef Mince',      'kg',   0.5),
('p004','p0000001-0000-0000-0000-000000000004', 1, NULL, 'Pork Sausages 500g',      'Pork Sausages',   'g',  500.0),
('p005','p0000001-0000-0000-0000-000000000005', 1, NULL, 'Pilchards in Tomato',     'Tinned Fish',     'g',  400.0),
-- DAIRY (cat 2)
('p010','p0000001-0000-0000-0000-000000000010', 2, 'b0000001-0000-0000-0000-000000000005', 'Clover Full Cream Milk 2L',  'Full Cream Milk 2L',  'L', 2.0),
('p011','p0000001-0000-0000-0000-000000000011', 2, NULL, 'Free Range Eggs 6pk',     'Eggs 6pk',        'each', 6.0),
('p012','p0000001-0000-0000-0000-000000000012', 2, NULL, 'Cheddar Cheese 400g',     'Cheddar Cheese',  'g',  400.0),
('p013','p0000001-0000-0000-0000-000000000013', 2, 'b0000001-0000-0000-0000-000000000005', 'Clover Butter 500g',  'Butter 500g',  'g', 500.0),
('p014','p0000001-0000-0000-0000-000000000014', 2, NULL, 'Full Cream Yoghurt 500g', 'Yoghurt',         'g',  500.0),
-- STAPLES & CARBS (cat 3)
('p020','p0000001-0000-0000-0000-000000000020', 3, NULL, 'Basmati Rice 2kg',        'Rice 2kg',        'kg',   2.0),
('p021','p0000001-0000-0000-0000-000000000021', 3, NULL, 'White Maize Meal 5kg',    'Maize Meal 5kg',  'kg',   5.0),
('p022','p0000001-0000-0000-0000-000000000022', 3, NULL, 'Sunflower Oil 2L',        'Cooking Oil 2L',  'L',    2.0),
('p023','p0000001-0000-0000-0000-000000000023', 3, NULL, 'Sugar White 2kg',         'Sugar 2kg',       'kg',   2.0),
('p024','p0000001-0000-0000-0000-000000000024', 3, NULL, 'Pasta Spaghetti 500g',    'Pasta 500g',      'g',  500.0),
-- FRUIT & VEG (cat 4)
('p030','p0000001-0000-0000-0000-000000000030', 4, NULL, 'Tomatoes Loose',          'Tomatoes',        'kg',   1.0),
('p031','p0000001-0000-0000-0000-000000000031', 4, NULL, 'Onions 1kg bag',          'Onions 1kg',      'kg',   1.0),
('p032','p0000001-0000-0000-0000-000000000032', 4, NULL, 'Potatoes 2kg bag',        'Potatoes 2kg',    'kg',   2.0),
('p033','p0000001-0000-0000-0000-000000000033', 4, NULL, 'Carrots 500g',            'Carrots',         'g',  500.0),
('p034','p0000001-0000-0000-0000-000000000034', 4, NULL, 'Cabbage Head',            'Cabbage',         'each', 1.0),
-- BAKERY (cat 5)
('p040','p0000001-0000-0000-0000-000000000040', 5, 'b0000001-0000-0000-0000-000000000006', 'Sasko White Bread 700g',  'White Bread 700g', 'g', 700.0),
('p041','p0000001-0000-0000-0000-000000000041', 5, NULL, 'Brown Bread 700g',        'Brown Bread 700g','g',  700.0),
('p042','p0000001-0000-0000-0000-000000000042', 5, 'b0000001-0000-0000-0000-000000000012', 'Ouma Rusks 500g', 'Rusks 500g', 'g', 500.0),
-- PANTRY (cat 10)
('p050','p0000001-0000-0000-0000-000000000050', 10, 'b0000001-0000-0000-0000-000000000010', 'Koo Baked Beans 410g', 'Baked Beans', 'g', 410.0),
('p051','p0000001-0000-0000-0000-000000000051', 10, 'b0000001-0000-0000-0000-000000000011', 'All Gold Tomato Sauce 700g', 'Tomato Sauce', 'g', 700.0),
('p052','p0000001-0000-0000-0000-000000000052', 10, NULL, 'Peanut Butter 400g',     'Peanut Butter',   'g',  400.0),
('p053','p0000001-0000-0000-0000-000000000053', 10, 'b0000001-0000-0000-0000-000000000008', 'Freshpak Rooibos 80s', 'Rooibos Tea', 'each', 80.0),
('p054','p0000001-0000-0000-0000-000000000054', 10, NULL, 'Instant Coffee 200g',    'Coffee 200g',     'g',  200.0);

-- Fix UUID format (use proper UUIDs for products)
-- In production these would be uuid_generate_v4(); using short codes for readability above
-- The schema allows text in VARCHAR positions so adjust as needed

-- ──────────────────────────────────────────────────────────────
-- PRICES per retailer (ZAR, realistic SA 2025 pricing)
-- ──────────────────────────────────────────────────────────────
-- We reference retailers by slug sub-select for portability

-- Helper: prices for Chicken Breast 1kg (p001)
INSERT INTO prices (product_id, retailer_id, price, was_price, on_promotion) VALUES
('p001', (SELECT id FROM retailers WHERE slug='checkers'),     89.99,  NULL,   FALSE),
('p001', (SELECT id FROM retailers WHERE slug='pick-n-pay'),   94.99,  NULL,   FALSE),
('p001', (SELECT id FROM retailers WHERE slug='shoprite'),     87.99,  NULL,   FALSE),
('p001', (SELECT id FROM retailers WHERE slug='woolworths'),  129.99,  NULL,   FALSE),
('p001', (SELECT id FROM retailers WHERE slug='spar'),         91.99,  NULL,   FALSE),
('p001', (SELECT id FROM retailers WHERE slug='food-lovers'),  99.99, 109.99,  TRUE);

-- Milk 2L (p010)
INSERT INTO prices (product_id, retailer_id, price, was_price, on_promotion) VALUES
('p010', (SELECT id FROM retailers WHERE slug='checkers'),     32.99,  NULL,   FALSE),
('p010', (SELECT id FROM retailers WHERE slug='pick-n-pay'),   33.99,  NULL,   FALSE),
('p010', (SELECT id FROM retailers WHERE slug='shoprite'),     28.99, 36.99,   TRUE),
('p010', (SELECT id FROM retailers WHERE slug='woolworths'),   39.99,  NULL,   FALSE),
('p010', (SELECT id FROM retailers WHERE slug='spar'),         34.99,  NULL,   FALSE),
('p010', (SELECT id FROM retailers WHERE slug='makro'),        29.50,  NULL,   FALSE);

-- Eggs 6pk (p011)
INSERT INTO prices (product_id, retailer_id, price, was_price, on_promotion) VALUES
('p011', (SELECT id FROM retailers WHERE slug='checkers'),     34.99, 49.99,   TRUE),
('p011', (SELECT id FROM retailers WHERE slug='pick-n-pay'),   38.99,  NULL,   FALSE),
('p011', (SELECT id FROM retailers WHERE slug='shoprite'),     36.99,  NULL,   FALSE),
('p011', (SELECT id FROM retailers WHERE slug='woolworths'),   54.99,  NULL,   FALSE),
('p011', (SELECT id FROM retailers WHERE slug='spar'),         39.99,  NULL,   FALSE);

-- Basmati Rice 2kg (p020)
INSERT INTO prices (product_id, retailer_id, price, was_price, on_promotion) VALUES
('p020', (SELECT id FROM retailers WHERE slug='checkers'),     44.99,  NULL,   FALSE),
('p020', (SELECT id FROM retailers WHERE slug='pick-n-pay'),   39.99, 54.99,   TRUE),
('p020', (SELECT id FROM retailers WHERE slug='shoprite'),     41.99,  NULL,   FALSE),
('p020', (SELECT id FROM retailers WHERE slug='woolworths'),   59.99,  NULL,   FALSE),
('p020', (SELECT id FROM retailers WHERE slug='spar'),         43.99,  NULL,   FALSE),
('p020', (SELECT id FROM retailers WHERE slug='makro'),        34.99,  NULL,   FALSE);

-- Maize Meal 5kg (p021)
INSERT INTO prices (product_id, retailer_id, price, was_price, on_promotion) VALUES
('p021', (SELECT id FROM retailers WHERE slug='checkers'),     54.99,  NULL,   FALSE),
('p021', (SELECT id FROM retailers WHERE slug='pick-n-pay'),   52.99,  NULL,   FALSE),
('p021', (SELECT id FROM retailers WHERE slug='shoprite'),     49.99,  NULL,   FALSE),
('p021', (SELECT id FROM retailers WHERE slug='woolworths'),   74.99,  NULL,   FALSE),
('p021', (SELECT id FROM retailers WHERE slug='makro'),        42.99,  NULL,   FALSE);

-- Sunflower Oil 2L (p022)
INSERT INTO prices (product_id, retailer_id, price, was_price, on_promotion) VALUES
('p022', (SELECT id FROM retailers WHERE slug='checkers'),     49.99,  NULL,   FALSE),
('p022', (SELECT id FROM retailers WHERE slug='pick-n-pay'),   47.99,  NULL,   FALSE),
('p022', (SELECT id FROM retailers WHERE slug='shoprite'),     44.99,  NULL,   FALSE),
('p022', (SELECT id FROM retailers WHERE slug='woolworths'),   62.99,  NULL,   FALSE),
('p022', (SELECT id FROM retailers WHERE slug='makro'),        38.99,  NULL,   FALSE);

-- White Bread (p040)
INSERT INTO prices (product_id, retailer_id, price, was_price, on_promotion) VALUES
('p040', (SELECT id FROM retailers WHERE slug='checkers'),     17.99,  NULL,   FALSE),
('p040', (SELECT id FROM retailers WHERE slug='pick-n-pay'),   16.99,  NULL,   FALSE),
('p040', (SELECT id FROM retailers WHERE slug='shoprite'),     15.99,  NULL,   FALSE),
('p040', (SELECT id FROM retailers WHERE slug='woolworths'),   27.99,  NULL,   FALSE),
('p040', (SELECT id FROM retailers WHERE slug='spar'),         17.49,  NULL,   FALSE);

-- Tomatoes per kg (p030)
INSERT INTO prices (product_id, retailer_id, price, was_price, on_promotion) VALUES
('p030', (SELECT id FROM retailers WHERE slug='checkers'),     22.99,  NULL,   FALSE),
('p030', (SELECT id FROM retailers WHERE slug='pick-n-pay'),   19.99,  NULL,   FALSE),
('p030', (SELECT id FROM retailers WHERE slug='shoprite'),     18.99,  NULL,   FALSE),
('p030', (SELECT id FROM retailers WHERE slug='woolworths'),   34.99,  NULL,   FALSE),
('p030', (SELECT id FROM retailers WHERE slug='food-lovers'),  24.99,  NULL,   FALSE);

-- Baked Beans (p050)
INSERT INTO prices (product_id, retailer_id, price, was_price, on_promotion) VALUES
('p050', (SELECT id FROM retailers WHERE slug='checkers'),     14.99,  NULL,   FALSE),
('p050', (SELECT id FROM retailers WHERE slug='pick-n-pay'),   13.99,  NULL,   FALSE),
('p050', (SELECT id FROM retailers WHERE slug='shoprite'),     12.99,  NULL,   FALSE),
('p050', (SELECT id FROM retailers WHERE slug='woolworths'),   21.99,  NULL,   FALSE),
('p050', (SELECT id FROM retailers WHERE slug='makro'),        10.50,  NULL,   FALSE);

-- Cheddar Cheese 400g (p012)
INSERT INTO prices (product_id, retailer_id, price, was_price, on_promotion) VALUES
('p012', (SELECT id FROM retailers WHERE slug='checkers'),     74.99,  NULL,   FALSE),
('p012', (SELECT id FROM retailers WHERE slug='pick-n-pay'),   69.99,  NULL,   FALSE),
('p012', (SELECT id FROM retailers WHERE slug='shoprite'),     64.99,  NULL,   FALSE),
('p012', (SELECT id FROM retailers WHERE slug='woolworths'),   99.99,  NULL,   FALSE),
('p012', (SELECT id FROM retailers WHERE slug='spar'),         72.99,  NULL,   FALSE);
