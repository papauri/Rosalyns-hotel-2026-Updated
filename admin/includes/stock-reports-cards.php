<?php

/**
 * Stock Reports quantity cards in plain words (owner FEATURE 2026-11-30: "make sure the net quantity change card for
 * example is easy to make sense of"). DISPLAY ONLY: the figures are the same sums the cards showed before (per unit of
 * measure, kg / L / bottles never added together); only the words change. scripts/tests/stock_reports_cards.php proves
 * the totals equal the old ones for the same dates.
 */

/** "12.5 kg · 3 L": subtotals per unit of measure (kg, L and pcs are never added together). The cards' old wording,
    kept as the reference scripts/tests/stock_reports_cards.php compares the new cards with. */
function stock_reports_by_unit(array $totals, bool $signed = false): string
{
    ksort($totals);
    $parts = [];
    foreach ($totals as $unit => $qty) {
        $parts[] = ($signed && $qty > 0 ? '+' : '') . rtrim(rtrim(number_format((float)$qty, 3), '0'), '.') . ' ' . $unit;
    }
    return $parts ? implode(' · ', $parts) : 'none';
}

/** Short units (kg, L, ml, pcs) stay as typed; a word unit ("bottle", "crate") takes its plural above one. */
function stock_reports_unit_is_word(string $unit): bool
{
    $u = strtolower(trim($unit));
    if ($u === '' || strlen($u) <= 2 || substr($u, -1) === 's' || strpos($u, ' ') !== false || preg_match('/[^a-z]/', $u)) {
        return false;
    }
    return !in_array($u, ['kg', 'mg', 'ltr', 'lbs', 'pcs', 'each', 'dozen', 'oz', 'cl', 'dl', 'ml'], true);
}

/** One amount for a card: "40 bottles", "3.5 kg", or with the item's smaller measure "2 bottles + 7 shots (67 shots)". */
function stock_reports_card_amount(float $qty, string $unit, ?array $measureRow): string
{
    if ($measureRow !== null && function_exists('rh_stock_qty_words') && rh_stock_measure_get($measureRow) !== null) {
        return rh_stock_qty_words(abs($qty), $measureRow, $unit);
    }
    $num = rtrim(rtrim(number_format(abs($qty), 3), '0'), '.');
    if ($num === '') {
        $num = '0';
    }
    // A blank unit (grouped as "units", as the old card did) shows just the number: "1", never "1 units".
    if (trim($unit) === '' || strtolower(trim($unit)) === 'units') {
        return $num;
    }
    $name = stock_reports_unit_is_word($unit) ? rh_stock_measure_plural($unit, abs($qty)) : $unit;
    return $num . ' ' . $name;
}

/**
 * The one smaller measure shared by every item in each unit group, or nothing for that unit. $items: [ingredient row
 * with 'unit' + the four measure columns]. A unit whose items have different measures (or some none) shows plain.
 */
function stock_reports_unit_measures(array $items): array
{
    $seen = [];
    foreach ($items as $it) {
        $unit = trim((string)($it['unit'] ?? '')) !== '' ? (string)$it['unit'] : 'units';
        $m = rh_stock_measure_get($it);
        $key = $m === null ? 'none' : json_encode($m);
        $seen[$unit][$key] = $m === null ? null : [
            'measure_big_name' => $m['big'], 'measure_small_name' => $m['small'],
            'measure_per_big' => $m['n'], 'measure_stock_side' => $m['side'],
        ];
    }
    $out = [];
    foreach ($seen as $unit => $keys) {
        $out[$unit] = (count($keys) === 1 && !isset($keys['none'])) ? reset($keys) : null;
    }
    return $out;
}

/**
 * Every stock movement between the dates, per unit of measure: what came in, what went out and the difference. Same rows
 * and grouping as the old Net quantity change card (GROUP BY i.unit, a blank unit counted as "units"), so 'net' is the
 * same sum. Returns [unit => ['added', 'removed', 'net', 'moves', 'measure' => row|null]], busiest unit first.
 */
function stock_reports_net_by_unit(PDO $pdo, string $dateFrom, string $dateTo): array
{
    $st = $pdo->prepare("
        SELECT i.unit,
               COALESCE(SUM(sa.quantity_change), 0) AS net_change,
               COALESCE(SUM(CASE WHEN sa.quantity_change > 0 THEN sa.quantity_change ELSE 0 END), 0) AS added,
               COALESCE(SUM(CASE WHEN sa.quantity_change < 0 THEN -sa.quantity_change ELSE 0 END), 0) AS removed,
               COUNT(*) AS moves
        FROM stock_adjustments sa
        INNER JOIN stock_ingredients i ON i.id = sa.ingredient_id
        WHERE DATE(sa.created_at) BETWEEN ? AND ?
        GROUP BY i.unit
    ");
    $st->execute([$dateFrom, $dateTo]);
    $units = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $unit = trim((string)($row['unit'] ?? '')) !== '' ? (string)$row['unit'] : 'units';
        $u = $units[$unit] ?? ['added' => 0.0, 'removed' => 0.0, 'net' => 0.0, 'moves' => 0, 'measure' => null];
        $u['added'] += (float)$row['added'];
        $u['removed'] += (float)$row['removed'];
        $u['net'] += (float)$row['net_change'];
        $u['moves'] += (int)$row['moves'];
        $units[$unit] = $u;
    }
    if ($units && function_exists('rh_stock_measure_ready') && rh_stock_measure_ready($pdo)) {
        try {
            $ms = $pdo->prepare("
                SELECT i.unit, i.measure_big_name, i.measure_small_name, i.measure_per_big, i.measure_stock_side
                FROM stock_ingredients i
                WHERE i.id IN (SELECT DISTINCT sa.ingredient_id FROM stock_adjustments sa WHERE DATE(sa.created_at) BETWEEN ? AND ?)
            ");
            $ms->execute([$dateFrom, $dateTo]);
            foreach (stock_reports_unit_measures($ms->fetchAll(PDO::FETCH_ASSOC)) as $unit => $m) {
                if (isset($units[$unit])) {
                    $units[$unit]['measure'] = $m;
                }
            }
        } catch (Throwable $e) {
            error_log('stock reports unit measures: ' . $e->getMessage()); // words fall back to the plain unit
        }
    }
    uksort($units, static function ($a, $b) use ($units) {
        return [$units[$b]['moves'], $a] <=> [$units[$a]['moves'], $b];
    });
    return $units;
}

/** One unit's line: ['lead' => 'Added 40 bottles, removed 52 bottles:', 'net' => '12 bottles fewer']. */
function stock_reports_net_line(string $unit, array $u): array
{
    $m = $u['measure'] ?? null;
    $added = (float)$u['added'];
    $removed = (float)$u['removed'];
    $net = (float)$u['net'];
    $parts = [];
    $parts[] = $added > 0.0000005 ? 'Added ' . stock_reports_card_amount($added, $unit, $m) : 'Nothing added';
    $parts[] = $removed > 0.0000005 ? 'removed ' . stock_reports_card_amount($removed, $unit, $m) : 'nothing removed';
    if (abs($net) < 0.0005) {
        $netText = 'no change overall';
    } else {
        $countable = $m !== null || stock_reports_unit_is_word($unit) || in_array(strtolower($unit), ['pcs', 'units', 'each'], true);
        $netText = stock_reports_card_amount($net, $unit, $m) . ($net > 0 ? ' more' : ($countable ? ' fewer' : ' less'));
    }
    return ['lead' => implode(', ', $parts) . ':', 'net' => $netText];
}

/**
 * The Usage tab's Quantity used card: [unit => ['used', 'items', 'measure']] from the tab's rows (rows carry the
 * measure columns when rh_stock_measure_attach() ran on them). 'used' is the same per-unit sum as before.
 */
function stock_reports_used_by_unit(array $rows): array
{
    $units = [];
    foreach ($rows as $row) {
        $unit = trim((string)($row['unit'] ?? '')) !== '' ? (string)$row['unit'] : 'units';
        $u = $units[$unit] ?? ['used' => 0.0, 'items' => 0, 'measure' => null];
        $u['used'] += (float)($row['total_used'] ?? 0);
        $u['items']++;
        $units[$unit] = $u;
    }
    foreach (stock_reports_unit_measures($rows) as $unit => $m) {
        if (isset($units[$unit])) {
            $units[$unit]['measure'] = $m;
        }
    }
    uksort($units, static function ($a, $b) use ($units) {
        return [$units[$b]['items'], $a] <=> [$units[$a]['items'], $b];
    });
    return $units;
}
