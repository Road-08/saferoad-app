<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SecurityReport;
use App\Services\RouteSafetyService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RouteScoreApiController extends Controller
{
    public function __construct(private RouteSafetyService $routeSafetyService) {}

    public function score(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'routes' => ['required', 'array', 'min:1', 'max:5'],
            'routes.*.id' => ['required'],
            'routes.*.coordinates' => ['required', 'array', 'min:2'],
            'routes.*.coordinates.*' => ['required', 'array', 'min:2'],
            'routes.*.duration' => ['nullable', 'numeric'],
            'routes.*.distance' => ['nullable', 'numeric'],
            'mode' => ['nullable', 'string', 'in:general,women,all'],
        ], [
            'routes.required' => 'Data rute harus disertakan.',
            'routes.*.coordinates.required' => 'Koordinat rute tidak boleh kosong.',
        ]);

        // Mode sepenuhnya ditentukan oleh server berdasarkan akses Women Zone user
        $user = $request->user();
        $mode = ($user && $user->canAccessWomenZone()) ? 'women' : 'general';

        $calculated = $this->routeSafetyService->calculateScores($validated['routes'], $mode);

        return response()->json([
            'success' => true,
            'mode' => $mode,
            'data' => $calculated,
            'server_time' => now()->setTimezone('Asia/Jakarta')->toIso8601String(),
            'disclaimer' => 'Skor adalah indikator keselamatan berdasarkan data fasilitas dan laporan komunitas.',
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    /**
     * Endpoint polling untuk mengecek apakah ada laporan baru atau perubahan status laporan
     * sehingga frontend peta dapat memperbarui skor rute tanpa refresh halaman penuh.
     * GET /api/routes/updates
     */
    public function updates(Request $request): JsonResponse
    {
        $latestReport = SecurityReport::latest('updated_at')->first(['updated_at']);
        $latestUpdate = $latestReport?->updated_at ? $latestReport->updated_at->toIso8601String() : null;

        $hasChanges = false;
        if ($since = $request->query('since')) {
            try {
                $sinceTime = Carbon::parse($since);
                if ($latestReport && $latestReport->updated_at && $latestReport->updated_at->gt($sinceTime)) {
                    $hasChanges = true;
                }
            } catch (\Exception $e) {
                // Ignore parse errors
            }
        }

        return response()->json([
            'success' => true,
            'latest_update' => $latestUpdate,
            'has_changes' => $hasChanges,
            'server_time' => now()->setTimezone('Asia/Jakarta')->toIso8601String(),
        ]);
    }
}
