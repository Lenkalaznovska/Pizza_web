<?php
if (isset($_GET['gift_api'])) {
    date_default_timezone_set('Europe/Prague');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $DATA_FILE = __DIR__ . '/gift-data.php';
    $GUARD     = "<?php http_response_code(403); exit; ?>\n";
    $IP_SALT   = 'sm_xmas_2026_kladno_salt';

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

    $getClientIpHash = function ($salt, $date) {
        $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
        if (!$ip && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($parts[0]);
        }
        if (!$ip) {
            $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        }
        return hash('sha256', $salt . '|' . $date . '|' . $ip);
    };

    $defaultStock = function ($rewards) {
        $stock = [];
        foreach ($rewards as $r) {
            $stock[$r['code']] = $r['limit'];
        }
        return $stock;
    };

    $pickWeighted = function ($pool) {
        $total = 0.0;
        foreach ($pool as $r) {
            $total += $r['weight'];
        }
        $rnd = (random_int(0, 1000000) / 1000000) * $total;
        foreach ($pool as $r) {
            $rnd -= $r['weight'];
            if ($rnd <= 0) {
                return $r;
            }
        }
        return $pool[0];
    };

    $buildDecoys = function ($wonReward, $availablePool) {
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
        $used = array_column($picked, 'code');
        $rest = array_values(array_filter($others, function ($r) use ($used) {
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
    };

    $today  = date('Y-m-d');
    $ipHash = $getClientIpHash($IP_SALT, $today);

    $fp = @fopen($DATA_FILE, 'c+');
    if (!$fp) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Storage unavailable']);
        exit;
    }

    flock($fp, LOCK_EX);
    rewind($fp);
    $raw = stream_get_contents($fp);
    $jsonPart = '';
    if ($raw) {
        $nlPos = strpos($raw, "\n");
        $jsonPart = $nlPos !== false ? substr($raw, $nlPos + 1) : $raw;
    }
    $store = json_decode($jsonPart, true);
    $dirty = false;

    if (!is_array($store) || !isset($store['stock']) || !is_array($store['stock'])) {
        $store = [
            'stock'  => $defaultStock($REWARDS),
            'claims' => ['date' => $today, 'entries' => []],
        ];
        $dirty = true;
    } else {
        foreach ($REWARDS as $r) {
            if (!array_key_exists($r['code'], $store['stock'])) {
                $store['stock'][$r['code']] = $r['limit'];
                $dirty = true;
            }
        }
        if (!isset($store['claims']['date']) || $store['claims']['date'] !== $today) {
            $store['claims'] = ['date' => $today, 'entries' => []];
            $dirty = true;
        }
    }

    $saveStore = function ($fp, $guard, $store) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $guard . json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        fflush($fp);
    };

    if ($dirty) {
        $saveStore($fp, $GUARD, $store);
    }

    $action = $_GET['gift_api'];
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($action === 'status' && $method === 'GET') {
        $existing = $store['claims']['entries'][$ipHash] ?? null;
        flock($fp, LOCK_UN);
        fclose($fp);
        echo json_encode(['ok' => true, 'state' => $existing], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'draw' && $method === 'POST') {
        if (isset($store['claims']['entries'][$ipHash])) {
            $existing = $store['claims']['entries'][$ipHash];
            flock($fp, LOCK_UN);
            fclose($fp);
            echo json_encode(['ok' => true, 'state' => $existing], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $body = json_decode((string)file_get_contents('php://input'), true);
        $clickedIndex = isset($body['clickedIndex']) && is_int($body['clickedIndex'])
            ? max(0, min(8, $body['clickedIndex']))
            : 0;

        $stock = $store['stock'];
        $available = array_values(array_filter($REWARDS, function ($r) use ($stock) {
            $rem = array_key_exists($r['code'], $stock) ? $stock[$r['code']] : $r['limit'];
            return $rem === null || (int)$rem > 0;
        }));
        if (empty($available)) {
            $available = [$REWARDS[0]];
        }

        $won = $pickWeighted($available);
        $wonCode = $won['code'];
        if ($store['stock'][$wonCode] !== null) {
            $store['stock'][$wonCode] = max(0, (int)$store['stock'][$wonCode] - 1);
        }

        $stockAfter = $store['stock'];
        $availableAfter = array_values(array_filter($REWARDS, function ($r) use ($stockAfter) {
            $rem = array_key_exists($r['code'], $stockAfter) ? $stockAfter[$r['code']] : $r['limit'];
            return $rem === null || (int)$rem > 0;
        }));
        if (empty($availableAfter)) {
            $availableAfter = [$REWARDS[0]];
        }

        $state = [
            'date'         => $today,
            'clickedIndex' => $clickedIndex,
            'wonCode'      => $wonCode,
            'decoys'       => $buildDecoys($won, $availableAfter),
        ];

        $store['claims']['entries'][$ipHash] = $state;
        $saveStore($fp, $GUARD, $store);

        flock($fp, LOCK_UN);
        fclose($fp);
        echo json_encode(['ok' => true, 'state' => $state], JSON_UNESCAPED_UNICODE);
        exit;
    }

    flock($fp, LOCK_UN);
    fclose($fp);
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}
?><!doctype html><html lang="cs"><head><meta charset="UTF-8"><meta http-equiv="X-UA-Compatible" content="IE=edge"><meta content="width=device-width,initial-scale=1" name="viewport"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="preload" fetchpriority="high" as="image" href="images/pizza-uzene-maso-spenat-vejce-pizzerie-san-marino-kladno.webp" type="image/webp"><link rel="preload" as="font" type="font/woff2" href="https://fonts.gstatic.com/s/montserrat/v31/JTUSjIg1_i6t8kCHKm459WlhyyTh89Y.woff2" crossorigin><link rel="preload" as="font" type="font/woff2" href="https://fonts.gstatic.com/s/montserrat/v31/JTUSjIg1_i6t8kCHKm459W1hyyTh89ZNpQ.woff2" crossorigin><meta content="default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; font-src 'self' https://fonts.gstatic.com data:; img-src 'self' data: https:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; require-trusted-types-for 'script'; upgrade-insecure-requests;" http-equiv="Content-Security-Policy"><meta content="#000" name="theme-color"><title>Pizzerie San Marino Kladno – Pizza jinak již od roku 1994</title><meta content="Pizzerie San Marino, to jsou originální pizzy, legendární burgry, kuřecí speciality Wing It a další dobroty. Objednej si online s doručením až ke tvým dveřím." name="description"><meta content="Lenka Lážnovská" name="author"><meta content="index, follow" name="robots"><meta content="telephone=no" name="format-detection"><link href="https://www.pizzakladno.cz/" rel="canonical"><link href="https://www.pizzakladno.cz/" rel="alternate" hreflang="cs"><link href="images/favicon.ico" rel="icon" sizes="any"><link href="images/favicon.svg" rel="icon" type="image/svg+xml"><link href="images/apple-favicon.png" rel="apple-touch-icon"><link href="images/favicon-96x96.png" rel="icon" sizes="96x96" type="image/png"><link href="images/favicon-192x192.png" rel="icon" sizes="192x192" type="image/png"><link href="images/favicon-512x512.png" rel="icon" sizes="512x512" type="image/png"><meta content="Pizzerie San Marino" name="apple-mobile-web-app-title"><meta content="cs_CZ" property="og:locale"><meta content="website" property="og:type"><meta content="Pizzerie San Marino – Pizza jinak již od roku 1994" property="og:title"><meta content="https://www.pizzakladno.cz/" property="og:url"><meta content="Pizzerie San Marino Kladno" property="og:site_name"><meta content="images/pizzerie-san-marino-kladno-nabidka-jidla.webp" property="og:image"><meta content="Nabídka dobrot z Pizzerie San Marino Kladno: pizza v krabici, burger, hranolky, omáčka a těstovinový salát na stole." property="og:image:alt"><meta content="image/webp" property="og:image:type"><meta content="1200" property="og:image:width"><meta content="630" property="og:image:height"><meta content="Objednej si pizzu, burger nebo kuřecí speciality z Pizzerie San Marino Kladno. Osobní vyzvednutí nebo rozvoz až ke dveřím." property="og:description"><meta content="Objednej si pizzu, burger nebo kuřecí speciality z Pizzerie San Marino Kladno. Osobní vyzvednutí nebo rozvoz až ke dveřím." name="twitter:description"><meta content="summary_large_image" name="twitter:card"><meta content="Pizzerie San Marino – Pizza jinak již od roku 1994" name="twitter:title"><meta content="images/pizzerie-san-marino-kladno-nabidka-jidla.webp" name="twitter:image"><script type="application/ld+json">{"@context":"https://schema.org","@type":"Restaurant","name":"Pizzerie San Marino Kladno","image":"images/pizzerie-san-marino-kladno-nabidka-jidla.webp","@id":"https://www.pizzakladno.cz/","url":"https://www.pizzakladno.cz/","telephone":"+420604633373","address":{"@type":"PostalAddress","streetAddress":"Obránců míru 2721","addressLocality":"Kladno","postalCode":"27201","addressCountry":"CZ"},"geo":{"@type":"GeoCoordinates","latitude":"50.1337","longitude":"14.1154"},"menu":"https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823","servesCuisine":["Pizza","Burger","Kuřecí speciality","Saláty","Těstoviny"],"priceRange":"$$","aggregateRating":{"@type":"AggregateRating","ratingValue":"4.5","ratingCount":"2380"},"potentialAction":{"@type":"OrderAction","target":{"@type":"EntryPoint","urlTemplate":"https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823","inLanguage":"cs","actionPlatform":["http://schema.org/DesktopWebPlatform","http://schema.org/MobileWebPlatform"]},"deliveryMethod":["http://schema.org/DeliveryModeDirect","http://schema.org/DeliveryModePickUp"]},"openingHoursSpecification":[{"@type":"OpeningHoursSpecification","dayOfWeek":["Wednesday","Thursday","Friday"],"opens":"16:00","closes":"21:00"},{"@type":"OpeningHoursSpecification","dayOfWeek":["Saturday","Sunday"],"opens":"11:00","closes":"21:00"}],"sameAs":["https://www.facebook.com/profile.php?id=100095016576324","https://www.instagram.com/pizzakladno/","https://www.tiktok.com/@pizzakladno","https://www.foodora.cz/restaurant/i8wo/pizzerie-san-marino","https://www.firmy.cz/detail/293070-pizzerie-san-marino-kladno-krocehlavy.html"]}</script><style>@font-face{font-family:'Montserrat';font-style:normal;font-weight:400 900;font-display:block;src:url(https://fonts.gstatic.com/s/montserrat/v31/JTUSjIg1_i6t8kCHKm459W1hyyTh89ZNpQ.woff2) format('woff2');unicode-range:U+0100-02BA,U+02BD-02C5,U+02C7-02CC,U+02CE-02D7,U+02DD-02FF,U+0304,U+0308,U+0329,U+1D00-1DBF,U+1E00-1E9F,U+1EF2-1EFF,U+2020,U+20A0-20AB,U+20AD-20C0,U+2113,U+2C60-2C7F,U+A720-A7FF}@font-face{font-family:'Montserrat';font-style:normal;font-weight:400 900;font-display:block;src:url(https://fonts.gstatic.com/s/montserrat/v31/JTUSjIg1_i6t8kCHKm459WlhyyTh89Y.woff2) format('woff2');unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}:root{--main-red:#E20B18;--main-red-hover:#c00a15;--main-green:#017D4D;--white:#fff;--black:#000;--glass-bg:linear-gradient(135deg,rgba(68,71,78,.76) 0%,rgba(46,48,54,.82) 100%);--glass-bg-hover:linear-gradient(135deg,rgba(82,86,94,.86) 0%,rgba(58,60,68,.9) 100%);--glass-border:rgba(255,255,255,.44);--font-main:'Montserrat',sans-serif;--ico-cart:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23000' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M8 21a1 1 0 1 0 2 0 1 1 0 1 0-2 0M19 21a1 1 0 1 0 2 0 1 1 0 1 0-2 0M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6'/%3E%3C/svg%3E");--ico-apple:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23000' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M9 7c-3 0-4 3-4 5.5 0 3 2 7.5 4 7.5 1.088-.046 1.679-.5 3-.5 1.312 0 1.5.5 3 .5s4-3 4-5c-.028-.01-2.472-.403-2.5-3-.019-2.17 2.416-2.954 2.5-3-1.023-1.492-2.951-1.963-3.5-2-1.433-.111-2.83 1-3.5 1-.68 0-1.9-1-3-1zM12 4a2 2 0 0 0 2-2 2 2 0 0 0-2 2'/%3E%3C/svg%3E");--ico-android:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23000' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M4 10v6M20 10v6M7 9h10v8a1 1 0 0 1-1 1H8a1 1 0 0 1-1-1V9a5 5 0 0 1 10 0M8 3l1 2M16 3l-1 2M9 18v3M15 18v3'/%3E%3C/svg%3E");--ico-walk:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23000' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M13 3a1 1 0 1 0 0 2 1 1 0 0 0 0-2zM7 21l3-4M16 21l-2-4-3-3 1-6M6 12l2-3 4-1 3 3 3 1'/%3E%3C/svg%3E");--ico-car:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23000' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M5 17a2 2 0 1 0 4 0 2 2 0 1 0-4 0M15 17a2 2 0 1 0 4 0 2 2 0 1 0-4 0M5 17H3v-6l2-5h9l4 5h1a2 2 0 0 1 2 2v4h-2m-4 0H9m-6-6h15m-6 0V6'/%3E%3C/svg%3E");--ico-qr:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23000' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h2v2h-2zM18 14h2v2h-2zM14 18h2v2h-2zM18 18h2v2h-2z'/%3E%3C/svg%3E");--ico-clock:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23000' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM12 7v5h3.5'/%3E%3C/svg%3E");--ico-options:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23000' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M4 19a2 2 0 1 0 4 0 2 2 0 1 0-4 0M15 19a2 2 0 1 0 4 0 2 2 0 1 0-4 0M17 17H6V3H4M6 5l14 1-1 7H6'/%3E%3C/svg%3E");--ico-check:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20' fill='%23E20B18'%3E%3Cpath fill-rule='evenodd' clip-rule='evenodd' d='M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z'/%3E%3C/svg%3E");--ico-prev:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23fff' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M15 19l-7-7 7-7'/%3E%3C/svg%3E");--ico-next:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23fff' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M9 5l7 7-7 7'/%3E%3C/svg%3E");--ico-pin:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23E20B18' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0zM15 11a3 3 0 11-6 0 3 3 0 016 0z'/%3E%3C/svg%3E");--ico-phone:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23E20B18' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z'/%3E%3C/svg%3E");--ico-mail:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23E20B18' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z'/%3E%3C/svg%3E");--ico-card:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%23E20B18' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z'/%3E%3C/svg%3E");--ico-gift:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64' fill='none'%3E%3Crect x='11' y='28' width='42' height='28' rx='5' fill='%23ffffff' fill-opacity='.18' stroke='%23ffe69c' stroke-width='2.6'/%3E%3Crect x='7' y='19' width='50' height='10' rx='3.8' fill='%23ffffff' fill-opacity='.26' stroke='%23ffe69c' stroke-width='2.6'/%3E%3Crect x='28.5' y='19' width='7' height='37' fill='%23ffd65c'/%3E%3Cpath d='M32 19C28 9 17 8 16 14c-.8 4.2 6 5 16 5zm0 0c4-10 15-11 16-5 .8 4.2-6 5-16 5z' fill='%23ffd65c' stroke='%23fff6cc' stroke-width='1.8' stroke-linejoin='round'/%3E%3Ccircle cx='32' cy='18.5' r='3.4' fill='%23fff4be'/%3E%3C/svg%3E")}canvas,img,picture,svg,video{display:block;max-width:100%;height:auto}h1,h2,h3,h4,h5,h6,p{overflow-wrap:break-word;text-wrap:balance}*{margin:0;padding:0;box-sizing:border-box}html{scroll-behavior:smooth}body,html{font-family:var(--font-main);background:var(--white);color:var(--black);overflow-x:hidden;-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale}@media(prefers-reduced-motion:reduce){html{scroll-behavior:auto}*,::after,::before{animation-duration:0s!important;animation-iteration-count:1!important;transition-duration:0s!important;scroll-behavior:auto!important}}a{color:inherit;text-decoration:none}.nowrap{white-space:nowrap}.container{width:100%;max-width:1280px;margin-left:auto;margin-right:auto;padding-left:clamp(1rem,3vw,2.5rem);padding-right:clamp(1rem,3vw,2.5rem)}.section{padding-top:clamp(3.25rem,5vw,4.5rem);padding-bottom:clamp(3.25rem,5vw,4.5rem)}.section-white{background-color:var(--white)}.section-header-subtitle{display:block;text-align:center;color:var(--main-red);font-size:clamp(1.5rem,4vw,2.15rem);margin-bottom:.6rem;font-weight:700}.bg-green-pattern .section-header-subtitle,.other-offers-section .section-header-subtitle{color:var(--white)}.section-title{font-size:clamp(1.85rem,5vw,2.5rem);font-weight:900;text-transform:uppercase;letter-spacing:.02em;text-align:center;margin-top:0;margin-bottom:2rem;hyphens:none;line-height:1.15}.bg-green-pattern .section-title,.other-offers-section .section-title{color:var(--white)}.menu-section-header .section-title,.section-white .section-title{color:var(--black)}@media(min-width:768px){.menu-section-header,.text-content-column{text-align:left}.menu-section-header .section-title,.text-content-column .section-title{text-align:left}.menu-section-header .section-header-subtitle,.text-content-column .section-header-subtitle{text-align:left}}@keyframes cta-bounce{0%,100%{transform:scale(1)}50%{transform:scale(1.028)}}@keyframes cta-halo{0%{transform:scale(.98);opacity:.65}75%,100%{transform:scale(1.07,1.18);opacity:0}}@keyframes cta-shimmer{0%{transform:translateX(-150%) skewX(-25deg);opacity:0}10%,45%{opacity:1}58%,100%{transform:translateX(250%) skewX(-25deg);opacity:0}}.animate-lure-pulse{position:relative;display:inline-flex;justify-content:center;align-items:center;border-radius:9999px;isolation:isolate;animation:cta-bounce 2.2s infinite ease-in-out;will-change:transform}.animate-lure-pulse::before{content:'';position:absolute;inset:0;border-radius:9999px;box-shadow:0 0 12px 4px rgba(226,11,24,.55),0 0 8px 2px rgba(255,255,255,.7);opacity:0;pointer-events:none;z-index:-1;animation:cta-halo 2.2s infinite ease-out;will-change:transform,opacity}.button{position:relative;overflow:hidden;font-family:var(--font-main);font-weight:800;font-size:clamp(.98rem,1.5vw,1.1rem);border-radius:9999px;padding:.9rem 1.85rem;display:inline-flex;align-items:center;justify-content:center;gap:.65rem;text-decoration:none;transition:background-color .25s ease,color .25s ease,transform .25s ease;border:2px solid rgba(255,255,255,.45);cursor:pointer;box-shadow:0 8px 20px rgba(0,0,0,.28)}.button::before{content:'';width:1.45rem;height:1.45rem;flex-shrink:0;background-color:currentColor;-webkit-mask:var(--ico-cart) no-repeat center/contain;mask:var(--ico-cart) no-repeat center/contain}.animate-glow::after{content:'';position:absolute;top:0;bottom:0;left:0;width:55%;background:linear-gradient(90deg,rgba(255,255,255,0) 0%,rgba(255,255,255,.28) 25%,rgba(255,255,255,.92) 50%,rgba(255,255,255,.28) 75%,rgba(255,255,255,0) 100%);pointer-events:none;transform:translateX(-150%) skewX(-25deg);animation:cta-shimmer 2.2s infinite ease-in-out;will-change:transform,opacity}.button-red{background-color:var(--main-red);color:var(--white)}.button-red:hover{background-color:var(--main-red-hover)}.app-btn{display:inline-flex;align-items:center;justify-content:center;gap:.45rem;background:var(--white);border:2px solid rgba(0,0,0,.12);padding:.55rem 1rem;border-radius:999px;color:var(--black);font-weight:800;font-size:.88rem;text-decoration:none!important;box-shadow:0 4px 12px rgba(0,0,0,.14);transition:background-color .22s ease,border-color .22s ease,color .22s ease,transform .22s ease;white-space:nowrap}.app-btn::before{content:'';width:1.2rem;height:1.2rem;background-color:var(--main-red);flex-shrink:0;transition:background-color .22s ease;-webkit-mask:var(--ico-apple) no-repeat center/contain;mask:var(--ico-apple) no-repeat center/contain}.app-btn.android::before{-webkit-mask-image:var(--ico-android);mask-image:var(--ico-android)}.app-btn:hover{background:var(--main-red);border-color:var(--main-red);color:var(--white);transform:translateY(-2px)}.app-btn:hover::before{background-color:var(--white)}header{position:relative;height:100vh;min-height:680px;width:100%;display:flex;flex-direction:column;justify-content:center;align-items:center;padding:6.5rem 1rem 9rem}.header-logo{position:absolute;z-index:101;top:1rem;left:clamp(1rem,3vw,2.5rem);display:block}.header-logo img{height:92px;width:92px;object-fit:contain;background-color:var(--white);border-radius:20px;padding:8px;box-shadow:0 4px 12px rgba(0,0,0,.25)}.hero-slider{position:absolute;top:0;left:0;width:100%;height:100%;overflow:hidden;background-color:var(--black);contain:layout style paint}.hero-slider .slides{display:flex;transition:transform 1s ease;width:100%;height:100%;will-change:transform}.hero-slider .slide{min-width:100%;width:100%;height:100%;flex-shrink:0}.hero-slider .slide img{width:100%;height:100%;object-fit:cover;display:block}.hero-content{position:relative;text-align:center;color:var(--white);width:100%;max-width:900px;z-index:50;display:flex;flex-direction:column;align-items:center}.hero-content h1{font-family:var(--font-main);font-size:clamp(2rem,5.4vw,3.75rem);margin-bottom:1.15rem;font-weight:900;text-transform:uppercase;text-shadow:0 3px 10px rgba(0,0,0,.85);line-height:1.15}.hero-content .cta-text{font-size:clamp(.95rem,2.3vw,1.22rem);font-weight:700;background:var(--glass-bg);border:1px solid var(--glass-border);padding:1rem 1.5rem;border-radius:1rem;display:block;line-height:1.48;box-shadow:inset 0 1px 1px rgba(255,255,255,.25),0 10px 25px rgba(0,0,0,.3);max-width:760px;text-shadow:0 1px 2px rgba(0,0,0,.75)}.hero-content .buttons{margin-top:1.5rem}.hero-app-promo{margin-top:1.15rem;background:var(--glass-bg);padding:.85rem 1.25rem;border-radius:1rem;border:1px solid var(--glass-border);box-shadow:inset 0 1px 1px rgba(255,255,255,.25),0 10px 25px rgba(0,0,0,.3);display:inline-flex;flex-direction:column;align-items:center;width:100%;max-width:380px}.hero-app-promo-text{margin-bottom:.65rem;font-weight:700;color:var(--white);font-size:clamp(.88rem,2vw,.98rem);text-shadow:0 1px 2px rgba(0,0,0,.75)}.app-badges{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.6rem;width:100%}.app-badges .app-btn{width:100%}.info-banner{position:absolute;bottom:40px;left:50%;transform:translate(-50%,50%);z-index:100;background-color:var(--white);color:var(--black);border-radius:14px;box-shadow:0 12px 25px -4px rgba(0,0,0,.18),0 4px 8px -2px rgba(0,0,0,.08);padding:1rem 1.5rem;display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:2rem;width:calc(100% - 2rem);max-width:960px}.info-banner-item{display:flex;flex-direction:row;align-items:center;gap:1rem}.info-banner-item::before{content:'';flex-shrink:0;background-color:var(--main-red);width:3.85rem;height:3.85rem;-webkit-mask:var(--ico-car) no-repeat center/contain;mask:var(--ico-car) no-repeat center/contain}.info-banner-item.clock::before{width:4.1rem;height:4.1rem;-webkit-mask-image:var(--ico-clock);mask-image:var(--ico-clock)}.info-banner-item.options::before{width:4.1rem;height:4.1rem;-webkit-mask-image:var(--ico-options);mask-image:var(--ico-options)}.info-banner-item__text{display:flex;flex-direction:column;align-items:flex-start;min-height:2.8rem}.info-banner-item__text .title{font-weight:900;color:var(--black);font-size:.98rem;text-transform:uppercase;letter-spacing:.04em;line-height:1.35;margin-bottom:.1rem}.info-banner-item__text .subtitle{color:var(--black);font-size:.98rem;font-weight:600;line-height:1.4;min-height:1.5rem;display:flex;align-items:center;gap:.45rem}.menu-section-header,.other-offers-header,.social-section-header{margin-bottom:2.25rem}.menu-grid{display:grid;grid-template-columns:1fr;gap:1.75rem;align-items:stretch}@media(min-width:768px){.menu-grid{grid-auto-rows:1fr}}.menu-card{position:relative;border-radius:1.5rem;overflow:hidden;display:flex;flex-direction:column;text-align:center;color:var(--white);box-shadow:0 12px 28px -6px rgba(0,0,0,.22);padding:1.85rem 1.35rem;isolation:isolate}.menu-card::before{content:'';position:absolute;inset:0;width:100%;height:100%;background:linear-gradient(180deg,rgba(0,0,0,.16) 0%,rgba(0,0,0,.36) 100%);z-index:-1}.menu-card-bg-image{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;z-index:-2}.card-badge{align-self:center;background:var(--main-red);color:var(--white);font-size:.76rem;font-weight:800;text-transform:uppercase;letter-spacing:.05em;padding:.3rem .85rem;border-radius:99px;margin-bottom:.6rem;box-shadow:0 4px 10px rgba(0,0,0,.3)}.menu-card:first-child .card-badge{background:var(--main-green)}.menu-card .card-category{font-family:var(--font-main);font-size:clamp(1.5rem,2.5vw,1.75rem);font-weight:900;text-transform:uppercase;text-shadow:0 2px 8px rgba(0,0,0,.85);margin-bottom:.2rem;min-height:46px;display:flex;align-items:center;justify-content:center}.menu-card .card-subtitle{font-size:1.12rem;font-weight:700;margin-bottom:.25rem;text-shadow:0 2px 6px rgba(0,0,0,.85);display:flex;align-items:center;justify-content:center;gap:.35rem}.card-hint{font-size:.82rem;font-weight:700;color:var(--white);text-shadow:0 1px 4px rgba(0,0,0,.85);margin-bottom:1rem}.menu-card .card-list{text-align:left;font-size:.96rem;display:flex;flex-direction:column;gap:.6rem;margin-bottom:1.65rem}.menu-card .card-list .item-link{display:flex;justify-content:space-between;align-items:center;gap:.6rem;width:100%;min-height:3.2rem;padding:.55rem .9rem;background:var(--glass-bg);border:1px solid var(--glass-border);border-radius:.85rem;color:var(--white);text-decoration:none;text-shadow:0 1px 4px rgba(0,0,0,.85);box-shadow:inset 0 1px 1px rgba(255,255,255,.22),0 4px 12px rgba(0,0,0,.18);transition:transform .2s ease,border-color .2s ease;will-change:transform}.menu-card .card-list .item-link:hover{background:var(--glass-bg-hover);border-color:var(--white);transform:translateX(5px)}.menu-card .card-list .item-name{font-weight:800;line-height:1.25;flex:1;white-space:normal}.item-name.spicy::after{content:'';display:inline-block;width:1.05rem;height:1.05rem;vertical-align:-.16em;margin-left:.25rem;background:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%2322c55e' d='M19.5 2.5c-1.2 0-2.3.6-2.9 1.6l1.8 1.8c1-.6 1.6-1.7 1.6-2.9 0-.3-.2-.5-.5-.5z'/%3E%3Cpath fill='%23ff1e27' stroke='%23fff' stroke-width='1' d='M17.2 4.8c-1.8-.8-4.2-.2-5.6 1.5-2.1 2.5-3.4 5.9-6.6 7.5-1.2.6-2.5.8-3 .9-.5.1-.7.7-.3 1.1 1.8 1.8 5.2 2.7 8.6 1.7 4.2-1.2 7.5-4.7 8.5-8.9.4-1.7-.2-3.1-1.6-3.8z'/%3E%3C/svg%3E") no-repeat center/contain;filter:drop-shadow(0 1px 2px rgba(0,0,0,.6))}.menu-card .card-list .price{font-weight:900;white-space:nowrap;flex-shrink:0;background-color:var(--main-red);color:var(--white);padding:.26rem .68rem;border-radius:999px;font-size:.92rem;text-shadow:none;box-shadow:0 2px 6px rgba(0,0,0,.25);display:inline-flex;align-items:center;gap:.2rem}.menu-card:first-child .card-list .price{background-color:var(--main-green)}.menu-card .card-list .price::after{content:'›';font-size:1.1rem;line-height:1;font-weight:900}.menu-card .card-button-wrapper{margin-top:auto;align-self:center}.bg-green-pattern{background-color:var(--main-green);background-image:url('images/pizzerie-san-marino-kladno-zelene-pozadi-na-webu.webp');background-size:cover;background-position:center center;background-repeat:no-repeat;color:var(--white)}.bg-green-pattern .section-subtitle,.bg-green-pattern p,.bg-green-pattern span,.bg-green-pattern strong{text-shadow:0 1px 3px rgba(0,0,0,.6)}.two-column-grid{display:grid;grid-template-columns:1fr;gap:3rem;align-items:center}.section-text{margin-top:1.25rem;line-height:1.65}.feature-list{margin-top:1.75rem;display:flex;flex-direction:column;gap:.9rem;list-style:none}.feature-item{display:flex;align-items:flex-start;gap:.75rem;text-align:left}.feature-item::before{content:'';width:1.65rem;height:1.65rem;flex-shrink:0;margin-top:.1rem;background:var(--ico-check) no-repeat center/contain}.section-button{margin-top:2.25rem}.image-gallery{display:flex;flex-direction:column;align-items:center}.image-gallery-main{position:relative;width:100%;max-width:28rem;aspect-ratio:1/1}.image-gallery-main img{width:100%;height:100%;object-fit:cover;border-radius:1rem;box-shadow:0 12px 28px rgba(0,0,0,.3)}.gallery-button{position:absolute;top:50%;transform:translateY(-50%);background-color:var(--main-red);border:none;border-radius:9999px;width:3rem;height:3rem;display:flex;align-items:center;justify-content:center;z-index:10;cursor:pointer}.gallery-button::before{content:'';width:1.5rem;height:1.5rem;background:var(--ico-prev) no-repeat center/contain}.gallery-button-next::before{background-image:var(--ico-next)}.gallery-button:active{transform:translateY(-50%)}.gallery-button:hover{background-color:var(--main-red-hover)}.gallery-button-prev{left:.5rem}.gallery-button-next{right:.5rem}.image-gallery-dots{margin-top:1.35rem;display:flex;align-items:center;justify-content:center;gap:.7rem}.gallery-dot{height:.95rem;width:.95rem;border-radius:9999px;cursor:pointer;border:2px solid var(--white);background-color:transparent}.gallery-dot:hover{background-color:rgba(255,255,255,.2)}.gallery-dot.active{background-color:var(--main-red);border-color:var(--main-red)}.reviews-container,.gallery-container{position:relative;z-index:10;contain:layout style paint;overflow:hidden;width:100%}.swiper-wrapper{--per-view:1;--idx:0;display:flex;gap:20px;transition:transform .45s ease;will-change:transform;transform:translate3d(calc(var(--idx,0)*-1*(100% + 20px)/var(--per-view,1)),0,0)}.swiper-slide{flex:0 0 100%;max-width:100%;box-sizing:border-box}#reviews-wrapper .swiper-slide{aspect-ratio:4/3;background-color:var(--white);border:2px solid var(--black);border-radius:.75rem;display:flex;align-items:center;justify-content:center;overflow:hidden}#reviews-wrapper .swiper-slide img{width:100%;height:100%;object-fit:contain}.review-swiper-nav,.gallery-swiper-nav{display:flex;justify-content:center;gap:1rem;margin-top:1.5rem}.review-swiper-button,.gallery-swiper-button{cursor:pointer;background-color:var(--main-red);border:none;border-radius:9999px;width:3rem;height:3rem;display:flex;align-items:center;justify-content:center}.review-swiper-button::before,.gallery-swiper-button::before{content:'';width:1.5rem;height:1.5rem;background:var(--ico-prev) no-repeat center/contain}.review-swiper-button-next::before,.gallery-swiper-button-next::before{background-image:var(--ico-next)}.review-swiper-button:hover,.gallery-swiper-button:hover{background-color:var(--main-red-hover)}.delivery-card{display:grid;grid-template-columns:1fr;align-items:center;background:var(--main-green);border-radius:28px;overflow:hidden;color:var(--white);box-shadow:0 15px 30px -5px rgba(1,125,77,.25)}.delivery-content{padding:2.25rem 1.5rem;text-align:center}.delivery-content .section-header-subtitle,.delivery-content .section-title{text-align:center}.delivery-content .section-header-subtitle{color:var(--white);font-weight:700;margin-bottom:.6rem;text-shadow:1px 1px 2px rgba(0,0,0,.4)}.delivery-content .section-title{color:var(--white);font-size:clamp(1.75rem,4.5vw,2.4rem);font-weight:900;line-height:1.2;text-shadow:1px 1px 2px rgba(0,0,0,.4)}.delivery-content p{line-height:1.6;margin-bottom:.9rem;text-shadow:1px 1px 2px rgba(0,0,0,.4)}.kiosk-badge{display:inline-flex;align-items:center;justify-content:center;gap:.5rem;background:var(--glass-bg);border:1px solid var(--glass-border);color:var(--white);font-weight:700;padding:.65rem 1.1rem;border-radius:10px;border-left:4px solid var(--main-red);margin-top:.5rem;font-size:.94rem;box-shadow:0 4px 10px rgba(0,0,0,.2)}.delivery-buttons{margin-top:1.85rem;display:flex;justify-content:center}.delivery-image-wrapper img{width:100%;height:100%;object-fit:cover;display:block}.other-offers-section{position:relative;overflow:hidden;background-color:#1a1a1a}.other-offers-bg-text{position:absolute;inset:0;z-index:0;display:flex;flex-direction:column;justify-content:space-between;align-items:center;opacity:.1;font-weight:900;color:var(--white);pointer-events:none;user-select:none}.other-offers-bg-text::before,.other-offers-bg-text::after{font-size:8rem;line-height:1}.other-offers-bg-text::before{content:'PIZZA SAN';margin-top:-2rem;margin-left:-3rem;transform:rotate(-12deg)}.other-offers-bg-text::after{content:'MARINO';margin-bottom:-2rem;margin-right:3rem;transform:rotate(12deg)}#gallery-swiper-wrapper .swiper-slide{aspect-ratio:1/1;background-color:transparent;border-radius:.65rem;display:flex;align-items:center;justify-content:center;overflow:hidden}#gallery-swiper-wrapper .swiper-slide img{width:100%;height:100%;object-fit:cover;transition:transform .3s ease}#gallery-swiper-wrapper .swiper-slide:hover img{transform:scale(1.03)}.footer{color:var(--black);width:100%;background-color:var(--white);padding-top:3rem;padding-bottom:3rem;border-top:1px solid #f0f0f0}.footer a:hover{text-decoration:underline}.footer-grid{display:grid;grid-template-columns:1fr;gap:2.75rem;font-size:1rem;align-items:start}.footer-column{display:flex;flex-direction:column;gap:1.1rem}.footer-heading{font-family:var(--font-main);font-size:1.25rem;font-weight:900;text-transform:uppercase;letter-spacing:.05em;margin:0;padding-bottom:.25rem;color:var(--main-red)}.footer-bottom p,.footer-info p{color:var(--black)}.footer-contact-list,.footer-info,.opening-hours{font-weight:500;display:flex;flex-direction:column;gap:.7rem}.opening-hours{gap:.75rem;margin-top:.25rem}.opening-hours .day-row{display:flex;align-items:center;gap:.38rem;border-bottom:1px solid #f0f0f0;padding-bottom:.5rem}.opening-hours .day-row .day-name{font-weight:700;width:72px;flex-shrink:0}.opening-hours .day-row .hours{font-weight:600;margin-right:auto;text-align:left;white-space:nowrap}.opening-hours .day-row.active-day{color:var(--main-red)}.footer-contact-list{list-style:none;padding:0}.footer-contact-list li,.footer-contact-list a{display:flex;align-items:flex-start;gap:.85rem}.footer-contact-list .c-item::before{content:'';width:1.45rem;height:1.45rem;flex-shrink:0;margin-top:.125rem;background:var(--ico-pin) no-repeat center/contain}.footer-contact-list .c-phone::before{background-image:var(--ico-phone)}.footer-contact-list .c-mail::before{background-image:var(--ico-mail)}.footer-contact-list .c-card::before{background-image:var(--ico-card)}.footer-divider{border:none;border-top:1px solid rgba(0,0,0,.1);margin-top:2.75rem;margin-bottom:1.75rem}.footer-bottom{display:flex;flex-direction:column;justify-content:space-between;align-items:center;font-size:.875rem;font-weight:500;gap:1rem}.footer-bottom-copyright{text-align:center}.footer-bottom-links{display:flex;flex-direction:column;align-items:center;gap:.5rem;text-align:center}.footer-bottom-links .separator{display:none}.footer-social-icons{display:flex;align-items:center;justify-content:flex-start;gap:1.25rem;margin-top:.25rem}.footer-social-icons a{transition:transform .2s ease}.footer-social-icons a:hover{transform:scale(1.15)}.footer-social-icons a svg{width:28px;height:28px;fill:currentColor}.footer-social-icons .social-facebook{color:#1877f2}.footer-social-icons .social-instagram{color:#e1306c}.footer-social-icons .social-tiktok{color:#000}.footer-app-promo{margin-top:.5rem;padding:1.15rem;background:#f8f8f8;border-radius:14px;border-left:4px solid var(--main-red)}.footer-app-promo p{font-size:.9rem;margin-bottom:.9rem;color:var(--black);font-weight:700;line-height:1.4}.footer-app-buttons{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.55rem;width:100%}.footer-app-buttons .app-btn{width:100%;padding:.52rem .65rem;font-size:.82rem}.icon-tooltip{position:relative;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;-webkit-tap-highlight-color:transparent;width:18px;height:18px}.info-banner-item__text .subtitle .icon-tooltip{width:1.45rem;height:1.45rem}.icon-tooltip::before{content:'';width:100%;height:100%;background-color:var(--main-red);-webkit-mask:var(--ico-walk) no-repeat center/contain;mask:var(--ico-walk) no-repeat center/contain}.icon-tooltip.i-car::before{-webkit-mask-image:var(--ico-car);mask-image:var(--ico-car)}.icon-tooltip.i-qr::before{-webkit-mask-image:var(--ico-qr);mask-image:var(--ico-qr)}.icon-tooltip.i-cart::before{-webkit-mask-image:var(--ico-cart);mask-image:var(--ico-cart)}.icon-tooltip.i-apple::before{-webkit-mask-image:var(--ico-apple);mask-image:var(--ico-apple)}.icon-tooltip.i-android::before{-webkit-mask-image:var(--ico-android);mask-image:var(--ico-android)}.icon-tooltip::after{content:attr(data-title);position:absolute;bottom:100%;left:50%;transform:translateX(-50%);background-color:var(--black);color:var(--white);padding:.35rem .5rem;border-radius:4px;font-size:.75rem;font-weight:600;white-space:nowrap;opacity:0;pointer-events:none;transition:opacity .2s ease;z-index:10;margin-bottom:6px;box-shadow:0 2px 4px rgba(0,0,0,.2);font-family:var(--font-main)}.icon-tooltip:hover::after,.icon-tooltip.active-tooltip::after{opacity:1}.hours-legend{display:flex;flex-wrap:wrap;gap:.75rem;margin-top:.5rem;padding:.85rem;background:#f8f8f8;border-radius:10px;font-size:clamp(.75rem,2vw,.84rem);justify-content:center;align-items:center}.hours-legend a,.hours-legend span{display:inline-flex;align-items:center;gap:.35rem;font-weight:600;text-decoration:none;color:inherit}.hours-legend a:hover{color:var(--main-red);text-decoration:none}.hours-legend .l-ico::before{content:'';width:16px;height:16px;background-color:var(--main-red);flex-shrink:0;-webkit-mask:var(--ico-walk) no-repeat center/contain;mask:var(--ico-walk) no-repeat center/contain}.hours-legend .l-car::before{-webkit-mask-image:var(--ico-car);mask-image:var(--ico-car)}.hours-legend .l-qr::before{-webkit-mask-image:var(--ico-qr);mask-image:var(--ico-qr)}.hours-legend .l-cart::before{-webkit-mask-image:var(--ico-cart);mask-image:var(--ico-cart)}.hours-legend .l-apple::before{-webkit-mask-image:var(--ico-apple);mask-image:var(--ico-apple)}.hours-legend .l-android::before{-webkit-mask-image:var(--ico-android);mask-image:var(--ico-android)}

/* === VÁNOČNÍ POP-UP 3×3 DÁRKY === */
@keyframes gift-pop{0%{transform:scale(.92);opacity:.3}100%{transform:scale(1);opacity:1}}
@keyframes gift-glint{0%{transform:translateX(-170%) skewX(-24deg)}28%,100%{transform:translateX(280%) skewX(-24deg)}}
@keyframes cta-sheen{0%{transform:translateX(-170%) skewX(-24deg)}32%,100%{transform:translateX(270%) skewX(-24deg)}}
@keyframes hand-tap{0%,68%,100%{transform:translateY(0) scale(1)}78%{transform:translateY(-2.5px) scale(1.12)}88%{transform:translateY(.5px) scale(.96)}}

.popup-overlay{position:fixed;inset:0;background:rgba(12,12,15,.78);backdrop-filter:blur(6px);display:flex;align-items:center;justify-content:center;z-index:9999;opacity:0;pointer-events:none;transition:opacity .28s ease;padding:.75rem;will-change:opacity}
.popup-overlay.active{opacity:1;pointer-events:auto}

.popup-content{background:#ffffff;color:var(--black);padding:1.5rem 1.4rem 1.25rem;border-radius:1.6rem;text-align:center;max-width:468px;width:100%;max-height:96svh;overflow-y:auto;scrollbar-width:none;-ms-overflow-style:none;position:relative;box-shadow:0 32px 80px -16px rgba(0,0,0,.68),0 0 0 1px rgba(255,255,255,.15);transform:translateY(14px) scale(.97);transition:transform .28s ease,max-width .3s ease;will-change:transform}
.popup-content::-webkit-scrollbar{display:none}
.popup-overlay.active .popup-content{transform:translateY(0) scale(1)}

.popup-close{position:absolute;top:.75rem;right:.75rem;background:#f3f4f6;border:none;border-radius:999px;width:2rem;height:2rem;display:flex;align-items:center;justify-content:center;font-size:1.35rem;cursor:pointer;color:#222;line-height:1;transition:background-color .2s ease,color .2s ease,transform .2s ease;z-index:5}
.popup-close:hover{background:var(--main-red);color:var(--white);transform:rotate(90deg)}

.popup-title{font-size:clamp(1.06rem,3.8vw,1.38rem);font-weight:900;color:var(--black);margin:0 auto 1rem;display:block;text-transform:uppercase;letter-spacing:.01em;line-height:1.25;padding:0 2.1rem;text-wrap:balance}
.popup-title .accent{color:var(--main-red)}
.popup-body{width:100%}

/* Mřížka 3×3 */
.gift-grid{display:grid;grid-template-columns:repeat(3,1fr);gap:.72rem;max-width:372px;margin:0 auto}
.gift-tile{position:relative;aspect-ratio:1/1;border-radius:1.1rem;border:none;cursor:pointer;padding:.45rem;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;font-family:var(--font-main);overflow:hidden;transition:transform .22s cubic-bezier(.22,1,.36,1),box-shadow .22s ease,opacity .25s ease;user-select:none;-webkit-tap-highlight-color:transparent}

/* Zavřený dárek s ilustrací a klikací rukou */
.gift-tile.closed{background:linear-gradient(155deg,#ea1c28 0%,#b30712 100%);color:var(--white);box-shadow:0 12px 22px -10px rgba(179,7,18,.58),inset 0 1px 0 rgba(255,255,255,.32);border:1.5px solid rgba(255,220,130,.55);justify-content:space-between;padding:.58rem .35rem .44rem}
.gift-tile.closed:nth-child(even){background:linear-gradient(155deg,#03945b 0%,#015a37 100%);box-shadow:0 12px 22px -10px rgba(1,90,55,.58),inset 0 1px 0 rgba(255,255,255,.28)}
.gift-tile.closed:nth-child(5){background:linear-gradient(155deg,#e2a424 0%,#b07206 100%);box-shadow:0 14px 26px -10px rgba(176,114,6,.68),inset 0 1px 0 rgba(255,255,255,.45);border-color:rgba(255,244,196,.88)}
.gift-tile.closed .gift-shine{position:absolute;inset:0;width:44%;background:linear-gradient(90deg,rgba(255,255,255,0) 0%,rgba(255,255,255,.3) 50%,rgba(255,255,255,0) 100%);transform:translateX(-170%) skewX(-24deg);animation:gift-glint 5s ease-in-out infinite;pointer-events:none;z-index:2}
.gift-tile.closed:nth-child(3n+2) .gift-shine{animation-delay:1.65s}
.gift-tile.closed:nth-child(3n) .gift-shine{animation-delay:3.3s}
.gift-tile.closed .gift-art{position:relative;z-index:3;width:54%;height:54%;min-width:42px;min-height:42px;background:var(--ico-gift) no-repeat center/contain;filter:drop-shadow(0 5px 8px rgba(0,0,0,.24));transition:transform .22s cubic-bezier(.22,1,.36,1)}
.gift-tile.closed .gift-tap{position:relative;z-index:3;display:inline-flex;align-items:center;justify-content:center;gap:.2rem;background:rgba(0,0,0,.46);color:#fff;font-size:.6rem;font-weight:800;letter-spacing:.04em;text-transform:uppercase;padding:.2rem .52rem;border-radius:999px;white-space:nowrap;border:1px solid rgba(255,255,255,.22);transition:background-color .2s ease,transform .2s ease}
.gift-tile.closed .gift-hand{display:inline-block;font-size:.74rem;line-height:1;animation:hand-tap 2.4s ease-in-out infinite}
.gift-tile.closed:nth-child(even) .gift-hand{animation-delay:.7s}
.gift-tile.closed:nth-child(3n) .gift-hand{animation-delay:1.35s}
.gift-tile.closed:hover{transform:translateY(-5px) scale(1.03);box-shadow:0 18px 28px -10px rgba(226,11,24,.55),0 0 0 2.5px #ffd65c;border-color:#fff3bf;z-index:4}
.gift-tile.closed:hover .gift-art{transform:scale(1.1) translateY(-1px)}
.gift-tile.closed:hover .gift-tap{background:rgba(0,0,0,.78);transform:scale(1.04)}
.gift-tile.closed:active{transform:translateY(-1px) scale(.97)}
.gift-tile.closed:disabled{opacity:.7;cursor:wait}

/* Otevřený vyhraný dárek */
.gift-tile.opened{background:linear-gradient(160deg,#ffffff 0%,#e7fbf1 100%);border:2.5px solid var(--main-green);box-shadow:0 0 0 3px rgba(1,125,77,.14),0 10px 22px -8px rgba(1,125,77,.4);color:var(--black);cursor:default;animation:gift-pop .34s ease forwards;z-index:2}
.gift-tile.opened .gift-win-tag{position:absolute;top:.24rem;left:50%;transform:translateX(-50%);background:var(--main-green);color:var(--white);font-size:.52rem;font-weight:900;letter-spacing:.04em;text-transform:uppercase;padding:.11rem .44rem;border-radius:999px;white-space:nowrap}
.gift-tile.opened .gift-emoji{font-size:1.65rem;line-height:1;margin-top:.55rem;margin-bottom:.16rem}
.gift-tile.opened .gift-label{font-size:.66rem;font-weight:900;line-height:1.14;color:var(--black)}

/* Zamčené průhledné dárky okolo */
.gift-tile.locked{background:#f5f6f8;border:1.5px dashed rgba(0,0,0,.16);color:#333;opacity:.58;cursor:not-allowed;filter:saturate(.72)}
.gift-tile.locked.is-top{background:#fff9eb;border-color:rgba(217,154,30,.52);opacity:.72}
.gift-tile.locked .gift-lock{position:absolute;top:.22rem;right:.24rem;font-size:.66rem;line-height:1;background:rgba(255,255,255,.94);border-radius:999px;width:1.15rem;height:1.15rem;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 5px rgba(0,0,0,.12)}
.gift-tile.locked .gift-emoji{font-size:1.34rem;line-height:1;margin-bottom:.16rem;opacity:.88}
.gift-tile.locked .gift-label{font-size:.62rem;font-weight:800;line-height:1.12;color:#262626}

/* Karta s výsledkem po rozkliknutí */
.gift-result{display:none;padding:1.15rem 1.05rem 1rem;background:linear-gradient(180deg,#fffafa 0%,#ffffff 100%);border-radius:1.25rem;border:1.5px solid rgba(226,11,24,.16);box-shadow:0 12px 30px -14px rgba(0,0,0,.12);animation:gift-pop .32s ease}
.gift-result.visible{display:block}
.gift-result-inner{max-width:360px;margin:0 auto}
.gift-result-badge{display:inline-flex;align-items:center;gap:.3rem;background:rgba(1,125,77,.1);color:var(--main-green);font-size:.7rem;font-weight:900;text-transform:uppercase;letter-spacing:.05em;padding:.24rem .75rem;border-radius:999px;margin-bottom:.48rem}
.gift-result-name{font-size:clamp(.96rem,2.35vw,1.16rem);font-weight:900;color:var(--black);line-height:1.22;margin-bottom:.28rem;white-space:nowrap;text-wrap:nowrap;letter-spacing:-.01em}
.gift-result-name.is-long{font-size:clamp(.84rem,2vw,1.02rem)}
.gift-result-meta{font-size:.8rem;font-weight:700;color:#555;margin-bottom:.75rem;line-height:1.3}

/* Klikací slevový kód */
.discount-code-box{width:100%;max-width:310px;display:flex;align-items:center;justify-content:center;background:#fff5f5;border:2px dashed var(--main-red);color:var(--main-red);font-family:var(--font-main);font-size:clamp(1.36rem,4vw,1.66rem);font-weight:900;padding:.52rem 1rem;border-radius:12px;margin:0 auto .28rem;letter-spacing:2px;cursor:pointer;transition:background-color .2s ease,border-color .2s ease,color .2s ease,transform .15s ease,box-shadow .2s ease}
.discount-code-box:hover{background:#ffe8e8;transform:translateY(-1px);box-shadow:0 6px 14px -6px rgba(226,11,24,.32)}
.discount-code-box.copied{background:#ecfdf5;border-color:var(--main-green);color:var(--main-green);letter-spacing:.3px}
.gift-code-note{display:block;font-size:.72rem;font-weight:700;color:#666;margin-bottom:.78rem}

/* Hlavní čisté CTA tlačítko */
.popup-cta-btn{position:relative;overflow:hidden;width:100%;max-width:310px;display:inline-flex;align-items:center;justify-content:center;gap:.55rem;background:linear-gradient(135deg,#e61320 0%,#be0914 100%);color:var(--white);font-family:var(--font-main);font-weight:800;font-size:.96rem;padding:.82rem 1.25rem;border-radius:9999px;border:none;text-decoration:none;cursor:pointer;box-shadow:0 10px 22px -6px rgba(226,11,24,.48);transition:transform .2s ease,box-shadow .2s ease,filter .2s ease}
.popup-cta-btn::before{content:'';width:1.25rem;height:1.25rem;flex-shrink:0;background-color:currentColor;-webkit-mask:var(--ico-cart) no-repeat center/contain;mask:var(--ico-cart) no-repeat center/contain}
.popup-cta-btn::after{content:'';position:absolute;top:0;bottom:0;left:0;width:42%;background:linear-gradient(90deg,rgba(255,255,255,0) 0%,rgba(255,255,255,.32) 50%,rgba(255,255,255,0) 100%);transform:translateX(-170%) skewX(-24deg);animation:cta-sheen 4s ease-in-out infinite;pointer-events:none}
.popup-cta-btn:hover{transform:translateY(-2px);box-shadow:0 14px 26px -6px rgba(226,11,24,.58);filter:brightness(1.05)}
.popup-cta-btn:active{transform:translateY(0)}

/* Sjednocená sekce pro aplikaci */
.popup-app-section{margin-top:.76rem;padding-top:.68rem;border-top:1px solid #efefef;max-width:310px;margin-left:auto;margin-right:auto}
.popup-app-title{display:block;font-size:.75rem;font-weight:800;text-transform:uppercase;letter-spacing:.04em;margin-bottom:.46rem;color:#444}
.popup-app-buttons{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.55rem;width:100%}
.popup-app-buttons .app-btn{width:100%;padding:.48rem .6rem;font-size:.82rem;border:1.5px solid rgba(0,0,0,.14);box-shadow:0 2px 8px rgba(0,0,0,.06)}

.gift-result-footer{margin-top:.72rem;display:flex;flex-direction:column;gap:.16rem}
.gift-tomorrow-line{font-size:.8rem;font-weight:800;color:var(--main-green)}
.gift-validity-line{font-size:.71rem;font-weight:600;color:#666}

/* Decentní odkaz na dárkové vouchery dole v okně */
.popup-voucher-link{margin-top:1rem;width:100%;display:inline-flex;align-items:center;justify-content:center;gap:.35rem;padding:.58rem .95rem;border-radius:12px;background:#f6f7f9;border:1px solid #e4e6eb;color:#222;font-size:.82rem;font-weight:800;letter-spacing:.03em;text-transform:uppercase;text-decoration:none;transition:background-color .2s ease,border-color .2s ease,color .2s ease,transform .2s ease}
.popup-voucher-link::after{content:'›';font-size:1.1rem;line-height:1}
.popup-voucher-link:hover{background:#fff5f5;border-color:rgba(226,11,24,.35);color:var(--main-red);transform:translateY(-1px)}

/* Desktop / Tablet: po odhalení vedle sebe bez rolování */
@media(min-width:740px){
  .popup-content.is-revealed{max-width:820px;padding:1.45rem 1.6rem 1.3rem}
  .popup-content.is-revealed .popup-title{margin-bottom:.85rem}
  .popup-content.is-revealed .popup-body{display:grid;grid-template-columns:.92fr 1.18fr;gap:1.4rem;align-items:center}
  .popup-content.is-revealed .gift-grid{max-width:none;margin:0;gap:.58rem}
  .popup-content.is-revealed .popup-voucher-link{margin-top:.9rem}
}

/* Mobil: kompaktní rozvržení bez rolování */
@media(max-width:739px){
  .popup-content{padding:1.15rem .9rem 1rem}
  .popup-title{font-size:clamp(.98rem,4.1vw,1.22rem);padding:0 2rem;margin-bottom:.8rem}
  .gift-grid{gap:.52rem;max-width:336px}
  .gift-tile.closed{padding:.48rem .28rem .36rem}
  .gift-tile.closed .gift-art{min-width:36px;min-height:36px}
  .gift-tile.closed .gift-tap{font-size:.54rem;padding:.16rem .42rem}
  .gift-tile.closed .gift-hand{font-size:.66rem}
  .popup-content.is-revealed{padding:.88rem .78rem .82rem}
  .popup-content.is-revealed .popup-title{font-size:clamp(.94rem,4vw,1.12rem);margin-bottom:.48rem}
  .popup-content.is-revealed .gift-grid{max-width:none;margin:0 0 .52rem;gap:.36rem}
  .popup-content.is-revealed .gift-tile{aspect-ratio:auto;min-height:50px;padding:.22rem .14rem;border-radius:.72rem}
  .popup-content.is-revealed .gift-tile.opened .gift-win-tag{font-size:.45rem;padding:.07rem .26rem;top:.12rem}
  .popup-content.is-revealed .gift-tile.opened .gift-emoji{font-size:1.05rem;margin:.44rem 0 .04rem}
  .popup-content.is-revealed .gift-tile.locked .gift-lock{width:.92rem;height:.92rem;font-size:.55rem;top:.12rem;right:.12rem}
  .popup-content.is-revealed .gift-tile.locked .gift-emoji{font-size:.98rem;margin-bottom:.04rem}
  .popup-content.is-revealed .gift-tile .gift-label{font-size:.55rem;line-height:1.06}
  .popup-content.is-revealed .gift-result{padding:.72rem .66rem .64rem}
  .popup-content.is-revealed .gift-result-badge{font-size:.62rem;margin-bottom:.22rem}
  .popup-content.is-revealed .gift-result-name{font-size:clamp(.82rem,3.8vw,1rem);margin-bottom:.14rem}
  .popup-content.is-revealed .gift-result-name.is-long{font-size:clamp(.72rem,3.3vw,.9rem)}
  .popup-content.is-revealed .gift-result-meta{font-size:.73rem;margin-bottom:.48rem}
  .popup-content.is-revealed .discount-code-box{font-size:1.22rem;padding:.38rem .7rem;margin-bottom:.18rem}
  .popup-content.is-revealed .gift-code-note{font-size:.65rem;margin-bottom:.52rem}
  .popup-content.is-revealed .popup-cta-btn{padding:.66rem 1rem;font-size:.86rem}
  .popup-content.is-revealed .popup-app-section{margin-top:.54rem;padding-top:.48rem}
  .popup-content.is-revealed .popup-app-title{font-size:.69rem;margin-bottom:.34rem}
  .popup-content.is-revealed .popup-app-buttons .app-btn{padding:.4rem .45rem;font-size:.74rem}
  .popup-content.is-revealed .gift-result-footer{margin-top:.48rem}
  .popup-content.is-revealed .gift-tomorrow-line{font-size:.73rem}
  .popup-content.is-revealed .gift-validity-line{font-size:.64rem}
  .popup-content.is-revealed .popup-voucher-link{margin-top:.54rem;padding:.46rem .75rem;font-size:.74rem}
}

#menu{padding-top:6.25rem}@media(min-width:640px){.swiper-wrapper{--per-view:2}#reviews-wrapper .swiper-slide,#gallery-swiper-wrapper .swiper-slide{flex:0 0 calc((100% - 20px)/2);max-width:calc((100% - 20px)/2)}}@media(max-width:767px){header{padding:5.75rem 1rem 10.25rem;height:auto;min-height:100svh}.header-logo{top:.75rem;left:1rem}.header-logo img{height:70px;width:70px;border-radius:15px;padding:6px}.hero-content h1{font-size:clamp(1.85rem,7vw,2.5rem);margin-bottom:.9rem}.hero-content .cta-text{padding:.85rem 1.1rem;font-size:clamp(.9rem,3.6vw,1.05rem)}.hero-app-promo{padding:.8rem .95rem;margin-top:1rem;max-width:350px}.info-banner{bottom:12px;flex-direction:column;align-items:flex-start;gap:.85rem;padding:1rem 1.2rem;border-radius:1.25rem;max-width:460px}.info-banner-item::before{width:2.4rem;height:2.4rem}.info-banner-item.clock::before,.info-banner-item.options::before{width:2.75rem;height:2.75rem}.info-banner-item__text{min-height:2.1rem}.info-banner-item__text .title{margin-bottom:2px;font-size:.92rem}.info-banner-item__text .subtitle{font-size:.94rem;line-height:1.2}.text-content-column{text-align:center}.other-offers-bg-text::before,.other-offers-bg-text::after{font-size:3.5rem}.footer-social-icons{justify-content:center}.footer-app-promo{text-align:center}#menu{padding-top:8.75rem}}@media(max-width:380px){.menu-card{padding:1.5rem 1rem}.menu-card .card-list .item-link{padding:.5rem .75rem;font-size:.9rem}.app-btn{padding:.48rem .65rem;font-size:.8rem}}@media(min-width:768px){.info-banner{bottom:45px;flex-wrap:nowrap;justify-content:space-around}.menu-grid{grid-template-columns:repeat(2,1fr)}.menu-card.span-2{grid-column:span 2/span 2}.footer-grid{grid-template-columns:repeat(3,1fr);align-items:stretch}.footer-bottom{flex-direction:row}.footer-bottom-copyright{text-align:left}.footer-bottom-links{flex-direction:row;gap:1rem}.footer-bottom-links .separator{display:inline}}@media(min-width:768px) and (max-width:1023px){.footer-contact-list,.opening-hours{font-size:.875rem}.footer-app-buttons .app-btn{padding:.48rem .4rem;font-size:.75rem;gap:.3rem}.footer-app-buttons .app-btn::before{width:1rem;height:1rem}}@media(min-width:992px){.two-column-grid{grid-template-columns:repeat(2,1fr)}}@media(min-width:1024px){.delivery-card{grid-template-columns:55fr 45fr;border-radius:44px;padding:2.5rem;gap:2.5rem}.delivery-content{padding:1rem;text-align:left}.delivery-content .section-header-subtitle,.delivery-content .section-title{text-align:left}.delivery-buttons{justify-content:flex-start}.delivery-image-wrapper img{border-radius:28px}#reviews-wrapper{--per-view:3}#gallery-swiper-wrapper{--per-view:4}#reviews-wrapper .swiper-slide{flex:0 0 calc((100% - 40px)/3);max-width:calc((100% - 40px)/3)}#gallery-swiper-wrapper .swiper-slide{flex:0 0 calc((100% - 60px)/4);max-width:calc((100% - 60px)/4)}}@media(min-width:1200px){.menu-grid{grid-template-columns:repeat(3,1fr)}.menu-card.span-2{grid-column:span 1/span 1}}</style></head><body><div id="marketing-popup" class="popup-overlay" role="dialog" aria-modal="true" aria-labelledby="popup-gift-heading"><div class="popup-content" id="popup-content"><button type="button" class="popup-close" id="popup-close" aria-label="Zavřít">×</button><span class="popup-title" id="popup-gift-heading">🎁 Vyzvedni si <span class="accent">svůj dárek</span> 🎁</span><div class="popup-body"><div class="gift-grid" id="gift-grid" aria-label="Výběr z 9 vánočních dárků"></div><div class="gift-result" id="gift-result"><div class="gift-result-inner"><span class="gift-result-badge">🎉 Tvůj dnešní dárek</span><div class="gift-result-name" id="gift-result-name"></div><div class="gift-result-meta" id="gift-result-meta"></div><button type="button" class="discount-code-box" id="gift-code-box" title="Kliknutím zkopíruješ kód"></button><span class="gift-code-note" id="gift-code-note">👆 Kliknutím zkopíruješ kód do košíku</span><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" rel="noopener noreferrer" target="_blank" class="popup-cta-btn" id="gift-order-btn">Vybrat dárek online</a><div class="popup-app-section"><span class="popup-app-title">Vybrat v aplikaci</span><div class="popup-app-buttons"><a href="https://apps.apple.com/us/app/san-marino/id6752399033" target="_blank" rel="noopener noreferrer" class="app-btn">App Store</a><a href="https://play.google.com/store/apps/details?id=cz.speedlo.sanmarinokladno" target="_blank" rel="noopener noreferrer" class="app-btn android">Google Play</a></div></div><div class="gift-result-footer"><span class="gift-tomorrow-line">🔥 Další dárek vyzvedneš zítra!</span><span class="gift-validity-line">Platnost akce: 1.–31. 12. 2026</span></div></div></div></div><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" rel="noopener noreferrer" target="_blank" class="popup-voucher-link">Dárkové vouchery</a></div></div><header><a href="https://www.pizzakladno.cz" class="header-logo"><img alt="Logo Pizzerie San Marino Kladno" src="images/logo-pizzerie-san-marino-kladno.webp" height="279" width="135" decoding="async"></a><div class="hero-slider"><div class="slides"><div class="slide"><img fetchpriority="high" loading="eager" decoding="sync" alt="Detail naší originální pizzy s uzeným masem a špenátem." src="images/pizza-uzene-maso-spenat-vejce-pizzerie-san-marino-kladno.webp" height="1080" width="1920"></div><div class="slide"><img alt="Legendární dvojitý burger 'Jako kráva' se slaninou a hranolky." src="images/burger-jako-krava-kladno-dvojity-se-slaninou-omacka-a-hranolky.webp" loading="lazy" height="1080" width="1920" decoding="async"></div><div class="slide"><img alt="Ukázka našich dobrot s rozvozem po Kladně." src="images/pizzerie-san-marino-kladno-nabidka-jidla.webp" loading="lazy" height="1080" width="1920" decoding="async"></div></div></div><div class="hero-content"><h1>Pizzerie San Marino Kladno</h1><p class="cta-text">🤤 Tvůj hlad nepočká – <span class="nowrap">a my to víme!</span><br>Klik, klik objednej online <span class="nowrap">u stolu,</span> <span class="nowrap">s sebou</span> nebo <span class="nowrap">na rozvoz. 🚀</span></p><div class="animate-lure-pulse buttons"><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" rel="noopener noreferrer" target="_blank" class="button button-red animate-glow">Objednej online</a></div><div class="hero-app-promo"><p class="hero-app-promo-text">📱 Objednej pohodlně z aplikace</p><div class="app-badges"><a href="https://apps.apple.com/us/app/san-marino/id6752399033" target="_blank" rel="noopener noreferrer" class="app-btn">App Store</a><a href="https://play.google.com/store/apps/details?id=cz.speedlo.sanmarinokladno" target="_blank" rel="noopener noreferrer" class="app-btn android">Google Play</a></div></div></div><div class="info-banner"><div class="info-banner-item"><div class="info-banner-item__text"><span class="title">ROZVOZ JÍDLA</span><span class="subtitle" id="rozvoz-time">16:00 - 21:00</span></div></div><div class="info-banner-item clock"><div class="info-banner-item__text"><span class="title">OTEVÍRACÍ DOBA</span><span class="subtitle" id="opening-time-header">16:00 - 21:00</span></div></div><div class="info-banner-item options"><div class="info-banner-item__text"><span class="title">MOŽNOSTI OBJEDNÁNÍ</span><span class="subtitle" id="rezervace-subtitle"><span class="icon-tooltip" role="button" data-title="Osobní odběr" aria-label="Osobní odběr" tabindex="0"></span><span class="icon-tooltip i-car" role="button" data-title="Rozvoz" aria-label="Rozvoz" tabindex="0"></span><span class="icon-tooltip i-qr" role="button" data-title="QR na stole v restauraci" aria-label="QR na stole v restauraci" tabindex="0"></span><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-cart" data-title="Online (Web)" aria-label="Online (Web)"></a><a href="https://apps.apple.com/us/app/san-marino/id6752399033" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-apple" data-title="iOS Aplikace" aria-label="iOS Aplikace"></a><a href="https://play.google.com/store/apps/details?id=cz.speedlo.sanmarinokladno" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-android" data-title="Android Aplikace" aria-label="Android Aplikace"></a></span></div></div></div></header><main><section class="section section-white container" id="menu"><div class="menu-section-header"><p class="section-header-subtitle">TOP výběr</p><h2 class="section-title">Naše nabídka nejlepších dobrot</h2></div><div class="menu-grid"><article class="menu-card"><img alt="Detailní pohled na pizzu se šunkou a zeleninou." src="images/nejoblibenejsi-pizza-sunka-zelenina-san-marino-kladno.webp" loading="lazy" height="958" width="958" class="menu-card-bg-image" decoding="async"><span class="card-badge">🍕 Poctivá klasika z pece</span><h3 class="card-category">Originální pizzy</h3><p class="card-subtitle">Nejoblíbenější pizzy 🍕</p><p class="card-hint">👆 Klikni na pizzu a objednej ji rovnou:</p><div class="card-list"><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36588&productId=396426" target="_blank" rel="noopener noreferrer" class="item-link"><span class="item-name">Velká pizza se šunkou</span><span class="price">191,-</span></a><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36588&productId=396442" target="_blank" rel="noopener noreferrer" class="item-link"><span class="item-name">Velká pizza MIX</span><span class="price">216,-</span></a><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36588&productId=396443" target="_blank" rel="noopener noreferrer" class="item-link"><span class="item-name">Velká pizza havajská s ananasem</span><span class="price">208,-</span></a><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36588&productId=396468" target="_blank" rel="noopener noreferrer" class="item-link"><span class="item-name">Velká pizza sýrová Quattro</span><span class="price">228,-</span></a></div><div class="animate-lure-pulse card-button-wrapper"><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36588" rel="noopener noreferrer" target="_blank" class="button button-red animate-glow">Objednej pizzu</a></div></article><article class="menu-card"><img alt="Burger s batátovými hranolky a omáčkou od Pizzerie San Marino." src="images/burger-s-batatovymi-hranolky-a-omackou-san-marino-kladno.webp" loading="lazy" height="1336" width="1014" class="menu-card-bg-image" decoding="async"><span class="card-badge">🍔 Šťavnatá nálož masa</span><h3 class="card-category">Legendární burgery</h3><p class="card-subtitle">Burgry jako kráva 🍔</p><p class="card-hint">👆 Klikni na burger a objednej ho rovnou:</p><div class="card-list"><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36986&productId=396157" target="_blank" rel="noopener noreferrer" class="item-link"><span class="item-name">Burgr CHEESE</span><span class="price">209,-</span></a><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36571&productId=396185" target="_blank" rel="noopener noreferrer" class="item-link"><span class="item-name">Burgr BBQ s cibulovými kroužky</span><span class="price">249,-</span></a><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36571&productId=396186" target="_blank" rel="noopener noreferrer" class="item-link"><span class="item-name">Burgr BLUE CHEESE</span><span class="price">249,-</span></a><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36986&productId=396159" target="_blank" rel="noopener noreferrer" class="item-link" aria-label="Burgr BACON (pálivé) – 249,-"><span class="item-name spicy">Burgr BACON</span><span class="price">249,-</span></a></div><div class="animate-lure-pulse card-button-wrapper"><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36986" rel="noopener noreferrer" target="_blank" class="button button-red animate-glow">Objednej burger</a></div></article><article class="menu-card span-2"><img alt="Kuřecí stripsy a křídla s omáčkami." src="images/kureci-speciality-wing-it-kladno.webp" loading="lazy" height="1081" width="821" class="menu-card-bg-image" decoding="async"><span class="card-badge">🍗 Křupavý kuřecí hit</span><h3 class="card-category">Kuřecí speciality</h3><p class="card-subtitle">Pro milovníky kuřecího🍗</p><p class="card-hint">👆 Klikni na specialitu a objednej ji rovnou:</p><div class="card-list"><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36552&productId=403850" target="_blank" rel="noopener noreferrer" class="item-link"><span class="item-name">Kuřecí popcorn</span><span class="price">145,-</span></a><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36581&productId=459070" target="_blank" rel="noopener noreferrer" class="item-link"><span class="item-name">Salát s kuřecím popcornem</span><span class="price">149,-</span></a><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36556&productId=396064" target="_blank" rel="noopener noreferrer" class="item-link" aria-label="Burgr Kuřecí BACON (pálivé) – 219,-"><span class="item-name spicy">Burgr Kuřecí BACON</span><span class="price">219,-</span></a><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36551&productId=396022" target="_blank" rel="noopener noreferrer" class="item-link"><span class="item-name">Mix It! COMBO</span><span class="price">399,-</span></a></div><div class="animate-lure-pulse card-button-wrapper"><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36552" rel="noopener noreferrer" target="_blank" class="button button-red animate-glow">Objednej kuřecí</a></div></article></div></section><section class="section bg-green-pattern"><div class="container two-column-grid"><div class="text-content-column"><p class="section-header-subtitle">Naše pizza, náš originál</p><h2 class="section-title">Proč naše pizza s tradicí již od roku 1994?</h2><p class="section-text">Nečekej Itálii, tohle je naše poctivá tradice, díky které patříme mezi TOP 4. pizzerie ve městě! 🏅 Každý kousek je jedinečný, protože ho tvoří vyladěné receptury.</p><ul class="feature-list"><li class="feature-item">Dokonalý tvar a struktura díky pečení ve formách.</li><li class="feature-item">Těsto je nadýchané s křupavým okrajem.</li><li class="feature-item">Zasypaná sýrem, který vytváří zlatavou rozpečenou vrstvu.</li><li class="feature-item">Pořádná porce kvalitních surovin.</li></ul><p class="section-text">Chceš pizzu přesně podle svého gusta? U nás jsi pánem své objednávky ty. Vyber si z našich surovin a vytvoř si pizzu podle svých chutí – víc sýra, extra zelenina, pořádná dávka masa nebo prostě odeber to, co ti nevyhovuje! 🧀🥓🥬 Tady vzniká originál přesně podle tebe.</p><div class="animate-lure-pulse section-button"><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=36589&productId=396537" rel="noopener noreferrer" target="_blank" class="button button-red animate-glow">Vytvoř si vlastní pizzu</a></div></div><div class="image-gallery"><div class="image-gallery-main"><img alt="Ukázka originální pizzy z Pizzerie San Marino Kladno." src="images/pizza-uzene-maso-spenat-vejce-pizzerie-san-marino-kladno.webp" width="600" height="600" loading="lazy" id="gallery-image" decoding="async"><button type="button" aria-label="Předchozí obrázek" class="gallery-button gallery-button-prev" id="gallery-prev"></button><button type="button" aria-label="Následující obrázek" class="gallery-button gallery-button-next" id="gallery-next"></button></div><div class="image-gallery-dots" id="gallery-dots-container"><button type="button" class="gallery-dot active" aria-label="Přejít na obrázek 1"></button><button type="button" class="gallery-dot" aria-label="Přejít na obrázek 2"></button><button type="button" class="gallery-dot" aria-label="Přejít na obrázek 3"></button><button type="button" class="gallery-dot" aria-label="Přejít na obrázek 4"></button><button type="button" class="gallery-dot" aria-label="Přejít na obrázek 5"></button><button type="button" class="gallery-dot" aria-label="Přejít na obrázek 6"></button></div></div></div></section><section class="section section-white container" id="reviews"><div class="social-section-header"><p class="section-header-subtitle">Recenze</p><h2 class="section-title">Co o nás říkají ostatní?</h2></div><div class="reviews-container"><div class="swiper-wrapper" id="reviews-wrapper"><div class="swiper-slide"><img src="images/dokonala-pizza-od-detstvi-kladno-recenze.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: dokonalá pizza od dětství." decoding="async"></div><div class="swiper-slide"><img src="images/exkluzivni-jidlo-kladno-recenze-san-marino.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: exkluzivní jídlo Kladno." decoding="async"></div><div class="swiper-slide"><img src="images/hodnoceni-jidlo-11-z-10-pizzerie-kladno.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: hodnocení jídlo 11 z 10." decoding="async"></div><div class="swiper-slide"><img src="images/hodnoceni-pizzerie-san-marino-kladno-fakt-dobry.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: Pizzerie San Marino Kladno fakt dobrý." decoding="async"></div><div class="swiper-slide"><img src="images/nejlepsi-double-cheese-burger-kladno-recenze.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: nejlepší double cheese burger Kladno." decoding="async"></div><div class="swiper-slide"><img src="images/nejlepsi-pizza-kladno-recenze.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: nejlepší pizza Kladno." decoding="async"></div><div class="swiper-slide"><img src="images/nejlepsi-pizza-srdcovka-kladno-google-recenze.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: nejlepší pizza srdcovka Kladno." decoding="async"></div><div class="swiper-slide"><img src="images/nejlepsi-pizzerie-kladno-recenze.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: nejlepší pizzerie Kladno." decoding="async"></div><div class="swiper-slide"><img src="images/poctivy-burger-cerstve-suroviny-kladno-recenze.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: poctivý burger čerstvé suroviny." decoding="async"></div><div class="swiper-slide"><img src="images/recenze-burger-salat-san-marino-kladno.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: burger a salát San Marino Kladno." decoding="async"></div><div class="swiper-slide"><img src="images/recenze-kureci-speciality-wing-it-kladno-lepsi-nez-kfc.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: kuřecí speciality Wing It Kladno." decoding="async"></div><div class="swiper-slide"><img src="images/recenze-nejlepsi-pizza-v-okoli-kladna.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: nejlepší pizza v okolí Kladna." decoding="async"></div><div class="swiper-slide"><img src="images/recenze-osvedcena-chut-san-marino-kladno.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: osvědčená chuť San Marino Kladno." decoding="async"></div><div class="swiper-slide"><img src="images/recenze-pizzerie-san-marino-kladno-raketa.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: Pizzerie San Marino Kladno raketa." decoding="async"></div><div class="swiper-slide"><img src="images/recenze-super-pizza-prijemna-obsluha-san-marino-kladno.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: super pizza příjemná obsluha." decoding="async"></div><div class="swiper-slide"><img src="images/rychly-rozvoz-nejlepsi-pizza-kladno-recenze.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: rychlý rozvoz nejlepší pizza Kladno." decoding="async"></div><div class="swiper-slide"><img src="images/vyborna-pizza-skvela-obsluha-kladno-recenze.webp" width="600" height="450" loading="lazy" alt="Recenze zákazníka: výborná pizza skvělá obsluha." decoding="async"></div></div><div class="review-swiper-nav"><button type="button" class="review-swiper-button review-swiper-button-prev" aria-label="Předchozí recenze"></button><button type="button" class="review-swiper-button review-swiper-button-next" aria-label="Následující recenze"></button></div></div></section><section class="section container" id="delivery"><div class="delivery-card"><div class="delivery-content"><p class="section-header-subtitle">Rozvoz jídla a objednávky</p><h2 class="section-title">Rozvoz jídla Kladno a okolí</h2><p>Nech vaření na nás! Objednej přes web či appku, nebo naskenuj QR kód přímo u nás na stole. Rozvážíme po celém Kladně a okolí.</p><p>Stačí pár kliknutí a tvé jídlo už je na cestě k tobě!</p><div class="kiosk-badge">🔜 Můžeš se těšit i na samoobslužný kiosek!</div><div class="delivery-buttons"><div class="animate-lure-pulse"><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" rel="noopener noreferrer" target="_blank" class="button button-red animate-glow">Objednej s doručením</a></div></div></div><div class="delivery-image-wrapper"><img alt="Naše rozvozové auto pro rychlý dovoz pizzy a burgerů po Kladně." src="images/pizzerie-san-marino-rozvoz-jidel-kladno-a-okoli.webp" width="800" height="600" loading="lazy" decoding="async"></div></div></section><section class="section bg-green-pattern other-offers-section" id="gallery"><div class="other-offers-bg-text" aria-hidden="true"></div><div class="container"><div class="other-offers-header"><p class="section-header-subtitle">Co nabízíme mimo pizzy?</p><h2 class="section-title">Další speciality, které si zamiluješ</h2></div><div class="gallery-container"><div class="swiper-wrapper" id="gallery-swiper-wrapper"><div class="swiper-slide"><img alt="Čerstvý zeleninový salát s těstovinami a kuřecím masem z Pizzerie San Marino Kladno." src="images/cerstvy-zeleninovy-salat-stestovinami-a-kurecim-masem.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Velikonoční burger speciál na talíři, sezónní nabídka restaurace v Kladně." src="images/velikonocni-burger-special-na-taliri.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Šťavnatý dvojitý cheeseburger se slaninou, hranolky a dipem, specialita z Kladna." src="images/dvojity-cheeseburger-se-slaninou-hranolky-a-dipem.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Křupavé kuřecí stripsy 'Wing It' s omáčkou, oblíbená pochoutka v San Marino Kladno." src="images/wing-it-kureci-stripsy.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Smažená kuřecí křídla a stripsy 'Wing It' s hranolky, rozvoz po Kladně." src="images/smazena-kureci-kridla-a-stripsy-wing-it-kladno.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Barevný míchaný letní drink s ovocem z nabídky Pizzerie San Marino Kladno." src="images/michany-letni-drink.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Smažené sýrové mozzarella tyčky s výběrem omáček a dipů jako předkrm." src="images/syrove-mozzarella-tycky-s-vyberem-omacek-a-dipu.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Gurmánský burger s křupavými batátovými hranolky a domácí omáčkou v Kladně." src="images/burger-s-batatovymi-hranolky-a-omackou-san-marino-kladno.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Kuřecí popcorn 'Wing It' v boxu s hranolky, ideální na cesty i na doma." src="images/wing-it-kureci-popkorn-kladno.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Vysoký double burger se slaninou, čedarem a křupavými bramborovými hranolky." src="images/double-burger-se-slaninou-a-bramborove-hranolky.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Osvěžující letní drink se sirupem Monin, ledem a mátou." src="images/osvezujici-letni-drink-se-sirupem-monin.webp" width="600" height="600" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Legendární dvojitý burger 'Jako Kráva' se slaninou, omáčkou a hranolky z Pizzerie San Marino Kladno." src="images/burger-jako-krava-kladno-dvojity-se-slaninou-omacka-a-hranolky.webp" height="3000" width="2996" loading="lazy" decoding="async"></div><div class="swiper-slide"><img alt="Výběr příloh: zlatavé hranolky, batátové hranolky a cibulové krouzky." src="images/prilohy-hranolky-batatove-bramborove-hranolky-cibulove-krouzky.webp" width="600" height="600" loading="lazy" decoding="async"></div></div><div class="gallery-swiper-nav"><button type="button" class="gallery-swiper-button gallery-swiper-button-prev" aria-label="Předchozí obrázek"></button><button type="button" class="gallery-swiper-button gallery-swiper-button-next" aria-label="Následující obrázek"></button></div></div></div></section></main><footer class="footer container" id="contact"><div class="footer-grid"><div class="footer-column"><h3 class="footer-heading">Provozovatel</h3><div class="footer-info"><p>ALFA plus s.r.o.</p><p>Železničářů 2350, 27201 Kladno</p><p>IČ: 46349154</p><p>DIČ: CZ46349154</p></div></div><div class="footer-column"><h3 class="footer-heading">Otevírací doba</h3><div class="opening-hours" id="opening-hours-source"><div class="day-row" data-day="1"><span class="day-name">Pondělí</span> <span class="hours">ZAVŘENO</span></div><div class="day-row" data-day="2"><span class="day-name">Úterý</span> <span class="hours">ZAVŘENO</span></div><div class="day-row" data-day="3"><span class="day-name">Středa</span> <span class="hours">16:00 - 21:00</span><span class="icon-tooltip" role="button" data-title="Osobní odběr" aria-label="Osobní odběr" tabindex="0"></span><span class="icon-tooltip i-car" role="button" data-title="Rozvoz" aria-label="Rozvoz" tabindex="0"></span><span class="icon-tooltip i-qr" role="button" data-title="QR na stole v restauraci" aria-label="QR na stole v restauraci" tabindex="0"></span><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-cart" data-title="Online (Web)" aria-label="Online (Web)"></a><a href="https://apps.apple.com/us/app/san-marino/id6752399033" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-apple" data-title="iOS Aplikace" aria-label="iOS Aplikace"></a><a href="https://play.google.com/store/apps/details?id=cz.speedlo.sanmarinokladno" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-android" data-title="Android Aplikace" aria-label="Android Aplikace"></a></div><div class="day-row" data-day="4"><span class="day-name">Čtvrtek</span> <span class="hours">16:00 - 21:00</span><span class="icon-tooltip" role="button" data-title="Osobní odběr" aria-label="Osobní odběr" tabindex="0"></span><span class="icon-tooltip i-car" role="button" data-title="Rozvoz" aria-label="Rozvoz" tabindex="0"></span><span class="icon-tooltip i-qr" role="button" data-title="QR na stole v restauraci" aria-label="QR na stole v restauraci" tabindex="0"></span><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-cart" data-title="Online (Web)" aria-label="Online (Web)"></a><a href="https://apps.apple.com/us/app/san-marino/id6752399033" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-apple" data-title="iOS Aplikace" aria-label="iOS Aplikace"></a><a href="https://play.google.com/store/apps/details?id=cz.speedlo.sanmarinokladno" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-android" data-title="Android Aplikace" aria-label="Android Aplikace"></a></div><div class="day-row" data-day="5"><span class="day-name">Pátek</span> <span class="hours">16:00 - 21:00</span><span class="icon-tooltip" role="button" data-title="Osobní odběr" aria-label="Osobní odběr" tabindex="0"></span><span class="icon-tooltip i-car" role="button" data-title="Rozvoz" aria-label="Rozvoz" tabindex="0"></span><span class="icon-tooltip i-qr" role="button" data-title="QR na stole v restauraci" aria-label="QR na stole v restauraci" tabindex="0"></span><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-cart" data-title="Online (Web)" aria-label="Online (Web)"></a><a href="https://apps.apple.com/us/app/san-marino/id6752399033" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-apple" data-title="iOS Aplikace" aria-label="iOS Aplikace"></a><a href="https://play.google.com/store/apps/details?id=cz.speedlo.sanmarinokladno" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-android" data-title="Android Aplikace" aria-label="Android Aplikace"></a></div><div class="day-row" data-day="6"><span class="day-name">Sobota</span> <span class="hours">11:00 - 21:00</span><span class="icon-tooltip" role="button" data-title="Osobní odběr" aria-label="Osobní odběr" tabindex="0"></span><span class="icon-tooltip i-car" role="button" data-title="Rozvoz" aria-label="Rozvoz" tabindex="0"></span><span class="icon-tooltip i-qr" role="button" data-title="QR na stole v restauraci" aria-label="QR na stole v restauraci" tabindex="0"></span><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-cart" data-title="Online (Web)" aria-label="Online (Web)"></a><a href="https://apps.apple.com/us/app/san-marino/id6752399033" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-apple" data-title="iOS Aplikace" aria-label="iOS Aplikace"></a><a href="https://play.google.com/store/apps/details?id=cz.speedlo.sanmarinokladno" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-android" data-title="Android Aplikace" aria-label="Android Aplikace"></a></div><div class="day-row" data-day="0"><span class="day-name">Neděle</span> <span class="hours">11:00 - 21:00</span><span class="icon-tooltip" role="button" data-title="Osobní odběr" aria-label="Osobní odběr" tabindex="0"></span><span class="icon-tooltip i-car" role="button" data-title="Rozvoz" aria-label="Rozvoz" tabindex="0"></span><span class="icon-tooltip i-qr" role="button" data-title="QR na stole v restauraci" aria-label="QR na stole v restauraci" tabindex="0"></span><a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-cart" data-title="Online (Web)" aria-label="Online (Web)"></a><a href="https://apps.apple.com/us/app/san-marino/id6752399033" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-apple" data-title="iOS Aplikace" aria-label="iOS Aplikace"></a><a href="https://play.google.com/store/apps/details?id=cz.speedlo.sanmarinokladno" target="_blank" rel="noopener noreferrer" class="icon-tooltip i-android" data-title="Android Aplikace" aria-label="Android Aplikace"></a></div></div><div class="hours-legend"><span class="l-ico">Osobní odběr</span> <span class="l-ico l-car">Rozvoz</span> <span class="l-ico l-qr">QR na stole v restauraci</span> <a href="https://speedlo.cz/app/sanmarino/kladno/wb/menu?categoryId=41823" target="_blank" rel="noopener noreferrer" class="l-ico l-cart">Online (Web)</a> <a href="https://apps.apple.com/us/app/san-marino/id6752399033" target="_blank" rel="noopener noreferrer" class="l-ico l-apple">App Store</a> <a href="https://play.google.com/store/apps/details?id=cz.speedlo.sanmarinokladno" target="_blank" rel="noopener noreferrer" class="l-ico l-android">Google Play</a></div></div><div class="footer-column"><h3 class="footer-heading">Kontakty</h3><ul class="footer-contact-list"><li class="c-item">Obránců míru 2721, Kladno</li><li><a href="tel:+420604633373" class="c-item c-phone">+420 604 633 373</a></li><li><a href="mailto:sanmarino@pizzakladno.cz" class="c-item c-mail">sanmarino@pizzakladno.cz</a></li><li class="c-item c-card">Zaplatíš u nás hotově, kartou i stravenkami</li></ul><div class="footer-social-icons"><a href="https://www.facebook.com/profile.php?id=100095016576324" rel="noopener noreferrer" target="_blank" class="social-facebook" aria-label="Přejít na Facebook Pizzerie San Marino"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M15.81 7.42h-1.928c-.493 0-.696.347-.696.816v1.23h2.59l-.427 2.735H13.18V20H9.44v-7.799H6.81v-2.735h2.63V7.126c0-2.31 1.29-3.626 3.49-3.626h2.37v2.92z"/></svg></a> <a href="https://www.instagram.com/pizzakladno/" rel="noopener noreferrer" target="_blank" class="social-instagram" aria-label="Přejít na Instagram Pizzerie San Marino"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 0C8.74 0 8.333.015 7.053.072 5.775.132 4.905.333 4.14.63c-.789.306-1.459.717-2.126 1.384S.935 3.35.63 4.14C.333 4.905.131 5.775.072 7.053.012 8.333 0 8.74 0 12s.015 3.667.072 4.947c.06 1.277.261 2.148.558 2.913.306.788.717 1.459 1.384 2.126.667.666 1.336 1.079 2.126 1.384.766.296 1.636.499 2.913.558C8.333 23.988 8.74 24 12 24s3.667-.015 4.947-.072c1.277-.06 2.148-.262 2.913-.558.788-.306 1.459-.718 2.126-1.384.666-.667 1.079-1.335 1.384-2.126.296-.765.499-1.636.558-2.913.06-1.28.072-1.687.072-4.947s-.015-3.667-.072-4.947c-.06-1.277-.262-2.149-.558-2.913-.306-.789-.718-1.459-1.384-2.126C21.314.935 20.644.522 19.86.217 19.094-.083 18.223-.285 16.947-.344 15.667-.405 15.26-.42 12-.42zM12 2.163c3.204 0 3.584.012 4.85.07 1.17.055 1.805.249 2.227.415.562.217.96.477 1.382.896.419.42.679.819.896 1.381.164.422.36 1.057.413 2.227.057 1.266.07 1.646.07 4.85s-.012 3.584-.07 4.85c-.055 1.17-.249 1.805-.413 2.227-.217.562-.477.96-.896 1.382-.42.419-.819.679-1.381-.896-.422.164-1.057.36-2.227-.413-1.266.057-1.646.07-4.85.07s-3.584-.012-4.85-.07c-1.17-.055-1.805-.249-2.227-.413-.562-.217-.96-.477-1.382-.896-.419-.42-.679-.819-.896-1.381-.164-.422-.36-1.057-.413-2.227-.057-1.266-.07-1.646-.07-4.85s.012-3.584.07-4.85c.055-1.17.249 1.805.413 2.227.217-.562.477.96.896-1.382.42-.419.819.679 1.381-.896.422-.164 1.057.36 2.227-.413 1.266-.057 1.646-.07 4.85-.07zM12 6.875A5.125 5.125 0 1012 17.125 5.125 5.125 0 0012 6.875zM12 15a3 3 0 110-6 3 3 0 010 6zM20.965 5.253a1.44 1.44 0 10-2.88 0 1.44 1.44 0 002.88 0z"/></svg></a> <a href="https://www.tiktok.com/@pizzakladno" rel="noopener noreferrer" target="_blank" class="social-tiktok" aria-label="Přejít na TikTok Pizzerie San Marino"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12.525.02c1.31-.02 2.61-.01 3.91-.02.08 1.53.63 3.09 1.75 4.17 1.12 1.11 2.7 1.62 4.24 1.79v4.03c-1.44-.05-2.89-.35-4.2-.97-.57-.26-1.1-.59-1.62-.93-.01 2.92.01 5.84-.02 8.75-.08 1.4-.54 2.79-1.35 3.94-1.31 1.92-3.58 3.17-5.91 3.21-1.43.08-2.86-.31-4.08-1.03-2.02-1.19-3.44-3.37-3.65-5.71-.02-.5-.03-1-.01-1.49.18-1.9 1.12-3.72 2.58-4.96 1.66-1.44 3.98-2.13 6.15-1.72.02 1.48-.04 2.96-.04 4.44-.99-.32-2.15-.23-3.02.37-.63.41-1.11 1.04-1.36 1.75-.21.51-.15 1.07-.14 1.61.24 1.64 1.82 3.02 3.5 2.87 1.12-.01 2.19-.66 2.77-1.61.19-.33.4-.67.41-1.06.1-1.79.06-3.57.07-5.36.01-4.03-.01-8.05.02-12.07z"/></svg></a></div><div class="footer-app-promo"><p>📱 Stáhni si aplikaci a měj své oblíbené dobroty vždy po ruce.</p><div class="footer-app-buttons"><a href="https://apps.apple.com/us/app/san-marino/id6752399033" target="_blank" rel="noopener noreferrer" class="app-btn">App Store</a><a href="https://play.google.com/store/apps/details?id=cz.speedlo.sanmarinokladno" target="_blank" rel="noopener noreferrer" class="app-btn android">Google Play</a></div></div></div></div><hr class="footer-divider"><div class="footer-bottom"><div class="footer-bottom-copyright"><p>© 2026 Pizzerie San Marino. Všechna práva vyhrazena.</p><p>Tento web upekla Lenka Lážnovská</p></div><div class="footer-bottom-links"><a href="obchodni-podminky-pizzerie-san-marino-kladno.pdf" rel="noopener noreferrer" target="_blank">Obchodní podmínky</a> <span class="separator">|</span> <a href="ochrana-osobnich-udaju-gdpr-pizzerie-san-marino-kladno.pdf" rel="noopener noreferrer" target="_blank">Ochrana tvých osobních údajů</a> <span class="separator">|</span> <a href="images/seznam-alergenu-pizzerie-san-marino-kladno.webp" rel="noopener noreferrer" target="_blank">Alergeny</a></div></div></footer><script>document.addEventListener("DOMContentLoaded",()=>{"use strict";const today=new Date().getDay();const sourceContainer=document.getElementById('opening-hours-source');const dayRow=sourceContainer?sourceContainer.querySelector(`.day-row[data-day="${today}"]`):null;const hoursEl=dayRow?dayRow.querySelector('.hours'):null;const hoursText=hoursEl?hoursEl.firstChild.nodeValue.trim():'';const rozvozTimeEl=document.getElementById('rozvoz-time');const openingTimeHeaderEl=document.getElementById('opening-time-header');const rezervaceSubtitle=document.getElementById('rezervace-subtitle');const popup=document.getElementById('marketing-popup');const popupContent=document.getElementById('popup-content');const closePopupBtn=document.getElementById('popup-close');const giftGrid=document.getElementById('gift-grid');const giftResult=document.getElementById('gift-result');const giftResultName=document.getElementById('gift-result-name');const giftResultMeta=document.getElementById('gift-result-meta');const giftCodeBox=document.getElementById('gift-code-box');const giftCodeNote=document.getElementById('gift-code-note');const giftOrderBtn=document.getElementById('gift-order-btn');const slidesEl=document.querySelector(".slides");const galleryImg=document.getElementById("gallery-image"),prevBtn=document.getElementById("gallery-prev"),nextBtn=document.getElementById("gallery-next"),dotsCont=document.getElementById("gallery-dots-container");const reviewsWrapper=document.getElementById("reviews-wrapper"),gallerySwiperWrapper=document.getElementById("gallery-swiper-wrapper");if(dayRow){dayRow.classList.add("active-day");if(rozvozTimeEl)rozvozTimeEl.textContent=hoursText;if(openingTimeHeaderEl)openingTimeHeaderEl.textContent=hoursText;if(rezervaceSubtitle&&hoursText.toUpperCase()==='ZAVŘENO'){rezervaceSubtitle.textContent='ZAVŘENO';rezervaceSubtitle.style.fontWeight='700';}}

/* === VÁNOČNÍ DÁRKY 3×3 — KÓDY, VÁHY A LIMITY POČTU KÓDŮ (PROSINEC 2026) === */
const VYCERPANE_KODY=[];
const GIFT_REWARDS=[
  {name:"10 % sleva na objednávku",short:"10 % sleva",emoji:"🏷️",min:"300 Kč",code:"XMAS10K4P",weight:14,limit:null,type:"promo",tier:"common"},
  {name:"Nealko nápoj 0,33 l",short:"Nealko nápoj",emoji:"🥤",min:"300 Kč",code:"PLECH7M2",weight:12,limit:120,type:"item",tier:"common"},
  {name:"Hranolky (Skin On)",short:"Hranolky Skin On",emoji:"🍟",min:"300 Kč",code:"HRAN9R5",weight:10,limit:100,type:"item",tier:"common"},
  {name:"Tiramisu",short:"Tiramisu",emoji:"🍰",min:"300 Kč",code:"TIRA3B8",weight:9,limit:90,type:"item",tier:"common"},
  {name:"Limonáda MONIN 0,5 l",short:"Limonáda MONIN",emoji:"🥤",min:"400 Kč",code:"MONIN5V1",weight:7.5,limit:75,type:"item",tier:"popular"},
  {name:"Sýrové mini donuty",short:"Sýrové donuty",emoji:"🧀",min:"400 Kč",code:"DONUT8T4",weight:7,limit:70,type:"item",tier:"popular"},
  {name:"Sýrové nacho trojúhelníčky",short:"Sýrové nachos",emoji:"🔺",min:"400 Kč",code:"NACHO2H9",weight:6.5,limit:65,type:"item",tier:"popular"},
  {name:"Cheddarové nugetky s jalapeño",short:"Jalapeño nugetky",emoji:"🌶️",min:"400 Kč",code:"JALA6C3",weight:6,limit:60,type:"item",tier:"popular"},
  {name:"Batátové hranolky",short:"Batátové hranolky",emoji:"🍠",min:"400 Kč",code:"BATAT4N7",weight:5.5,limit:55,type:"item",tier:"popular"},
  {name:"Cibulové kroužky",short:"Cibulové kroužky",emoji:"🧅",min:"400 Kč",code:"KROUZ9L2",weight:5,limit:50,type:"item",tier:"popular"},
  {name:"15 % sleva na objednávku",short:"15 % sleva",emoji:"🎉",min:"500 Kč",code:"XMAS15P9D",weight:4,limit:40,type:"promo",tier:"rare"},
  {name:"Klasické čedarové hranolky",short:"Čedarové hranolky",emoji:"🧀",min:"500 Kč",code:"CEDAR7F3",weight:3.5,limit:35,type:"item",tier:"rare"},
  {name:"20 % sleva na objednávku",short:"20 % sleva",emoji:"🎁",min:"500 Kč",code:"XMAS20H6T",weight:2.5,limit:25,type:"promo",tier:"rare"},
  {name:"25 % sleva na objednávku",short:"25 % sleva",emoji:"🔥",min:"500 Kč",code:"XMAS25R4Q",weight:1.5,limit:15,type:"promo",tier:"rare"},
  {name:"Doprava zdarma",short:"Doprava zdarma",emoji:"🚗",min:"500 Kč",code:"DOVOZ8W6",weight:1,limit:10,type:"promo",tier:"rare"},
  {name:"Naše „Mac & Cheese“",short:"Mac & Cheese",emoji:"🧀",min:"600 Kč",code:"MAC3K9",weight:1,limit:10,type:"item",tier:"top"},
  {name:"Marinovaná křídla",short:"Marinovaná křídla",emoji:"🍗",min:"600 Kč",code:"KRIDLA6V4",weight:1,limit:10,type:"item",tier:"top"},
  {name:"Kuřecí popcorn",short:"Kuřecí popcorn",emoji:"🍗",min:"600 Kč",code:"POPC8N2",weight:1,limit:10,type:"item",tier:"top"},
  {name:"Obalovaná křídla HOT",short:"Křídla HOT",emoji:"🔥",min:"600 Kč",code:"HOTK4R7",weight:0.5,limit:5,type:"item",tier:"top"},
  {name:"Kuřecí stripsy",short:"Kuřecí stripsy",emoji:"🍗",min:"600 Kč",code:"STRIPSY5B3",weight:0.5,limit:5,type:"item",tier:"top"},
  {name:"Zapečené hranolky KAPSALON",short:"KAPSALON",emoji:"🍟",min:"600 Kč",code:"KAPSA9T1",weight:0.5,limit:5,type:"item",tier:"top"},
  {name:"30 % sleva na objednávku",short:"30 % sleva",emoji:"💎",min:"600 Kč",code:"XMAS30Z2W",weight:0.5,limit:5,type:"promo",tier:"top"}
];

const STORAGE_KEY="sanMarinoXmasGift_2026_v11";
const COOKIE_NAME="sm_xmas_gift_2026_v11";
const getTodayKey=()=>{const d=new Date();return `${d.getFullYear()}-${String(d.getMonth()+1).padStart(2,"0")}-${String(d.getDate()).padStart(2,"0")}`;};
const getCookie=name=>{const match=document.cookie.match(new RegExp("(?:^|; )"+name+"=([^;]*)"));return match?decodeURIComponent(match[1]):null;};
const setCookieUntilMidnight=(name,val)=>{const end=new Date();end.setHours(23,59,59,999);document.cookie=`${name}=${encodeURIComponent(val)}; expires=${end.toUTCString()}; path=/; SameSite=Lax`;};
const isValidDailyState=(parsed,todayKey)=>Boolean(parsed&&parsed.date===todayKey&&typeof parsed.clickedIndex==="number"&&parsed.wonCode&&Array.isArray(parsed.decoys)&&parsed.decoys.length===8);
const loadDailyState=()=>{
  const todayKey=getTodayKey();
  const rawSources=[];
  try{const ls=localStorage.getItem(STORAGE_KEY);if(ls)rawSources.push(ls);}catch(e){}
  const ck=getCookie(COOKIE_NAME);if(ck)rawSources.push(ck);
  for(const raw of rawSources){
    try{
      const parsed=JSON.parse(raw);
      if(isValidDailyState(parsed,todayKey))return parsed;
    }catch(e){}
  }
  return null;
};
const saveDailyState=state=>{
  const serialized=JSON.stringify(state);
  try{localStorage.setItem(STORAGE_KEY,serialized);}catch(e){}
  setCookieUntilMidnight(COOKIE_NAME,serialized);
};
const getAvailableRewards=()=>{
  const exhaustedSet=new Set(VYCERPANE_KODY.map(c=>String(c).trim().toUpperCase()));
  const pool=GIFT_REWARDS.filter(r=>!exhaustedSet.has(r.code.toUpperCase())&&(r.limit===null||r.limit>0));
  return pool.length?pool:[GIFT_REWARDS[0]];
};
const pickWeightedReward=pool=>{
  const activePool=pool.length?pool:[GIFT_REWARDS[0]];
  const total=activePool.reduce((acc,r)=>acc+r.weight,0);
  let rnd=Math.random()*total;
  for(const r of activePool){
    rnd-=r.weight;
    if(rnd<=0)return r;
  }
  return activePool[0];
};
const shuffle=arr=>{
  const a=arr.slice();
  for(let i=a.length-1;i>0;i--){
    const j=Math.floor(Math.random()*(i+1));
    [a[i],a[j]]=[a[j],a[i]];
  }
  return a;
};
const buildDecoys=(wonReward,pool)=>{
  const others=pool.filter(r=>r.code!==wonReward.code);
  const tops=shuffle(others.filter(r=>r.tier==="top")).slice(0,3);
  const rares=shuffle(others.filter(r=>r.tier==="rare")).slice(0,2);
  const usedCodes=new Set([...tops,...rares].map(r=>r.code));
  const rest=shuffle(others.filter(r=>!usedCodes.has(r.code))).slice(0,3);
  const picked=[...tops,...rares,...rest];
  const fallbackPool=others.length?others:[wonReward];
  let idx=0;
  while(picked.length<8){
    picked.push(fallbackPool[idx%fallbackPool.length]);
    idx++;
  }
  return shuffle(picked.slice(0,8)).map(r=>r.code);
};
const findRewardByCode=code=>GIFT_REWARDS.find(r=>r.code===code)||GIFT_REWARDS[0];
const canUseServerApi=()=>window.location.protocol==="http:"||window.location.protocol==="https:";

const drawFromServer=async clickedIndex=>{
  if(!canUseServerApi())return null;
  try{
    const res=await fetch("?gift_api=draw",{
      method:"POST",
      headers:{"Content-Type":"application/json"},
      body:JSON.stringify({clickedIndex})
    });
    const ct=res.headers.get("content-type")||"";
    if(!res.ok||!ct.includes("application/json"))return null;
    const data=await res.json();
    if(data&&data.ok&&data.state&&isValidDailyState(data.state,data.state.date)){
      return data.state;
    }
  }catch(e){}
  return null;
};

const syncStatusFromServer=async()=>{
  if(!canUseServerApi())return null;
  try{
    const res=await fetch("?gift_api=status",{cache:"no-store"});
    const ct=res.headers.get("content-type")||"";
    if(!res.ok||!ct.includes("application/json"))return null;
    const data=await res.json();
    if(data&&data.ok&&data.state&&isValidDailyState(data.state,data.state.date)){
      return data.state;
    }
  }catch(e){}
  return null;
};

let activeCode="";
let copyResetTimer=null;
let isDrawing=false;

const copyActiveCode=showFeedback=>{
  if(!activeCode)return;
  if(navigator.clipboard)navigator.clipboard.writeText(activeCode).catch(()=>{});
  if(!showFeedback||!giftCodeBox)return;
  giftCodeBox.classList.add("copied");
  giftCodeBox.textContent="✓ Zkopírováno!";
  if(giftCodeNote)giftCodeNote.textContent="✅ Kód máš ve schránce — vlož ho v košíku";
  if(copyResetTimer)clearTimeout(copyResetTimer);
  copyResetTimer=setTimeout(()=>{
    giftCodeBox.classList.remove("copied");
    giftCodeBox.textContent=activeCode;
    if(giftCodeNote)giftCodeNote.textContent="👆 Kliknutím zkopíruješ kód do košíku";
  },1800);
};

const renderResultPanel=reward=>{
  if(!giftResult||!giftResultName||!giftResultMeta||!giftCodeBox)return;
  activeCode=reward.code;
  giftResultName.textContent=`${reward.emoji} ${reward.name}`;
  giftResultName.classList.toggle("is-long",reward.name.length>22);
  giftResultMeta.textContent=reward.type==="item"
    ? `K objednávce od ${reward.min} • Zadej kód v košíku`
    : `Platí od ${reward.min} • Zadej kód v košíku`;
  giftCodeBox.textContent=reward.code;
  giftCodeBox.classList.remove("copied");
  if(giftCodeNote)giftCodeNote.textContent="👆 Kliknutím zkopíruješ kód do košíku";
  giftResult.classList.add("visible");
  if(popupContent)popupContent.classList.add("is-revealed");
};

const renderGiftGrid=savedState=>{
  if(!giftGrid)return;
  giftGrid.textContent="";
  if(savedState){
    const wonReward=findRewardByCode(savedState.wonCode);
    let decoyIdx=0;
    for(let i=0;i<9;i++){
      const tile=document.createElement("div");
      if(i===savedState.clickedIndex){
        tile.className="gift-tile opened";
        const tag=document.createElement("span");
        tag.className="gift-win-tag";
        tag.textContent="TVÁ VÝHRA";
        const em=document.createElement("span");
        em.className="gift-emoji";
        em.textContent=wonReward.emoji;
        const lbl=document.createElement("span");
        lbl.className="gift-label";
        lbl.textContent=wonReward.short;
        tile.append(tag,em,lbl);
      }else{
        const decoy=findRewardByCode(savedState.decoys[decoyIdx++]);
        tile.className="gift-tile locked"+(decoy.tier==="top"||decoy.tier==="rare"?" is-top":"");
        const lock=document.createElement("span");
        lock.className="gift-lock";
        lock.textContent="🔒";
        const em=document.createElement("span");
        em.className="gift-emoji";
        em.textContent=decoy.emoji;
        const lbl=document.createElement("span");
        lbl.className="gift-label";
        lbl.textContent=decoy.short;
        tile.append(lock,em,lbl);
      }
      giftGrid.appendChild(tile);
    }
    renderResultPanel(wonReward);
    return;
  }
  if(popupContent)popupContent.classList.remove("is-revealed");
  for(let i=0;i<9;i++){
    const btn=document.createElement("button");
    btn.type="button";
    btn.className="gift-tile closed";
    btn.setAttribute("aria-label",`Rozbalit vánoční dárek číslo ${i+1}`);
    const shine=document.createElement("span");
    shine.className="gift-shine";
    const art=document.createElement("span");
    art.className="gift-art";
    art.setAttribute("aria-hidden","true");
    const tap=document.createElement("span");
    tap.className="gift-tap";
    const hand=document.createElement("span");
    hand.className="gift-hand";
    hand.setAttribute("aria-hidden","true");
    hand.textContent="👆";
    tap.append(hand,document.createTextNode(" Rozbalit"));
    btn.append(shine,art,tap);
    btn.addEventListener("click",async()=>{
      if(isDrawing||loadDailyState())return;
      isDrawing=true;
      giftGrid.querySelectorAll("button").forEach(b=>{b.disabled=true;});
      let newState=await drawFromServer(i);
      if(!newState){
        const pool=getAvailableRewards();
        const won=pickWeightedReward(pool);
        newState={date:getTodayKey(),clickedIndex:i,wonCode:won.code,decoys:buildDecoys(won,pool)};
      }
      saveDailyState(newState);
      isDrawing=false;
      renderGiftGrid(newState);
    });
    giftGrid.appendChild(btn);
  }
};

const existingDailyState=loadDailyState();
renderGiftGrid(existingDailyState);
if(!existingDailyState){
  syncStatusFromServer().then(serverState=>{
    if(serverState){
      saveDailyState(serverState);
      renderGiftGrid(serverState);
    }
  });
}

const openPopup=()=>{
  if(popup)popup.classList.add("active");
};
const closePopup=()=>{
  if(popup)popup.classList.remove("active");
  try{sessionStorage.setItem("sanMarinoPromoPopupClosed_2026_v11","true");}catch(e){}
};

if(!sessionStorage.getItem("sanMarinoPromoPopupClosed_2026_v11")){
  setTimeout(openPopup,900);
}
if(closePopupBtn&&popup){
  closePopupBtn.addEventListener("click",closePopup);
  popup.addEventListener("click",e=>{if(e.target===popup)closePopup();});
}
if(giftCodeBox){
  giftCodeBox.addEventListener("click",()=>copyActiveCode(true));
}
if(giftOrderBtn){
  giftOrderBtn.addEventListener("click",()=>copyActiveCode(false));
}

if(slidesEl){const slidesCount=slidesEl.children.length;let n=0;if(slidesCount>0)setInterval(()=>{n=(n+1)%slidesCount;slidesEl.style.transform=`translateX(-${100*n}%)`;},5000);}const galleryData={currentIndex:0,images:["images/pizza-uzene-maso-spenat-vejce-pizzerie-san-marino-kladno.webp","images/nejoblibenejsi-pizza-sunka-zelenina-san-marino-kladno.webp","images/oblibena-pizza-havaj-s-ananasem-a-sunkou-servirovana-na-taliri-v-prijemnem-prostredi-pizzerie-san-marino-kladno.webp","images/detske-menu-v-pizzerii-san-marino-kladno-mala-pizza-pro-deti-se-syrem-a-zeleninou-a-zampiony-podavana-s-oblibenym-kinder-vajickem-jako-prekvapenim.webp","images/dve-cerstve-upecene-pizzy-v-krabicich-pripravene-na-rozvoz-vlevo-pizza-se-slaninou-vpravo-syrova-pizza-s-nivou-hermelinem-a-olivami.webp","images/pizza-s-brokolici-testovinami-a-vejcem-san-marino-kladno.webp"]};if(galleryImg&&prevBtn&&nextBtn&&dotsCont){const dots=dotsCont.querySelectorAll(".gallery-dot");const updateGallery=()=>{galleryImg.src=galleryData.images[galleryData.currentIndex];dots.forEach((e,n)=>{e.classList.toggle("active",n===galleryData.currentIndex);});};dots.forEach((btn,n)=>{btn.addEventListener("click",()=>{galleryData.currentIndex=n;updateGallery();});});prevBtn.addEventListener("click",()=>{galleryData.currentIndex=(galleryData.currentIndex-1+galleryData.images.length)%galleryData.images.length;updateGallery();});nextBtn.addEventListener("click",()=>{galleryData.currentIndex=(galleryData.currentIndex+1)%galleryData.images.length;updateGallery();});}const mqDesktop=window.matchMedia("(min-width: 1024px)"),mqTablet=window.matchMedia("(min-width: 640px)");const initCarousel=(wrapper,prevSel,nextSel,delay,desktopCount)=>{const prev=document.querySelector(prevSel),next=document.querySelector(nextSel);if(!wrapper)return;const total=wrapper.children.length;if(!total)return;let idx=0,startX=0;const getPerView=()=>mqDesktop.matches?desktopCount:mqTablet.matches?2:1;const step=dir=>{const maxIdx=Math.max(0,total-getPerView());idx=idx+dir>maxIdx?0:idx+dir<0?maxIdx:idx+dir;wrapper.style.setProperty('--idx',String(idx));};if(prev)prev.addEventListener("click",()=>step(-1));if(next)next.addEventListener("click",()=>step(1));wrapper.addEventListener("touchstart",e=>{startX=e.touches[0].clientX;},{passive:true});wrapper.addEventListener("touchend",e=>{const diff=startX-e.changedTouches[0].clientX;if(Math.abs(diff)>40)step(diff>0?1:-1);},{passive:true});setInterval(()=>step(1),delay);};initCarousel(reviewsWrapper,".review-swiper-button-prev",".review-swiper-button-next",5000,3);initCarousel(gallerySwiperWrapper,".gallery-swiper-button-prev",".gallery-swiper-button-next",4000,4);document.addEventListener('click',e=>{const tooltip=e.target.closest('.icon-tooltip');document.querySelectorAll('.icon-tooltip').forEach(t=>{if(t!==tooltip)t.classList.remove('active-tooltip');});if(tooltip){tooltip.classList.toggle('active-tooltip');e.stopPropagation();}});document.addEventListener('keydown',e=>{if((e.key==='Enter'||e.key===' ')&&e.target.classList.contains('icon-tooltip')){if(!e.target.hasAttribute('href')){e.preventDefault();e.target.classList.toggle('active-tooltip');}}});});</script></body></html>
