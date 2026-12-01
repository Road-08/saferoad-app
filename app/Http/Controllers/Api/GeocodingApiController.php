<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class GeocodingApiController extends Controller
{
    /**
     * Proxy pencarian lokasi Nominatim OpenStreetMap (khusus wilayah Indonesia)
     * dengan caching 30 menit dan User-Agent aplikasi sesuai kebijakan Nominatim.
     *
     * GET /api/geocode/search?q=...
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:3', 'max:160'],
        ], [
            'q.required' => 'Kata kunci lokasi wajib diisi.',
            'q.min' => 'Masukkan minimal 3 karakter untuk mencari lokasi.',
        ]);

        $query = trim($validated['q']);
        $cacheKey = 'nominatim_geocode_id_' . md5(mb_strtolower($query));

        try {
            $results = Cache::remember($cacheKey, now()->addMinutes(30), function () use ($query) {
                $response = Http::withHeaders([
                    'User-Agent' => 'SafeRoad/1.0 (https://saferoad.local; support@saferoad.test)',
                    'Accept' => 'application/json',
                    'Accept-Language' => 'id,en;q=0.8',
                ])
                    ->timeout(12)
                    ->get('https://nominatim.openstreetmap.org/search', [
                        'q' => $query,
                        'format' => 'jsonv2',
                        'addressdetails' => 1,
                        'countrycodes' => 'id',
                        'limit' => 5,
                    ]);

                if (! $response->successful()) {
                    throw new \RuntimeException('Nominatim HTTP ' . $response->status());
                }

                $items = $response->json();
                if (! is_array($items)) {
                    return [];
                }

                return collect($items)
                    ->take(5)
                    ->map(function (array $item): array {
                        $displayName = (string) ($item['display_name'] ?? '');
                        $shortName = (string) ($item['name'] ?? '');
                        if ($shortName === '' && $displayName !== '') {
                            $parts = explode(',', $displayName);
                            $shortName = trim($parts[0]);
                        }

                        return [
                            'place_id' => (string) ($item['place_id'] ?? uniqid('loc_')),
                            'name' => $shortName !== '' ? $shortName : 'Lokasi Terpilih',
                            'display_name' => $displayName,
                            'latitude' => (float) ($item['lat'] ?? 0),
                            'longitude' => (float) ($item['lon'] ?? 0),
                        ];
                    })
                    ->filter(fn (array $item) => $item['latitude'] >= -90 && $item['latitude'] <= 90 && $item['longitude'] >= -180 && $item['longitude'] <= 180)
                    ->values()
                    ->all();
            });

            return response()->json([
                'success' => true,
                'query' => $query,
                'data' => $results,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal terhubung ke layanan pencarian lokasi. Periksa koneksi Anda atau coba lagi.',
                'data' => [],
            ], 503);
        }
    }
}

