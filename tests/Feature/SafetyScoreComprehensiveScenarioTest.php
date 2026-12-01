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

class SafetyScoreComprehensiveScenarioTest extends TestCase
{
    use RefreshDatabase;

    private RouteSafetyService $routeService;
    private User $userMasyarakat;
    private array $testRoute;

    protected function setUp(): void
    {
        parent::setUp();

        $this->routeService = app(RouteSafetyService::class);

        $this->userMasyarakat = User::factory()->create([
            'role' => 'masyarakat',
            'email' => 'pelapor@saferoad.test',
        ]);

        // Fasilitas dasar di sekitar rute: 1 lampu jalan & 1 CCTV
        SafetyFacility::create([
            'name' => 'Lampu Jalan Uji',
            'type' => 'street_light',
            'latitude' => -7.3105,
            'longitude' => 112.7305,
            'status' => 'active',
            'condition' => 'aktif',
        ]);

        SafetyFacility::create([
            'name' => 'CCTV Uji',
            'type' => 'cctv',
            'latitude' => -7.3150,
            'longitude' => 112.7300,
            'status' => 'active',
            'condition' => 'aktif',
        ]);

        // Rute uji coba yang sama untuk seluruh skenario (-7.3100 -> -7.3200)
        $this->testRoute = [
            'id' => 'Rute_Uji',
            'duration' => 600,
            'distance' => 1500,
            'coordinates' => [
                [-7.3100, 112.7300],
                [-7.3150, 112.7300],
                [-7.3200, 112.7300],
            ],
        ];
    }

    /**
     * Skenario 1: Rute tanpa laporan insiden.
     * Skor umum dan skor perempuan harus tinggi & optimal.
     */
    public function test_skenario_1_route_without_incident_reports(): void
    {
        $resGeneral = $this->routeService->calculateScores([$this->testRoute], 'general')[0];
        $resWomen = $this->routeService->calculateScores([$this->testRoute], 'women')[0];

        $scoreGeneral = $resGeneral['score'];
        $scoreWomen = $resWomen['score'];

        $this->assertGreaterThanOrEqual(80, $scoreGeneral, 'Skor umum tanpa laporan harus tinggi (>= 80)');
        $this->assertGreaterThanOrEqual(80, $scoreWomen, 'Skor perempuan tanpa laporan harus tinggi (>= 80)');

        // Tanpa ancaman spesifik gender, skor umum dan perempuan setara berdasarkan fasilitas
        $this->assertEquals($scoreGeneral, $scoreWomen, 'Tanpa laporan, skor laki-laki dan perempuan harus setara');
    }

    /**
     * Skenario 2: Rute dengan laporan pencurian.
     * Pencurian memengaruhi kedua skor. Penalti umum (18) sedikit lebih tinggi dari penalti perempuan (16),
     * sehingga skor perempuan tidak otomatis lebih rendah dari laki-laki.
     */
    public function test_skenario_2_route_with_theft_report(): void
    {
        $baseGeneral = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];
        $baseWomen = $this->routeService->calculateScores([$this->testRoute], 'women')[0]['score'];

        SecurityReport::create([
            'report_code' => 'SR-THEFT-01',
            'user_id' => $this->userMasyarakat->id,
            'category' => 'Pencurian',
            'description' => 'Pencurian helm di pinggir jalan',
            'address' => 'Jl. Uji Coba',
            'latitude' => -7.3150,
            'longitude' => 112.7300,
            'status' => ReportStatus::PENDING_VALIDATION->value,
            'validation_status' => 'pending',
            'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
            'severity' => 'sedang',
        ]);

        $afterGeneral = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];
        $afterWomen = $this->routeService->calculateScores([$this->testRoute], 'women')[0]['score'];

        $this->assertLessThan($baseGeneral, $afterGeneral, 'Skor umum harus turun setelah ada laporan pencurian');
        $this->assertLessThan($baseWomen, $afterWomen, 'Skor perempuan juga harus turun setelah ada laporan pencurian');

        // Skor perempuan TIDAK boleh lebih rendah dari skor laki-laki untuk kasus pencurian
        $this->assertGreaterThanOrEqual($afterGeneral, $afterWomen, 'Skor perempuan tidak boleh selalu lebih rendah dari laki-laki');
    }

    /**
     * Skenario 3: Rute dengan laporan pelecehan seksual.
     * Memberikan penalti lebih berat pada skor perempuan (28) daripada skor umum (22).
     */
    public function test_skenario_3_route_with_sexual_harassment_report(): void
    {
        $baseGeneral = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];
        $baseWomen = $this->routeService->calculateScores([$this->testRoute], 'women')[0]['score'];

        SecurityReport::create([
            'report_code' => 'SR-HARASS-01',
            'user_id' => $this->userMasyarakat->id,
            'category' => 'Pelecehan Seksual',
            'description' => 'Tindakan pelecehan seksual verbal dan fisik di gang',
            'address' => 'Jl. Uji Coba',
            'latitude' => -7.3150,
            'longitude' => 112.7300,
            'status' => ReportStatus::PENDING_VALIDATION->value,
            'validation_status' => 'pending',
            'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
            'severity' => 'sedang',
        ]);

        $afterGeneral = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];
        $afterWomen = $this->routeService->calculateScores([$this->testRoute], 'women')[0]['score'];

        $this->assertLessThan($baseGeneral, $afterGeneral, 'Skor umum harus turun');
        $this->assertLessThan($baseWomen, $afterWomen, 'Skor perempuan harus turun');

        // Penurunan pada skor perempuan harus lebih tajam dibanding penurunan skor umum
        $dropGeneral = $baseGeneral - $afterGeneral;
        $dropWomen = $baseWomen - $afterWomen;
        $this->assertGreaterThanOrEqual($dropGeneral, $dropWomen, 'Penurunan skor perempuan untuk pelecehan seksual harus lebih besar atau sama dengan skor umum');
    }

    /**
     * Skenario 4: Rute dengan laporan catcalling.
     * Memberikan penalti pada kedua skor, dengan penalti perempuan (18) lebih besar dari umum (16).
     */
    public function test_skenario_4_route_with_catcalling_report(): void
    {
        $baseGeneral = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];
        $baseWomen = $this->routeService->calculateScores([$this->testRoute], 'women')[0]['score'];

        SecurityReport::create([
            'report_code' => 'SR-CATCALL-01',
            'user_id' => $this->userMasyarakat->id,
            'category' => 'Catcalling',
            'description' => 'Sekelompok pemuda melakukan catcalling dan siulan',
            'address' => 'Jl. Uji Coba',
            'latitude' => -7.3150,
            'longitude' => 112.7300,
            'status' => ReportStatus::PENDING_VALIDATION->value,
            'validation_status' => 'pending',
            'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
            'severity' => 'sedang',
        ]);

        $afterGeneral = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];
        $afterWomen = $this->routeService->calculateScores([$this->testRoute], 'women')[0]['score'];

        $this->assertLessThan($baseGeneral, $afterGeneral, 'Skor umum turun akibat catcalling');
        $this->assertLessThan($baseWomen, $afterWomen, 'Skor perempuan turun akibat catcalling');

        $dropGeneral = $baseGeneral - $afterGeneral;
        $dropWomen = $baseWomen - $afterWomen;
        $this->assertGreaterThanOrEqual($dropGeneral, $dropWomen, 'Penurunan skor perempuan untuk catcalling harus lebih besar atau sama');
    }

    /**
     * Skenario 5: Rute dengan laporan kecelakaan.
     * Kedua skor dipengaruhi oleh kecelakaan secara seimbang (faktor penalti 12).
     */
    public function test_skenario_5_route_with_accident_report(): void
    {
        $baseGeneral = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];
        $baseWomen = $this->routeService->calculateScores([$this->testRoute], 'women')[0]['score'];

        SecurityReport::create([
            'report_code' => 'SR-ACCIDENT-01',
            'user_id' => $this->userMasyarakat->id,
            'category' => 'Kecelakaan Lalu Lintas',
            'description' => 'Terjadi tabrakan motor akibat jalan licin',
            'address' => 'Jl. Uji Coba',
            'latitude' => -7.3150,
            'longitude' => 112.7300,
            'status' => ReportStatus::PENDING_VALIDATION->value,
            'validation_status' => 'pending',
            'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
            'severity' => 'sedang',
        ]);

        $afterGeneral = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];
        $afterWomen = $this->routeService->calculateScores([$this->testRoute], 'women')[0]['score'];

        $this->assertLessThan($baseGeneral, $afterGeneral, 'Skor umum harus berkurang akibat kecelakaan');
        $this->assertLessThan($baseWomen, $afterWomen, 'Skor perempuan harus berkurang akibat kecelakaan');

        // Pengurangan seimbang
        $dropGeneral = $baseGeneral - $afterGeneral;
        $dropWomen = $baseWomen - $afterWomen;
        $this->assertEquals($dropGeneral, $dropWomen, 'Pengurangan skor kecelakaan pada laki-laki dan perempuan harus seimbang');
    }

    /**
     * Skenario 6: Laporan sudah divalidasi admin.
     * - Terbaca sebagai "terverifikasi", bukan "menunggu validasi".
     * - Validasi admin saja tidak otomatis menaikkan skor, karena risiko kejadian aktif dan terkonfirmasi.
     */
    public function test_skenario_6_admin_validated_report(): void
    {
        // 1. Buat laporan yang divalidasi admin (forwarded_to_security)
        $report = SecurityReport::create([
            'report_code' => 'SR-ADMIN-VAL-01',
            'user_id' => $this->userMasyarakat->id,
            'category' => 'Pencurian',
            'description' => 'Pencurian terkonfirmasi admin',
            'address' => 'Jl. Uji Coba',
            'latitude' => -7.3150,
            'longitude' => 112.7300,
            'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
            'validation_status' => 'verified',
            'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
            'forwarded_at' => now(),
            'severity' => 'sedang',
        ]);

        $resGeneral = $this->routeService->calculateScores([$this->testRoute], 'general')[0];
        $resWomen = $this->routeService->calculateScores([$this->testRoute], 'women')[0];

        // Cek statistik pada general_comparison
        $reportsGen = $resGeneral['general_comparison']['reports'];
        $this->assertEquals(1, $reportsGen['total_crimes_count']);
        $this->assertEquals(1, $reportsGen['verified_count'], 'Harus terhitung 1 terverifikasi');
        $this->assertEquals(0, $reportsGen['unverified_count'], 'Menunggu validasi harus 0');

        // Total harus sama dengan verified + pending
        $this->assertEquals($reportsGen['total_crimes_count'], $reportsGen['verified_count'] + $reportsGen['unverified_count']);

        // Cek teks pada faktor note
        $crimeFactor = collect($resGeneral['factors'])->firstWhere('key', 'general_crimes');
        $this->assertStringContainsString('1 insiden (1 terverifikasi, 0 menunggu validasi)', $crimeFactor['note']);

        // Cek bahwa validasi admin bekerja pada mode women juga
        $this->assertTrue($report->isValidatedByAdmin());
        $this->assertFalse($report->isPendingValidation());
    }

    /**
     * Skenario 7: Laporan sudah ditangani petugas keamanan.
     * - Status penanganan adalah handled (bobot risiko turun drastis ke 0.15).
     * - Skor keamanan rute MENINGKAT KEMBALI mendekati skor awal setelah penanganan tuntas.
     */
    public function test_skenario_7_security_officer_handled_report(): void
    {
        $baseScore = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];

        // Laporan aktif belum ditangani (misal verified_true bobot 1.0)
        $report = SecurityReport::create([
            'report_code' => 'SR-HANDLED-01',
            'user_id' => $this->userMasyarakat->id,
            'category' => 'Pencurian',
            'description' => 'Pencurian motor',
            'address' => 'Jl. Uji Coba',
            'latitude' => -7.3150,
            'longitude' => 112.7300,
            'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
            'validation_status' => 'verified',
            'inspection_status' => InspectionStatus::VERIFIED_TRUE->value,
            'forwarded_at' => now(),
            'severity' => 'tinggi',
        ]);

        $scoreBeforeHandling = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];
        $this->assertLessThan($baseScore, $scoreBeforeHandling, 'Skor turun saat ada insiden aktif terverifikasi');

        // Petugas menyelesaikan penanganan (handled)
        $report->update([
            'status' => ReportStatus::HANDLED->value,
            'inspection_status' => InspectionStatus::HANDLED->value,
            'handled_at' => now(),
        ]);

        $scoreAfterHandling = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];

        // Skor harus MENINGKAT KEMBALI setelah penanganan selesai
        $this->assertGreaterThan($scoreBeforeHandling, $scoreAfterHandling, 'Skor rute harus meningkat kembali setelah penanganan petugas selesai');

        // Status validasi tetap terverifikasi
        $res = $this->routeService->calculateScores([$this->testRoute], 'general')[0];
        $this->assertEquals(1, $res['general_comparison']['reports']['verified_count']);
        $this->assertEquals(0, $res['general_comparison']['reports']['unverified_count']);
    }

    /**
     * Uji anti double-counting: Satu laporan tidak boleh dihitung dua kali.
     */
    public function test_report_is_not_double_counted(): void
    {
        SecurityReport::create([
            'report_code' => 'SR-ONCE-01',
            'user_id' => $this->userMasyarakat->id,
            'category' => 'Pencurian',
            'description' => 'Pencurian tunggal',
            'address' => 'Jl. Uji Coba',
            'latitude' => -7.3150,
            'longitude' => 112.7300,
            'status' => ReportStatus::FORWARDED_TO_SECURITY->value,
            'validation_status' => 'verified',
            'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
            'forwarded_at' => now(),
            'severity' => 'sedang',
        ]);

        $res = $this->routeService->calculateScores([$this->testRoute], 'general')[0];
        $this->assertEquals(1, $res['general_comparison']['reports']['total_crimes_count'], 'Laporan hanya boleh dihitung tepat 1 kali');
    }

    /**
     * Uji radius: Laporan di luar radius rute tidak boleh memengaruhi skor.
     */
    public function test_report_outside_radius_does_not_affect_score(): void
    {
        $baseScore = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];

        // Laporan jauh di luar koridor (~5 km)
        SecurityReport::create([
            'report_code' => 'SR-FAR-01',
            'user_id' => $this->userMasyarakat->id,
            'category' => 'Pencurian',
            'description' => 'Pencurian jauh di luar rute',
            'address' => 'Jl. Sangat Jauh',
            'latitude' => -7.3600,
            'longitude' => 112.7800,
            'status' => ReportStatus::PENDING_VALIDATION->value,
            'validation_status' => 'pending',
            'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
            'severity' => 'tinggi',
        ]);

        $afterScore = $this->routeService->calculateScores([$this->testRoute], 'general')[0]['score'];
        $this->assertEquals($baseScore, $afterScore, 'Laporan di luar radius koridor tidak boleh memengaruhi skor rute');

        $res = $this->routeService->calculateScores([$this->testRoute], 'general')[0];
        $this->assertEquals(0, $res['general_comparison']['reports']['total_crimes_count'], 'Laporan di luar koridor tidak boleh masuk ke total insiden');
    }
}
