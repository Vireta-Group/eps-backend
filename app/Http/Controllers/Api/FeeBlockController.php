<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeeBlock;
use App\Models\Student;
use App\Services\Fee\BlockService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Fee Management', description: 'Fee blocks: result, admit card, and report card blocking with admin override.', weight: 76)]
class FeeBlockController extends Controller
{
    public function __construct(private BlockService $blocks)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'block_type' => ['nullable', 'in:result,admit_card,report_card'],
            'status' => ['nullable', 'in:active,overridden,removed'],
            'student_id' => ['nullable', 'uuid'],
        ]);

        $blocks = FeeBlock::where('tenant_id', $tenant->id)
            ->with('student:id,tenant_id,student_id,name_en,name_bn')
            ->when($validated['block_type'] ?? null, fn ($q) => $q->where('block_type', $validated['block_type']))
            ->when($validated['status'] ?? null, fn ($q) => $q->where('status', $validated['status']))
            ->when($validated['student_id'] ?? null, fn ($q) => $q->where('student_id', $validated['student_id']))
            ->orderByDesc('updated_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $blocks,
        ]);
    }

    /**
     * Check blocks for a student (re-evaluates rules first).
     */
    public function checkStudent(Request $request, Student $student): JsonResponse
    {
        if ($student->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $blocks = $this->blocks->evaluateForStudent($student);

        return response()->json([
            'status' => 'success',
            'data' => [
                'student' => [
                    'id' => $student->id,
                    'student_id' => $student->student_id,
                    'name_en' => $student->name_en,
                    'name_bn' => $student->name_bn,
                ],
                'blocks' => $blocks,
                'result_blocked' => $blocks->firstWhere('block_type', FeeBlock::TYPE_RESULT)?->isEffectivelyBlocked() ?? false,
                'admit_card_blocked' => $blocks->firstWhere('block_type', FeeBlock::TYPE_ADMIT_CARD)?->isEffectivelyBlocked() ?? false,
                'report_card_blocked' => $blocks->firstWhere('block_type', FeeBlock::TYPE_REPORT_CARD)?->isEffectivelyBlocked() ?? false,
            ],
        ]);
    }

    /**
     * Re-evaluate blocks for all students (scheduled / manual sweep).
     */
    public function recalculateAll(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $students = Student::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->get();

        $summary = ['evaluated' => 0, 'active_blocks' => 0];

        foreach ($students as $student) {
            $blocks = $this->blocks->evaluateForStudent($student);
            $summary['evaluated']++;
            $summary['active_blocks'] += $blocks->where('status', FeeBlock::STATUS_ACTIVE)->count();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Blocks re-evaluated for all students.',
            'data' => $summary,
        ]);
    }

    /**
     * Admin override a block (কারণ Mandatory, Validity days, Scope).
     */
    public function override(Request $request, FeeBlock $block): JsonResponse
    {
        if ($block->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string'],
            'valid_days' => ['required', 'integer', 'min:1', 'max:365'],
            'scope' => ['required', 'in:single,all'],
        ]);

        $block = $this->blocks->override(
            $block,
            $validated['reason'],
            $validated['valid_days'],
            $validated['scope'],
            $request->user()->id
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Block overridden until '.$block->override_expires_at->format('d-m-Y').'. Will re-block after expiry.',
            'data' => $block,
        ]);
    }

    /**
     * Remove an override (manual re-block).
     */
    public function removeOverride(Request $request, FeeBlock $block): JsonResponse
    {
        if ($block->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $block->update([
            'status' => FeeBlock::STATUS_ACTIVE,
            'override_reason' => null,
            'override_by' => null,
            'override_expires_at' => null,
            'override_scope' => null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Override removed. Block is active again.',
            'data' => $block->fresh(),
        ]);
    }
}
