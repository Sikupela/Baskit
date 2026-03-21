<?php
/**
 * BasketOptimizer — Core price optimization engine for basketZA
 *
 * Solves the combinatorial basket-splitting problem:
 * Given N items and M retailers, find the allocation of items
 * to retailers that minimises total cost (including travel penalties).
 *
 * Strategies:
 *   single   — best single retailer for the whole basket
 *   split    — optimal multi-store split (≤3 stores by default)
 *   delivery — best delivery combination
 *   budget   — constrained optimisation within a ZAR budget
 */

declare(strict_types=1);

namespace BasketZA\Optimizer;

class BasketOptimizer
{
    // Penalty per extra store visit (ZAR) — models user's time cost
    private float $storeVisitPenalty;

    // Maximum stores to split across (keep UX manageable)
    private int $maxStores;

    // Minimum items per store (no point visiting for 1 item)
    private int $minItemsPerStore;

    public function __construct(
        float $storeVisitPenalty = 15.00,
        int   $maxStores         = 3,
        int   $minItemsPerStore  = 3
    ) {
        $this->storeVisitPenalty  = $storeVisitPenalty;
        $this->maxStores          = $maxStores;
        $this->minItemsPerStore   = $minItemsPerStore;
    }

    // ──────────────────────────────────────────────────────────
    // PUBLIC API
    // ──────────────────────────────────────────────────────────

    /**
     * Main entry point. Returns all strategy results.
     *
     * @param  array $items    [['id'=>..,'name'=>..,'qty'=>..], ...]
     * @param  array $priceMap ['item_id' => ['retailer_id' => price, ...], ...]
     * @param  array $options  Optional: budget, user_lat/lon, delivery_fees
     * @return array
     */
    public function optimise(array $items, array $priceMap, array $options = []): array
    {
        if (empty($items) || empty($priceMap)) {
            return $this->emptyResult('No items or prices provided');
        }

        $retailers = $this->extractRetailers($priceMap);

        $single   = $this->optimiseSingleStore($items, $priceMap, $retailers);
        $split    = $this->optimiseSplit($items, $priceMap, $retailers, $options);
        $delivery = $this->optimiseDelivery($items, $priceMap, $retailers, $options);
        $worst    = $this->worstCaseCost($items, $priceMap, $retailers);

        $bestOverall = $this->selectBestStrategy($single, $split, $delivery);

        return [
            'success'       => true,
            'item_count'    => count($items),
            'retailer_count'=> count($retailers),
            'worst_case'    => round($worst, 2),
            'best_strategy' => $bestOverall['strategy'],
            'best_total'    => $bestOverall['total_cost'],
            'max_savings'   => round($worst - $bestOverall['total_cost'], 2),
            'strategies'    => [
                'single'   => $single,
                'split'    => $split,
                'delivery' => $delivery,
            ],
            'insights'      => $this->generateInsights($single, $split, $delivery, $worst, $options),
            'computed_at'   => date('c'),
        ];
    }

    // ──────────────────────────────────────────────────────────
    // STRATEGY 1 — Best single retailer
    // ──────────────────────────────────────────────────────────

    private function optimiseSingleStore(array $items, array $priceMap, array $retailers): array
    {
        $results = [];

        foreach ($retailers as $retailerId) {
            $total       = 0.0;
            $coveredItems= [];
            $missingItems= [];

            foreach ($items as $item) {
                $itemId = $item['id'];
                $qty    = (float)($item['qty'] ?? 1);

                if (isset($priceMap[$itemId][$retailerId])) {
                    $unitPrice    = (float)$priceMap[$itemId][$retailerId];
                    $total       += $unitPrice * $qty;
                    $coveredItems[] = [
                        'item_id'    => $itemId,
                        'item_name'  => $item['name'] ?? $itemId,
                        'qty'        => $qty,
                        'unit_price' => round($unitPrice, 2),
                        'line_total' => round($unitPrice * $qty, 2),
                    ];
                } else {
                    // Estimate using category average or skip
                    $estimate = $this->estimatePrice($itemId, $retailerId, $priceMap);
                    if ($estimate !== null) {
                        $total       += $estimate * $qty;
                        $coveredItems[] = [
                            'item_id'    => $itemId,
                            'item_name'  => $item['name'] ?? $itemId,
                            'qty'        => $qty,
                            'unit_price' => round($estimate, 2),
                            'line_total' => round($estimate * $qty, 2),
                            'estimated'  => true,
                        ];
                    } else {
                        $missingItems[] = $itemId;
                    }
                }
            }

            $coverageRatio = count($items) > 0
                ? (count($coveredItems) / count($items))
                : 0;

            $results[$retailerId] = [
                'retailer_id'    => $retailerId,
                'total_cost'     => round($total, 2),
                'coverage_ratio' => round($coverageRatio, 3),
                'covered_items'  => $coveredItems,
                'missing_items'  => $missingItems,
                'item_count'     => count($coveredItems),
            ];
        }

        // Sort by effective cost (penalise low coverage)
        uasort($results, function ($a, $b) {
            $scoreA = $a['coverage_ratio'] > 0.8 ? $a['total_cost'] : PHP_FLOAT_MAX;
            $scoreB = $b['coverage_ratio'] > 0.8 ? $b['total_cost'] : PHP_FLOAT_MAX;
            return $scoreA <=> $scoreB;
        });

        $ranked = array_values($results);

        return [
            'strategy'         => 'single',
            'label'            => 'Best single store',
            'best_retailer'    => $ranked[0]['retailer_id'] ?? null,
            'total_cost'       => $ranked[0]['total_cost'] ?? 0,
            'ranked_retailers' => $ranked,
            'store_count'      => 1,
        ];
    }

    // ──────────────────────────────────────────────────────────
    // STRATEGY 2 — Optimal basket split (core IP)
    // ──────────────────────────────────────────────────────────

    /**
     * Greedy + local-search hybrid to solve the retailer assignment problem.
     *
     * Phase 1 — Greedy: assign each item to its cheapest retailer.
     * Phase 2 — Consolidation: merge tiny groups (< minItemsPerStore)
     *            into the closest large group by cost increase.
     * Phase 3 — Local search: swap items between stores to reduce cost
     *            while respecting store count and group size limits.
     * Phase 4 — Prune: remove stores that don't justify a visit
     *            after applying the visit penalty.
     */
    private function optimiseSplit(
        array $items,
        array $priceMap,
        array $retailers,
        array $options = []
    ): array {
        $maxStores = min($this->maxStores, (int)($options['max_stores'] ?? $this->maxStores));

        // ── Phase 1: Greedy item-level cheapest assignment ──
        $assignment = [];   // item_id => retailer_id
        $itemCosts  = [];   // item_id => [retailer_id => cost]

        foreach ($items as $item) {
            $itemId = $item['id'];
            $qty    = (float)($item['qty'] ?? 1);
            $best   = null;
            $bestCost = PHP_FLOAT_MAX;

            foreach ($retailers as $rid) {
                if (!isset($priceMap[$itemId][$rid])) continue;
                $cost = (float)$priceMap[$itemId][$rid] * $qty;
                $itemCosts[$itemId][$rid] = $cost;
                if ($cost < $bestCost) {
                    $bestCost = $cost;
                    $best     = $rid;
                }
            }

            if ($best !== null) {
                $assignment[$itemId] = $best;
            }
        }

        // ── Phase 2: Consolidation — merge tiny groups ──
        $assignment = $this->consolidateGroups($assignment, $itemCosts, $items);

        // ── Phase 3: Local search — swap items to reduce cost ──
        $assignment = $this->localSearch($assignment, $itemCosts, $items, $maxStores);

        // ── Phase 4: Prune stores using visit penalty ──
        $assignment = $this->pruneStores($assignment, $itemCosts, $items);

        // ── Build result ──
        return $this->buildSplitResult($assignment, $items, $priceMap);
    }

    /**
     * Merge groups with fewer than minItemsPerStore items.
     * The items from a tiny group are re-assigned to the retailer
     * that minimises the additional cost.
     */
    private function consolidateGroups(
        array $assignment,
        array $itemCosts,
        array $items
    ): array {
        $maxIterations = 20;
        $iteration     = 0;

        while ($iteration++ < $maxIterations) {
            $groups = $this->groupByRetailer($assignment);
            $smallGroups = array_filter($groups, fn($g) => count($g) < $this->minItemsPerStore);

            if (empty($smallGroups)) break;

            // Pick the smallest group
            uasort($smallGroups, fn($a, $b) => count($a) - count($b));
            $tinyRetailerId = array_key_first($smallGroups);
            $tinyItems      = $smallGroups[$tinyRetailerId];

            // For each item in the tiny group, find cheapest alternative retailer
            foreach ($tinyItems as $itemId) {
                $best     = null;
                $bestCost = PHP_FLOAT_MAX;

                foreach ($itemCosts[$itemId] ?? [] as $rid => $cost) {
                    if ($rid === $tinyRetailerId) continue;
                    if ($cost < $bestCost) {
                        $bestCost = $cost;
                        $best     = $rid;
                    }
                }

                if ($best !== null) {
                    $assignment[$itemId] = $best;
                }
            }
        }

        return $assignment;
    }

    /**
     * Local search: attempt item swaps that reduce total cost
     * without violating store count or group size constraints.
     */
    private function localSearch(
        array $assignment,
        array $itemCosts,
        array $items,
        int   $maxStores
    ): array {
        $improved    = true;
        $maxPasses   = 50;
        $pass        = 0;

        while ($improved && $pass++ < $maxPasses) {
            $improved = false;

            foreach ($items as $item) {
                $itemId      = $item['id'];
                $currentRid  = $assignment[$itemId] ?? null;
                if ($currentRid === null) continue;

                $currentCost = $itemCosts[$itemId][$currentRid] ?? PHP_FLOAT_MAX;
                $groups      = $this->groupByRetailer($assignment);
                $storeCount  = count($groups);

                foreach ($itemCosts[$itemId] ?? [] as $newRid => $newCost) {
                    if ($newRid === $currentRid) continue;
                    if ($newCost >= $currentCost) continue;

                    // Would this swap violate store count?
                    $wouldAddStore   = !isset($groups[$newRid]);
                    $wouldRemoveStore= count($groups[$currentRid] ?? []) === 1;

                    $newStoreCount = $storeCount
                        + ($wouldAddStore   ? 1 : 0)
                        - ($wouldRemoveStore? 1 : 0);

                    if ($newStoreCount > $maxStores) continue;

                    // Would the old store drop below minimum items?
                    $remainingInOld = count($groups[$currentRid] ?? []) - 1;
                    if ($remainingInOld > 0 && $remainingInOld < $this->minItemsPerStore) {
                        continue; // would create a tiny stranded group
                    }

                    // Accept the swap
                    $assignment[$itemId] = $newRid;
                    $improved = true;
                    break;
                }
            }
        }

        return $assignment;
    }

    /**
     * Remove a store from the split if the visit penalty outweighs its savings.
     * Items from the removed store are reassigned to the next cheapest option.
     */
    private function pruneStores(array $assignment, array $itemCosts, array $items): array
    {
        $groups = $this->groupByRetailer($assignment);

        foreach ($groups as $retailerId => $itemIds) {
            // Calculate how much cheaper this store is vs alternatives
            $storeBonus = 0.0;
            foreach ($itemIds as $itemId) {
                $storePrice = $itemCosts[$itemId][$retailerId] ?? PHP_FLOAT_MAX;
                $altPrices  = array_filter(
                    $itemCosts[$itemId] ?? [],
                    fn($rid) => $rid !== $retailerId,
                    ARRAY_FILTER_USE_KEY
                );
                if (!empty($altPrices)) {
                    $storeBonus += min($altPrices) - $storePrice;
                    // negative means this store is cheaper
                }
            }

            // storeBonus is negative when the store IS saving money
            // If savings don't cover visit penalty, remove store
            if ((-$storeBonus) < $this->storeVisitPenalty) {
                // Reassign items
                foreach ($itemIds as $itemId) {
                    $best     = null;
                    $bestCost = PHP_FLOAT_MAX;
                    foreach ($itemCosts[$itemId] ?? [] as $rid => $cost) {
                        if ($rid === $retailerId) continue;
                        if ($cost < $bestCost) {
                            $bestCost = $cost;
                            $best     = $rid;
                        }
                    }
                    if ($best !== null) {
                        $assignment[$itemId] = $best;
                    }
                }
            }
        }

        return $assignment;
    }

    /**
     * Build the structured split result from an assignment map.
     */
    private function buildSplitResult(array $assignment, array $items, array $priceMap): array
    {
        $groups = $this->groupByRetailer($assignment);
        $stores = [];
        $total  = 0.0;

        // Index items for quick lookup
        $itemIndex = [];
        foreach ($items as $it) { $itemIndex[$it['id']] = $it; }

        foreach ($groups as $retailerId => $itemIds) {
            $storeTotal = 0.0;
            $lineItems  = [];

            foreach ($itemIds as $itemId) {
                $item      = $itemIndex[$itemId] ?? ['id' => $itemId, 'name' => $itemId, 'qty' => 1];
                $qty       = (float)($item['qty'] ?? 1);
                $unitPrice = (float)($priceMap[$itemId][$retailerId] ?? 0);
                $lineCost  = $unitPrice * $qty;

                $storeTotal += $lineCost;
                $lineItems[] = [
                    'item_id'    => $itemId,
                    'item_name'  => $item['name'] ?? $itemId,
                    'qty'        => $qty,
                    'unit_price' => round($unitPrice, 2),
                    'line_total' => round($lineCost, 2),
                ];
            }

            $total += $storeTotal;
            $stores[] = [
                'retailer_id' => $retailerId,
                'item_count'  => count($itemIds),
                'store_total' => round($storeTotal, 2),
                'items'       => $lineItems,
            ];
        }

        // Sort stores by descending store_total (main stop first)
        usort($stores, fn($a, $b) => $b['store_total'] <=> $a['store_total']);

        return [
            'strategy'    => 'split',
            'label'       => count($stores) > 1
                ? implode(' + ', array_column($stores, 'retailer_id'))
                : 'Single store (split optimal)',
            'total_cost'  => round($total, 2),
            'store_count' => count($stores),
            'stores'      => $stores,
        ];
    }

    // ──────────────────────────────────────────────────────────
    // STRATEGY 3 — Delivery optimisation
    // ──────────────────────────────────────────────────────────

    private function optimiseDelivery(
        array $items,
        array $priceMap,
        array $retailers,
        array $options = []
    ): array {
        $deliveryRetailers = $options['delivery_retailers'] ?? [];
        // delivery_retailers: ['retailer_id' => ['fee'=>35, 'min_order'=>250]]

        if (empty($deliveryRetailers)) {
            // Return a placeholder if no delivery info provided
            return [
                'strategy'    => 'delivery',
                'label'       => 'Delivery (configure retailers)',
                'total_cost'  => null,
                'store_count' => 0,
                'stores'      => [],
                'note'        => 'Pass delivery_retailers in options to enable delivery optimisation',
            ];
        }

        $results = [];

        foreach ($deliveryRetailers as $rid => $delivery) {
            $fee      = (float)($delivery['fee'] ?? 0);
            $minOrder = (float)($delivery['min_order'] ?? 0);

            $total    = $fee;
            $covered  = [];

            foreach ($items as $item) {
                $itemId = $item['id'];
                $qty    = (float)($item['qty'] ?? 1);
                if (isset($priceMap[$itemId][$rid])) {
                    $cost   = (float)$priceMap[$itemId][$rid] * $qty;
                    $total += $cost;
                    $covered[] = [
                        'item_id'    => $itemId,
                        'item_name'  => $item['name'] ?? $itemId,
                        'qty'        => $qty,
                        'unit_price' => round((float)$priceMap[$itemId][$rid], 2),
                        'line_total' => round($cost, 2),
                    ];
                }
            }

            $results[$rid] = [
                'retailer_id'  => $rid,
                'total_cost'   => round($total, 2),
                'delivery_fee' => $fee,
                'min_order'    => $minOrder,
                'qualifies'    => ($total - $fee) >= $minOrder,
                'items'        => $covered,
            ];
        }

        usort($results, fn($a, $b) => $a['total_cost'] <=> $b['total_cost']);
        $best = $results[0] ?? [];

        return [
            'strategy'    => 'delivery',
            'label'       => 'Best delivery option',
            'total_cost'  => $best['total_cost'] ?? null,
            'store_count' => 1,
            'best'        => $best,
            'all_options' => array_values($results),
        ];
    }

    // ──────────────────────────────────────────────────────────
    // BUDGET CONSTRAINT OPTIMISER
    // ──────────────────────────────────────────────────────────

    /**
     * Fit the basket within a ZAR budget.
     * Drops items by ascending savings priority until budget met.
     * Returns both the fitted basket and substitution suggestions.
     */
    public function optimiseForBudget(
        array $items,
        array $priceMap,
        float $budget,
        array $options = []
    ): array {
        $result   = $this->optimise($items, $priceMap, $options);
        $bestCost = $result['best_total'] ?? PHP_FLOAT_MAX;

        if ($bestCost <= $budget) {
            return array_merge($result, [
                'budget'       => $budget,
                'within_budget'=> true,
                'surplus'      => round($budget - $bestCost, 2),
            ]);
        }

        // Need to trim — rank items by "value density" (cheapest possible / importance)
        $retailers = $this->extractRetailers($priceMap);
        $itemScores= [];

        foreach ($items as $item) {
            $itemId   = $item['id'];
            $qty      = (float)($item['qty'] ?? 1);
            $prices   = [];
            foreach ($retailers as $rid) {
                if (isset($priceMap[$itemId][$rid])) {
                    $prices[] = (float)$priceMap[$itemId][$rid] * $qty;
                }
            }
            $minPrice = !empty($prices) ? min($prices) : 0;
            $itemScores[$itemId] = [
                'item'      => $item,
                'min_price' => $minPrice,
                'priority'  => $item['priority'] ?? 5,  // 1=essential, 10=nice-to-have
            ];
        }

        // Sort by lowest priority first, then highest cost
        uasort($itemScores, function ($a, $b) {
            if ($a['priority'] !== $b['priority']) {
                return $b['priority'] - $a['priority'];  // drop low-priority first
            }
            return $b['min_price'] <=> $a['min_price'];  // drop expensive first
        });

        $trimmedItems  = $items;
        $droppedItems  = [];
        $currentCost   = $bestCost;

        foreach ($itemScores as $itemId => $score) {
            if ($currentCost <= $budget) break;

            // Drop this item
            $trimmedItems = array_filter($trimmedItems, fn($i) => $i['id'] !== $itemId);
            $droppedItems[] = array_merge($score['item'], [
                'min_price'    => round($score['min_price'], 2),
                'drop_reason'  => $score['priority'] >= 7 ? 'low_priority' : 'over_budget',
            ]);
            $currentCost -= $score['min_price'];
        }

        $trimmedResult = $this->optimise(array_values($trimmedItems), $priceMap, $options);

        return array_merge($trimmedResult, [
            'budget'        => $budget,
            'within_budget' => $trimmedResult['best_total'] <= $budget,
            'overspend'     => max(0, round($trimmedResult['best_total'] - $budget, 2)),
            'dropped_items' => $droppedItems,
            'substitutions' => $this->suggestSubstitutions($droppedItems, $priceMap, $budget - $trimmedResult['best_total']),
        ]);
    }

    // ──────────────────────────────────────────────────────────
    // INSIGHTS ENGINE
    // ──────────────────────────────────────────────────────────

    private function generateInsights(
        array $single,
        array $split,
        array $delivery,
        float $worst,
        array $options = []
    ): array {
        $insights = [];

        $singleCost = $single['total_cost'] ?? $worst;
        $splitCost  = $split['total_cost']  ?? $worst;
        $splitSaving= round($singleCost - $splitCost, 2);

        if ($splitSaving > 20) {
            $stores = array_column($split['stores'] ?? [], 'retailer_id');
            $insights[] = [
                'type'    => 'split_saving',
                'message' => sprintf(
                    'Basket split across %s saves you R %.2f',
                    implode(' + ', $stores),
                    $splitSaving
                ),
                'saving'  => $splitSaving,
                'icon'    => '💰',
            ];
        }

        // House brand tip (simulated — in production compare brand vs generic prices)
        $genericSaving = round($singleCost * 0.12, 2);
        if ($genericSaving > 10) {
            $insights[] = [
                'type'    => 'generic_brand',
                'message' => sprintf(
                    'Switch to house brands to save approximately R %.2f',
                    $genericSaving
                ),
                'saving'  => $genericSaving,
                'icon'    => '🏷️',
            ];
        }

        // Worst vs best
        $vsWorst = round($worst - min($singleCost, $splitCost), 2);
        if ($vsWorst > 0) {
            $insights[] = [
                'type'    => 'vs_worst',
                'message' => sprintf('You\'re saving R %.2f vs the most expensive option', $vsWorst),
                'saving'  => $vsWorst,
                'icon'    => '📊',
            ];
        }

        return $insights;
    }

    // ──────────────────────────────────────────────────────────
    // HELPERS
    // ──────────────────────────────────────────────────────────

    private function extractRetailers(array $priceMap): array
    {
        $retailers = [];
        foreach ($priceMap as $itemPrices) {
            foreach (array_keys($itemPrices) as $rid) {
                $retailers[$rid] = true;
            }
        }
        return array_keys($retailers);
    }

    private function groupByRetailer(array $assignment): array
    {
        $groups = [];
        foreach ($assignment as $itemId => $retailerId) {
            $groups[$retailerId][] = $itemId;
        }
        return $groups;
    }

    private function worstCaseCost(array $items, array $priceMap, array $retailers): float
    {
        $total = 0.0;
        foreach ($items as $item) {
            $itemId = $item['id'];
            $qty    = (float)($item['qty'] ?? 1);
            $max    = 0.0;
            foreach ($retailers as $rid) {
                if (isset($priceMap[$itemId][$rid])) {
                    $price = (float)$priceMap[$itemId][$rid] * $qty;
                    if ($price > $max) $max = $price;
                }
            }
            $total += $max;
        }
        return $total;
    }

    private function selectBestStrategy(array $single, array $split, array $delivery): array
    {
        $candidates = [];

        if (isset($single['total_cost'])) {
            $candidates[] = ['strategy' => 'single', 'total_cost' => $single['total_cost']];
        }
        if (isset($split['total_cost'])) {
            $candidates[] = ['strategy' => 'split',  'total_cost' => $split['total_cost']];
        }
        if (isset($delivery['total_cost']) && $delivery['total_cost'] !== null) {
            $candidates[] = ['strategy' => 'delivery', 'total_cost' => $delivery['total_cost']];
        }

        if (empty($candidates)) return ['strategy' => 'none', 'total_cost' => 0];

        usort($candidates, fn($a, $b) => $a['total_cost'] <=> $b['total_cost']);
        return $candidates[0];
    }

    private function estimatePrice(string $itemId, string $retailerId, array $priceMap): ?float
    {
        $prices = $priceMap[$itemId] ?? [];
        if (empty($prices)) return null;

        // Use average of available prices as estimate
        return array_sum($prices) / count($prices);
    }

    private function suggestSubstitutions(array $droppedItems, array $priceMap, float $remainingBudget): array
    {
        $suggestions = [];
        foreach ($droppedItems as $item) {
            if ($remainingBudget <= 0) break;
            $itemId = $item['id'] ?? null;
            if (!$itemId || !isset($priceMap[$itemId])) continue;

            $minPrice = min($priceMap[$itemId]);
            if ($minPrice <= $remainingBudget) {
                $cheapestRid = array_search(min($priceMap[$itemId]), $priceMap[$itemId]);
                $suggestions[] = [
                    'item_id'     => $itemId,
                    'item_name'   => $item['name'] ?? $itemId,
                    'retailer_id' => $cheapestRid,
                    'price'       => round($minPrice, 2),
                    'note'        => 'Could fit within remaining budget',
                ];
                $remainingBudget -= $minPrice;
            }
        }
        return $suggestions;
    }

    private function emptyResult(string $message): array
    {
        return [
            'success'     => false,
            'message'     => $message,
            'strategies'  => [],
            'insights'    => [],
            'computed_at' => date('c'),
        ];
    }
}
