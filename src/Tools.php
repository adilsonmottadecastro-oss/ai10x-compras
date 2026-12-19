<?php
declare(strict_types=1);

namespace App;

/** Ferramentas da hora da compra: ler etiqueta, comparar e checar preço em outros mercados */
final class Tools
{
    public static function readLabel(string $binary, string $mime, int $householdId, ?int $storeId): array
    {
        $o = OpenAI::json(
            'Você lê etiquetas de preço de gôndola de supermercado brasileiro. Responda JSON: '
            . '{"name":"descrição do produto","brand":"marca ou null","size":"500g, 1L, 1kg, 12un ou null","price":0.0,'
            . '"price_per_unit_label":"preço por kg/L impresso na etiqueta, se houver, ou null","barcode":"EAN se visível ou null",'
            . '"promo":"condição promocional como leve 3 pague 2 ou null"}. Se houver preço normal e promocional, price é o promocional. Use ponto decimal.',
            [['type' => 'text', 'text' => 'Leia esta etiqueta.'], OpenAI::image($binary, $mime)],
            env('OPENAI_MODEL_VISION')
        );
        $price = (float)($o['price'] ?? 0);
        $name = trim(($o['name'] ?? '') . ' ' . ($o['size'] ?? ''));
        $size = Text::size($name);
        $o['preco_unitario'] = Text::unitPrice($price, $size[0] ?? null, $size[1] ?? null);
        $o['size_value'] = $size[0] ?? null;
        $o['size_unit'] = $size[1] ?? null;
        $o['outros_mercados'] = [];
        if ($name !== '' && $price > 0) {
            $pid = Catalog::resolve($name, ['brand' => $o['brand'] ?? null, 'gtin' => $o['barcode'] ?? null, 'size_text' => $o['size'] ?? null], $storeId);
            $o['product_id'] = $pid;
            if ($pid) {
                Db::insert('prices', ['product_id' => $pid, 'store_id' => $storeId, 'price' => $price, 'source' => 'etiqueta', 'household_id' => $householdId]);
                $o['outros_mercados'] = Db::all(
                    "SELECT DISTINCT ON (p.store_id) p.price, p.source, s.name AS store_name, hs.distance_km
                       FROM prices p JOIN stores s ON s.id = p.store_id JOIN household_stores hs ON hs.store_id = s.id AND hs.household_id = ?
                      WHERE p.product_id = ? AND p.store_id IS DISTINCT FROM ? AND p.observed_at > now() - interval '15 days'
                      ORDER BY p.store_id, p.observed_at DESC",
                    [$householdId, $pid, $storeId]
                );
                $o['outros_mercados'] = array_values(array_filter($o['outros_mercados'], fn($m) => (float)$m['price'] < $price));
                usort($o['outros_mercados'], fn($a, $b) => (float)$a['price'] <=> (float)$b['price']);
                $o['menor_que_ja_paguei'] = Db::value("SELECT min(price) FROM prices WHERE product_id = ? AND household_id = ? AND source = 'nota'", [$pid, $householdId]);
            }
        }
        return $o;
    }

    /** Compara dois ou mais produtos pelo preço por kg/L/un */
    public static function compare(array $items): array
    {
        $out = [];
        foreach ($items as $i => $it) {
            $price = (float)($it['price'] ?? 0);
            $size = isset($it['size_value'], $it['size_unit']) && $it['size_value']
                ? [(float)$it['size_value'], $it['size_unit']]
                : Text::size((string)($it['size'] ?? $it['name'] ?? ''));
            $out[] = ['indice' => $i, 'name' => $it['name'] ?? ('Produto ' . ($i + 1)), 'price' => $price,
                'preco_unitario' => Text::unitPrice($price, $size[0] ?? null, $size[1] ?? null)];
        }
        $valid = array_filter($out, fn($o) => $o['preco_unitario']);
        $units = array_unique(array_map(fn($o) => $o['preco_unitario']['unidade'], $valid));
        if (count($valid) < 2 || count($units) > 1) {
            return ['itens' => $out, 'veredito' => 'Informe o tamanho (g, kg, ml, L ou un) dos produtos para comparar.'];
        }
        usort($valid, fn($a, $b) => $a['preco_unitario']['valor'] <=> $b['preco_unitario']['valor']);
        $best = $valid[0];
        $worst = end($valid);
        $diff = $worst['preco_unitario']['valor'] > 0 ? round((1 - $best['preco_unitario']['valor'] / $worst['preco_unitario']['valor']) * 100) : 0;
        return [
            'itens' => $out,
            'melhor' => $best['indice'],
            'veredito' => sprintf('%s sai mais em conta: R$ %s por %s, %d%% mais barato.', $best['name'],
                number_format($best['preco_unitario']['valor'], 2, ',', '.'), $best['preco_unitario']['unidade'], $diff),
        ];
    }

    public static function productHistory(int $householdId, int $productId): array
    {
        $p = Db::one('SELECT p.*, c.name AS category, c.icon FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id = ?', [$productId]);
        if (!$p) Http::error('Produto não encontrado.', 404);
        $p['historico'] = Db::all(
            "SELECT p.price, p.source, p.observed_at, p.valid_until, s.name AS store_name
               FROM prices p LEFT JOIN stores s ON s.id = p.store_id
              WHERE p.product_id = ? AND (p.household_id = ? OR p.source = 'encarte' OR p.household_id IS NULL)
              ORDER BY p.observed_at DESC LIMIT 200",
            [$productId, $householdId]
        );
        $p['preco_unitario'] = $p['historico'] ? Text::unitPrice((float)$p['historico'][0]['price'], $p['size_value'] ? (float)$p['size_value'] : null, $p['size_unit']) : null;
        return $p;
    }
}
