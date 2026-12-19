<?php
declare(strict_types=1);

namespace App;

/**
 * Catálogo único de produtos. Nota fiscal, encarte, etiqueta e lista
 * passam por resolve() e apontam para o mesmo produto.
 */
final class Catalog
{
    private const CATEGORY_WORDS = [
        'hortifruti' => ['banana', 'maca', 'tomate', 'cebola', 'batata', 'alface', 'cenoura', 'laranja', 'limao', 'alho', 'mamao', 'melancia', 'uva', 'abacaxi', 'pimentao', 'brocolis', 'couve', 'abobora', 'chuchu', 'pepino', 'manga', 'morango', 'aipim', 'mandioca', 'hortifruti', 'legume', 'verdura', 'fruta', 'ovo caipira'],
        'carnes' => ['carne', 'frango', 'file', 'bife', 'patinho', 'acem', 'alcatra', 'picanha', 'costela', 'linguica', 'peixe', 'tilapia', 'sardinha', 'atum', 'bovino', 'suino', 'coxa', 'sobrecoxa', 'peito', 'moida', 'musculo', 'camarao'],
        'laticinios' => ['leite', 'queijo', 'iogurte', 'manteiga', 'requeijao', 'creme de leite', 'margarina', 'ovos', 'ovo', 'mussarela', 'coalhada', 'nata'],
        'frios' => ['presunto', 'mortadela', 'salame', 'peito de peru', 'apresuntado', 'salsicha', 'bacon'],
        'padaria' => ['pao', 'bisnaguinha', 'torrada', 'bolo', 'croissant'],
        'doces' => ['chocolate', 'biscoito', 'bolacha', 'bala', 'doce', 'sorvete', 'wafer', 'goiabada', 'leite condensado', 'achocolatado', 'gelatina', 'pudim', 'bombom', 'nutella', 'chiclete', 'recheado'],
        'alcoolicas' => ['cerveja', 'vinho', 'vodka', 'cachaca', 'whisky', 'gin', 'espumante', 'licor'],
        'bebidas' => ['refrigerante', 'suco', 'agua', 'cha', 'energetico', 'isotonico', 'coca', 'guarana', 'nectar', 'refresco'],
        'congelados' => ['congelado', 'lasanha', 'pizza', 'nuggets', 'hamburguer', 'empanado', 'batata frita', 'polpa'],
        'mercearia' => ['arroz', 'feijao', 'macarrao', 'oleo', 'azeite', 'acucar', 'sal', 'cafe', 'farinha', 'fuba', 'molho', 'extrato', 'maionese', 'ketchup', 'mostarda', 'tempero', 'milho', 'ervilha', 'aveia', 'granola', 'vinagre', 'fermento', 'lentilha', 'grao', 'cereal', 'tapioca', 'massa'],
        'limpeza' => ['detergente', 'sabao', 'amaciante', 'desinfetante', 'agua sanitaria', 'alvejante', 'limpador', 'esponja', 'saco de lixo', 'multiuso', 'lustra', 'pano', 'veja', 'omo', 'ype', 'inseticida', 'cloro'],
        'higiene' => ['sabonete', 'shampoo', 'condicionador', 'creme dental', 'pasta de dente', 'escova', 'desodorante', 'papel higienico', 'absorvente', 'fio dental', 'cotonete', 'aparelho de barbear', 'hidratante', 'protetor'],
        'bebe' => ['fralda', 'lenco umedecido', 'mamadeira', 'papinha', 'formula infantil'],
        'pet' => ['racao', 'areia sanitaria', 'petisco', 'pet'],
        'utilidades' => ['pilha', 'lampada', 'vela', 'papel aluminio', 'filme plastico', 'guardanapo', 'papel toalha', 'caneta', 'caderno', 'copo descartavel', 'fosforo', 'isqueiro'],
    ];

    private static array $categoryIds = [];

    public static function categoryId(string $slug): int
    {
        if (!self::$categoryIds) {
            foreach (Db::all('SELECT id, slug FROM categories') as $c) self::$categoryIds[$c['slug']] = (int)$c['id'];
        }
        return self::$categoryIds[$slug] ?? self::$categoryIds['outros'];
    }

    public static function guessCategory(string $norm): string
    {
        $best = 'outros';
        $bestPos = PHP_INT_MAX;
        foreach (self::CATEGORY_WORDS as $slug => $words) {
            foreach ($words as $w) {
                $pos = strpos(' ' . $norm . ' ', ' ' . $w);
                if ($pos !== false && $pos < $bestPos) {
                    $best = $slug;
                    $bestPos = $pos;
                }
            }
        }
        return $best;
    }

    public static function validGtin(?string $code): ?string
    {
        $d = preg_replace('/\D/', '', (string)$code);
        if (!in_array(strlen($d), [8, 12, 13, 14], true)) return null;
        if ($d[0] === '2' && strlen($d) === 13) return null; // código interno (balança)
        // dígito verificador
        $digits = str_split(str_pad($d, 14, '0', STR_PAD_LEFT));
        $check = (int)array_pop($digits);
        $sum = 0;
        foreach ($digits as $i => $n) $sum += (int)$n * ($i % 2 === 0 ? 3 : 1);
        return ((10 - $sum % 10) % 10) === $check ? $d : null;
    }

    /**
     * Encontra ou cria o produto.
     * $hint: brand, size_text, gtin, category, image_url
     */
    public static function resolve(string $rawName, array $hint = [], ?int $storeId = null, bool $create = true): ?int
    {
        $norm = Text::norm($rawName);
        if ($norm === '') return null;
        $gtin = self::validGtin($hint['gtin'] ?? null);

        if ($gtin) {
            $id = Db::value('SELECT id FROM products WHERE gtin = ?', [$gtin]);
            if ($id) {
                self::alias((int)$id, $norm, $storeId);
                return (int)$id;
            }
        }

        $id = Db::value(
            'SELECT product_id FROM product_aliases WHERE alias_norm = ? AND (store_id = ? OR store_id IS NULL)
              ORDER BY store_id NULLS LAST LIMIT 1',
            [$norm, $storeId]
        );
        if ($id) return (int)$id;

        $size = Text::size($rawName . ' ' . ($hint['size_text'] ?? ''));
        $brandNorm = !empty($hint['brand']) ? Text::norm($hint['brand']) : null;
        $first = explode(' ', $norm)[0];
        $candidates = Db::all(
            "SELECT id, norm_name, norm_brand, size_value, size_unit, gtin FROM products
              WHERE norm_name LIKE ? OR norm_name LIKE ? LIMIT 400",
            [$first . '%', '% ' . $first . '%']
        );
        $best = null;
        $bestScore = 0.0;
        foreach ($candidates as $c) {
            $score = Text::similarity($norm, $c['norm_name']);
            if ($brandNorm && $c['norm_brand']) $score += ($brandNorm === $c['norm_brand'] || str_contains($norm, $c['norm_brand'])) ? 0.1 : -0.25;
            if ($size && $c['size_value']) {
                $same = $size[1] === $c['size_unit'] && abs($size[0] - (float)$c['size_value']) < 0.5;
                $score += $same ? 0.1 : -0.4;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $c;
            }
        }
        if ($best && $bestScore >= 0.78) {
            if ($gtin && !$best['gtin']) Db::exec('UPDATE products SET gtin = ? WHERE id = ?', [$gtin, $best['id']]);
            self::alias((int)$best['id'], $norm, $storeId);
            return (int)$best['id'];
        }
        if (!$create) return null;

        $data = [
            'gtin' => $gtin,
            'name' => self::prettyName($rawName),
            'norm_name' => $norm,
            'brand' => $hint['brand'] ?? null,
            'norm_brand' => $brandNorm,
            'category_id' => self::categoryId($hint['category'] ?? self::guessCategory($norm)),
            'size_value' => $size[0] ?? null,
            'size_unit' => $size[1] ?? null,
            'image_url' => $hint['image_url'] ?? null,
        ];
        if ($gtin) $data = array_merge($data, array_filter(self::enrich($gtin, $data)));
        $id = Db::insert('products', $data);
        self::alias($id, $norm, $storeId);
        return $id;
    }

    public static function alias(int $productId, string $norm, ?int $storeId): void
    {
        Db::exec(
            'INSERT INTO product_aliases (product_id, alias_norm, store_id) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
            [$productId, $norm, $storeId]
        );
    }

    public static function prettyName(string $s): string
    {
        $s = trim(preg_replace('/\s+/', ' ', $s));
        return mb_convert_case(mb_strtolower($s), MB_CASE_TITLE, 'UTF-8');
    }

    /** Busca nome bonito, marca, foto e nutri-score pelo código de barras */
    public static function enrich(string $gtin, array $base): array
    {
        $out = [];
        // Bluesoft Cosmos (opcional, melhor base brasileira)
        if ($token = env('COSMOS_TOKEN')) {
            try {
                [$st, $body] = Http::request('GET', "https://api.cosmos.bluesoft.com.br/gtins/$gtin.json", [
                    'X-Cosmos-Token: ' . $token,
                ], null, 10);
                $j = json_decode($body, true);
                if ($st === 200 && !empty($j['description'])) {
                    $out['name'] = self::prettyName($j['description']);
                    $out['norm_name'] = Text::norm($j['description']);
                    if (!empty($j['brand']['name'])) {
                        $out['brand'] = self::prettyName($j['brand']['name']);
                        $out['norm_brand'] = Text::norm($j['brand']['name']);
                    }
                    if (!empty($j['thumbnail'])) $out['image_url'] = $j['thumbnail'];
                }
            } catch (\Throwable) {
            }
        }
        // Open Food Facts (gratuito)
        try {
            [$st, $body] = Http::request('GET', "https://world.openfoodfacts.org/api/v2/product/$gtin.json?fields=product_name,brands,image_front_url,nutriscore_grade", null, null, 10);
            $j = json_decode($body, true);
            $p = $j['product'] ?? null;
            if ($st === 200 && $p) {
                if (empty($out['image_url']) && !empty($p['image_front_url'])) $out['image_url'] = $p['image_front_url'];
                if (empty($out['brand']) && !empty($p['brands'])) {
                    $b = trim(explode(',', $p['brands'])[0]);
                    $out['brand'] = $b;
                    $out['norm_brand'] = Text::norm($b);
                }
                if (!empty($p['nutriscore_grade']) && preg_match('/^[a-e]$/', $p['nutriscore_grade'])) {
                    $out['nutriscore'] = strtoupper($p['nutriscore_grade']);
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    public static function search(string $q, int $limit = 20): array
    {
        $norm = Text::norm($q);
        if ($norm === '') return [];
        return Db::all(
            "SELECT p.id, p.name, p.brand, p.image_url, p.size_value, p.size_unit, c.name AS category, c.icon
               FROM products p LEFT JOIN categories c ON c.id = p.category_id
              WHERE p.norm_name LIKE ? OR p.norm_brand LIKE ? OR p.gtin = ?
              ORDER BY length(p.norm_name) LIMIT $limit",
            ['%' . $norm . '%', $norm . '%', preg_replace('/\D/', '', $q) ?: '-']
        );
    }

    /**
     * Padroniza com IA produtos sem marca: nome limpo, marca, tamanho e categoria.
     * Uma chamada por lote (ex.: os itens novos de um cupom).
     */
    public static function aiEnrich(array $productIds): void
    {
        if (!OpenAI::enabled() || !$productIds) return;
        $in = implode(',', array_map('intval', $productIds));
        $rows = Db::all("SELECT id, name FROM products WHERE id IN ($in) AND brand IS NULL");
        if (!$rows) return;
        $cats = implode(',', array_column(Db::all('SELECT slug FROM categories'), 'slug'));
        try {
            $o = OpenAI::json(
                'Você padroniza descrições abreviadas de cupons fiscais de supermercado brasileiro. Para cada item, responda o nome '
                . 'claro em português (sem marca e sem tamanho), a marca (ou null para hortifrúti/granel/marca própria desconhecida), '
                . 'o tamanho (500g, 2L, 12un ou null) e a categoria (uma de: ' . $cats . '). '
                . 'Responda JSON {"items":[{"id":0,"name":"","brand":null,"size":null,"category":""}]}.',
                json_encode(array_map(fn($r) => ['id' => (int)$r['id'], 'descricao' => $r['name']], $rows), JSON_UNESCAPED_UNICODE),
                env('OPENAI_MODEL_FAST', 'gpt-4.1-mini'),
                60
            );
        } catch (\Throwable $e) {
            Db::log('catalogo_ia', $e->getMessage());
            return;
        }
        foreach ($o['items'] ?? [] as $it) {
            $id = (int)($it['id'] ?? 0);
            if (!$id || empty($it['name'])) continue;
            $name = trim($it['name'] . (!empty($it['brand']) ? ' ' . $it['brand'] : '') . (!empty($it['size']) ? ' ' . $it['size'] : ''));
            $size = !empty($it['size']) ? Text::size((string)$it['size']) : null;
            Db::exec(
                'UPDATE products SET name = ?, brand = ?, norm_brand = ?, category_id = ?, size_value = COALESCE(?, size_value), size_unit = COALESCE(?, size_unit) WHERE id = ?',
                [mb_substr($name, 0, 200), $it['brand'] ?: null, !empty($it['brand']) ? Text::norm($it['brand']) : null,
                    self::categoryId((string)($it['category'] ?? 'outros')), $size[0] ?? null, $size[1] ?? null, $id]
            );
            // o nome original continua como apelido; o nome limpo também
            self::alias($id, Text::norm($name), null);
        }
    }
}
