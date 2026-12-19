<?php
declare(strict_types=1);

namespace App;

/** Configurações do sistema guardadas no banco, editáveis pelo administrador no app */
final class Settings
{
    /** chave => [rótulo, segredo?, ajuda] */
    public const FIELDS = [
        'OPENAI_API_KEY' => ['Chave da OpenAI', true, 'Lê encartes (site, PDF, imagem), cupons por foto, etiquetas e mensagens'],
        'OPENAI_MODEL' => ['Modelo padrão', false, 'Ex.: gpt-4.1-mini'],
        'OPENAI_MODEL_VISION' => ['Modelo para imagens/PDF', false, 'Ex.: gpt-4.1'],
        'GOOGLE_MAPS_API_KEY' => ['Chave do Google Maps', true, 'Places API (New) + Geocoding: acha os mercados perto de casa'],
        'COSMOS_TOKEN' => ['Token Cosmos (opcional)', true, 'Fotos e nomes de produtos pelo código de barras'],
        'EVOLUTION_URL' => ['URL da Evolution API', false, 'Ex.: https://evo.seudominio.com.br'],
        'EVOLUTION_INSTANCE' => ['Instância da Evolution', false, 'Nome da instância do número do sistema'],
        'EVOLUTION_APIKEY' => ['API key da Evolution', true, ''],
        'WHATSAPP_NUMBER' => ['Número do WhatsApp do sistema', false, 'Aparece para as famílias adicionarem no grupo'],
        'APK_URL' => ['Link do APK', false, 'Release do GitHub'],
    ];

    private static ?array $cache = null;

    public static function get(string $key): ?string
    {
        if (self::$cache === null) {
            self::$cache = [];
            try {
                foreach (Db::all('SELECT key, value FROM settings') as $r) self::$cache[$r['key']] = $r['value'];
            } catch (\Throwable) {
                // banco ainda não criado: usa só o .env
            }
        }
        return self::$cache[$key] ?? null;
    }

    /** Para a tela: segredos aparecem só como "configurado" + últimos 4 caracteres */
    public static function forScreen(): array
    {
        $out = [];
        foreach (self::FIELDS as $k => [$label, $secret, $help]) {
            $v = env($k);
            $out[] = [
                'key' => $k, 'label' => $label, 'secret' => $secret, 'help' => $help,
                'configured' => (bool)$v,
                'value' => $secret ? ($v ? '••••' . substr($v, -4) : '') : ($v ?? ''),
                'origin' => self::get($k) ? 'app' : ($v ? '.env' : null),
            ];
        }
        return $out;
    }

    public static function save(array $in): void
    {
        foreach ($in as $k => $v) {
            if (!isset(self::FIELDS[$k])) continue;
            $v = trim((string)$v);
            if (self::FIELDS[$k][1] && str_starts_with($v, '••••')) continue; // segredo não alterado
            Db::exec(
                'INSERT INTO settings (key, value, updated_at) VALUES (?, ?, now())
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
                [$k, $v === '' ? null : $v]
            );
        }
        self::$cache = null;
    }

    /** Testa a chave da OpenAI com uma chamada mínima */
    public static function testOpenAI(): array
    {
        if (!env('OPENAI_API_KEY')) return ['ok' => false, 'msg' => 'Chave não configurada.'];
        try {
            $o = OpenAI::json('Responda JSON {"ok":true}', 'teste', null, 20);
            return ['ok' => !empty($o['ok']), 'msg' => 'Chave da OpenAI funcionando.'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
    }
}
