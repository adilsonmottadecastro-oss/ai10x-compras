<?php
declare(strict_types=1);

namespace App;

final class Stores
{
    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /** Mercado vindo de nota fiscal: identificado pelo CNPJ */
    public static function fromCnpj(string $cnpj, string $name, ?string $address, ?int $householdId = null): int
    {
        $cnpj = preg_replace('/\D/', '', $cnpj);
        $id = $cnpj ? Db::value('SELECT id FROM stores WHERE cnpj = ?', [$cnpj]) : null;
        if (!$id) {
            // tenta casar com um mercado já mapeado pelo nome
            $norm = Text::norm($name);
            foreach (Db::all('SELECT id, name, cnpj FROM stores WHERE cnpj IS NULL') as $s) {
                if (Text::similarity($norm, Text::norm($s['name'])) > 0.7) {
                    Db::exec('UPDATE stores SET cnpj = ? WHERE id = ?', [$cnpj, $s['id']]);
                    $id = $s['id'];
                    break;
                }
            }
        }
        if (!$id) {
            $id = Db::insert('stores', [
                'cnpj' => $cnpj ?: null, 'name' => Catalog::prettyName($name), 'address' => $address,
                'flyer_status' => 'sem_site',
            ]);
            self::geocode((int)$id, $address);
        }
        if ($householdId) {
            Db::exec('INSERT INTO household_stores (household_id, store_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$householdId, $id]);
            self::refreshDistances($householdId);
        }
        return (int)$id;
    }

    public static function geocode(int $storeId, ?string $address): void
    {
        $key = env('GOOGLE_MAPS_API_KEY');
        if (!$key || !$address) return;
        try {
            [, $body] = Http::request('GET', 'https://maps.googleapis.com/maps/api/geocode/json?' . http_build_query([
                'address' => $address, 'key' => $key, 'region' => 'br', 'language' => 'pt-BR',
            ]), null, null, 10);
            $loc = json_decode($body, true)['results'][0]['geometry']['location'] ?? null;
            if ($loc) Db::exec('UPDATE stores SET lat = ?, lng = ? WHERE id = ?', [$loc['lat'], $loc['lng'], $storeId]);
        } catch (\Throwable) {
        }
    }

    /** Endereço de casa -> coordenadas */
    public static function geocodeAddress(string $address): ?array
    {
        $key = env('GOOGLE_MAPS_API_KEY');
        if (!$key) return null;
        [, $body] = Http::request('GET', 'https://maps.googleapis.com/maps/api/geocode/json?' . http_build_query([
            'address' => $address, 'key' => $key, 'region' => 'br', 'language' => 'pt-BR',
        ]), null, null, 10);
        $r = json_decode($body, true)['results'][0] ?? null;
        return $r ? ['lat' => $r['geometry']['location']['lat'], 'lng' => $r['geometry']['location']['lng'], 'address' => $r['formatted_address']] : null;
    }

    /** Busca supermercados no raio da casa pelo Google Places (New) */
    public static function discover(int $householdId): array
    {
        $h = Db::one('SELECT * FROM households WHERE id = ?', [$householdId]);
        if (!$h || $h['home_lat'] === null) throw new \RuntimeException('Cadastre o endereço de casa primeiro.');
        $key = env('GOOGLE_MAPS_API_KEY');
        if (!$key) throw new \RuntimeException('Chave do Google Maps não configurada (GOOGLE_MAPS_API_KEY).');
        $radius = min(50000, (float)$h['radius_km'] * 1000);
        $found = 0;
        foreach ([['supermarket'], ['grocery_store', 'market']] as $types) {
            [$st, $body] = Http::request('POST', 'https://places.googleapis.com/v1/places:searchNearby', [
                'X-Goog-Api-Key: ' . $key,
                'X-Goog-FieldMask: places.id,places.displayName,places.formattedAddress,places.location,places.websiteUri,places.nationalPhoneNumber,places.businessStatus',
            ], [
                'includedTypes' => $types,
                'maxResultCount' => 20,
                'rankPreference' => 'DISTANCE',
                'languageCode' => 'pt-BR',
                'locationRestriction' => ['circle' => [
                    'center' => ['latitude' => (float)$h['home_lat'], 'longitude' => (float)$h['home_lng']],
                    'radius' => $radius,
                ]],
            ], 20);
            if ($st >= 300) throw new \RuntimeException('Google Places: ' . mb_substr($body, 0, 300));
            foreach (json_decode($body, true)['places'] ?? [] as $p) {
                if (($p['businessStatus'] ?? 'OPERATIONAL') !== 'OPERATIONAL') continue;
                $id = Db::value('SELECT id FROM stores WHERE place_id = ?', [$p['id']]);
                $data = [
                    'name' => $p['displayName']['text'] ?? 'Mercado',
                    'address' => $p['formattedAddress'] ?? null,
                    'lat' => $p['location']['latitude'] ?? null,
                    'lng' => $p['location']['longitude'] ?? null,
                    'phone' => $p['nationalPhoneNumber'] ?? null,
                    'website' => $p['websiteUri'] ?? null,
                ];
                if (!$id) {
                    $data['place_id'] = $p['id'];
                    $data['flyer_status'] = $data['website'] ? 'pendente' : 'sem_site';
                    $id = Db::insert('stores', $data);
                    $found++;
                } else {
                    Db::exec('UPDATE stores SET name=?, address=?, lat=?, lng=?, phone=?, website=COALESCE(?, website) WHERE id=?', [
                        $data['name'], $data['address'], $data['lat'], $data['lng'], $data['phone'], $data['website'], $id,
                    ]);
                }
                Db::exec('INSERT INTO household_stores (household_id, store_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$householdId, $id]);
            }
        }
        self::refreshDistances($householdId);
        return ['novos' => $found, 'mercados' => self::forHousehold($householdId)];
    }

    public static function refreshDistances(int $householdId): void
    {
        $h = Db::one('SELECT home_lat, home_lng FROM households WHERE id = ?', [$householdId]);
        if (!$h || $h['home_lat'] === null) return;
        foreach (Db::all('SELECT s.id, s.lat, s.lng FROM stores s JOIN household_stores hs ON hs.store_id = s.id WHERE hs.household_id = ?', [$householdId]) as $s) {
            if ($s['lat'] === null) continue;
            $d = self::haversine((float)$h['home_lat'], (float)$h['home_lng'], (float)$s['lat'], (float)$s['lng']);
            Db::exec('UPDATE household_stores SET distance_km = ? WHERE household_id = ? AND store_id = ?', [round($d, 2), $householdId, $s['id']]);
        }
    }

    public static function forHousehold(int $householdId): array
    {
        return Db::all(
            "SELECT s.id, s.name, s.address, s.phone, s.website, s.flyer_url, s.instagram, s.flyer_status, s.lat, s.lng,
                    hs.distance_km, hs.favorite,
                    (SELECT count(*) FROM prices p WHERE p.store_id = s.id AND p.source = 'encarte'
                       AND (p.valid_until IS NULL OR p.valid_until >= CURRENT_DATE) AND p.observed_at > now() - interval '10 days') AS ofertas_ativas,
                    (SELECT max(created_at) FROM flyers f WHERE f.store_id = s.id AND f.status = 'processado') AS ultimo_encarte
               FROM stores s JOIN household_stores hs ON hs.store_id = s.id
              WHERE hs.household_id = ? AND s.active
              ORDER BY hs.favorite DESC, hs.distance_km NULLS LAST, s.name",
            [$householdId]
        );
    }
}
