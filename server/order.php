<?php
/**
 * Pro100%Столешница — приём заказов с сайта:
 *  1) «Заказ покупателя» в МоёмСкладе (покупатель по телефону, товары по артикулу);
 *  2) черновик доставки Ozon на хостинге — менеджер передаёт его в Ozon после оплаты (admin.php).
 */
declare(strict_types=1);
require __DIR__ . '/ozon_lib.php';

cors();
$in = read_json_body();
if (!empty($in['website'])) out(200, ['ok' => true, 'order' => '—']); // ловушка для ботов

$s = fn($k, $max = 200) => mb_substr(trim(strip_tags((string)($in[$k] ?? ''))), 0, $max);
$name = $s('name', 80);
$last = $s('last_name', 80);
$phone = $s('phone', 40);
$email = $s('email', 120);
$address = $s('address', 300);
$comment = $s('comment', 1500);
$digits = preg_replace('/\D/', '', $phone);
if (strlen($digits) === 10) $digits = '7' . $digits;
if (strlen($digits) === 11 && $digits[0] === '8') $digits = '7' . substr($digits, 1);
if (mb_strlen($name) < 2 || strlen($digits) !== 11) out(422, ['ok' => false, 'error' => 'fields']);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
$phoneNorm = '+' . $digits;
$fullName = trim($name . ' ' . $last);

$items = [];
foreach (array_slice((array)($in['items'] ?? []), 0, 50) as $it) {
    if (!is_array($it)) continue;
    $items[] = [
        'sku' => preg_replace('/\D/', '', (string)($it['sku'] ?? '')),
        'art' => mb_substr(trim((string)($it['art'] ?? '')), 0, 64),
        'name' => mb_substr(trim(strip_tags((string)($it['name'] ?? ''))), 0, 200),
        'qty' => max(1, min(999, (int)($it['qty'] ?? 1))),
        'price' => max(0, min(10000000, (int)round((float)($it['price'] ?? 0)))),
    ];
}
if (!$items && $comment === '') out(422, ['ok' => false, 'error' => 'empty']);

// ---------- доставка ----------
$d = (array)($in['delivery'] ?? []);
$delivery = null;
if (in_array($d['type'] ?? '', ['pvz', 'courier'], true)) {
    $delivery = ['type' => $d['type']];
    if ($d['type'] === 'pvz') {
        $delivery += ['point_id' => preg_replace('/\D/', '', (string)($d['point_id'] ?? '')),
            'point_name' => mb_substr(strip_tags((string)($d['point_name'] ?? '')), 0, 200),
            'point_address' => mb_substr(strip_tags((string)($d['point_address'] ?? '')), 0, 300)];
        if ($delivery['point_id'] === '') $delivery = null;
    } else {
        $a = (array)($d['address'] ?? []);
        $f = fn($k, $m = 120) => mb_substr(trim(strip_tags((string)($a[$k] ?? ''))), 0, $m);
        $delivery += ['address' => ['city' => $f('city'), 'region' => $f('region'), 'street' => $f('street'), 'house_number' => $f('house', 20),
            'apartment' => $f('apartment', 20), 'entrance' => $f('entrance', 20), 'floor' => $f('floor', 20), 'intercom' => $f('intercom', 40),
            'zip_code' => $f('zip', 10), 'comment' => $f('comment', 300)],
            'lat' => (float)($d['lat'] ?? 0), 'lon' => (float)($d['lon'] ?? 0)];
        if ($delivery['address']['city'] === '' || $delivery['address']['house_number'] === '' || !$delivery['lat']) $delivery = null;
    }
    if ($delivery) {
        $delivery['price'] = max(0, (int)($d['price'] ?? 0));
        $delivery['from'] = mb_substr((string)($d['from'] ?? ''), 0, 40);
        $delivery['to'] = mb_substr((string)($d['to'] ?? ''), 0, 40);
        $delivery['timeslot_id'] = preg_replace('/\D/', '', (string)($d['timeslot_id'] ?? ''));
    }
}

rate_limit('order', (int)($CFG['max_orders_per_hour'] ?? 5));

$dlvText = '';
if ($delivery) {
    $when = $delivery['from'] ? ' · ожидается ' . date('d.m', strtotime($delivery['from'])) . ($delivery['to'] && substr($delivery['to'], 0, 10) !== substr($delivery['from'], 0, 10) ? '–' . date('d.m', strtotime($delivery['to'])) : '') : '';
    $dlvText = $delivery['type'] === 'pvz'
        ? "Доставка Ozon — пункт выдачи: {$delivery['point_name']}, {$delivery['point_address']} (id {$delivery['point_id']})"
        : 'Доставка Ozon — курьер: ' . implode(', ', array_filter([$delivery['address']['city'], $delivery['address']['street'], 'д. ' . $delivery['address']['house_number'],
            $delivery['address']['apartment'] ? 'кв. ' . $delivery['address']['apartment'] : ''])) ;
    $dlvText .= ' · ' . number_format($delivery['price'], 0, ',', ' ') . ' ₽' . $when;
}

// ---------- МойСклад ----------
$orderName = null;
$msError = null;
try {
    $org = ms('GET', '/entity/organization?limit=1')['rows'][0]['meta'] ?? null;
    if (!$org) throw new RuntimeException('Нет юрлица в МоёмСкладе');
    $agent = null;
    foreach (ms('GET', '/entity/counterparty?limit=5&search=' . rawurlencode($digits))['rows'] ?? [] as $row) {
        if (preg_replace('/\D/', '', (string)($row['phone'] ?? '')) === $digits) { $agent = $row['meta']; break; }
    }
    if (!$agent) {
        $cp = ['name' => $fullName, 'phone' => $phoneNorm, 'companyType' => 'individual', 'description' => 'Покупатель с сайта'];
        if ($email !== '') $cp['email'] = $email;
        if ($address !== '') $cp['actualAddress'] = $address;
        $agent = ms('POST', '/entity/counterparty', $cp)['meta'];
    }
    $positions = []; $missing = [];
    foreach ($items as $it) {
        $p = $it['art'] !== '' ? (ms('GET', '/entity/product?limit=1&filter=' . rawurlencode('article=' . $it['art']))['rows'][0]['meta'] ?? null) : null;
        if ($p) $positions[] = ['quantity' => $it['qty'], 'price' => $it['price'] * 100, 'assortment' => ['meta' => $p]];
        else $missing[] = sprintf('%s (арт. %s) × %d — %s ₽', $it['name'], $it['art'] ?: '—', $it['qty'], number_format($it['price'], 0, ',', ' '));
    }
    $desc = "Заказ с сайта Pro100%Столешница\nПокупатель: {$fullName}\nТелефон: {$phoneNorm}" . ($email ? "\nПочта: {$email}" : '')
        . ($address ? "\nАдрес: {$address}" : '') . ($dlvText ? "\n{$dlvText}" : '') . ($comment ? "\nКомментарий: {$comment}" : '');
    if ($missing) $desc .= "\n\nНе найдены в МоёмСкладе по артикулу:\n— " . implode("\n— ", $missing);
    if ($delivery) $desc .= "\n\nПосле оплаты передайте заказ в Ozon: api.про100столешница.рф/admin.php";
    $order = ['organization' => ['meta' => $org], 'agent' => ['meta' => $agent], 'description' => mb_substr($desc, 0, 4000)];
    $ship = $delivery ? ($delivery['type'] === 'pvz' ? $delivery['point_address'] : $address) : $address;
    if ($ship !== '') $order['shipmentAddress'] = mb_substr($ship, 0, 255);
    if ($positions) $order['positions'] = $positions;
    $orderName = ms('POST', '/entity/customerorder', $order)['name'] ?? null;
} catch (Throwable $e) {
    $msError = $e->getMessage();
    error_log('[pro100 order] ' . $msError);
}

// ---------- черновик доставки Ozon ----------
$id = date('ymdHis') . '-' . bin2hex(random_bytes(3));
order_save([
    'id' => $id, 'created' => time(), 'ms_order' => $orderName, 'ms_error' => $msError,
    'buyer' => ['first_name' => $name, 'last_name' => $last, 'phone' => $digits, 'email' => $email],
    'items' => $items, 'delivery' => $delivery, 'comment' => $comment, 'address' => $address,
    'ozon' => ['status' => $delivery ? 'waiting_payment' : 'no_delivery'],
]);

// ---------- письмо владельцу ----------
if (!empty($CFG['notify_email'])) {
    $lines = array_map(fn($i) => sprintf('• %s (арт. %s) × %d — %s ₽', $i['name'], $i['art'] ?: '—', $i['qty'], number_format($i['price'] * $i['qty'], 0, ',', ' ')), $items);
    $body = 'Новый заказ с сайта' . ($orderName ? " — МойСклад № {$orderName}" : " — НЕ ЗАПИСАН в МойСклад: {$msError}") . "\n\n"
        . "Покупатель: {$fullName}\nТелефон: {$phoneNorm}\nПочта: " . ($email ?: '—') . "\n" . ($dlvText ? "{$dlvText}\n" : '')
        . ($comment ? "Комментарий: {$comment}\n" : '') . "\n" . implode("\n", $lines);
    $subj = '=?UTF-8?B?' . base64_encode('Заказ с сайта' . ($orderName ? " № {$orderName}" : '') . ' — ' . $fullName) . '?=';
    @mail($CFG['notify_email'], $subj, $body, "Content-Type: text/plain; charset=utf-8\r\nFrom: " . $CFG['from_email'] . ($email ? "\r\nReply-To: {$email}" : ''));
}

out(200, ['ok' => true, 'order' => $orderName ?? $id]);
