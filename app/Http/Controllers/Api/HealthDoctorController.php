<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthAppointment;
use App\Models\HealthDoctor;
use App\Models\HealthDoctorSchedule;
use App\Models\HealthVisit;
use App\Services\Health\VisitingDoctorService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 1: Visiting Doctor & Appointment Management - visiting doctor profiles (qualification, specialty, BMDC registration, chamber info), doctor visit schedule calendar with overlap check and publish/reminder notifications to staff and doctor, appointment token system with online student/parent booking and walk-in, check-in/start/complete/cancel, and doctor dashboard with previous visit history.', weight: 120)]
class HealthDoctorController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected VisitingDoctorService $doctors
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access visiting doctor management.', 403);
        }

        return null;
    }

    protected function doctorValidationRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:150'],
            'photo_url' => ['nullable', 'string'],
            'qualification' => [$required, 'string', 'max:200'],
            'specialty' => ['nullable', 'string', 'max:150'],
            'registration_number' => ['nullable', 'string', 'max:80'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string'],
            'chamber_info' => ['nullable', 'string'],
            'status' => ['sometimes', Rule::in(array_keys(HealthDoctor::STATUSES))],
            'notes' => ['nullable', 'string'],
        ];
    }

    protected function scheduleValidationRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'doctor_id' => $creating ? ['required', 'uuid'] : ['sometimes', 'uuid'],
            'visit_date' => [$required, 'date'],
            'start_time' => [$required, 'string', 'max:8'],
            'end_time' => ['nullable', 'string', 'max:8'],
            'duration_minutes' => ['nullable', 'integer', 'min:5', 'max:720'],
            'purpose' => ['sometimes', Rule::in(array_keys(HealthDoctorSchedule::PURPOSES))],
            'purpose_notes' => ['nullable', 'string'],
            'location' => ['nullable', 'string', 'max:150'],
            'max_patients' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'notes' => ['nullable', 'string'],
        ];
    }

    public function appointmentRules(): array
    {
        return [
            'schedule_id' => ['nullable', 'uuid'],
            'doctor_id' => ['nullable', 'uuid', 'required_without:schedule_id'],
            'appointment_date' => ['nullable', 'date', 'required_without:schedule_id'],
            'appointment_time' => ['nullable', 'string', 'max:8'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'patient_code' => ['nullable', 'string', 'max:50'],
            'patient_name' => ['nullable', 'string', 'max:150'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'section_name' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'string', 'max:100'],
            'booking_source' => ['nullable', Rule::in(array_keys(HealthAppointment::BOOKING_SOURCES))],
            'chief_complaint' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ];
    }

    // ===== Meta =====

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->doctors->meta(),
        ]);
    }

    // ===== Doctors =====

    public function doctorsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(HealthDoctor::STATUSES))],
            'specialty' => ['nullable', 'string', 'max:150'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->doctors->listDoctors($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function doctorsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->doctorValidationRules(true));

        try {
            $data = $this->doctors->createDoctor($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visiting doctor created.',
        ], 201);
    }

    public function doctorsShow(Request $request, string $doctor): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->doctors->showDoctor($request->user()->tenant_id, $doctor),
        ]);
    }

    public function doctorsUpdate(Request $request, string $doctor): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->doctorValidationRules(false));

        try {
            $data = $this->doctors->updateDoctor($request->user()->tenant_id, $doctor, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visiting doctor updated.',
        ]);
    }

    public function doctorsDestroy(Request $request, string $doctor): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->doctors->deleteDoctor($request->user()->tenant_id, $doctor);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visiting doctor deleted.',
        ]);
    }

    // ===== Schedules =====

    public function schedulesCalendar(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'doctor_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(array_keys(HealthDoctorSchedule::STATUSES))],
        ]);

        try {
            $data = $this->doctors->calendar($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function schedulesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'doctor_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(array_keys(HealthDoctorSchedule::STATUSES))],
            'purpose' => ['nullable', Rule::in(array_keys(HealthDoctorSchedule::PURPOSES))],
            'date' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->doctors->listSchedules($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function schedulesStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->scheduleValidationRules(true));

        try {
            $data = $this->doctors->createSchedule($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Doctor visit schedule created.',
        ], 201);
    }

    public function schedulesShow(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->doctors->showSchedule($request->user()->tenant_id, $schedule),
        ]);
    }

    public function schedulesUpdate(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->scheduleValidationRules(false));

        try {
            $data = $this->doctors->updateSchedule($request->user()->tenant_id, $schedule, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Doctor visit schedule updated.',
        ]);
    }

    public function schedulesPublish(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->doctors->publishSchedule($request->user()->tenant_id, $schedule, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Doctor visit schedule published and notifications sent.',
        ]);
    }

    public function schedulesRemind(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->doctors->remindSchedule($request->user()->tenant_id, $schedule, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Doctor schedule reminder sent.',
        ]);
    }

    public function schedulesDestroy(Request $request, string $schedule): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->doctors->deleteSchedule($request->user()->tenant_id, $schedule);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Doctor visit schedule deleted.',
        ]);
    }

    // ===== Appointments =====

    public function appointmentsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'doctor_id' => ['nullable', 'uuid'],
            'schedule_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(array_keys(HealthAppointment::STATUSES))],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'booking_source' => ['nullable', Rule::in(array_keys(HealthAppointment::BOOKING_SOURCES))],
            'appointment_date' => ['nullable', 'date'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->doctors->listAppointments($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function appointmentsStore(Request $request): JsonResponse
    {
        if (! $this->canBookAppointment($request->user())) {
            return $this->healthError('You are not allowed to book doctor appointments.', 403);
        }

        $validated = $request->validate($this->appointmentRules());

        try {
            $data = $this->doctors->bookAppointment($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Appointment booked.',
        ], 201);
    }

    public function appointmentsShow(Request $request, string $appointment): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->doctors->showAppointment($request->user()->tenant_id, $appointment),
        ]);
    }

    public function appointmentsCheckIn(Request $request, string $appointment): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->doctors->checkInAppointment($request->user()->tenant_id, $appointment, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Appointment checked in.',
        ]);
    }

    public function appointmentsStart(Request $request, string $appointment): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->doctors->startAppointment($request->user()->tenant_id, $appointment, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Appointment started.',
        ]);
    }

    public function appointmentsComplete(Request $request, string $appointment): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'visit_id' => ['nullable', 'uuid'],
            'chief_complaint' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->doctors->completeAppointment($request->user()->tenant_id, $appointment, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Appointment completed.',
        ]);
    }

    public function appointmentsCancel(Request $request, string $appointment): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->doctors->cancelAppointment($request->user()->tenant_id, $appointment, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Appointment cancelled.',
        ]);
    }

    public function doctorDashboard(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'doctor_id' => ['nullable', 'uuid'],
        ]);

        try {
            $data = $this->doctors->doctorDashboard($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }
}
