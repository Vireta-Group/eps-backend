<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Models\AlumniBatch;
use App\Models\AlumniBatchCommunication;
use App\Services\Alumni\AlumniBatchService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Alumni Management', description: 'Module 19 Phase 1: Alumni Batch Management - batches by graduation year, representatives, member lists, batch statistics and group communications (message/newsletter/reunion).', weight: 145)]
class AlumniBatchController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniBatchService $batches
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->batches->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->batches->index(
            $request->user()->tenant_id,
            $request->only(['search', 'graduation_year', 'has_representative']),
            $this->perPage($request)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'graduation_year' => ['required', 'integer', 'between:1900,2200'],
            'name_format' => ['sometimes', Rule::in(array_keys(AlumniBatch::NAME_FORMATS))],
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ]);

        return $this->attempt(fn () => $this->batches->create(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Alumni batch created successfully.');
    }

    public function show(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->batches->show($request->user()->tenant_id, $batch));
    }

    public function update(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'graduation_year' => ['sometimes', 'required', 'integer', 'between:1900,2200'],
            'name_format' => ['sometimes', Rule::in(array_keys(AlumniBatch::NAME_FORMATS))],
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ]);

        return $this->attempt(fn () => $this->batches->update(
            $request->user()->tenant_id,
            $batch,
            $validated,
            $request->user()
        ));
    }

    public function members(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->batches->members(
            $request->user()->tenant_id,
            $batch,
            $request->only(['search', 'status', 'profile_completion_label']),
            $this->perPage($request)
        ));
    }

    public function stats(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->batches->stats($request->user()->tenant_id, $batch));
    }

    public function assignRepresentative(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'alumni_id' => ['required', 'uuid'],
            'representative_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'representative_mobile' => ['sometimes', 'nullable', 'string', 'max:50'],
            'representative_email' => ['sometimes', 'nullable', 'email', 'max:150'],
        ]);

        return $this->attempt(fn () => $this->batches->assignRepresentative(
            $request->user()->tenant_id,
            $batch,
            $validated,
            $request->user()
        ), 'Batch representative assigned successfully.');
    }

    public function communications(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->batches->communicationIndex(
            $request->user()->tenant_id,
            $batch,
            $request->only(['communication_type', 'channel']),
            $this->perPage($request)
        ));
    }

    public function sendCommunication(Request $request, string $batch): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'communication_type' => ['required', Rule::in(array_keys(AlumniBatchCommunication::TYPES))],
            'channel' => ['required', Rule::in(array_keys(AlumniBatchCommunication::CHANNELS))],
            'subject' => ['sometimes', 'nullable', 'string', 'max:250'],
            'message' => ['required', 'string'],
        ]);

        return $this->attempt(fn () => $this->batches->sendCommunication(
            $request->user()->tenant_id,
            $batch,
            $validated,
            $request->user()
        ), 'Batch communication sent.');
    }

    public function communicationPrint(Request $request, string $batch, string $communication): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->batches->communicationPrint(
            $request->user()->tenant_id,
            $batch,
            $communication
        ));
    }
}
