<?php

namespace App\Services\Health;

use App\Models\Allergy;
use App\Models\Student;
use App\Services\Health\Concerns\HealthProfileHelpers;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Str;

class HealthAllergyService
{
    use HealthProfileHelpers;

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(): array
    {
        return [
            'allergen_categories' => Allergy::ALLERGEN_CATEGORIES,
            'allergen_subtypes' => Allergy::ALLERGEN_SUBTYPES,
            'reaction_types' => Allergy::REACTION_TYPES,
            'severity_levels' => [
                'mild' => 'Mild',
                'moderate' => 'Moderate',
                'severe' => 'Severe',
            ],
            'action_required_options' => Allergy::ACTION_OPTIONS,
            'critical_rule' => 'Active allergy with severe severity, severe reaction type, or epinephrine required.',
        ];
    }

    protected function findAllergy(string $tenantId, string $id): Allergy
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $allergy = Allergy::where('tenant_id', $tenantId)->find($id);
        if (! $allergy) {
            abort(404);
        }

        return $allergy;
    }

    public function allergyPayload(Allergy $allergy, ?Student $student = null): array
    {
        $student = $student ?: $allergy->student;
        if ($student) {
            $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        }
        $isCritical = $allergy->severity === 'severe'
            || $allergy->reaction_type === 'severe'
            || (bool) $allergy->epinephrine_required;
        $actions = (array) ($allergy->actions ?? []);
        if (! $actions) {
            if ($allergy->antihistamine_available) {
                $actions[] = 'antihistamine_available';
            }
            if ($allergy->epinephrine_required) {
                $actions[] = 'epinephrine_required';
            }
        }

        return [
            'id' => $allergy->id,
            'tenant_id' => $allergy->tenant_id,
            'student_id' => $allergy->student_id,
            'student' => $student ? $this->healthStudentSummary($student) : null,
            'allergy_name' => $allergy->allergy_name,
            'allergy_type' => $allergy->allergy_type,
            'allergen_category' => $allergy->allergen_category ?: $allergy->allergy_type,
            'allergen_category_label' => Allergy::ALLERGEN_CATEGORIES[$allergy->allergen_category ?: $allergy->allergy_type] ?? null,
            'allergen_subtype' => $allergy->allergen_subtype,
            'severity' => $allergy->severity,
            'reaction_type' => $allergy->reaction_type,
            'reaction_type_label' => Allergy::REACTION_TYPES[$allergy->reaction_type] ?? null,
            'reaction' => $allergy->reaction,
            'symptoms' => $allergy->symptoms,
            'actions' => array_values($actions),
            'action_required' => [
                'avoid_allergen' => true,
                'antihistamine_available' => (bool) $allergy->antihistamine_available,
                'epinephrine_required' => (bool) $allergy->epinephrine_required,
            ],
            'antihistamine_available' => (bool) $allergy->antihistamine_available,
            'epinephrine_required' => (bool) $allergy->epinephrine_required,
            'epipen_available' => (bool) $allergy->epipen_available,
            'epipen_location' => $allergy->epipen_location,
            'last_reaction_date' => $allergy->last_reaction_date?->format('Y-m-d'),
            'document_url' => $allergy->document_url,
            'notes' => $allergy->notes,
            'is_active' => (bool) $allergy->is_active,
            'is_critical' => $isCritical,
            'created_by' => $allergy->created_by,
            'created_at' => $allergy->created_at?->toIso8601String(),
            'updated_at' => $allergy->updated_at?->toIso8601String(),
        ];
    }

    protected function mapAllergyData(array $data, ?Allergy $existing = null): array
    {
        $category = $data['allergen_category'] ?? ($existing?->allergen_category ?: ($existing?->allergy_type ?? ($data['allergy_type'] ?? 'food')));
        $reactionType = $data['reaction_type'] ?? $existing?->reaction_type;
        $severity = $data['severity'] ?? ($reactionType ?: ($existing?->severity ?? 'moderate'));
        $actions = array_key_exists('actions', $data) ? $data['actions'] : ($existing?->actions ?? []);
        if (! is_array($actions)) {
            $actions = $actions ? [(string) $actions] : [];
        }
        $antihistamine = array_key_exists('antihistamine_available', $data)
            ? (bool) $data['antihistamine_available']
            : ((bool) ($existing?->antihistamine_available ?? false) || in_array('antihistamine_available', $actions, true));
        $epinephrine = array_key_exists('epinephrine_required', $data)
            ? (bool) $data['epinephrine_required']
            : ((bool) ($existing?->epinephrine_required ?? false) || in_array('epinephrine_required', $actions, true));
        $epipenAvailable = array_key_exists('epipen_available', $data)
            ? (bool) $data['epipen_available']
            : (bool) ($existing?->epipen_available ?? false);

        return [
            'allergy_name' => $data['allergy_name'] ?? $existing?->allergy_name,
            'allergy_type' => $category,
            'allergen_category' => $category,
            'allergen_subtype' => array_key_exists('allergen_subtype', $data) ? $data['allergen_subtype'] : $existing?->allergen_subtype,
            'severity' => $severity,
            'reaction_type' => $reactionType,
            'reaction' => array_key_exists('reaction', $data) ? $data['reaction'] : $existing?->reaction,
            'symptoms' => array_key_exists('symptoms', $data) ? $data['symptoms'] : $existing?->symptoms,
            'actions' => array_values(array_unique($actions)),
            'antihistamine_available' => $antihistamine,
            'epinephrine_required' => $epinephrine,
            'epipen_available' => $epipenAvailable,
            'epipen_location' => array_key_exists('epipen_location', $data) ? $data['epipen_location'] : $existing?->epipen_location,
            'last_reaction_date' => array_key_exists('last_reaction_date', $data) ? $data['last_reaction_date'] : $existing?->last_reaction_date,
            'document_url' => array_key_exists('document_url', $data) ? $data['document_url'] : $existing?->document_url,
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $existing?->notes,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) ($existing?->is_active ?? true),
        ];
    }

    public function listStudentAllergies(string $tenantId, ?string $identifier, array $filters = []): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $query = Allergy::where('tenant_id', $tenantId)->where('student_id', $student->id);
        if (! empty($filters['allergen_category'])) {
            $query->where('allergen_category', $filters['allergen_category']);
        }
        if (! empty($filters['severity'])) {
            $query->where('severity', $filters['severity']);
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('allergy_name', 'ilike', $like)->orWhere('allergen_subtype', 'ilike', $like);
            });
        }
        $allergies = $query->orderByRaw("case when severity = 'severe' or reaction_type = 'severe' then 0 else 1 end")
            ->orderBy('allergy_name')
            ->get();

        return [
            'student' => $this->healthStudentSummary($student),
            'total' => $allergies->count(),
            'critical_count' => $allergies->filter(fn (Allergy $a) => $a->severity === 'severe' || $a->reaction_type === 'severe' || (bool) $a->epinephrine_required)->count(),
            'allergies' => $allergies->map(fn (Allergy $allergy) => $this->allergyPayload($allergy, $student))->all(),
        ];
    }

    public function createAllergy(string $tenantId, ?string $identifier, array $data, $actor): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        if (empty($data['allergy_name'])) {
            $this->fail('allergy_name', 'Allergy name is required.');
        }
        $mapped = $this->mapAllergyData($data);
        $allergy = Allergy::create(array_merge($mapped, [
            'tenant_id' => $tenantId,
            'student_id' => $student->id,
            'created_by' => $actor?->id,
        ]));

        return $this->allergyPayload($allergy->fresh(), $student);
    }

    public function showAllergy(string $tenantId, string $id): array
    {
        $allergy = $this->findAllergy($tenantId, $id);

        return $this->allergyPayload($allergy);
    }

    public function updateAllergy(string $tenantId, string $id, array $data, $actor): array
    {
        $allergy = $this->findAllergy($tenantId, $id);
        $mapped = $this->mapAllergyData($data, $allergy);
        $allergy->fill($mapped);
        $allergy->save();

        return $this->allergyPayload($allergy->fresh());
    }

    public function deleteAllergy(string $tenantId, string $id): array
    {
        $allergy = $this->findAllergy($tenantId, $id);
        $payload = $this->allergyPayload($allergy);
        $allergy->delete();

        return ['deleted' => true, 'allergy' => $payload];
    }

    public function criticalList(string $tenantId, array $filters = []): array
    {
        $query = Allergy::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($where) {
                $where->where('severity', 'severe')
                    ->orWhere('reaction_type', 'severe')
                    ->orWhere('epinephrine_required', true);
            })
            ->with(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection']);
        if (! empty($filters['severity'])) {
            $query->where('severity', $filters['severity']);
        }
        if (! empty($filters['allergen_category'])) {
            $query->where('allergen_category', $filters['allergen_category']);
        }
        if (! empty($filters['class_id']) || ! empty($filters['section_id']) || ! empty($filters['gender']) || ! empty($filters['search'])) {
            $query->whereHas('student', function ($studentQuery) use ($filters) {
                $studentQuery->where('is_active', true);
                $this->applyHealthStudentFilters($studentQuery, $filters);
            });
        }
        $allergies = $query->orderBy('severity', 'desc')->orderBy('allergy_name')->get();
        $items = $allergies->map(fn (Allergy $allergy) => $this->allergyPayload($allergy, $allergy->student))->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'total' => count($items),
            'items' => $items,
        ];
    }
}
