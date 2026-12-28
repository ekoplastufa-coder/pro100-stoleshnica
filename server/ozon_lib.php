<?php
/**
 * Общие функции: настройки, CORS, ответы, Ozon Seller API (OAuth) и МойСклад.
 * Секреты лежат только в ms_config.php на хостинге (уровнем выше папки сайта).
 */
declare(strict_types=1);

const OZON_API = 'https://api-seller.ozon.ru';
const OZON_OAUTH = 'https://xapi.ozon.ru/oauth';
const OZON_SCOPES = 'seller-api.ozon-logistics seller-api.posting-fbs seller-api.product';

$cfgFile = is_file(__DIR__ . '/../ms_config.php') ? __DIR__ . '/../ms_config.php' : __DIR__ . '/config.php';
$CFG = require $cfgFile;
$DATA_DIR = $CFG['data_dir'] ?? dirname(__DIR__) . '/pro100_data';
if (!is_dir($DATA_DIR)) @mkdir($DATA_DIR, 0700, true);

function out(int $code, array $data): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** CORS для сайта; возвращает текущий Origin. */
function cors(): string {
    global $CFG;
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (in_array($origin, $CFG['allowed_origins'], true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
        header('Access-Control-Max-Age: 86400');
    }
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(405, ['ok' => false, 'error' => 'method']);
    if ($origin !== '' && !in_array($origin, $CFG['allowed_origins'], true)) out(403, ['ok' => false, 'error' => 'origin']);
    return $origin;
}

/** Не больше $max запросов за $window секунд с одного IP для данного ключа. */
function rate_limit(string $key, int $max, int $window = 3600): void {
    global $CFG;
    $dir = sys_get_temp_dir() . '/pro100_rl';
    @mkdir($dir, 0700, true);
    $f = $dir . '/' . hash('sha256', $key . ($_SERVER['REMOTE_ADDR'] ?? '0') . ($CFG['salt'] ?? ''));
    $hits = array_filter((array)json_decode((string)@file_get_contents($f), true), fn($t) => $t > time() - $window);
    if (count($hits) >= $max) out(429, ['ok' => false, 'error' => 'rate']);
    $hits[] = time();
    @file_put_contents($f, json_encode(array_values($hits)), LOCK_EX);
}

function read_json_body(int $max = 65536): array {
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, $max), true);
    if (!is_array($in)) out(400, ['ok' => false, 'error' => 'json']);
    return $in;
}

function http_json(string $method, string $url, array $headers, ?array $body = null, int $timeout = 20): array {
    $ch = curl_init($url);
    $h = array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '', CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_POSTREDIR => 7, CURLOPT_MAXREDIRS => 3,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body === [] ? '{}' : json_encode($body, JSON_UNESCAPED_UNICODE));
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) throw new RuntimeException('нет связи: ' . $err);
    $data = json_decode($resp, true);
    return [$code, is_array($data) ? $data : ['raw' => substr($resp, 0, 500)]];
}

// ---------------- Ozon OAuth ----------------
function ozon_tokens_file(): string { global $DATA_DIR; return $DATA_DIR . '/ozon_tokens.json'; }

function ozon_redirect_uri(): string {
    global $CFG;
    return $CFG['ozon_redirect_uri'] ?? ('https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/ozon_oauth.php');
}

/** Срок жизни из JWT (поле exp), если токен — JWT. */
function jwt_exp(string $t): ?int {
    $p = explode('.', $t);
    if (count($p) < 2) return null;
    $d = json_decode((string)base64_decode(strtr($p[1], '-_', '+/')), true);
    return isset($d['exp']) ? (int)$d['exp'] : null;
}

function ozon_save_tokens(array $t): void {
    $now = time();
    $acc = (string)($t['access_token'] ?? '');
    $ref = (string)($t['refresh_token'] ?? '');
    $exp = jwt_exp($acc) ?? ($now + min((int)($t['expires_in'] ?? 3600), 3600));
    $data = [
        'access_token' => $acc,
        'refresh_token' => $ref,
        'expires_at' => $exp - 120,
        'refresh_expires_at' => jwt_exp($ref) ?? ($now + 180 * 86400),
        'saved_at' => $now,
    ];
    $f = ozon_tokens_file();
    file_put_contents($f, json_encode($data), LOCK_EX);
    @chmod($f, 0600);
}

function ozon_token_request(array $params): array {
    global $CFG;
    $body = array_merge(['client_id' => $CFG['ozon_client_id'] ?? '', 'client_secret' => $CFG['ozon_client_secret'] ?? ''], $params);
    [$code, $data] = http_json('POST', ($CFG['ozon_oauth'] ?? OZON_OAUTH) . '/token', [], $body);
    if ($code >= 400 || empty($data['access_token'])) {
        throw new RuntimeException('Ozon OAuth ' . $code . ': ' . ($data['error_description'] ?? $data['error'] ?? $data['message'] ?? json_encode($data, JSON_UNESCAPED_UNICODE)));
    }
    return $data;
}

/** Действующий access_token (обновляется сам по refresh_token). */
function ozon_access_token(bool $force = false): string {
    $f = ozon_tokens_file();
    $t = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (!$t || empty($t['refresh_token'])) throw new OzonNotConnected('Ozon не авторизован');
    if (!$force && !empty($t['access_token']) && time() < (int)$t['expires_at']) return $t['access_token'];
    $old = (string)($t['access_token'] ?? '');
    $fp = fopen($f . '.lock', 'c');
    flock($fp, LOCK_EX);
    $t = json_decode((string)file_get_contents($f), true);
    // другой запрос уже обновил токен, пока мы ждали блокировку
    if ((string)$t['access_token'] !== $old || (!$force && time() < (int)$t['expires_at'])) { flock($fp, LOCK_UN); return $t['access_token']; }
    $new = ozon_token_request(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token']]);
    if (empty($new['refresh_token'])) $new['refresh_token'] = $t['refresh_token'];
    ozon_save_tokens($new);
    flock($fp, LOCK_UN);
    return $new['access_token'];
}

class OzonNotConnected extends RuntimeException {}

function ozon(string $path, array $body): array {
    global $CFG;
    $url = ($CFG['ozon_api'] ?? OZON_API) . $path;
    [$code, $data] = http_json('POST', $url, ['Authorization: Bearer ' . ozon_access_token()], $body);
    if ($code === 401) { // токен истёк раньше срока — обновляем и повторяем один раз
        [$code, $data] = http_json('POST', $url, ['Authorization: Bearer ' . ozon_access_token(true)], $body);
    }
    if ($code >= 400) {
        $msg = $data['message'] ?? ($data['error']['message'] ?? json_encode($data, JSON_UNESCAPED_UNICODE));
        throw new RuntimeException('Ozon ' . $path . ' ' . $code . ': ' . mb_substr((string)$msg, 0, 300));
    }
    return $data;
}

// ---------------- МойСклад ----------------
function ms(string $method, string $path, ?array $body = null): array {
    global $CFG;
    [$code, $data] = http_json($method, ($CFG['ms_base'] ?? 'https://api.moysklad.ru/api/remap/1.2') . $path,
        ['Authorization: Bearer ' . $CFG['ms_token'], 'Accept-Encoding: gzip'], $body);
    if ($code >= 400) throw new RuntimeException('МойСклад ' . $code . ': ' . ($data['errors'][0]['error'] ?? json_encode($data, JSON_UNESCAPED_UNICODE)));
    return $data;
}

// ---------------- заказы, ожидающие отправки в Ozon ----------------
function orders_dir(): string { global $DATA_DIR; $d = $DATA_DIR . '/orders'; if (!is_dir($d)) @mkdir($d, 0700, true); return $d; }

function order_save(array $o): void {
    $f = orders_dir() . '/' . preg_replace('/[^A-Za-z0-9_-]/', '', $o['id']) . '.json';
    file_put_contents($f, json_encode($o, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    @chmod($f, 0600);
}

function order_load(string $id): ?array {
    $f = orders_dir() . '/' . preg_replace('/[^A-Za-z0-9_-]/', '', $id) . '.json';
    return is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
}

function orders_all(): array {
    $list = [];
    foreach (glob(orders_dir() . '/*.json') ?: [] as $f) { $o = json_decode((string)file_get_contents($f), true); if ($o) $list[] = $o; }
    usort($list, fn($a, $b) => ($b['created'] ?? 0) <=> ($a['created'] ?? 0));
    return $list;
}

/** Деньги Ozon {units,nanos} или строка "123.45" → рубли (float). */
function money_rub($m): float {
    if (is_array($m)) {
        if (isset($m['amount'])) return (float)$m['amount'];
        return (float)($m['units'] ?? 0) + (float)($m['nanos'] ?? 0) / 1e9;
    }
    return (float)$m;
}

/** Упрощённый расчёт для сайта из ответа v2/delivery/checkout. */
function checkout_summary(array $resp): array {
    $splits = [];
    $ok = true; $price = 0.0; $from = null; $to = null; $reasons = [];
    foreach ($resp['splits'] ?? [] as $sp) {
        $dm = $sp['delivery_method'] ?? [];
        $reason = $sp['unavailable_reason'] ?? ($dm['unavailable_reason'] ?? null);
        if ($reason && $reason !== 'UNSPECIFIED') { $ok = false; $reasons[] = $reason; }
        $slots = [];
        foreach ($dm['timeslots'] ?? [] as $ts) {
            $slots[] = [
                'id' => $ts['timeslot_id'] ?? null,
                // у части таймслотов Ozon не отдаёт клиентский интервал — берём логистический
                'from' => $ts['client_date_range']['from'] ?? ($ts['logistic_date_range']['from'] ?? null),
                'to' => $ts['client_date_range']['to'] ?? ($ts['logistic_date_range']['to'] ?? null),
                'lfrom' => $ts['logistic_date_range']['from'] ?? null,
                'lto' => $ts['logistic_date_range']['to'] ?? null,
            ];
        }
        if (!$slots) { $ok = false; $reasons[] = 'NO_TIMESLOTS'; }
        $p = money_rub($sp['commissions']['total'] ?? 0);
        $price += $p;
        if ($slots) {
            $from = ($from === null || $slots[0]['from'] < $from) ? $slots[0]['from'] : $from;
            $to = ($to === null || $slots[0]['to'] > $to) ? $slots[0]['to'] : $to;
        }
        $splits[] = [
            'warehouse_id' => $sp['warehouse_id'] ?? null,
            'method_id' => $dm['id'] ?? null,
            'method_name' => $dm['name'] ?? null,
            'type' => $dm['delivery_type'] ?? null,
            'price' => $p,
            'timeslots' => array_slice($slots, 0, 14),
            'items' => $sp['items'] ?? [],
        ];
    }
    if (!$splits) $ok = false;
    return ['ok' => $ok, 'price' => (int)ceil($price), 'from' => $from, 'to' => $to, 'reasons' => array_values(array_unique($reasons)), 'splits' => $splits];
}

function checkout_request(array $items, array $delivery): array {
    $req = ['delivery_schema' => 'FBS', 'items' => []];
    foreach ($items as $it) {
        $row = ['quantity' => max(1, (int)$it['qty'])];
        // Ozon принимает либо sku, либо offer_id — не оба сразу
        if (!empty($it['sku'])) $row['sku'] = (int)$it['sku'];
        elseif (!empty($it['art'])) $row['offer_id'] = (string)$it['art'];
        $req['items'][] = $row;
    }
    if (($delivery['type'] ?? '') === 'courier') {
        $req['delivery_type'] = ['courier' => ['coordinates' => ['latitude' => (float)$delivery['lat'], 'longitude' => (float)$delivery['lon']]]];
    } else {
        $req['delivery_type'] = ['pick_up' => ['map_point_id' => (int)$delivery['point_id']]];
    }
    return $req;
}
