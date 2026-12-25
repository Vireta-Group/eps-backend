<?php

namespace App\Services\Health\Concerns;

use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Support\Str;

trait HealthProfileHelpers
{
    use HealthHelpers;

    protected function calculateBmi(?float $heightCm, ?float $weightKg): ?array
    {
        if (! $heightCm || ! $weightKg || $heightCm <= 0) {
            return null;
        }
        $heightM = $heightCm / 100;
        $bmi = round($weightKg / ($heightM * $heightM), 1);
        if ($bmi < 18.5) {
            $status = 'underweight';
        } elseif ($bmi < 25) {
            $status = 'normal';
        } elseif ($bmi < 30) {
            $status = 'overweight';
        } else {
            $status = 'obese';
        }

        return ['bmi' => $bmi, 'bmi_status' => $status];
    }

    protected function healthBmiPayload(?float $heightCm, ?float $weightKg, ?float $givenBmi = null): array
    {
        $calc = $this->calculateBmi($heightCm, $weightKg);
        if ($calc === null && $givenBmi !== null) {
            $bmi = round($givenBmi, 1);
            if ($bmi < 18.5) {
                $status = 'underweight';
            } elseif ($bmi < 25) {
                $status = 'normal';
            } elseif ($bmi < 30) {
                $status = 'overweight';
            } else {
                $status = 'obese';
            }
            $calc = ['bmi' => $bmi, 'bmi_status' => $status];
        }

        return $calc ?? ['bmi' => null, 'bmi_status' => null];
    }

    protected function resolveHealthStudent(string $tenantId, ?string $identifier): Student
    {
        $student = $this->resolveStudent($tenantId, $identifier);
        $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);

        return $student;
    }

    protected function healthStudentSummary(Student $student): array
    {
        $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        $academic = $student->currentAcademic;
        $guardian = $this->primaryGuardian($student);
        $age = null;
        $ageMonths = null;
        if ($student->date_of_birth) {
            $age = (int) $student->date_of_birth->diffInYears(now());
            $ageMonths = max(0, (int) $student->date_of_birth->diffInMonths(now()));
        }

        return [
            'id' => $student->id,
            'student_id' => $student->student_id,
            'name_en' => $student->name_en,
            'name_bn' => $student->name_bn,
            'name' => $student->name_en ?: ($student->name_bn ?: $student->student_id),
            'photo_url' => $student->photo_url,
            'gender' => $student->gender,
            'date_of_birth' => $student->date_of_birth?->format('Y-m-d'),
            'age_years' => $age,
            'age_months' => $ageMonths,
            'blood_group' => $student->blood_group,
            'mobile' => $student->mobile,
            'email' => $student->email,
            'academic_year_id' => $academic?->academic_year_id,
            'school_class_id' => $academic?->school_class_id,
            'school_section_id' => $academic?->school_section_id,
            'class_name' => $academic?->schoolClass?->class_name,
            'section_name' => $academic?->schoolSection?->section_name,
            'roll_number' => $academic?->roll_number,
            'guardian_name' => $guardian?->name_en ?: $guardian?->name_bn,
            'guardian_mobile' => $guardian?->mobile,
            'guardian_relation' => $guardian?->guardian_type,
            'is_active' => (bool) $student->is_active,
        ];
    }

    protected function applyHealthStudentFilters($query, array $filters): void
    {
        if (! empty($filters['class_id'])) {
            $classId = $filters['class_id'];
            $query->whereHas('currentAcademic', fn ($academic) => $academic->where('school_class_id', $classId));
        }
        if (! empty($filters['section_id'])) {
            $sectionId = $filters['section_id'];
            $query->whereHas('currentAcademic', fn ($academic) => $academic->where('school_section_id', $sectionId));
        }
        if (! empty($filters['gender'])) {
            $query->where('gender', $filters['gender']);
        }
        if (! empty($filters['student_id'])) {
            $studentId = $filters['student_id'];
            $query->where(function ($where) use ($studentId) {
                if (Str::isUuid($studentId)) {
                    $where->orWhere('id', $studentId);
                }
                $where->orWhere('student_id', $studentId);
            });
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('name_en', 'ilike', $like)
                    ->orWhere('name_bn', 'ilike', $like)
                    ->orWhere('student_id', 'ilike', $like);
            });
        }
    }

    protected function healthStudentNotificationVariables(Student $student, array $extra = []): array
    {
        $summary = $this->healthStudentSummary($student);

        return array_merge([
            'student_name' => $summary['name'],
            'student_code' => $summary['student_id'],
            'class' => $summary['class_name'] ?? '',
            'section' => $summary['section_name'] ?? '',
            'roll' => (string) ($summary['roll_number'] ?? ''),
            'guardian_name' => $summary['guardian_name'] ?? '',
            'school_name' => $this->healthSchoolName($student->tenant_id),
            'date' => now()->format('d M Y'),
            'time' => now()->format('h:i A'),
        ], $extra);
    }

    protected function healthAgeMonths(?Carbon $dob, ?Carbon $at = null): ?int
    {
        if (! $dob) {
            return null;
        }
        $date = $at ?: now();

        return max(0, (int) $dob->diffInMonths($date));
    }

    protected function whoGrowthReference(?Carbon $dob, ?string $gender, ?Carbon $at = null): ?array
    {
        $ageMonths = $this->healthAgeMonths($dob, $at);
        if ($ageMonths === null) {
            return null;
        }
        $sex = strtolower((string) $gender) === 'female' ? 'female' : 'male';
        $years = min(18, max(5, $ageMonths / 12));
        $points = $this->whoHeightWeightPoints();
        $lower = (int) floor($years);
        $upper = min(18, $lower + 1);
        $lower = min(18, $lower);
        if ($upper === $lower) {
            $ratio = 0.0;
        } else {
            $ratio = $years - $lower;
        }
        $lowerRow = $points[$sex][$lower] ?? $points[$sex][18];
        $upperRow = $points[$sex][$upper] ?? $lowerRow;
        $height = round($lowerRow[0] + (($upperRow[0] - $lowerRow[0]) * $ratio), 1);
        $weight = round($lowerRow[1] + (($upperRow[1] - $lowerRow[1]) * $ratio), 1);
        $heightSd = round(max(4.5, $height * 0.045), 1);
        $weightSd = round(max(3.0, $weight * 0.14), 1);
        $bmiMedian = round($weight / pow($height / 100, 2), 1);
        $bmiSd = 1.8;

        return [
            'standard' => 'WHO Growth Standard (5-18 years, approximate)',
            'gender' => $sex,
            'age_months' => $ageMonths,
            'age_years' => round($ageMonths / 12, 1),
            'height_median' => $height,
            'height_sd' => $heightSd,
            'height_p5' => round($height - (1.645 * $heightSd), 1),
            'height_p50' => $height,
            'height_p95' => round($height + (1.645 * $heightSd), 1),
            'weight_median' => $weight,
            'weight_sd' => $weightSd,
            'weight_p5' => round($weight - (1.645 * $weightSd), 1),
            'weight_p50' => $weight,
            'weight_p95' => round($weight + (1.645 * $weightSd), 1),
            'bmi_median' => $bmiMedian,
            'bmi_sd' => $bmiSd,
            'bmi_p5' => round($bmiMedian - (1.645 * $bmiSd), 1),
            'bmi_p50' => $bmiMedian,
            'bmi_p95' => round($bmiMedian + (1.645 * $bmiSd), 1),
        ];
    }

    protected function whoHeightWeightPoints(): array
    {
        // [age_years => [median_height_cm, median_weight_kg]]
        return [
            'male' => [
                5 => [110.0, 18.3], 6 => [116.0, 20.5], 7 => [121.7, 22.9], 8 => [127.3, 25.4],
                9 => [132.6, 28.1], 10 => [137.8, 31.2], 11 => [143.1, 34.5], 12 => [149.1, 38.0],
                13 => [156.0, 42.0], 14 => [163.2, 46.5], 15 => [169.0, 51.0], 16 => [172.9, 55.5],
                17 => [175.2, 59.0], 18 => [176.5, 62.0],
            ],
            'female' => [
                5 => [109.4, 17.9], 6 => [115.1, 20.2], 7 => [120.8, 22.4], 8 => [126.6, 25.0],
                9 => [132.5, 28.2], 10 => [138.6, 31.9], 11 => [145.0, 36.0], 12 => [151.2, 40.0],
                13 => [156.4, 44.0], 14 => [159.8, 47.5], 15 => [161.7, 50.5], 16 => [162.8, 52.5],
                17 => [163.5, 54.0], 18 => [164.0, 55.0],
            ],
        ];
    }

    protected function healthPercentile(?float $value, ?float $median, ?float $sd): ?float
    {
        if ($value === null || $median === null || $sd === null || $sd <= 0) {
            return null;
        }
        $z = ($value - $median) / $sd;

        return round(max(0.1, min(99.9, $this->normalCdf($z) * 100)), 2);
    }

    protected function normalCdf(float $z): float
    {
        $t = 1 / (1 + (0.2316419 * abs($z)));
        $d = 0.3989423 * exp(-$z * $z / 2);
        $probability = $d * $t * (0.3193815 + ($t * (-0.3565638 + ($t * (1.781478 + ($t * (-1.821256 + ($t * 1.330274))))))));
        if ($z > 0) {
            return 1 - $probability;
        }

        return $probability;
    }

    protected function healthGrowthAssessment(Student $student, ?float $heightCm, ?float $weightKg, ?float $bmi, ?string $bmiStatus = null, ?Carbon $at = null): array
    {
        $reference = $this->whoGrowthReference($student->date_of_birth, $student->gender, $at);
        if (! $reference) {
            return [
                'who_reference' => null,
                'bmi_status' => $bmiStatus,
                'percentile_height' => null,
                'percentile_weight' => null,
                'percentile_bmi' => null,
                'flags' => [],
            ];
        }
        $heightPercentile = $this->healthPercentile($heightCm, $reference['height_median'], $reference['height_sd']);
        $weightPercentile = $this->healthPercentile($weightKg, $reference['weight_median'], $reference['weight_sd']);
        $bmiPercentile = $this->healthPercentile($bmi, $reference['bmi_median'], $reference['bmi_sd']);
        $flags = [];
        if ($heightPercentile !== null && $heightPercentile < 5) {
            $flags[] = 'growth_stunting';
        }
        if ($bmiStatus === 'obese' || ($bmiPercentile !== null && $bmiPercentile >= 95)) {
            $flags[] = 'obesity_trend';
        }
        if ($bmiStatus === 'underweight' || ($bmiPercentile !== null && $bmiPercentile < 5)) {
            $flags[] = 'underweight_trend';
        }

        return [
            'who_reference' => $reference,
            'bmi_status' => $bmiStatus,
            'percentile_height' => $heightPercentile,
            'percentile_weight' => $weightPercentile,
            'percentile_bmi' => $bmiPercentile,
            'flags' => array_values(array_unique($flags)),
        ];
    }

    protected function healthRowsToCsv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn ($value) => $value ?? '', $row));
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return (string) $csv;
    }

    protected function healthRowsToHtml(string $title, string $schoolName, array $headers, array $rows): string
    {
        $head = '';
        foreach ($headers as $header) {
            $head .= '<th>'.e($header).'</th>';
        }
        $body = '';
        foreach ($rows as $row) {
            $body .= '<tr>';
            foreach ($row as $value) {
                $body .= '<td>'.e((string) ($value ?? '-')).'</td>';
            }
            $body .= '</tr>';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.e($title).'</title>'
            .'<style>body{font-family:Arial,sans-serif;font-size:11px;color:#111827;}table{width:100%;border-collapse:collapse;}th,td{border:1px solid #cbd5e1;padding:5px;text-align:left;}th{background:#f1f5f9;}</style>'
            .'</head><body><h1>'.e($schoolName).'</h1><h2>'.e($title).'</h2>'
            .'<p>Generated: '.e(now()->format('d M Y, h:i A')).' | Total: '.count($rows).'</p>'
            .'<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table></body></html>';
    }

    protected function healthEmptyNotificationResult(): array
    {
        return [
            'parent_user_ids' => [],
            'engine' => $this->emptyNotificationResult(),
            'direct_queued' => 0,
            'queued' => 0,
        ];
    }
}
