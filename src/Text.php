<?php
declare(strict_types=1);

namespace App;

/** Normalização de nomes de produtos para casar nota, encarte e etiqueta */
final class Text
{
    private const ABBREV = [
        'refrig' => 'refrigerante', 'refri' => 'refrigerante', 'maion' => 'maionese', 'achoc' => 'achocolatado',
        'deterg' => 'detergente', 'sab' => 'sabao', 'sabon' => 'sabonete', 'amac' => 'amaciante', 'desinf' => 'desinfetante',
        'cr' => 'creme', 'leit' => 'leite', 'integ' => 'integral', 'desn' => 'desnatado', 'semi' => 'semidesnatado',
        'bisc' => 'biscoito', 'beb' => 'bebida', 'choc' => 'chocolate', 'marg' => 'margarina', 'manteig' => 'manteiga',
        'iog' => 'iogurte', 'queij' => 'queijo', 'mus' => 'mussarela', 'mussar' => 'mussarela', 'presunt' => 'presunto',
        'pap' => 'papel', 'hig' => 'higienico', 'cerv' => 'cerveja', 'feij' => 'feijao', 'arr' => 'arroz', 'macarr' => 'macarrao',
        'oleo' => 'oleo', 'azeit' => 'azeite', 'trad' => 'tradicional', 'pct' => 'pacote', 'cx' => 'caixa', 'lt' => 'lata',
        'gfa' => 'garrafa', 'pet' => 'pet', 'fgo' => 'frango', 'frang' => 'frango', 'bov' => 'bovino', 'cong' => 'congelado',
    ];

    public static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = strtr($s, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e', 'í' => 'i', 'î' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ü' => 'u', 'û' => 'u', 'ç' => 'c', 'ñ' => 'n',
        ]);
        $s = str_replace(["'", '’', '´'], '', $s);
        $s = preg_replace('/(\d),(\d)/', '$1.$2', $s);
        $s = preg_replace('/[^a-z0-9. ]+/', ' ', $s);
        $words = preg_split('/\s+/', trim($s)) ?: [];
        $out = [];
        foreach ($words as $w) {
            $w = rtrim($w, '.');
            if ($w === '') continue;
            $w = self::ABBREV[$w] ?? $w;
            // singular simples: leites -> leite, feijoes -> feijao
            if (strlen($w) > 4 && !ctype_digit($w[0])) {
                if (str_ends_with($w, 'oes') || str_ends_with($w, 'aes')) $w = substr($w, 0, -3) . 'ao';
                elseif (str_ends_with($w, 's') && !str_ends_with($w, 'ss') && !str_ends_with($w, 'us')) $w = substr($w, 0, -1);
            }
            $out[] = $w;
        }
        return trim(implode(' ', $out));
    }

    /** Extrai tamanho: "500g", "1,5L", "2kg", "12un", "lata 350ml" => [valor, unidade base g|ml|un] */
    public static function size(string $s): ?array
    {
        $t = mb_strtolower(str_replace(',', '.', $s));
        if (preg_match('/(\d+)\s*x\s*(\d+(?:\.\d+)?)\s*(kg|g|gr|l|lt|ml)\b/', $t, $m)) {
            [$v, $u] = self::toBase((float)$m[2], $m[3]);
            return [$v * (int)$m[1], $u];
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*(kg|kgs|g|gr|grs|l|lt|lts|litros?|ml)\b/', $t, $m)) {
            return self::toBase((float)$m[1], $m[2]);
        }
        if (preg_match('/(\d+)\s*(un|und|unid|unidades|rolos|rl)\b/', $t, $m)) {
            return [(float)$m[1], 'un'];
        }
        return null;
    }

    private static function toBase(float $v, string $u): array
    {
        return match (true) {
            str_starts_with($u, 'kg') => [$v * 1000, 'g'],
            in_array($u, ['g', 'gr', 'grs'], true) => [$v, 'g'],
            $u === 'ml' => [$v, 'ml'],
            default => [$v * 1000, 'ml'], // l, lt, litro
        };
    }

    /** Preço por kg / litro / unidade */
    public static function unitPrice(float $price, ?float $sizeValue, ?string $sizeUnit): ?array
    {
        if (!$sizeValue || !$sizeUnit) return null;
        return match ($sizeUnit) {
            'g' => ['valor' => round($price / $sizeValue * 1000, 2), 'unidade' => 'kg'],
            'ml' => ['valor' => round($price / $sizeValue * 1000, 2), 'unidade' => 'L'],
            default => ['valor' => round($price / $sizeValue, 2), 'unidade' => 'un'],
        };
    }

    /** Similaridade 0..1 entre dois textos normalizados (tokens + caracteres) */
    public static function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') return 0.0;
        $ta = array_unique(explode(' ', $a));
        $tb = array_unique(explode(' ', $b));
        $inter = count(array_intersect($ta, $tb));
        $jac = $inter / max(1, count(array_unique(array_merge($ta, $tb))));
        similar_text($a, $b, $pct);
        return 0.6 * $jac + 0.4 * ($pct / 100);
    }

    public static function money(string $s): float
    {
        $s = preg_replace('/[^\d,.\-]/', '', $s);
        if (str_contains($s, ',')) $s = str_replace(['.', ','], ['', '.'], $s);
        return (float)$s;
    }
}
