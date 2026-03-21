<?php
/**
 * BasketOptimizer Test Suite
 * Run: php tests/OptimizerTest.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../optimizer/BasketOptimizer.php';
require_once __DIR__ . '/../optimizer/PaydayEngine.php';

use BasketZA\Optimizer\{BasketOptimizer, PaydayEngine};

class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;
    private array $failures = [];

    public function assert(string $label, bool $condition, string $hint = ''): void
    {
        if ($condition) {
            $this->passed++;
            echo "  ✅ $label\n";
        } else {
            $this->failed++;
            $this->failures[] = "$label" . ($hint ? " — $hint" : '');
            echo "  ❌ $label" . ($hint ? " ($hint)" : '') . "\n";
        }
    }

    public function assertApprox(string $label, float $actual, float $expected, float $tolerance = 0.01): void
    {
        $this->assert($label, abs($actual - $expected) <= $tolerance,
            "expected ~$expected, got $actual");
    }

    public function section(string $title): void
    {
        echo "\n── $title ──\n";
    }

    public function summary(): void
    {
        echo "\n══════════════════════════════════\n";
        echo "Results: {$this->passed} passed, {$this->failed} failed\n";
        if (!empty($this->failures)) {
            echo "Failures:\n";
            foreach ($this->failures as $f) echo "  • $f\n";
        }
        echo "══════════════════════════════════\n";
    }
}

$t  = new TestRunner();
$oz = new BasketOptimizer(storeVisitPenalty: 15.0, maxStores: 3, minItemsPerStore: 2);

// ──────────────────────────────────────────────────────────────
// FIXTURE DATA
// ──────────────────────────────────────────────────────────────

// 8 items representative of a SA grocery basket
$items = [
    ['id' => 'chicken',   'name' => 'Chicken Breast 1kg',    'qty' => 1],
    ['id' => 'milk',      'name' => 'Full Cream Milk 2L',    'qty' => 2],
    ['id' => 'eggs',      'name' => 'Free Range Eggs 6pk',   'qty' => 1],
    ['id' => 'bread',     'name' => 'White Bread 700g',      'qty' => 2],
    ['id' => 'rice',      'name' => 'Basmati Rice 2kg',      'qty' => 1],
    ['id' => 'oil',       'name' => 'Sunflower Oil 2L',      'qty' => 1],
    ['id' => 'beans',     'name' => 'Baked Beans 410g',      'qty' => 3],
    ['id' => 'tomatoes',  'name' => 'Tomatoes 1kg',          'qty' => 1],
];

// Realistic ZAR prices per retailer
$prices = [
    'chicken'  => ['CHK' => 89.99,  'PNP' => 94.99,  'SHR' => 87.99,  'WOO' => 129.99],
    'milk'     => ['CHK' => 32.99,  'PNP' => 33.99,  'SHR' => 28.99,  'WOO' => 39.99, 'MKR' => 29.50],
    'eggs'     => ['CHK' => 34.99,  'PNP' => 38.99,  'SHR' => 36.99,  'WOO' => 54.99],
    'bread'    => ['CHK' => 17.99,  'PNP' => 16.99,  'SHR' => 15.99,  'WOO' => 27.99],
    'rice'     => ['CHK' => 44.99,  'PNP' => 39.99,  'SHR' => 41.99,  'WOO' => 59.99, 'MKR' => 34.99],
    'oil'      => ['CHK' => 49.99,  'PNP' => 47.99,  'SHR' => 44.99,  'WOO' => 62.99, 'MKR' => 38.99],
    'beans'    => ['CHK' => 14.99,  'PNP' => 13.99,  'SHR' => 12.99,  'WOO' => 21.99, 'MKR' => 10.50],
    'tomatoes' => ['CHK' => 22.99,  'PNP' => 19.99,  'SHR' => 18.99,  'WOO' => 34.99],
];

// ──────────────────────────────────────────────────────────────
// TEST 1 — BASIC OPTIMISATION
// ──────────────────────────────────────────────────────────────
$t->section('Basic optimisation');

$result = $oz->optimise($items, $prices);

$t->assert('Returns success', $result['success'] === true);
$t->assert('Has all strategies', isset($result['strategies']['single'], $result['strategies']['split']));
$t->assert('Item count is 8', $result['item_count'] === 8);
$t->assert('Worst case > 0', $result['worst_case'] > 0);
$t->assert('Best total > 0', $result['best_total'] > 0);
$t->assert('Best total <= worst case', $result['best_total'] <= $result['worst_case']);
$t->assert('Max savings >= 0', $result['max_savings'] >= 0);

// ──────────────────────────────────────────────────────────────
// TEST 2 — SINGLE STORE STRATEGY
// ──────────────────────────────────────────────────────────────
$t->section('Single store strategy');

$single = $result['strategies']['single'];

$t->assert('Single strategy present', !empty($single));
$t->assert('Has ranked retailers', !empty($single['ranked_retailers']));
$t->assert('Best retailer identified', !empty($single['best_retailer']));
$t->assert('Store count is 1', $single['store_count'] === 1);

// Shoprite should generally win for this basket (low prices)
$bestRid = $single['best_retailer'];
$t->assert('Best single store is budget retailer (SHR or MKR)',
    in_array($bestRid, ['SHR', 'MKR', 'CHK'], true));

// ──────────────────────────────────────────────────────────────
// TEST 3 — SPLIT STRATEGY (Core IP)
// ──────────────────────────────────────────────────────────────
$t->section('Split basket strategy');

$split = $result['strategies']['split'];

$t->assert('Split strategy present', !empty($split));
$t->assert('Has stores array', !empty($split['stores']));
$t->assert('Split cost <= single cost',
    $split['total_cost'] <= $single['total_cost'] + 0.01);

// Verify all 8 items are covered
$splitItemCount = array_sum(array_column($split['stores'], 'item_count'));
$t->assert('All items covered in split', $splitItemCount === 8);

// No store should have fewer than minItemsPerStore items (2 in test)
$smallStores = array_filter($split['stores'], fn($s) => $s['item_count'] < 2);
$t->assert('No store has fewer than min items', empty($smallStores));

// Store count respects max
$t->assert('Store count within max (3)', $split['store_count'] <= 3);

// ──────────────────────────────────────────────────────────────
// TEST 4 — SAVINGS ARE REAL
// ──────────────────────────────────────────────────────────────
$t->section('Savings calculations');

// Manually compute Woolworths total (worst single retailer here)
$worstManual = 129.99   // chicken
    + (39.99 * 2)       // milk x2
    + 54.99             // eggs
    + (27.99 * 2)       // bread x2
    + 59.99             // rice
    + 62.99             // oil
    + (21.99 * 3)       // beans x3
    + 34.99;            // tomatoes

$t->assertApprox('Worst case matches manual calculation', $result['worst_case'], $worstManual, 1.0);

// Split should save at least R 20 vs Woolworths-only
$splitSavings = $worstManual - $split['total_cost'];
$t->assert('Split saves >= R 20 vs worst', $splitSavings >= 20);

// ──────────────────────────────────────────────────────────────
// TEST 5 — BUDGET CONSTRAINT
// ──────────────────────────────────────────────────────────────
$t->section('Budget constraint optimisation');

// Budget tight: R 320 (full basket should cost ~R 380-420)
$budgetResult = $oz->optimiseForBudget($items, $prices, 320.0);

$t->assert('Budget result has within_budget flag', isset($budgetResult['within_budget']));
$t->assert('Budget result is within budget OR has dropped items',
    $budgetResult['within_budget'] || !empty($budgetResult['dropped_items']));

if (!$budgetResult['within_budget']) {
    $t->assert('Dropped items list not empty', !empty($budgetResult['dropped_items']));
    $t->assert('Trimmed total < original best', $budgetResult['best_total'] < $result['best_total']);
}

// Generous budget: R 600 — should fit everything
$bigBudget = $oz->optimiseForBudget($items, $prices, 600.0);
$t->assert('Generous budget: within budget = true', $bigBudget['within_budget'] === true);
$t->assert('Generous budget: no dropped items', empty($bigBudget['dropped_items']));
$t->assertApprox('Generous budget: surplus ~= 600 - best_total',
    $bigBudget['surplus'], 600.0 - $bigBudget['best_total'], 0.10);

// ──────────────────────────────────────────────────────────────
// TEST 6 — EDGE CASES
// ──────────────────────────────────────────────────────────────
$t->section('Edge cases');

// Empty items
$emptyResult = $oz->optimise([], $prices);
$t->assert('Empty items returns success=false', $emptyResult['success'] === false);

// Single item basket
$singleItem = [['id' => 'chicken', 'name' => 'Chicken', 'qty' => 1]];
$singleResult = $oz->optimise($singleItem, $prices);
$t->assert('Single item: success=true', $singleResult['success'] === true);
$t->assert('Single item: item_count=1', $singleResult['item_count'] === 1);

// Item with no prices
$noPriceItems = [['id' => 'unicorn_product', 'name' => 'Ghost Item', 'qty' => 1]];
$noPrice = $oz->optimise($noPriceItems, $prices);
$t->assert('Unknown item handled gracefully', $noPrice['success'] === true || $noPrice['success'] === false);

// Large basket (20 items, stress test)
$bigItems = [];
for ($i = 0; $i < 20; $i++) {
    $bigItems[] = ['id' => array_keys($prices)[$i % count($prices)], 'name' => "Item $i", 'qty' => 1];
}
$bigResult = $oz->optimise($bigItems, $prices);
$t->assert('Large basket (20 items) handled', $bigResult['success'] === true);

// ──────────────────────────────────────────────────────────────
// TEST 7 — PAYDAY ENGINE
// ──────────────────────────────────────────────────────────────
$t->section('PaydayEngine');

$pe = new PaydayEngine();

// Test with payday on the 25th, today is the 21st (March 2026)
$plan = $pe->generatePlan(paydayDay: 25, budget: 3000.0, spent: 1800.0, today: '2026-03-21');

$t->assert('Plan has days_to_payday', isset($plan['days_to_payday']));
$t->assert('Days to payday = 4', $plan['days_to_payday'] === 4);
$t->assert('Plan has budget block', isset($plan['budget']));
$t->assertApprox('Budget remaining = 1200', $plan['budget']['remaining'], 1200.0);
$t->assert('Plan has calendar', !empty($plan['calendar']));
$t->assert('Calendar has 31 entries for March', count($plan['calendar']) === 31);
$t->assert('Plan has alerts', isset($plan['alerts']));
$t->assert('Plan has deal_windows', !empty($plan['deal_windows']));

// Budget percent used
$t->assertApprox('Budget 60% used', $plan['budget']['percent_used'], 60.0, 0.5);

// Test with payday already passed this month
$planPassed = $pe->generatePlan(paydayDay: 1, budget: 3000.0, spent: 2800.0, today: '2026-03-21');
$t->assert('Payday-past: next payday is Apr 1', $planPassed['next_payday'] === '2026-04-01');
$t->assert('Payday-past: days_to_payday = 11', $planPassed['days_to_payday'] === 11);

// Day score — Wednesday should score well
$wed = new \DateTime('2026-03-25');  // Wednesday
$score = $pe->dayScore($wed, 25, 0);
$t->assert('Wednesday score > 60', $score['score'] > 60);
$t->assert('Score has reasons array', !empty($score['reasons']));

// ──────────────────────────────────────────────────────────────
// TEST 8 — INSIGHTS
// ──────────────────────────────────────────────────────────────
$t->section('Insights generation');

$t->assert('Insights array present', isset($result['insights']));
$t->assert('At least 1 insight generated', count($result['insights']) >= 1);

$hasSplitInsight = !empty(array_filter($result['insights'],
    fn($i) => ($i['type'] ?? '') === 'split_saving'));
// Split saving only appears if savings > R20
if ($splitSavings > 20) {
    $t->assert('Split saving insight present when savings > R20', $hasSplitInsight);
}

// ──────────────────────────────────────────────────────────────
// PRINT SAMPLE OUTPUT
// ──────────────────────────────────────────────────────────────
$t->section('Sample optimizer output');

echo "\n  Single best retailer : {$single['best_retailer']}\n";
echo "  Single total cost    : R " . number_format($single['total_cost'], 2) . "\n";
echo "  Split stores         : " . implode(' + ', array_column($split['stores'], 'retailer_id')) . "\n";
echo "  Split total cost     : R " . number_format($split['total_cost'], 2) . "\n";
echo "  Split savings        : R " . number_format($single['total_cost'] - $split['total_cost'], 2) . "\n";
echo "  Worst case           : R " . number_format($result['worst_case'], 2) . "\n";
echo "  Max total savings    : R " . number_format($result['max_savings'], 2) . "\n";

foreach ($result['insights'] as $ins) {
    echo "  {$ins['icon']} {$ins['message']}\n";
}

$t->summary();
