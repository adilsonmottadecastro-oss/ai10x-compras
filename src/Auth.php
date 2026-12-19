<?php
declare(strict_types=1);

namespace App;

final class Auth
{
    private static ?array $user = null;

    public static function user(): array
    {
        if (self::$user) return self::$user;
        $token = '';
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/Bearer\s+([a-f0-9]{64})/i', $h, $m)) $token = $m[1];
        if (!$token && !empty($_COOKIE['ai10x_token']) && preg_match('/^[a-f0-9]{64}$/', $_COOKIE['ai10x_token'])) {
            $token = $_COOKIE['ai10x_token'];
        }
        if (!$token) Http::error('Faça login para continuar.', 401);
        $u = Db::one(
            'SELECT u.id, u.name, u.email, u.phone, u.household_id, u.role, u.is_admin
               FROM auth_tokens t JOIN users u ON u.id = t.user_id WHERE t.token = ?',
            [$token]
        );
        if (!$u) Http::error('Sessão expirada. Entre novamente.', 401);
        Db::exec('UPDATE auth_tokens SET last_used_at = now() WHERE token = ?', [$token]);
        return self::$user = $u;
    }

    public static function householdId(): int
    {
        $u = self::user();
        if (!$u['household_id']) Http::error('Crie ou entre em uma casa primeiro.', 409);
        return (int)$u['household_id'];
    }

    public static function register(array $in): array
    {
        $name = trim((string)($in['name'] ?? ''));
        $email = mb_strtolower(trim((string)($in['email'] ?? '')));
        $pass = (string)($in['password'] ?? '');
        $phone = self::phone((string)($in['phone'] ?? ''));
        $invite = strtoupper(trim((string)($in['invite_code'] ?? '')));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) Http::error('Informe nome e e-mail válidos.');
        if (strlen($pass) < 6) Http::error('A senha precisa ter pelo menos 6 caracteres.');
        if (Db::value('SELECT 1 FROM users WHERE email = ?', [$email])) Http::error('Este e-mail já tem conta. Faça login.');

        $householdId = null;
        $role = 'dono';
        if ($invite !== '') {
            $householdId = Db::value('SELECT id FROM households WHERE invite_code = ?', [$invite]);
            if (!$householdId) Http::error('Código de convite não encontrado.');
            $role = 'membro';
        } else {
            $householdId = Db::insert('households', [
                'name' => 'Casa de ' . explode(' ', $name)[0],
                'invite_code' => self::code(),
            ]);
            Db::insert('shopping_lists', ['household_id' => $householdId]);
        }
        $isFirst = !Db::value('SELECT 1 FROM users LIMIT 1');
        $id = Db::insert('users', [
            'household_id' => $householdId, 'name' => $name, 'email' => $email, 'phone' => $phone ?: null,
            'password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'role' => $role, 'is_admin' => $isFirst,
        ]);
        return self::issue($id);
    }

    public static function login(array $in): array
    {
        $email = mb_strtolower(trim((string)($in['email'] ?? '')));
        $u = Db::one('SELECT id, password_hash FROM users WHERE email = ?', [$email]);
        if (!$u || !password_verify((string)($in['password'] ?? ''), $u['password_hash'])) {
            Http::error('E-mail ou senha incorretos.', 401);
        }
        return self::issue((int)$u['id']);
    }

    public static function logout(): void
    {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/Bearer\s+([a-f0-9]{64})/i', $h, $m)) Db::exec('DELETE FROM auth_tokens WHERE token = ?', [$m[1]]);
        if (!empty($_COOKIE['ai10x_token'])) Db::exec('DELETE FROM auth_tokens WHERE token = ?', [$_COOKIE['ai10x_token']]);
        setcookie('ai10x_token', '', ['expires' => 1, 'path' => '/']);
    }

    private static function issue(int $userId): array
    {
        $token = bin2hex(random_bytes(32));
        Db::exec('INSERT INTO auth_tokens (token, user_id) VALUES (?, ?)', [$token, $userId]);
        setcookie('ai10x_token', $token, [
            'expires' => time() + 86400 * 365, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']),
            'httponly' => true, 'samesite' => 'Lax',
        ]);
        return ['token' => $token];
    }

    public static function phone(string $p): string
    {
        $d = preg_replace('/\D/', '', $p);
        if ($d === '') return '';
        if (strlen($d) <= 11) $d = '55' . $d;
        return $d;
    }

    public static function code(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $c = '';
        for ($i = 0; $i < 6; $i++) $c .= $chars[random_int(0, strlen($chars) - 1)];
        return $c;
    }
}
