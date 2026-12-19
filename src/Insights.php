<?php
declare(strict_types=1);

namespace App;

/** Inteligência: melhor preço, onde comprar, marcas preferidas, sugestões e gastos */
final class Insights
{
    /** Preço válido recente: encarte dentro da validade (ou até 7 dias) ou nota dos últimos 30 dias */
    private const RECENT = "((p.source = 'encarte' AND COALESCE(p.valid_until, (p.observed_at + interval '7 days')::date) >= CURRENT_DATE)
                            OR (p.source <> 'encarte' AND p.observed_at > now() - interval '30 days'))";

    public static function bestPrices(int $householdId, array $productIds): array
    {
        if (!$productIds) return [];
        $in = implode(',', array_map('intval', $productIds));
        $rows = Db::all(
            "SELECT DISTINCT ON (p.product_id) p.product_id, p.price, p.source, p.valid_until, s.id AS store_id, s.name AS store_name, hs.distance_km
               FROM prices p JOIN stores s ON s.id = p.store_id
               JOIN household_stores hs ON hs.store_id = s.id AND hs.household_id = ?
              WHERE p.product_id IN ($in) AND " . self::RECENT . "
              ORDER BY p.product_id, p.price ASC, p.observed_at DESC",
            [$householdId]
        );
        $out = [];
        foreach ($rows as $r) $out[(int)$r['product_id']] = $r;
        return $out;
    }

    /** Para cada mercado: quanto sai a lista, quantos itens tem preço, distância */
    public static function whereToBuy(int $householdId): array
    {
        $listId = Lists::current($householdId);
        $items = Db::all('SELECT product_id, quantity, text FROM list_items WHERE list_id = ? AND NOT checked', [$listId]);
        $withProduct = array_values(array_filter($items, fn($i) => $i['product_id']));
        if (!$withProduct) return ['mercados' => [], 'itens_sem_preco' => count($items), 'total_itens' => count($items)];
        $qty = [];
        foreach ($withProduct as $i) $qty[(int)$i['product_id']] = ($qty[(int)$i['product_id']] ?? 0) + (float)$i['quantity'];
        $in = implode(',', array_keys($qty));
        $rows = Db::all(
            "SELECT DISTINCT ON (p.store_id, p.product_id) p.store_id, p.product_id, p.price, p.source
               FROM prices p JOIN household_stores hs ON hs.store_id = p.store_id AND hs.household_id = ?
              WHERE p.product_id IN ($in) AND " . self::RECENT . "
              ORDER BY p.store_id, p.product_id, p.observed_at DESC",
            [$householdId]
        );
        $byStore = [];
        $minByProduct = [];
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $byStore[(int)$r['store_id']][$pid] = (float)$r['price'];
            $minByProduct[$pid] = min($minByProduct[$pid] ?? PHP_FLOAT_MAX, (float)$r['price']);
        }
        $stores = [];
        foreach (Stores::forHousehold($householdId) as $s) {
            $prices = $byStore[(int)$s['id']] ?? [];
            if (!$prices) continue;
            $total = 0.0;
            $cheapest = 0;
            foreach ($prices as $pid => $price) {
                $total += $price * $qty[$pid];
                if ($price <= $minByProduct[$pid] + 0.001) $cheapest++;
            }
            $stores[] = [
                'store_id' => (int)$s['id'], 'name' => $s['name'], 'distance_km' => $s['distance_km'],
                'itens_com_preco' => count($prices), 'itens_mais_baratos' => $cheapest, 'total_estimado' => round($total, 2),
            ];
        }
        $n = count($qty);
        usort($stores, function ($a, $b) use ($n) {
            // prioriza cobertura, depois o mais barato, depois a distância
            $ca = $a['itens_com_preco'] / $n;
            $cb = $b['itens_com_preco'] / $n;
            if (abs($ca - $cb) > 0.15) return $cb <=> $ca;
            $pa = $a['total_estimado'] / max(1, $a['itens_com_preco']);
            $pb = $b['total_estimado'] / max(1, $b['itens_com_preco']);
            return [$pa, (float)$a['distance_km']] <=> [$pb, (float)$b['distance_km']];
        });
        $ideal = 0.0;
        foreach ($minByProduct as $pid => $p) $ideal += $p * $qty[$pid];
        return [
            'mercados' => $stores, 'total_itens' => count($items), 'itens_sem_preco' => count($items) - count(array_intersect_key($qty, $minByProduct)),
            'total_ideal_dividindo' => round($ideal, 2),
        ];
    }

    /** Perfil de marca por categoria: marca mais comprada e o quanto a casa é fiel a ela */
    public static function brandProfile(int $householdId): array
    {
        $rows = Db::all(
            "SELECT p.category_id, split_part(p.norm_name, ' ', 1) AS tipo, p.norm_brand, sum(ri.quantity) AS qtd
               FROM receipt_items ri JOIN receipts r ON r.id = ri.receipt_id JOIN products p ON p.id = ri.product_id
              WHERE r.household_id = ? AND p.norm_brand IS NOT NULL AND r.purchased_at > now() - interval '12 months'
              GROUP BY 1,2,3",
            [$householdId]
        );
        $profile = [];
        foreach ($rows as $r) {
            $k = $r['tipo'];
            $profile[$k]['marcas'][$r['norm_brand']] = (float)$r['qtd'];
        }
        foreach ($profile as $k => &$p) {
            arsort($p['marcas']);
            $total = array_sum($p['marcas']);
            $p['preferida'] = array_key_first($p['marcas']);
            $p['fidelidade'] = round(reset($p['marcas']) / max(1, $total), 2);
        }
        // feedback explícito de similares aceitos/recusados
        foreach (Db::all('SELECT preferred_brand, sum(CASE WHEN accepted THEN 1 ELSE 0 END) AS sim, count(*) AS total FROM brand_feedback WHERE household_id = ? GROUP BY 1', [$householdId]) as $f) {
            foreach ($profile as &$p) {
                if ($p['preferida'] === $f['preferred_brand']) {
                    $p['aceita_similar'] = round((int)$f['sim'] / max(1, (int)$f['total']), 2);
                }
            }
        }
        return $profile;
    }

    /** Ofertas de encarte agrupadas em: das suas marcas / similares compatíveis / outras */
    public static function offers(int $householdId, ?string $q = null): array
    {
        $params = [$householdId, $householdId];
        $filter = '';
        if ($q) {
            $filter = ' AND (pr.norm_name LIKE ? OR pr.norm_brand LIKE ?)';
            $n = Text::norm($q);
            $params[] = "%$n%";
            $params[] = "$n%";
        }
        $rows = Db::all(
            "SELECT DISTINCT ON (pr.id) p.id AS price_id, p.price, p.valid_until, p.observed_at, s.id AS store_id, s.name AS store_name, hs.distance_km,
                    pr.id AS product_id, pr.name, pr.brand, pr.norm_brand, pr.norm_name, pr.image_url, pr.size_value, pr.size_unit,
                    c.name AS category, c.icon, c.slug AS category_slug,
                    (SELECT min(x.price) FROM prices x WHERE x.product_id = pr.id AND x.source = 'nota' AND x.household_id = ?) AS menor_que_paguei,
                    (SELECT avg(x.price) FROM prices x WHERE x.product_id = pr.id AND x.observed_at > now() - interval '120 days') AS preco_medio
               FROM prices p JOIN stores s ON s.id = p.store_id
               JOIN household_stores hs ON hs.store_id = s.id AND hs.household_id = ?
               JOIN products pr ON pr.id = p.product_id
               LEFT JOIN categories c ON c.id = pr.category_id
              WHERE p.source = 'encarte' AND COALESCE(p.valid_until, (p.observed_at + interval '7 days')::date) >= CURRENT_DATE $filter
              ORDER BY pr.id, p.price ASC",
            $params
        );
        $bought = array_flip(array_map('intval', array_column(Db::all(
            'SELECT DISTINCT ri.product_id FROM receipt_items ri JOIN receipts r ON r.id = ri.receipt_id WHERE r.household_id = ? AND ri.product_id IS NOT NULL',
            [$householdId]
        ), 'product_id')));
        $inList = array_flip(array_map('intval', array_column(Db::all(
            'SELECT product_id FROM list_items WHERE list_id = ? AND product_id IS NOT NULL AND NOT checked',
            [Lists::current($householdId)]
        ), 'product_id')));
        $profile = self::brandProfile($householdId);

        $out = ['suas_marcas' => [], 'similares' => [], 'outras' => []];
        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $tipo = explode(' ', $r['norm_name'])[0];
            $r['na_lista'] = isset($inList[$pid]);
            $r['preco_unitario'] = Text::unitPrice((float)$r['price'], $r['size_value'] ? (float)$r['size_value'] : null, $r['size_unit']);
            $r['desconto_pct'] = $r['preco_medio'] && (float)$r['preco_medio'] > (float)$r['price']
                ? round((1 - (float)$r['price'] / (float)$r['preco_medio']) * 100) : null;
            $prof = $profile[$tipo] ?? null;
            if (isset($bought[$pid]) || ($prof && $r['norm_brand'] === $prof['preferida'])) {
                $out['suas_marcas'][] = $r;
            } elseif ($prof) {
                // só mostra similar se a casa não é 100% fiel, ou já aceitou similares antes
                $aceita = $prof['aceita_similar'] ?? null;
                if ($prof['fidelidade'] < 0.9 || ($aceita !== null && $aceita >= 0.3)) {
                    $r['similar_de'] = $prof['preferida'];
                    $out['similares'][] = $r;
                }
            } else {
                $out['outras'][] = $r;
            }
        }
        foreach ($out as &$group) {
            usort($group, fn($a, $b) => [!$a['na_lista'], -(int)$a['desconto_pct']] <=> [!$b['na_lista'], -(int)$b['desconto_pct']]);
        }
        $out['outras'] = array_slice($out['outras'], 0, 120);
        return $out;
    }

    public static function feedback(int $householdId, int $productId, bool $accepted): void
    {
        $p = Db::one('SELECT category_id, norm_name, norm_brand FROM products WHERE id = ?', [$productId]);
        if (!$p) return;
        $tipo = explode(' ', $p['norm_name'])[0];
        $pref = self::brandProfile($householdId)[$tipo]['preferida'] ?? null;
        Db::insert('brand_feedback', [
            'household_id' => $householdId, 'category_id' => $p['category_id'], 'preferred_brand' => $pref,
            'offered_brand' => $p['norm_brand'], 'accepted' => $accepted,
        ]);
    }

    /** Sugestão de lista: produtos recorrentes cujo intervalo médio de compra já passou */
    public static function suggestions(int $householdId): array
    {
        $rows = Db::all(
            "WITH compras AS (
                SELECT ri.product_id, r.purchased_at::date AS dia, sum(ri.quantity) AS qtd
                  FROM receipt_items ri JOIN receipts r ON r.id = ri.receipt_id
                 WHERE r.household_id = ? AND ri.product_id IS NOT NULL AND r.purchased_at > now() - interval '9 months'
                 GROUP BY 1, 2
             ), stats AS (
                SELECT product_id, count(*) AS vezes, max(dia) AS ultima, min(dia) AS primeira, avg(qtd) AS qtd_media
                  FROM compras GROUP BY 1 HAVING count(*) >= 2
             )
             SELECT s.*, (s.ultima - s.primeira)::float / (s.vezes - 1) AS intervalo_dias, CURRENT_DATE - s.ultima AS dias_desde,
                    p.name, p.brand, p.image_url, c.icon, c.name AS category
               FROM stats s JOIN products p ON p.id = s.product_id LEFT JOIN categories c ON c.id = p.category_id",
            [$householdId]
        );
        $inList = array_flip(array_map('intval', array_column(Db::all(
            'SELECT product_id FROM list_items WHERE list_id = ? AND product_id IS NOT NULL AND NOT checked',
            [Lists::current($householdId)]
        ), 'product_id')));
        $out = [];
        foreach ($rows as $r) {
            if (isset($inList[(int)$r['product_id']])) continue;
            $interval = max(3, (float)$r['intervalo_dias']);
            $ratio = (int)$r['dias_desde'] / $interval;
            if ($ratio < 0.8) continue;
            $r['motivo'] = sprintf('Você compra a cada %d dias. A última foi há %d.', round($interval), $r['dias_desde']);
            $r['urgencia'] = round($ratio, 2);
            $r['quantidade_sugerida'] = max(1, round((float)$r['qtd_media']));
            $out[] = $r;
        }
        usort($out, fn($a, $b) => $b['urgencia'] <=> $a['urgencia']);
        $best = self::bestPrices($householdId, array_map(fn($r) => (int)$r['product_id'], $out));
        foreach ($out as &$r) $r['melhor_preco'] = $best[(int)$r['product_id']] ?? null;
        return array_slice($out, 0, 40);
    }

    /** Painel de gastos */
    public static function dashboard(int $householdId, int $months = 6): array
    {
        $months = max(1, min(24, $months));
        $mensal = Db::all(
            "SELECT to_char(date_trunc('month', purchased_at), 'YYYY-MM') AS mes, sum(total) AS total, count(*) AS compras
               FROM receipts WHERE household_id = ? AND purchased_at > date_trunc('month', now()) - (? || ' months')::interval
              GROUP BY 1 ORDER BY 1",
            [$householdId, $months - 1]
        );
        $periodo = "r.purchased_at > date_trunc('month', now()) - (? || ' months')::interval";
        $categorias = Db::all(
            "SELECT COALESCE(c.name, 'Outros') AS categoria, COALESCE(c.icon, '🛒') AS icon, COALESCE(c.healthy_weight, 0) AS saude, sum(ri.total) AS total
               FROM receipt_items ri JOIN receipts r ON r.id = ri.receipt_id
               LEFT JOIN products p ON p.id = ri.product_id LEFT JOIN categories c ON c.id = p.category_id
              WHERE r.household_id = ? AND $periodo GROUP BY 1,2,3 ORDER BY total DESC",
            [$householdId, $months - 1]
        );
        $total = array_sum(array_map(fn($c) => (float)$c['total'], $categorias));
        $saudavel = 0.0;
        $pouco = 0.0;
        foreach ($categorias as $c) {
            if ((int)$c['saude'] > 0) $saudavel += (float)$c['total'];
            if ((int)$c['saude'] < 0) $pouco += (float)$c['total'];
        }
        $diaSemana = Db::all(
            "SELECT extract(isodow FROM purchased_at)::int AS dia, sum(total) AS total, count(*) AS compras
               FROM receipts r WHERE household_id = ? AND $periodo GROUP BY 1 ORDER BY 1",
            [$householdId, $months - 1]
        );
        $top = Db::all(
            "SELECT p.id, p.name, p.brand, p.image_url, sum(ri.total) AS total, sum(ri.quantity) AS quantidade
               FROM receipt_items ri JOIN receipts r ON r.id = ri.receipt_id JOIN products p ON p.id = ri.product_id
              WHERE r.household_id = ? AND $periodo GROUP BY p.id ORDER BY total DESC LIMIT 10",
            [$householdId, $months - 1]
        );
        // Variação de preço dos produtos que a casa compra (primeira x última compra)
        $variacao = Db::all(
            "WITH h AS (
                SELECT ri.product_id, ri.unit_price, r.purchased_at,
                       row_number() OVER (PARTITION BY ri.product_id ORDER BY r.purchased_at) AS rn_asc,
                       row_number() OVER (PARTITION BY ri.product_id ORDER BY r.purchased_at DESC) AS rn_desc
                  FROM receipt_items ri JOIN receipts r ON r.id = ri.receipt_id
                 WHERE r.household_id = ? AND ri.product_id IS NOT NULL
             )
             SELECT p.id, p.name, f.unit_price AS primeiro, l.unit_price AS ultimo,
                    round(((l.unit_price / NULLIF(f.unit_price, 0)) - 1) * 100, 1) AS variacao_pct
               FROM h f JOIN h l ON l.product_id = f.product_id AND l.rn_desc = 1
               JOIN products p ON p.id = f.product_id
              WHERE f.rn_asc = 1 AND l.purchased_at > f.purchased_at + interval '7 days'
              ORDER BY abs((l.unit_price / NULLIF(f.unit_price, 0)) - 1) DESC LIMIT 15",
            [$householdId]
        );
        // Economia: quanto pagou abaixo/acima da média de preços conhecida de cada produto
        $econ = Db::one(
            "SELECT sum((m.media - ri.unit_price) * ri.quantity) AS economia
               FROM receipt_items ri JOIN receipts r ON r.id = ri.receipt_id
               JOIN LATERAL (SELECT avg(price) AS media, count(*) AS n FROM prices WHERE product_id = ri.product_id) m ON m.n >= 3
              WHERE r.household_id = ? AND $periodo",
            [$householdId, $months - 1]
        );
        return [
            'mensal' => $mensal,
            'categorias' => $categorias,
            'total_periodo' => round($total, 2),
            'saudavel_pct' => $total ? round($saudavel / $total * 100) : 0,
            'pouco_saudavel_pct' => $total ? round($pouco / $total * 100) : 0,
            'dia_semana' => $diaSemana,
            'top_produtos' => $top,
            'variacao_precos' => $variacao,
            'economia' => round((float)($econ['economia'] ?? 0), 2),
            'ticket_medio' => $mensal ? round($total / max(1, array_sum(array_column($mensal, 'compras'))), 2) : 0,
        ];
    }

    /** Dicas de otimização da lista com IA (economia e saúde) */
    public static function listTips(int $householdId): array
    {
        $data = Lists::items($householdId);
        $dash = self::dashboard($householdId, 3);
        $resumo = array_map(fn($i) => ($i['product_name'] ?: $i['text']) . ' x' . (float)$i['quantity'] . ' [' . ($i['category'] ?? '?') . ']'
            . ($i['melhor_preco'] ? ' melhor preço R$' . $i['melhor_preco']['price'] . ' no ' . $i['melhor_preco']['store_name'] : ''), array_filter($data['items'], fn($i) => !$i['checked']));
        if (!$resumo) return ['dicas' => ['Sua lista está vazia. Adicione itens para receber dicas.']];
        $o = OpenAI::json(
            'Você é um consultor de compras de supermercado para uma família brasileira. Dê de 3 a 6 dicas curtas e práticas, '
            . 'em português, para economizar e comer melhor, com base na lista e nos gastos. Seja específico com os itens. '
            . 'Responda JSON {"dicas":["..."],"nota_saude":0-10,"comentario_saude":"uma frase"}.',
            "Lista atual:\n" . implode("\n", $resumo) . "\n\nGastos 3 meses por categoria: " . json_encode($dash['categorias'], JSON_UNESCAPED_UNICODE)
        );
        return $o;
    }
}
