<?php
// Builds owners.json for the market page: current DeepBlack holders, names, and token ids.
// CLI:  php owners.php              write owners.json in this folder
//       php owners.php --download   write owners.json and also print it
// HTTP: generates the file and downloads it as owners.json
// Reads the OpenSea key from config.php the same way listings.php does. The key is never written into the JSON.

const CONTRACT = '0xd70f41dd5875eee7fa9dd8048567bc932124a8d2';
const SLUG = 'bitairt';
const FILE = __DIR__ . '/owners.json';
const BATCH = 6;

$cli = PHP_SAPI === 'cli';
$printJson = $cli && in_array('--download', $argv ?? [], true);

if (!$cli) {
    header('Cache-Control: no-store');
}

set_time_limit(0);

function fail($message, $cli) {
    if ($cli) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
    http_response_code(502);
    header('Content-Type: application/json');
    echo json_encode(['error' => $message]);
    exit;
}

function curl_handle($url, $key) {
    $c = curl_init($url);
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ["X-API-KEY: $key", 'Accept: application/json'],
    ]);
    return $c;
}

function decode_response($body, $code) {
    if ($body !== false && $code === 200) {
        $json = json_decode($body, true);
        if (!is_array($json)) throw new Exception('OpenSea returned invalid JSON');
        return $json;
    }
    if ($code === 404) return null;
    return false;
}

function get($url, $key) {
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $c = curl_handle($url, $key);
        $body = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $retry = (int)curl_getinfo($c, CURLINFO_RETRY_AFTER);
        $decoded = decode_response($body, $code);
        if ($decoded !== false) return $decoded;
        if ($code === 429 || $code >= 500 || $body === false) {
            sleep(max(1, min(30, $retry ?: (1 + $attempt))));
            continue;
        }
        throw new Exception("OpenSea returned $code");
    }
    throw new Exception('OpenSea request failed after retries');
}

function get_many($urls, $key) {
    $pending = $urls;
    $out = [];
    for ($attempt = 0; $attempt < 6 && $pending; $attempt++) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($pending as $id => $url) {
            $handles[$id] = curl_handle($url, $key);
            curl_multi_add_handle($mh, $handles[$id]);
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 1.0);
        } while ($running && $status === CURLM_OK);

        $retry = [];
        $wait = 1 + $attempt;
        foreach ($handles as $id => $c) {
            $body = curl_multi_getcontent($c);
            $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
            $after = (int)curl_getinfo($c, CURLINFO_RETRY_AFTER);
            curl_multi_remove_handle($mh, $c);
            $decoded = decode_response($body, $code);
            if ($decoded !== false) {
                $out[$id] = $decoded;
                continue;
            }
            if ($code === 429 || $code >= 500 || $body === false || $body === null) {
                $retry[$id] = $pending[$id];
                $wait = max($wait, $after ?: 0);
                continue;
            }
            curl_multi_close($mh);
            throw new Exception("OpenSea returned $code");
        }
        curl_multi_close($mh);
        $pending = $retry;
        if ($pending) sleep(max(1, min(30, $wait)));
    }
    if ($pending) throw new Exception('OpenSea request failed after retries');
    return $out;
}

function short_address($address) {
    $address = strtolower($address);
    return substr($address, 0, 6) . '…' . substr($address, -4);
}

function owner_label($account, $address) {
    if (is_array($account)) {
        foreach (['username', 'display_name', 'ens_name'] as $field) {
            $value = trim((string)($account[$field] ?? ''));
            if ($value !== '') return $value;
        }
    }
    return short_address($address);
}

function holder_pages($key) {
    $holders = [];
    $cursor = '';
    $pages = 0;
    do {
        $url = 'https://api.opensea.io/api/v2/collections/' . SLUG . '/holders?limit=100'
             . ($cursor !== '' ? '&cursor=' . urlencode($cursor) : '');
        $body = get($url, $key);
        if (!$body) throw new Exception('OpenSea holders request failed');
        foreach ($body['holders'] ?? [] as $holder) {
            $address = strtolower($holder['address'] ?? '');
            if ($address === '') continue;
            $holders[$address] = (int)($holder['quantity'] ?? 0);
        }
        $cursor = (string)($body['next'] ?? '');
        $pages++;
        if ($pages > 40) throw new Exception('OpenSea holder pagination did not finish');
    } while ($cursor !== '');
    return $holders;
}

function collect_tokens($body, $known) {
    $tokens = [];
    foreach ($body['nfts'] ?? [] as $nft) {
        if (strtolower($nft['contract'] ?? '') !== CONTRACT) continue;
        $id = (string)($nft['identifier'] ?? '');
        if ($id === '' || !isset($known[$id])) continue;
        $tokens[$id] = true;
    }
    return [$tokens, (string)($body['next'] ?? '')];
}

function owned_tokens_from_pages($address, $known, $key, $first) {
    if (!$first) throw new Exception('OpenSea owner NFT request failed');
    [$tokens, $next] = collect_tokens($first, $known);
    $pages = 1;
    while ($next !== '') {
        $url = 'https://api.opensea.io/api/v2/chain/ethereum/account/' . $address
             . '/nfts?collection=' . SLUG . '&limit=200&include_auto_hidden=true&next=' . urlencode($next);
        $body = get($url, $key);
        if (!$body) throw new Exception('OpenSea owner NFT request failed');
        [$more, $next] = collect_tokens($body, $known);
        $tokens += $more;
        $pages++;
        if ($pages > 40) throw new Exception('OpenSea owner NFT pagination did not finish');
    }
    $ids = array_keys($tokens);
    usort($ids, fn($a, $b) => (int)$a <=> (int)$b);
    return $ids;
}

try {
    $key = require __DIR__ . '/config.php';
    if (!is_string($key) || $key === '') throw new Exception('OpenSea key is missing');

    $data = json_decode(file_get_contents(__DIR__ . '/data.json'), true);
    $known = [];
    foreach ($data['tokens'] ?? [] as $token) $known[(string)$token['id']] = true;
    if (!$known) throw new Exception('data.json has no tokens');

    $holders = holder_pages($key);
    if (!$holders) throw new Exception('OpenSea returned no holders');

    $owners = [];
    $seen = [];
    $addresses = array_keys($holders);
    $total = count($addresses);
    for ($offset = 0; $offset < $total; $offset += BATCH) {
        $batch = array_slice($addresses, $offset, BATCH);
        if ($cli) fwrite(STDERR, 'Owners ' . min($total, $offset + count($batch)) . "/$total\n");

        $nftUrls = [];
        $accountUrls = [];
        foreach ($batch as $address) {
            $nftUrls[$address] = 'https://api.opensea.io/api/v2/chain/ethereum/account/' . $address
                . '/nfts?collection=' . SLUG . '&limit=200&include_auto_hidden=true';
            $accountUrls[$address] = 'https://api.opensea.io/api/v2/accounts/' . $address;
        }
        $nftPages = get_many($nftUrls, $key);
        $accounts = get_many($accountUrls, $key);

        foreach ($batch as $address) {
            $tokens = owned_tokens_from_pages($address, $known, $key, $nftPages[$address] ?? null);
            if (!$tokens) continue;
            foreach ($tokens as $id) {
                if (isset($seen[$id])) throw new Exception("Token $id listed for two owners");
                $seen[$id] = true;
            }
            $account = $accounts[$address] ?? null;
            if ($account === null) {
                $account = get('https://api.opensea.io/api/v2/accounts/resolve/' . $address, $key);
            }
            $ens = is_array($account) ? trim((string)($account['ens_name'] ?? '')) : '';
            $owners[$address] = [
                'ens' => $ens,
                'label' => owner_label($account, $address),
                'count' => count($tokens),
                'tokens' => $tokens,
            ];
            $quantity = $holders[$address];
            if ($quantity && $quantity !== count($tokens) && $cli) {
                fwrite(STDERR, "Holder count for $address was $quantity, token list has " . count($tokens) . "\n");
            }
        }
    }

    // Account NFT lists can omit a token even when holders add up. Fill any gap from the NFT record.
    foreach (array_keys($known) as $id) {
        if (isset($seen[$id])) continue;
        $body = get('https://api.opensea.io/api/v2/chain/ethereum/contract/' . CONTRACT . '/nfts/' . $id, $key);
        $ownerRows = $body['nft']['owners'] ?? [];
        $address = strtolower($ownerRows[0]['address'] ?? '');
        if ($address === '') throw new Exception("OpenSea has no owner for token $id");
        if (!isset($owners[$address])) {
            $account = get('https://api.opensea.io/api/v2/accounts/' . $address, $key);
            if ($account === null) {
                $account = get('https://api.opensea.io/api/v2/accounts/resolve/' . $address, $key);
            }
            $owners[$address] = [
                'ens' => is_array($account) ? trim((string)($account['ens_name'] ?? '')) : '',
                'label' => owner_label($account, $address),
                'count' => 0,
                'tokens' => [],
            ];
        }
        $owners[$address]['tokens'][] = (string)$id;
        $owners[$address]['count'] = count($owners[$address]['tokens']);
        $seen[$id] = true;
        if ($cli) fwrite(STDERR, "Filled missing token $id from OpenSea NFT owner\n");
    }

    if (count($seen) !== count($known)) {
        throw new Exception('Owned token count ' . count($seen) . ' does not match data.json (' . count($known) . ')');
    }

    foreach ($owners as &$owner) {
        usort($owner['tokens'], fn($a, $b) => (int)$a <=> (int)$b);
        $owner['count'] = count($owner['tokens']);
    }
    unset($owner);

    uasort($owners, function ($a, $b) {
        return $b['count'] <=> $a['count'] ?: strcasecmp($a['label'], $b['label']);
    });

    $json = json_encode($owners, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) throw new Exception('Could not encode owners');
    $json .= "\n";

    if (is_writable(__DIR__) || (is_file(FILE) && is_writable(FILE))) {
        $tmp = FILE . '.tmp';
        if (file_put_contents($tmp, $json, LOCK_EX) === false) throw new Exception('Could not write owners.json');
        rename($tmp, FILE);
    } elseif ($cli) {
        throw new Exception('Folder is not writable');
    }

    if ($cli) {
        fwrite(STDOUT, 'Wrote owners.json: ' . count($owners) . ' owners, ' . count($seen) . " tokens\n");
        if ($printJson) fwrite(STDOUT, $json);
    } else {
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="owners.json"');
        echo $json;
    }
} catch (Exception $e) {
    fail($e->getMessage(), $cli);
}
