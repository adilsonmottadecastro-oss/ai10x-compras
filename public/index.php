<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\{Auth, Catalog, Db, Flyers, Http, Insights, Lists, Push, Receipts, Settings, Stores, Tools, WhatsApp};

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (PHP_SAPI === 'cli-server' && $path !== '/' && is_file(__DIR__ . $path)) return false;

if (!str_starts_with($path, '/api/')) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/app.html');
    exit;
}

header('Cache-Control: no-store');
// App Android (Capacitor) roda em outra origem
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, ['https://localhost', 'capacitor://localhost', 'http://localhost'], true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    if ($method === 'OPTIONS') exit;
}

function upload(): array
{
    $f = $_FILES['file'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) Http::error('Envie uma imagem.');
    if ($f['size'] > 15 * 1024 * 1024) Http::error('Arquivo muito grande (máx. 15 MB).');
    $mime = function_exists('mime_content_type') ? (mime_content_type($f['tmp_name']) ?: $f['type']) : $f['type'];
    if (!preg_match('#^(image/(jpeg|png|webp|heic|heif)|application/pdf)$#', $mime)) Http::error('Formato não suportado.');
    return [file_get_contents($f['tmp_name']), $mime];
}

function route(string $pattern, string $path): ?array
{
    $re = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>\d+)', $pattern) . '$#';
    return preg_match($re, $path, $m) ? array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY) : null;
}

try {
    $r = substr($path, 4); // remove /api
    $in = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? Http::body() : [];

    // ---------- públicas ----------
    if ($r === '/health') Http::json(['ok' => true, 'db' => (bool)Db::value('SELECT 1'), 'time' => date('c')]);
    if ($r === '/config') Http::json([
        'vapid_public_key' => env('VAPID_PUBLIC_KEY'), 'app_name' => env('APP_NAME', 'AI10x Compras'),
        'whatsapp_number' => env('WHATSAPP_NUMBER'), 'ia' => (bool)env('OPENAI_API_KEY'), 'mapas' => (bool)env('GOOGLE_MAPS_API_KEY'),
        'apk_url' => env('APK_URL'),
    ]);
    if ($r === '/auth/register' && $method === 'POST') Http::json(Auth::register($in));
    if ($r === '/auth/login' && $method === 'POST') Http::json(Auth::login($in));
    if ($r === '/auth/logout') { Auth::logout(); Http::json(['ok' => true]); }
    if ($r === '/webhook/evolution' && $method === 'POST') {
        if (!hash_equals((string)env('WEBHOOK_TOKEN'), (string)($_GET['token'] ?? ''))) Http::error('não autorizado', 403);
        Http::json(WhatsApp::webhook($in));
    }
    if ($r === '/cron' ) {
        if (!hash_equals((string)env('CRON_TOKEN'), (string)($_GET['token'] ?? ''))) Http::error('não autorizado', 403);
        set_time_limit(0);
        $job = $_GET['job'] ?? '';
        Http::json(match ($job) {
            'encartes' => Flyers::daily(),
            'alertas' => Push::promoAlerts(),
            default => Http::error('job inválido'),
        });
    }

    // ---------- autenticadas ----------
    $user = Auth::user();
    $uid = (int)$user['id'];

    if ($r === '/me') {
        $h = $user['household_id'] ? Db::one('SELECT id, name, invite_code, home_address, home_lat, home_lng, radius_km, wa_group_jid IS NOT NULL AS grupo_vinculado FROM households WHERE id = ?', [$user['household_id']]) : null;
        $members = $h ? Db::all('SELECT id, name, email, phone, role FROM users WHERE household_id = ? ORDER BY id', [$h['id']]) : [];
        Http::json(['user' => $user, 'household' => $h, 'members' => $members]);
    }
    if ($r === '/profile' && $method === 'POST') {
        $phone = Auth::phone((string)($in['phone'] ?? ''));
        Db::exec('UPDATE users SET name = COALESCE(NULLIF(?, \'\'), name), phone = ? WHERE id = ?', [trim((string)($in['name'] ?? '')), $phone ?: null, $uid]);
        if (!empty($in['password'])) {
            if (strlen($in['password']) < 6) Http::error('A senha precisa ter pelo menos 6 caracteres.');
            Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($in['password'], PASSWORD_DEFAULT), $uid]);
        }
        Http::json(['ok' => true]);
    }
    // Administração do sistema (primeiro usuário cadastrado é o administrador)
    if (str_starts_with($r, '/admin/')) {
        if (!$user['is_admin']) Http::error('Só o administrador do sistema pode fazer isso.', 403);
        if ($r === '/admin/settings' && $method === 'GET') Http::json(['fields' => Settings::forScreen(),
            'webhook_url' => rtrim((string)env('APP_URL', 'https://' . ($_SERVER['HTTP_HOST'] ?? '')), '/') . '/api/webhook/evolution?token=' . env('WEBHOOK_TOKEN')]);
        if ($r === '/admin/settings' && $method === 'POST') { Settings::save($in); Http::json(['ok' => true, 'fields' => Settings::forScreen()]); }
        if ($r === '/admin/test-openai' && $method === 'POST') Http::json(Settings::testOpenAI());
        if ($r === '/admin/flyer-sources' && $method === 'GET') Http::json([
            'sources' => Db::all('SELECT fs.*, s.name AS store_name FROM flyer_sources fs LEFT JOIN stores s ON s.id = fs.store_id ORDER BY fs.store_id NULLS FIRST, fs.last_media_at DESC NULLS LAST'),
            'stores' => Db::all('SELECT id, name, address FROM stores WHERE active ORDER BY name'),
        ]);
        if ($p = route('/admin/flyer-sources/{id}', $r)) {
            $storeId = $in['store_id'] ?? null;
            if (!$storeId && !empty($in['new_store_name'])) {
                $storeId = Db::insert('stores', ['name' => trim((string)$in['new_store_name']), 'flyer_status' => 'whatsapp']);
                Db::exec('INSERT INTO household_stores (household_id, store_id) SELECT id, ? FROM households ON CONFLICT DO NOTHING', [$storeId]);
            }
            Db::exec('UPDATE flyer_sources SET store_id = ?, active = ? WHERE id = ?', [$storeId ?: null, ($in['active'] ?? true) ? 'true' : 'false', $p['id']]);
            if ($storeId) Db::exec("UPDATE stores SET flyer_status = 'whatsapp' WHERE id = ?", [$storeId]);
            Http::json(['ok' => true]);
        }
        Http::error('Rota não encontrada.', 404);
    }

    $hid = Auth::householdId();

    if ($r === '/household' && $method === 'POST') {
        $sets = ['name = COALESCE(NULLIF(?, \'\'), name)', 'radius_km = ?'];
        $params = [trim((string)($in['name'] ?? '')), max(0.5, min(50, (float)($in['radius_km'] ?? 5)))];
        if (!empty($in['home_address'])) {
            $geo = Stores::geocodeAddress((string)$in['home_address']);
            if (!$geo) Http::error('Não encontrei esse endereço. Confira e tente de novo (precisa da chave do Google Maps).');
            array_push($sets, 'home_address = ?', 'home_lat = ?', 'home_lng = ?');
            array_push($params, $geo['address'], $geo['lat'], $geo['lng']);
        }
        $params[] = $hid;
        Db::exec('UPDATE households SET ' . implode(',', $sets) . ' WHERE id = ?', $params);
        Stores::refreshDistances($hid);
        Http::json(['ok' => true]);
    }

    // Lista
    if ($r === '/list' && $method === 'GET') Http::json(Lists::items($hid));
    if ($r === '/list/items' && $method === 'POST') {
        $items = !empty($in['items']) ? $in['items'] : Lists::parseText((string)($in['text'] ?? ''));
        Http::json(['added' => Lists::add($hid, $items, (string)($in['source'] ?? 'manual'), $uid), 'list' => Lists::items($hid)]);
    }
    if ($p = route('/list/items/{id}', $r)) {
        if ($method === 'DELETE') Lists::remove($hid, (int)$p['id']);
        else Lists::update($hid, (int)$p['id'], $in);
        Http::json(Lists::items($hid));
    }
    if ($r === '/list/finish' && $method === 'POST') { Lists::finish($hid); Http::json(Lists::items($hid)); }
    if ($r === '/list/suggestions') Http::json(Insights::suggestions($hid));
    if ($r === '/list/where') Http::json(Insights::whereToBuy($hid));
    if ($r === '/list/tips') Http::json(Insights::listTips($hid));
    if ($r === '/list/whatsapp-text') Http::json(['text' => Lists::asText($hid)]);

    // Catálogo
    if ($r === '/products/search') Http::json(Catalog::search((string)($_GET['q'] ?? '')));
    if ($p = route('/products/{id}', $r)) Http::json(Tools::productHistory($hid, (int)$p['id']));

    // Notas
    if ($r === '/receipts' && $method === 'GET') Http::json(Receipts::list($hid));
    if ($r === '/receipts/url' && $method === 'POST') Http::json(Receipts::importUrl((string)($in['url'] ?? ''), $hid, $uid));
    if ($r === '/receipts/photo' && $method === 'POST') { [$bin, $mime] = upload(); Http::json(Receipts::importPhoto($bin, $mime, $hid, $uid)); }
    if ($p = route('/receipts/{id}', $r)) {
        if ($method === 'DELETE') { Db::exec('DELETE FROM receipts WHERE id = ? AND household_id = ?', [$p['id'], $hid]); Http::json(['ok' => true]); }
        Http::json(Receipts::get((int)$p['id'], $hid));
    }

    // Mercados e encartes
    if ($r === '/stores' && $method === 'GET') Http::json(Stores::forHousehold($hid));
    if ($r === '/stores/discover' && $method === 'POST') Http::json(Stores::discover($hid));
    if ($p = route('/stores/{id}', $r)) {
        if ($method === 'DELETE') { Db::exec('DELETE FROM household_stores WHERE household_id = ? AND store_id = ?', [$hid, $p['id']]); Http::json(['ok' => true]); }
        if (array_key_exists('flyer_url', $in)) Db::exec('UPDATE stores SET flyer_url = NULLIF(?, \'\'), flyer_status = \'manual\' WHERE id = ?', [trim((string)$in['flyer_url']), $p['id']]);
        if (array_key_exists('favorite', $in)) Db::exec('UPDATE household_stores SET favorite = ? WHERE household_id = ? AND store_id = ?', [$in['favorite'] ? 'true' : 'false', $hid, $p['id']]);
        Http::json(['ok' => true]);
    }
    if ($p = route('/stores/{id}/discover-flyer', $r)) Http::json(['url' => Flyers::discoverUrl((int)$p['id'])]);
    if ($p = route('/stores/{id}/process-flyer', $r)) { set_time_limit(600); Http::json(Flyers::process((int)$p['id'])); }
    if ($p = route('/stores/{id}/upload-flyer', $r)) {
        set_time_limit(600);
        [$bin, $mime] = upload();
        Http::json(Flyers::process((int)$p['id'], null, $mime === 'application/pdf' ? ['pdf', $bin] : ['image', $bin, $mime]));
    }
    if ($r === '/offers') Http::json(Insights::offers($hid, $_GET['q'] ?? null));
    if ($r === '/offers/feedback' && $method === 'POST') { Insights::feedback($hid, (int)$in['product_id'], (bool)$in['accepted']); Http::json(['ok' => true]); }

    // Na loja
    if ($r === '/tools/label' && $method === 'POST') { [$bin, $mime] = upload(); Http::json(Tools::readLabel($bin, $mime, $hid, isset($_POST['store_id']) ? (int)$_POST['store_id'] ?: null : null)); }
    if ($r === '/tools/compare' && $method === 'POST') Http::json(Tools::compare($in['items'] ?? []));

    // Gastos
    if ($r === '/dashboard') Http::json(Insights::dashboard($hid, (int)($_GET['months'] ?? 6)));

    // Push
    if ($r === '/push/subscribe' && $method === 'POST') { Push::subscribe($uid, $in); Http::json(['ok' => true]); }
    if ($r === '/push/test' && $method === 'POST') Http::json(['enviados' => Push::toHousehold($hid, '🛒 AI10x Compras', 'Notificações funcionando!')]);

    Http::error('Rota não encontrada.', 404);
} catch (PDOException $e) {
    Db::log('erro_db', $e->getMessage());
    Http::error('Erro no banco de dados.', 500);
} catch (Throwable $e) {
    Http::error($e->getMessage(), 500);
}
