<?php
// ============================================================
//  Creamy Bite – "Where can I buy it?" stockist search
//
//  Stockists are APPROVED trade accounts that opted in (show_as_stockist,
//  ticked on their trade profile or by the owner in admin). Only the business name and the
//  area (town + outward code, e.g. "Harrow, HA3") are ever shown — never the
//  full address, phone or contact name — since a trade account is a business
//  that may also be someone's home.
//
//  One postcodes.io bulk request per search finds the visitor's postcode and
//  every shop's postcode together. Nothing is stored.
// ============================================================

require_once __DIR__ . '/postcode.php';

const CB_STOCKIST_RADIUS_MILES = 15;   // "near you" — beyond this we show the nearest few instead
const CB_STOCKIST_MAX_SHOWN    = 10;

/** Straight-line miles between two points (haversine). */
function cbMilesBetween(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $R = 3958.8;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/**
 * Rank shops by distance from an origin. Pure, so it is tested below without the network.
 * $shops: [['name'=>, 'lat'=>, 'lon'=>, 'area'=>], …]
 * Returns ['near' => bool, 'shops' => [... + 'miles']]: shops within the radius,
 * or — when none are — the 3 nearest, with near = false so the page can say so.
 */
function cbStockistRank(float $lat, float $lon, array $shops): array
{
    foreach ($shops as &$s) {
        $s['miles'] = cbMilesBetween($lat, $lon, $s['lat'], $s['lon']);
    }
    unset($s);
    usort($shops, fn($a, $b) => $a['miles'] <=> $b['miles']);
    $near = array_values(array_filter($shops, fn($s) => $s['miles'] <= CB_STOCKIST_RADIUS_MILES));
    return $near
        ? ['near' => true,  'shops' => array_slice($near, 0, CB_STOCKIST_MAX_SHOWN)]
        : ['near' => false, 'shops' => array_slice($shops, 0, 3)];
}

/**
 * Stockists near a postcode.
 * status: ok | invalid (not a UK postcode) | unknown (postcodes.io doesn't know it)
 *         | unavailable (lookup failed) | none (no stockists to show yet)
 */
function cbStockistsNear(PDO $pdo, string $input): array
{
    $pc = cbUkPostcodeNormalise($input);
    if ($pc === null) {
        return ['status' => 'invalid'];
    }

    // Only approved shops that opted in. Before the show_as_stockist migration
    // has run the column is missing: list nobody rather than break the page.
    try {
        $rows = $pdo->query(
            "SELECT business_name, postcode FROM trade_users
              WHERE status = 'approved' AND show_as_stockist = 1 AND business_name <> '' AND postcode <> ''"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $rows = [];
    }
    if (!$rows) {
        return ['status' => 'none', 'postcode' => $pc];
    }

    // shortcut: postcodes.io takes 100 postcodes per bulk call, so this covers 99 shops; batch it past that.
    $byPc = [];
    foreach (array_slice($rows, 0, 99) as $r) {
        $norm = cbUkPostcodeNormalise($r['postcode']);
        if ($norm !== null) {
            // One listing per shop: two accounts with the same name at the same postcode are one shop.
            $byPc[$norm][mb_strtolower(trim($r['business_name']))] = trim($r['business_name']);
        }
    }

    $ctx = stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => "Content-Type: application/json\r\n",
        'content' => json_encode(['postcodes' => array_merge([$pc], array_keys($byPc))]),
        'timeout' => 5,
    ]]);
    $json = @file_get_contents('https://api.postcodes.io/postcodes', false, $ctx);
    $data = $json ? json_decode($json, true) : null;
    if (!is_array($data['result'] ?? null)) {
        error_log('Stockist lookup failed (no usable response from postcodes.io)');
        return ['status' => 'unavailable', 'postcode' => $pc];
    }

    $geo = [];
    foreach ($data['result'] as $item) {
        if (!empty($item['result'])) {
            $geo[cbUkPostcodeNormalise((string)$item['query'])] = $item['result'];
        }
    }
    if (empty($geo[$pc])) {
        return ['status' => 'unknown', 'postcode' => $pc];
    }

    $shops = [];
    foreach ($byPc as $shopPc => $names) {
        if (empty($geo[$shopPc])) {
            continue;   // a shop postcode postcodes.io doesn't know is skipped, not guessed
        }
        $g = $geo[$shopPc];
        $area = trim(($g['admin_district'] ?? '') . ', ' . ($g['outcode'] ?? ''), ', ');
        foreach ($names as $name) {
            $shops[] = ['name' => $name, 'lat' => (float)$g['latitude'], 'lon' => (float)$g['longitude'],
                        'area' => $area, 'outcode' => (string)($g['outcode'] ?? '')];
        }
    }
    if (!$shops) {
        return ['status' => 'none', 'postcode' => $pc];
    }

    return ['status' => 'ok', 'postcode' => $pc]
         + cbStockistRank((float)$geo[$pc]['latitude'], (float)$geo[$pc]['longitude'], $shops);
}

// Self-check: php includes/stockists.php
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $harrow = [51.5729, -0.3356];
    $d = cbMilesBetween($harrow[0], $harrow[1], 51.5074, -0.1278);   // Harrow -> central London
    assert($d > 9 && $d < 11, "Harrow to London should be ~10 miles, got $d");
    $r = cbStockistRank($harrow[0], $harrow[1], [
        ['name' => 'Far',  'lat' => 52.4862, 'lon' => -1.8904, 'area' => 'Birmingham'],
        ['name' => 'Near', 'lat' => 51.5800, 'lon' => -0.3400, 'area' => 'Harrow'],
        ['name' => 'Mid',  'lat' => 51.5074, 'lon' => -0.1278, 'area' => 'London'],
    ]);
    assert($r['near'] === true && array_column($r['shops'], 'name') === ['Near', 'Mid'], 'within radius, nearest first');
    $r = cbStockistRank(55.9533, -3.1883, [['name' => 'Far', 'lat' => 52.4862, 'lon' => -1.8904, 'area' => 'B']]);
    assert($r['near'] === false && count($r['shops']) === 1, 'nothing near: nearest shown, near=false');
    echo "stockists self-check OK\n";
}
