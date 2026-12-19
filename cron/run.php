<?php
// Uso (cron do aaPanel):
//   php /www/wwwroot/compras.ai10x.com.br/cron/run.php encartes   (todo dia às 6h)
//   php /www/wwwroot/compras.ai10x.com.br/cron/run.php alertas    (a cada 2 horas, 8h-21h)
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
set_time_limit(0);
$job = $argv[1] ?? '';
$out = match ($job) {
    'encartes' => App\Flyers::daily(),
    'alertas' => App\Push::promoAlerts(),
    'vapid' => (function () {
        $k = App\WebPush::createKeys();
        return ["VAPID_PUBLIC_KEY={$k['publicKey']}", "VAPID_PRIVATE_KEY={$k['privateKey']}"];
    })(),
    default => ['Uso: php cron/run.php encartes|alertas|vapid'],
};
echo implode(PHP_EOL, (array)$out) . PHP_EOL;
