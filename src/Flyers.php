<?php
declare(strict_types=1);

namespace App;

/**
 * Encartes: descobre onde cada mercado publica, baixa as imagens/PDF
 * e usa a IA para transformar em ofertas ligadas ao catálogo.
 */
final class Flyers
{
    private const KEYWORDS = '/(encarte|ofertas?|tabloide|folheto|promo(c|ç)(a|ã)o|promocoes|promoções|jornal-de-ofertas|ofertas-da-semana|panfleto)/iu';

    /** Procura o link do encarte no site do mercado */
    public static function discoverUrl(int $storeId): ?string
    {
        $s = Db::one('SELECT * FROM stores WHERE id = ?', [$storeId]);
        if (!$s) return null;
        if (!$s['website']) {
            Db::exec("UPDATE stores SET flyer_status = 'sem_site', flyer_checked_at = now() WHERE id = ?", [$storeId]);
            return null;
        }
        try {
            [$st, $html, $final] = Http::request('GET', $s['website'], null, null, 25);
        } catch (\Throwable $e) {
            Db::exec("UPDATE stores SET flyer_status = 'site_fora', flyer_checked_at = now() WHERE id = ?", [$storeId]);
            return null;
        }
        if ($st >= 400) {
            Db::exec("UPDATE stores SET flyer_status = 'site_fora', flyer_checked_at = now() WHERE id = ?", [$storeId]);
            return null;
        }
        $links = self::links($html, $final);
        if (preg_match('#instagram\.com/([A-Za-z0-9_.]+)#', $html, $m) && !in_array($m[1], ['p', 'explore', 'reel'], true)) {
            Db::exec('UPDATE stores SET instagram = ? WHERE id = ?', [$m[1], $storeId]);
        }
        $cands = [];
        foreach ($links as $href => $text) {
            if (preg_match(self::KEYWORDS, $href . ' ' . $text)) $cands[$href] = $text;
        }
        // PDF ou imagem diretos têm prioridade
        uksort($cands, fn($a, $b) => (int)!preg_match('/\.(pdf|jpe?g|png|webp)(\?|$)/i', $a) <=> (int)!preg_match('/\.(pdf|jpe?g|png|webp)(\?|$)/i', $b));
        $url = array_key_first($cands);
        if (!$url && preg_match(self::KEYWORDS, strip_tags($html))) $url = $final; // a própria home tem ofertas
        Db::exec('UPDATE stores SET flyer_url = COALESCE(flyer_url, ?), flyer_status = ?, flyer_checked_at = now() WHERE id = ?', [
            $url, $url ? 'encontrado' : 'sem_encarte_no_site', $storeId,
        ]);
        return $url;
    }

    private static function links(string $html, string $base): array
    {
        $out = [];
        if (preg_match_all('#<a\b[^>]*href=["\']([^"\'\#]+)["\'][^>]*>(.*?)</a>#si', $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $a) {
                $href = self::absolute(html_entity_decode($a[1]), $base);
                if ($href) $out[$href] = trim(strip_tags($a[2]));
            }
        }
        return $out;
    }

    private static function absolute(string $href, string $base): ?string
    {
        if (preg_match('#^(mailto|tel|javascript|whatsapp):#i', $href)) return null;
        if (preg_match('#^https?://#i', $href)) return $href;
        $p = parse_url($base);
        if (!$p || empty($p['host'])) return null;
        $root = ($p['scheme'] ?? 'https') . '://' . $p['host'];
        if (str_starts_with($href, '//')) return ($p['scheme'] ?? 'https') . ':' . $href;
        if (str_starts_with($href, '/')) return $root . $href;
        $dir = isset($p['path']) ? preg_replace('#/[^/]*$#', '/', $p['path']) : '/';
        return $root . $dir . $href;
    }

    /** Baixa o encarte e devolve partes para a IA: imagens e/ou PDF */
    private static function collectMedia(string $url): array
    {
        [$st, $body, $final, $ctype] = Http::request('GET', $url, null, null, 60);
        if ($st >= 400) throw new \RuntimeException("Encarte indisponível ($st)");
        if (str_contains($ctype, 'pdf') || str_starts_with($body, '%PDF')) {
            return [['pdf', $body]];
        }
        if (str_starts_with($ctype, 'image/')) return [['image', $body, $ctype]];
        // Página HTML: pega imagens grandes/relevantes e PDFs linkados
        $media = [];
        foreach (self::links($body, $final) as $href => $t) {
            if (preg_match('/\.pdf(\?|$)/i', $href) && preg_match(self::KEYWORDS, $href . ' ' . $t)) {
                [$s2, $pdf] = Http::request('GET', $href, null, null, 60);
                if ($s2 < 400 && str_starts_with($pdf, '%PDF')) return [['pdf', $pdf]];
            }
        }
        if (preg_match_all('#<img\b[^>]*(?:data-src|data-lazy-src|src)=["\']([^"\']+\.(?:jpe?g|png|webp)[^"\']*)["\'][^>]*>#i', $body, $m)) {
            foreach (array_unique($m[1]) as $src) {
                $abs = self::absolute(html_entity_decode($src), $final);
                if (!$abs || preg_match('/(logo|icon|banner-topo|avatar|sprite|whatsapp|facebook|instagram)/i', $abs)) continue;
                $score = preg_match(self::KEYWORDS, $abs) ? 2 : 0;
                $media[$abs] = $score;
            }
        }
        arsort($media);
        $out = [];
        foreach (array_slice(array_keys($media), 0, 10) as $img) {
            try {
                [$s3, $bin, , $ct] = Http::request('GET', $img, null, null, 30);
                if ($s3 < 400 && strlen($bin) > 40000) $out[] = ['image', $bin, $ct ?: 'image/jpeg']; // ignora miniaturas
            } catch (\Throwable) {
            }
            if (count($out) >= 6) break;
        }
        if (!$out) throw new \RuntimeException('Não achei imagens de encarte nessa página.');
        return $out;
    }

    public static function process(int $storeId, ?string $url = null, ?array $uploaded = null): array
    {
        $store = Db::one('SELECT * FROM stores WHERE id = ?', [$storeId]);
        if (!$store) throw new \RuntimeException('Mercado não encontrado.');
        $url = $url ?: $store['flyer_url'];
        if (!$uploaded && !$url) throw new \RuntimeException('Esse mercado ainda não tem link de encarte.');
        $media = $uploaded ? [$uploaded] : self::collectMedia($url);
        $hash = sha1(implode('', array_map(fn($m) => sha1($m[1]), $media)));
        if ($id = Db::value('SELECT id FROM flyers WHERE store_id = ? AND content_hash = ?', [$storeId, $hash])) {
            return ['flyer_id' => (int)$id, 'novo' => false, 'ofertas' => (int)Db::value('SELECT offers_found FROM flyers WHERE id = ?', [$id])];
        }
        $flyerId = Db::insert('flyers', ['store_id' => $storeId, 'source_url' => $url ?: ($uploaded[3] ?? 'upload'), 'content_hash' => $hash, 'status' => 'processando']);
        try {
            $offers = [];
            $validUntil = null;
            foreach ($media as $m) {
                $part = match ($m[0]) {
                    'pdf' => ['type' => 'file', 'file' => ['filename' => 'encarte.pdf', 'file_data' => 'data:application/pdf;base64,' . base64_encode($m[1])]],
                    'text' => ['type' => 'text', 'text' => "Mensagem de ofertas do mercado:\n" . mb_substr($m[1], 0, 20000)],
                    default => OpenAI::image($m[1], $m[2] ?? 'image/jpeg'),
                };
                $o = OpenAI::json(self::prompt(), [['type' => 'text', 'text' => 'Encarte do mercado ' . $store['name'] . '. Hoje é ' . date('d/m/Y') . '.'], $part], env('OPENAI_MODEL_VISION'), 180);
                if (!empty($o['valid_until']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $o['valid_until'])) $validUntil = $o['valid_until'];
                foreach ($o['offers'] ?? [] as $of) $offers[] = $of;
            }
            $count = 0;
            foreach ($offers as $of) {
                $price = (float)($of['price'] ?? 0);
                $name = trim((string)($of['name'] ?? ''));
                if ($price <= 0 || $name === '' || $price > 5000) continue;
                $full = trim($name . ' ' . ($of['size'] ?? ''));
                $pid = Catalog::resolve($full, ['brand' => $of['brand'] ?? null, 'size_text' => $of['size'] ?? null, 'category' => $of['category'] ?? null], $storeId);
                Db::insert('flyer_offers', [
                    'flyer_id' => $flyerId, 'product_id' => $pid, 'raw_name' => mb_substr($full, 0, 220), 'brand' => $of['brand'] ?? null,
                    'size_text' => mb_substr((string)($of['size'] ?? ''), 0, 40), 'price' => $price,
                    'condition_text' => mb_substr((string)($of['condition'] ?? ''), 0, 160) ?: null,
                ]);
                if ($pid) {
                    Db::insert('prices', [
                        'product_id' => $pid, 'store_id' => $storeId, 'price' => $price, 'source' => 'encarte',
                        'valid_until' => $validUntil, 'flyer_id' => $flyerId,
                    ]);
                }
                $count++;
            }
            Db::exec("UPDATE flyers SET status = 'processado', offers_found = ?, valid_until = ? WHERE id = ?", [$count, $validUntil, $flyerId]);
            Db::exec("UPDATE stores SET flyer_status = 'ativo' WHERE id = ?", [$storeId]);
            return ['flyer_id' => $flyerId, 'novo' => true, 'ofertas' => $count, 'valido_ate' => $validUntil];
        } catch (\Throwable $e) {
            Db::exec("UPDATE flyers SET status = 'erro', error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 1000), $flyerId]);
            throw $e;
        }
    }

    private static function prompt(): string
    {
        $cats = implode(',', array_column(Db::all('SELECT slug FROM categories'), 'slug'));
        return 'Você lê encartes de supermercados brasileiros e extrai TODAS as ofertas visíveis. '
            . 'Responda JSON: {"valid_until":"AAAA-MM-DD ou null","offers":[{"name":"nome do produto sem a marca e sem o tamanho, ex: Maionese",'
            . '"brand":"marca ou null","size":"tamanho/peso como 500g, 1L, 2kg, 12un ou null","price":0.0,'
            . '"condition":"condição especial como \'leve 3 pague 2\', \'no cartão da loja\', \'preço do kg\' ou null","category":"uma de: ' . $cats . '"}]}. '
            . 'Preço com ponto decimal. Se houver preço normal e preço promocional, use o promocional. '
            . 'Para hortifrúti e carnes vendidos por kg, size = "1kg". Não invente produtos ilegíveis.';
    }

    /** Rotina diária: descobre links pendentes e processa encartes dos mercados das casas */
    public static function daily(): array
    {
        $log = [];
        $stores = Db::all(
            "SELECT DISTINCT s.id, s.name, s.flyer_url, s.flyer_status, s.flyer_checked_at FROM stores s
               JOIN household_stores hs ON hs.store_id = s.id WHERE s.active"
        );
        foreach ($stores as $s) {
            try {
                $url = $s['flyer_url'];
                if (!$url && ($s['flyer_status'] === 'pendente' || !$s['flyer_checked_at'] || strtotime($s['flyer_checked_at']) < strtotime('-7 days'))) {
                    $url = self::discoverUrl((int)$s['id']);
                }
                if ($url) {
                    $r = self::process((int)$s['id'], $url);
                    $log[] = $s['name'] . ': ' . ($r['novo'] ? $r['ofertas'] . ' ofertas' : 'sem novidade');
                }
            } catch (\Throwable $e) {
                $log[] = $s['name'] . ': erro - ' . $e->getMessage();
            }
        }
        Db::log('encartes', implode("\n", $log));
        return $log;
    }
}
