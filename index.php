<?php
date_default_timezone_set('Europe/Prague');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$STOCK_FILE  = __DIR__ . '/gift-stock.json';
$CLAIMS_FILE = __DIR__ . '/gift-claims.json';
$IP_SALT     = 'sm_xmas_2026_kladno_salt';

/* Kompletní definice kódů, vah (%) a počtů pro prosinec 2026 (null = neomezeně) */
$REWARDS = [
    ['code' => 'XMAS10K4P',  'weight' => 14.0, 'limit' => null, 'tier' => 'common'],
    ['code' => 'PLECH7M2',   'weight' => 12.0, 'limit' => 120,  'tier' => 'common'],
    ['code' => 'HRAN9R5',    'weight' => 10.0, 'limit' => 100,  'tier' => 'common'],
    ['code' => 'TIRA3B8',    'weight' => 9.0,  'limit' => 90,   'tier' => 'common'],
    ['code' => 'MONIN5V1',   'weight' => 7.5,  'limit' => 75,   'tier' => 'popular'],
    ['code' => 'DONUT8T4',   'weight' => 7.0,  'limit' => 70,   'tier' => 'popular'],
    ['code' => 'NACHO2H9',   'weight' => 6.5,  'limit' => 65,   'tier' => 'popular'],
    ['code' => 'JALA6C3',    'weight' => 6.0,  'limit' => 60,   'tier' => 'popular'],
    ['code' => 'BATAT4N7',   'weight' => 5.5,  'limit' => 55,   'tier' => 'popular'],
    ['code' => 'KROUZ9L2',   'weight' => 5.0,  'limit' => 50,   'tier' => 'popular'],
    ['code' => 'XMAS15P9D',  'weight' => 4.0,  'limit' => 40,   'tier' => 'rare'],
    ['code' => 'CEDAR7F3',   'weight' => 3.5,  'limit' => 35,   'tier' => 'rare'],
    ['code' => 'XMAS20H6T',  'weight' => 2.5,  'limit' => 25,   'tier' => 'rare'],
    ['code' => 'XMAS25R4Q',  'weight' => 1.5,  'limit' => 15,   'tier' => 'rare'],
    ['code' => 'DOVOZ8W6',   'weight' => 1.0,  'limit' => 10,   'tier' => 'rare'],
    ['code' => 'MAC3K9',     'weight' => 1.0,  'limit' => 10,   'tier' => 'top'],
    ['code' => 'KRIDLA6V4',  'weight' => 1.0,  'limit' => 10,   'tier' => 'top'],
    ['code' => 'POPC8N2',    'weight' => 1.0,  'limit' => 10,   'tier' => 'top'],
    ['code' => 'HOTK4R7',    'weight' => 0.5,  'limit' => 5,    'tier' => 'top'],
    ['code' => 'STRIPSY5B3', 'weight' => 0.5,  'limit' => 5,    'tier' => 'top'],
    ['code' => 'KAPSA9T1',   'weight' => 0.5,  'limit' => 5,    'tier' => 'top'],
    ['code' => 'XMAS30Z2W',  'weight' => 0.5,  'limit' => 5,    'tier' => 'top'],
];

function getClientIpHash($salt, $date) {
    $ip = '';
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $ip = trim($_SERVER['HTTP_CF_CONNECTING_IP']);
    } elseif (!empty($_SERVER['HTTP_X_REAL_IP'])) {
        $ip = trim($_SERVER['HTTP_X_REAL_IP']);
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $ip = trim($parts[0]);
    } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
        $ip = trim($_SERVER['REMOTE_ADDR']);
    } else {
        $ip = 'unknown';
    }
    return hash('sha256', $salt . '|' . $date . '|' . $ip);
}

function defaultStock($rewards) {
    $stock = [];
    foreach ($rewards as $r) {
        $stock[$r['code']] = $r['limit'];
    }
    return $stock;
}

function readJsonLocked($fp, $fallback) {
    rewind($fp);
    $raw = stream_get_contents($fp);
    if (!$raw) return $fallback;
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $fallback;
}

function writeJsonLocked($fp, $data) {
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    fflush($fp);
}

function buildDecoys($wonReward, $availablePool) {
    $others = array_values(array_filter($availablePool, function ($r) use ($wonReward) {
        return $r['code'] !== $wonReward['code'];
    }));
    $tops = array_values(array_filter($others, function ($r) {
        return $r['tier'] === 'top';
    }));
    $rares = array_values(array_filter($others, function ($r) {
        return $r['tier'] === 'rare';
    }));
    shuffle($tops);
    shuffle($rares);
    $picked = array_merge(array_slice($tops, 0, 3), array_slice($rares, 0, 2));
    $used   = array_column($picked, 'code');
    $rest   = array_values(array_filter($others, function ($r) use ($used) {
        return !in_array($r['code'], $used, true);
    }));
    shuffle($rest);
    $picked = array_merge($picked, array_slice($rest, 0, 3));

    $fallback = count($others) > 0 ? $others : [$wonReward];
    $i = 0;
    while (count($picked) < 8) {
        $picked[] = $fallback[$i % count($fallback)];
        $i++;
    }
    $picked = array_slice($picked, 0, 8);
    shuffle($picked);
    return array_column($picked, 'code');
}

function pickWeighted($pool) {
    $total = 0.0;
    foreach ($pool as $r) {
        $total += $r['weight'];
    }
    $rnd = (mt_rand(0, 1000000) / 1000000) * $total;
    foreach ($pool as $r) {
        $rnd -= $r['weight'];
        if ($rnd <= 0) {
            return $r;
        }
    }
    return $pool[0];
}

$today  = date('Y-m-d');
$ipHash = getClientIpHash($IP_SALT, $today);

$stockFp  = @fopen($STOCK_FILE, 'c+');
$claimsFp = @fopen($CLAIMS_FILE, 'c+');
if (!$stockFp || !$claimsFp) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Storage unavailable']);
    exit;
}

flock($stockFp, LOCK_EX);
flock($claimsFp, LOCK_EX);

$stock = readJsonLocked($stockFp, []);
if (empty($stock)) {
    $stock = defaultStock($REWARDS);
    writeJsonLocked($stockFp, $stock);
} else {
    $changed = false;
    foreach ($REWARDS as $r) {
        if (!array_key_exists($r['code'], $stock)) {
            $stock[$r['code']] = $r['limit'];
            $changed = true;
        }
    }
    if ($changed) {
        writeJsonLocked($stockFp, $stock);
    }
}

$claims = readJsonLocked($claimsFp, ['date' => $today, 'entries' => []]);
if (!isset($claims['date']) || $claims['date'] !== $today) {
    $claims = ['date' => $today, 'entries' => []];
    writeJsonLocked($claimsFp, $claims);
}

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

if ($method === 'GET') {
    $existing = isset($claims['entries'][$ipHash]) ? $claims['entries'][$ipHash] : null;
    flock($claimsFp, LOCK_UN);
    flock($stockFp, LOCK_UN);
    fclose($claimsFp);
    fclose($stockFp);
    echo json_encode(['ok' => true, 'state' => $existing], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST') {
    if (isset($claims['entries'][$ipHash])) {
        $existing = $claims['entries'][$ipHash];
        flock($claimsFp, LOCK_UN);
        flock($stockFp, LOCK_UN);
        fclose($claimsFp);
        fclose($stockFp);
        echo json_encode(['ok' => true, 'state' => $existing], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $body = json_decode((string)file_get_contents('php://input'), true);
    $clickedIndex = (is_array($body) && isset($body['clickedIndex']) && is_numeric($body['clickedIndex']))
        ? max(0, min(8, (int)$body['clickedIndex']))
        : 0;

    $available = array_values(array_filter($REWARDS, function ($r) use ($stock) {
        $rem = array_key_exists($r['code'], $stock) ? $stock[$r['code']] : $r['limit'];
        return $rem === null || (int)$rem > 0;
    }));
    if (empty($available)) {
        $available = [$REWARDS[0]];
    }

    $won = pickWeighted($available);
    $wonCode = $won['code'];
    if (array_key_exists($wonCode, $stock) && $stock[$wonCode] !== null) {
        $stock[$wonCode] = max(0, (int)$stock[$wonCode] - 1);
        writeJsonLocked($stockFp, $stock);
    }

    $availableAfter = array_values(array_filter($REWARDS, function ($r) use ($stock) {
        $rem = array_key_exists($r['code'], $stock) ? $stock[$r['code']] : $r['limit'];
        return $rem === null || (int)$rem > 0;
    }));
    if (empty($availableAfter)) {
        $availableAfter = [$REWARDS[0]];
    }

    $state = [
        'date'         => $today,
        'clickedIndex' => $clickedIndex,
        'wonCode'      => $wonCode,
        'decoys'       => buildDecoys($won, $availableAfter),
    ];

    $claims['entries'][$ipHash] = $state;
    writeJsonLocked($claimsFp, $claims);

    flock($claimsFp, LOCK_UN);
    flock($stockFp, LOCK_UN);
    fclose($claimsFp);
    fclose($stockFp);

    echo json_encode(['ok' => true, 'state' => $state], JSON_UNESCAPED_UNICODE);
    exit;
}

flock($claimsFp, LOCK_UN);
flock($stockFp, LOCK_UN);
fclose($claimsFp);
fclose($stockFp);
http_response_code(405);
echo json_encode(['ok' => false]);
