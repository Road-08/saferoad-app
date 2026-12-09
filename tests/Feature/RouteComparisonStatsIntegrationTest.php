<?php

namespace Tests\Feature;

use App\Enums\InspectionStatus;
use App\Enums\ReportStatus;
use App\Models\SafetyFacility;
use App\Models\SecurityReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RouteComparisonStatsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $maleUser;
    private User $femaleUser;
    private User $adminUser;
    private array $routesPayload;

    protected function setUp(): void
    {
        parent::setUp();

        $this->maleUser = User::factory()->create([
            'role' => 'masyarakat',
            'gender' => 'laki-laki',
            'email' => 'laki@saferoad.test',
        ]);

        $this->femaleUser = User::factory()->create([
            'role' => 'masyarakat',
            'gender' => 'perempuan',
            'identity_status' => 'verified',
            'email' => 'perempuan@saferoad.test',
        ]);

        $this->adminUser = User::factory()->create([
            'role' => 'admin',
            'email' => 'admin@saferoad.test',
        ]);

        // Fasilitas dasar agar Women Zone juga memenuhi syarat telemetri (>= 1 titik)
        SafetyFacility::create([
            'name' => 'Lampu Jalan Rute A',
            'type' => 'street_light',
            'latitude' => -7.3055,
            'longitude' => 112.7324,
            'status' => 'active',
            'condition' => 'aktif',
        ]);

        SafetyFacility::create([
            'name' => 'Lampu Jalan Rute B',
            'type' => 'street_light',
            'latitude' => -7.3300,
            'longitude' => 112.7600,
            'status' => 'active',
            'condition' => 'aktif',
        ]);

        // Rute A di sekitar -7.3055, 112.7324; Rute B jauh di -7.3300, 112.7600 (> 3 km dari Rute A)
        $this->routesPayload = [
            [
                'id' => 'A',
                'duration' => 600,
                'coordinates' => [
                    [112.7320, -7.3050],
                    [112.7330, -7.3060],
                ],
            ],
            [
                'id' => 'B',
                'duration' => 700,
                'coordinates' => [
                    [112.7590, -7.3295],
                    [112.7610, -7.3305],
                ],
            ],
        ];
    }

    public function test_community_robbery_report_and_admin_validation_update_route_comparison_stats_for_male_and_female(): void
    {
        // 1. Cek statistik awal sebelum laporan baru (baik mode laki-laki maupun perempuan)
        $initialGeneral = $this->actingAs($this->maleUser)
            ->postJson('/api/routes/score', ['routes' => $this->routesPayload]);
        $initialGeneral->assertOk();
        $initialGeneral->assertJsonPath('mode', 'general');
        $initialGeneralA = collect($initialGeneral->json('data'))->firstWhere('id', 'A');
        $initialGeneralB = collect($initialGeneral->json('data'))->firstWhere('id', 'B');

        $this->assertEquals(0, $initialGeneralA['general_comparison']['reports']['robbery_count']);
        $this->assertEquals(0, $initialGeneralA['general_comparison']['reports']['verified_count']);
        $this->assertEquals(0, $initialGeneralA['general_comparison']['reports']['pending_count']);

        $initialWomen = $this->actingAs($this->femaleUser)
            ->postJson('/api/routes/score', ['routes' => $this->routesPayload]);
        $initialWomen->assertOk();
        $initialWomen->assertJsonPath('mode', 'women');
        $initialWomenA = collect($initialWomen->json('data'))->firstWhere('id', 'A');
        $this->assertEquals(0, $initialWomenA['women_comparison']['reports']['verified_count']);
        $this->assertEquals(0, $initialWomenA['women_comparison']['reports']['pending_count']);

        // 2. Tambahkan 1 laporan perampokan/begal melalui fitur laporan masyarakat di koridor Rute A
        $createRes = $this->actingAs($this->maleUser)->postJson('/api/reports', [
            'category' => 'Pencurian',
            'description' => 'Terjadi perampokan dan begal motor di dekat pos keamanan.',
            'address' => 'Jl. Ahmad Yani, Rute A',
            'latitude' => -7.3055,
            'longitude' => 112.7324,
        ]);
        $createRes->assertStatus(201);

        $report = SecurityReport::latest('id')->first();
        $this->assertNotNull($report);
        $this->assertEquals(ReportStatus::PENDING_VALIDATION->value, $report->status);
        $this->assertEquals('pending', $report->validation_status);

        // 3. Cek statistik setelah laporan dibuat (sebelum divalidasi admin)
        $afterCreateGeneral = $this->actingAs($this->maleUser)
            ->postJson('/api/routes/score', ['routes' => $this->routesPayload]);
        $afterCreateGeneral->assertOk();
        $afterCreateA = collect($afterCreateGeneral->json('data'))->firstWhere('id', 'A');
        $afterCreateB = collect($afterCreateGeneral->json('data'))->firstWhere('id', 'B');

        // Rute A bertambah 1 laporan perampokan & 1 menunggu validasi, skor umum turun
        $this->assertEquals(1, $afterCreateA['general_comparison']['reports']['robbery_count']);
        $this->assertEquals(0, $afterCreateA['general_comparison']['reports']['verified_count']);
        $this->assertEquals(1, $afterCreateA['general_comparison']['reports']['pending_count']);
        $this->assertLessThan(
            $initialGeneralA['general_comparison']['safety_score'],
            $afterCreateA['general_comparison']['safety_score']
        );

        // Rute B di luar radius tidak terpengaruh sama sekali
        $this->assertEquals(0, $afterCreateB['general_comparison']['reports']['robbery_count']);
        $this->assertEquals(0, $afterCreateB['general_comparison']['reports']['pending_count']);
        $this->assertEquals(
            $initialGeneralB['general_comparison']['safety_score'],
            $afterCreateB['general_comparison']['safety_score']
        );

        // Mode perempuan juga turun skornya akibat perampokan di Rute A
        $afterCreateWomen = $this->actingAs($this->femaleUser)
            ->postJson('/api/routes/score', ['routes' => $this->routesPayload]);
        $afterCreateWomen->assertOk();
        $afterCreateWomenA = collect($afterCreateWomen->json('data'))->firstWhere('id', 'A');
        $this->assertLessThan(
            $initialWomenA['women_comparison']['womens_safety_score'],
            $afterCreateWomenA['women_comparison']['womens_safety_score']
        );

        // 4. Validasi laporan melalui akun admin
        $approveRes = $this->actingAs($this->adminUser)
            ->postJson("/admin/data/reports/{$report->id}/approve", [
                'note' => 'Laporan valid, diteruskan ke keamanan.',
            ]);
        $approveRes->assertOk();

        $report->refresh();
        $this->assertEquals(ReportStatus::FORWARDED_TO_SECURITY->value, $report->status);
        $this->assertEquals('verified', $report->validation_status);
        $this->assertEquals(InspectionStatus::WAITING_VERIFICATION->value, $report->inspection_status);

        // 5. Cek statistik setelah validasi admin: terverifikasi bertambah (+1), menunggu berkurang (-1 -> 0)
        $afterApproveGeneral = $this->actingAs($this->maleUser)
            ->postJson('/api/routes/score', ['routes' => $this->routesPayload]);
        $afterApproveGeneral->assertOk();
        $afterApproveA = collect($afterApproveGeneral->json('data'))->firstWhere('id', 'A');

        $this->assertEquals(1, $afterApproveA['general_comparison']['reports']['robbery_count']);
        $this->assertEquals(1, $afterApproveA['general_comparison']['reports']['verified_count']);
        $this->assertEquals(0, $afterApproveA['general_comparison']['reports']['pending_count']);

        // Pastikan laporan tidak dihitung dua kali
        $this->assertEquals(1, $afterApproveA['general_comparison']['reports']['total_crimes_count']);
    }
}
