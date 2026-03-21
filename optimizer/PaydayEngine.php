<?php
/**
 * PaydayEngine — Shopping timing intelligence for basketZA
 *
 * Calculates optimal shopping days based on:
 *   - User's payday date
 *   - Retailer weekly deal cycles
 *   - Seasonal pricing trends
 *   - Budget burn rate
 */

declare(strict_types=1);

namespace BasketZA\Optimizer;

class PaydayEngine
{
    // SA retailer deal cycles (day of week: 0=Sun, 1=Mon ... 6=Sat)
    private const DEAL_CYCLES = [
        'checkers'   => ['start_dow' => 3, 'duration' => 7,  'label' => 'Wednesday specials'],
        'pick-n-pay' => ['start_dow' => 3, 'duration' => 7,  'label' => 'Wednesday Smart Shopper'],
        'shoprite'   => ['start_dow' => 3, 'duration' => 7,  'label' => 'Wednesday savings'],
        'woolworths' => ['start_dow' => 3, 'duration' => 7,  'label' => 'WW specials mid-week'],
        'spar'       => ['start_dow' => 3, 'duration' => 7,  'label' => 'Spar Wednesday deals'],
        'makro'      => ['start_dow' => 0, 'duration' => 14, 'label' => 'Makro fortnightly'],
    ];

    // Days after payday that are best for bulk shopping
    private const BEST_POST_PAYDAY_DAYS = [1, 2, 3];

    // Seasonal trends by month (index 1=Jan ... 12=Dec)
    // Values: price pressure index, 1.0 = neutral, >1.0 = prices high
    private const SEASONAL_PRESSURE = [
        1  => 1.08,   // January — back-to-school, high demand
        2  => 1.02,   // February — settling
        3  => 1.00,   // March — normal
        4  => 1.05,   // April — Easter/school holidays
        5  => 0.97,   // May — good time to shop
        6  => 0.95,   // June — winter staples cheap
        7  => 1.01,   // July — school holidays
        8  => 0.96,   // August — quiet month, good prices
        9  => 0.98,   // September — spring
        10 => 1.02,   // October — building towards year end
        11 => 1.09,   // November — Black Friday spike
        12 => 1.15,   // December — peak demand, highest prices
    ];

    /**
     * Generate a full payday shopping plan for the user.
     *
     * @param  int    $paydayDay  Day of month user gets paid (e.g. 25)
     * @param  float  $budget     Monthly grocery budget (ZAR)
     * @param  float  $spent      Amount already spent this month
     * @param  string $today      Date string (Y-m-d), defaults to today
     * @return array
     */
    public function generatePlan(
        int    $paydayDay,
        float  $budget,
        float  $spent     = 0.0,
        string $today     = ''
    ): array {
        $todayDt   = $today ? new \DateTime($today) : new \DateTime();
        $month     = (int)$todayDt->format('n');
        $year      = (int)$todayDt->format('Y');
        $dayOfMonth= (int)$todayDt->format('j');

        // Next payday
        $nextPayday = $this->nextPayday($paydayDay, $todayDt);
        $daysToPayday = (int)$todayDt->diff($nextPayday)->days;

        // Last payday
        $lastPayday = $this->lastPayday($paydayDay, $todayDt);
        $daysSincePayday = (int)$lastPayday->diff($todayDt)->days;

        // Budget status
        $remaining = max(0, $budget - $spent);
        $dailyBudget = $daysToPayday > 0 ? $remaining / $daysToPayday : 0;

        // Best days to shop this month
        $bestDays = $this->bestShoppingDays($paydayDay, $todayDt, $month, $year);

        // Is today a good day?
        $todayScore = $this->dayScore($todayDt, $paydayDay, $daysSincePayday);

        // Calendar for current month
        $calendar = $this->buildCalendar($paydayDay, $todayDt, $bestDays);

        // Seasonal context
        $seasonal = $this->seasonalAdvice($month);

        // Alerts
        $alerts = $this->generateAlerts(
            $daysToPayday, $daysSincePayday, $remaining, $budget, $todayScore, $seasonal
        );

        return [
            'today'             => $todayDt->format('Y-m-d'),
            'payday_day'        => $paydayDay,
            'next_payday'       => $nextPayday->format('Y-m-d'),
            'days_to_payday'    => $daysToPayday,
            'last_payday'       => $lastPayday->format('Y-m-d'),
            'days_since_payday' => $daysSincePayday,
            'budget' => [
                'total'          => round($budget, 2),
                'spent'          => round($spent, 2),
                'remaining'      => round($remaining, 2),
                'daily_allowance'=> round($dailyBudget, 2),
                'percent_used'   => $budget > 0 ? round(($spent / $budget) * 100, 1) : 0,
                'on_track'       => $spent <= ($budget * ($daysSincePayday / 30)),
            ],
            'today_score'       => $todayScore,
            'recommendation'    => $this->shopRecommendation($todayScore, $remaining, $daysToPayday),
            'best_days'         => $bestDays,
            'calendar'          => $calendar,
            'seasonal'          => $seasonal,
            'alerts'            => $alerts,
            'deal_windows'      => $this->activeDealWindows($todayDt),
        ];
    }

    // ──────────────────────────────────────────────────────────
    // SCORING
    // ──────────────────────────────────────────────────────────

    /**
     * Score a specific day for shopping (0-100).
     * Higher = better day to shop.
     */
    public function dayScore(\DateTime $date, int $paydayDay, int $daysSincePayday): array
    {
        $score  = 50;   // baseline
        $reasons= [];

        $dow    = (int)$date->format('w');  // 0=Sun
        $month  = (int)$date->format('n');
        $dom    = (int)$date->format('j');

        // Weekday bonus (avoid weekends = crowds + depleted stock)
        if (in_array($dow, [2, 3, 4], true)) {   // Tue, Wed, Thu
            $score += 15;
            $reasons[] = 'Weekday — less crowded, better stock';
        }

        // Wednesday deal cycle bonus
        if ($dow === 3) {
            $score += 10;
            $reasons[] = 'Wednesday — most retailer deals active';
        }

        // Early post-payday: best stock, full budget
        if ($daysSincePayday <= 3) {
            $score += 20;
            $reasons[] = 'Fresh budget — great time for bulk shopping';
        } elseif ($daysSincePayday <= 7) {
            $score += 10;
            $reasons[] = 'Early in pay cycle — good budget availability';
        }

        // Late in pay cycle — budget pressure
        if ($daysSincePayday >= 25) {
            $score -= 15;
            $reasons[] = 'End of pay cycle — limited budget';
        }

        // Seasonal pressure
        $pressure = self::SEASONAL_PRESSURE[$month] ?? 1.0;
        if ($pressure < 0.98) {
            $score += 8;
            $reasons[] = "Low seasonal price pressure ({$month}/year)";
        } elseif ($pressure > 1.08) {
            $score -= 10;
            $reasons[] = 'High seasonal demand — prices elevated';
        }

        return [
            'score'   => max(0, min(100, $score)),
            'label'   => $this->scoreLabel($score),
            'reasons' => $reasons,
        ];
    }

    private function scoreLabel(int $score): string
    {
        return match(true) {
            $score >= 80 => 'Excellent day to shop',
            $score >= 65 => 'Good day to shop',
            $score >= 50 => 'Average day',
            $score >= 35 => 'Below average',
            default      => 'Poor day — consider waiting',
        };
    }

    // ──────────────────────────────────────────────────────────
    // CALENDAR
    // ──────────────────────────────────────────────────────────

    private function buildCalendar(int $paydayDay, \DateTime $today, array $bestDays): array
    {
        $month    = (int)$today->format('n');
        $year     = (int)$today->format('Y');
        $todayDom = (int)$today->format('j');
        $daysInMonth = (int)(new \DateTime("$year-$month-01"))->format('t');

        $calendar = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dt  = new \DateTime("$year-$month-$d");
            $dow = (int)$dt->format('w');

            $tags = [];
            if ($d === $todayDom)   $tags[] = 'today';
            if ($d === $paydayDay)  $tags[] = 'payday';
            if (in_array($d, $bestDays, true)) $tags[] = 'best';
            if ($dow === 3)         $tags[] = 'deals';   // Wednesday
            if ($d < $todayDom)     $tags[] = 'past';

            $calendar[] = [
                'day'  => $d,
                'dow'  => $dow,
                'tags' => $tags,
            ];
        }

        return $calendar;
    }

    private function bestShoppingDays(int $paydayDay, \DateTime $today, int $month, int $year): array
    {
        $best    = [];
        $todayDom= (int)$today->format('j');
        $daysInMonth = (int)(new \DateTime("$year-$month-01"))->format('t');

        for ($d = $todayDom; $d <= $daysInMonth; $d++) {
            $dt    = new \DateTime("$year-$month-$d");
            $dow   = (int)$dt->format('w');

            // Day after payday
            $isPostPayday = ($d - $paydayDay) >= 0 && ($d - $paydayDay) <= 3;
            // Wednesday
            $isWednesday  = ($dow === 3);

            if ($isPostPayday || ($isWednesday && $d > $todayDom)) {
                $best[] = $d;
            }
        }

        return array_unique(array_values($best));
    }

    // ──────────────────────────────────────────────────────────
    // ALERTS
    // ──────────────────────────────────────────────────────────

    private function generateAlerts(
        int   $daysToPayday,
        int   $daysSincePayday,
        float $remaining,
        float $budget,
        array $todayScore,
        array $seasonal
    ): array {
        $alerts = [];

        // Payday soon
        if ($daysToPayday <= 2) {
            $alerts[] = [
                'type'     => 'payday_soon',
                'priority' => 'high',
                'icon'     => '💸',
                'title'    => "Payday in {$daysToPayday} day(s)!",
                'body'     => 'Stock up just after payday for best availability and fresh budget.',
            ];
        }

        // Good day to shop
        if ($todayScore['score'] >= 70) {
            $alerts[] = [
                'type'     => 'good_day',
                'priority' => 'medium',
                'icon'     => '🛒',
                'title'    => 'Great day to shop',
                'body'     => implode('. ', $todayScore['reasons']),
            ];
        }

        // Budget warning
        $pctUsed = $budget > 0 ? $remaining / $budget : 1;
        if ($pctUsed < 0.2 && $daysToPayday > 5) {
            $alerts[] = [
                'type'     => 'budget_low',
                'priority' => 'high',
                'icon'     => '⚠️',
                'title'    => sprintf('Budget nearly exhausted — R %.2f left', $remaining),
                'body'     => 'Consider essentials only until payday.',
            ];
        }

        // Seasonal advice
        if (!empty($seasonal['tip'])) {
            $alerts[] = [
                'type'     => 'seasonal',
                'priority' => 'low',
                'icon'     => '🌿',
                'title'    => $seasonal['headline'],
                'body'     => $seasonal['tip'],
            ];
        }

        return $alerts;
    }

    private function seasonalAdvice(int $month): array
    {
        $advice = [
            1  => ['headline'=>'January prices elevated','tip'=>'Back-to-school demand pushes prices up. Buy staples in bulk while you can.'],
            4  => ['headline'=>'Easter promotions','tip'=>'Many retailers run Easter specials. Good time for pantry restocking.'],
            6  => ['headline'=>'Winter staple deals','tip'=>'Maize meal, soups and canned goods often cheaper in June. Stock up.'],
            11 => ['headline'=>'Black Friday incoming','tip'=>'Wait for Black Friday deals on non-perishables and household items.'],
            12 => ['headline'=>'December peak prices','tip'=>'Prices are at their annual high. Buy essentials now before the holiday rush.'],
        ];

        return $advice[$month] ?? ['headline'=>'Stable pricing month','tip'=>'Prices are relatively stable. Shop as normal.'];
    }

    private function activeDealWindows(\DateTime $today): array
    {
        $dow     = (int)$today->format('w');
        $windows = [];

        foreach (self::DEAL_CYCLES as $slug => $cycle) {
            $daysIn  = ($dow - $cycle['start_dow'] + 7) % 7;
            $active  = $daysIn < $cycle['duration'];
            $daysLeft= $active ? $cycle['duration'] - $daysIn : null;

            $windows[] = [
                'retailer'  => $slug,
                'label'     => $cycle['label'],
                'active'    => $active,
                'days_left' => $daysLeft,
            ];
        }

        return $windows;
    }

    private function shopRecommendation(array $score, float $remaining, int $daysToPayday): string
    {
        if ($remaining < 50)                return 'Essentials only';
        if ($score['score'] >= 70)          return 'Shop now';
        if ($daysToPayday <= 2)             return 'Wait for payday';
        $nextWed = (3 - (int)(new \DateTime())->format('w') + 7) % 7;
        if ($nextWed <= 2 && $nextWed > 0)  return "Wait {$nextWed} day(s) for Wednesday deals";
        return 'Shop this week';
    }

    // ──────────────────────────────────────────────────────────
    // DATE HELPERS
    // ──────────────────────────────────────────────────────────

    private function nextPayday(int $paydayDay, \DateTime $today): \DateTime
    {
        $dom   = (int)$today->format('j');
        $month = (int)$today->format('n');
        $year  = (int)$today->format('Y');

        if ($dom < $paydayDay) {
            // Still in same month
            $daysInMonth = (int)(new \DateTime("$year-$month-01"))->format('t');
            $actual = min($paydayDay, $daysInMonth);
            return new \DateTime("$year-$month-$actual");
        }

        // Next month
        $nextMonth = $month === 12 ? 1     : $month + 1;
        $nextYear  = $month === 12 ? $year+1 : $year;
        $daysInNext= (int)(new \DateTime("$nextYear-$nextMonth-01"))->format('t');
        $actual    = min($paydayDay, $daysInNext);
        return new \DateTime("$nextYear-$nextMonth-$actual");
    }

    private function lastPayday(int $paydayDay, \DateTime $today): \DateTime
    {
        $dom   = (int)$today->format('j');
        $month = (int)$today->format('n');
        $year  = (int)$today->format('Y');

        if ($dom >= $paydayDay) {
            $daysInMonth = (int)(new \DateTime("$year-$month-01"))->format('t');
            $actual = min($paydayDay, $daysInMonth);
            return new \DateTime("$year-$month-$actual");
        }

        $prevMonth = $month === 1 ? 12    : $month - 1;
        $prevYear  = $month === 1 ? $year-1 : $year;
        $daysInPrev= (int)(new \DateTime("$prevYear-$prevMonth-01"))->format('t');
        $actual    = min($paydayDay, $daysInPrev);
        return new \DateTime("$prevYear-$prevMonth-$actual");
    }
}
