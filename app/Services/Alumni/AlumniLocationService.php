<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniLocation;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Illuminate\Support\Facades\DB;

class AlumniLocationService
{
    use AlumniHelpers;

    public function meta(string $tenantId): array
    {
        return [
            'feature' => 'Alumni Location Tracking',
            'location_types' => $this->keyOptions(AlumniLocation::LOCATION_TYPES),
            'privacy_options' => $this->keyOptions(Alumni::PRIVACY_OPTIONS),
            'privacy_descriptions' => [
                ['value' => Alumni::PRIVACY_PUBLIC, 'label' => 'Public', 'description' => 'Visible to everyone.'],
                ['value' => Alumni::PRIVACY_ALUMNI_ONLY, 'label' => 'Alumni Only', 'description' => 'Visible only inside the alumni network.'],
                ['value' => Alumni::PRIVACY_PRIVATE, 'label' => 'Private', 'description' => 'Visible only to administrators.'],
            ],
            'total_locations' => AlumniLocation::where('tenant_id', $tenantId)->count(),
            'abroad_alumni' => AlumniLocation::where('tenant_id', $tenantId)->where('is_abroad', true)->distinct('alumni_id')->count('alumni_id'),
        ];
    }

    public function show(string $tenantId, string $id, string $viewerScope = 'admin'): array
    {
        $alumni = $this->findAlumni($tenantId, $id);

        return $this->locationResponse($alumni, $viewerScope);
    }

    public function update(string $tenantId, string $id, array $data, User|AlumniAccount $actor, string $source = 'admin'): array
    {
        $alumni = $this->findAlumni($tenantId, $id);

        if (isset($data['location_privacy']) && ! array_key_exists($data['location_privacy'], Alumni::PRIVACY_OPTIONS)) {
            $this->fail('Invalid location privacy setting.', 'location_privacy');
        }

        $old = [
            'location_privacy' => $alumni->location_privacy,
            'locations' => $this->allLocationRows($alumni),
        ];

        DB::transaction(function () use ($tenantId, $alumni, $data, $actor) {
            if (isset($data['location_privacy'])) {
                $alumni->update(['location_privacy' => $data['location_privacy'], 'updated_by' => $actor->id]);
            }

            $residenceKeys = ['country', 'division_state', 'city_district', 'area'];
            $hasResidenceInput = false;
            foreach ($residenceKeys as $key) {
                if (array_key_exists($key, $data)) {
                    $hasResidenceInput = true;
                }
            }

            if ($hasResidenceInput) {
                $residence = [
                    'country' => $data['country'] ?? null,
                    'division_state' => $data['division_state'] ?? null,
                    'city_district' => $data['city_district'] ?? null,
                    'area' => $data['area'] ?? null,
                ];
                $existing = AlumniLocation::where('tenant_id', $tenantId)
                    ->where('alumni_id', $alumni->id)
                    ->where('location_type', AlumniLocation::TYPE_RESIDENCE)
                    ->first();

                if (implode('', array_map(fn ($v) => (string) $v, $residence)) === '') {
                    if ($existing) {
                        $existing->delete();
                    }
                } elseif ($existing) {
                    $existing->update($residence + ['is_primary' => true, 'is_abroad' => false, 'updated_by' => $actor->id]);
                } else {
                    AlumniLocation::create($residence + [
                        'tenant_id' => $tenantId,
                        'alumni_id' => $alumni->id,
                        'location_type' => AlumniLocation::TYPE_RESIDENCE,
                        'is_primary' => true,
                        'is_abroad' => false,
                        'display_order' => 0,
                        'created_by' => $actor->id,
                        'updated_by' => $actor->id,
                    ]);
                }
            }

            $hasAbroadArray = array_key_exists('abroad_locations', $data) && is_array($data['abroad_locations']);
            $hasAbroadFields = array_key_exists('abroad_country', $data)
                || array_key_exists('abroad_city', $data)
                || array_key_exists('abroad_residing_since', $data)
                || array_key_exists('secondary_abroad_country', $data)
                || array_key_exists('secondary_abroad_city', $data)
                || array_key_exists('secondary_abroad_residing_since', $data);

            if ($hasAbroadArray || $hasAbroadFields) {
                AlumniLocation::where('tenant_id', $tenantId)
                    ->where('alumni_id', $alumni->id)
                    ->where('is_abroad', true)
                    ->delete();

                $rows = [];
                if ($hasAbroadArray) {
                    foreach ($data['abroad_locations'] as $item) {
                        if (! is_array($item)) {
                            continue;
                        }
                        $country = $item['country'] ?? null;
                        $city = $item['city_district'] ?? ($item['city'] ?? null);
                        if (! filled($country) && ! filled($city)) {
                            continue;
                        }
                        $rows[] = [
                            'location_type' => ! empty($item['is_primary'])
                                ? AlumniLocation::TYPE_ABROAD_PRIMARY
                                : AlumniLocation::TYPE_ABROAD_SECONDARY,
                            'country' => $country,
                            'division_state' => $item['division_state'] ?? null,
                            'city_district' => $city,
                            'area' => $item['area'] ?? null,
                            'residing_since' => $item['residing_since'] ?? null,
                            'is_primary' => ! empty($item['is_primary']),
                            'is_abroad' => true,
                        ];
                    }
                } else {
                    if (filled($data['abroad_country'] ?? null) || filled($data['abroad_city'] ?? null)) {
                        $rows[] = [
                            'location_type' => AlumniLocation::TYPE_ABROAD_PRIMARY,
                            'country' => $data['abroad_country'] ?? null,
                            'division_state' => null,
                            'city_district' => $data['abroad_city'] ?? null,
                            'area' => null,
                            'residing_since' => $data['abroad_residing_since'] ?? null,
                            'is_primary' => true,
                            'is_abroad' => true,
                        ];
                    }
                    if (filled($data['secondary_abroad_country'] ?? null) || filled($data['secondary_abroad_city'] ?? null)) {
                        $rows[] = [
                            'location_type' => AlumniLocation::TYPE_ABROAD_SECONDARY,
                            'country' => $data['secondary_abroad_country'] ?? null,
                            'division_state' => null,
                            'city_district' => $data['secondary_abroad_city'] ?? null,
                            'area' => null,
                            'residing_since' => $data['secondary_abroad_residing_since'] ?? null,
                            'is_primary' => false,
                            'is_abroad' => true,
                        ];
                    }
                }

                if ($rows !== [] && ! collect($rows)->contains(fn ($row) => $row['is_primary'])) {
                    $rows[0]['is_primary'] = true;
                    $rows[0]['location_type'] = AlumniLocation::TYPE_ABROAD_PRIMARY;
                }

                foreach ($rows as $index => $row) {
                    AlumniLocation::create($row + [
                        'tenant_id' => $tenantId,
                        'alumni_id' => $alumni->id,
                        'display_order' => $index,
                        'created_by' => $actor->id,
                        'updated_by' => $actor->id,
                    ]);
                }
            }
        });

        $alumni->refresh();
        $new = [
            'location_privacy' => $alumni->location_privacy,
            'locations' => $this->allLocationRows($alumni),
        ];

        $this->recordHistory($alumni, 'location', $old, $new, $actor, $source);
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_location_updated', 'alumni', $alumni->id, $old, $new);

        return $this->locationResponse($alumni->fresh(), 'admin');
    }

    protected function locationResponse(Alumni $alumni, string $viewerScope = 'admin'): array
    {
        $residence = AlumniLocation::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->where('location_type', AlumniLocation::TYPE_RESIDENCE)
            ->first();
        $abroad = AlumniLocation::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->where('is_abroad', true)
            ->orderByDesc('is_primary')
            ->orderBy('display_order')
            ->get();

        $visible = $this->locationVisibleTo((string) $alumni->location_privacy, $viewerScope);
        $primaryAbroad = $abroad->firstWhere('is_primary', true) ?? $abroad->first();
        $secondaryAbroad = $abroad->firstWhere('is_primary', false) ?? $abroad->skip(1)->first();

        return [
            'alumni_id' => $alumni->id,
            'alumni_code' => $alumni->alumni_id,
            'location_privacy' => $alumni->location_privacy,
            'location_privacy_label' => Alumni::PRIVACY_OPTIONS[$alumni->location_privacy] ?? $alumni->location_privacy,
            'privacy_visible_to_viewer' => $visible,
            'viewer_scope' => $viewerScope,
            'current_residence' => $visible && $residence ? $this->locationRowPayload($residence) : null,
            'abroad_locations' => $visible ? $abroad->map(fn (AlumniLocation $location) => $this->locationRowPayload($location))->values()->all() : [],
            'has_abroad_location' => $abroad->isNotEmpty(),
            'primary_abroad_location' => $visible && $primaryAbroad ? $this->locationRowPayload($primaryAbroad) : null,
            'secondary_abroad_location' => $visible && $secondaryAbroad ? $this->locationRowPayload($secondaryAbroad) : null,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function allLocationRows(Alumni $alumni): array
    {
        return AlumniLocation::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->orderBy('location_type')
            ->orderBy('display_order')
            ->get()
            ->map(fn (AlumniLocation $location) => $this->locationRowPayload($location) + ['location_type' => $location->location_type])
            ->values()
            ->all();
    }
}
