<?php
declare(strict_types=1);

namespace App;

/** Cliente mínimo da API da OpenAI (Chat Completions com saída JSON) */
final class OpenAI
{
    public static function enabled(): bool
    {
        return (bool)env('OPENAI_API_KEY');
    }

    /**
     * @param array $content partes da mensagem do usuário: texto e/ou imagens
     *        ex.: [['type'=>'text','text'=>'...'], ['type'=>'image_url','image_url'=>['url'=>'data:...']]]
     */
    public static function json(string $system, array|string $content, ?string $model = null, int $timeout = 120): array
    {
        if (!self::enabled()) throw new \RuntimeException('Chave da OpenAI não configurada (OPENAI_API_KEY no .env).');
        if (is_string($content)) $content = [['type' => 'text', 'text' => $content]];
        [$status, $body] = Http::request('POST', 'https://api.openai.com/v1/chat/completions', [
            'Authorization: Bearer ' . env('OPENAI_API_KEY'),
        ], [
            'model' => $model ?? env('OPENAI_MODEL', 'gpt-4.1-mini'),
            'response_format' => ['type' => 'json_object'],
            'temperature' => 0.1,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $content],
            ],
        ], $timeout);
        $data = json_decode($body, true);
        if ($status >= 300 || !isset($data['choices'][0]['message']['content'])) {
            throw new \RuntimeException('OpenAI respondeu ' . $status . ': ' . mb_substr($body, 0, 300));
        }
        $out = json_decode($data['choices'][0]['message']['content'], true);
        return is_array($out) ? $out : [];
    }

    public static function image(string $binaryOrUrl, string $mime = 'image/jpeg'): array
    {
        $url = str_starts_with($binaryOrUrl, 'http') || str_starts_with($binaryOrUrl, 'data:')
            ? $binaryOrUrl
            : 'data:' . $mime . ';base64,' . base64_encode($binaryOrUrl);
        return ['type' => 'image_url', 'image_url' => ['url' => $url, 'detail' => 'high']];
    }
}
