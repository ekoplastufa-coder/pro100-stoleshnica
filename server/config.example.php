<?php
// Скопируйте в ms_config.php (на уровень выше папки сайта) или в config.php рядом с order.php
return [
    // Токен МоегоСклада: Настройки → Токены (только для этого сайта, можно отозвать в любой момент)
    'ms_token' => 'ВСТАВЬТЕ_ТОКЕН',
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
