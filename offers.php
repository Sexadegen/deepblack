<?php
// Returns the current highest OpenSea offer per token as JSON, cached for 5 minutes.
header('Content-Type: application/json');
header('Cache-Control: no-store');

const CONTRACT = '0xd70f41dd5875eee7fa9dd8048567bc932124a8d2';
const SLUG = 'bitairt';
const TTL = 300;
$key = require __DIR__ . '/config.php';
$cache = is_writable(__DIR__) ? __DIR__ . '/offers-cache.json'
                              : sys_get_temp_dir() . '/deepblack-offers.json';

function serve($file) { readfile($file); exit; }
if (is_file($cache) && time() - filemtime($cache) < TTL) serve($cache);

// After a failed fetch, wait a minute before trying OpenSea again.
$failed = $cache . '.failed';
$backoff = is_file($failed) && time() - filemtime($failed) < 60;

function get($url, $key) {
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ["X-API-KEY: $key", 'Accept: application/json']]);
        $body = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $retry = (int)curl_getinfo($c, CURLINFO_RETRY_AFTER);
        if ($body !== false && $code === 200) {
            $json = json_decode($body, true);
            if (!is_array($json)) throw new Exception('OpenSea returned invalid JSON');
            return $json;
        }
        if ($code === 429) {
            sleep(max(1, min(30, $retry ?: 2)));
            continue;
        }
        throw new Exception("OpenSea returned $code");
    }
    throw new Exception('OpenSea returned 429');
}

function pages($base, $key) {
    $next = '';
    $pages = 0;
    $rows = [];
    do {
        $url = $base . (str_contains($base, '?') ? '&' : '?') . 'limit=200'
             . ($next ? '&next=' . urlencode($next) : '');
        $body = get($url, $key);
        foreach ($body['offers'] ?? [] as $offer) $rows[] = $offer;
        $next = $body['next'] ?? '';
        $pages++;
        if ($pages > 40) throw new Exception('OpenSea pagination did not finish');
    } while ($next);
    return $rows;
}

function nft_consideration($offer) {
    $items = $offer['protocol_data']['parameters']['consideration'] ?? [];
    foreach ($items as $item) {
        if ((int)($item['itemType'] ?? 0) >= 2) return $item;
    }
    return null;
}

function offer_amount($offer) {
    $price = $offer['price_per_item'] ?? $offer['price'] ?? null;
    if (!$price || !isset($price['value'], $price['decimals'])) return null;
    return [(float)$price['value'] / pow(10, (int)$price['decimals']), $price['currency'] ?? 'ETH'];
}

function ethish($currency) {
    return in_array($currency, ['ETH', 'WETH'], true);
}

function better_offer($cand, $cur) {
    if (!$cur) return true;
    $cEth = ethish($cand['currency']);
    $oEth = ethish($cur['currency']);
    if ($cEth && $oEth) return $cand['price'] > $cur['price'];
    if ($cEth && !$oEth) return true;
    if (!$cEth && $oEth) return false;
    if ($cand['currency'] === $cur['currency']) return $cand['price'] > $cur['price'];
    return false;
}

function consider(&$best, $id, $cand) {
    if (!isset($best[$id]) || better_offer($cand, $best[$id])) $best[$id] = $cand;
}

function token_traits($token) {
    $traits = [];
    foreach ($token['t'] ?? [] as $pair) {
        if (!isset($pair[0])) continue;
        $traits[(string)$pair[0]] = $pair[1] ?? null;
    }
    return $traits;
}

function trait_matches($token, $criteria) {
    $have = token_traits($token);
    foreach ($criteria['traits'] ?? [] as $trait) {
        $type = (string)($trait['type'] ?? $trait['trait_type'] ?? '');
        if ($type === '' || !array_key_exists($type, $have)) return false;
        if (isset($trait['value']) && (string)$have[$type] !== (string)$trait['value']
            && (string)(float)$have[$type] !== (string)(float)$trait['value']) return false;
    }
    if (!empty($criteria['trait']) && is_array($criteria['trait'])) {
        $trait = $criteria['trait'];
        $type = (string)($trait['type'] ?? $trait['traitType'] ?? '');
        if ($type === '' || !array_key_exists($type, $have)) return false;
        if (isset($trait['value']) && (string)$have[$type] !== (string)$trait['value']
            && (string)(float)$have[$type] !== (string)(float)$trait['value']) return false;
    }
    foreach ($criteria['numeric_traits'] ?? $criteria['numericTraits'] ?? [] as $trait) {
        $type = (string)($trait['type'] ?? '');
        if ($type === '' || !isset($have[$type]) || !is_numeric($have[$type])) return false;
        $value = (float)$have[$type];
        if (isset($trait['min']) && $trait['min'] !== null && $value < (float)$trait['min']) return false;
        if (isset($trait['max']) && $trait['max'] !== null && $value > (float)$trait['max']) return false;
    }
    return true;
}

try {
    if ($backoff) throw new Exception('Recent OpenSea request failed, retrying shortly');

    $tokens = [];
    $data = json_decode(file_get_contents(__DIR__ . '/data.json'), true);
    foreach ($data['tokens'] ?? [] as $token) $tokens[(string)$token['id']] = $token;
    if (!$tokens) throw new Exception('data.json has no tokens');

    $now = time();
    $best = [];
    $collection = [];
    $traits = [];

    foreach (pages('https://api.opensea.io/api/v2/offers/collection/' . SLUG . '/all', $key) as $offer) {
        if (($offer['status'] ?? 'ACTIVE') !== 'ACTIVE') continue;
        if (isset($offer['remaining_quantity']) && (int)$offer['remaining_quantity'] <= 0) continue;
        $params = $offer['protocol_data']['parameters'] ?? [];
        $ends = (int)($params['endTime'] ?? 0);
        if ($ends && $ends <= $now) continue;
        $item = nft_consideration($offer);
        if (!$item || strtolower($item['token'] ?? '') !== CONTRACT) continue;
        $amount = offer_amount($offer);
        if (!$amount) continue;
        [$price, $currency] = $amount;
        $criteria = $offer['criteria'] ?? null;
        $assetId = $offer['asset']['identifier'] ?? null;
        $itemType = (int)($item['itemType'] ?? 0);
        $cand = ['price' => $price, 'currency' => $currency, 'ends' => $ends];

        $traitCriteria = is_array($criteria) && (
            !empty($criteria['traits']) || !empty($criteria['trait'])
            || !empty($criteria['numeric_traits']) || !empty($criteria['numericTraits'])
        );
        if ($traitCriteria) {
            $cand['kind'] = 'trait';
            $traits[] = [$cand, $criteria];
            continue;
        }

        $encoded = is_array($criteria) ? (string)($criteria['encoded_token_ids'] ?? '') : '';
        $collectionOffer = $itemType === 4 || $encoded === '*'
            || (is_array($criteria) && ($assetId === null || $assetId === ''));
        if ($collectionOffer) {
            // Collection offers with a token subset we cannot expand are skipped.
            if ($encoded !== '' && $encoded !== '*') continue;
            $cand['kind'] = 'collection';
            $collection[] = $cand;
            continue;
        }

        $id = $assetId !== null && $assetId !== '' ? (string)$assetId : (string)($item['identifierOrCriteria'] ?? '');
        if ($id === '' || !isset($tokens[$id])) continue;
        $cand['kind'] = 'item';
        consider($best, $id, $cand);
    }

    foreach ($collection as $cand) {
        foreach ($tokens as $id => $token) consider($best, (string)$id, $cand);
    }
    foreach ($traits as [$cand, $criteria]) {
        foreach ($tokens as $id => $token) {
            if (trait_matches($token, $criteria)) consider($best, (string)$id, $cand);
        }
    }

    $json = json_encode(['updated' => gmdate('c'), 'offers' => (object)$best]);
    file_put_contents($cache, $json, LOCK_EX);
    @unlink($failed);
    echo $json;
} catch (Exception $e) {
    if (!$backoff) @touch($failed);
    if (is_file($cache)) serve($cache);   // old data; the page marks it stale
    http_response_code(502);
    echo json_encode(['error' => $e->getMessage()]);
}
