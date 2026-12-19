<?php
declare(strict_types=1);

namespace App;

/**
 * Importa cupom fiscal (NFC-e) pelo link do QR Code, consultando a página
 * pública da Sefaz, ou pela foto do cupom (lida com IA).
 */
final class Receipts
{
    public static function keyFromUrl(string $url): ?string
    {
        if (preg_match('/[?&]p=(\d{44})/', $url, $m)) return $m[1];
        if (preg_match('/[?&]chNFe=(\d{44})/i', $url, $m)) return $m[1];
        if (preg_match('/(\d{44})/', preg_replace('/\s/', '', $url), $m)) return $m[1];
        return null;
    }

    public static function importUrl(string $url, int $householdId, ?int $userId): array
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) Http::error('Esse QR Code não parece ser de um cupom fiscal.');
        $key = self::keyFromUrl($url);
        if ($key && ($id = Db::value('SELECT id FROM receipts WHERE access_key = ? AND household_id = ?', [$key, $householdId]))) {
            return ['duplicado' => true, 'receipt' => self::get((int)$id, $householdId)];
        }
        [$status, $html] = Http::request('GET', $url, null, null, 40);
        if ($status >= 400 || strlen($html) < 500) {
            throw new \RuntimeException('A Sefaz não respondeu agora. Tente de novo em alguns minutos ou envie a foto do cupom.');
        }
        $data = self::parseHtml($html);
        if (!$data['items']) {
            // Layout diferente: a IA lê o HTML
            $data = self::parseWithAi(strip_tags(preg_replace('#<(script|style)[^>]*>.*?</\1>#si', '', $html)));
        }
        if (!$data['items']) throw new \RuntimeException('Não consegui ler os itens desse cupom.');
        $data['access_key'] = $data['access_key'] ?? $key;
        $data['source_url'] = $url;
        return ['duplicado' => false, 'receipt' => self::save($data, $householdId, $userId)];
    }

    public static function importPhoto(string $binary, string $mime, int $householdId, ?int $userId): array
    {
        $out = OpenAI::json(
            self::aiPrompt(),
            [['type' => 'text', 'text' => 'Leia este cupom fiscal de supermercado.'], OpenAI::image($binary, $mime)]
        );
        $data = self::normalizeAi($out);
        if (!$data['items']) throw new \RuntimeException('Não consegui ler os itens da foto. Tente uma foto mais nítida.');
        if ($data['access_key'] && ($id = Db::value('SELECT id FROM receipts WHERE access_key = ? AND household_id = ?', [$data['access_key'], $householdId]))) {
            return ['duplicado' => true, 'receipt' => self::get((int)$id, $householdId)];
        }
        return ['duplicado' => false, 'receipt' => self::save($data, $householdId, $userId)];
    }

    /** Layout padrão do portal NFC-e (RJ, SP, MG e a maioria dos estados) */
    public static function parseHtml(string $html): array
    {
        $out = ['store_name' => null, 'cnpj' => null, 'address' => null, 'items' => [], 'total' => null, 'discount' => 0.0, 'purchased_at' => null, 'access_key' => null];
        libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xp = new \DOMXPath($dom);
        $txt = fn(?\DOMNode $n) => $n ? trim(preg_replace('/\s+/u', ' ', str_replace("\xc2\xa0", ' ', $n->textContent))) : '';

        $out['store_name'] = $txt($xp->query('//*[@id="u20"]')->item(0)) ?: null;
        foreach ($xp->query('//*[contains(@class,"txtCenter")]//div[contains(@class,"text")]') as $div) {
            $t = $txt($div);
            if (preg_match('/CNPJ[:\s]*([\d.\/-]{14,20})/i', $t, $m)) $out['cnpj'] = preg_replace('/\D/', '', $m[1]);
            elseif ($out['cnpj'] && !$out['address'] && strlen($t) > 10) $out['address'] = $t;
        }
        if (!$out['cnpj'] && preg_match('/CNPJ[:\s]*([\d.\/-]{14,20})/i', $html, $m)) $out['cnpj'] = preg_replace('/\D/', '', $m[1]);

        foreach ($xp->query('//table[@id="tabResult"]//tr') as $tr) {
            $name = $txt($xp->query('.//*[contains(@class,"txtTit")]', $tr)->item(0));
            if ($name === '' || stripos($name, 'Vl. Total') === 0) continue;
            $code = preg_replace('/\D/', '', $txt($xp->query('.//*[contains(@class,"RCod")]', $tr)->item(0)));
            $qty = Text::money(preg_replace('/Qtde\.?:/i', '', $txt($xp->query('.//*[contains(@class,"Rqtd")]', $tr)->item(0))));
            $unit = trim(preg_replace('/UN:/i', '', $txt($xp->query('.//*[contains(@class,"RUN")]', $tr)->item(0))));
            $unitPrice = Text::money(preg_replace('/Vl\.? ?Unit\.?:/i', '', $txt($xp->query('.//*[contains(@class,"RvlUnit")]', $tr)->item(0))));
            $total = Text::money($txt($xp->query('.//*[contains(@class,"valor")]', $tr)->item(0)));
            if ($total <= 0 && $unitPrice > 0) $total = round($unitPrice * max($qty, 1), 2);
            $out['items'][] = [
                'name' => $name, 'code' => $code ?: null, 'quantity' => $qty ?: 1, 'unit' => strtoupper($unit ?: 'UN'),
                'unit_price' => $unitPrice ?: ($qty ? round($total / $qty, 3) : $total), 'total' => $total,
            ];
        }

        foreach ($xp->query('//*[@id="totalNota"]//div[@id="linhaTotal"]') as $line) {
            $label = mb_strtolower($txt($xp->query('.//label', $line)->item(0)));
            $val = Text::money($txt($xp->query('.//span', $line)->item(0)));
            if (str_contains($label, 'desconto')) $out['discount'] = $val;
            if (str_contains($label, 'a pagar')) $out['total'] = $val;
            if ($out['total'] === null && str_contains($label, 'valor total')) $out['total'] = $val;
        }
        if (preg_match('/Emiss[ãa]o:\s*<\/strong>\s*(\d{2}\/\d{2}\/\d{4})\s*(\d{2}:\d{2}:\d{2})?/iu', $html, $m)
            || preg_match('/Emiss[ãa]o:?\s*(\d{2}\/\d{2}\/\d{4})\s*(\d{2}:\d{2}:\d{2})?/iu', strip_tags($html), $m)) {
            $d = \DateTime::createFromFormat('d/m/Y H:i:s', $m[1] . ' ' . ($m[2] ?? '12:00:00'));
            if ($d) $out['purchased_at'] = $d->format('c');
        }
        $chave = $txt($xp->query('//*[contains(@class,"chave")]')->item(0));
        if ($chave && strlen(preg_replace('/\D/', '', $chave)) === 44) $out['access_key'] = preg_replace('/\D/', '', $chave);
        return $out;
    }

    private static function aiPrompt(): string
    {
        return 'Você extrai dados de cupons fiscais brasileiros (NFC-e / SAT). Responda só JSON no formato: '
            . '{"store_name":"","cnpj":"só números","address":"","purchased_at":"AAAA-MM-DDTHH:MM:SS","access_key":"44 dígitos ou vazio",'
            . '"total":0.0,"discount":0.0,"items":[{"name":"descrição como no cupom","code":"código/EAN ou vazio","quantity":1,"unit":"UN ou KG","unit_price":0.0,"total":0.0}]}. '
            . 'Use ponto como separador decimal. Inclua todos os itens. Não invente itens ilegíveis.';
    }

    private static function parseWithAi(string $text): array
    {
        $text = mb_substr(preg_replace('/\s+/u', ' ', $text), 0, 30000);
        return self::normalizeAi(OpenAI::json(self::aiPrompt(), $text));
    }

    private static function normalizeAi(array $o): array
    {
        $items = [];
        foreach ($o['items'] ?? [] as $it) {
            if (empty($it['name'])) continue;
            $qty = (float)($it['quantity'] ?? 1) ?: 1;
            $total = (float)($it['total'] ?? 0);
            $unitPrice = (float)($it['unit_price'] ?? 0) ?: ($total / $qty);
            $items[] = ['name' => $it['name'], 'code' => preg_replace('/\D/', '', (string)($it['code'] ?? '')) ?: null,
                'quantity' => $qty, 'unit' => strtoupper($it['unit'] ?? 'UN'), 'unit_price' => round($unitPrice, 3),
                'total' => $total ?: round($unitPrice * $qty, 2)];
        }
        $key = preg_replace('/\D/', '', (string)($o['access_key'] ?? ''));
        return [
            'store_name' => $o['store_name'] ?? null, 'cnpj' => preg_replace('/\D/', '', (string)($o['cnpj'] ?? '')) ?: null,
            'address' => $o['address'] ?? null, 'items' => $items, 'total' => isset($o['total']) ? (float)$o['total'] : null,
            'discount' => (float)($o['discount'] ?? 0), 'purchased_at' => $o['purchased_at'] ?? null,
            'access_key' => strlen($key) === 44 ? $key : null,
        ];
    }

    private static function save(array $d, int $householdId, ?int $userId): array
    {
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $storeId = ($d['store_name'] || $d['cnpj'])
                ? Stores::fromCnpj((string)$d['cnpj'], (string)($d['store_name'] ?: 'Mercado'), $d['address'], $householdId)
                : null;
            $total = $d['total'] ?? array_sum(array_column($d['items'], 'total'));
            $when = $d['purchased_at'] ?: date('c');
            $rid = Db::insert('receipts', [
                'household_id' => $householdId, 'store_id' => $storeId, 'access_key' => $d['access_key'],
                'source_url' => $d['source_url'] ?? null, 'total' => $total, 'discount' => $d['discount'] ?? 0,
                'purchased_at' => $when, 'created_by' => $userId,
            ]);
            $list = Lists::current($householdId);
            $pids = [];
            foreach ($d['items'] as $it) {
                $pid = Catalog::resolve($it['name'], ['gtin' => $it['code']], $storeId);
                if ($pid) $pids[] = $pid;
                Db::insert('receipt_items', [
                    'receipt_id' => $rid, 'product_id' => $pid, 'raw_name' => mb_substr($it['name'], 0, 220),
                    'code' => $it['code'] ? mb_substr($it['code'], 0, 20) : null, 'quantity' => $it['quantity'],
                    'unit' => mb_substr($it['unit'], 0, 6), 'unit_price' => $it['unit_price'], 'total' => $it['total'],
                ]);
                if ($pid) {
                    Db::insert('prices', [
                        'product_id' => $pid, 'store_id' => $storeId, 'price' => round((float)$it['unit_price'], 2),
                        'source' => 'nota', 'household_id' => $householdId, 'observed_at' => $when,
                    ]);
                    // marca como comprado na lista aberta
                    Db::exec('UPDATE list_items SET checked = true WHERE list_id = ? AND product_id = ? AND NOT checked', [$list, $pid]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Catalog::aiEnrich($pids);
        return self::get($rid, $householdId);
    }

    public static function get(int $id, int $householdId): array
    {
        $r = Db::one('SELECT r.*, s.name AS store_name FROM receipts r LEFT JOIN stores s ON s.id = r.store_id WHERE r.id = ? AND r.household_id = ?', [$id, $householdId]);
        if (!$r) Http::error('Cupom não encontrado.', 404);
        $r['items'] = Db::all(
            "SELECT ri.*, p.name AS product_name, p.brand, p.image_url, c.name AS category, c.icon,
                    (SELECT pr.price FROM prices pr WHERE pr.product_id = ri.product_id AND pr.household_id = ?
                       AND pr.source = 'nota' AND pr.observed_at < ? ORDER BY pr.observed_at DESC LIMIT 1) AS preco_anterior
               FROM receipt_items ri LEFT JOIN products p ON p.id = ri.product_id LEFT JOIN categories c ON c.id = p.category_id
              WHERE ri.receipt_id = ? ORDER BY ri.id",
            [$householdId, $r['purchased_at'], $id]
        );
        return $r;
    }

    public static function list(int $householdId): array
    {
        return Db::all(
            'SELECT r.id, r.total, r.discount, r.purchased_at, s.name AS store_name,
                    (SELECT count(*) FROM receipt_items WHERE receipt_id = r.id) AS itens
               FROM receipts r LEFT JOIN stores s ON s.id = r.store_id
              WHERE r.household_id = ? ORDER BY r.purchased_at DESC LIMIT 100',
            [$householdId]
        );
    }
}
