<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniBatch;
use App\Models\AlumniBatchCommunication;
use App\Models\AlumniContact;
use App\Models\AlumniLocation;
use App\Models\AlumniProfessionalProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AlumniBatchService
{
    use AlumniHelpers;

    public function __construct(
        protected AlumniProfileService $profiles
    ) {
    }

    public function meta(string $tenantId): array
    {
        return [
            'feature' => 'Alumni Batch Management',
            'name_formats' => $this->keyOptions(AlumniBatch::NAME_FORMATS),
            'communication_types' => $this->keyOptions(AlumniBatchCommunication::TYPES),
            'communication_channels' => $this->keyOptions(AlumniBatchCommunication::CHANNELS),
            'name_examples' => [
                'class_of' => 'Class of 2020',
                'batch_year' => 'Batch 2020',
                'custom' => 'Custom batch name',
            ],
            'stats' => [
                'total_batches' => AlumniBatch::where('tenant_id', $tenantId)->count(),
                'with_representative' => AlumniBatch::where('tenant_id', $tenantId)->whereNotNull('representative_alumni_id')->count(),
                'total_communications' => AlumniBatchCommunication::where('tenant_id', $tenantId)->count(),
            ],
        ];
    }

    public function index(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = $this->batchListQuery($tenantId);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where('name', 'ilike', "%{$search}%");
        }
        if (! empty($filters['graduation_year'])) {
            $query->where('graduation_year', (int) $filters['graduation_year']);
        }
        if (isset($filters['has_representative'])) {
            filter_var($filters['has_representative'], FILTER_VALIDATE_BOOLEAN)
                ? $query->whereNotNull('representative_alumni_id')
                : $query->whereNull('representative_alumni_id');
        }

        return $query->orderByDesc('graduation_year')
            ->paginate($perPage)
            ->through(fn (AlumniBatch $batch) => $this->batchPayload($batch, true));
    }

    protected function batchListQuery(string $tenantId)
    {
        return AlumniBatch::where('tenant_id', $tenantId)
            ->withCount(['alumni as total_graduates'])
            ->withCount(['alumni as active_members' => fn ($q) => $q->where('status', Alumni::STATUS_ACTIVE)])
            ->withCount(['alumni as incomplete_profiles' => fn ($q) => $q->where('profile_completion_label', Alumni::COMPLETION_INCOMPLETE)])
            ->withCount(['alumni as contact_available' => function ($q) {
                $q->whereHas('contact', function ($c) {
                    $c->where(function ($inner) {
                        $inner->whereNotNull('mobile_primary')
                            ->orWhereNotNull('email_personal')
                            ->orWhereNotNull('email_professional');
                    });
                });
            }]);
    }

    public function create(string $tenantId, array $data, User $actor): array
    {
        $year = (int) ($data['graduation_year'] ?? 0);
        if ($year < 1900 || $year > 2200) {
            $this->fail('Graduation year must be between 1900 and 2200.', 'graduation_year');
        }
        if (AlumniBatch::where('tenant_id', $tenantId)->where('graduation_year', $year)->exists()) {
            $this->fail('A batch already exists for graduation year '.$year.'.', 'graduation_year');
        }
        $format = $data['name_format'] ?? AlumniBatch::FORMAT_CLASS_OF;
        if (! array_key_exists($format, AlumniBatch::NAME_FORMATS)) {
            $this->fail('Invalid batch name format.', 'name_format');
        }
        $name = $this->resolveBatchName($year, $format, $data['name'] ?? null);

        $batch = AlumniBatch::create([
            'tenant_id' => $tenantId,
            'graduation_year' => $year,
            'name' => $name,
            'name_format' => $format,
            'description' => $data['description'] ?? null,
            'metadata' => $data['metadata'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_batch_created', 'alumni_batch', $batch->id, null, [
            'graduation_year' => $year,
            'name' => $name,
            'name_format' => $format,
        ]);

        return $this->show($tenantId, $batch->id);
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $batch = $this->findBatch($tenantId, $id);
        $old = $batch->only(['graduation_year', 'name', 'name_format', 'description']);
        $year = array_key_exists('graduation_year', $data) ? (int) $data['graduation_year'] : (int) $batch->graduation_year;
        $format = $data['name_format'] ?? $batch->name_format;
        if (! array_key_exists($format, AlumniBatch::NAME_FORMATS)) {
            $this->fail('Invalid batch name format.', 'name_format');
        }
        if ($year !== (int) $batch->graduation_year) {
            if (AlumniBatch::where('tenant_id', $tenantId)->where('graduation_year', $year)->where('id', '!=', $batch->id)->exists()) {
                $this->fail('A batch already exists for graduation year '.$year.'.', 'graduation_year');
            }
        }
        $name = $this->resolveBatchName($year, $format, $data['name'] ?? $batch->name, $format === AlumniBatch::FORMAT_CUSTOM ? null : $batch->name);
        $update = [
            'graduation_year' => $year,
            'name_format' => $format,
            'name' => $name,
            'updated_by' => $actor->id,
        ];
        if (array_key_exists('description', $data)) {
            $update['description'] = $data['description'];
        }

        DB::transaction(function () use ($batch, $update, $year, $old, $tenantId, $actor) {
            $batch->update($update);
            if ($year !== (int) $old['graduation_year']) {
                Alumni::where('tenant_id', $tenantId)->where('batch_id', $batch->id)->update(['graduation_year' => $year]);
            }
        });

        $this->alumniLogAudit($tenantId, $actor, 'alumni_batch_updated', 'alumni_batch', $batch->id, $old, $batch->fresh()->only(['graduation_year', 'name', 'name_format', 'description']));

        return $this->show($tenantId, $batch->id);
    }

    protected function resolveBatchName(int $year, string $format, ?string $customName, ?string $fallback = null): string
    {
        if ($format === AlumniBatch::FORMAT_CLASS_OF) {
            return 'Class of '.$year;
        }
        if ($format === AlumniBatch::FORMAT_BATCH_YEAR) {
            return 'Batch '.$year;
        }
        $name = trim((string) ($customName ?? $fallback ?? ''));
        if ($name === '') {
            $this->fail('A custom batch name is required for custom name format.', 'name');
        }

        return $name;
    }

    public function show(string $tenantId, string $id): array
    {
        $batch = $this->findBatch($tenantId, $id);

        return $this->stats($tenantId, $batch->id);
    }

    public function members(string $tenantId, string $id, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $batch = $this->findBatch($tenantId, $id);
        $query = Alumni::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->with(['batch:id,name,graduation_year', 'contact', 'professionalProfile']);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('alumni_id', 'ilike', "%{$search}%")
                    ->orWhere('school_student_id', 'ilike', "%{$search}%")
                    ->orWhere('full_name_en', 'ilike', "%{$search}%")
                    ->orWhere('full_name_bn', 'ilike', "%{$search}%");
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['profile_completion_label'])) {
            $query->where('profile_completion_label', $filters['profile_completion_label']);
        }

        return $query->orderBy('full_name_en')
            ->paginate($perPage)
            ->through(fn (Alumni $alumni) => $this->profiles->alumniPayload($alumni, false));
    }

    /**
     * Batch statistics: Total Graduates, Active Members, Contact Available,
     * Location Distribution, Career (industry/employment) Distribution.
     */
    public function stats(string $tenantId, string $id): array
    {
        $batch = $this->findBatch($tenantId, $id);
        $alumniQuery = Alumni::where('tenant_id', $tenantId)->where('batch_id', $batch->id);
        $totalGraduates = (clone $alumniQuery)->count();
        $activeMembers = (clone $alumniQuery)->where('status', Alumni::STATUS_ACTIVE)->count();
        $deceasedCount = (clone $alumniQuery)->where('status', Alumni::STATUS_DECEASED)->count();
        $contactAvailable = (clone $alumniQuery)->whereHas('contact', function ($q) {
            $q->where(function ($inner) {
                $inner->whereNotNull('mobile_primary')
                    ->orWhereNotNull('email_personal')
                    ->orWhereNotNull('email_professional');
            });
        })->count();
        $contactVerified = (clone $alumniQuery)->whereNotNull('contact_verified_at')->count();
        $incompleteProfiles = (clone $alumniQuery)->where('profile_completion_label', Alumni::COMPLETION_INCOMPLETE)->count();

        $locationRows = AlumniLocation::query()
            ->join('alumni', 'alumni.id', '=', 'alumni_locations.alumni_id')
            ->where('alumni.tenant_id', $tenantId)
            ->where('alumni.batch_id', $batch->id)
            ->where('alumni_locations.location_type', AlumniLocation::TYPE_RESIDENCE)
            ->whereNotNull('alumni_locations.country')
            ->where('alumni_locations.country', '!=', '')
            ->select('alumni_locations.country as label')
            ->selectRaw('COUNT(DISTINCT alumni_locations.alumni_id) as total')
            ->groupBy('alumni_locations.country')
            ->orderByDesc('total')
            ->get();
        $locationDistribution = $locationRows->map(fn ($row) => [
            'country' => $row->label,
            'total' => (int) $row->total,
            'percentage' => $totalGraduates > 0 ? round((int) $row->total / $totalGraduates * 100, 2) : 0,
        ])->values()->all();

        $industryRows = AlumniProfessionalProfile::query()
            ->join('alumni', 'alumni.id', '=', 'alumni_professional_profiles.alumni_id')
            ->where('alumni.tenant_id', $tenantId)
            ->where('alumni.batch_id', $batch->id)
            ->whereNotNull('alumni_professional_profiles.industry')
            ->select('alumni_professional_profiles.industry as label')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('alumni_professional_profiles.industry')
            ->orderByDesc('total')
            ->get();
        $industryDistribution = $industryRows->map(fn ($row) => [
            'industry' => $row->label,
            'label' => AlumniProfessionalProfile::INDUSTRIES[$row->label] ?? $row->label,
            'total' => (int) $row->total,
            'percentage' => $totalGraduates > 0 ? round((int) $row->total / $totalGraduates * 100, 2) : 0,
        ])->values()->all();

        $employmentRows = AlumniProfessionalProfile::query()
            ->join('alumni', 'alumni.id', '=', 'alumni_professional_profiles.alumni_id')
            ->where('alumni.tenant_id', $tenantId)
            ->where('alumni.batch_id', $batch->id)
            ->whereNotNull('alumni_professional_profiles.employment_status')
            ->select('alumni_professional_profiles.employment_status as label')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('alumni_professional_profiles.employment_status')
            ->orderByDesc('total')
            ->get();
        $employmentDistribution = $employmentRows->map(fn ($row) => [
            'employment_status' => $row->label,
            'label' => AlumniProfessionalProfile::EMPLOYMENT_STATUSES[$row->label] ?? $row->label,
            'total' => (int) $row->total,
            'percentage' => $totalGraduates > 0 ? round((int) $row->total / $totalGraduates * 100, 2) : 0,
        ])->values()->all();

        $payload = $this->batchPayload($batch, false);

        return $payload + [
            'batch' => $payload,
            'total_graduates' => $totalGraduates,
            'batch_size' => $totalGraduates,
            'active_members' => $activeMembers,
            'contact_available' => $contactAvailable,
            'contact_verified' => $contactVerified,
            'contact_unavailable' => max(0, $totalGraduates - $contactAvailable),
            'deceased_members' => $deceasedCount,
            'incomplete_profiles' => $incompleteProfiles,
            'location_distribution' => $locationDistribution,
            'career_distribution' => $industryDistribution,
            'industry_distribution' => $industryDistribution,
            'employment_distribution' => $employmentDistribution,
        ];
    }

    public function assignRepresentative(string $tenantId, string $id, array $data, User $actor): array
    {
        $batch = $this->findBatch($tenantId, $id);
        $alumni = $this->findAlumni($tenantId, $data['alumni_id']);
        if ($alumni->batch_id !== $batch->id) {
            $this->fail('Representative must belong to this batch.', 'alumni_id');
        }
        $contact = AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();

        $old = $batch->only(['representative_alumni_id', 'representative_name', 'representative_mobile', 'representative_email', 'representative_assigned_at']);
        $batch->update([
            'representative_alumni_id' => $alumni->id,
            'representative_name' => $data['representative_name'] ?? $alumni->full_name_en,
            'representative_mobile' => $data['representative_mobile'] ?? $contact?->mobile_primary,
            'representative_email' => $data['representative_email'] ?? ($contact?->email_personal ?: $contact?->email_professional),
            'representative_assigned_at' => now(),
            'updated_by' => $actor->id,
        ]);

        $new = $batch->fresh()->only(['representative_alumni_id', 'representative_name', 'representative_mobile', 'representative_email', 'representative_assigned_at']);
        $this->recordHistory($alumni, 'batch', $old, $new, $actor, 'admin', 'Assigned as batch representative for '.$batch->name.'.', true);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_batch_representative_assigned', 'alumni_batch', $batch->id, $old, $new);

        return $this->show($tenantId, $batch->id);
    }

    public function communicationIndex(string $tenantId, string $id, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $batch = $this->findBatch($tenantId, $id);
        $query = AlumniBatchCommunication::where('tenant_id', $tenantId)->where('batch_id', $batch->id);
        if (! empty($filters['communication_type'])) {
            $query->where('communication_type', $filters['communication_type']);
        }
        if (! empty($filters['channel'])) {
            $query->where('channel', $filters['channel']);
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniBatchCommunication $communication) => $this->communicationPayload($communication));
    }

    public function sendCommunication(string $tenantId, string $batchId, array $data, User $actor): array
    {
        $batch = $this->findBatch($tenantId, $batchId);
        $type = $data['communication_type'] ?? AlumniBatchCommunication::TYPE_GROUP_MESSAGE;
        if (! array_key_exists($type, AlumniBatchCommunication::TYPES)) {
            $this->fail('Invalid communication type.', 'communication_type');
        }
        $channel = $data['channel'] ?? AlumniBatchCommunication::CHANNEL_EMAIL;
        if (! array_key_exists($channel, AlumniBatchCommunication::CHANNELS)) {
            $this->fail('Invalid communication channel.', 'channel');
        }
        $subject = $data['subject'] ?? null;
        $message = (string) ($data['message'] ?? '');
        if (trim($message) === '') {
            $this->fail('Message is required.', 'message');
        }

        $tenant = Tenant::find($tenantId);
        $schoolName = $tenant?->name ?? config('app.name');
        $recipientCount = 0;
        $sentCount = 0;
        $failedCount = 0;

        Alumni::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->where('status', '!=', Alumni::STATUS_DECEASED)
            ->orderBy('full_name_en')
            ->chunkById(100, function ($alumniList) use ($tenantId, $batch, $type, $channel, $subject, $message, $schoolName, &$recipientCount, &$sentCount, &$failedCount) {
                foreach ($alumniList as $alumni) {
                    $contact = AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
                    $email = $contact?->email_personal ?: $contact?->email_professional;
                    $mobile = $contact?->mobile_primary;
                    $targetEmail = $channel === AlumniBatchCommunication::CHANNEL_EMAIL ? $email : null;
                    $targetMobile = $channel === AlumniBatchCommunication::CHANNEL_SMS ? $mobile : null;

                    $hasContact = match ($channel) {
                        AlumniBatchCommunication::CHANNEL_EMAIL => filled($email),
                        AlumniBatchCommunication::CHANNEL_SMS => filled($mobile),
                        default => filled($email) || filled($mobile),
                    };
                    if (! $hasContact) {
                        continue;
                    }
                    $recipientCount++;
                    $variables = [
                        'alumni_name' => $alumni->full_name_en,
                        'alumni_id' => $alumni->alumni_id,
                        'batch_name' => $batch->name,
                        'batch_year' => (string) $batch->graduation_year,
                        'communication_type' => AlumniBatchCommunication::TYPES[$type] ?? $type,
                        'subject' => (string) ($subject ?? ''),
                        'message' => $message,
                        'school_name' => $schoolName,
                        'date' => now()->toDateString(),
                    ];

                    if ($channel === AlumniBatchCommunication::CHANNEL_LETTER) {
                        $sentCount++;
                        continue;
                    }

                    $dispatchChannel = $channel === AlumniBatchCommunication::CHANNEL_PUSH ? 'push' : $channel;
                    $ok = $this->sendAlumniNotification(
                        $tenantId,
                        'alumni.batch_message',
                        $dispatchChannel,
                        $variables,
                        $targetEmail ?: $email,
                        $targetMobile ?: $mobile
                    );
                    if ($ok) {
                        $sentCount++;
                    } else {
                        $failedCount++;
                    }
                }
            });

        $communication = AlumniBatchCommunication::create([
            'tenant_id' => $tenantId,
            'batch_id' => $batch->id,
            'communication_type' => $type,
            'channel' => $channel,
            'subject' => $subject,
            'message' => $message,
            'recipient_count' => $recipientCount,
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'status' => $sentCount > 0 ? AlumniBatchCommunication::STATUS_SENT : AlumniBatchCommunication::STATUS_FAILED,
            'sent_at' => now(),
            'created_by' => $actor->id,
            'metadata' => ['sent_by' => $actor->id],
        ]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_batch_communication_sent', 'alumni_batch', $batch->id, null, [
            'communication_id' => $communication->id,
            'communication_type' => $type,
            'channel' => $channel,
            'recipient_count' => $recipientCount,
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
        ]);

        try {
            app(NotificationEngine::class)->trigger($tenantId, 'alumni.batch_message_sent', [
                'batch_name' => $batch->name,
                'batch_year' => (string) $batch->graduation_year,
                'communication_type' => AlumniBatchCommunication::TYPES[$type] ?? $type,
                'channel' => $channel,
                'recipient_count' => (string) $recipientCount,
                'sent_count' => (string) $sentCount,
                'failed_count' => (string) $failedCount,
                'message' => 'Batch communication sent to '.$batch->name.'.',
            ]);
        } catch (\Throwable) {
            // Notification failure must not affect batch communication.
        }

        $payload = $this->communicationPayload($communication);
        if ($channel === AlumniBatchCommunication::CHANNEL_LETTER) {
            $payload['print_html'] = $this->communicationPrintHtml($tenantId, $batch->id, $communication->id);
        }

        return $payload;
    }

    public function communicationPrint(string $tenantId, string $batchId, string $communicationId): array
    {
        $batch = $this->findBatch($tenantId, $batchId);
        if (! \Illuminate\Support\Str::isUuid($communicationId)) {
            abort(404);
        }
        $communication = AlumniBatchCommunication::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->find($communicationId);
        if (! $communication) {
            abort(404);
        }

        return $this->communicationPayload($communication) + [
            'print_html' => $this->communicationPrintHtml($tenantId, $batch->id, $communication->id),
        ];
    }

    protected function communicationPrintHtml(string $tenantId, string $batchId, string $communicationId): string
    {
        $batch = $this->findBatch($tenantId, $batchId);
        $communication = AlumniBatchCommunication::where('tenant_id', $tenantId)->where('batch_id', $batch->id)->find($communicationId);
        if (! $communication) {
            abort(404);
        }
        $title = e($communication->subject ?: ($batch->name.' — '.(AlumniBatchCommunication::TYPES[$communication->communication_type] ?? 'Communication')));
        $body = nl2br(e($communication->message));
        $batchName = e($batch->name);

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$title.'</title>'
            .'<style>body{font-family:Arial,sans-serif;margin:24px;color:#111}h1{font-size:18px}pre{white-space:pre-wrap}</style>'
            .'</head><body><h1>'.$title.'</h1><p><strong>Batch:</strong> '.$batchName.'</p>'
            .'<p><strong>Type:</strong> '.e(AlumniBatchCommunication::TYPES[$communication->communication_type] ?? $communication->communication_type).'</p>'
            .'<div>'.$body.'</div></body></html>';
    }

    public function batchPayload(AlumniBatch $batch, bool $withCounts = true): array
    {
        $payload = [
            'id' => $batch->id,
            'tenant_id' => $batch->tenant_id,
            'graduation_year' => (int) $batch->graduation_year,
            'name' => $batch->name,
            'name_format' => $batch->name_format,
            'name_format_label' => AlumniBatch::NAME_FORMATS[$batch->name_format] ?? $batch->name_format,
            'description' => $batch->description,
            'representative_alumni_id' => $batch->representative_alumni_id,
            'representative_name' => $batch->representative_name,
            'representative_mobile' => $batch->representative_mobile,
            'representative_email' => $batch->representative_email,
            'representative_assigned_at' => $batch->representative_assigned_at?->toIso8601String(),
            'has_representative' => $batch->representative_alumni_id !== null,
            'metadata' => $batch->metadata,
            'created_at' => $batch->created_at?->toIso8601String(),
            'updated_at' => $batch->updated_at?->toIso8601String(),
        ];
        if ($withCounts) {
            $payload['total_graduates'] = (int) ($batch->total_graduates ?? $batch->alumni()->count());
            $payload['batch_size'] = $payload['total_graduates'];
            $payload['active_members'] = (int) ($batch->active_members ?? 0);
            $payload['contact_available'] = (int) ($batch->contact_available ?? 0);
            $payload['incomplete_profiles'] = (int) ($batch->incomplete_profiles ?? 0);
        }

        return $payload;
    }

    public function communicationPayload(AlumniBatchCommunication $communication): array
    {
        return [
            'id' => $communication->id,
            'batch_id' => $communication->batch_id,
            'communication_type' => $communication->communication_type,
            'communication_type_label' => AlumniBatchCommunication::TYPES[$communication->communication_type] ?? $communication->communication_type,
            'channel' => $communication->channel,
            'channel_label' => AlumniBatchCommunication::CHANNELS[$communication->channel] ?? $communication->channel,
            'subject' => $communication->subject,
            'message' => $communication->message,
            'recipient_count' => (int) $communication->recipient_count,
            'sent_count' => (int) $communication->sent_count,
            'failed_count' => (int) $communication->failed_count,
            'status' => $communication->status,
            'sent_at' => $communication->sent_at?->toIso8601String(),
            'created_by' => $communication->created_by,
            'created_at' => $communication->created_at?->toIso8601String(),
        ];
    }
}
