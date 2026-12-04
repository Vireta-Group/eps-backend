<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Settings\AuditService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('System Settings', weight: 85)]
class AuditLogController extends Controller
{
    public function __construct(private readonly AuditService $audit) {}

    // ── ৬. Audit Log ──────────────────────────────────────────────────

    /**
     * Filter ও Search — user, action, module, entity, IP, date range, result
     * (AND combined)।
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
            'user_id' => ['sometimes', 'uuid'],
            'action' => ['sometimes', 'string', 'max:50'],
            'module' => ['sometimes', 'string', 'max:50'],
            'entity_type' => ['sometimes', 'string', 'max:100'],
            'entity_id' => ['sometimes', 'string', 'max:100'],
            'ip_address' => ['sometimes', 'string', 'max:45'],
            'success' => ['sometimes', 'boolean'],
            'date_from' => ['sometimes', 'date'],
            'date_to' => ['sometimes', 'date', 'after_or_equal:date_from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AuditLog::query()->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId));

        if ($validated['search'] ?? null) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('action', 'ilike', "%{$search}%")
                    ->orWhere('module', 'ilike', "%{$search}%")
                    ->orWhere('entity_type', 'ilike', "%{$search}%")
                    ->orWhere('entity_id', 'ilike', "%{$search}%")
                    ->orWhere('ip_address', 'ilike', "%{$search}%")
                    ->orWhere('user_id', 'ilike', "%{$search}%");
            });
        }

        foreach (['user_id', 'action', 'module', 'entity_type', 'ip_address'] as $field) {
            if ($validated[$field] ?? null) {
                $query->where($field, $validated[$field]);
            }
        }

        if (isset($validated['entity_id'])) {
            $query->where('entity_id', $validated['entity_id']);
        }
        if (isset($validated['success'])) {
            $query->where('success', $validated['success']);
        }
        if (isset($validated['date_from'])) {
            $query->where('created_at', '>=', $validated['date_from']);
        }
        if (isset($validated['date_to'])) {
            $query->where('created_at', '<=', $validated['date_to'].' 23:59:59');
        }

        $logs = $query->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $logs]);
    }

    public function show(Request $request, AuditLog $log): JsonResponse
    {
        if ($log->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        return response()->json(['status' => 'success', 'data' => $log]);
    }

    /**
     * Hash chain verification — "Chain Intact" বা "Chain Broken" status report।
     */
    public function verifyChain(Request $request): JsonResponse
    {
        $result = $this->audit->verifyChain($request->user()->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }

    /**
     * Suspicious Activity Detection — failed logins, off-hours, bulk delete।
     */
    public function suspicious(Request $request): JsonResponse
    {
        $flags = $this->audit->suspiciousActivities($request->user()->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_flags' => $flags->count(),
                'high_severity' => $flags->where('severity', 'high')->count(),
                'flags' => $flags,
            ],
        ]);
    }

    /**
     * User এর Activity Timeline — chronological, day-grouped।
     */
    public function timeline(Request $request, string $userId): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $validated = $request->validate([
            'days' => ['sometimes', 'integer', 'min:1', 'max:90'],
        ]);

        $logs = AuditLog::where('user_id', $userId)
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('created_at', '>=', now()->subDays($validated['days'] ?? 30))
            ->orderBy('created_at')
            ->get();

        $grouped = $logs->groupBy(fn ($log) => $log->created_at?->toDateString())->map(
            fn ($dayLogs) => $dayLogs->map(fn ($log) => [
                'id' => $log->id,
                'time' => $log->created_at?->format('H:i:s'),
                'action' => $log->action,
                'module' => $log->module,
                'entity_type' => $log->entity_type,
                'entity_id' => $log->entity_id,
                'success' => $log->success,
                'ip_address' => $log->ip_address,
            ])
        );

        return response()->json([
            'status' => 'success',
            'data' => [
                'user_id' => $userId,
                'total_entries' => $logs->count(),
                'timeline' => $grouped,
            ],
        ]);
    }

    /**
     * Export — JSON format (Date Range Required, maximum 100,000 records)।
     */
    public function export(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $validated = $request->validate([
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'action' => ['sometimes', 'string', 'max:50'],
            'module' => ['sometimes', 'string', 'max:50'],
            'user_id' => ['sometimes', 'uuid'],
        ]);

        $from = $validated['date_from'];
        $to = $validated['date_to'].' 23:59:59';
        $days = now()->parse($from)->diffInDays(now()->parse($to));

        if ($days > 730) {
            return response()->json([
                'status' => 'error',
                'message' => 'Export date range cannot exceed 2 years.',
            ], 422);
        }

        $query = AuditLog::query()
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereBetween('created_at', [$from, $to]);

        foreach (['action', 'module', 'user_id'] as $field) {
            if ($validated[$field] ?? null) {
                $query->where($field, $validated[$field]);
            }
        }

        $total = (clone $query)->toBase()->count();

        if ($total > 100000) {
            return response()->json([
                'status' => 'error',
                'message' => "Export limit exceeded ({$total} records). Narrow the date range.",
            ], 422);
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenantId, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'export', module: 'settings', entityType: 'AuditLog',
            newValues: ['date_from' => $from, 'date_to' => $to, 'records' => $total],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'data' => [
                'exported_at' => now()->toIso8601String(),
                'date_from' => $from,
                'date_to' => $validated['date_to'],
                'total_records' => $total,
                // Large export এর ক্ষেত্রে background processing করে download link ইমেইল হবে —
                // এখানে সরাসরি JSON stream নয়, entry-গুলো আলাদা endpoint এ paginate হয়।
                'entries' => $query->orderBy('created_at')->limit(50000)->get(),
            ],
        ]);
    }
}
