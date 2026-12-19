<?php
declare(strict_types=1);

namespace App;

/** Notificações push (PWA) e alertas de promoção */
final class Push
{
    public static function subscribe(int $userId, array $sub): void
    {
        $endpoint = (string)($sub['endpoint'] ?? '');
        $keys = $sub['keys'] ?? [];
        if (!$endpoint || empty($keys['p256dh']) || empty($keys['auth'])) Http::error('Inscrição inválida.');
        Db::exec(
            'INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth) VALUES (?, ?, ?, ?)
             ON CONFLICT (endpoint) DO UPDATE SET user_id = EXCLUDED.user_id, p256dh = EXCLUDED.p256dh, auth = EXCLUDED.auth',
            [$userId, $endpoint, $keys['p256dh'], $keys['auth']]
        );
    }

    public static function toHousehold(int $householdId, string $title, string $body, string $url = '/'): int
    {
        if (!env('VAPID_PUBLIC_KEY') || !env('VAPID_PRIVATE_KEY')) return 0;
        $subs = Db::all('SELECT ps.* FROM push_subscriptions ps JOIN users u ON u.id = ps.user_id WHERE u.household_id = ?', [$householdId]);
        $payload = json_encode(['title' => $title, 'body' => $body, 'url' => $url], JSON_UNESCAPED_UNICODE);
        $ok = 0;
        foreach ($subs as $s) {
            try {
                $st = WebPush::send($s, $payload);
                if ($st >= 200 && $st < 300) $ok++;
                elseif (in_array($st, [404, 410], true)) Db::exec('DELETE FROM push_subscriptions WHERE id = ?', [$s['id']]);
                else Db::log('push', "status $st para {$s['endpoint']}");
            } catch (\Throwable $e) {
                Db::log('push', $e->getMessage());
            }
        }
        return $ok;
    }

    /**
     * Rotina de alertas: oferta nova de produto que está na lista ou que a casa compra,
     * mais barata que o menor preço que ela já pagou (ou 10% abaixo da média).
     */
    public static function promoAlerts(): array
    {
        $log = [];
        foreach (Db::all('SELECT id FROM households') as $h) {
            $hid = (int)$h['id'];
            $rows = Db::all(
                "SELECT p.id AS price_id, p.price, p.product_id, pr.name, pr.brand, s.name AS store_name,
                        (SELECT min(x.price) FROM prices x WHERE x.product_id = p.product_id AND x.source = 'nota' AND x.household_id = ?) AS menor_pago,
                        (SELECT avg(x.price) FROM prices x WHERE x.product_id = p.product_id AND x.id <> p.id) AS media,
                        EXISTS (SELECT 1 FROM list_items li JOIN shopping_lists sl ON sl.id = li.list_id
                                 WHERE sl.household_id = ? AND sl.status = 'aberta' AND li.product_id = p.product_id AND NOT li.checked) AS na_lista
                   FROM prices p JOIN products pr ON pr.id = p.product_id JOIN stores s ON s.id = p.store_id
                   JOIN household_stores hs ON hs.store_id = p.store_id AND hs.household_id = ?
                  WHERE p.source = 'encarte' AND p.observed_at > now() - interval '1 day'
                    AND NOT EXISTS (SELECT 1 FROM alerts_sent a WHERE a.household_id = ? AND a.price_id = p.id)
                    AND (p.product_id IN (SELECT ri.product_id FROM receipt_items ri JOIN receipts r ON r.id = ri.receipt_id WHERE r.household_id = ?)
                         OR p.product_id IN (SELECT li.product_id FROM list_items li JOIN shopping_lists sl ON sl.id = li.list_id WHERE sl.household_id = ? AND sl.status = 'aberta'))",
                [$hid, $hid, $hid, $hid, $hid, $hid]
            );
            $alerts = [];
            foreach ($rows as $r) {
                $price = (float)$r['price'];
                $good = $r['na_lista']
                    || ($r['menor_pago'] !== null && $price < (float)$r['menor_pago'] - 0.01)
                    || ($r['media'] !== null && $price <= (float)$r['media'] * 0.9);
                Db::exec('INSERT INTO alerts_sent (household_id, product_id, price_id) VALUES (?, ?, ?) ON CONFLICT DO NOTHING', [$hid, $r['product_id'], $r['price_id']]);
                if ($good) $alerts[] = $r;
            }
            if (!$alerts) continue;
            usort($alerts, fn($a, $b) => $b['na_lista'] <=> $a['na_lista']);
            $first = $alerts[0];
            $title = count($alerts) > 1 ? '🔥 ' . count($alerts) . ' ofertas dos seus produtos' : '🔥 ' . $first['name'] . ' em oferta';
            $body = implode(' • ', array_map(fn($a) => $a['name'] . ' R$ ' . number_format((float)$a['price'], 2, ',', '.') . ' (' . $a['store_name'] . ')', array_slice($alerts, 0, 4)));
            $sent = self::toHousehold($hid, $title, $body, '/#ofertas');
            if (env('ALERTS_WHATSAPP', 'true') === 'true') {
                foreach (Db::all('SELECT phone FROM users WHERE household_id = ? AND phone IS NOT NULL', [$hid]) as $u) {
                    WhatsApp::alert($u['phone'], $title . "\n" . str_replace(' • ', "\n", $body));
                }
            }
            $log[] = "casa $hid: " . count($alerts) . " alertas, push=$sent";
        }
        Db::log('alertas', implode("\n", $log) ?: 'nenhum alerta');
        return $log;
    }
}
