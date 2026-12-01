<?php

namespace Tests\Feature;

use App\Enums\InspectionStatus;
use App\Enums\ReportStatus;
use App\Models\SafetyFacility;
use App\Models\SecurityReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasyarakatGeneralScoreBugTest extends TestCase
{
    use RefreshDatabase;

    private User $maleMasyarakat;
    private User $officer;
    private array $routePayload;

    protected function setUp(): void
    {
        parent::setUp();

        $this->maleMasyarakat = User::factory()->create([
            'role' => 'masyarakat',
            'gender' => 'laki-laki',
            'email' => 'budi@saferoad.test',
        ]);

        $this->officer = User::factory()->create([
            'role' => 'keamanan',
            'email' => 'petugas@saferoad.test',
        ]);

        SafetyFacility::create([
            'name' => 'Lampu Jalan Koridor A',
            'type' => 'street_light',
            'latitude' => -7.3100,
            'longitude' => 112.7300,
            'status' => 'active',
            'condition' => 'aktif',
        ]);

        $this->routePayload = [
            [
                'id' => 'A',
                'duration' => 600,
                'coordinates' => [
                    [112.7300, -7.3100],
                    [112.7300, -7.3150],
                    [112.7300, -7.3200],
                ],
            ],
        ];
    }

    public function test_eight_step_general_score_progression_for_male_masyarakat(): void
    {
        // 1. Hitung skor sebelum ada laporan
        $res0 = $this->actingAs($this->maleMasyarakat)
            ->postJson('/api/routes/score', ['routes' => $this->routePayload]);
        $res0->assertOk();
        $res0->assertHeader('Cache-Control');
        $res0->assertJsonPath('mode', 'general');
        $score0 = $res0->json('data.0.score');
        $crime0 = $res0->json('data.0.general_comparison.component_breakdown.crime_score_50');

        // 2. Buat laporan pencurian pertama di sekitar rute melalui endpoint masyarakat (/laporan)
        $create1 = $this->actingAs($this->maleMasyarakat)->postJson('/laporan', [
            'category' => 'Pencurian',
            'description' => 'Pencurian motor di pinggir jalan utama.',
            'address' => 'Jl. Ahmad Yani No. 10',
            'latitude' => -7.3120,
            'longitude' => 112.7300,
        ]);
        $create1->assertStatus(201);
        $report1Id = $create1->json('data.id');

        // 3 & 4. Hitung ulang skor general dan pastikan skor berkurang
        $res1 = $this->actingAs($this->maleMasyarakat)
            ->postJson('/api/routes/score', ['routes' => $this->routePayload]);
        $res1->assertOk();
        $score1 = $res1->json('data.0.score');
        $crime1 = $res1->json('data.0.general_comparison.component_breakdown.crime_score_50');
        $count1 = $res1->json('data.0.general_comparison.reports.total_crimes_count');

        $this->assertEquals(1, $count1);
        $this->assertLessThan($crime0, $crime1);
        $this->assertLessThan($score0, $score1);

        // 5 & 6. Tambahkan laporan kedua di sekitar rute (titik berbeda dalam koridor)
        $create2 = $this->actingAs($this->maleMasyarakat)->postJson('/laporan', [
            'category' => 'Pencurian',
            'description' => 'Pencurian helm di area parkir.',
            'address' => 'Jl. Ahmad Yani No. 25',
            'latitude' => -7.3170,
            'longitude' => 112.7300,
        ]);
        $create2->assertStatus(201);

        $res2 = $this->actingAs($this->maleMasyarakat)
            ->postJson('/api/routes/score', ['routes' => $this->routePayload]);
        $res2->assertOk();
        $score2 = $res2->json('data.0.score');
        $crime2 = $res2->json('data.0.general_comparison.component_breakdown.crime_score_50');
        $count2 = $res2->json('data.0.general_comparison.reports.total_crimes_count');

        // Total laporan tepat 2 (laporan pertama tidak dihitung dua kali) dan skor turun lagi
        $this->assertEquals(2, $count2);
        $this->assertLessThan($crime1, $crime2);
        $this->assertLessThan($score1, $score2);

        // 7. Buat laporan di luar radius (> 0.50 km) dan pastikan skor rute tidak berubah
        $createOut = $this->actingAs($this->maleMasyarakat)->postJson('/laporan', [
            'category' => 'Pencurian',
            'description' => 'Perampokan jauh di luar koridor rute.',
            'address' => 'Luar Radius',
            'latitude' => -7.3600,
            'longitude' => 112.7800,
        ]);
        $createOut->assertStatus(201);

        $resOut = $this->actingAs($this->maleMasyarakat)
            ->postJson('/api/routes/score', ['routes' => $this->routePayload]);
        $resOut->assertOk();
        $this->assertEquals($score2, $resOut->json('data.0.score'));
        $this->assertEquals(2, $resOut->json('data.0.general_comparison.reports.total_crimes_count'));

        // 8. Uji laporan yang sudah ditangani petugas: faktor risiko turun ke 0.15 dan skor meningkat
        SecurityReport::where('id', $report1Id)->update([
            'status' => ReportStatus::HANDLED->value,
            'validation_status' => 'verified',
            'inspection_status' => InspectionStatus::HANDLED->value,
            'handled_at' => now(),
            'inspected_by' => $this->officer->id,
        ]);

        $resHandled = $this->actingAs($this->maleMasyarakat)
            ->postJson('/api/routes/score', ['routes' => $this->routePayload]);
        $resHandled->assertOk();
        $scoreHandled = $resHandled->json('data.0.score');
        $crimeHandled = $resHandled->json('data.0.general_comparison.component_breakdown.crime_score_50');

        $this->assertGreaterThan($crime2, $crimeHandled);
        $this->assertGreaterThan($score2, $scoreHandled);
    }

    public function test_all_eight_incident_categories_reduce_general_score(): void
    {
        $baseScore = $this->actingAs($this->maleMasyarakat)
            ->postJson('/api/routes/score', ['routes' => $this->routePayload])
            ->json('data.0.score');

        $categories = [
            ['Pencurian', 'Pencurian tas di halte'],
            ['Pencurian', 'Perampokan dan begal motor'],
            ['Pelecehan / Gangguan Keamanan', 'Pelecehan di jalan'],
            ['Pelecehan / Gangguan Keamanan', 'Catcalling terhadap pejalan kaki'],
            ['Pelecehan / Gangguan Keamanan', 'Intimidasi dan ancaman preman'],
            ['Kondisi Jalan', 'Kecelakaan lalu lintas di persimpangan'],
            ['Pelecehan / Gangguan Keamanan', 'Gangguan keamanan oleh orang mencurigakan'],
            ['Fasilitas Keamanan', 'Kerusakan fasilitas keamanan dan lampu padam'],
        ];

        foreach ($categories as [$cat, $desc]) {
            SecurityReport::query()->delete();
            SecurityReport::create([
                'report_code' => 'SR-CAT-' . uniqid(),
                'user_id' => $this->maleMasyarakat->id,
                'category' => $cat,
                'description' => $desc,
                'address' => 'Jl. Ahmad Yani',
                'latitude' => -7.3120,
                'longitude' => 112.7300,
                'status' => ReportStatus::PENDING_VALIDATION->value,
                'validation_status' => 'pending',
                'inspection_status' => InspectionStatus::WAITING_VERIFICATION->value,
                'severity' => 'sedang',
            ]);

            $newScore = $this->actingAs($this->maleMasyarakat)
                ->postJson('/api/routes/score', ['routes' => $this->routePayload])
                ->json('data.0.score');

            $this->assertLessThan($baseScore, $newScore, "Kategori {$cat} ({$desc}) harus menurunkan skor general.");
        }
    }
}
