<?php
/**
 * Заказы с сайта → доставка Ozon. Для менеджера: после оплаты нажмите «Передать в Ozon».
 * Вход — по ключу администратора (admin_key в ms_config.php).
 */
declare(strict_types=1);
require __DIR__ . '/ozon_lib.php';

session_name('p100adm');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => ($_SERVER['HTTPS'] ?? '') !== '' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https', 'httponly' => true, 'samesite' => 'Strict']);
session_start();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; form-action 'self'");
header('Referrer-Policy: no-referrer');

$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);
$csrf = $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
$flash = '';

function layout(string $body): never {
    echo '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>Заказы с сайта — Ozon</title><style>body{font:15px/1.45 system-ui,sans-serif;margin:0;background:#f4f2ee;color:#1b1a18}main{max-width:980px;margin:0 auto;padding:24px 16px}'
        . 'h1{font-size:24px}.o{background:#fff;border-radius:14px;padding:16px 18px;margin:12px 0;border:1px solid #e4e0d8}.o h3{margin:0 0 6px}.m{color:#6b665e;font-size:14px}'
        . 'button{font:inherit;font-weight:700;border:0;border-radius:999px;padding:10px 18px;cursor:pointer;background:#ffd10a}button.g{background:#eee}'
        . '.st{display:inline-block;padding:2px 10px;border-radius:999px;font-size:13px;font-weight:700;background:#eee}.st.ok{background:#d7f5dc}.st.w{background:#fff1b8}.st.e{background:#ffd9d4}'
        . '.f{padding:12px 16px;border-radius:12px;margin:12px 0;background:#fff}input{font:inherit;padding:10px;border:1px solid #ccc;border-radius:10px;width:260px}form{display:inline}</style><main>' . $body . '</main></html>';
    exit;
}

// ---------- вход ----------
if (isset($_POST['logout'])) { $_SESSION = []; session_destroy(); header('Location: admin.php'); exit; }
if (empty($_SESSION['ok'])) {
    if (isset($_POST['key'])) {
        usleep(400000);
        $want = trim((string)($CFG['admin_key'] ?? ''));
        if (strlen($want) >= 12 && hash_equals($want, trim((string)$_POST['key']))) {
            session_regenerate_id(true); $_SESSION['ok'] = 1; header('Location: admin.php'); exit;
        }
        $flash = '<div class="f">Неверный ключ.</div>';
    }
    layout('<h1>Заказы с сайта</h1>' . $flash . '<form method="post"><input type="password" name="key" placeholder="Ключ администратора" autocomplete="current-password"> <button>Войти</button></form>'
        . (empty($CFG['admin_key']) ? '<p class="m">Ключ не задан: впишите admin_key (не короче 12 символов) в ms_config.php.</p>' : ''));
}

// ---------- действия ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) layout('<p>Сессия устарела, обновите страницу.</p>');
    $o = order_load((string)($_POST['id'] ?? ''));
    if (!$o) layout('<p>Заказ не найден.</p><p><a href="admin.php">Назад</a></p>');
    try {
        if (($_POST['do'] ?? '') === 'send') { $flash = ozon_create($o); }
        elseif (($_POST['do'] ?? '') === 'status') { $flash = ozon_status($o); }
        elseif (($_POST['do'] ?? '') === 'hide') { $o['hidden'] = true; order_save($o); $flash = 'Заказ скрыт из списка.'; }
    } catch (OzonNotConnected $e) {
        $flash = 'Ozon не подключён: откройте ozon_oauth.php?start=КЛЮЧ.';
    } catch (Throwable $e) {
        $o['ozon']['error'] = $e->getMessage(); $o['ozon']['error_at'] = time(); order_save($o);
        $flash = 'Ошибка: ' . $e->getMessage();
    }
    $_SESSION['flash'] = $flash;
    header('Location: admin.php'); exit;
}

function ozon_create(array $o): string {
    if (empty($o['delivery'])) throw new RuntimeException('В заказе не выбрана доставка Ozon');
    if (!empty($o['ozon']['order_number'])) return 'Уже передан в Ozon: № ' . $o['ozon']['order_number'];
    $b = $o['buyer'];
    if (empty($b['email']) || empty($b['last_name'])) throw new RuntimeException('Для Ozon нужны фамилия и почта покупателя — допишите их в файл заказа или оформите доставку в кабинете Ozon');
    $chk = ozon('/v1/delivery/check', ['client_phone' => $b['phone']]);
    if (isset($chk['is_possible']) && !$chk['is_possible']) throw new RuntimeException('Ozon не доставляет этому покупателю (проверка по телефону)');

    $d = $o['delivery'];
    $req = checkout_request($o['items'], $d['type'] === 'pvz' ? ['type' => 'pvz', 'point_id' => $d['point_id']] : ['type' => 'courier', 'lat' => $d['lat'], 'lon' => $d['lon']]);
    $req['buyer_phone'] = $b['phone'];
    $s = checkout_summary(ozon('/v2/delivery/checkout', $req));
    if (!$s['ok']) throw new RuntimeException('Ozon сейчас не может доставить заказ: ' . implode(', ', $s['reasons']));

    $priceBySku = []; $priceByArt = [];
    foreach ($o['items'] as $it) { $priceBySku[$it['sku']] = $it['price']; $priceByArt[$it['art']] = $it['price']; }
    $splits = [];
    $dlvLeft = (int)($d['price'] ?? 0);
    foreach ($s['splits'] as $k => $sp) {
        $slot = null;
        foreach ($sp['timeslots'] as $t) if ((string)$t['id'] === (string)($d['timeslot_id'] ?? '')) $slot = $t;
        $slot ??= $sp['timeslots'][0];
        $items = [];
        foreach ($sp['items'] as $it) {
            $p = $priceBySku[(string)($it['sku'] ?? '')] ?? $priceByArt[(string)($it['offer_id'] ?? '')] ?? 0;
            $row = ['sku' => (int)$it['sku'], 'quantity' => (int)$it['quantity'], 'price' => ['units' => (int)$p, 'nanos' => 0, 'currency_code' => 'RUB']];
            if (empty($it['sku']) && !empty($it['offer_id'])) { unset($row['sku']); $row['offer_id'] = (string)$it['offer_id']; }
            $items[] = $row;
        }
        $dp = $k === count($s['splits']) - 1 ? $dlvLeft : min($dlvLeft, (int)round($sp['price']));
        $dlvLeft -= $dp;
        $splits[] = [
            'warehouse_id' => (int)$sp['warehouse_id'],
            'delivery_method' => [
                'delivery_method_id' => (int)$sp['method_id'],
                'delivery_type' => in_array($sp['type'], ['COURIER', 'PVZ', 'POSTAMAT'], true) ? $sp['type'] : ($d['type'] === 'pvz' ? 'PVZ' : 'COURIER'),
                'logistic_date_range' => ['from' => $slot['lfrom'], 'to' => $slot['lto']],
                'timeslot_id' => (int)$slot['id'],
                'price' => ['units' => max(0, $dp), 'nanos' => 0, 'currency_code' => 'RUB'],
            ],
            'items' => $items,
        ];
    }
    if ($d['type'] === 'pvz') {
        $delivery = ['pick_up' => ['map_point_id' => (int)$d['point_id']]];
    } else {
        $a = $d['address'];
        $delivery = ['courier' => array_filter([
            'country' => 'Россия', 'region' => $a['region'] ?? '', 'city' => $a['city'], 'street' => $a['street'] ?? '', 'house_number' => $a['house_number'],
            'apartment' => $a['apartment'] ?? '', 'entrance' => $a['entrance'] ?? '', 'floor' => $a['floor'] ?? '', 'intercom' => $a['intercom'] ?? '',
            'zip_code' => $a['zip_code'] ?? '', 'comment' => $a['comment'] ?? '',
        ], fn($v) => $v !== '') + ['coordinates' => ['latitude' => (float)$d['lat'], 'longitude' => (float)$d['lon']]]];
    }
    $req = [
        'buyer' => ['first_name' => $b['first_name'], 'last_name' => $b['last_name'], 'phone' => $b['phone'], 'email' => $b['email']],
        'recipient' => ['recipient_first_name' => $b['first_name'], 'recipient_last_name' => $b['last_name'], 'recipient_phone' => $b['phone']],
        'delivery' => $delivery,
        'delivery_schema' => 'FBS',
        'splits' => $splits,
    ];
    $r = ozon('/v2/order/create', $req);
    if (empty($r['order_number'])) throw new RuntimeException('Ozon не вернул номер заказа: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
    $o['ozon'] = ['status' => 'sent', 'order_number' => $r['order_number'], 'postings' => $r['postings'] ?? [], 'sent_at' => time()];
    order_save($o);
    return 'Передан в Ozon: заказ № ' . $r['order_number'];
}

function ozon_status(array $o): string {
    $out = [];
    foreach ($o['ozon']['postings'] ?? [] as $pn) {
        $r = ozon('/v3/posting/fbs/get', ['posting_number' => $pn]);
        $st = $r['result']['status'] ?? '?';
        $o['ozon']['posting_status'][$pn] = ['status' => $st, 'substatus' => $r['result']['substatus'] ?? '', 'at' => time()];
        $out[] = $pn . ': ' . $st;
    }
    order_save($o);
    return $out ? 'Статусы: ' . implode('; ', $out) : 'Отправления ещё не созданы — проверьте позже.';
}

// ---------- список ----------
$flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
$tok = is_file(ozon_tokens_file()) ? json_decode((string)file_get_contents(ozon_tokens_file()), true) : null;
$html = '<form method="post" style="float:right"><input type="hidden" name="csrf" value="' . $csrf . '"><button class="g" name="logout" value="1">Выйти</button></form><h1>Заказы с сайта</h1>'
    . '<p class="m">Ozon: ' . ($tok ? 'подключён, повторно подтвердить доступ до ' . date('d.m.Y', (int)$tok['refresh_expires_at']) : '<b>не подключён</b>') . '</p>'
    . ($flash ? '<div class="f">' . $h($flash) . '</div>' : '');
foreach (orders_all() as $o) {
    if (!empty($o['hidden'])) continue;
    $d = $o['delivery']; $oz = $o['ozon'] ?? [];
    $sum = array_sum(array_map(fn($i) => $i['price'] * $i['qty'], $o['items']));
    $st = match ($oz['status'] ?? '') { 'sent' => '<span class="st ok">в Ozon № ' . $h($oz['order_number']) . '</span>', 'waiting_payment' => '<span class="st w">ждёт оплаты</span>', default => '<span class="st">без доставки Ozon</span>' };
    if (!empty($oz['error']) && ($oz['status'] ?? '') !== 'sent') $st .= ' <span class="st e">ошибка</span>';
    $dl = !$d ? '—' : ($d['type'] === 'pvz' ? 'ПВЗ: ' . $h($d['point_name'] . ', ' . $d['point_address']) : 'Курьер: ' . $h(implode(', ', array_filter([$d['address']['city'], $d['address']['street'], $d['address']['house_number'], $d['address']['apartment'] ? 'кв. ' . $d['address']['apartment'] : '']))))
        . ' · ' . number_format((int)$d['price'], 0, ',', ' ') . ' ₽';
    $its = implode('<br>', array_map(fn($i) => $h($i['name']) . ' × ' . (int)$i['qty'] . ' — ' . number_format($i['price'] * $i['qty'], 0, ',', ' ') . ' ₽', $o['items']));
    $btn = '';
    if ($d && ($oz['status'] ?? '') === 'waiting_payment') $btn .= '<form method="post" onsubmit="return confirm(\'Оплата получена? Заказ будет создан в Ozon, отменить можно только через Ozon.\')"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="id" value="' . $h($o['id']) . '"><button name="do" value="send">Оплачено — передать в Ozon</button></form> ';
    if (($oz['status'] ?? '') === 'sent') $btn .= '<form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="id" value="' . $h($o['id']) . '"><button class="g" name="do" value="status">Обновить статус</button></form> ';
    $btn .= '<form method="post"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="id" value="' . $h($o['id']) . '"><button class="g" name="do" value="hide">Скрыть</button></form>';
    $pst = '';
    foreach ($oz['posting_status'] ?? [] as $pn => $ps) $pst .= '<div class="m">' . $h($pn) . ': ' . $h($ps['status']) . ' ' . $h($ps['substatus']) . '</div>';
    $html .= '<div class="o"><h3>' . ($o['ms_order'] ? 'МойСклад № ' . $h($o['ms_order']) : 'Заказ ' . $h($o['id'])) . ' ' . $st . '</h3>'
        . '<div class="m">' . date('d.m.Y H:i', (int)$o['created']) . ' · ' . $h(trim($o['buyer']['first_name'] . ' ' . $o['buyer']['last_name'])) . ' · +' . $h($o['buyer']['phone']) . ($o['buyer']['email'] ? ' · ' . $h($o['buyer']['email']) : '') . '</div>'
        . '<p>' . $its . '<br><b>Товары: ' . number_format($sum, 0, ',', ' ') . ' ₽</b></p><p>Доставка: ' . $dl . '</p>'
        . (!empty($oz['error']) && ($oz['status'] ?? '') !== 'sent' ? '<p class="m">Последняя ошибка: ' . $h($oz['error']) . '</p>' : '') . $pst . $btn . '</div>';
}
layout($html);
