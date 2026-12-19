<?php
declare(strict_types=1);

namespace App;

/**
 * WhatsApp: Evolution API para grupo e conversa (recebe e responde),
 * API oficial da Meta opcional para alertas por modelo aprovado.
 */
final class WhatsApp
{
    public static function sendText(string $to, string $text): bool
    {
        $base = rtrim((string)env('EVOLUTION_URL'), '/');
        $inst = env('EVOLUTION_INSTANCE');
        if (!$base || !$inst) return false;
        try {
            [$st] = Http::request('POST', "$base/message/sendText/" . rawurlencode($inst), ['apikey: ' . env('EVOLUTION_APIKEY')], [
                'number' => $to, 'text' => $text,
            ], 20);
            return $st < 300;
        } catch (\Throwable $e) {
            Db::log('whatsapp', 'envio falhou: ' . $e->getMessage());
            return false;
        }
    }

    /** Alerta para um telefone: usa a API oficial com modelo se configurada, senão a Evolution */
    public static function alert(string $phone, string $text): bool
    {
        if (env('META_WA_TOKEN') && env('META_WA_PHONE_ID') && env('META_WA_TEMPLATE')) {
            try {
                [$st] = Http::request('POST', 'https://graph.facebook.com/v21.0/' . env('META_WA_PHONE_ID') . '/messages', [
                    'Authorization: Bearer ' . env('META_WA_TOKEN'),
                ], [
                    'messaging_product' => 'whatsapp', 'to' => $phone, 'type' => 'template',
                    'template' => ['name' => env('META_WA_TEMPLATE'), 'language' => ['code' => 'pt_BR'],
                        'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => mb_substr($text, 0, 900)]]]]],
                ], 20);
                if ($st < 300) return true;
            } catch (\Throwable $e) {
                Db::log('whatsapp_meta', $e->getMessage());
            }
        }
        return self::sendText($phone, $text);
    }

    /** Webhook da Evolution (evento messages.upsert) */
    public static function webhook(array $payload): array
    {
        $event = strtolower(str_replace('_', '.', (string)($payload['event'] ?? '')));
        if ($event !== 'messages.upsert') return ['ignorado' => $event];
        $d = $payload['data'] ?? [];
        if (isset($d[0])) $d = $d[0];
        $key = $d['key'] ?? [];
        if (!empty($key['fromMe'])) return ['ignorado' => 'fromMe'];
        $jid = (string)($key['remoteJid'] ?? '');
        $isGroup = str_ends_with($jid, '@g.us');
        $msg = $d['message'] ?? [];
        $text = trim((string)($msg['conversation'] ?? $msg['extendedTextMessage']['text'] ?? $msg['imageMessage']['caption'] ?? ''));
        $hasImage = isset($msg['imageMessage']);
        $doc = $msg['documentMessage'] ?? $msg['documentWithCaptionMessage']['message']['documentMessage'] ?? null;
        $hasPdf = $doc && str_contains((string)($doc['mimetype'] ?? ''), 'pdf');
        $senderJid = $isGroup ? (string)($key['participantAlt'] ?? $key['participant'] ?? $d['participant'] ?? '') : (string)($key['remoteJidAlt'] ?? $jid);
        if (!str_contains($senderJid, '@s.whatsapp.net') && !empty($d['senderPn'])) $senderJid = (string)$d['senderPn'];
        $phone = preg_replace('/\D/', '', explode('@', $senderJid)[0]);
        $user = $phone ? self::userByPhone($phone) : null;

        // Vincular grupo: "vincular ABC123"
        if (preg_match('/^vincular\s+([A-Z0-9]{6})$/iu', $text, $m)) {
            $h = Db::one('SELECT id, name FROM households WHERE invite_code = ?', [strtoupper($m[1])]);
            if (!$h) return self::reply($jid, 'Código não encontrado. Veja o código em Mais > Família no app.');
            if ($isGroup) {
                Db::exec('UPDATE households SET wa_group_jid = ? WHERE id = ?', [$jid, $h['id']]);
                return self::reply($jid, "✅ Grupo ligado à *{$h['name']}*.\nÉ só mandar o que precisa comprar, ex.: _acabou o arroz e 2 leites_.\nComandos: *lista*, *ofertas*, *onde comprar*.");
            }
            if ($phone && !$user) {
                return self::reply($jid, 'Cadastre este número no app (Mais > Meu perfil) para usar pelo WhatsApp.');
            }
        }

        $householdId = null;
        if ($isGroup) {
            $householdId = Db::value('SELECT id FROM households WHERE wa_group_jid = ?', [$jid]);
            // Grupo que não é de família = grupo de mercado: só lê encartes, nunca responde
            if (!$householdId) return self::flyerSource($jid, true, $d, $msg, $text, $hasImage, $hasPdf);
        } elseif ($user) {
            $householdId = $user['household_id'];
        } elseif ($hasImage || $hasPdf || Db::value('SELECT 1 FROM flyer_sources WHERE jid = ?', [$jid])) {
            // Contato de mercado (lista de transmissão) mandando encarte
            return self::flyerSource($jid, false, $d, $msg, $text, $hasImage, $hasPdf);
        } else {
            return self::reply($jid, "Olá! Sou o assistente do *AI10x Compras*.\nPara usar, crie sua conta no app e cadastre este número no seu perfil.\n" . env('APP_URL', ''));
        }
        $householdId = (int)$householdId;
        $userId = $user['id'] ?? null;
        $lower = mb_strtolower(Text::norm($text));

        // Cupom fiscal: link do QR Code
        if (preg_match('#https?://\S*(nfce|fazenda|sefaz|nfe)\S*#i', $text, $m)) {
            try {
                $r = Receipts::importUrl($m[0], $householdId, $userId);
                return self::reply($jid, self::receiptSummary($r));
            } catch (\Throwable $e) {
                return self::reply($jid, '⚠️ ' . $e->getMessage());
            }
        }
        // Foto de cupom
        if ($hasImage && preg_match('/(nota|cupom)/i', $text)) {
            try {
                $media = self::downloadMedia($d);
                $r = Receipts::importPhoto($media['bin'], $media['mime'], $householdId, $userId);
                return self::reply($jid, self::receiptSummary($r));
            } catch (\Throwable $e) {
                return self::reply($jid, '⚠️ Não consegui ler a foto: ' . $e->getMessage());
            }
        }
        if ($text === '') return ['ignorado' => 'sem texto'];

        if (preg_match('/^(lista|ver lista|minha lista|a lista)$/', $lower)) {
            return self::reply($jid, Lists::asText($householdId));
        }
        if (preg_match('/^(onde comprar|qual mercado|onde compro|vou ao mercado|vou no mercado|to indo ao mercado|estou indo ao mercado)/', $lower)) {
            return self::reply($jid, self::whereText($householdId));
        }
        if (preg_match('/^(ofertas|promocoes|promocao)$/', $lower)) {
            return self::reply($jid, self::offersText($householdId));
        }
        if (preg_match('/^(limpar|zerar|nova lista|finalizar lista)/', $lower)) {
            Lists::finish($householdId);
            return self::reply($jid, '🧾 Lista finalizada. Os itens não comprados passaram para a nova lista.');
        }
        if (preg_match('/^(tirar|remover|apagar|cancela|cancelar)\s+(.+)$/', $lower, $m)) {
            $listId = Lists::current($householdId);
            $n = Db::exec('DELETE FROM list_items WHERE list_id = ? AND NOT checked AND (lower(text) LIKE ? OR product_id IN (SELECT id FROM products WHERE norm_name LIKE ?))', [
                $listId, '%' . $m[2] . '%', '%' . $m[2] . '%',
            ]);
            return self::reply($jid, $n ? "🗑️ Tirei $n item(ns) da lista." : 'Não achei esse item na lista.');
        }
        if (preg_match('/^(ajuda|menu|comandos|oi|ola)$/', $lower)) {
            return self::reply($jid, "🛒 *AI10x Compras*\n• Mande os itens: _acabou o café, 2kg de batata_\n• *lista* — ver a lista\n• *ofertas* — promoções das suas marcas\n• *onde comprar* — melhor mercado pra lista\n• *tirar café* — remove item\n• *limpar* — finaliza a lista\n• Mande o link do QR Code do cupom (ou a foto com a legenda _nota_) para registrar a compra");
        }

        $items = Lists::parseText($text);
        if (!$items) {
            return $isGroup ? ['ignorado' => 'conversa'] : self::reply($jid, 'Não entendi. Mande *ajuda* para ver o que eu faço.');
        }
        $added = Lists::add($householdId, $items, 'whatsapp', $userId);
        $best = Insights::bestPrices($householdId, array_filter(array_map(fn($i) => Lists::matchKnown($householdId, $i['text']), $items)));
        $extra = '';
        foreach ($best as $b) {
            if ($b['source'] === 'encarte') {
                $nome = Db::value('SELECT name FROM products WHERE id = ?', [$b['product_id']]);
                $extra .= sprintf("\n🔥 %s em oferta: R$ %s no %s", $nome, number_format((float)$b['price'], 2, ',', '.'), $b['store_name']);
            }
        }
        return self::reply($jid, '✅ Anotado: ' . implode(', ', $added) . $extra);
    }

    /** Registra o grupo/contato de mercado e lê o encarte se ele já estiver ligado a um mercado */
    private static function flyerSource(string $jid, bool $isGroup, array $d, array $msg, string $text, bool $hasImage, bool $hasPdf): array
    {
        $src = Db::one('SELECT * FROM flyer_sources WHERE jid = ?', [$jid]);
        if (!$src) {
            $name = $isGroup ? self::groupName($jid) : ($d['pushName'] ?? null);
            Db::insert('flyer_sources', ['jid' => $jid, 'name' => $name ? mb_substr($name, 0, 160) : null]);
            $src = Db::one('SELECT * FROM flyer_sources WHERE jid = ?', [$jid]);
        }
        $isOffersText = !$hasImage && !$hasPdf && preg_match('/R\$\s*\d/u', $text) && mb_strlen($text) > 40;
        if (!$hasImage && !$hasPdf && !$isOffersText) return ['ignorado' => 'grupo de mercado: sem encarte'];
        Db::exec('UPDATE flyer_sources SET last_media_at = now(), media_count = media_count + 1 WHERE id = ?', [$src['id']]);
        if (!$src['store_id'] || !$src['active']) return ['ignorado' => 'fonte de encarte ainda não ligada a um mercado'];
        try {
            if ($isOffersText) {
                $media = ['text', $text, 'text/plain', 'whatsapp'];
            } else {
                $m = self::downloadMedia($d);
                $media = $hasPdf ? ['pdf', $m['bin'], 'application/pdf', 'whatsapp'] : ['image', $m['bin'], $m['mime'], 'whatsapp'];
            }
            $r = Flyers::process((int)$src['store_id'], null, $media);
            Db::log('encarte_whatsapp', ($src['name'] ?? $jid) . ': ' . ($r['novo'] ? $r['ofertas'] . ' ofertas' : 'repetido'));
            return ['encarte' => $r];
        } catch (\Throwable $e) {
            Db::log('encarte_whatsapp', ($src['name'] ?? $jid) . ': erro - ' . $e->getMessage());
            return ['erro' => $e->getMessage()];
        }
    }

    private static function groupName(string $jid): ?string
    {
        $base = rtrim((string)env('EVOLUTION_URL'), '/');
        if (!$base) return null;
        try {
            [$st, $body] = Http::request('GET', "$base/group/findGroupInfos/" . rawurlencode((string)env('EVOLUTION_INSTANCE')) . '?groupJid=' . rawurlencode($jid), [
                'apikey: ' . env('EVOLUTION_APIKEY'),
            ], null, 10);
            return $st < 300 ? (json_decode($body, true)['subject'] ?? null) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function userByPhone(string $phone): ?array
    {
        // aceita com e sem o 9º dígito
        $variants = [$phone];
        if (strlen($phone) === 13) $variants[] = substr($phone, 0, 4) . substr($phone, 5);
        if (strlen($phone) === 12) $variants[] = substr($phone, 0, 4) . '9' . substr($phone, 4);
        $in = implode(',', array_fill(0, count($variants), '?'));
        return Db::one("SELECT id, household_id, name FROM users WHERE phone IN ($in) LIMIT 1", $variants);
    }

    private static function downloadMedia(array $d): array
    {
        $base = rtrim((string)env('EVOLUTION_URL'), '/');
        [$st, $body] = Http::request('POST', "$base/chat/getBase64FromMediaMessage/" . rawurlencode((string)env('EVOLUTION_INSTANCE')), [
            'apikey: ' . env('EVOLUTION_APIKEY'),
        ], ['message' => ['key' => ['id' => $d['key']['id']]], 'convertToMp4' => false], 60);
        $j = json_decode($body, true);
        if ($st >= 300 || empty($j['base64'])) throw new \RuntimeException('mídia indisponível');
        return ['bin' => base64_decode($j['base64']), 'mime' => $j['mimetype'] ?? 'image/jpeg'];
    }

    private static function reply(string $jid, string $text): array
    {
        self::sendText($jid, $text);
        return ['respondido' => true];
    }

    private static function receiptSummary(array $r): string
    {
        $rc = $r['receipt'];
        if ($r['duplicado']) return '🧾 Esse cupom já estava registrado.';
        $up = 0;
        $down = 0;
        foreach ($rc['items'] as $it) {
            if ($it['preco_anterior'] === null) continue;
            if ((float)$it['unit_price'] > (float)$it['preco_anterior'] + 0.01) $up++;
            if ((float)$it['unit_price'] < (float)$it['preco_anterior'] - 0.01) $down++;
        }
        return sprintf(
            "🧾 Compra registrada: *%s*\n%d itens — R$ %s\n%s",
            $rc['store_name'] ?? 'mercado',
            count($rc['items']),
            number_format((float)$rc['total'], 2, ',', '.'),
            ($up || $down) ? "📈 $up subiram e 📉 $down baixaram desde a última compra." : 'Primeira vez que vejo esses preços, vou acompanhar.'
        );
    }

    private static function whereText(int $householdId): string
    {
        $w = Insights::whereToBuy($householdId);
        if (!$w['mercados']) return "Ainda não tenho preços dos itens da sua lista. Assim que eu ler os encartes ou você registrar notas, eu indico o melhor mercado.";
        $lines = ['🧭 *Onde comprar sua lista*'];
        foreach (array_slice($w['mercados'], 0, 3) as $i => $m) {
            $lines[] = sprintf(
                "%s *%s*%s\n   %d de %d itens com preço — R$ %s",
                ['🥇', '🥈', '🥉'][$i],
                $m['name'],
                $m['distance_km'] !== null ? ' (' . number_format((float)$m['distance_km'], 1, ',', '') . ' km)' : '',
                $m['itens_com_preco'],
                $w['total_itens'],
                number_format($m['total_estimado'], 2, ',', '.')
            );
        }
        return implode("\n", $lines);
    }

    private static function offersText(int $householdId): string
    {
        $o = Insights::offers($householdId);
        $list = array_slice(array_merge($o['suas_marcas'], $o['similares']), 0, 10);
        if (!$list) $list = array_slice($o['outras'], 0, 8);
        if (!$list) return 'Ainda não tenho encartes válidos dos mercados perto de você.';
        $lines = ['🔥 *Ofertas perto de você*'];
        foreach ($list as $r) {
            $lines[] = sprintf('• %s%s — R$ %s no %s%s', $r['name'], $r['brand'] ? ' ' . $r['brand'] : '', number_format((float)$r['price'], 2, ',', '.'), $r['store_name'], $r['na_lista'] ? ' ✅ na lista' : '');
        }
        return implode("\n", $lines);
    }
}
