<?php
/**
 * Доставка Ozon для сайта: карта пунктов выдачи, информация о пункте, расчёт срока и стоимости.
 * POST JSON {action: "map"|"info"|"checkout", ...}
 */
declare(strict_types=1);
require __DIR__ . '/ozon_lib.php';

cors();
rate_limit('ozon', 600);
$in = read_json_body();
$action = (string)($in['action'] ?? '');

try {
    switch ($action) {
        case 'config': // публичный ключ Яндекс Карт (ограничен по адресу сайта в кабинете Яндекса)
            out(200, ['ok' => true, 'ymaps' => (string)($CFG['yandex_maps_key'] ?? '')]);
        case 'map': {
            $v = $in['viewport'] ?? [];
            $n = fn($x, $lo, $hi) => max($lo, min($hi, (float)$x));
            $req = [
                'viewport' => [
                    'left_bottom' => ['lat' => $n($v['lb'][0] ?? 0, -90, 90), 'long' => $n($v['lb'][1] ?? 0, -180, 180)],
                    'right_top' => ['lat' => $n($v['rt'][0] ?? 0, -90, 90), 'long' => $n($v['rt'][1] ?? 0, -180, 180)],
                ],
                'zoom' => (int)$n($in['zoom'] ?? 10, 1, 20),
            ];
            $r = ozon('/v1/delivery/map', $req);
            $cl = [];
            foreach ($r['clusters'] ?? [] as $c) {
                $cl[] = [
                    'lat' => $c['coordinate']['lat'] ?? null, 'lon' => $c['coordinate']['long'] ?? null,
                    'n' => $c['points_count'] ?? count($c['map_point_ids'] ?? []),
                    'ids' => array_slice(array_map('strval', $c['map_point_ids'] ?? []), 0, 50),
                    'vp' => isset($c['viewport']) ? [
                        [$c['viewport']['left_bottom']['lat'] ?? null, $c['viewport']['left_bottom']['long'] ?? null],
                        [$c['viewport']['right_top']['lat'] ?? null, $c['viewport']['right_top']['long'] ?? null],
                    ] : null,
                ];
            }
            out(200, ['ok' => true, 'clusters' => $cl]);
        }
        case 'info': {
            $ids = array_values(array_filter(array_map(fn($x) => preg_replace('/\D/', '', (string)$x), array_slice((array)($in['ids'] ?? []), 0, 50))));
            if (!$ids) out(422, ['ok' => false, 'error' => 'ids']);
            $r = ozon('/v1/delivery/point/info', ['map_point_ids' => $ids]);
            $pts = [];
            foreach ($r['points'] ?? [] as $p) {
                $d = $p['delivery_method'] ?? [];
                $hours = [];
                foreach ($d['working_hours'] ?? [] as $w) $hours[] = $w;
                $pts[] = [
                    'id' => (string)($d['map_point_id'] ?? ''),
                    'enabled' => (bool)($p['enabled'] ?? true),
                    'name' => $d['name'] ?? '',
                    'address' => $d['address'] ?? '',
                    'type' => $d['delivery_type']['name'] ?? '',
                    'lat' => $d['coordinates']['lat'] ?? ($d['coordinates']['latitude'] ?? null),
                    'lon' => $d['coordinates']['long'] ?? ($d['coordinates']['longitude'] ?? null),
                    'rating' => isset($d['pvz_rating']) ? ((float)$d['pvz_rating'] > 5 ? round((float)$d['pvz_rating'] / 100, 1) : (float)$d['pvz_rating']) : null,
                    'storage' => $d['storage_period'] ?? null,
                    'desc' => mb_substr((string)($d['description'] ?? ''), 0, 400),
                    'hours' => $hours,
                ];
            }
            out(200, ['ok' => true, 'points' => $pts]);
        }
        case 'checkout': {
            $items = [];
            foreach (array_slice((array)($in['items'] ?? []), 0, 30) as $it) {
                $items[] = ['sku' => preg_replace('/\D/', '', (string)($it['sku'] ?? '')), 'art' => mb_substr((string)($it['art'] ?? ''), 0, 64), 'qty' => max(1, min(99, (int)($it['qty'] ?? 1)))];
            }
            $d = (array)($in['delivery'] ?? []);
            if (!$items) out(422, ['ok' => false, 'error' => 'items']);
            if (($d['type'] ?? '') === 'courier') {
                if (!is_numeric($d['lat'] ?? null) || !is_numeric($d['lon'] ?? null)) out(422, ['ok' => false, 'error' => 'coords']);
            } elseif (!preg_match('/^\d+$/', (string)($d['point_id'] ?? ''))) {
                out(422, ['ok' => false, 'error' => 'point']);
            }
            $r = ozon('/v2/delivery/checkout', checkout_request($items, $d));
            $s = checkout_summary($r);
            // покупателю не нужны внутренние id — отдаём только то, что показываем
            out(200, ['ok' => true, 'available' => $s['ok'], 'price' => $s['price'], 'from' => $s['from'], 'to' => $s['to'],
                'reasons' => $s['reasons'],
                'slots' => count($s['splits']) === 1 ? array_map(fn($t) => ['id' => $t['id'], 'from' => $t['from'], 'to' => $t['to']], $s['splits'][0]['timeslots']) : [],
                'parts' => count($s['splits'])]);
        }
        default:
            out(400, ['ok' => false, 'error' => 'action']);
    }
} catch (OzonNotConnected $e) {
    out(503, ['ok' => false, 'error' => 'not_connected']);
} catch (Throwable $e) {
    error_log('[pro100 ozon] ' . $e->getMessage());
    out(502, ['ok' => false, 'error' => 'ozon', 'detail' => mb_substr(preg_replace('/Bearer\s+\S+/', 'Bearer ***', $e->getMessage()), 0, 400)]);
}
