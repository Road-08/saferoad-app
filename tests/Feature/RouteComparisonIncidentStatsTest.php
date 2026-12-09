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

class RouteComparisonIncidentStatsTest extends TestCase
{
    use RefreshDatabase;

    private RouteSafetyService $routeService;
    private User $user;
    private array $sampleRoute;

    protected function setUp(): void
    {
        parent::setUp();

        $this->routeService = app(RouteSafetyService::class);

        $this->user = User::factory()->create([
            'role' => 'masyarakat',
            'email' => 'warga@saferoad.test',
        ]);

        // Fasilitas dasar
        SafetyFacility::create([
            'name' => 'Lampu Jalan A. Yani',
            'type' => 'street_light',
            'latitude' => -7.3105,
            'longitude' => 112.7305,
            'status' => 'active',
            'condition' => 'aktif',
        ]);

        // Rute sepanjang Jl. Ahmad Yani (-7.3100 -> -7.3200)
        $this->sampleRoute = [
            'id' => 'Route_A',
            'duration' => 600,
            'coordinates' => [
                [-7.3100, 112.7300],
                [-7.3150, 112.7300],
                [-7.3200, 112.7300],
            ],
        ];
    }

    /**
     * Test: Seluruh laporan yang sudah divalidasi admin ditampilkan sebagai terverifikasi (bukan menunggu validasi).
     */
    public function test_all_admin_validated_reports_appear_as_verified(): void
    {
        // Buat 18 laporan yang relevan dengan rute dan sudah divalidasi admin
        for ($i = 1; $i <= 18; $i++) {
            SecurityReport::create([
                'report_code' => "SR-TEST-VAL-{$i}",
                'user_id' => $this->user->id,
                'category' => 'Pencurian',
                'description' => "Insiden pencurian ke-{$i}",
                'address' => 'Jl. Ahmad Yani',
                'latitude' => -7.3120 + ($i * 0.0003),
                'longitude' => 112.7300,
                'status' => $i % 2 === 0 ? ReportStatus::HANDLED->value : ReportStatus::FORWARDED_TO_SECURITY->value,
                'validation_status' => 'verified',
                'inspection_status' => $i % 2 === 0 ? InspectionStatus::HANDLED->value : InspectionStatus::WAITING_VERIFICATION->value,
                'forwarded_at' => now()->subDays(1),
                'severity' => 'sedang',
            ]);
        }

        $scores = $this->routeService->calculateScores([$this->sampleRoute], 'general');
        $routeData = $scores[0];

        $reportStats = $routeData['general_comparison']['reports'];

        // Total insiden harus 18
        $this->assertEquals(18, $reportStats['total_crimes_count']);
        // Terverifikasi harus 18 (bukan 0!)
        $this->assertEquals(18, $reportStats['verified_count']);
        // Menunggu validasi harus 0 (bukan 18!)
        $this->assertEquals(0, $reportStats['unverified_count']);

        // Pastikan total sama persis dengan terverifikasi + menunggu
        $this->assertEquals(
            $reportStats['total_crimes_count'],
            $reportStats['verified_count'] + $reportStats['unverified_count']
        );

        // Periksa note pada faktor kriminalitas umum
        $crimeFactor = collect($routeData['factors'])->firstWhere('key', 'general_crimes');
        $this->assertNotNull($crimeFactor);
        $this->assertStringContainsString('18 insiden (18 terverifikasi, 0 menunggu validasi)', $crimeFactor['note']);
    }

    /**
     * Test: Laporan yang masih pending_validation terhitung sebagai menunggu validasi.
     */
    public function test_pending_validation_reports_are_counted_as_pending(): void
    {
        // 12 laporan sudah divalidasi admin
        for ($i = 1; $i <= 12; $i++) {
            SecurityReport::create([
                'report_code' => "SR-VAL-{$i}",
                'user_id' => $this->user->id,
                'category' => 'Pencurian',
                'description' => "Laporan valid {$i}",
                'address' => 'Jl. Ahmad Yani',
                'latitude' => -7.3120 + ($i * 0.0003),
                'longitude' => 112.7300,
                'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
                'validation_status' => 'verified',
                'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
                'forwarded_at' => now()->subDays(1),
                'severity' => 'sedang',
            ]);
        }

        // 6 laporan baru masih menunggu validasi admin
        for ($j = 1; $j <= 6; $j++) {
            SecurityReport::create([
                'report_code' => "SR-PEND-{$j}",
                'user_id' => $this->user->id,
                'category' => 'Pencurian',
                'description' => "Laporan pending {$j}",
                'address' => 'Jl. Ahmad Yani',
                'latitude' => -7.3160 + ($j * 0.0003),
                'longitude' => 112.7300,
                'status' => ReportStatus::PENDING_VALIDATION->value,
                'validation_status' => 'pending',
                'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
                'severity' => 'sedang',
            ]);
        }

        $scores = $this->routeService->calculateScores([$this->sampleRoute], 'general');
        $routeData = $scores[0];

        $reportStats = $routeData['general_comparison']['reports'];

        $this->assertEquals(18, $reportStats['total_crimes_count']);
        $this->assertEquals(12, $reportStats['verified_count']);
        $this->assertEquals(6, $reportStats['unverified_count']);

        // Konsistensi total
        $this->assertEquals(
            $reportStats['total_crimes_count'],
            $reportStats['verified_count'] + $reportStats['unverified_count']
        );

        $crimeFactor = collect($routeData['factors'])->firstWhere('key', 'general_crimes');
        $this->assertStringContainsString('18 insiden (12 terverifikasi, 6 menunggu validasi)', $crimeFactor['note']);
    }

    /**
     * Test: Laporan di luar koridor rute TIDAK ikut dihitung dalam statistik rute.
     */
    public function test_reports_outside_corridor_are_excluded(): void
    {
        // Laporan di rute
        SecurityReport::create([
            'report_code' => 'SR-ON-ROUTE',
            'user_id' => $this->user->id,
            'category' => 'Pencurian',
            'description' => 'Di koridor rute',
            'address' => 'Jl. Ahmad Yani',
            'latitude' => -7.3150,
            'longitude' => 112.7300,
            'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
            'validation_status' => 'verified',
            'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
            'forwarded_at' => now(),
            'severity' => 'sedang',
        ]);

        // Laporan jauh di luar koridor (~5 km)
        SecurityReport::create([
            'report_code' => 'SR-FAR-AWAY',
            'user_id' => $this->user->id,
            'category' => 'Pencurian',
            'description' => 'Jauh di luar koridor',
            'address' => 'Jl. Jauh Sekali',
            'latitude' => -7.3500,
            'longitude' => 112.7800,
            'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
            'validation_status' => 'verified',
            'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
            'forwarded_at' => now(),
            'severity' => 'sedang',
        ]);

        $scores = $this->routeService->calculateScores([$this->sampleRoute], 'general');
        $routeData = $scores[0];

        $reportStats = $routeData['general_comparison']['reports'];

        // Hanya 1 laporan di koridor yang dihitung
        $this->assertEquals(1, $reportStats['total_crimes_count']);
        $this->assertEquals(1, $reportStats['verified_count']);
        $this->assertEquals(0, $reportStats['unverified_count']);
    }
}
