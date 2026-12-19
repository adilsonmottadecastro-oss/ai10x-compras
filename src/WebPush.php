<?php
declare(strict_types=1);

namespace App;

/**
 * Web Push sem dependências (RFC 8291 aes128gcm + VAPID RFC 8292), só com OpenSSL.
 * VAPID_PUBLIC_KEY: ponto público P-256 (65 bytes) em base64url
 * VAPID_PRIVATE_KEY: escalar privado (32 bytes) em base64url
 */
final class WebPush
{
    private const SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function b64u(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function unb64u(string $s): string
    {
        return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
    }

    /** Gera um par de chaves VAPID */
    public static function createKeys(): array
    {
        $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $d = openssl_pkey_get_details($k)['ec'];
        return [
            'publicKey' => self::b64u("\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT)),
            'privateKey' => self::b64u(str_pad($d['d'], 32, "\0", STR_PAD_LEFT)),
        ];
    }

    private static function publicPem(string $raw65): string
    {
        $der = hex2bin(self::SPKI_PREFIX) . $raw65;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function privatePem(string $d32, string $pub65): string
    {
        // SEC1 ECPrivateKey (prime256v1)
        $der = hex2bin('30770201010420') . $d32 . hex2bin('a00a06082a8648ce3d030107a144034200') . $pub65;
        return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
    }

    private static function hkdf(string $salt, string $ikm, string $info, int $len): string
    {
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        return substr(hash_hmac('sha256', $info . "\x01", $prk, true), 0, $len);
    }

    /** Converte assinatura DER (ECDSA) em r||s de 64 bytes */
    private static function derToRaw(string $der): string
    {
        $pos = 2;
        if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $pos++; // 0x02
            $len = ord($der[$pos++]);
            $int = substr($der, $pos, $len);
            $pos += $len;
            $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
        }
        return $out;
    }

    private static function vapidHeader(string $endpoint, string $pub, string $priv, string $subject): string
    {
        $p = parse_url($endpoint);
        $aud = $p['scheme'] . '://' . $p['host'];
        $h = self::b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $c = self::b64u(json_encode(['aud' => $aud, 'exp' => time() + 43200, 'sub' => $subject]));
        $key = openssl_pkey_get_private(self::privatePem(self::unb64u($priv), self::unb64u($pub)));
        if (!$key) throw new \RuntimeException('Chave VAPID privada inválida.');
        openssl_sign("$h.$c", $sig, $key, OPENSSL_ALGO_SHA256);
        return 'vapid t=' . "$h.$c." . self::b64u(self::derToRaw($sig)) . ', k=' . $pub;
    }

    private static function encrypt(string $payload, string $uaPublicB64, string $authB64): string
    {
        $uaPublic = self::unb64u($uaPublicB64);
        $authSecret = self::unb64u($authB64);
        $eph = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $ed = openssl_pkey_get_details($eph)['ec'];
        $asPublic = "\x04" . str_pad($ed['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ed['y'], 32, "\0", STR_PAD_LEFT);
        $shared = openssl_pkey_derive(openssl_pkey_get_public(self::publicPem($uaPublic)), $eph, 32);
        if ($shared === false) throw new \RuntimeException('Falha no ECDH');
        $shared = str_pad($shared, 32, "\0", STR_PAD_LEFT);

        $ikm = self::hkdf($authSecret, $shared, "WebPush: info\0" . $uaPublic . $asPublic, 32);
        $salt = random_bytes(16);
        $cek = self::hkdf($salt, $ikm, "Content-Encoding: aes128gcm\0", 16);
        $nonce = self::hkdf($salt, $ikm, "Content-Encoding: nonce\0", 12);
        $tag = '';
        $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
        return $salt . pack('N', 4096) . chr(65) . $asPublic . $ct . $tag;
    }

    /** Envia; retorna o status HTTP (201 = ok, 404/410 = inscrição expirada) */
    public static function send(array $sub, string $payload): int
    {
        $pub = (string)env('VAPID_PUBLIC_KEY');
        $priv = (string)env('VAPID_PRIVATE_KEY');
        $body = self::encrypt($payload, $sub['p256dh'], $sub['auth']);
        $ch = curl_init($sub['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: normal',
                'Authorization: ' . self::vapidHeader($sub['endpoint'], $pub, $priv, (string)env('VAPID_SUBJECT', 'mailto:contato@ai10x.com.br')),
            ],
        ]);
        curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $status;
    }
}
