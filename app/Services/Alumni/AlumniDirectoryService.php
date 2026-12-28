<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniBadge;
use App\Models\AlumniConnection;
use App\Models\AlumniEducation;
use App\Models\AlumniLocation;
use App\Models\AlumniProfessionalProfile;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Illuminate\Pagination\LengthAwarePaginator;

class AlumniDirectoryService
{
    use AlumniHelpers;

    public function __construct(
        protected AlumniPrivacyService $privacy,
        protected AlumniProfileService $profiles
    ) {
    }

    public function meta(string $tenantId): array
    {
        $years = Alumni::where('tenant_id', $tenantId)
            ->whereNotNull('graduation_year')
            ->selectRaw('MIN(graduation_year) as min_year, MAX(graduation_year) as max_year')
            ->first();

        return [
            'feature' => 'Alumni Network Directory',
            'search_options' => [
                'name', 'batch_year', 'location', 'profession_industry',
                'organization', 'skills', 'combined_search',
            ],
            'advanced_filters' => [
                'graduation_year_from', 'graduation_year_to', 'batch_id', 'country',
                'industry', 'mentor_available',
            ],
            'graduation_year_range' => [
                'min' => $years?->min_year !== null ? (int) $years->min_year : null,
                'max' => $years?->max_year !== null ? (int) $years->max_year : null,
            ],
            'batches' => \App\Models\AlumniBatch::where('tenant_id', $tenantId)
                ->orderByDesc('graduation_year')
                ->get(['id', 'name', 'graduation_year'])
                ->map(fn ($batch) => ['id' => $batch->id, 'name' => $batch->name, 'graduation_year' => $batch->graduation_year])
                ->values()->all(),
            'countries' => AlumniLocation::where('tenant_id', $tenantId)
                ->whereNotNull('country')
                ->distinct()
                ->orderBy('country')
                ->pluck('country')
                ->values()->all(),
            'industries' => $this->keyOptions(AlumniProfessionalProfile::INDUSTRIES),
            'availability_options' => [
                ['value' => 'mentor', 'label' => 'Open to Mentoring'],
            ],
            'total_alumni' => Alumni::where('tenant_id', $tenantId)
                ->where('status', '!=', Alumni::STATUS_DECEASED)
                ->count(),
        ];
    }

    public function index(AlumniAccount $account, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $query = Alumni::where('tenant_id', $account->tenant_id)
            ->where('status', '!=', Alumni::STATUS_DECEASED)
            ->with(['batch:id,name,graduation_year', 'professionalProfile', 'locations']);

        if (empty($filters['include_self']) || ! filter_var($filters['include_self'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('id', '!=', $viewer->id);
        }

        $search = trim((string) ($filters['search'] ?? $filters['combined_search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('full_name_en', 'ilike', "%{$search}%")
                    ->orWhere('full_name_bn', 'ilike', "%{$search}%")
                    ->orWhere('alumni_id', 'ilike', "%{$search}%")
                    ->orWhere('school_student_id', 'ilike', "%{$search}%")
                    ->orWhereHas('professionalProfile', function ($pq) use ($search) {
                        $pq->where('current_organization', 'ilike', "%{$search}%")
                            ->orWhere('current_designation', 'ilike', "%{$search}%")
                            ->orWhereRaw('alumni_professional_profiles.professional_skills::text ILIKE ?', ["%{$search}%"])
                            ->orWhereRaw('alumni_professional_profiles.expertise_areas::text ILIKE ?', ["%{$search}%"]);
                    })
                    ->orWhereHas('locations', function ($lq) use ($search) {
                        $lq->where('country', 'ilike', "%{$search}%")
                            ->orWhere('division_state', 'ilike', "%{$search}%")
                            ->orWhere('city_district', 'ilike', "%{$search}%")
                            ->orWhere('area', 'ilike', "%{$search}%");
                    });
            });
        }

        $name = trim((string) ($filters['name'] ?? ''));
        if ($name !== '') {
            $query->where(function ($q) use ($name) {
                $q->where('full_name_en', 'ilike', "%{$name}%")
                    ->orWhere('full_name_bn', 'ilike', "%{$name}%")
                    ->orWhere('alumni_id', 'ilike', "%{$name}%");
            });
        }

        $batchYear = $filters['batch_year'] ?? $filters['graduation_year'] ?? null;
        if (! empty($batchYear)) {
            $query->where('graduation_year', (int) $batchYear);
        }
        if (! empty($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }
        if (! empty($filters['graduation_year_from'])) {
            $query->where('graduation_year', '>=', (int) $filters['graduation_year_from']);
        }
        if (! empty($filters['graduation_year_to'])) {
            $query->where('graduation_year', '<=', (int) $filters['graduation_year_to']);
        }

        $location = trim((string) ($filters['location'] ?? ''));
        if ($location !== '') {
            $query->whereHas('locations', function ($lq) use ($location) {
                $lq->where('country', 'ilike', "%{$location}%")
                    ->orWhere('division_state', 'ilike', "%{$location}%")
                    ->orWhere('city_district', 'ilike', "%{$location}%")
                    ->orWhere('area', 'ilike', "%{$location}%");
            });
        }
        if (! empty($filters['country'])) {
            $country = trim((string) $filters['country']);
            $query->whereHas('locations', fn ($lq) => $lq->where('country', 'ilike', $country));
        }

        $profession = trim((string) ($filters['profession'] ?? $filters['profession_industry'] ?? ''));
        if ($profession !== '') {
            $query->whereHas('professionalProfile', function ($pq) use ($profession) {
                $pq->where('current_organization', 'ilike', "%{$profession}%")
                    ->orWhere('current_designation', 'ilike', "%{$profession}%")
                    ->orWhere('industry', 'ilike', "%{$profession}%")
                    ->orWhere('industry_custom', 'ilike', "%{$profession}%");
            });
        }
        if (! empty($filters['industry'])) {
            $industry = (string) $filters['industry'];
            $query->whereHas('professionalProfile', fn ($pq) => $pq->where('industry', $industry));
        }
        $organization = trim((string) ($filters['organization'] ?? ''));
        if ($organization !== '') {
            $query->whereHas('professionalProfile', fn ($pq) => $pq->where('current_organization', 'ilike', "%{$organization}%"));
        }
        $skills = trim((string) ($filters['skills'] ?? ''));
        if ($skills !== '') {
            $query->whereHas('professionalProfile', function ($pq) use ($skills) {
                $pq->whereRaw('alumni_professional_profiles.professional_skills::text ILIKE ?', ["%{$skills}%"])
                    ->orWhereRaw('alumni_professional_profiles.expertise_areas::text ILIKE ?', ["%{$skills}%"]);
            });
        }

        $mentor = $filters['mentor_available'] ?? null;
        if (($mentor !== null && filter_var($mentor, FILTER_VALIDATE_BOOLEAN)) || ($filters['availability'] ?? null) === 'mentor') {
            $query->whereHas('professionalProfile', fn ($pq) => $pq->where('mentor_available', true));
        }

        $paginator = $query->orderBy('full_name_en')->paginate($perPage);
        $records = $paginator->getCollection();
        $maps = $this->privacy->privacyMapsFor($records);
        $selfMap = $this->privacy->privacyMap($viewer);
        $connectionMap = $this->connectionMap($viewer);
        $mutualCounts = $this->mutualCountsFor($viewer, $records->pluck('id')->values()->all());

        $paginator->setCollection($records->map(function (Alumni $target) use ($viewer, $maps, $selfMap, $connectionMap, $mutualCounts) {
            $visibility = $this->privacy->profileVisibility($target, $viewer);
            $map = $maps[$target->id] ?? $selfMap;
            $conn = $connectionMap[$target->id] ?? ['status' => 'none', 'connection_id' => null, 'direction' => null];

            return $this->cardPayload($target, $viewer, $map, $visibility, $conn, $mutualCounts[$target->id] ?? 0);
        }));

        return $paginator;
    }

    public function show(AlumniAccount $account, string $targetId): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $target = $this->findAlumni($account->tenant_id, $targetId);
        $target->loadMissing(['batch', 'professionalProfile', 'locations']);
        if ($target->id === $viewer->id) {
            $viewer = $target;
        }

        $visibility = $this->privacy->profileVisibility($target, $viewer);
        $map = $this->privacy->privacyMap($target);
        $conn = $this->connectionInfo($viewer, $target->id);
        $mutual = $this->mutualConnections($viewer, $target->id, 10);
        $card = $this->cardPayload($target, $viewer, $map, $visibility, $conn, $mutual['count']);

        if (! $visibility['can_see_details']) {
            return [
                'profile' => $card,
                'limited' => true,
                'visibility' => $visibility,
                'message' => $visibility['reason'] === 'private'
                    ? 'This alumni has a private profile. Only name and batch are visible.'
                    : 'This profile is visible to the same batch and connected alumni only.',
            ];
        }

        $isConnected = $visibility['is_connected'];
        $visible = fn (string $field) => $this->privacy->canViewField($target, $field, $viewer, $isConnected, false, $map);

        $professional = $target->professionalProfile;
        $contact = $this->visibleContactPayload($target, $viewer, $map, $isConnected);
        $badges = AlumniBadge::where('tenant_id', $target->tenant_id)
            ->where('alumni_id', $target->id)
            ->where('status', AlumniBadge::STATUS_ACTIVE)
            ->orderByDesc('awarded_at')
            ->get()
            ->map(fn (AlumniBadge $badge) => [
                'id' => $badge->id,
                'badge_type' => $badge->badge_type,
                'badge_name' => $badge->badge_name,
                'badge_description' => $badge->badge_description,
                'badge_icon' => $badge->badge_icon,
                'awarded_at' => $badge->awarded_at?->toIso8601String(),
            ])->values()->all();

        $educations = [];
        if ($visible('education')) {
            $educations = AlumniEducation::where('tenant_id', $target->tenant_id)
                ->where('alumni_id', $target->id)
                ->orderBy('display_order')
                ->orderByDesc('end_year')
                ->get()
                ->map(fn (AlumniEducation $entry) => [
                    'id' => $entry->id,
                    'institution' => $entry->institution,
                    'degree' => $entry->degree,
                    'field_of_study' => $entry->field_of_study,
                    'start_year' => $entry->start_year,
                    'end_year' => $entry->end_year,
                    'is_current' => (bool) $entry->is_current,
                    'grade' => $entry->grade,
                    'location' => $entry->location,
                    'description' => $entry->description,
                ])->values()->all();
        }

        $career = [];
        if ($visible('career_history')) {
            $career = $this->profiles->careerIndex($target->tenant_id, $target->id)['entries'] ?? [];
        }

        $skills = null;
        if ($visible('skills')) {
            $skills = [
                'professional_skills' => $professional?->professional_skills ?? [],
                'expertise_areas' => $professional?->expertise_areas ?? [],
                'languages_known' => $professional?->languages_known ?? [],
                'certifications' => $professional?->certifications ?? [],
                'publications' => $professional?->publications ?? [],
                'patents' => $professional?->patents ?? [],
            ];
        }

        $location = $visible('current_location')
            ? $this->locationPayloadFor($target, $map, $viewer, $isConnected)
            : null;

        return [
            'profile' => $card + [
                'full_name_en' => $visible('full_name') || $visibility['is_self'] || $isConnected ? $target->full_name_en : null,
                'full_name_bn' => $visible('full_name') || $visibility['is_self'] || $isConnected ? $target->full_name_bn : null,
                'alumni_code' => $target->alumni_id,
                'school_student_id' => $target->school_student_id,
                'date_of_birth' => $visible('date_of_birth') ? $target->date_of_birth?->toDateString() : null,
                'gender' => $visible('gender') ? $target->gender : null,
                'blood_group' => $visible('blood_group') ? $target->blood_group : null,
                'religion' => $visible('religion') ? $target->religion : null,
                'bio_about' => $visible('bio_about') ? $target->bio_about : null,
                'interests_hobbies' => $visible('interests_hobbies') ? ($target->interests_hobbies ?? []) : [],
                'professional' => $visible('current_job') ? $this->profiles->professionalPayload($professional) : null,
                'skills' => $skills,
                'career_history' => $career,
                'education' => $educations,
                'contact' => $contact,
                'location' => $location,
                'badges' => $badges,
            ],
            'limited' => false,
            'visibility' => $visibility,
            'mutual_connections' => $mutual,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function cardPayload(
        Alumni $target,
        Alumni $viewer,
        array $map,
        array $visibility,
        array $conn,
        int $mutualCount
    ): array {
        $isSelf = $viewer->id === $target->id;
        $isConnected = $visibility['is_connected'] || $isSelf;
        $canConnect = ! $isSelf && $conn['status'] === 'none';

        $base = [
            'id' => $target->id,
            'full_name_en' => $target->full_name_en,
            'full_name_bn' => $target->full_name_bn,
            'batch' => $target->batch ? [
                'id' => $target->batch->id,
                'name' => $target->batch->name,
                'graduation_year' => $target->batch->graduation_year,
            ] : null,
            'graduation_year' => $target->graduation_year,
            'is_self' => $isSelf,
            'is_limited' => ! $visibility['can_see_details'],
            'is_connected' => $isConnected,
            'connection_status' => $isSelf ? 'self' : $conn['status'],
            'connection_id' => $conn['connection_id'],
            'can_connect' => $canConnect,
            'can_accept_connection' => ! $isSelf && $conn['status'] === 'pending_received',
            'mutual_connections_count' => $mutualCount,
        ];

        if (! $visibility['can_see_details']) {
            return $base + [
                'photo_url' => null,
                'headline' => null,
                'current_designation' => null,
                'current_organization' => null,
                'industry' => null,
                'industry_label' => null,
                'location' => null,
                'top_skills' => [],
                'privacy_reason' => $visibility['reason'],
                'limited_message' => $visibility['reason'] === 'private'
                    ? 'Private profile - only name and batch are visible.'
                    : 'Batch only profile - details visible to the same batch and connections.',
            ];
        }

        $target->loadMissing(['professionalProfile', 'locations']);
        $professional = $target->professionalProfile;
        $visible = fn (string $field) => $this->privacy->canViewField($target, $field, $viewer, $isConnected, false, $map);

        $photo = $visible('photo') ? $target->photo_url : null;
        $currentJob = null;
        if ($visible('current_job') && $professional) {
            $currentJob = [
                'current_organization' => $professional->current_organization,
                'current_designation' => $professional->current_designation,
                'industry' => $professional->industry,
                'industry_label' => $professional->industry ? (AlumniProfessionalProfile::INDUSTRIES[$professional->industry] ?? $professional->industry) : null,
                'employment_status' => $professional->employment_status,
                'employment_status_label' => $professional->employment_status ? (AlumniProfessionalProfile::EMPLOYMENT_STATUSES[$professional->employment_status] ?? $professional->employment_status) : null,
                'mentor_available' => (bool) $professional->mentor_available,
            ];
        }

        $location = $visible('current_location')
            ? $this->locationPayloadFor($target, $map, $viewer, $isConnected)
            : null;

        $topSkills = [];
        if ($visible('skills') && $professional) {
            $topSkills = array_slice($professional->professional_skills ?? [], 0, 5);
        }

        return $base + [
            'photo_url' => $photo,
            'headline' => $currentJob
                ? trim(implode(' at ', array_filter([$currentJob['current_designation'], $currentJob['current_organization']])))
                : null,
            'current_designation' => $currentJob['current_designation'] ?? null,
            'current_organization' => $currentJob['current_organization'] ?? null,
            'industry' => $currentJob['industry'] ?? null,
            'industry_label' => $currentJob['industry_label'] ?? null,
            'employment_status' => $currentJob['employment_status'] ?? null,
            'employment_status_label' => $currentJob['employment_status_label'] ?? null,
            'mentor_available' => $currentJob['mentor_available'] ?? false,
            'location' => $location,
            'top_skills' => $topSkills,
            'privacy_reason' => null,
            'limited_message' => null,
        ];
    }

    protected function visibleContactPayload(Alumni $target, Alumni $viewer, array $map, bool $isConnected): array
    {
        $target->loadMissing('contact');
        $contact = $target->contact;
        $visible = fn (string $field) => $this->privacy->canViewField($target, $field, $viewer, $isConnected, false, $map);

        $socialVisible = $visible('social_links');
        $emergencyVisible = $visible('emergency_contact');

        return [
            'mobile_primary' => $visible('mobile_primary') ? $contact?->mobile_primary : null,
            'mobile_secondary' => $visible('mobile_secondary') ? $contact?->mobile_secondary : null,
            'email_personal' => $visible('email_personal') ? $contact?->email_personal : null,
            'email_professional' => $visible('email_professional') ? $contact?->email_professional : null,
            'whatsapp_number' => $visible('whatsapp_number') ? $contact?->whatsapp_number : null,
            'facebook_url' => $socialVisible ? $contact?->facebook_url : null,
            'linkedin_url' => $socialVisible ? $contact?->linkedin_url : null,
            'twitter_url' => $socialVisible ? $contact?->twitter_url : null,
            'instagram_handle' => $socialVisible ? $contact?->instagram_handle : null,
            'website_url' => $socialVisible ? $contact?->website_url : null,
            'emergency_contact_name' => $emergencyVisible ? $contact?->emergency_contact_name : null,
            'emergency_contact_relationship' => $emergencyVisible ? $contact?->emergency_contact_relationship : null,
            'emergency_contact_mobile' => $emergencyVisible ? $contact?->emergency_contact_mobile : null,
            'emergency_contact_email' => $emergencyVisible ? $contact?->emergency_contact_email : null,
            'mobile_verified' => $visible('mobile_primary') ? (bool) ($contact?->mobile_verified ?? false) : null,
            'email_verified' => ($visible('email_personal') || $visible('email_professional')) ? (bool) ($contact?->email_verified ?? false) : null,
        ];
    }

    protected function locationPayloadFor(Alumni $target, array $map, Alumni $viewer, bool $isConnected): ?array
    {
        if (! $this->privacy->canViewField($target, 'current_location', $viewer, $isConnected, false, $map)) {
            return null;
        }
        if ($target->location_privacy === Alumni::PRIVACY_PRIVATE && ! $isConnected) {
            return null;
        }

        $residence = $target->locations->firstWhere('location_type', AlumniLocation::TYPE_RESIDENCE)
            ?? $target->locations->firstWhere('is_primary', true)
            ?? $target->locations->first();
        if ($residence) {
            return [
                'country' => $residence->country,
                'division_state' => $residence->division_state,
                'city_district' => $residence->city_district,
                'area' => $residence->area,
                'display' => implode(', ', array_filter([$residence->area, $residence->city_district, $residence->division_state, $residence->country])),
            ];
        }

        $professional = $target->professionalProfile;
        if ($professional && ($professional->work_city || $professional->work_country)) {
            return [
                'country' => $professional->work_country,
                'division_state' => null,
                'city_district' => $professional->work_city,
                'area' => null,
                'display' => implode(', ', array_filter([$professional->work_city, $professional->work_country])),
            ];
        }

        return null;
    }

    public function connectionInfo(Alumni $viewer, string $targetId): array
    {
        if ($viewer->id === $targetId) {
            return ['status' => 'self', 'connection_id' => null, 'direction' => null];
        }

        $row = AlumniConnection::where('tenant_id', $viewer->tenant_id)
            ->where(function ($q) use ($viewer, $targetId) {
                $q->where(function ($inner) use ($viewer, $targetId) {
                    $inner->where('requester_alumni_id', $viewer->id)->where('addressee_alumni_id', $targetId);
                })->orWhere(function ($inner) use ($viewer, $targetId) {
                    $inner->where('requester_alumni_id', $targetId)->where('addressee_alumni_id', $viewer->id);
                });
            })
            ->orderByDesc('updated_at')
            ->first();

        if (! $row) {
            return ['status' => 'none', 'connection_id' => null, 'direction' => null];
        }
        if ($row->status === AlumniConnection::STATUS_ACCEPTED) {
            return ['status' => 'connected', 'connection_id' => $row->id, 'direction' => null];
        }
        if ($row->status === AlumniConnection::STATUS_PENDING) {
            $direction = $row->requester_alumni_id === $viewer->id ? 'sent' : 'received';

            return [
                'status' => $direction === 'sent' ? 'pending_sent' : 'pending_received',
                'connection_id' => $row->id,
                'direction' => $direction,
            ];
        }

        return ['status' => 'none', 'connection_id' => null, 'direction' => null];
    }

    /**
     * @return array<string, array{status: string, connection_id: ?string, direction: ?string}>
     */
    protected function connectionMap(Alumni $viewer): array
    {
        $rows = AlumniConnection::where('tenant_id', $viewer->tenant_id)
            ->where(function ($q) use ($viewer) {
                $q->where('requester_alumni_id', $viewer->id)->orWhere('addressee_alumni_id', $viewer->id);
            })
            ->whereIn('status', [AlumniConnection::STATUS_PENDING, AlumniConnection::STATUS_ACCEPTED])
            ->orderBy('updated_at')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $other = $row->requester_alumni_id === $viewer->id ? $row->addressee_alumni_id : $row->requester_alumni_id;
            if ($row->status === AlumniConnection::STATUS_ACCEPTED) {
                $map[$other] = ['status' => 'connected', 'connection_id' => $row->id, 'direction' => null];
            } else {
                $sent = $row->requester_alumni_id === $viewer->id;
                $map[$other] = [
                    'status' => $sent ? 'pending_sent' : 'pending_received',
                    'connection_id' => $row->id,
                    'direction' => $sent ? 'sent' : 'received',
                ];
            }
        }

        return $map;
    }

    protected function acceptedCounterparts(Alumni $viewer): array
    {
        $rows = AlumniConnection::where('tenant_id', $viewer->tenant_id)
            ->where('status', AlumniConnection::STATUS_ACCEPTED)
            ->where(function ($q) use ($viewer) {
                $q->where('requester_alumni_id', $viewer->id)->orWhere('addressee_alumni_id', $viewer->id);
            })
            ->get(['requester_alumni_id', 'addressee_alumni_id']);

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = $row->requester_alumni_id === $viewer->id ? $row->addressee_alumni_id : $row->requester_alumni_id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<int, string>  $targetIds
     * @return array<string, int>
     */
    protected function mutualCountsFor(Alumni $viewer, array $targetIds): array
    {
        $viewerConnections = $this->acceptedCounterparts($viewer);
        $counts = array_fill_keys($targetIds, 0);
        if ($viewerConnections === [] || $targetIds === []) {
            return $counts;
        }

        $rows = AlumniConnection::where('tenant_id', $viewer->tenant_id)
            ->where('status', AlumniConnection::STATUS_ACCEPTED)
            ->where(function ($q) use ($targetIds, $viewerConnections) {
                $q->where(function ($inner) use ($targetIds, $viewerConnections) {
                    $inner->whereIn('requester_alumni_id', $targetIds)
                        ->whereIn('addressee_alumni_id', $viewerConnections);
                })->orWhere(function ($inner) use ($targetIds, $viewerConnections) {
                    $inner->whereIn('addressee_alumni_id', $targetIds)
                        ->whereIn('requester_alumni_id', $viewerConnections);
                });
            })
            ->get(['requester_alumni_id', 'addressee_alumni_id']);

        $pairs = [];
        foreach ($rows as $row) {
            $requesterInTarget = in_array($row->requester_alumni_id, $targetIds, true);
            $targetId = $requesterInTarget ? $row->requester_alumni_id : $row->addressee_alumni_id;
            $otherId = $requesterInTarget ? $row->addressee_alumni_id : $row->requester_alumni_id;
            if (! isset($counts[$targetId]) || $otherId === $viewer->id || $otherId === $targetId) {
                continue;
            }
            $pairs[$targetId][$otherId] = true;
        }

        foreach ($pairs as $targetId => $others) {
            $counts[$targetId] = count($others);
        }

        return $counts;
    }

    public function mutualConnections(Alumni $viewer, string $targetId, int $limit = 10): array
    {
        $viewerConnections = $this->acceptedCounterparts($viewer);
        if ($viewerConnections === []) {
            return ['count' => 0, 'items' => []];
        }
        $targetRows = AlumniConnection::where('tenant_id', $viewer->tenant_id)
            ->where('status', AlumniConnection::STATUS_ACCEPTED)
            ->where(function ($q) use ($targetId) {
                $q->where('requester_alumni_id', $targetId)->orWhere('addressee_alumni_id', $targetId);
            })
            ->get(['requester_alumni_id', 'addressee_alumni_id']);

        $targetConnections = [];
        foreach ($targetRows as $row) {
            $other = $row->requester_alumni_id === $targetId ? $row->addressee_alumni_id : $row->requester_alumni_id;
            if ($other !== $viewer->id && $other !== $targetId) {
                $targetConnections[] = $other;
            }
        }
        $mutualIds = array_values(array_intersect($viewerConnections, array_unique($targetConnections)));
        if ($mutualIds === []) {
            return ['count' => 0, 'items' => []];
        }

        $items = Alumni::where('tenant_id', $viewer->tenant_id)
            ->whereIn('id', $mutualIds)
            ->with('batch:id,name,graduation_year')
            ->get(['id', 'full_name_en', 'full_name_bn', 'batch_id', 'photo_url', 'graduation_year'])
            ->map(fn (Alumni $alumnus) => [
                'id' => $alumnus->id,
                'full_name_en' => $alumnus->full_name_en,
                'full_name_bn' => $alumnus->full_name_bn,
                'photo_url' => $alumnus->photo_url,
                'batch' => $alumnus->batch ? [
                    'id' => $alumnus->batch->id,
                    'name' => $alumnus->batch->name,
                    'graduation_year' => $alumnus->batch->graduation_year,
                ] : null,
            ])
            ->take($limit)
            ->values()
            ->all();

        return ['count' => count($mutualIds), 'items' => $items];
    }
}
