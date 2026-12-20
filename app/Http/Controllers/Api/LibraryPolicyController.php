<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryPolicy;
use App\Models\LibrarySetting;
use App\Models\SchoolClass;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 114)]
class LibraryPolicyController extends Controller
{
    use ResolvesLibraryMember;

    public function indexPolicies(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryPolicy::where('tenant_id', $tenant->id)
            ->with('schoolClass:id,class_name,class_name_bn,numeric_order');

        if ($memberType = $request->query('member_type')) {
            $query->where('member_type', $memberType);
        }
        if ($request->query('class_id') !== null) {
            $classId = $request->query('class_id');
            $classId === '' || $classId === 'null'
                ? $query->whereNull('class_id')
                : $query->where('class_id', $classId);
        }
        if ($request->query('is_active') !== null) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $policies = $query->orderBy('member_type')->orderBy('class_id')->orderByDesc('created_at')->get();

        return response()->json([
            'status' => 'success',
            'data' => $policies,
        ]);
    }

    public function policyDefaults(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => [
                'member_type_defaults' => LibraryPolicy::DEFAULTS,
                'student_class_ranges' => [
                    [
                        'from_class_order' => 1,
                        'to_class_order' => 5,
                        'label' => 'Class 1-5',
                        'max_books' => 2,
                        'max_days' => 7,
                        'max_renewals' => 2,
                        'fine_per_day' => 2,
                        'max_reservations' => 2,
                    ],
                    [
                        'from_class_order' => 6,
                        'to_class_order' => 10,
                        'label' => 'Class 6-10',
                        'max_books' => 3,
                        'max_days' => 14,
                        'max_renewals' => 2,
                        'fine_per_day' => 2,
                        'max_reservations' => 2,
                    ],
                ],
                'digital_settings_defaults' => LibrarySetting::DEFAULTS,
            ],
        ]);
    }

    public function storePolicy(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $validated = $request->validate($this->policyRules(true));

        $error = $this->validatePolicyReferences($tenant->id, $validated, null);
        if ($error) {
            return $error;
        }

        $policy = LibraryPolicy::create($validated + [
            'tenant_id' => $tenant->id,
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Borrowing policy created.',
            'data' => $policy->load('schoolClass:id,class_name,class_name_bn,numeric_order'),
        ], 201);
    }

    public function showPolicy(Request $request, LibraryPolicy $policy): JsonResponse
    {
        $this->ensureLibraryTenant($request, $policy->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $policy->load('schoolClass:id,class_name,class_name_bn,numeric_order'),
        ]);
    }

    public function updatePolicy(Request $request, LibraryPolicy $policy): JsonResponse
    {
        $this->ensureLibraryTenant($request, $policy->tenant_id);
        $validated = $request->validate($this->policyRules(false));

        $merged = array_merge($policy->only([
            'member_type', 'class_id',
        ]), array_intersect_key($validated, array_flip(['member_type', 'class_id'])));

        $error = $this->validatePolicyReferences($policy->tenant_id, $merged + $validated, $policy->id);
        if ($error) {
            return $error;
        }

        $policy->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Borrowing policy updated.',
            'data' => $policy->fresh()->load('schoolClass:id,class_name,class_name_bn,numeric_order'),
        ]);
    }

    public function deletePolicy(Request $request, LibraryPolicy $policy): JsonResponse
    {
        $this->ensureLibraryTenant($request, $policy->tenant_id);
        $policy->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Borrowing policy deleted. Built-in defaults will apply.',
        ]);
    }

    private function policyRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'max:150'],
            'member_type' => [$req, Rule::in(LibraryPolicy::TYPES)],
            'class_id' => ['sometimes', 'nullable', 'uuid'],
            'max_books' => [$req, 'integer', 'min:1', 'max:999'],
            'max_days' => [$req, 'integer', 'min:1', 'max:3650'],
            'max_renewals' => [$req, 'integer', 'min:0', 'max:999'],
            'fine_per_day' => [$req, 'numeric', 'min:0', 'max:100000'],
            'max_reservations' => [$req, 'integer', 'min:0', 'max:999'],
            'max_digital_borrowings' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999'],
            'is_active' => ['sometimes', 'boolean'],
            'is_demo' => ['sometimes', 'boolean'],
        ];
    }

    private function validatePolicyReferences(string $tenantId, array $data, ?string $ignorePolicyId): ?JsonResponse
    {
        $classId = $data['class_id'] ?? null;

        if ($classId) {
            $class = SchoolClass::where('tenant_id', $tenantId)->find($classId);
            if (! $class) {
                return $this->libraryError('Class not found for this tenant.', 422);
            }
            if (($data['member_type'] ?? null) !== 'student') {
                return $this->libraryError('Class-specific policies are only applicable to student member type.', 422);
            }
        }

        $duplicate = LibraryPolicy::where('tenant_id', $tenantId)
            ->where('member_type', $data['member_type'] ?? null)
            ->when($ignorePolicyId, fn ($q) => $q->where('id', '!=', $ignorePolicyId))
            ->when($classId === null, fn ($q) => $q->whereNull('class_id'), fn ($q) => $q->where('class_id', $classId))
            ->exists();

        if ($duplicate) {
            return $this->libraryError('A policy already exists for this member type and class.', 422);
        }

        return null;
    }
}
