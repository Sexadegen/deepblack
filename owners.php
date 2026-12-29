<?php
// Builds owners.json for the market page: current DeepBlack holders, names, and token ids.
// CLI:  php owners.php              write owners.json in this folder
//       php owners.php --download   write owners.json and also print it
// HTTP: shows a progress page. Each request does a short slice of work, so the
//       browser does not wait on one long request. Download owners.json when it finishes.
// Reads the OpenSea key from config.php the same way listings.php does. The key is never written into the JSON.

const CONTRACT = '0xd70f41dd5875eee7fa9dd8048567bc932124a8d2';
const SLUG = 'bitairt';
const FILE = __DIR__ . '/owners.json';
const STATE = __DIR__ . '/owners-build.json';
const LOCK = __DIR__ . '/owners-build.lock';
const BATCH = 4;
const STEP_SECONDS = 8;

$cli = PHP_SAPI === 'cli';
$printJson = $cli && in_array('--download', $argv ?? [], true);

if (!$cli) {
    header('Cache-Control: no-store');
}

set_time_limit($cli ? 0 : 45);

function fail($message, $cli) {
    if ($cli) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
    http_response_code(502);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'error' => $message, 'message' => $message]);
    exit;
}

function curl_handle($url, $key) {
    $c = curl_init($url);
    curl_setopt_array($c, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => PHP_SAPI === 'cli' ? 30 : 8,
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
    $attempts = PHP_SAPI === 'cli' ? 6 : 3;
    for ($attempt = 0; $attempt < $attempts; $attempt++) {
        $c = curl_handle($url, $key);
        $body = curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        $retry = (int)curl_getinfo($c, CURLINFO_RETRY_AFTER);
        $decoded = decode_response($body, $code);
        if ($decoded !== false) return $decoded;
        if ($code === 429 || $code >= 500 || $body === false) {
            $cap = PHP_SAPI === 'cli' ? 30 : 2;
            sleep(max(1, min($cap, $retry ?: (1 + $attempt))));
            continue;
        }
        throw new Exception("OpenSea returned $code");
    }
    throw new Exception('OpenSea request failed after retries');
}

function get_many($urls, $key) {
    $pending = $urls;
    $out = [];
    $attempts = PHP_SAPI === 'cli' ? 6 : 3;
    for ($attempt = 0; $attempt < $attempts && $pending; $attempt++) {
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
        if ($pending) sleep(max(1, min(PHP_SAPI === 'cli' ? 30 : 2, $wait)));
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

function api_key() {
    $key = require __DIR__ . '/config.php';
    if (!is_string($key) || $key === '') throw new Exception('OpenSea key is missing');
    return $key;
}

function known_tokens() {
    $data = json_decode(file_get_contents(__DIR__ . '/data.json'), true);
    $known = [];
    foreach ($data['tokens'] ?? [] as $token) $known[(string)$token['id']] = true;
    if (!$known) throw new Exception('data.json has no tokens');
    return $known;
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

function account_for($address, $account, $key) {
    if ($account === null) {
        $account = get('https://api.opensea.io/api/v2/accounts/resolve/' . $address, $key);
    }
    return $account;
}

function public_status($state) {
    $status = $state['status'] ?? 'idle';
    $done = (int)($state['done'] ?? 0);
    $total = (int)($state['total'] ?? 0);
    return [
        'status' => $status,
        'phase' => $state['phase'] ?? 'idle',
        'message' => $state['message'] ?? 'Ready to build owners.json.',
        'done' => $done,
        'total' => $total,
        'owners' => (int)($state['owner_count'] ?? 0),
        'tokens' => (int)($state['token_count'] ?? 0),
        'download' => $status === 'done' && is_file(FILE),
        'error' => $state['error'] ?? null,
        'step_ms' => (int)($state['step_ms'] ?? 0),
    ];
}

function read_state() {
    if (!is_file(STATE)) return ['status' => 'idle', 'phase' => 'idle', 'message' => 'Ready to build owners.json.'];
    $state = json_decode(file_get_contents(STATE), true);
    return is_array($state) ? $state : ['status' => 'idle', 'phase' => 'idle', 'message' => 'Ready to build owners.json.'];
}

function write_state($state) {
    $state['updated'] = time();
    $json = json_encode($state);
    if ($json === false) throw new Exception('Could not save build progress');
    $tmp = STATE . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false) throw new Exception('Could not save build progress');
    rename($tmp, STATE);
}

function finish_owners($owners, $known) {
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
    if (!(is_writable(__DIR__) || (is_file(FILE) && is_writable(FILE)))) {
        throw new Exception('Folder is not writable');
    }
    $tmp = FILE . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false) throw new Exception('Could not write owners.json');
    rename($tmp, FILE);
    return [count($owners), count($known), $json];
}

function new_state() {
    return [
        'status' => 'running',
        'phase' => 'holders',
        'message' => 'Loading holders…',
        'done' => 0,
        'total' => 0,
        'holder_cursor' => '',
        'holders' => [],
        'addresses' => [],
        'offset' => 0,
        'owners' => [],
        'seen' => [],
        'missing' => [],
        'owner_count' => 0,
        'token_count' => 0,
        'error' => null,
        'step_ms' => 0,
    ];
}

function advance_build($state, $deadline) {
    $key = api_key();
    $known = known_tokens();

    if (($state['phase'] ?? '') === 'holders') {
        $state['message'] = 'Loading holders…';
        write_state($state);
        $holders = $state['holders'] ?? [];
        $cursor = (string)($state['holder_cursor'] ?? '');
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
            $state['holders'] = $holders;
            $state['holder_cursor'] = $cursor;
            $state['done'] = count($holders);
            $state['message'] = 'Loading holders… ' . count($holders) . ' found';
            write_state($state);
            if ($pages > 40) throw new Exception('OpenSea holder pagination did not finish');
        } while ($cursor !== '' && microtime(true) < $deadline);
        if ($cursor !== '') return $state;
        if (!$holders) throw new Exception('OpenSea returned no holders');
        $state['addresses'] = array_keys($holders);
        $state['total'] = count($state['addresses']);
        $state['offset'] = 0;
        $state['done'] = 0;
        $state['phase'] = 'owners';
        $state['message'] = 'Looking up owners 0 of ' . $state['total'];
        write_state($state);
    }

    if (($state['phase'] ?? '') === 'owners') {
        $addresses = $state['addresses'] ?? [];
        $total = count($addresses);
        $holders = $state['holders'] ?? [];
        $owners = $state['owners'] ?? [];
        $seen = $state['seen'] ?? [];
        while ((int)$state['offset'] < $total && microtime(true) < $deadline) {
            $batch = array_slice($addresses, (int)$state['offset'], BATCH);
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
                if ($tokens) {
                    foreach ($tokens as $id) {
                        if (isset($seen[$id])) throw new Exception("Token $id listed for two owners");
                        $seen[$id] = true;
                    }
                    $account = account_for($address, $accounts[$address] ?? null, $key);
                    $owners[$address] = [
                        'ens' => is_array($account) ? trim((string)($account['ens_name'] ?? '')) : '',
                        'label' => owner_label($account, $address),
                        'count' => count($tokens),
                        'tokens' => $tokens,
                    ];
                }
                $state['offset'] = (int)$state['offset'] + 1;
            }
            $state['owners'] = $owners;
            $state['seen'] = $seen;
            $state['done'] = (int)$state['offset'];
            $state['total'] = $total;
            $state['message'] = 'Looking up owners ' . $state['done'] . ' of ' . $total;
            write_state($state);
            if (PHP_SAPI === 'cli') fwrite(STDERR, 'Owners ' . $state['done'] . '/' . $total . "\n");
        }
        if ((int)$state['offset'] < $total) return $state;
        $missing = [];
        foreach (array_keys($known) as $id) {
            if (!isset($seen[(string)$id]) && !isset($seen[$id])) $missing[] = (string)$id;
        }
        $state['missing'] = $missing;
        $state['phase'] = $missing ? 'fill' : 'write';
        $state['message'] = $missing ? 'Filling ' . count($missing) . ' missing tokens…' : 'Writing owners.json…';
        write_state($state);
    }

    if (($state['phase'] ?? '') === 'fill') {
        $owners = $state['owners'] ?? [];
        $seen = $state['seen'] ?? [];
        $missing = $state['missing'] ?? [];
        while ($missing && microtime(true) < $deadline) {
            $id = array_shift($missing);
            $body = get('https://api.opensea.io/api/v2/chain/ethereum/contract/' . CONTRACT . '/nfts/' . $id, $key);
            $ownerRows = $body['nft']['owners'] ?? [];
            $address = strtolower($ownerRows[0]['address'] ?? '');
            if ($address === '') throw new Exception("OpenSea has no owner for token $id");
            if (!isset($owners[$address])) {
                $account = account_for($address, get('https://api.opensea.io/api/v2/accounts/' . $address, $key), $key);
                $owners[$address] = [
                    'ens' => is_array($account) ? trim((string)($account['ens_name'] ?? '')) : '',
                    'label' => owner_label($account, $address),
                    'count' => 0,
                    'tokens' => [],
                ];
            }
            $owners[$address]['tokens'][] = (string)$id;
            $owners[$address]['count'] = count($owners[$address]['tokens']);
            $seen[(string)$id] = true;
            $state['missing'] = $missing;
            $state['owners'] = $owners;
            $state['seen'] = $seen;
            $state['message'] = 'Filling missing tokens… ' . count($missing) . ' left';
            write_state($state);
        }
        if ($missing) return $state;
        $state['phase'] = 'write';
        $state['message'] = 'Writing owners.json…';
        write_state($state);
    }

    if (($state['phase'] ?? '') === 'write') {
        $seen = $state['seen'] ?? [];
        if (count($seen) !== count($known)) {
            throw new Exception('Owned token count ' . count($seen) . ' does not match data.json (' . count($known) . ')');
        }
        [$ownerCount, $tokenCount] = finish_owners($state['owners'] ?? [], $known);
        $state['status'] = 'done';
        $state['phase'] = 'done';
        $state['owner_count'] = $ownerCount;
        $state['token_count'] = $tokenCount;
        $state['done'] = (int)($state['total'] ?? $ownerCount);
        $state['message'] = 'Finished: ' . $ownerCount . ' owners, ' . $tokenCount . ' tokens. Download owners.json.';
        $state['holders'] = [];
        $state['addresses'] = [];
        $state['owners'] = [];
        $state['seen'] = [];
        $state['missing'] = [];
        write_state($state);
    }

    return $state;
}

function build_cli() {
    $state = new_state();
    $deadline = microtime(true) + 86400;
    while (($state['status'] ?? '') === 'running') {
        $before = ($state['phase'] ?? '') . ':' . ($state['done'] ?? 0) . ':' . ($state['offset'] ?? 0);
        $state = advance_build($state, $deadline);
        $after = ($state['phase'] ?? '') . ':' . ($state['done'] ?? 0) . ':' . ($state['offset'] ?? 0);
        if ($before === $after && ($state['status'] ?? '') === 'running') {
            throw new Exception('Build made no progress');
        }
    }
    return $state;
}

function send_page() {
    header('Content-Type: text/html; charset=utf-8');
    echo <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Build owners.json</title>
<style>
:root{color-scheme:dark}
body{margin:0;background:#101110;color:#e8e6e1;font:15px/1.5 system-ui,sans-serif;padding:24px 16px;max-width:640px;margin:auto}
h1{margin:0 0 8px;font-size:26px}
p{color:#9a988f}
#status{color:#e8e6e1;min-height:1.5em}
progress{width:100%;height:16px;accent-color:#d8c58a}
button,a.button{display:inline-block;background:#1b1d1b;color:inherit;border:1px solid #333630;border-radius:6px;padding:7px 10px;font:inherit;text-decoration:none;margin:12px 8px 0 0}
[hidden]{display:none!important}
#error{color:#e0a0a0}
</style>
</head>
<body>
<h1>Build owners.json</h1>
<p>This page builds the owners file in short steps, so the request does not stay open until the host times out.</p>
<p id="status">Starting…</p>
<progress id="bar" max="100" value="0"></progress>
<p id="detail"></p>
<p id="error" hidden></p>
<p>
<button id="start" type="button">Build again</button>
<a class="button" id="download" href="owners.php?action=download" hidden>Download owners.json</a>
</p>
<script>
const statusEl = document.getElementById('status');
const detailEl = document.getElementById('detail');
const errorEl = document.getElementById('error');
const bar = document.getElementById('bar');
const download = document.getElementById('download');
const start = document.getElementById('start');
let running = false;

function paint(j) {
  statusEl.textContent = j.message || j.status;
  errorEl.hidden = !j.error;
  errorEl.textContent = j.error || '';
  const total = Number(j.total) || 0;
  const done = Number(j.done) || 0;
  bar.max = total || 100;
  bar.value = total ? done : (j.status === 'done' ? 100 : 0);
  detailEl.textContent = total ? (done + ' of ' + total) : '';
  download.hidden = !j.download;
  start.hidden = j.status === 'running';
}

async function readJson(url) {
  const r = await fetch(url, {cache: 'no-store'});
  const j = await r.json();
  if (!r.ok && !j.message) throw new Error('Request failed');
  return j;
}

async function pollWhile(active) {
  while (active()) {
    try { paint(await readJson('owners.php?action=status')); } catch (e) {}
    await new Promise(resolve => setTimeout(resolve, 1000));
  }
}

async function runBuild(restart) {
  if (running) return;
  running = true;
  start.hidden = true;
  download.hidden = true;
  errorEl.hidden = true;
  let active = true;
  const poll = pollWhile(() => active);
  try {
    if (restart) await readJson('owners.php?action=reset');
    while (true) {
      const j = await readJson('owners.php?action=run');
      paint(j);
      if (j.status === 'done' || j.status === 'error') break;
    }
  } catch (e) {
    errorEl.hidden = false;
    errorEl.textContent = e.message || 'Build failed';
    start.hidden = false;
  }
  active = false;
  await poll;
  running = false;
}

start.onclick = () => runBuild(true);
readJson('owners.php?action=status').then(j => {
  paint(j);
  if (j.status === 'done') return;
  runBuild(false);
}).catch(() => runBuild(false));
</script>
</body>
</html>
HTML;
}

function send_json($payload, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($payload);
}

function with_lock($fn) {
    $lock = fopen(LOCK, 'c');
    if ($lock === false) throw new Exception('Could not lock the owners build');
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        throw new Exception('Could not lock the owners build');
    }
    try {
        return $fn();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

if ($cli) {
    try {
        $state = build_cli();
        $json = file_get_contents(FILE);
        fwrite(STDOUT, 'Wrote owners.json: ' . (int)$state['owner_count'] . ' owners, ' . (int)$state['token_count'] . " tokens\n");
        if ($printJson) fwrite(STDOUT, $json);
    } catch (Exception $e) {
        fail($e->getMessage(), true);
    }
    exit;
}

$action = $_GET['action'] ?? '';

try {
    if ($action === '') {
        send_page();
        exit;
    }

    if ($action === 'status') {
        send_json(public_status(read_state()));
        exit;
    }

    if ($action === 'download') {
        if (!is_file(FILE)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'owners.json is not ready yet.';
            exit;
        }
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="owners.json"');
        readfile(FILE);
        exit;
    }

    if ($action === 'reset') {
        with_lock(function () {
            write_state(new_state());
        });
        send_json(public_status(read_state()));
        exit;
    }

    if ($action === 'run') {
        $started = microtime(true);
        $state = with_lock(function () use ($started) {
            $state = read_state();
            $status = $state['status'] ?? 'idle';
            if ($status === 'idle' || $status === '') $state = new_state();
            if (($state['status'] ?? '') === 'done') return $state;
            if (($state['status'] ?? '') === 'error' && in_array($state['phase'] ?? '', ['holders', 'owners', 'fill', 'write'], true)) {
                $state['status'] = 'running';
                $state['error'] = null;
            }
            try {
                $state = advance_build($state, $started + STEP_SECONDS);
            } catch (Exception $e) {
                $state = read_state();
                $message = $e->getMessage();
                $retry = str_contains($message, 'after retries') || str_contains($message, 'returned 429') || preg_match('/returned 5\d\d/', $message);
                if ($retry && in_array($state['phase'] ?? '', ['holders', 'owners', 'fill', 'write'], true)) {
                    $state['status'] = 'running';
                    $state['error'] = null;
                    $state['message'] = 'OpenSea is busy, retrying…';
                } else {
                    $state['status'] = 'error';
                    $state['error'] = $message;
                    $state['message'] = $message;
                }
                write_state($state);
            }
            $state['step_ms'] = (int)round((microtime(true) - $started) * 1000);
            write_state($state);
            return $state;
        });
        send_json(public_status($state), ($state['status'] ?? '') === 'error' ? 502 : 200);
        exit;
    }

    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unknown action.';
} catch (Exception $e) {
    fail($e->getMessage(), false);
}
