<?php
/**
 * Pro100%Столешница — приём заказов с сайта и создание «Заказа покупателя» в МоёмСкладе.
 *
 * Токен МоегоСклада хранится в config.php (лежит рядом или уровнем выше папки сайта),
 * на сайт он никогда не попадает.
 */
declare(strict_types=1);

$cfgFile = is_file(__DIR__ . '/../ms_config.php') ? __DIR__ . '/../ms_config.php' : __DIR__ . '/config.php';
$CFG = require $cfgFile;

// ---------- CORS ----------
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $CFG['allowed_origins'], true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Max-Age: 86400');
}
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { out(405, ['ok' => false, 'error' => 'method']); }
if ($origin !== '' && !in_array($origin, $CFG['allowed_origins'], true)) { out(403, ['ok' => false, 'error' => 'origin']); }

// ---------- ограничение частоты: не больше N заказов в час с одного IP ----------
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$rlDir = sys_get_temp_dir() . '/pro100_rl';
@mkdir($rlDir, 0700, true);
$rlFile = $rlDir . '/' . hash('sha256', $ip . $CFG['salt']);
$hits = array_filter((array)json_decode((string)@file_get_contents($rlFile), true), fn($t) => $t > time() - 3600);
if (count($hits) >= $CFG['max_orders_per_hour']) { out(429, ['ok' => false, 'error' => 'rate']); }

// ---------- данные ----------
$raw = file_get_contents('php://input', false, null, 0, 65536);
$in = json_decode((string)$raw, true);
if (!is_array($in)) { out(400, ['ok' => false, 'error' => 'json']); }
if (!empty($in['website'])) { out(200, ['ok' => true, 'order' => '—']); } // ловушка для ботов

$s = fn($k, $max = 200) => mb_substr(trim(strip_tags((string)($in[$k] ?? ''))), 0, $max);
$name = $s('name', 120);
$phone = preg_replace('/[^\d+]/', '', $s('phone', 40));
$email = $s('email', 120);
$address = $s('address', 300);
$comment = $s('comment', 1500);
$digits = preg_replace('/\D/', '', $phone);

if (mb_strlen($name) < 2 || strlen($digits) < 10 || strlen($digits) > 12) { out(422, ['ok' => false, 'error' => 'fields']); }
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $email = ''; }
if (strlen($digits) === 10) { $digits = '7' . $digits; }
if (strlen($digits) === 11 && $digits[0] === '8') { $digits = '7' . substr($digits, 1); }
$phoneNorm = '+' . $digits;

$items = [];
foreach (array_slice((array)($in['items'] ?? []), 0, 50) as $it) {
    if (!is_array($it)) continue;
    $qty = max(1, min(999, (int)($it['qty'] ?? 1)));
    $items[] = [
        'art'   => mb_substr(trim((string)($it['art'] ?? '')), 0, 64),
        'name'  => mb_substr(trim(strip_tags((string)($it['name'] ?? ''))), 0, 200),
        'qty'   => $qty,
        'price' => max(0, min(10000000, (int)round((float)($it['price'] ?? 0)))),
    ];
}
if (!$items && $comment === '') { out(422, ['ok' => false, 'error' => 'empty']); }

$hits[] = time();
@file_put_contents($rlFile, json_encode(array_values($hits)), LOCK_EX);

// ---------- МойСклад ----------
$orderName = null;
$msError = null;
try {
    $org = ms('GET', '/entity/organization?limit=1')['rows'][0]['meta'] ?? null;
    if (!$org) throw new RuntimeException('Нет юрлица в МоёмСкладе');

    // контрагент по телефону
    $agent = null;
    $found = ms('GET', '/entity/counterparty?limit=1&search=' . rawurlencode($digits));
    foreach ($found['rows'] ?? [] as $row) {
        if (preg_replace('/\D/', '', (string)($row['phone'] ?? '')) === $digits) { $agent = $row['meta']; break; }
    }
    if (!$agent) {
        $cp = ['name' => $name, 'phone' => $phoneNorm, 'companyType' => 'individual', 'description' => 'Покупатель с сайта'];
        if ($email !== '') $cp['email'] = $email;
        if ($address !== '') $cp['actualAddress'] = $address;
        $agent = ms('POST', '/entity/counterparty', $cp)['meta'];
    }

    // позиции по артикулу
    $positions = [];
    $missing = [];
    foreach ($items as $it) {
        $p = null;
        if ($it['art'] !== '') {
            $r = ms('GET', '/entity/product?limit=1&filter=' . rawurlencode('article=' . $it['art']));
            $p = $r['rows'][0]['meta'] ?? null;
        }
        if ($p) {
            $positions[] = ['quantity' => $it['qty'], 'price' => $it['price'] * 100, 'assortment' => ['meta' => $p]];
        } else {
            $missing[] = sprintf('%s (арт. %s) × %d — %s ₽', $it['name'], $it['art'] ?: '—', $it['qty'], number_format($it['price'], 0, ',', ' '));
        }
    }

    $desc = "Заказ с сайта Pro100%Столешница\nТелефон: {$phoneNorm}" . ($email ? "\nПочта: {$email}" : '')
          . ($address ? "\nАдрес: {$address}" : '') . ($comment ? "\nКомментарий: {$comment}" : '');
    if ($missing) $desc .= "\n\nНе найдены в МоёмСкладе по артикулу:\n— " . implode("\n— ", $missing);

    $order = ['organization' => ['meta' => $org], 'agent' => ['meta' => $agent], 'description' => mb_substr($desc, 0, 4000)];
    if ($address !== '') $order['shipmentAddress'] = mb_substr($address, 0, 255);
    if ($positions) $order['positions'] = $positions;
    $res = ms('POST', '/entity/customerorder', $order);
    $orderName = $res['name'] ?? null;
} catch (Throwable $e) {
    $msError = $e->getMessage();
    error_log('[pro100 order] ' . $msError);
}

// ---------- письмо владельцу (копия заказа на случай сбоя) ----------
if (!empty($CFG['notify_email'])) {
    $lines = array_map(fn($i) => sprintf('• %s (арт. %s) × %d — %s ₽', $i['name'], $i['art'] ?: '—', $i['qty'], number_format($i['price'] * $i['qty'], 0, ',', ' ')), $items);
    $total = array_sum(array_map(fn($i) => $i['price'] * $i['qty'], $items));
    $body = "Новый заказ с сайта" . ($orderName ? " — в МоёмСкладе № {$orderName}" : " — НЕ ЗАПИСАН в МойСклад: {$msError}") . "\n\n"
          . "Имя: {$name}\nТелефон: {$phoneNorm}\nПочта: " . ($email ?: '—') . "\nАдрес: " . ($address ?: '—') . "\n"
          . ($comment ? "Комментарий: {$comment}\n" : '') . "\n" . implode("\n", $lines)
          . ($items ? "\n\nИтого: " . number_format($total, 0, ',', ' ') . " ₽" : '');
    $subj = '=?UTF-8?B?' . base64_encode('Заказ с сайта' . ($orderName ? " № {$orderName}" : '') . ' — ' . $name) . '?=';
    $headers = "Content-Type: text/plain; charset=utf-8\r\nFrom: " . $CFG['from_email'] . ($email ? "\r\nReply-To: {$email}" : '');
    @mail($CFG['notify_email'], $subj, $body, $headers);
}

if ($orderName === null && empty($CFG['notify_email'])) { out(502, ['ok' => false, 'error' => 'crm']); }
out(200, ['ok' => true, 'order' => $orderName]);

// ---------- helpers ----------
function out(int $code, array $data): never { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }

function ms(string $method, string $path, ?array $body = null): array {
    global $CFG;
    $ch = curl_init(($CFG['ms_base'] ?? 'https://api.moysklad.ru/api/remap/1.2') . $path);
    $h = ['Authorization: Bearer ' . $CFG['ms_token'], 'Accept-Encoding: gzip', 'Content-Type: application/json'];
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => 'gzip', CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) throw new RuntimeException('МойСклад недоступен: ' . $err);
    $data = json_decode($resp, true) ?: [];
    if ($code >= 400) throw new RuntimeException('МойСклад ' . $code . ': ' . ($data['errors'][0]['error'] ?? substr($resp, 0, 200)));
    return $data;
}
