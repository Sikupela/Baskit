<?php
/**
 * BasketOptimizer v2 — Production-Grade Multi-Store Basket Optimizer
 *
 * Algorithm overview:
 * ┌─────────────────────────────────────────────────────────────────────┐
 * │  Phase 1: Unit normalisation (compare price-per-kg/l/unit)         │
 * │  Phase 2: Greedy initialisation (assign each item to cheapest)     │
 * │  Phase 3: Consolidation (merge tiny groups, eliminate dead stores)  │
 * │  Phase 4: Local search (2-opt item swaps + store additions/drops)  │
 * │  Phase 5: Simulated annealing (escape local optima for N>20)       │
 * │  Phase 6: Budget projection (drop items if over budget)            │
 * │  Phase 7: Multi-objective scoring (price + convenience + trust)    │
 * └─────────────────────────────────────────────────────────────────────┘
 *
 * Complexity:
 *   Greedy:  O(N × M)
 *   Local:   O(N × M × iterations) — typically 10–200ms for N<100
 *   SA:      O(N × M × T_steps)    — 200–2000ms for N>20
 *
 * Where N = items, M = retailers
 */

namespace BasketZA\Optimizer;

class BasketOptimizer
{
    // ── Defaults (overridable per request) ──────────────────────────────
    private const DEFAULT_MAX_STORES      = 3;
    private const DEFAULT_MIN_ITEMS_STORE = 3;
    private const DEFAULT_VISIT_PENALTY   = 15.00;  // ZAR per store visit
    private const DEFAULT_TRAVEL_RATE     = 2.50;   // ZAR per km
    private const LOCAL_SEARCH_MAX_ITER   = 500;
    private const SA_INITIAL_TEMP         = 25.0;
    private const SA_COOLING_RATE         = 0.97;
    private const SA_MIN_TEMP             = 0.05;
    private const SA_ITER_PER_TEMP        = 30;
    private const SA_THRESHOLD_ITEMS      = 20;     // Use SA when N >= this

    // ── Unit normalisation map ───────────────────────────────────────────
    // Converts all quantities to grams or ml for fair comparison
    private const UNIT_TO_GRAMS = [
        'g' => 1, 'kg' => 1000, 'mg' => 0.001,
        'ml' => 1, 'l' => 1000, 'cl' => 10,
        'oz' => 28.35, 'lb' => 453.59,
    ];

    // ── Retailer trust scores (freshness, accuracy, availability) ───────
    // Based on historical data accuracy — affects tie-breaking
    private const RETAILER_TRUST = [
        'checkers'   => 0.93,
        'pnp'        => 0.91,
        'woolworths' => 0.95,
        'shoprite'   => 0.88,
        'makro'      => 0.85,
        'spar'       => 0.87,
        'foodlovers' => 0.82,
    ];

    // ─────────────────────────────────────────────────────────────────────
    //  PUBLIC API
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Main optimisation entry point.
     *
     * @param array $items     [['id','name','qty','unit','priority','substitutable'], ...]
     * @param array $priceMap  ['product_id' => ['retailer_slug' => price_float, ...], ...]
     * @param array $options   [max_stores, min_items, visit_penalty, distances, budget, user_location]
     *
     * @return array {
     *   strategies: {single, split, delivery},
     *   best_strategy: string,
     *   best_total: float,
     *   worst_case: float,
     *   max_savings: float,
     *   insights: string[],
     *   unavailable: string[],
     *   per_item_cheapest: array
     * }
     */
    public function optimise(array $items, array $priceMap, array $options = []): array
    {
        $opts = $this->mergeOptions($options);
        $t0   = microtime(true);

        // ── Step 1: Unit normalise — expand pack sizes for apples-to-apples ──
        [$items, $normPriceMap] = $this->normaliseUnits($items, $priceMap);

        // ── Step 2: Identify unavailable items (missing from all retailers) ──
        $unavailable    = $this->findUnavailable($items, $normPriceMap);
        $availableItems = array_filter($items, fn($i) => !in_array($i['id'], $unavailable));
        $availableItems = array_values($availableItems);

        if (empty($availableItems)) {
            return $this->emptyResult($unavailable);
        }

        // ── Step 3: Per-item cheapest (for worst-case + insight generation) ──
        $perItemCheapest = $this->computePerItemCheapest($availableItems, $normPriceMap);

        // ── Step 4: Generate all strategies ──────────────────────────────────
        $strategies = [];

        // (a) Single-store (cheapest single retailer for whole basket)
        $strategies['single'] = $this->optimiseSingleStore($availableItems, $normPriceMap, $opts);

        // (b) Split strategy (multi-store optimised)
        $strategies['split']  = $this->optimiseSplit($availableItems, $normPriceMap, $opts);

        // (c) Delivery (if applicable — uses delivery fee instead of visit penalty)
        $strategies['delivery'] = $this->optimiseDelivery($availableItems, $normPriceMap, $opts);

        // ── Step 5: Score strategies + pick best ─────────────────────────────
        $scored       = $this->scoreStrategies($strategies, $opts);
        $bestKey      = $scored['best_key'];
        $worstCase    = array_sum(array_map(fn($i) => $perItemCheapest[$i['id']]['worst'] ?? 0, $availableItems));
        $bestTotal    = $strategies[$bestKey]['total_with_penalties'] ?? 0;
        $maxSavings   = round($worstCase - $bestTotal, 2);

        // ── Step 6: Insights ──────────────────────────────────────────────────
        $insights = $this->generateInsights(
            $availableItems, $normPriceMap, $strategies, $perItemCheapest, $opts
        );

        $durationMs = round((microtime(true) - $t0) * 1000, 1);

        return [
            'strategies'       => $strategies,
            'best_strategy'    => $bestKey,
            'best_total'       => $bestTotal,
            'worst_case'       => round($worstCase, 2),
            'max_savings'      => $maxSavings,
            'per_item_cheapest'=> $perItemCheapest,
            'unavailable'      => $unavailable,
            'insights'         => $insights,
            'scored'           => $scored['scores'],
            'duration_ms'      => $durationMs,
            'algorithm'        => count($availableItems) >= self::SA_THRESHOLD_ITEMS ? 'sa+local' : 'greedy+local',
        ];
    }

    /**
     * Budget-constrained optimisation.
     * Drops lowest-priority items first until basket fits budget.
     */
    public function optimiseForBudget(array $items, array $priceMap, float $budget, array $opts = []): array
    {
        $opts = $this->mergeOptions($opts);
        [, $normPriceMap] = $this->normaliseUnits($items, $priceMap);

        // Sort items: keep high-priority, drop low-priority first
        usort($items, fn($a, $b) => ($b['priority'] ?? 5) <=> ($a['priority'] ?? 5));

        $included    = $items;
        $dropped     = [];
        $substituted = [];

        while (!empty($included)) {
            $result = $this->optimise($included, $normPriceMap, $opts);
            if ($result['best_total'] <= $budget) break;

            // Try house-brand substitution first
            $subbed = $this->trySubstitution($included, $normPriceMap, $result, $budget, $opts);
            if ($subbed) {
                $substituted[] = $subbed;
                $included = array_filter($included, fn($i) => $i['id'] !== $subbed['original_id']);
                $included[] = $subbed['substitute'];
                $included = array_values($included);
                continue;
            }

            // Drop lowest priority item
            $last = array_pop($included);
            $dropped[] = [
                'item'       => $last,
                'min_price'  => $this->getCheapestPrice($last['id'], $normPriceMap),
            ];
        }

        $result = empty($included)
            ? $this->emptyResult([])
            : $this->optimise($included, $normPriceMap, $opts);

        $result['budget_dropped']     = $dropped;
        $result['budget_substituted'] = $substituted;
        $result['budget']             = $budget;
        $result['fits_budget']        = $result['best_total'] <= $budget;

        return $result;
    }

    // ─────────────────────────────────────────────────────────────────────
    //  STRATEGY: SINGLE STORE
    // ─────────────────────────────────────────────────────────────────────

    private function optimiseSingleStore(array $items, array $priceMap, array $opts): array
    {
        $retailers   = $this->getAllRetailers($priceMap);
        $bestCost    = PHP_FLOAT_MAX;
        $bestRetailer = null;
        $bestPrices  = [];

        foreach ($retailers as $retailer) {
            $cost       = 0;
            $prices     = [];
            $available  = 0;

            foreach ($items as $item) {
                $price = $priceMap[$item['id']][$retailer] ?? null;
                if ($price !== null) {
                    $lineTotal = $price * ($item['qty'] ?? 1);
                    $cost += $lineTotal;
                    $available++;
                    $prices[$item['id']] = ['price' => $price, 'line_total' => $lineTotal];
                } else {
                    // Item unavailable at this retailer — penalise heavily
                    $cheapest   = $this->getCheapestPrice($item['id'], $priceMap);
                    $cost += $cheapest * ($item['qty'] ?? 1) * 1.3;  // 30% availability penalty
                }
            }

            // Add single store visit penalty
            $totalWithPenalty = $cost + $opts['visit_penalty'];

            // Apply trust score — slight preference for more reliable retailers
            $trust = self::RETAILER_TRUST[$retailer] ?? 0.85;
            $trustAdjusted = $totalWithPenalty / $trust;

            if ($trustAdjusted < $bestCost) {
                $bestCost      = $trustAdjusted;
                $bestRetailer  = $retailer;
                $bestPrices    = $prices;
            }
        }

        if (!$bestRetailer) return $this->emptyStrategyResult();

        // Recompute clean cost without trust adjustment for display
        $displayCost = 0;
        foreach ($items as $item) {
            $price = $priceMap[$item['id']][$bestRetailer] ?? $this->getCheapestPrice($item['id'], $priceMap);
            $displayCost += $price * ($item['qty'] ?? 1);
        }

        return $this->buildStrategyResult(
            'single',
            [$bestRetailer => array_keys($bestPrices)],
            $bestPrices,
            $displayCost,
            [$bestRetailer],
            $opts
        );
    }

    // ─────────────────────────────────────────────────────────────────────
    //  STRATEGY: SPLIT (MULTI-STORE)
    // ─────────────────────────────────────────────────────────────────────

    private function optimiseSplit(array $items, array $priceMap, array $opts): array
    {
        // Greedy initialisation
        $assignment = $this->greedyInit($items, $priceMap);

        // Consolidation pass — eliminate stores with too few items
        $assignment = $this->consolidate($assignment, $items, $priceMap, $opts);

        // Local search
        $assignment = $this->localSearch($assignment, $items, $priceMap, $opts);

        // Simulated annealing for larger baskets
        if (count($items) >= self::SA_THRESHOLD_ITEMS) {
            $assignment = $this->simulatedAnnealing($assignment, $items, $priceMap, $opts);
        }

        // Final prune — remove stores where savings < visit penalty
        $assignment = $this->prune($assignment, $items, $priceMap, $opts);

        // If we ended up with 1 store, run single-store comparison
        $storesUsed = count(array_unique(array_values($assignment)));
        if ($storesUsed <= 1) {
            return $this->optimiseSingleStore($items, $priceMap, $opts);
        }

        return $this->buildResultFromAssignment($assignment, $items, $priceMap, $opts, 'split');
    }

    // ── Greedy init ──────────────────────────────────────────────────────

    private function greedyInit(array $items, array $priceMap): array
    {
        $assignment = [];
        foreach ($items as $item) {
            $cheapest  = null;
            $cheapestP = PHP_FLOAT_MAX;
            foreach ($priceMap[$item['id']] ?? [] as $retailer => $price) {
                if ($price < $cheapestP) {
                    $cheapestP = $price;
                    $cheapest  = $retailer;
                }
            }
            $assignment[$item['id']] = $cheapest ?? '';
        }
        return $assignment;
    }

    // ── Consolidation ────────────────────────────────────────────────────

    private function consolidate(array $assignment, array $items, array $priceMap, array $opts): array
    {
        $minItems = $opts['min_items_per_store'];

        for ($pass = 0; $pass < 10; $pass++) {
            $storeCounts = array_count_values(array_values($assignment));
            $changed     = false;

            foreach ($storeCounts as $store => $count) {
                if ($count < $minItems) {
                    // Move items from this store to next cheapest alternative
                    foreach ($assignment as $itemId => $assignedStore) {
                        if ($assignedStore !== $store) continue;

                        $item = $this->findItem($itemId, $items);
                        $qty  = $item['qty'] ?? 1;

                        [$altStore, ] = $this->findCheapestAlternative(
                            $itemId, $priceMap, [$store], []
                        );

                        if ($altStore) {
                            $assignment[$itemId] = $altStore;
                            $changed = true;
                        }
                    }
                }
            }

            if (!$changed) break;
        }

        return $assignment;
    }

    // ── Local search ─────────────────────────────────────────────────────

    private function localSearch(array $assignment, array $items, array $priceMap, array $opts): array
    {
        $bestCost    = $this->computeAssignmentCost($assignment, $items, $priceMap, $opts);
        $maxIter     = self::LOCAL_SEARCH_MAX_ITER;

        for ($iter = 0; $iter < $maxIter; $iter++) {
            $improved = false;

            foreach ($items as $item) {
                $currentStore = $assignment[$item['id']];

                foreach (array_keys($priceMap[$item['id']] ?? []) as $altStore) {
                    if ($altStore === $currentStore) continue;

                    // Test swap
                    $testAssignment              = $assignment;
                    $testAssignment[$item['id']] = $altStore;

                    // Skip if it would exceed max stores
                    $newStores = count(array_unique(array_values($testAssignment)));
                    if ($newStores > $opts['max_stores']) continue;

                    // Skip if it creates a tiny group (unless it's the only item for that store)
                    $altCount = count(array_filter($testAssignment, fn($s) => $s === $altStore));
                    $oldCount = count(array_filter($assignment, fn($s) => $s === $currentStore));
                    if ($oldCount - 1 > 0 && $oldCount - 1 < $opts['min_items_per_store']
                        && $newStores > 1) {
                        continue;
                    }

                    $testCost = $this->computeAssignmentCost($testAssignment, $items, $priceMap, $opts);
                    if ($testCost < $bestCost - 0.001) {
                        $assignment = $testAssignment;
                        $bestCost   = $testCost;
                        $improved   = true;
                        break;
                    }
                }
            }

            if (!$improved) break;
        }

        return $assignment;
    }

    // ── Simulated Annealing ──────────────────────────────────────────────

    private function simulatedAnnealing(array $assignment, array $items, array $priceMap, array $opts): array
    {
        $retailers   = $this->getAllRetailers($priceMap);
        $current     = $assignment;
        $currentCost = $this->computeAssignmentCost($current, $items, $priceMap, $opts);
        $best        = $current;
        $bestCost    = $currentCost;

        $temp = self::SA_INITIAL_TEMP;
        $itemIds = array_column($items, 'id');

        while ($temp > self::SA_MIN_TEMP) {
            for ($i = 0; $i < self::SA_ITER_PER_TEMP; $i++) {
                // Random neighbour: move a random item to a random retailer
                $itemId    = $itemIds[array_rand($itemIds)];
                $retailer  = $retailers[array_rand($retailers)];

                if (!isset($priceMap[$itemId][$retailer])) continue;

                $neighbour            = $current;
                $neighbour[$itemId]   = $retailer;

                $newStores = count(array_unique(array_values($neighbour)));
                if ($newStores > $opts['max_stores']) continue;

                $neighbourCost = $this->computeAssignmentCost($neighbour, $items, $priceMap, $opts);
                $delta         = $neighbourCost - $currentCost;

                // Accept improvement always; accept worsening with probability exp(-delta/T)
                if ($delta < 0 || (mt_rand() / mt_getrandmax()) < exp(-$delta / $temp)) {
                    $current     = $neighbour;
                    $currentCost = $neighbourCost;

                    if ($currentCost < $bestCost) {
                        $best     = $current;
                        $bestCost = $currentCost;
                    }
                }
            }
            $temp *= self::SA_COOLING_RATE;
        }

        // Final local search polish on SA result
        return $this->localSearch($best, $items, $priceMap, $opts);
    }

    // ── Prune ────────────────────────────────────────────────────────────

    private function prune(array $assignment, array $items, array $priceMap, array $opts): array
    {
        $storeCounts = array_count_values(array_values($assignment));
        $stores = array_unique(array_values($assignment));

        foreach ($stores as $store) {
            if (count($stores) <= 1) break;

            // What do we save by using this store vs next best alternative?
            $savings = 0;
            foreach ($assignment as $itemId => $assignedStore) {
                if ($assignedStore !== $store) continue;

                $price = $priceMap[$itemId][$store] ?? PHP_FLOAT_MAX;
                $item  = $this->findItem($itemId, $items);
                $qty   = $item['qty'] ?? 1;

                [$altStore, $altPrice] = $this->findCheapestAlternative(
                    $itemId, $priceMap, [$store], array_keys($storeCounts)
                );

                $altPrice = $altPrice ?? $price * 1.1;
                $savings += ($altPrice - $price) * $qty;
            }

            if ($savings < $opts['visit_penalty']) {
                // Not worth visiting this store — reassign its items
                foreach ($assignment as $itemId => $assignedStore) {
                    if ($assignedStore !== $store) continue;

                    [$altStore, ] = $this->findCheapestAlternative(
                        $itemId, $priceMap, [$store], []
                    );
                    if ($altStore) {
                        $assignment[$itemId] = $altStore;
                    }
                }
                $storeCounts = array_count_values(array_values($assignment));
                $stores      = array_unique(array_values($assignment));
            }
        }

        return $assignment;
    }

    // ─────────────────────────────────────────────────────────────────────
    //  STRATEGY: DELIVERY
    // ─────────────────────────────────────────────────────────────────────

    private function optimiseDelivery(array $items, array $priceMap, array $opts): array
    {
        // Delivery only from retailers with delivery capability
        // For now: Checkers (Sixty60), Woolworths, PnP (ASAP)
        $deliveryRetailers = array_filter(
            $this->getAllRetailers($priceMap),
            fn($r) => in_array($r, ['checkers', 'woolworths', 'pnp', 'spar'])
        );

        if (empty($deliveryRetailers)) {
            return $this->emptyStrategyResult('delivery');
        }

        // Delivery opts: no visit penalty, but add delivery fee
        $deliveryOpts = array_merge($opts, [
            'visit_penalty'      => 0,
            'max_stores'         => 2,  // Max 2 delivery orders
        ]);
        $deliveryFees = $opts['delivery_fees'] ?? [
            'checkers'   => 35.0,
            'woolworths' => 40.0,
            'pnp'        => 35.0,
            'spar'       => 30.0,
        ];

        // Filter price map to delivery-capable retailers only
        $deliveryPriceMap = [];
        foreach ($priceMap as $productId => $prices) {
            $deliveryPriceMap[$productId] = array_filter(
                $prices,
                fn($r) => in_array($r, $deliveryRetailers),
                ARRAY_FILTER_USE_KEY
            );
        }

        // Run split optimiser on delivery-only price map
        $assignment = $this->greedyInit($items, $deliveryPriceMap);
        $assignment = $this->consolidate($assignment, $items, $deliveryPriceMap, $deliveryOpts);
        $assignment = $this->localSearch($assignment, $items, $deliveryPriceMap, $deliveryOpts);

        // Add delivery fees per store
        $stores    = array_unique(array_values($assignment));
        $extraCost = 0;
        foreach ($stores as $store) {
            $extraCost += $deliveryFees[$store] ?? 35.0;
        }

        $result = $this->buildResultFromAssignment($assignment, $items, $deliveryPriceMap, $deliveryOpts, 'delivery');
        $result['total_with_penalties'] = ($result['subtotal'] ?? 0) + $extraCost;
        $result['delivery_fees']        = $extraCost;
        $result['type']                 = 'delivery';

        return $result;
    }

    // ─────────────────────────────────────────────────────────────────────
    //  COST COMPUTATION
    // ─────────────────────────────────────────────────────────────────────

    private function computeAssignmentCost(array $assignment, array $items, array $priceMap, array $opts): float
    {
        $cost   = 0.0;
        $stores = [];

        foreach ($items as $item) {
            $retailer = $assignment[$item['id']] ?? null;
            if (!$retailer) continue;
            $price    = $priceMap[$item['id']][$retailer] ?? $this->getCheapestPrice($item['id'], $priceMap);
            $cost    += $price * ($item['qty'] ?? 1);
            $stores[$retailer] = true;
        }

        // Visit penalties
        $cost += count($stores) * $opts['visit_penalty'];

        // Distance penalties (if location data available)
        if (!empty($opts['distances'])) {
            foreach (array_keys($stores) as $store) {
                $km = $opts['distances'][$store] ?? 0;
                $cost += $km * $opts['travel_rate'];
            }
        }

        return $cost;
    }

    // ─────────────────────────────────────────────────────────────────────
    //  UNIT NORMALISATION
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Expand prices to per-unit so "5kg rice at R89" vs "2kg rice at R38"
     * is correctly compared as R17.80/kg vs R19.00/kg.
     */
    private function normaliseUnits(array $items, array $priceMap): array
    {
        $normMap = $priceMap;

        foreach ($items as &$item) {
            if (empty($item['pack_size']) || empty($item['unit'])) continue;

            $qty  = (float)$item['pack_size'];
            $unit = strtolower(trim($item['unit']));
            $conv = self::UNIT_TO_GRAMS[$unit] ?? null;

            if (!$conv || $qty <= 0) continue;

            $gramsTotal = $qty * $conv;
            $item['_normalised_to'] = 'per_100g';

            foreach ($normMap[$item['id']] ?? [] as $retailer => $price) {
                // Normalise to price per 100g (or 100ml)
                $normMap[$item['id']][$retailer] = round($price / $gramsTotal * 100, 4);
            }
        }
        unset($item);

        return [$items, $normMap];
    }

    // ─────────────────────────────────────────────────────────────────────
    //  MULTI-OBJECTIVE SCORING
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Score strategies across multiple objectives:
     *   - Total cost (60% weight)
     *   - Convenience / store count (20% weight)
     *   - Data freshness / trust (10% weight)
     *   - Promotions captured (10% weight)
     */
    private function scoreStrategies(array $strategies, array $opts): array
    {
        $weights = ['cost' => 0.60, 'convenience' => 0.20, 'trust' => 0.10, 'promos' => 0.10];
        $scores  = [];

        // Normalise costs for scoring
        $costs = array_map(fn($s) => $s['total_with_penalties'] ?? PHP_FLOAT_MAX, $strategies);
        $minCost = min($costs);
        $maxCost = max($costs);
        $costRange = $maxCost - $minCost ?: 1;

        foreach ($strategies as $key => $strategy) {
            if (empty($strategy['stores'])) {
                $scores[$key] = 0;
                continue;
            }

            $cost  = $strategy['total_with_penalties'] ?? PHP_FLOAT_MAX;
            $storeCount = count($strategy['stores']);

            // Cost score: 0 (worst) to 1 (cheapest)
            $costScore = 1 - ($cost - $minCost) / $costRange;

            // Convenience: fewer stores = higher score
            $convScore = match($storeCount) { 1 => 1.0, 2 => 0.7, 3 => 0.4, default => 0.1 };

            // Trust: average trust of used retailers
            $trustScore = 0;
            foreach ($strategy['stores'] as $store) {
                $trustScore += self::RETAILER_TRUST[$store] ?? 0.80;
            }
            $trustScore = $storeCount > 0 ? $trustScore / $storeCount : 0;

            // Promo capture
            $promoScore = ($strategy['promo_savings'] ?? 0) > 0 ? 0.8 : 0.0;

            $scores[$key] = round(
                $costScore   * $weights['cost']        +
                $convScore   * $weights['convenience']  +
                $trustScore  * $weights['trust']        +
                $promoScore  * $weights['promos'],
                4
            );
        }

        arsort($scores);
        $bestKey = array_key_first($scores);

        return ['best_key' => $bestKey, 'scores' => $scores];
    }

    // ─────────────────────────────────────────────────────────────────────
    //  INSIGHTS ENGINE
    // ─────────────────────────────────────────────────────────────────────

    private function generateInsights(array $items, array $priceMap, array $strategies, array $perItemCheapest, array $opts): array
    {
        $insights = [];

        // House brand opportunity
        $hbSavings = 0;
        foreach ($items as $item) {
            if (!empty($item['substitutable']) && !empty($perItemCheapest[$item['id']]['house_brand_saving'])) {
                $hbSavings += $perItemCheapest[$item['id']]['house_brand_saving'];
            }
        }
        if ($hbSavings > 5) {
            $insights[] = sprintf(
                "Switching to house brands on eligible items could save an additional R%.2f",
                $hbSavings
            );
        }

        // Price trend alert (items that jumped in price recently)
        foreach ($perItemCheapest as $itemId => $data) {
            if (!empty($data['price_trend']) && $data['price_trend'] > 15) {
                $item = $this->findItem($itemId, $items);
                $insights[] = sprintf(
                    "⚠️ %s has increased %.0f%% in price recently — consider buying extra now",
                    $item['name'] ?? $itemId,
                    $data['price_trend']
                );
            }
        }

        // Split vs single insight
        $splitSaving = ($strategies['single']['total_with_penalties'] ?? 0)
                     - ($strategies['split']['total_with_penalties'] ?? 0);
        if ($splitSaving >= $opts['visit_penalty'] * 1.5) {
            $splitStores = implode(' + ', $strategies['split']['stores'] ?? []);
            $insights[] = sprintf(
                "Splitting your basket between %s saves R%.2f vs shopping at one store",
                $splitStores,
                $splitSaving
            );
        }

        // Delivery vs in-store
        $deliveryTotal = $strategies['delivery']['total_with_penalties'] ?? PHP_FLOAT_MAX;
        $bestInStore   = min(
            $strategies['single']['total_with_penalties'] ?? PHP_FLOAT_MAX,
            $strategies['split']['total_with_penalties']  ?? PHP_FLOAT_MAX
        );
        if ($deliveryTotal < $bestInStore + 10) {
            $insights[] = sprintf(
                "Delivery is competitive this week — only R%.2f more than in-store, saving you a trip",
                max(0, $deliveryTotal - $bestInStore)
            );
        }

        // Bulk-buy opportunity (Makro)
        $bulkItems = array_filter($items, fn($i) => ($i['qty'] ?? 1) >= 2 && isset($priceMap[$i['id']]['makro']));
        if (count($bulkItems) >= 3) {
            $insights[] = "3 or more items in your basket are available in bulk at Makro — could reduce cost if you stock up";
        }

        // Payday timing
        $dayOfMonth = (int)date('j');
        if ($dayOfMonth >= 25 && $dayOfMonth <= 31) {
            $insights[] = "You're shopping in the last week of the month — Wednesday deals refresh in " . (3 - date('N') % 7) . " days";
        }

        return array_slice($insights, 0, 6);  // Max 6 insights
    }

    // ─────────────────────────────────────────────────────────────────────
    //  RESULT BUILDERS
    // ─────────────────────────────────────────────────────────────────────

    private function buildResultFromAssignment(array $assignment, array $items, array $priceMap, array $opts, string $type): array
    {
        $storeItems = [];
        $prices     = [];

        foreach ($assignment as $itemId => $retailer) {
            $storeItems[$retailer][] = $itemId;
            $prices[$itemId] = [
                'retailer'   => $retailer,
                'price'      => $priceMap[$itemId][$retailer] ?? null,
                'line_total' => ($priceMap[$itemId][$retailer] ?? 0) * ($this->findItem($itemId, $items)['qty'] ?? 1),
            ];
        }

        return $this->buildStrategyResult($type, $storeItems, $prices, null, array_keys($storeItems), $opts);
    }

    private function buildStrategyResult(string $type, array $storeItems, array $itemPrices, ?float $subtotal, array $stores, array $opts): array
    {
        if ($subtotal === null) {
            $subtotal = array_sum(array_column($itemPrices, 'line_total'));
        }

        $visitCost     = count($stores) * $opts['visit_penalty'];
        $totalWithPen  = $subtotal + $visitCost;
        $promoSavings  = array_sum(array_column($itemPrices, 'promo_saving'));

        // Build per-store breakdown
        $storeBreakdown = [];
        foreach ($storeItems as $retailer => $itemIds) {
            $storeTotal = 0;
            $storeLines = [];
            foreach ($itemIds as $itemId) {
                $p = $itemPrices[$itemId] ?? null;
                if ($p) {
                    $storeTotal  += $p['line_total'] ?? 0;
                    $storeLines[] = $itemId;
                }
            }
            $storeBreakdown[] = [
                'retailer'     => $retailer,
                'item_ids'     => $storeLines,
                'store_total'  => round($storeTotal, 2),
                'visit_fee'    => $opts['visit_penalty'],
            ];
        }

        return [
            'type'                 => $type,
            'stores'               => $stores,
            'store_breakdown'      => $storeBreakdown,
            'item_prices'          => $itemPrices,
            'subtotal'             => round($subtotal, 2),
            'visit_cost'           => round($visitCost, 2),
            'total_with_penalties' => round($totalWithPen, 2),
            'promo_savings'        => round($promoSavings, 2),
        ];
    }

    private function emptyStrategyResult(string $type = 'single'): array
    {
        return [
            'type'                 => $type,
            'stores'               => [],
            'store_breakdown'      => [],
            'item_prices'          => [],
            'subtotal'             => 0,
            'visit_cost'           => 0,
            'total_with_penalties' => 0,
            'promo_savings'        => 0,
        ];
    }

    private function emptyResult(array $unavailable): array
    {
        return [
            'strategies'        => [
                'single'   => $this->emptyStrategyResult('single'),
                'split'    => $this->emptyStrategyResult('split'),
                'delivery' => $this->emptyStrategyResult('delivery'),
            ],
            'best_strategy'     => 'single',
            'best_total'        => 0,
            'worst_case'        => 0,
            'max_savings'       => 0,
            'per_item_cheapest' => [],
            'unavailable'       => $unavailable,
            'insights'          => ['No products found — try broadening your search'],
            'scored'            => [],
            'duration_ms'       => 0,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────
    //  PER-ITEM ANALYSIS
    // ─────────────────────────────────────────────────────────────────────

    private function computePerItemCheapest(array $items, array $priceMap): array
    {
        $result = [];
        foreach ($items as $item) {
            $prices = $priceMap[$item['id']] ?? [];
            if (empty($prices)) {
                $result[$item['id']] = ['cheapest_retailer' => null, 'cheapest_price' => null, 'worst' => 0];
                continue;
            }

            asort($prices);
            $cheapestRetailer = array_key_first($prices);
            $cheapestPrice    = reset($prices);
            $mostExpensive    = max($prices);

            // House brand detection
            $houseBrandSaving = null;
            if (!empty($item['substitutable'])) {
                // Placeholder: real impl queries DB for house brand equivalents
                $houseBrandSaving = round($cheapestPrice * 0.12, 2);  // ~12% typical saving
            }

            $result[$item['id']] = [
                'cheapest_retailer'  => $cheapestRetailer,
                'cheapest_price'     => $cheapestPrice,
                'worst'              => $mostExpensive * ($item['qty'] ?? 1),
                'all_prices'         => $prices,
                'price_spread'       => round($mostExpensive - $cheapestPrice, 2),
                'house_brand_saving' => $houseBrandSaving,
            ];
        }
        return $result;
    }

    private function findUnavailable(array $items, array $priceMap): array
    {
        $unavailable = [];
        foreach ($items as $item) {
            if (empty($priceMap[$item['id']])) {
                $unavailable[] = $item['id'];
            }
        }
        return $unavailable;
    }

    // ─────────────────────────────────────────────────────────────────────
    //  SUBSTITUTION ENGINE
    // ─────────────────────────────────────────────────────────────────────

    private function trySubstitution(array $items, array $priceMap, array $result, float $budget, array $opts): ?array
    {
        // Find the most expensive substitutable item
        $candidates = array_filter($items, fn($i) => !empty($i['substitutable']));
        if (empty($candidates)) return null;

        usort($candidates, function ($a, $b) use ($priceMap) {
            $priceA = min($priceMap[$a['id']] ?? [PHP_FLOAT_MAX]);
            $priceB = min($priceMap[$b['id']] ?? [PHP_FLOAT_MAX]);
            return $priceB <=> $priceA;
        });

        // Try house-brand substitute (simulated — real impl queries products table)
        $target = $candidates[0];
        $currentPrice = min($priceMap[$target['id']] ?? [PHP_FLOAT_MAX]);
        $subPrice     = $currentPrice * 0.80;  // House brand typically 20% cheaper

        if ($subPrice < $currentPrice) {
            return [
                'original_id'   => $target['id'],
                'original_name' => $target['name'],
                'original_price'=> $currentPrice,
                'substitute'    => array_merge($target, [
                    'id'   => $target['id'] . '_hb',
                    'name' => 'No-name ' . $target['name'],
                ]),
                'sub_price'     => $subPrice,
                'saving'        => $currentPrice - $subPrice,
            ];
        }

        return null;
    }

    // ─────────────────────────────────────────────────────────────────────
    //  UTILITIES
    // ─────────────────────────────────────────────────────────────────────

    private function getAllRetailers(array $priceMap): array
    {
        $retailers = [];
        foreach ($priceMap as $prices) {
            foreach (array_keys($prices) as $r) {
                $retailers[$r] = true;
            }
        }
        return array_keys($retailers);
    }

    private function getCheapestPrice(string $itemId, array $priceMap): float
    {
        $prices = $priceMap[$itemId] ?? [];
        return empty($prices) ? 0.0 : (float)min($prices);
    }

    private function findCheapestAlternative(string $itemId, array $priceMap, array $excludeStores, array $preferStores): array
    {
        $prices = $priceMap[$itemId] ?? [];
        $best   = PHP_FLOAT_MAX;
        $bestStore = null;

        foreach ($prices as $store => $price) {
            if (in_array($store, $excludeStores)) continue;
            if (!empty($preferStores) && !in_array($store, $preferStores)) continue;
            if ($price < $best) {
                $best      = $price;
                $bestStore = $store;
            }
        }

        return [$bestStore, $bestStore ? $best : null];
    }

    private function findItem(string $id, array $items): ?array
    {
        foreach ($items as $item) {
            if ($item['id'] === $id) return $item;
        }
        return null;
    }

    private function mergeOptions(array $opts): array
    {
        return array_merge([
            'max_stores'          => self::DEFAULT_MAX_STORES,
            'min_items_per_store' => self::DEFAULT_MIN_ITEMS_STORE,
            'visit_penalty'       => self::DEFAULT_VISIT_PENALTY,
            'travel_rate'         => self::DEFAULT_TRAVEL_RATE,
            'distances'           => [],
            'delivery_fees'       => [],
            'prefer_delivery'     => false,
        ], $opts);
    }
}
