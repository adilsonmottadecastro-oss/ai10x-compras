<?php
declare(strict_types=1);

namespace App;

final class Lists
{
    public static function current(int $householdId): int
    {
        $id = Db::value("SELECT id FROM shopping_lists WHERE household_id = ? AND status = 'aberta' ORDER BY id DESC LIMIT 1", [$householdId]);
        return $id ? (int)$id : Db::insert('shopping_lists', ['household_id' => $householdId]);
    }

    public static function items(int $householdId): array
    {
        $listId = self::current($householdId);
        $items = Db::all(
            "SELECT li.id, li.text, li.quantity, li.unit, li.checked, li.source, li.product_id, li.created_at,
                    u.name AS added_by_name, p.name AS product_name, p.brand, p.image_url, p.size_value, p.size_unit,
                    c.slug AS category_slug, c.name AS category, c.icon
               FROM list_items li
               LEFT JOIN products p ON p.id = li.product_id
               LEFT JOIN categories c ON c.id = p.category_id
               LEFT JOIN users u ON u.id = li.added_by
              WHERE li.list_id = ? ORDER BY li.checked, c.name NULLS LAST, li.created_at",
            [$listId]
        );
        foreach ($items as &$it) {
            if ($it['product_id'] || $it['checked']) continue;
            $pid = self::matchKnown($householdId, $it['text']);
            if ($pid) {
                Db::exec('UPDATE list_items SET product_id = ? WHERE id = ?', [$pid, $it['id']]);
                $p = Db::one('SELECT p.name, p.brand, p.image_url, p.size_value, p.size_unit, c.slug, c.name AS category, c.icon FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id = ?', [$pid]);
                $it = array_merge($it, ['product_id' => $pid, 'product_name' => $p['name'], 'brand' => $p['brand'], 'image_url' => $p['image_url'],
                    'size_value' => $p['size_value'], 'size_unit' => $p['size_unit'], 'category_slug' => $p['slug'], 'category' => $p['category'], 'icon' => $p['icon']]);
            }
        }
        unset($it);
        $ids = array_filter(array_column($items, 'product_id'));
        $best = $ids ? Insights::bestPrices($householdId, array_map('intval', $ids)) : [];
        foreach ($items as &$it) $it['melhor_preco'] = $best[(int)$it['product_id']] ?? null;
        return ['list_id' => $listId, 'items' => $items];
    }

    /** Interpreta texto livre ("acabou o arroz, 2 leites e sabão em pó") em itens */
    public static function parseText(string $text): array
    {
        $text = trim($text);
        if ($text === '') return [];
        if (OpenAI::enabled() && (mb_strlen($text) > 25 || preg_match('/\b(e|acabou|comprar|preciso|falta)\b/iu', $text))) {
            try {
                $o = OpenAI::json(
                    'Você transforma mensagens de família sobre compras de mercado em itens de lista. '
                    . 'Responda JSON {"items":[{"name":"nome do produto em português, com marca se citada","quantity":1,"unit":"un|kg|g|l|pct|cx|dz"}],"is_shopping":true}. '
                    . 'Se a mensagem não for sobre itens a comprar, responda {"items":[],"is_shopping":false}. '
                    . 'Exemplos: "acabou o arroz" -> arroz 1 un; "2kg de batata" -> batata 2 kg; "leite ninho 3" -> leite Ninho 3 un.',
                    $text,
                    env('OPENAI_MODEL_FAST', 'gpt-4.1-mini'),
                    30
                );
                $items = [];
                foreach ($o['items'] ?? [] as $it) {
                    if (!empty($it['name'])) {
                        $items[] = ['text' => mb_substr(trim($it['name']), 0, 200), 'quantity' => max(0.001, (float)($it['quantity'] ?? 1)), 'unit' => mb_substr($it['unit'] ?? 'un', 0, 10)];
                    }
                }
                return $items;
            } catch (\Throwable $e) {
                Db::log('lista_ia', $e->getMessage());
            }
        }
        $items = [];
        foreach (preg_split('/[\n,;]+|\s+e\s+/u', $text) as $part) {
            $part = trim(preg_replace('/^(acabou( o| a| os| as)?|comprar|preciso de|falta|-|\*|•)\s*/iu', '', trim($part)));
            if ($part === '') continue;
            $qty = 1;
            $unit = 'un';
            if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(?:(kg|g|l|un|pct|cx|dz)\b)?\s*(?:de\s+)?(.+)$/iu', $part, $m)) {
                $qty = (float)str_replace(',', '.', $m[1]);
                $unit = !empty($m[2]) ? mb_strtolower($m[2]) : 'un';
                $part = $m[3];
            }
            $items[] = ['text' => mb_substr($part, 0, 200), 'quantity' => $qty, 'unit' => $unit];
        }
        return $items;
    }

    public static function add(int $householdId, array $items, string $source, ?int $userId): array
    {
        $listId = self::current($householdId);
        $added = [];
        foreach ($items as $it) {
            $text = trim((string)($it['text'] ?? ''));
            if ($text === '') continue;
            $pid = !empty($it['product_id']) ? (int)$it['product_id'] : self::matchKnown($householdId, $text);
            // já está na lista? soma quantidade
            $existing = $pid
                ? Db::one('SELECT id FROM list_items WHERE list_id = ? AND product_id = ? AND NOT checked', [$listId, $pid])
                : Db::one('SELECT id FROM list_items WHERE list_id = ? AND lower(text) = lower(?) AND NOT checked', [$listId, $text]);
            if ($existing) {
                Db::exec('UPDATE list_items SET quantity = quantity + ? WHERE id = ?', [(float)($it['quantity'] ?? 1), $existing['id']]);
                $added[] = $text . ' (+' . (float)($it['quantity'] ?? 1) . ')';
                continue;
            }
            Db::insert('list_items', [
                'list_id' => $listId, 'product_id' => $pid, 'text' => mb_substr($text, 0, 200),
                'quantity' => (float)($it['quantity'] ?? 1), 'unit' => $it['unit'] ?? 'un', 'source' => $source, 'added_by' => $userId,
            ]);
            $added[] = $text;
        }
        return $added;
    }

    /** Liga o texto da lista ao produto que a casa costuma comprar (respeitando a marca preferida) */
    public static function matchKnown(int $householdId, string $text): ?int
    {
        $norm = Text::norm($text);
        $rows = Db::all(
            "SELECT p.id, p.norm_name, p.norm_brand, count(*) AS vezes
               FROM receipt_items ri JOIN receipts r ON r.id = ri.receipt_id JOIN products p ON p.id = ri.product_id
              WHERE r.household_id = ? GROUP BY p.id ORDER BY vezes DESC LIMIT 500",
            [$householdId]
        );
        $best = null;
        $bestScore = 0;
        foreach ($rows as $r) {
            $s = Text::similarity($norm, $r['norm_name']);
            if (str_starts_with($r['norm_name'], $norm . ' ') || $r['norm_name'] === $norm) $s += 0.35;
            elseif (!array_diff(explode(' ', $norm), explode(' ', $r['norm_name']))) $s += 0.4; // todas as palavras batem
            if ($r['norm_brand'] && str_contains($norm, $r['norm_brand'])) $s += 0.2;
            $s += min(0.1, (int)$r['vezes'] * 0.01);
            if ($s > $bestScore) {
                $bestScore = $s;
                $best = (int)$r['id'];
            }
        }
        if ($bestScore >= 0.6) return $best;
        return Catalog::resolve($text, [], null, false);
    }

    public static function update(int $householdId, int $itemId, array $in): void
    {
        $listId = self::current($householdId);
        $sets = [];
        $params = [];
        foreach (['text' => 'string', 'quantity' => 'float', 'unit' => 'string', 'checked' => 'bool', 'product_id' => 'int'] as $f => $t) {
            if (!array_key_exists($f, $in)) continue;
            $v = $in[$f];
            $sets[] = "$f = ?";
            $params[] = match ($t) { 'float' => (float)$v, 'bool' => $v ? 'true' : 'false', 'int' => $v ? (int)$v : null, default => mb_substr((string)$v, 0, 200) };
        }
        if (!$sets) return;
        $params[] = $itemId;
        $params[] = $listId;
        Db::exec('UPDATE list_items SET ' . implode(',', $sets) . ' WHERE id = ? AND list_id = ?', $params);
    }

    public static function remove(int $householdId, int $itemId): void
    {
        Db::exec('DELETE FROM list_items WHERE id = ? AND list_id = ?', [$itemId, self::current($householdId)]);
    }

    /** Fecha a lista: o que não foi comprado passa para a próxima */
    public static function finish(int $householdId): int
    {
        $old = self::current($householdId);
        Db::exec("UPDATE shopping_lists SET status = 'concluida', closed_at = now() WHERE id = ?", [$old]);
        $new = Db::insert('shopping_lists', ['household_id' => $householdId]);
        Db::exec(
            'INSERT INTO list_items (list_id, product_id, text, quantity, unit, source, added_by)
             SELECT ?, product_id, text, quantity, unit, source, added_by FROM list_items WHERE list_id = ? AND NOT checked',
            [$new, $old]
        );
        return $new;
    }

    public static function asText(int $householdId): string
    {
        $data = self::items($householdId);
        if (!$data['items']) return "🛒 A lista está vazia.\nMande os itens aqui que eu anoto.";
        $lines = ["🛒 *Lista de compras*"];
        $cat = null;
        foreach ($data['items'] as $it) {
            if ($it['checked']) continue;
            if (($it['category'] ?? 'Outros') !== $cat) {
                $cat = $it['category'] ?? 'Outros';
                $lines[] = "\n" . ($it['icon'] ?? '🛒') . " *$cat*";
            }
            $q = (float)$it['quantity'] != 1.0 || $it['unit'] !== 'un' ? rtrim(rtrim(number_format((float)$it['quantity'], 3, ',', ''), '0'), ',') . ' ' . $it['unit'] . ' ' : '';
            $line = '• ' . $q . ($it['product_name'] ?: $it['text']);
            if ($it['melhor_preco']) $line .= sprintf(' — R$ %s no %s', number_format((float)$it['melhor_preco']['price'], 2, ',', '.'), $it['melhor_preco']['store_name']);
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }
}
