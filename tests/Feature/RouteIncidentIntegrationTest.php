<?php

namespace Tests\Feature;

use App\Enums\InspectionStatus;
use App\Enums\ReportStatus;
use App\Models\SafetyFacility;
use App\Models\SecurityReport;
use App\Models\User;
use App\Services\RouteSafetyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RouteIncidentIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $masyarakat;

    private User $keamanan;

    private RouteSafetyService $routeService;

    // Koordinat simulasi Jalan Ahmad Yani (Segmen sepanjang ~1 km)
    private array $routeJalanAhmadYani;

    // Koordinat rute alternatif (Jalan alternatif yang jauh dari Jalan Ahmad Yani)
    private array $routeAlternatif;

    protected function setUp(): void
    {
        parent::setUp();

        $this->routeService = app(RouteSafetyService::class);

        $this->masyarakat = User::factory()->create([
            'role' => 'masyarakat',
            'email' => 'warga@saferoad.test',
        ]);

        $this->keamanan = User::factory()->create([
            'role' => 'keamanan',
            'email' => 'keamanan@saferoad.test',
        ]);

        // Fasilitas dasar di area rute
        SafetyFacility::create([
            'name' => 'Penerangan Jalan A. Yani 1',
            'type' => 'street_light',
            'latitude' => -7.3105,
            'longitude' => 112.7305,
            'status' => 'active',
            'condition' => 'aktif',
        ]);

        SafetyFacility::create([
            'name' => 'CCTV Persimpangan A. Yani',
            'type' => 'cctv',
            'latitude' => -7.3150,
            'longitude' => 112.7300,
            'status' => 'active',
            'condition' => 'aktif',
        ]);

        // Rute 1: Melintasi Jalan Ahmad Yani (-7.3100 -> -7.3200)
        $this->routeJalanAhmadYani = [
            'id' => 'Route_Ahmad_Yani',
            'duration' => 600,
            'coordinates' => [
                [-7.3100, 112.7300],
                [-7.3150, 112.7300],
                [-7.3200, 112.7300],
            ],
        ];

        // Rute 2: Melintasi jalur alternatif yang terpisah (~2 km ke timur)
        $this->routeAlternatif = [
            'id' => 'Route_Alternatif',
            'duration' => 630,
            'coordinates' => [
                [-7.3100, 112.7500],
                [-7.3150, 112.7500],
                [-7.3200, 112.7500],
            ],
        ];
    }

    /**
     * Skenario 1:
     * - Skor awal rute tinggi / aman (misal ~90).
     * - Masyarakat melaporkan pencurian pada Jalan Ahmad Yani.
     * - Pengguna lain mencari rute yang sama.
     * - Pastikan skor rute turun.
     */
    public function test_skenario_1_new_theft_report_reduces_route_score(): void
    {
        // 1. Skor awal sebelum ada laporan
        $initialResults = $this->routeService->calculateScores([$this->routeJalanAhmadYani], 'general');
        $initialScore = $initialResults[0]['score'];
        $this->assertGreaterThanOrEqual(80, $initialScore, 'Skor awal rute harus tinggi / aman');

        // 2. Masyarakat membuat laporan pencurian di Jalan Ahmad Yani (-7.3150, 112.7301)
        $this->actingAs($this->masyarakat)->postJson('/api/reports', [
            'category' => 'Pencurian',
            'description' => 'Pencurian helm dan spion motor di pinggir Jalan Ahmad Yani.',
            'address' => 'Jl. Ahmad Yani No. 45',
            'latitude' => -7.3150,
            'longitude' => 112.7301,
            'incident_at' => now()->toIso8601String(),
        ])->assertStatus(201);

        // 3. Pengguna lain mencari rute yang sama melalui API pencarian rute
        $response = $this->postJson('/api/routes/score', [
            'routes' => [$this->routeJalanAhmadYani],
        ]);

        $response->assertStatus(200);
        $scoredRoutes = $response->json('data');
        $newScore = $scoredRoutes[0]['score'];

        // 4. Pastikan skor rute turun
        $this->assertLessThan($initialScore, $newScore, "Skor rute harus turun setelah laporan pencurian (sebelum: {$initialScore}, sesudah: {$newScore})");
    }

    /**
     * Skenario 2:
     * - Petugas memverifikasi laporan pencurian.
     * - Pastikan skor diperbarui berdasarkan risiko terkonfirmasi (turun lebih dalam).
     */
    public function test_skenario_2_verified_theft_report_further_reduces_score(): void
    {
        // Buat laporan baru dengan status awal waiting_verification
        $report = SecurityReport::create([
            'report_code' => 'SR-261128-YANI',
            'user_id' => $this->masyarakat->id,
            'category' => 'Pencurian',
            'description' => 'Pencurian motor di Jalan Ahmad Yani',
            'address' => 'Jl. Ahmad Yani',
            'latitude' => -7.3150,
            'longitude' => 112.7301,
            'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
            'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
            'severity' => 'tinggi',
        ]);

        $unverifiedScore = $this->routeService->calculateScores([$this->routeJalanAhmadYani], 'general')[0]['score'];

        // Petugas memverifikasi laporan kejadian benar
        $this->actingAs($this->keamanan)->postJson("/api/keamanan/reports/{$report->id}/status", [
            'status' => 'verified_true',
            'inspection_note' => 'Petugas telah memeriksa lokasi kejadian, terkonfirmasi adanya aksi pencurian.',
        ])->assertStatus(200);

        // Pengguna mencari rute kembali
        $verifiedScore = $this->routeService->calculateScores([$this->routeJalanAhmadYani], 'general')[0]['score'];

        // Pastikan skor turun lebih dalam saat terverifikasi
        $this->assertLessThan($unverifiedScore, $verifiedScore, "Skor saat terverifikasi ({$verifiedScore}) harus lebih rendah dari saat pending ({$unverifiedScore})");
    }

    /**
     * Skenario 3:
     * - Petugas menangani kejadian.
     * - Petugas memeriksa lokasi dan menyatakan kondisi sudah aman.
     * - Pastikan skor rute meningkat kembali.
     */
    public function test_skenario_3_handled_and_safe_condition_increases_score_back(): void
    {
        $report = SecurityReport::create([
            'report_code' => 'SR-261128-HANDLED',
            'user_id' => $this->masyarakat->id,
            'category' => 'Pencurian',
            'description' => 'Pencurian motor',
            'address' => 'Jl. Ahmad Yani',
            'latitude' => -7.3150,
            'longitude' => 112.7301,
            'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
            'inspection_status' => InspectionStatus::VERIFIED_TRUE->value,
            'severity' => 'tinggi',
        ]);

        $verifiedScore = $this->routeService->calculateScores([$this->routeJalanAhmadYani], 'general')[0]['score'];

        // 1. Petugas menangani kejadian (handled)
        $this->actingAs($this->keamanan)->postJson("/api/keamanan/reports/{$report->id}/status", [
            'status' => 'handled',
            'inspection_note' => 'Pelaku pencurian telah diamankan oleh patroli gabungan.',
        ])->assertStatus(200);

        $handledScore = $this->routeService->calculateScores([$this->routeJalanAhmadYani], 'general')[0]['score'];
        $this->assertGreaterThan($verifiedScore, $handledScore, "Skor rute harus naik setelah penanganan (sebelum: {$verifiedScore}, sesudah: {$handledScore})");

        // 2. Petugas menyatakan lokasi aman (safe_condition)
        $this->actingAs($this->keamanan)->postJson("/api/keamanan/reports/{$report->id}/status", [
            'status' => 'safe_condition',
            'inspection_note' => 'Kondisi Jalan Ahmad Yani telah aman terkendali.',
        ])->assertStatus(200);

        $safeScore = $this->routeService->calculateScores([$this->routeJalanAhmadYani], 'general')[0]['score'];
        $this->assertGreaterThanOrEqual($handledScore, $safeScore, 'Skor rute harus kembali optimal saat kondisi dinyatakan aman');
    }

    /**
     * Skenario 4:
     * - Pengguna mencari rute alternatif yang tidak melewati lokasi laporan.
     * - Pastikan skor rute alternatif tidak ikut turun akibat laporan di lokasi lain.
     */
    public function test_skenario_4_alternative_route_is_not_affected_by_incident_on_other_route(): void
    {
        // Hitung skor awal kedua rute
        $initial = $this->routeService->calculateScores([$this->routeJalanAhmadYani, $this->routeAlternatif], 'general');
        $initialScoreYani = $initial[0]['score'];
        $initialScoreAlt = $initial[1]['score'];

        // Laporan pencurian hanya ada di Jalan Ahmad Yani (-7.3150, 112.7301)
        SecurityReport::create([
            'report_code' => 'SR-261128-ONLY-YANI',
            'user_id' => $this->masyarakat->id,
            'category' => 'Pencurian',
            'description' => 'Pencurian di Jalan Ahmad Yani',
            'address' => 'Jl. Ahmad Yani',
            'latitude' => -7.3150,
            'longitude' => 112.7301,
            'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
            'inspection_status' => InspectionStatus::VERIFIED_TRUE->value,
            'severity' => 'tinggi',
        ]);

        // Hitung ulang kedua rute
        $after = $this->routeService->calculateScores([$this->routeJalanAhmadYani, $this->routeAlternatif], 'general');
        $afterScoreYani = $after[0]['score'];
        $afterScoreAlt = $after[1]['score'];

        // Rute Ahmad Yani harus turun
        $this->assertLessThan($initialScoreYani, $afterScoreYani);

        // Rute alternatif TIDAK boleh terpengaruh (skor tetap sama)
        $this->assertEquals($initialScoreAlt, $afterScoreAlt, 'Skor rute alternatif tidak boleh berkurang akibat insiden di rute lain');

        // Rute alternatif otomatis menjadi rute rekomendasi paling aman
        $this->assertTrue($after[1]['general_comparison']['is_recommended'], 'Rute alternatif yang aman harus menjadi rute yang direkomendasikan');
    }

    /**
     * Skenario 5:
     * - Ada beberapa laporan pada lokasi yang sama.
     * - Pastikan laporan tidak dihitung ganda dan seluruh laporan relevan tetap diperhitungkan.
     */
    public function test_skenario_5_multiple_reports_at_same_location_do_not_double_count(): void
    {
        // 1 Laporan
        SecurityReport::create([
            'report_code' => 'SR-261128-REP-1',
            'user_id' => $this->masyarakat->id,
            'category' => 'Pencurian',
            'description' => 'Pencurian pertama',
            'address' => 'Jl. Ahmad Yani',
            'latitude' => -7.3150,
            'longitude' => 112.7301,
            'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
            'inspection_status' => InspectionStatus::VERIFIED_TRUE->value,
        ]);

        $scoreSingle = $this->routeService->calculateScores([$this->routeJalanAhmadYani], 'general')[0]['score'];

        // Buat 3 laporan tambahan pada koordinat yang sama
        for ($i = 2; $i <= 4; $i++) {
            SecurityReport::create([
                'report_code' => "SR-261128-REP-{$i}",
                'user_id' => $this->masyarakat->id,
                'category' => 'Pencurian',
                'description' => "Pencurian laporan berulang ke-{$i}",
                'address' => 'Jl. Ahmad Yani',
                'latitude' => -7.3150,
                'longitude' => 112.7301,
                'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
                'inspection_status' => InspectionStatus::VERIFIED_TRUE->value,
            ]);
        }

        $scoreClustered = $this->routeService->calculateScores([$this->routeJalanAhmadYani], 'general')[0]['score'];

        // Sistem meredam laporan pada klaster titik identik sehingga skor tidak jatuh ke 0 secara linier
        $this->assertGreaterThan(0, $scoreClustered, 'Skor tidak boleh jatuh ke 0 karena peredaman klaster ganda');
        $this->assertLessThanOrEqual($scoreSingle, $scoreClustered, 'Laporan tambahan tetap diperhitungkan dengan peredaman');
    }
}
