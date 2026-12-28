<?php
// Файл ms_config.php лежит на хостинге уровнем выше папки сайта (www/ms_config.php) и в интернет не отдаётся.
return [
    // Токен МоегоСклада: Настройки → Токены
    'ms_token' => 'ВСТАВЬТЕ_ТОКЕН',

    // Ozon Доставка: частное приложение в кабинете Ozon (Настройки → Приложения и разрешения)
    'ozon_client_id' => '',
    'ozon_client_secret' => '',
    // Ключ для входа в admin.php и подключения Ozon (придумайте сами, не короче 12 символов)
    'admin_key' => '',
    // Ключ JavaScript API Яндекс Карт (developer.tech.yandex.ru), с ограничением по адресу сайта
    'yandex_maps_key' => '',

    // Сайты, с которых принимаются заказы
    'allowed_origins' => [
        'https://ekoplastufa-coder.github.io',
        'https://xn--100-8cdystrddgmro9d3a.xn--p1ai',
        'https://www.xn--100-8cdystrddgmro9d3a.xn--p1ai',
    ],
    // Куда слать копию каждого заказа (пусто — не слать)
    'notify_email' => '',
    'from_email' => 'noreply@xn--100-8cdystrddgmro9d3a.xn--p1ai',
    'max_orders_per_hour' => 5,
    'salt' => 'замените-на-случайную-строку',
];
