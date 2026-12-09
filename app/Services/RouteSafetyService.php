<?php
namespace App\Services;

use App\Enums\InspectionStatus;
use App\Enums\ReportStatus;
use App\Models\DangerZone;
use App\Models\EnvironmentalCondition;
use App\Models\SafetyFacility;
use App\Models\SecurityReport;
use Illuminate\Support\Facades\Log;

class RouteSafetyService
{
    public function calculateScores(array $routes, string $mode = 'all'): array
    {
        $allFacilities = SafetyFacility::all();
        $dangerZones = DangerZone::active()->get();

        $reports = SecurityReport::where(function ($query) {
                $query->whereNull('status')->orWhere('status', '!=', 'rejected');
            })
            ->where(function ($query) {
                $query->whereNull('validation_status')->orWhere('validation_status', '!=', 'rejected');
            })
            ->get();

        $rejectedReports = SecurityReport::where(function ($query) {
                $query->where('status', 'rejected')->orWhere('validation_status', 'rejected');
            })
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get();

        $envConditions = EnvironmentalCondition::verified()->get();
        $results = [];

        foreach ($routes as $route) {
            $routeId = (string) ($route['id'] ?? 'unknown');
            $coordinates = $route['coordinates'] ?? [];
            $normalizedPoints = $this->normalizeCoordinates($coordinates);

            if (empty($normalizedPoints)) {
                $results[] = $this->buildEmptyScoreResult($routeId);
                continue;
            }

            // 1. FASILITAS KEAMANAN
            $countedFacilityIds = [];
            $cctvActiveCount = 0;
            $lightActiveCount = 0;
            $lightDamagedCount = 0;
            $postActiveCount = 0;

            foreach ($allFacilities as $facility) {
                if (in_array($facility->id, $countedFacilityIds, true)) {
                    continue;
                }

                $distKm = $this->findDistanceToRoute(
                    (float) $facility->latitude,
                    (float) $facility->longitude,
                    $normalizedPoints
                );

                if ($distKm <= 0.35) {
                    $countedFacilityIds[] = $facility->id;

                    $isOperational = (
                        $facility->status === 'active'
                        && $facility->condition !== 'rusak'
                        && $facility->condition !== 'tidak_aktif'
                    );

                    if ($facility->type === 'street_light') {
                        $isOperational ? $lightActiveCount++ : $lightDamagedCount++;
                    } elseif ($facility->type === 'cctv' && $isOperational) {
                        $cctvActiveCount++;
                    } elseif ($facility->type === 'security_post' && $isOperational) {
                        $postActiveCount++;
                    }
                }
            }

            // 2. KONDISI LINGKUNGAN
            $countedEnvIds = [];
            $activityScores = [];
            $envLightingScores = [];

            foreach ($envConditions as $env) {
                if (in_array($env->id, $countedEnvIds, true)) {
                    continue;
                }

                $distKm = $this->findDistanceToRoute(
                    (float) $env->latitude,
                    (float) $env->longitude,
                    $normalizedPoints
                );

                if ($distKm <= 0.40) {
                    $countedEnvIds[] = $env->id;

                    $activityScores[] = match ($env->activity_level) {
                        'ramai' => 95,
                        'sedang' => 70,
                        default => 30,
                    };

                    $envLightingScores[] = match ($env->lighting_condition) {
                        'terang' => 100,
                        'cukup' => 75,
                        'minim' => 40,
                        default => 15,
                    };
                }
            }

            // 3. TITIK RAWAN
            $countedDangerIds = [];
            $dangerCount = 0;
            $highDangerCount = 0;
            $womenDangerCount = 0;

            foreach ($dangerZones as $dz) {
                if (in_array($dz->id, $countedDangerIds, true)) {
                    continue;
                }

                $distKm = $this->findDistanceToRoute(
                    (float) $dz->latitude,
                    (float) $dz->longitude,
                    $normalizedPoints
                );

                if ($distKm <= 0.40) {
                    $countedDangerIds[] = $dz->id;
                    $dangerCount++;

                    $dzText = strtolower(
                        $dz->name . ' ' . $dz->category . ' ' . ($dz->description ?? '')
                    );

                    $isWomenRelated = str_contains($dzText, 'pelecehan')
                        || str_contains($dzText, 'catcalling')
                        || str_contains($dzText, 'intimidasi')
                        || str_contains($dzText, 'kekerasan')
                        || str_contains($dzText, 'perempuan');

                    if ($isWomenRelated || $dz->danger_level === 'tinggi') {
                        $womenDangerCount++;
                    }

                    if ($dz->danger_level === 'tinggi') {
                        $highDangerCount++;
                    }
                }
            }

            // 4. LAPORAN KEAMANAN
            $countedReportIds = [];
            $theftCount = 0;
            $robberyCount = 0;
            $generalOtherCrimeCount = 0;
            $generalVerifiedCount = 0;
            $generalPendingCount = 0;
            $generalHandledCount = 0;
            $generalRejectedCount = 0;
            $generalWeightedPenalty = 0.0;

            $catcallingCount = 0;
            $sexualHarassmentCount = 0;
            $intimidationViolenceCount = 0;
            $womenVerifiedCount = 0;
            $womenPendingCount = 0;
            $womenHandledCount = 0;
            $womenRejectedCount = 0;
            $womenWeightedPenalty = 0.0;

            $locationClusters = [];
            $corridorRadiusKm = (float) config('safetyscore.route_buffer_radius_km', 0.50);

            foreach ($rejectedReports as $rejectedReport) {
                $rejDistKm = $this->findDistanceToRoute(
                    (float) $rejectedReport->latitude,
                    (float) $rejectedReport->longitude,
                    $normalizedPoints
                );
                if ($rejDistKm <= $corridorRadiusKm) {
                    $generalRejectedCount++;
                    $rejText = strtolower(($rejectedReport->category ?? '') . ' ' . ($rejectedReport->description ?? ''));
                    if (
                        str_contains($rejText, 'pelecehan')
                        || str_contains($rejText, 'asusila')
                        || str_contains($rejText, 'cabul')
                        || str_contains($rejText, 'raba')
                        || str_contains($rejText, 'intimidasi')
                        || str_contains($rejText, 'kekerasan')
                        || str_contains($rejText, 'ancam')
                        || str_contains($rejText, 'aniaya')
                        || str_contains($rejText, 'catcalling')
                        || str_contains($rejText, 'suit')
                        || str_contains($rejText, 'siulan')
                    ) {
                        $womenRejectedCount++;
                    }
                }
            }

            foreach ($reports as $report) {
                if (in_array($report->id, $countedReportIds, true)) {
                    continue;
                }

                if ($report->latitude === null || $report->longitude === null) {
                    continue;
                }

                $distKm = $this->findDistanceToRoute(
                    (float) $report->latitude,
                    (float) $report->longitude,
                    $normalizedPoints
                );

                if ($distKm > $corridorRadiusKm) {
                    continue;
                }

                $countedReportIds[] = $report->id;

                $inspectionStatus = InspectionStatus::normalize($report->inspection_status);

                // Jika laporan sudah ditangani (handled), pastikan bobot risikonya turun ke status handled
                if ($report->status === ReportStatus::HANDLED->value || ! is_null($report->handled_at)) {
                    $inspectionStatus = InspectionStatus::HANDLED;
                } elseif (empty($report->inspection_status)) {
                    if ($report->status === ReportStatus::FORWARDED_TO_SECURITY->value || $report->validation_status === 'verified') {
                        $inspectionStatus = InspectionStatus::VERIFIED_TRUE;
                    } else {
                        $inspectionStatus = InspectionStatus::WAITING_VERIFICATION;
                    }
                }

                $statusRiskWeight = $inspectionStatus->riskWeight();

                if ($statusRiskWeight <= 0.0) {
                    continue;
                }

                // Status validasi admin vs menunggu validasi
                $isPendingValidation = (
                    $report->status === ReportStatus::PENDING_VALIDATION->value
                    || ($report->status === null && $report->validation_status === 'pending')
                    || $report->status === ReportStatus::NEEDS_REVISION->value
                );

                $isValidated = ! $isPendingValidation && (
                    $report->validation_status === 'verified'
                    || in_array($report->status, [
                        ReportStatus::FORWARDED_TO_SECURITY->value,
                        ReportStatus::HANDLED->value,
                    ], true)
                    || ! is_null($report->forwarded_at)
                    || $inspectionStatus === InspectionStatus::VERIFIED_TRUE
                );

                // Bobot jarak
                $immediateKm = (float) config('safetyscore.distance.immediate_km', 0.15);
                $mediumKm = (float) config('safetyscore.distance.medium_km', 0.25);
                $immediateWeight = (float) config('safetyscore.distance.immediate_weight', 1.0);
                $mediumWeight = (float) config('safetyscore.distance.medium_weight', 0.85);
                $outerWeight = (float) config('safetyscore.distance.outer_weight', 0.65);

                if ($distKm <= $immediateKm) {
                    $distanceWeight = $immediateWeight;
                } elseif ($distKm <= $mediumKm) {
                    $distanceWeight = $mediumWeight;
                } else {
                    $distanceWeight = $outerWeight;
                }

                // Bobot usia laporan
                $reportDate = $report->incident_at ?: $report->created_at;
                $daysAgo = $reportDate ? $reportDate->diffInDays(now()) : 0;
                $recencyWeight = $daysAgo <= 7 ? 1.0 : ($daysAgo <= 30 ? 0.8 : 0.5);

                // Bobot keparahan
                $sev = strtolower((string) ($report->severity ?? 'sedang'));
                $severityMultiplier = $sev === 'tinggi' ? 1.5 : ($sev === 'rendah' ? 0.6 : 1.0);

                $repText = strtolower(
                    ($report->category ?? '') . ' ' . ($report->description ?? '')
                );

                $isHarassment = str_contains($repText, 'pelecehan')
                    || str_contains($repText, 'asusila')
                    || str_contains($repText, 'cabul')
                    || str_contains($repText, 'raba');

                $isIntimidation = str_contains($repText, 'intimidasi')
                    || str_contains($repText, 'kekerasan')
                    || str_contains($repText, 'ancam')
                    || str_contains($repText, 'aniaya');

                $isCatcalling = str_contains($repText, 'catcalling')
                    || str_contains($repText, 'suit')
                    || str_contains($repText, 'siulan');

                $isRobbery = str_contains($repText, 'rampok')
                    || str_contains($repText, 'perampokan')
                    || str_contains($repText, 'begal')
                    || str_contains($repText, 'penodongan');

                $isTheft = str_contains($repText, 'curi')
                    || str_contains($repText, 'pencurian')
                    || str_contains($repText, 'maling')
                    || str_contains($repText, 'copet');

                $isRoadIssue = str_contains($repText, 'kondisi jalan')
                    || str_contains($repText, 'jalan rusak')
                    || str_contains($repText, 'lubang')
                    || str_contains($repText, 'kecelakaan')
                    || str_contains($repText, 'tabrakan')
                    || str_contains($repText, 'laka');

                $isFacilityIssue = str_contains($repText, 'fasilitas')
                    || str_contains($repText, 'lampu padam');

                $isSecurityDisturbance = str_contains($repText, 'gangguan keamanan')
                    || str_contains($repText, 'security issue');

                // Penalti umum
                if ($isRobbery) {
                    $genFactor = 26;
                    $robberyCount++;
                } elseif ($isIntimidation) {
                    $genFactor = 24;
                    $generalOtherCrimeCount++;
                } elseif ($isHarassment) {
                    $genFactor = 22;
                    $generalOtherCrimeCount++;
                } elseif ($isTheft) {
                    $genFactor = 18;
                    $theftCount++;
                } elseif ($isCatcalling) {
                    $genFactor = 16;
                    $generalOtherCrimeCount++;
                } elseif ($isRoadIssue) {
                    $genFactor = 12;
                    $generalOtherCrimeCount++;
                } elseif ($isFacilityIssue) {
                    $genFactor = 10;
                    $generalOtherCrimeCount++;
                } elseif ($isSecurityDisturbance) {
                    $genFactor = 14;
                    $generalOtherCrimeCount++;
                } else {
                    $genFactor = 14;
                    $generalOtherCrimeCount++;
                }

                // Penalti Women's Zone
                if ($isHarassment) {
                    $womenFactor = 28;
                    $sexualHarassmentCount++;
                } elseif ($isIntimidation) {
                    $womenFactor = 24;
                    $intimidationViolenceCount++;
                } elseif ($isCatcalling) {
                    $womenFactor = 18;
                    $catcallingCount++;
                } elseif ($isRobbery) {
                    $womenFactor = 24;
                } elseif ($isTheft) {
                    $womenFactor = 16;
                } elseif ($isRoadIssue) {
                    $womenFactor = 12;
                } elseif ($isFacilityIssue) {
                    $womenFactor = 10;
                } else {
                    $womenFactor = 14;
                }

                if ($isValidated) {
                    $generalVerifiedCount++;

                    if ($isHarassment || $isIntimidation || $isCatcalling) {
                        $womenVerifiedCount++;
                    }
                } else {
                    $generalPendingCount++;

                    if ($isHarassment || $isIntimidation || $isCatcalling) {
                        $womenPendingCount++;
                    }
                }

                if ($inspectionStatus === InspectionStatus::HANDLED) {
                    $generalHandledCount++;
                    if ($isHarassment || $isIntimidation || $isCatcalling) {
                        $womenHandledCount++;
                    }
                }

                // Reduksi laporan berulang pada koordinat yang sama
                $locKey = round((float) $report->latitude, 4)
                    . ','
                    . round((float) $report->longitude, 4);

                $clusterRepeatFactor = 1.0;

                if (isset($locationClusters[$locKey])) {
                    $locationClusters[$locKey]++;
                    $clusterRepeatFactor = 0.30;
                } else {
                    $locationClusters[$locKey] = 1;
                }

                $commonFactor = $severityMultiplier
                    * $recencyWeight
                    * $distanceWeight
                    * $statusRiskWeight
                    * $clusterRepeatFactor;

                $reportGenPenalty = $genFactor * $commonFactor;
                $generalWeightedPenalty += $reportGenPenalty;
                $womenWeightedPenalty += $womenFactor * $commonFactor;

                Log::info('[RouteSafetyDebug] Report matched route', [
                    'route_id' => $routeId,
                    'mode' => $mode,
                    'report_id' => $report->id,
                    'category' => $report->category,
                    'status' => $report->status,
                    'validation_status' => $report->validation_status,
                    'inspection_status' => $inspectionStatus->value,
                    'distance_km' => round($distKm, 4),
                    'status_risk_weight' => $statusRiskWeight,
                    'severity_multiplier' => $severityMultiplier,
                    'recency_weight' => $recencyWeight,
                    'distance_weight' => $distanceWeight,
                    'cluster_repeat_factor' => $clusterRepeatFactor,
                    'gen_factor' => $genFactor,
                    'final_report_penalty' => round($reportGenPenalty, 4),
                ]);
            }

            // 5. KOMPONEN PENERANGAN
            $lightingCondition = $lightActiveCount >= 3
                ? 'Terang (Optimal)'
                : ($lightActiveCount >= 1 ? 'Penerangan Cukup' : 'Penerangan Standar');

            $baseLightingScore = $lightActiveCount >= 3
                ? 100
                : ($lightActiveCount == 2 ? 85 : ($lightActiveCount == 1 ? 75 : 70));

            if (!empty($envLightingScores)) {
                $avgEnvLight = array_sum($envLightingScores) / count($envLightingScores);
                $componentLighting = (int) round(
                    ($baseLightingScore * 0.6) + ($avgEnvLight * 0.4)
                );
            } else {
                $componentLighting = $baseLightingScore;
            }

            if ($lightDamagedCount > 0) {
                $componentLighting = max(
                    10,
                    $componentLighting - ($lightDamagedCount * 12)
                );
            }

            // 6. KOMPONEN FASILITAS
            $facilityPoints = ($cctvActiveCount * 40) + ($postActiveCount * 45);
            $componentFacility = min(100, max(50, 50 + $facilityPoints));

            // 7. KOMPONEN AKTIVITAS
            $componentActivity = !empty($activityScores)
                ? (int) round(array_sum($activityScores) / count($activityScores))
                : 70;

            // 8. KOMPONEN KRIMINALITAS DAN RISIKO
            $componentGeneralCrime = max(
                0,
                min(100, (int) round(100 - $generalWeightedPenalty - ($dangerCount * 15)))
            );

            $componentWomenRisk = max(
                0,
                min(100, (int) round(100 - $womenWeightedPenalty - ($womenDangerCount * 18)))
            );

            // KECUKUPAN DATA
            $totalTelemetryPoints = count($countedFacilityIds)
                + count($countedDangerIds)
                + count($countedReportIds)
                + count($countedEnvIds);

            // Rute umum dianalisis berdasarkan titik koordinat dan parameter infrastruktur dasar koridor
            $isDataSufficientGeneral = count($normalizedPoints) >= 2;

            // Aturan kelayakan rute Women Zone: Membutuhkan minimal 1 titik telemetri/fasilitas terkonfirmasi
            $isDataSufficientWomen = $totalTelemetryPoints >= 1;

            // SKOR UMUM
            if (!$isDataSufficientGeneral) {
                $generalScore = null;
                $generalRiskLevel = 'Data keamanan belum mencukupi';
            } else {
                $rawGeneral = ($componentGeneralCrime * 0.50)
                    + ($componentLighting * 0.20)
                    + ($componentFacility * 0.15)
                    + ($componentActivity * 0.15);

                $generalScore = (int) round(max(10, min(100, $rawGeneral)));

                $generalRiskLevel = $generalScore >= 80
                    ? 'Rendah (Aman)'
                    : ($generalScore >= 60 ? 'Sedang' : 'Tinggi (Rawan)');
            }

            Log::info('[RouteSafetyDebug] Route score summary', [
                'route_id' => $routeId,
                'mode' => $mode,
                'matched_report_ids' => $countedReportIds,
                'general_weighted_penalty' => round($generalWeightedPenalty, 4),
                'crime_score' => $componentGeneralCrime,
                'final_score' => $generalScore,
            ]);

            // SKOR WOMEN'S ZONE
            if (!$isDataSufficientWomen) {
                $womensScore = null;
                $womensRiskLevel = 'Data keamanan belum mencukupi';
            } else {
                $rawWomen = ($componentWomenRisk * 0.50)
                    + ($componentLighting * 0.20)
                    + ($componentFacility * 0.15)
                    + ($componentActivity * 0.15);

                $womensScore = (int) round(max(10, min(100, $rawWomen)));

                $womensRiskLevel = $womensScore >= 80
                    ? 'Rendah (Paling Aman)'
                    : ($womensScore >= 60 ? 'Sedang' : 'Tinggi (Rawan)');
            }

            $totalCrimes = $theftCount + $robberyCount + $generalOtherCrimeCount;
            $totalWomenIncidents = $catcallingCount
                + $sexualHarassmentCount
                + $intimidationViolenceCount;

            $generalFactors = [
                [
                    'key' => 'general_crimes',
                    'label' => 'Kriminalitas Umum (Bobot 50%)',
                    'score' => $componentGeneralCrime,
                    'available' => true,
                    'note' => "{$totalCrimes} insiden ({$generalVerifiedCount} terverifikasi, {$generalPendingCount} menunggu validasi)",
                ],
                [
                    'key' => 'lighting',
                    'label' => 'Penerangan Jalan (Bobot 20%)',
                    'score' => $componentLighting,
                    'available' => true,
                    'note' => "{$lightActiveCount} lampu aktif, {$lightDamagedCount} rusak ({$lightingCondition})",
                ],
                [
                    'key' => 'security_facilities',
                    'label' => 'Fasilitas Keamanan (Bobot 15%)',
                    'score' => $componentFacility,
                    'available' => true,
                    'note' => "{$cctvActiveCount} CCTV & {$postActiveCount} pos keamanan aktif",
                ],
                [
                    'key' => 'environmental_activity',
                    'label' => 'Aktivitas Lingkungan (Bobot 15%)',
                    'score' => $componentActivity,
                    'available' => true,
                    'note' => !empty($activityScores)
                        ? 'Data observasi keramaian koridor tersedia'
                        : 'Aktivitas rata-rata lingkungan',
                ],
            ];

            $womenFactors = [
                [
                    'key' => 'women_risks',
                    'label' => 'Risiko Kejahatan Terhadap Perempuan (Bobot 50%)',
                    'score' => $componentWomenRisk,
                    'available' => true,
                    'note' => "{$totalWomenIncidents} insiden ({$womenVerifiedCount} terverifikasi, {$womenPendingCount} menunggu validasi)",
                ],
                [
                    'key' => 'lighting',
                    'label' => 'Penerangan Jalan (Bobot 20%)',
                    'score' => $componentLighting,
                    'available' => true,
                    'note' => "{$lightActiveCount} lampu aktif, {$lightDamagedCount} rusak ({$lightingCondition})",
                ],
                [
                    'key' => 'security_facilities',
                    'label' => 'Fasilitas Keamanan (Bobot 15%)',
                    'score' => $componentFacility,
                    'available' => true,
                    'note' => "{$cctvActiveCount} CCTV & {$postActiveCount} pos keamanan aktif",
                ],
                [
                    'key' => 'environmental_activity',
                    'label' => 'Aktivitas Lingkungan (Bobot 15%)',
                    'score' => $componentActivity,
                    'available' => true,
                    'note' => !empty($activityScores)
                        ? 'Data observasi keramaian koridor tersedia'
                        : 'Aktivitas rata-rata lingkungan',
                ],
            ];

            $results[] = [
                'id' => $routeId,
                'duration' => (float) ($route['duration'] ?? ($route['duration_s'] ?? 0)),
                'score' => $generalScore,
                'level' => $generalScore === null
                    ? 'data_belum_cukup'
                    : ($generalScore >= 80 ? 'aman' : ($generalScore >= 60 ? 'sedang' : 'rawan')),
                'factors' => ($mode === 'women') ? $womenFactors : $generalFactors,

                'general_comparison' => [
                    'safety_score' => $generalScore,
                    'risk_level' => $generalRiskLevel,
                    'is_data_sufficient' => $isDataSufficientGeneral,
                    'badge_label' => 'Alternatif Rute',
                    'route_color' => '#2563eb',
                    'route_color_name' => 'biru',
                    'is_recommended' => false,
                    'component_breakdown' => [
                        'crime_score_50' => $componentGeneralCrime,
                        'lighting_score_20' => $componentLighting,
                        'facility_score_15' => $componentFacility,
                        'activity_score_15' => $componentActivity,
                    ],
                    'reports' => [
                        'theft_count' => $theftCount,
                        'robbery_count' => $robberyCount,
                        'other_crimes_count' => $generalOtherCrimeCount,
                        'total_crimes_count' => $totalCrimes,
                        'verified_count' => $generalVerifiedCount,
                        'unverified_count' => $generalPendingCount,
                        'pending_count' => $generalPendingCount,
                        'pending_validation_count' => $generalPendingCount,
                        'handled_count' => $generalHandledCount,
                        'rejected_count' => $generalRejectedCount,
                    ],
                    'facilities' => [
                        'street_lights_count' => $lightActiveCount,
                        'street_lights_damaged' => $lightDamagedCount,
                        'lighting_condition' => $lightingCondition,
                        'cctv_count' => $cctvActiveCount,
                        'security_post_count' => $postActiveCount,
                    ],
                ],

                'women_comparison' => [
                    'womens_safety_score' => $womensScore,
                    'risk_level' => $womensRiskLevel,
                    'is_data_sufficient' => $isDataSufficientWomen,
                    'badge_label' => 'Alternatif Perempuan',
                    'route_color' => '#2563eb',
                    'route_color_name' => 'biru',
                    'is_pink_recommendation' => false,
                    'component_breakdown' => [
                        'women_risk_score_50' => $componentWomenRisk,
                        'lighting_score_20' => $componentLighting,
                        'facility_score_15' => $componentFacility,
                        'activity_score_15' => $componentActivity,
                    ],
                    'reports' => [
                        'catcalling_count' => $catcallingCount,
                        'sexual_harassment_count' => $sexualHarassmentCount,
                        'intimidation_violence_count' => $intimidationViolenceCount,
                        'total_women_incidents' => $totalWomenIncidents,
                        'verified_count' => $womenVerifiedCount,
                        'unverified_count' => $womenPendingCount,
                        'pending_count' => $womenPendingCount,
                        'pending_validation_count' => $womenPendingCount,
                        'handled_count' => $womenHandledCount,
                        'rejected_count' => $womenRejectedCount,
                    ],
                    'facilities' => [
                        'street_lights_count' => $lightActiveCount,
                        'lighting_condition' => $lightingCondition,
                        'cctv_count' => $cctvActiveCount,
                        'shelter_post_count' => $postActiveCount,
                    ],
                ],

                'womens_zone' => [
                    'score' => $womensScore,
                    'level' => $womensScore === null
                        ? 'data_belum_cukup'
                        : ($womensScore >= 80 ? 'aman' : ($womensScore >= 60 ? 'sedang' : 'rawan')),
                    'is_data_sufficient' => $isDataSufficientWomen,
                    'status_label' => $womensRiskLevel,
                    'badge_label' => 'Alternatif Perempuan',
                    'is_pink_recommendation' => false,
                    'route_color' => '#2563eb',
                    'route_color_name' => 'biru',
                    'risk_breakdown' => [
                        'harassment_incidents' => $totalWomenIncidents,
                        'general_incidents' => $totalCrimes,
                        'danger_zones' => $dangerCount,
                        'street_lights' => $lightActiveCount,
                        'cctv_active' => $cctvActiveCount,
                        'security_posts' => $postActiveCount,
                    ],
                ],
            ];
        }

        $this->rankGeneralRoutes($results);
        $this->rankWomenRoutes($results);

        return $results;
    }

    private function rankGeneralRoutes(array &$results): void
    {
        $validRanks = [];

        foreach ($results as $idx => $r) {
            if (
                $r['general_comparison']['is_data_sufficient']
                && $r['general_comparison']['safety_score'] !== null
            ) {
                $validRanks[] = [
                    'index' => $idx,
                    'score' => $r['general_comparison']['safety_score'],
                ];
            }
        }

        usort($validRanks, fn ($a, $b) => $b['score'] <=> $a['score']);

        foreach ($results as $idx => &$r) {
            if (
                !$r['general_comparison']['is_data_sufficient']
                || $r['general_comparison']['safety_score'] === null
            ) {
                $r['general_comparison']['badge_label'] = 'Data keamanan belum mencukupi';
                $r['general_comparison']['route_color'] = '#94a3b8';
                $r['general_comparison']['route_color_name'] = 'abu-abu';
                continue;
            }

            $pos = -1;

            foreach ($validRanks as $p => $vr) {
                if ($vr['index'] === $idx) {
                    $pos = $p;
                    break;
                }
            }

            if ($pos === 0) {
                $r['general_comparison']['is_recommended'] = true;
                $r['general_comparison']['badge_label'] = 'Rute Paling Aman';
                $r['general_comparison']['route_color'] = '#16a34a';
                $r['general_comparison']['route_color_name'] = 'hijau';
            } elseif ($pos === 1) {
                $r['general_comparison']['badge_label'] = 'Alternatif Cukup Aman';
                $r['general_comparison']['route_color'] = '#2563eb';
                $r['general_comparison']['route_color_name'] = 'biru';
            } else {
                $r['general_comparison']['badge_label'] = 'Alternatif Berisiko';
                $r['general_comparison']['route_color'] = '#d97706';
                $r['general_comparison']['route_color_name'] = 'oranye';
            }
        }

        unset($r);
    }

    private function rankWomenRoutes(array &$results): void
    {
        $validRanks = [];

        foreach ($results as $idx => $r) {
            if (
                $r['women_comparison']['is_data_sufficient']
                && $r['women_comparison']['womens_safety_score'] !== null
            ) {
                $validRanks[] = [
                    'index' => $idx,
                    'score' => $r['women_comparison']['womens_safety_score'],
                    'duration' => (float) ($r['duration'] ?? 0),
                ];
            }
        }

        usort($validRanks, function ($a, $b) {
            if ($b['score'] !== $a['score']) {
                return $b['score'] <=> $a['score'];
            }

            if ($a['duration'] > 0 && $b['duration'] > 0) {
                return $a['duration'] <=> $b['duration'];
            }

            return 0;
        });

        foreach ($results as $idx => &$r) {
            if (
                !$r['women_comparison']['is_data_sufficient']
                || $r['women_comparison']['womens_safety_score'] === null
            ) {
                $r['women_comparison']['is_pink_recommendation'] = false;
                $r['women_comparison']['route_color'] = '#94a3b8';
                $r['women_comparison']['route_color_name'] = 'abu-abu';
                $r['women_comparison']['badge_label'] = 'Data keamanan belum mencukupi';

                $r['womens_zone']['is_pink_recommendation'] = false;
                $r['womens_zone']['route_color'] = '#94a3b8';
                $r['womens_zone']['route_color_name'] = 'abu-abu';
                $r['womens_zone']['badge_label'] = 'Data keamanan belum mencukupi';

                continue;
            }

            $pos = -1;

            foreach ($validRanks as $p => $vr) {
                if ($vr['index'] === $idx) {
                    $pos = $p;
                    break;
                }
            }

            if ($pos === 0) {
                $r['women_comparison']['is_pink_recommendation'] = true;
                $r['women_comparison']['route_color'] = '#ec4899';
                $r['women_comparison']['route_color_name'] = 'pink';
                $r['women_comparison']['badge_label'] = 'Paling Aman untuk Perempuan';

                $r['womens_zone']['is_pink_recommendation'] = true;
                $r['womens_zone']['route_color'] = '#ec4899';
                $r['womens_zone']['route_color_name'] = 'pink';
                $r['womens_zone']['badge_label'] = 'Paling Aman untuk Perempuan';
            } elseif ($pos === 1) {
                $r['women_comparison']['is_pink_recommendation'] = false;
                $r['women_comparison']['route_color'] = '#2563eb';
                $r['women_comparison']['route_color_name'] = 'biru';
                $r['women_comparison']['badge_label'] = 'Alternatif Cukup Aman';

                $r['womens_zone']['is_pink_recommendation'] = false;
                $r['womens_zone']['route_color'] = '#2563eb';
                $r['womens_zone']['route_color_name'] = 'biru';
                $r['womens_zone']['badge_label'] = 'Alternatif Cukup Aman';
            } else {
                $r['women_comparison']['is_pink_recommendation'] = false;
                $r['women_comparison']['route_color'] = '#f97316';
                $r['women_comparison']['route_color_name'] = 'oranye';
                $r['women_comparison']['badge_label'] = 'Jalur Berisiko / Kurang Penerangan';

                $r['womens_zone']['is_pink_recommendation'] = false;
                $r['womens_zone']['route_color'] = '#f97316';
                $r['womens_zone']['route_color_name'] = 'oranye';
                $r['womens_zone']['badge_label'] = 'Jalur Berisiko / Kurang Penerangan';
            }
        }

        unset($r);
    }

    private function buildEmptyScoreResult(string $routeId): array
    {
        return [
            'id' => $routeId,
            'score' => null,
            'level' => 'data_belum_cukup',
            'factors' => [],
            'general_comparison' => [
                'safety_score' => null,
                'risk_level' => 'Data keamanan belum mencukupi',
                'is_data_sufficient' => false,
                'badge_label' => 'Data keamanan belum mencukupi',
                'route_color' => '#94a3b8',
                'route_color_name' => 'abu-abu',
                'is_recommended' => false,
                'reports' => [
                    'theft_count' => 0,
                    'robbery_count' => 0,
                    'other_crimes_count' => 0,
                    'total_crimes_count' => 0,
                    'verified_count' => 0,
                    'unverified_count' => 0,
                    'pending_count' => 0,
                    'pending_validation_count' => 0,
                ],
                'facilities' => [
                    'street_lights_count' => 0,
                    'street_lights_damaged' => 0,
                    'lighting_condition' => 'Tidak Ada Data',
                    'cctv_count' => 0,
                    'security_post_count' => 0,
                ],
            ],
            'women_comparison' => [
                'womens_safety_score' => null,
                'risk_level' => 'Data keamanan belum mencukupi',
                'is_data_sufficient' => false,
                'badge_label' => 'Data keamanan belum mencukupi',
                'route_color' => '#94a3b8',
                'route_color_name' => 'abu-abu',
                'is_pink_recommendation' => false,
                'reports' => [
                    'catcalling_count' => 0,
                    'sexual_harassment_count' => 0,
                    'intimidation_violence_count' => 0,
                    'total_women_incidents' => 0,
                    'verified_count' => 0,
                    'unverified_count' => 0,
                    'pending_count' => 0,
                    'pending_validation_count' => 0,
                ],
                'facilities' => [
                    'street_lights_count' => 0,
                    'lighting_condition' => 'Tidak Ada Data',
                    'cctv_count' => 0,
                    'shelter_post_count' => 0,
                ],
            ],
            'womens_zone' => [
                'score' => null,
                'level' => 'data_belum_cukup',
                'is_data_sufficient' => false,
                'status_label' => 'Data keamanan belum mencukupi',
                'badge_label' => 'Data keamanan belum mencukupi',
                'is_pink_recommendation' => false,
                'route_color' => '#94a3b8',
                'route_color_name' => 'abu-abu',
                'risk_breakdown' => [
                    'harassment_incidents' => 0,
                    'general_incidents' => 0,
                    'danger_zones' => 0,
                    'street_lights' => 0,
                    'cctv_active' => 0,
                    'security_posts' => 0,
                ],
            ],
        ];
    }

    private function normalizeCoordinates(array $coordinates): array
    {
        $points = [];

        foreach ($coordinates as $point) {
            if (!is_array($point) || count($point) < 2) {
                continue;
            }

            $a = (float) $point[0];
            $b = (float) $point[1];

            if (abs($a) > 90 || (abs($b) <= 90 && abs($a) <= 180 && $a > 50)) {
                $lat = $b;
                $lng = $a;
            } else {
                $lat = $a;
                $lng = $b;
            }

            $points[] = ['lat' => $lat, 'lng' => $lng];
        }

        return $points;
    }

    private function findDistanceToRoute(
        float $targetLat,
        float $targetLng,
        array $routePoints
    ): float {
        $count = count($routePoints);

        if ($count === 0) {
            return 9999.0;
        }

        if ($count === 1) {
            return $this->haversineKm(
                $targetLat,
                $targetLng,
                $routePoints[0]['lat'],
                $routePoints[0]['lng']
            );
        }

        $minKm = 9999.0;

        for ($i = 0; $i < $count - 1; $i++) {
            $p1 = $routePoints[$i];
            $p2 = $routePoints[$i + 1];

            $dist = $this->pointToSegmentDistanceKm(
                $targetLat,
                $targetLng,
                $p1['lat'],
                $p1['lng'],
                $p2['lat'],
                $p2['lng']
            );

            if ($dist < $minKm) {
                $minKm = $dist;
            }
        }

        return $minKm;
    }

    private function pointToSegmentDistanceKm(
        float $pLat,
        float $pLng,
        float $aLat,
        float $aLng,
        float $bLat,
        float $bLng
    ): float {
        $midLatRad = deg2rad(($aLat + $bLat) / 2.0);
        $cosLat = max(0.1, cos($midLatRad));
        $kmPerDeg = 111.32;

        $dx = ($bLng - $aLng) * $kmPerDeg * $cosLat;
        $dy = ($bLat - $aLat) * $kmPerDeg;
        $segLenSq = ($dx * $dx) + ($dy * $dy);

        if ($segLenSq < 0.000001) {
            return $this->haversineKm($pLat, $pLng, $aLat, $aLng);
        }

        $apx = ($pLng - $aLng) * $kmPerDeg * $cosLat;
        $apy = ($pLat - $aLat) * $kmPerDeg;

        $t = ($apx * $dx + $apy * $dy) / $segLenSq;
        $t = max(0.0, min(1.0, $t));

        $closestLat = $aLat + $t * ($bLat - $aLat);
        $closestLng = $aLng + $t * ($bLng - $aLng);

        return $this->haversineKm($pLat, $pLng, $closestLat, $closestLng);
    }

    private function haversineKm(
        float $lat1,
        float $lon1,
        float $lat2,
        float $lon2
    ): float {
        $earthRadius = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin($dLon / 2) * sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }
}
