<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventEntryGate;
use App\Models\EventEntryPass;
use App\Services\Event\EventEntryPassService;
use App\Services\Library\SpreadsheetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event entry passes and attendance: auto-generated QR/barcode entry passes with pass types/colors/access levels, print/email/digital pass, entry gates with scanner assignment, gate QR scanning with valid/invalid/already-used/expired results, offline preload and sync, real-time attendance dashboard, peak time analysis and attendance report export.', weight: 115)]
class EventEntryPassController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventEntryPassService $passes,
        protected SpreadsheetService $sheets
    ) {
    }

    private function ensurePass(Event $event, EventEntryPass $pass): void
    {
        if ($pass->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureGate(Event $event, EventEntryGate $gate): void
    {
        if ($gate->event_id !== $event->id) {
            abort(404);
        }
    }

    private function gatePayload(EventEntryGate $gate): array
    {
        $gate->loadMissing('scanner:id,name_en,name_bn,email,phone');

        return [
            'id' => $gate->id,
            'event_id' => $gate->event_id,
            'name' => $gate->name,
            'code' => $gate->code,
            'location' => $gate->location,
            'scanner_user_id' => $gate->scanner_user_id,
            'scanner_name' => $gate->scanner?->name_en ?? $gate->scanner?->name_bn,
            'is_active' => $gate->is_active,
            'notes' => $gate->notes,
            'created_at' => $gate->created_at?->toIso8601String(),
        ];
    }

    // ===== Entry Passes =====

    public function index(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event entry passes.', 403);
        }

        $validated = $request->validate([
            'pass_type' => ['nullable', Rule::in(array_keys(EventEntryPass::TYPES))],
            'status' => ['nullable', Rule::in(EventEntryPass::STATUSES)],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->passes->listPasses($event, $validated, $perPage),
        ]);
    }

    public function summary(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event entry pass summary.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->passes->summary($event),
        ]);
    }

    public function show(Request $request, Event $event, EventEntryPass $pass): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePass($event, $pass);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event entry passes.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->passes->payload($pass->load(['event', 'participant'])),
        ]);
    }

    public function print(Request $request, Event $event, EventEntryPass $pass): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePass($event, $pass);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to print event entry passes.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->passes->printData($pass),
        ]);
    }

    public function digital(Request $request, Event $event, EventEntryPass $pass): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePass($event, $pass);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view the digital event pass.', 403);
        }

        $data = $this->passes->payload($pass->load(['event', 'participant']));
        $data['digital_pass'] = true;

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function sendEmail(Request $request, Event $event, EventEntryPass $pass): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePass($event, $pass);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to email event entry passes.', 403);
        }

        try {
            $result = $this->passes->sendPassEmail($pass);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        if (! $result['sent']) {
            return $this->eventError($result['message'] ?? 'Unable to send entry pass email.', 422, ['data' => $result]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Entry pass emailed.',
            'data' => $result,
        ]);
    }

    // ===== Entry Gates =====

    public function gatesIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view entry gates.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'gates' => $this->passes->listGates($event),
            ],
        ]);
    }

    public function gateStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create entry gates.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:40'],
            'location' => ['nullable', 'string', 'max:150'],
            'scanner_user_id' => ['nullable', 'uuid'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $gate = $this->passes->createGate($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Entry gate created.',
            'data' => $this->gatePayload($gate),
        ], 201);
    }

    public function gateUpdate(Request $request, Event $event, EventEntryGate $gate): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureGate($event, $gate);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update entry gates.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'code' => ['sometimes', 'string', 'max:40'],
            'location' => ['nullable', 'string', 'max:150'],
            'scanner_user_id' => ['nullable', 'uuid'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $gate = $this->passes->updateGate($gate, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Entry gate updated.',
            'data' => $this->gatePayload($gate),
        ]);
    }

    public function gateDelete(Request $request, Event $event, EventEntryGate $gate): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureGate($event, $gate);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete entry gates.', 403);
        }

        $this->passes->deleteGate($gate);

        return response()->json([
            'status' => 'success',
            'message' => 'Entry gate deleted.',
        ]);
    }

    // ===== Gate Scanning =====

    public function scan(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to scan entry passes.', 403);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'gate_id' => ['nullable', 'uuid'],
            'device_info' => ['nullable', 'string', 'max:255'],
            'photo_url' => ['nullable', 'string', 'max:500'],
            'scanned_at' => ['nullable', 'date'],
            'is_offline_sync' => ['nullable', 'boolean'],
            'offline_captured_at' => ['nullable', 'date'],
        ]);

        try {
            $result = $this->passes->scan($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function offlinePreload(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to preload offline scan data.', 403);
        }

        $validated = $request->validate([
            'gate_id' => ['nullable', 'uuid'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->passes->offlinePreload($event, $validated['gate_id'] ?? null),
        ]);
    }

    public function offlineSync(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to sync offline scans.', 403);
        }

        $validated = $request->validate([
            'scans' => ['required', 'array', 'min:1'],
            'scans.*.code' => ['required', 'string', 'max:255'],
            'scans.*.gate_id' => ['nullable', 'uuid'],
            'scans.*.device_info' => ['nullable', 'string', 'max:255'],
            'scans.*.photo_url' => ['nullable', 'string', 'max:500'],
            'scans.*.scanned_at' => ['nullable', 'date'],
            'scans.*.offline_captured_at' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Offline scans synced.',
            'data' => $this->passes->syncOfflineScans($event, $validated['scans'], $request->user()),
        ]);
    }

    // ===== Real-time Attendance & Report =====

    public function live(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view real-time attendance.', 403);
        }

        $validated = $request->validate([
            'gate_id' => ['nullable', 'uuid'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->passes->liveAttendance($event, $validated['gate_id'] ?? null),
        ]);
    }

    public function report(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view the attendance report.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->passes->attendanceReport($event),
        ]);
    }

    public function reportExport(Request $request, Event $event)
    {
        $this->ensureEventTenant($request, $event->tenant_id);

        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to export the attendance report.', 403);
        }

        $validated = $request->validate([
            'format' => ['nullable', Rule::in(['csv', 'xlsx', 'pdf'])],
        ]);
        $format = $validated['format'] ?? 'csv';

        if ($format === 'pdf') {
            $report = $this->passes->attendanceReport($event);
            $export = $this->passes->attendanceExportData($event);

            return response()->json([
                'status' => 'success',
                'data' => array_merge($report, [
                    'event' => ['id' => $event->id, 'name_en' => $event->name_en, 'code' => $event->code],
                    'headers' => $export['headers'],
                    'rows' => $export['rows'],
                    'generated_at' => now()->toIso8601String(),
                    'print_html' => $this->reportPrintHtml($event, $report, $export),
                ]),
            ]);
        }

        $data = $this->passes->attendanceExportData($event);
        $filename = 'event_attendance_report_'.strtolower((string) $event->code).'.'.$format;

        if ($format === 'xlsx') {
            $path = $this->sheets->buildXlsx($data['headers'], $data['rows']);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        return response($this->sheets->csvBytes($data['headers'], $data['rows']), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function reportPrintHtml(Event $event, array $report, array $export): string
    {
        $head = '';
        foreach ($export['headers'] as $header) {
            $head .= '<th>'.e($header).'</th>';
        }
        $body = '';
        foreach ($export['rows'] as $row) {
            $body .= '<tr>';
            foreach ($row as $value) {
                $body .= '<td>'.e((string) ($value ?? '-')).'</td>';
            }
            $body .= '</tr>';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Attendance Report - '.e($event->name_en).'</title>'
            .'<style>body{font-family:Arial,sans-serif;font-size:11px;color:#111827;}table{width:100%;border-collapse:collapse;margin-bottom:18px;}th,td{border:1px solid #cbd5e1;padding:5px;text-align:left;}th{background:#f1f5f9;}</style>'
            .'</head><body><h1>'.e($event->name_en).' - Attendance Report</h1>'
            .'<p>Total Registered: '.e((string) $report['total_registered']).' | Attended: '.e((string) $report['total_attended'])
            .' | No-show: '.e((string) $report['no_show_count']).' ('.e((string) $report['no_show_rate_percent']).'%)'
            .' | Attendance Rate: '.e((string) $report['attendance_rate_percent']).'%</p>'
            .'<h2>Participant Attendance</h2>'
            .'<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table></body></html>';
    }
}
