<?php
/**
 * Подключение аккаунта Ozon (OAuth). Один раз:
 *   1) откройте https://api.про100столешница.рф/ozon_oauth.php?start=КЛЮЧ_АДМИНА
 *   2) подтвердите доступ в кабинете Ozon — Ozon вернёт сюда код, скрипт сохранит токены.
 */
declare(strict_types=1);
require __DIR__ . '/ozon_lib.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
$stateFile = $DATA_DIR . '/ozon_oauth_state';

function page(string $title, string $body): never {
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . htmlspecialchars($title) . '</title>'
        . '<body style="font:16px/1.5 system-ui,sans-serif;max-width:640px;margin:40px auto;padding:0 20px"><h2>' . htmlspecialchars($title) . '</h2>' . $body . '</body>';
    exit;
}

if (empty($CFG['ozon_client_id']) || empty($CFG['ozon_client_secret'])) {
    page('Ozon не настроен', '<p>Впишите ozon_client_id и ozon_client_secret в файл ms_config.php на хостинге.</p>');
}

$form = '<form method="post" action="ozon_oauth.php" style="margin-top:16px"><input type="password" name="start" placeholder="Пароль менеджера (admin_key)" autocomplete="current-password" style="font:inherit;padding:10px;border:1px solid #ccc;border-radius:10px;width:280px"> '
    . '<button style="font:inherit;font-weight:700;border:0;border-radius:999px;padding:10px 18px;background:#ffd10a;cursor:pointer">Подключить Ozon</button></form>';
$start = $_POST['start'] ?? $_GET['start'] ?? null;
if ($start !== null) {
    usleep(400000);
    $want = trim((string)($CFG['admin_key'] ?? ''));
    if ($want === '') page('Нет доступа', '<p>В ms_config.php не задан admin_key.</p>');
    if (!hash_equals($want, trim((string)$start))) page('Нет доступа', '<p>Пароль не совпадает с admin_key из ms_config.php (там ' . mb_strlen($want) . ' симв.). Проверьте раскладку и регистр.</p>' . $form);
    $state = bin2hex(random_bytes(16));
    file_put_contents($stateFile, $state . "\n" . time(), LOCK_EX);
    $url = 'https://seller.ozon.ru/app/appstore/oauth/authorize?' . http_build_query([
        'response_type' => 'code', 'access_type' => 'offline', 'client_id' => $CFG['ozon_client_id'],
        'redirect_uri' => ozon_redirect_uri(), 'scope' => $CFG['ozon_scopes'] ?? OZON_SCOPES, 'state' => $state, 'prompt' => 'select_company',
    ], '', '&', PHP_QUERY_RFC3986);
    header('Location: ' . $url, true, 302);
    exit;
}

if (isset($_GET['code'])) {
    [$saved, $ts] = array_pad(explode("\n", (string)@file_get_contents($stateFile)), 2, '0');
    if ($saved === '' || !hash_equals($saved, (string)($_GET['state'] ?? '')) || time() - (int)$ts > 900) {
        page('Ошибка подключения', '<p>Ссылка устарела. Начните подключение заново.</p>');
    }
    @unlink($stateFile);
    try {
        $t = ozon_token_request(['grant_type' => 'authorization_code', 'code' => (string)$_GET['code'], 'redirect_uri' => ozon_redirect_uri()]);
        if (empty($t['refresh_token'])) throw new RuntimeException('Ozon не вернул refresh_token');
        ozon_save_tokens($t);
        // проверка: список пунктов выдачи доступен
        $ok = '';
        try { $r = ozon('/v1/delivery/point/list', []); $ok = '<p>Проверка: Ozon вернул ' . count($r['points'] ?? []) . ' пунктов выдачи.</p>'; }
        catch (Throwable $e) { $ok = '<p>Токены сохранены, но проверочный запрос не прошёл: ' . htmlspecialchars($e->getMessage()) . '</p>'; }
        page('Ozon подключён', '<p>Аккаунт продавца подключён, доставка Ozon на сайте заработает сразу.</p>' . $ok);
    } catch (Throwable $e) {
        page('Ошибка подключения', '<p>' . htmlspecialchars($e->getMessage()) . '</p>');
    }
}

if (isset($_GET['error'])) page('Доступ не выдан', '<p>Ozon ответил: ' . htmlspecialchars((string)$_GET['error']) . '</p>');

$f = ozon_tokens_file();
$st = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
page('Ozon Доставка', $st ? '<p>Подключено ' . date('d.m.Y H:i', (int)$st['saved_at']) . '. Повторное подключение понадобится не раньше ' . date('d.m.Y', (int)$st['refresh_expires_at']) . '.</p>' : '<p>Ещё не подключено. Введите пароль менеджера — откроется Ozon для подтверждения доступа.</p>' . $form);
