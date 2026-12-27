<?php

namespace App\Services\Certificate;

use App\Models\CertificateIssuance;
use App\Models\CertificatePortfolio;
use App\Models\CertificatePortfolioItem;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateAnalyticsHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CertificatePortfolioService
{
    use CertificateAnalyticsHelpers;

    protected const ISSUED_STATUSES = ['issued', 'revoked'];

    public function meta(string $tenantId): array
    {
        return [
            'holder_types' => collect(CertificatePortfolio::HOLDER_TYPES)->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'stats' => [
                'total_portfolios' => CertificatePortfolio::where('tenant_id', $tenantId)->count(),
                'public_portfolios' => CertificatePortfolio::where('tenant_id', $tenantId)->where('public_enabled', true)->count(),
                'private_portfolios' => CertificatePortfolio::where('tenant_id', $tenantId)->where('private_enabled', true)->count(),
                'active_portfolios' => CertificatePortfolio::where('tenant_id', $tenantId)->where('is_active', true)->count(),
            ],
            'features' => [
                'public_link' => 'Anyone with the link can view the portfolio when public sharing is enabled.',
                'private_link' => 'Password protected private link for restricted sharing.',
                'pdf_export' => 'Print-ready portfolio PDF (HTML print document).',
                'linkedin_share' => 'LinkedIn share URL generated from the public portfolio link.',
                'professional_url' => 'Professional portfolio URL using holder code (student/employee id) or portfolio slug.',
            ],
            'max_password_length' => 128,
        ];
    }

    public function portfoliosIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificatePortfolio::where('tenant_id', $tenantId)->withCount('items');
        if (! empty($filters['holder_type'])) {
            $query->where('holder_type', (string) $filters['holder_type']);
        }
        if (isset($filters['public_enabled']) && $filters['public_enabled'] !== '' && $filters['public_enabled'] !== null) {
            $value = filter_var($filters['public_enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($value !== null) {
                $query->where('public_enabled', $value);
            }
        }
        if (isset($filters['private_enabled']) && $filters['private_enabled'] !== '' && $filters['private_enabled'] !== null) {
            $value = filter_var($filters['private_enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($value !== null) {
                $query->where('private_enabled', $value);
            }
        }
        if (isset($filters['is_active']) && $filters['is_active'] !== '' && $filters['is_active'] !== null) {
            $value = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($value !== null) {
                $query->where('is_active', $value);
            }
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $pattern = '%'.$search.'%';
            $query->where(function ($where) use ($pattern) {
                $where->where('holder_name', 'ilike', $pattern)
                    ->orWhere('holder_name_bn', 'ilike', $pattern)
                    ->orWhere('holder_code', 'ilike', $pattern)
                    ->orWhere('holder_email', 'ilike', $pattern)
                    ->orWhere('holder_department', 'ilike', $pattern)
                    ->orWhere('holder_designation', 'ilike', $pattern)
                    ->orWhere('slug', 'ilike', $pattern);
            });
        }
        if (! empty($filters['class_name'])) {
            $query->where('holder_class', 'ilike', '%'.trim((string) $filters['class_name']).'%');
        }

        $paginator = $query->orderByDesc('updated_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (CertificatePortfolio $portfolio) => $this->portfolioPayload($portfolio, false));

        return $paginator;
    }

    public function findPortfolio(string $tenantId, string $id): CertificatePortfolio
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $portfolio = CertificatePortfolio::where('tenant_id', $tenantId)->find($id);
        if (! $portfolio) {
            abort(404);
        }

        return $portfolio;
    }

    public function linksFor(CertificatePortfolio $portfolio): array
    {
        $identifier = $portfolio->slug ?: ($portfolio->holder_code ?: $portfolio->id);
        $professionalIdentifier = $portfolio->holder_code ?: $identifier;
        $publicUrl = url('/api/v1/portfolio/'.rawurlencode((string) $identifier));
        $professionalUrl = url('/api/v1/portfolio/'.rawurlencode((string) $professionalIdentifier));
        $privateUrl = $portfolio->private_enabled && $portfolio->private_token
            ? url('/api/v1/portfolio/private/'.rawurlencode((string) $portfolio->private_token))
            : null;
        $linkedinUrl = $portfolio->public_enabled
            ? 'https://www.linkedin.com/sharing/share-offsite/?url='.rawurlencode($publicUrl)
            : null;

        return [
            'public_url' => $portfolio->public_enabled ? $publicUrl : null,
            'public_url_available' => $publicUrl,
            'professional_url' => $professionalUrl,
            'private_url' => $privateUrl,
            'linkedin_share_url' => $linkedinUrl,
            'public_enabled' => (bool) $portfolio->public_enabled,
            'private_enabled' => (bool) $portfolio->private_enabled,
            'portfolio_slug' => $portfolio->slug,
            'holder_code' => $portfolio->holder_code,
        ];
    }

    public function portfolioPayload(CertificatePortfolio $portfolio, bool $withItems = true): array
    {
        if ($withItems) {
            $portfolio->loadMissing(['items.issuance.certificateType:id,name,code']);
        }

        $data = [
            'id' => $portfolio->id,
            'tenant_id' => $portfolio->tenant_id,
            'holder_type' => $portfolio->holder_type,
            'holder_type_label' => CertificatePortfolio::HOLDER_TYPES[$portfolio->holder_type] ?? $portfolio->holder_type,
            'holder_id' => $portfolio->holder_id,
            'holder_code' => $portfolio->holder_code,
            'holder_name' => $portfolio->holder_name,
            'holder_name_bn' => $portfolio->holder_name_bn,
            'holder_email' => $portfolio->holder_email,
            'holder_phone' => $portfolio->holder_phone,
            'holder_photo_url' => $portfolio->holder_photo_url,
            'holder_class' => $portfolio->holder_class,
            'holder_section' => $portfolio->holder_section,
            'holder_department' => $portfolio->holder_department,
            'holder_designation' => $portfolio->holder_designation,
            'headline' => $portfolio->headline,
            'bio' => $portfolio->bio,
            'slug' => $portfolio->slug,
            'is_active' => (bool) $portfolio->is_active,
            'public_enabled' => (bool) $portfolio->public_enabled,
            'public_enabled_at' => $portfolio->public_enabled_at?->toIso8601String(),
            'private_enabled' => (bool) $portfolio->private_enabled,
            'has_password' => ! empty($portfolio->password_hash),
            'password_updated_at' => $portfolio->password_updated_at?->toIso8601String(),
            'links' => $this->linksFor($portfolio),
            'settings' => $portfolio->settings ?? [],
            'last_synced_at' => $portfolio->last_synced_at?->toIso8601String(),
            'pdf_last_generated_at' => $portfolio->pdf_last_generated_at?->toIso8601String(),
            'items_count' => $withItems ? $portfolio->items->count() : (int) ($portfolio->items_count ?? $portfolio->items()->count()),
            'created_at' => $portfolio->created_at?->toIso8601String(),
            'updated_at' => $portfolio->updated_at?->toIso8601String(),
        ];

        if ($withItems) {
            $data['items'] = $portfolio->items
                ->map(fn (CertificatePortfolioItem $item) => $this->itemPayload($item))
                ->values()
                ->all();
        }

        return $data;
    }

    public function itemPayload(CertificatePortfolioItem $item): array
    {
        $item->loadMissing(['issuance.certificateType:id,name,code']);
        $issuance = $item->issuance;
        $status = $issuance ? $this->analyticsVerificationStatus($issuance) : [
            'code' => 'unavailable',
            'label' => 'Unavailable',
            'valid' => false,
            'color' => 'secondary',
        ];
        $typeName = $issuance?->certificateType?->name ?: ($item->metadata['certificate_type_name'] ?? 'Certificate');
        $title = $item->title_override ?: $typeName;
        $thumbnail = $item->thumbnail_url ?: $this->thumbnailDataUri([
            'title' => $title,
            'holder_name' => $issuance?->recipient_name,
            'certificate_number' => $issuance?->certificate_number,
            'issue_date' => $issuance?->issue_date?->format('Y-m-d'),
            'status_label' => $status['label'],
        ]);

        return [
            'id' => $item->id,
            'portfolio_id' => $item->portfolio_id,
            'certificate_issuance_id' => $item->certificate_issuance_id,
            'certificate_number' => $issuance?->certificate_number,
            'certificate_type_id' => $issuance?->certificate_type_id,
            'certificate_type' => $issuance?->certificateType ? [
                'id' => $issuance->certificateType->id,
                'name' => $issuance->certificateType->name,
                'code' => $issuance->certificateType->code,
            ] : null,
            'title' => $title,
            'display_order' => (int) $item->display_order,
            'is_visible' => (bool) $item->is_visible,
            'is_featured' => (bool) $item->is_featured,
            'issue_date' => $issuance?->issue_date?->format('Y-m-d'),
            'expiry_date' => $issuance?->expiry_date?->format('Y-m-d'),
            'verification_status' => $status,
            'verify_url' => $issuance?->verify_url ?: ($issuance?->certificate_number ? url('/api/v1/certificates/verify/'.rawurlencode($issuance->certificate_number)) : null),
            'thumbnail_url' => $thumbnail,
            'thumbnail_data_uri' => $thumbnail,
            'notes' => $item->notes,
            'metadata' => $item->metadata ?? [],
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    public function thumbnailDataUri(array $data): string
    {
        $title = $this->analyticsEscape($data['title'] ?? 'Certificate');
        $name = $this->analyticsEscape($data['holder_name'] ?? '');
        $number = $this->analyticsEscape($data['certificate_number'] ?? '');
        $date = $this->analyticsEscape($data['issue_date'] ?? '');
        $status = $this->analyticsEscape($data['status_label'] ?? '');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="360" height="240" viewBox="0 0 360 240">'
            .'<rect width="360" height="240" fill="#f8fafc"/>'
            .'<rect x="10" y="10" width="340" height="220" rx="8" fill="#ffffff" stroke="#1d4ed8" stroke-width="3"/>'
            .'<rect x="22" y="22" width="316" height="42" rx="4" fill="#1d4ed8"/>'
            .'<text x="180" y="49" text-anchor="middle" font-family="Arial, sans-serif" font-size="15" font-weight="bold" fill="#ffffff">'.Str::limit($title, 36, '...').'</text>'
            .'<text x="180" y="105" text-anchor="middle" font-family="Arial, sans-serif" font-size="14" fill="#111827">'.Str::limit($name, 40, '...').'</text>'
            .'<text x="180" y="133" text-anchor="middle" font-family="Arial, sans-serif" font-size="11" fill="#475569">'.Str::limit($number, 42, '...').'</text>'
            .'<text x="180" y="158" text-anchor="middle" font-family="Arial, sans-serif" font-size="11" fill="#475569">Issue: '.$date.'</text>'
            .'<rect x="130" y="176" width="100" height="22" rx="11" fill="#dcfce7"/>'
            .'<text x="180" y="191" text-anchor="middle" font-family="Arial, sans-serif" font-size="10" font-weight="bold" fill="#166534">'.$status.'</text>'
            .'<circle cx="180" cy="212" r="8" fill="none" stroke="#1d4ed8" stroke-width="2"/>'
            .'<text x="180" y="216" text-anchor="middle" font-family="Arial, sans-serif" font-size="8" fill="#1d4ed8">C</text>'
            .'</svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    // ===== Holder Resolution, Provisioning & Sync =====

    public function resolveHolder(string $tenantId, string $holderType, string $identifier): array
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            $this->fail('holder_id', 'Holder identifier is required.');
        }
        if (! array_key_exists($holderType, CertificatePortfolio::HOLDER_TYPES)) {
            $this->fail('holder_type', 'Please select a valid portfolio holder type.');
        }

        if ($holderType === 'student') {
            $student = Student::where('tenant_id', $tenantId)
                ->where(function ($where) use ($identifier) {
                    if (Str::isUuid($identifier)) {
                        $where->where('id', $identifier)->orWhere('student_id', $identifier);
                    } else {
                        $where->where('student_id', $identifier);
                    }
                })
                ->with(['currentAcademic.schoolClass', 'currentAcademic.schoolSection'])
                ->first();
            if (! $student) {
                $this->fail('holder_id', 'Student not found in this school.');
            }
            $academic = $student->currentAcademic;

            return [
                'holder_type' => 'student',
                'holder_id' => $student->id,
                'holder_code' => $student->student_id,
                'holder_name' => $student->name_en ?: ($student->name_bn ?: $student->student_id),
                'holder_name_bn' => $student->name_bn,
                'holder_email' => $student->email,
                'holder_phone' => $student->mobile,
                'holder_photo_url' => $student->photo_url,
                'holder_class' => $academic?->schoolClass?->class_name,
                'holder_section' => $academic?->schoolSection?->section_name,
                'holder_department' => null,
                'holder_designation' => null,
            ];
        }

        $employee = null;
        $teacher = null;
        if (Str::isUuid($identifier)) {
            $employee = Employee::where('tenant_id', $tenantId)
                ->where(function ($where) use ($identifier) {
                    $where->where('id', $identifier)->orWhere('user_id', $identifier);
                })
                ->first();
            if (! $employee) {
                $teacher = Teacher::where('tenant_id', $tenantId)
                    ->where(function ($where) use ($identifier) {
                        $where->where('id', $identifier)->orWhere('user_id', $identifier);
                    })
                    ->first();
            }
        } else {
            $employee = Employee::where('tenant_id', $tenantId)->where('employee_id', $identifier)->first();
            if (! $employee) {
                $teacher = Teacher::where('tenant_id', $tenantId)->where('employee_id', $identifier)->first();
            }
        }
        $staff = $employee ?: $teacher;
        if (! $staff) {
            $this->fail('holder_id', 'Staff member not found in this school.');
        }
        $staff->loadMissing('user');
        $user = $staff->user;
        $departmentName = null;
        if ($employee && $employee->department_id) {
            $department = Department::where('tenant_id', $tenantId)->find($employee->department_id);
            $departmentName = $department?->name_en ?: $department?->name_bn;
        } elseif ($teacher) {
            $departmentName = $teacher->department;
        }
        $name = $user?->name_en ?: ($user?->name_bn ?: ($staff->employee_id ?: 'Staff Member'));

        return [
            'holder_type' => 'staff',
            'holder_id' => $staff->id,
            'holder_code' => $staff->employee_id,
            'holder_name' => $name,
            'holder_name_bn' => $user?->name_bn,
            'holder_email' => $user?->email,
            'holder_phone' => $user?->phone,
            'holder_photo_url' => $user?->profile_photo_url,
            'holder_class' => null,
            'holder_section' => null,
            'holder_department' => $departmentName,
            'holder_designation' => $staff->designation,
        ];
    }

    protected function uniqueSlug(string $tenantId, string $base, ?string $ignoreId = null): string
    {
        $slug = Str::slug($base);
        if ($slug === '') {
            $slug = 'portfolio';
        }
        $slug = Str::limit($slug, 140, '');
        $candidate = $slug;
        $counter = 2;
        while (CertificatePortfolio::where('tenant_id', $tenantId)
            ->where('slug', $candidate)
            ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
            ->exists()) {
            $candidate = Str::limit($slug, 130, '').'-'.$counter;
            $counter++;
        }

        return $candidate;
    }

    public function provisionPortfolio(
        string $tenantId,
        string $holderType,
        string $holderIdentifier,
        ?User $actor = null,
        array $overrides = [],
        bool $audit = true,
        ?array &$stats = null
    ): CertificatePortfolio {
        $holder = $this->resolveHolder($tenantId, $holderType, $holderIdentifier);
        $existing = CertificatePortfolio::where('tenant_id', $tenantId)
            ->where('holder_type', $holder['holder_type'])
            ->where('holder_id', $holder['holder_id'])
            ->first();
        $created = $existing === null;
        $portfolio = $existing ?: new CertificatePortfolio([
            'tenant_id' => $tenantId,
            'holder_type' => $holder['holder_type'],
            'holder_id' => $holder['holder_id'],
            'is_active' => true,
            'slug' => $this->uniqueSlug($tenantId, ($holder['holder_code'] ?: $holder['holder_name']).'-'.($holder['holder_type'] === 'student' ? 'student' : 'staff')),
            'created_by' => $actor?->id,
        ]);

        $snapshot = $holder;
        unset($snapshot['holder_type'], $snapshot['holder_id']);
        $updates = array_merge($snapshot, [
            'updated_by' => $actor?->id,
            'last_synced_at' => now(),
        ]);
        if (! $portfolio->exists) {
            $portfolio->fill($updates);
            $portfolio->save();
        } else {
            $portfolio->update($updates);
        }

        $overrides = array_intersect_key($overrides, array_flip(['headline', 'bio', 'slug', 'settings', 'is_active']));
        if (isset($overrides['slug']) && trim((string) $overrides['slug']) !== '' && $overrides['slug'] !== $portfolio->slug) {
            $overrides['slug'] = $this->uniqueSlug($tenantId, (string) $overrides['slug'], $portfolio->id);
        } else {
            unset($overrides['slug']);
        }
        if ($overrides !== []) {
            $portfolio->update($overrides);
        }
        $stats = $this->syncPortfolioItems($portfolio);
        $portfolio->refresh()->load('items');
        if ($audit) {
            if ($created) {
                $this->certificateLogAudit($tenantId, $actor, 'portfolio_created', 'certificate_portfolio', $portfolio->id, null, [
                    'holder_type' => $portfolio->holder_type,
                    'holder_code' => $portfolio->holder_code,
                    'holder_name' => $portfolio->holder_name,
                    'slug' => $portfolio->slug,
                    'items_count' => $stats['total'],
                    'reason' => 'Digital portfolio created and synced from issued certificates.',
                ]);
            } else {
                $this->certificateLogAudit($tenantId, $actor, 'portfolio_synced', 'certificate_portfolio', $portfolio->id, null, [
                    'holder_type' => $portfolio->holder_type,
                    'holder_code' => $portfolio->holder_code,
                    'holder_name' => $portfolio->holder_name,
                    'items_count' => $stats['total'],
                    'items_added' => $stats['added'],
                    'items_removed' => $stats['removed'],
                    'reason' => 'Portfolio synced from issued certificates.',
                ]);
            }
        }

        return $portfolio;
    }

    public function syncPortfolioItems(CertificatePortfolio $portfolio): array
    {
        $issuances = CertificateIssuance::where('tenant_id', $portfolio->tenant_id)
            ->whereIn('status', self::ISSUED_STATUSES)
            ->where('recipient_type', $portfolio->holder_type)
            ->where(function ($where) use ($portfolio) {
                $has = false;
                if ($portfolio->holder_id) {
                    $where->where('recipient_id', $portfolio->holder_id);
                    $has = true;
                }
                if ($portfolio->holder_code) {
                    $has ? $where->orWhere('recipient_code', $portfolio->holder_code) : $where->where('recipient_code', $portfolio->holder_code);
                }
                if (! $has) {
                    $where->whereRaw('1 = 0');
                }
            })
            ->with(['certificateType:id,name,code'])
            ->orderByDesc('issue_date')
            ->orderByDesc('issued_at')
            ->get();

        $existingItems = CertificatePortfolioItem::where('tenant_id', $portfolio->tenant_id)
            ->where('portfolio_id', $portfolio->id)
            ->get()
            ->keyBy('certificate_issuance_id');
        $maxOrder = (int) $existingItems->max('display_order');
        $added = 0;
        $updated = 0;
        $activeIssuanceIds = [];
        foreach ($issuances as $issuance) {
            $activeIssuanceIds[] = $issuance->id;
            /** @var CertificatePortfolioItem|null $item */
            $item = $existingItems->get($issuance->id);
            $isNew = $item === null;
            if ($isNew) {
                $item = new CertificatePortfolioItem([
                    'tenant_id' => $portfolio->tenant_id,
                    'portfolio_id' => $portfolio->id,
                    'certificate_issuance_id' => $issuance->id,
                    'display_order' => ++$maxOrder,
                    'is_visible' => true,
                    'is_featured' => false,
                ]);
                $added++;
            } else {
                $updated++;
            }
            $verification = $this->analyticsVerificationStatus($issuance);
            $metadata = is_array($item->metadata) ? $item->metadata : [];
            $metadata['certificate_snapshot'] = [
                'certificate_number' => $issuance->certificate_number,
                'certificate_type_id' => $issuance->certificate_type_id,
                'certificate_type_name' => $issuance->certificateType?->name,
                'certificate_type_code' => $issuance->certificateType?->code,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'expiry_date' => $issuance->expiry_date?->format('Y-m-d'),
                'recipient_name' => $issuance->recipient_name,
                'status' => $issuance->status,
                'verification_status' => $verification,
                'verify_url' => $issuance->verify_url,
            ];
            $item->metadata = $metadata;
            $item->save();
        }

        $staleIds = $existingItems->keys()->diff($activeIssuanceIds)->values()->all();
        $removed = 0;
        if ($staleIds !== []) {
            $removed = CertificatePortfolioItem::where('tenant_id', $portfolio->tenant_id)
                ->where('portfolio_id', $portfolio->id)
                ->whereIn('id', $staleIds)
                ->delete();
        }
        $portfolio->update(['last_synced_at' => now()]);

        return [
            'total' => count($activeIssuanceIds),
            'added' => $added,
            'updated' => $updated,
            'removed' => $removed,
        ];
    }

    public function store(string $tenantId, array $data, User $actor): array
    {
        $holderType = (string) ($data['holder_type'] ?? '');
        $identifier = (string) ($data['holder_id'] ?? ($data['holder_code'] ?? ''));
        $overrides = array_intersect_key($data, array_flip(['headline', 'bio', 'slug', 'settings', 'is_active']));
        $portfolio = $this->provisionPortfolio($tenantId, $holderType, $identifier, $actor, $overrides, true);

        return $this->portfolioPayload($portfolio->fresh(), true);
    }

    public function syncAll(string $tenantId, ?User $actor = null): array
    {
        $rows = CertificateIssuance::where('tenant_id', $tenantId)
            ->whereIn('status', self::ISSUED_STATUSES)
            ->whereIn('recipient_type', array_keys(CertificatePortfolio::HOLDER_TYPES))
            ->get(['recipient_type', 'recipient_id', 'recipient_code']);
        $pairs = [];
        foreach ($rows as $row) {
            $identifier = $row->recipient_id ?: $row->recipient_code;
            if (! $identifier) {
                continue;
            }
            $key = $row->recipient_type.'|'.$identifier;
            $pairs[$key] = ['holder_type' => $row->recipient_type, 'identifier' => (string) $identifier];
        }

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $failed = [];
        foreach ($pairs as $pair) {
            $existing = CertificatePortfolio::where('tenant_id', $tenantId)
                ->where('holder_type', $pair['holder_type'])
                ->where('holder_code', $pair['identifier'])
                ->orWhere(function ($where) use ($tenantId, $pair) {
                    if (Str::isUuid($pair['identifier'])) {
                        $where->where('tenant_id', $tenantId)
                            ->where('holder_type', $pair['holder_type'])
                            ->where('holder_id', $pair['identifier']);
                    }
                })
                ->exists();
            try {
                $this->provisionPortfolio($tenantId, $pair['holder_type'], $pair['identifier'], $actor, [], true);
                $existing ? $updated++ : $created++;
            } catch (ValidationException $e) {
                $skipped++;
                $failed[] = [
                    'holder_type' => $pair['holder_type'],
                    'identifier' => $pair['identifier'],
                    'reason' => collect($e->errors())->flatten()->first() ?: $e->getMessage(),
                ];
            }
        }

        return [
            'total_candidates' => count($pairs),
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'failed' => $failed,
            'synced_at' => now()->toIso8601String(),
        ];
    }

    public function syncPortfolio(string $tenantId, string $id, ?User $actor = null): array
    {
        $portfolio = $this->findPortfolio($tenantId, $id);
        $stats = [];
        $portfolio = $this->provisionPortfolio(
            $tenantId,
            $portfolio->holder_type,
            $portfolio->holder_id,
            $actor,
            [],
            true,
            $stats
        );

        return $this->portfolioPayload($portfolio->fresh(), true) + ['sync_stats' => $stats];
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $portfolio = $this->findPortfolio($tenantId, $id);
        $updates = [];
        if (array_key_exists('headline', $data)) {
            $headline = trim((string) ($data['headline'] ?? ''));
            $updates['headline'] = $headline !== '' ? $headline : null;
        }
        if (array_key_exists('bio', $data)) {
            $bio = trim((string) ($data['bio'] ?? ''));
            $updates['bio'] = $bio !== '' ? $bio : null;
        }
        if (array_key_exists('slug', $data)) {
            $slug = trim((string) ($data['slug'] ?? ''));
            if ($slug === '') {
                $this->fail('slug', 'Portfolio slug is required.');
            }
            $updates['slug'] = $this->uniqueSlug($tenantId, $slug, $portfolio->id);
        }
        if (array_key_exists('is_active', $data)) {
            $updates['is_active'] = (bool) $data['is_active'];
        }
        if (array_key_exists('settings', $data)) {
            $updates['settings'] = is_array($data['settings']) ? $data['settings'] : [];
        }
        if (isset($data['holder_email']) || isset($data['holder_phone']) || isset($data['holder_photo_url'])) {
            foreach (['holder_email', 'holder_phone', 'holder_photo_url'] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $data[$field] !== '' ? $data[$field] : null;
                }
            }
        }
        $updates['updated_by'] = $actor->id;
        $previous = $portfolio->only(['headline', 'bio', 'slug', 'is_active']);
        $portfolio->update($updates);

        $this->certificateLogAudit($tenantId, $actor, 'portfolio_updated', 'certificate_portfolio', $portfolio->id, $previous, [
            'holder_type' => $portfolio->holder_type,
            'holder_code' => $portfolio->holder_code,
            'holder_name' => $portfolio->holder_name,
            'slug' => $portfolio->slug,
            'headline' => $portfolio->headline,
            'bio' => $portfolio->bio,
            'is_active' => (bool) $portfolio->is_active,
            'reason' => trim((string) ($data['change_notes'] ?? $data['reason'] ?? 'Portfolio profile updated.')) ?: 'Portfolio profile updated.',
        ]);

        return $this->portfolioPayload($portfolio->fresh(), true);
    }

    // ===== Sharing, Private Access, Export & Public Views =====

    public function setPublic(string $tenantId, string $id, bool $enabled, User $actor): array
    {
        $portfolio = $this->findPortfolio($tenantId, $id);
        $wasEnabled = (bool) $portfolio->public_enabled;
        $portfolio->update([
            'public_enabled' => $enabled,
            'public_enabled_at' => $enabled ? ($portfolio->public_enabled_at ?: now()) : null,
            'updated_by' => $actor->id,
        ]);
        if ($enabled !== $wasEnabled) {
            $this->certificateLogAudit(
                $tenantId,
                $actor,
                $enabled ? 'portfolio_public_enabled' : 'portfolio_public_disabled',
                'certificate_portfolio',
                $portfolio->id,
                ['public_enabled' => $wasEnabled],
                [
                    'holder_type' => $portfolio->holder_type,
                    'holder_code' => $portfolio->holder_code,
                    'holder_name' => $portfolio->holder_name,
                    'public_enabled' => $enabled,
                    'public_url' => $this->linksFor($portfolio)['public_url_available'] ?? null,
                    'reason' => $enabled ? 'Public portfolio link enabled.' : 'Public portfolio link disabled.',
                ]
            );
        }

        return $this->portfolioPayload($portfolio->fresh(), true);
    }

    protected function uniquePrivateToken(): string
    {
        do {
            $token = Str::random(48);
        } while (CertificatePortfolio::where('private_token', $token)->exists());

        return $token;
    }

    public function privateUpdate(string $tenantId, string $id, array $data, User $actor): array
    {
        $portfolio = $this->findPortfolio($tenantId, $id);
        $wasEnabled = (bool) $portfolio->private_enabled;
        $enable = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : $wasEnabled;
        $password = trim((string) ($data['password'] ?? ''));
        $regenerate = filter_var($data['regenerate_token'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $updates = ['updated_by' => $actor->id];
        $passwordChanged = false;

        if ($password !== '') {
            $updates['password_hash'] = Hash::make($password);
            $updates['password_updated_at'] = now();
            $passwordChanged = true;
        }
        $hasPassword = $passwordChanged || ! empty($portfolio->password_hash);
        if ($enable) {
            if (! $hasPassword) {
                $this->fail('password', 'A password is required to enable the private portfolio link.');
            }
            if (! $portfolio->private_token || $regenerate) {
                $updates['private_token'] = $this->uniquePrivateToken();
            }
            $updates['private_enabled'] = true;
        } else {
            $updates['private_enabled'] = false;
            if ($regenerate) {
                $updates['private_token'] = $this->uniquePrivateToken();
            }
        }

        $portfolio->update($updates);
        $portfolio->refresh();
        if ($enable !== $wasEnabled) {
            $this->certificateLogAudit(
                $tenantId,
                $actor,
                $enable ? 'portfolio_private_enabled' : 'portfolio_private_disabled',
                'certificate_portfolio',
                $portfolio->id,
                ['private_enabled' => $wasEnabled],
                [
                    'holder_type' => $portfolio->holder_type,
                    'holder_code' => $portfolio->holder_code,
                    'holder_name' => $portfolio->holder_name,
                    'private_enabled' => $enable,
                    'reason' => $enable ? 'Private password-protected portfolio link enabled.' : 'Private portfolio link disabled.',
                ]
            );
        }
        if ($passwordChanged) {
            $this->certificateLogAudit(
                $tenantId,
                $actor,
                'portfolio_password_updated',
                'certificate_portfolio',
                $portfolio->id,
                null,
                [
                    'holder_type' => $portfolio->holder_type,
                    'holder_code' => $portfolio->holder_code,
                    'holder_name' => $portfolio->holder_name,
                    'password_updated_at' => $portfolio->password_updated_at?->toIso8601String(),
                    'reason' => 'Private portfolio password updated.',
                ]
            );
        } elseif ($regenerate) {
            $this->certificateLogAudit(
                $tenantId,
                $actor,
                'portfolio_updated',
                'certificate_portfolio',
                $portfolio->id,
                null,
                [
                    'holder_type' => $portfolio->holder_type,
                    'holder_code' => $portfolio->holder_code,
                    'holder_name' => $portfolio->holder_name,
                    'private_token_regenerated' => true,
                    'reason' => 'Private portfolio link token regenerated.',
                ]
            );
        }

        return $this->portfolioPayload($portfolio->fresh(), true);
    }

    public function shareLinks(string $tenantId, string $id): array
    {
        $portfolio = $this->findPortfolio($tenantId, $id);

        return [
            'portfolio_id' => $portfolio->id,
            'holder_type' => $portfolio->holder_type,
            'holder_code' => $portfolio->holder_code,
            'holder_name' => $portfolio->holder_name,
        ] + $this->linksFor($portfolio);
    }

    public function exportPdf(string $tenantId, string $id, ?User $actor = null): array
    {
        $portfolio = $this->findPortfolio($tenantId, $id);
        $portfolio->loadMissing(['items.issuance.certificateType:id,name,code']);
        $generatedAt = now();
        $portfolio->update([
            'pdf_last_generated_at' => $generatedAt,
            'updated_by' => $actor?->id ?: $portfolio->updated_by,
        ]);
        $html = $this->portfolioPrintHtml($portfolio->fresh());
        $identifier = $portfolio->slug ?: ($portfolio->holder_code ?: $portfolio->id);
        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'portfolio_exported',
            'certificate_portfolio',
            $portfolio->id,
            null,
            [
                'holder_type' => $portfolio->holder_type,
                'holder_code' => $portfolio->holder_code,
                'holder_name' => $portfolio->holder_name,
                'export_format' => 'pdf',
                'items_count' => $portfolio->items->where('is_visible', true)->count(),
                'reason' => 'Portfolio PDF exported.',
            ]
        );

        return [
            'portfolio_id' => $portfolio->id,
            'holder_name' => $portfolio->holder_name,
            'filename' => Str::slug('portfolio-'.$identifier).'.pdf',
            'generated_at' => $generatedAt->toIso8601String(),
            'print_html' => $html,
        ];
    }

    public function portfolioPrintHtml(CertificatePortfolio $portfolio): string
    {
        $portfolio->loadMissing(['items.issuance.certificateType:id,name,code']);
        $school = $this->certificateSchoolInfo($portfolio->tenant_id);
        $esc = fn ($value) => $this->analyticsEscape($value);
        $items = $portfolio->items
            ->filter(fn (CertificatePortfolioItem $item) => $item->is_visible && $item->issuance)
            ->values();
        $identifier = $portfolio->slug ?: ($portfolio->holder_code ?: $portfolio->id);
        $professionalUrl = url('/api/v1/portfolio/'.rawurlencode((string) ($portfolio->holder_code ?: $identifier)));
        $profileParts = array_filter([
            CertificatePortfolio::HOLDER_TYPES[$portfolio->holder_type] ?? $portfolio->holder_type,
            $portfolio->holder_code,
            $portfolio->holder_class,
            $portfolio->holder_section ? 'Section '.$portfolio->holder_section : null,
            $portfolio->holder_department,
            $portfolio->holder_designation,
        ]);

        $cards = '';
        foreach ($items as $item) {
            $issuance = $item->issuance;
            $verification = $this->analyticsVerificationStatus($issuance);
            $title = $item->title_override ?: ($issuance->certificateType?->name ?: 'Certificate');
            $thumbnail = $item->thumbnail_url ?: $this->thumbnailDataUri([
                'title' => $title,
                'holder_name' => $portfolio->holder_name,
                'certificate_number' => $issuance->certificate_number,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'status_label' => $verification['label'],
            ]);
            $cards .= '<div class="cert-card">'
                .'<div class="cert-thumb"><img src="'.$esc($thumbnail).'" alt="'.$esc($title).'"/></div>'
                .'<div class="cert-title">'.$esc($title).'</div>'
                .'<div class="cert-meta">Certificate No: '.$esc($issuance->certificate_number ?: '-').'</div>'
                .'<div class="cert-meta">Issue Date: '.$esc($issuance->issue_date?->format('Y-m-d') ?: '-').'</div>'
                .'<div class="cert-status status-'.strtolower((string) $verification['code']).'">'.$esc($verification['label']).'</div>'
                .($issuance->verify_url ? '<div class="cert-url">'.$esc($issuance->verify_url).'</div>' : '')
                .'</div>';
        }
        if ($cards === '') {
            $cards = '<p>No certificates are currently displayed in this portfolio.</p>';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Certificate Portfolio - '.$esc($portfolio->holder_name).'</title>'
            .'<style>@page{size:A4 portrait;margin:12mm;}body{font-family:Arial,sans-serif;font-size:11px;color:#111827;margin:0;}'
            .'.school-header{text-align:center;border-bottom:2px solid #1d4ed8;padding-bottom:8px;margin-bottom:14px;}'
            .'.school-header h1{margin:0;font-size:19px;}.school-header .meta{color:#475569;font-size:10px;}'
            .'.hero{display:flex;gap:14px;align-items:center;margin-bottom:14px;padding:12px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc;}'
            .'.hero img{width:86px;height:86px;object-fit:cover;border-radius:50%;border:2px solid #1d4ed8;background:#fff;}'
            .'.hero .ph{width:86px;height:86px;border-radius:50%;border:2px solid #1d4ed8;background:#dbeafe;display:flex;align-items:center;justify-content:center;font-size:26px;font-weight:bold;color:#1d4ed8;}'
            .'.hero h2{margin:0 0 3px;font-size:18px;}.hero .sub{color:#475569;font-size:10px;margin-bottom:4px;}'
            .'.hero .headline{font-weight:bold;margin:4px 0;}.hero .bio{margin:4px 0 0;color:#334155;white-space:pre-line;}'
            .'.section-title{font-size:15px;margin:14px 0 8px;border-bottom:1px solid #cbd5e1;padding-bottom:3px;}'
            .'.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;}'
            .'.cert-card{border:1px solid #cbd5e1;border-radius:8px;padding:8px;page-break-inside:avoid;}'
            .'.cert-thumb img{width:100%;height:auto;border-radius:4px;display:block;}'
            .'.cert-title{font-weight:bold;font-size:12px;margin-top:6px;}.cert-meta{color:#475569;font-size:9.5px;margin-top:2px;}'
            .'.cert-status{display:inline-block;margin-top:5px;padding:2px 8px;border-radius:10px;font-size:9px;font-weight:bold;background:#e2e8f0;color:#334155;}'
            .'.status-verified{background:#dcfce7;color:#166534;}.status-revoked{background:#fee2e2;color:#991b1b;}.status-expired{background:#fef3c7;color:#92400e;}'
            .'.cert-url{color:#1d4ed8;font-size:8.5px;margin-top:3px;word-break:break-all;}'
            .'.footer{margin-top:16px;border-top:1px solid #cbd5e1;padding-top:6px;color:#475569;font-size:9px;}'
            .'@media print{.hero,.cert-card{break-inside:avoid;}}</style></head><body>'
            .'<div class="school-header"><h1>'.$esc($school['name']).'</h1>'
            .'<div class="meta">'.trim($esc($school['address'] ?? '').($school['eiin_number'] ? ' | EIIN: '.$esc($school['eiin_number']) : '')).'</div>'
            .'<div class="meta">'.trim(($school['website'] ? $esc($school['website']).' | ' : '').($school['email'] ? $esc($school['email']) : '')).'</div></div>'
            .'<div class="hero">'
            .($portfolio->holder_photo_url
                ? '<img src="'.$esc($portfolio->holder_photo_url).'" alt="'.$esc($portfolio->holder_name).'"/>'
                : '<div class="ph">'.$esc(strtoupper(substr((string) $portfolio->holder_name, 0, 1) ?: 'P')).'</div>')
            .'<div><h2>'.$esc($portfolio->holder_name).'</h2>'
            .'<div class="sub">'.implode(' | ', array_map($esc, $profileParts)).'</div>'
            .($portfolio->headline ? '<div class="headline">'.$esc($portfolio->headline).'</div>' : '')
            .($portfolio->bio ? '<div class="bio">'.$esc($portfolio->bio).'</div>' : '')
            .'<div class="sub">'.($portfolio->holder_email ? 'Email: '.$esc($portfolio->holder_email) : '').($portfolio->holder_phone ? ' | Phone: '.$esc($portfolio->holder_phone) : '').'</div>'
            .'<div class="sub">Professional URL: '.$esc($professionalUrl).'</div>'
            .'</div></div>'
            .'<div class="section-title">Certificates &amp; Achievements ('.count($items).')</div>'
            .'<div class="grid">'.$cards.'</div>'
            .'<div class="footer">Generated: '.$esc(now()->format('Y-m-d H:i:s')).' | Digital Portfolio for '.$esc($portfolio->holder_name).'</div>'
            .'</body></html>';
    }

    // ===== Public & Private Portfolio Views =====

    public function publicPortfolio(string $identifier): array
    {
        $raw = trim((string) $identifier);
        $decoded = trim(urldecode($raw));
        if ($decoded === '') {
            $this->fail('portfolio', 'Portfolio not found.');
        }
        $lower = Str::lower($decoded);
        $portfolio = CertificatePortfolio::where('is_active', true)
            ->where('public_enabled', true)
            ->where(function ($where) use ($lower, $decoded, $raw) {
                $where->whereRaw('LOWER(slug) = ?', [$lower])
                    ->orWhereRaw("LOWER(COALESCE(holder_code, '')) = ?", [$lower]);
                if (Str::isUuid($decoded) || Str::isUuid($raw)) {
                    $where->orWhere('id', $decoded);
                }
            })
            ->first();
        if (! $portfolio) {
            $this->fail('portfolio', 'Portfolio not found or is not publicly available.');
        }

        return $this->publicPortfolioPayload($portfolio, 'public');
    }

    public function privateAccess(string $token, ?string $password = null): array
    {
        $token = trim($token);
        if ($token === '') {
            $this->fail('portfolio', 'Private portfolio not found.');
        }
        $portfolio = CertificatePortfolio::where('private_token', $token)
            ->where('is_active', true)
            ->where('private_enabled', true)
            ->first();
        if (! $portfolio) {
            $this->fail('portfolio', 'Private portfolio link not found or is disabled.');
        }
        if (empty($portfolio->password_hash)) {
            $this->fail('password', 'Private portfolio password is not configured.');
        }
        $password = (string) ($password ?? '');
        if (trim($password) === '') {
            $this->fail('password', 'Password is required for this private portfolio.');
        }
        if (! Hash::check($password, $portfolio->password_hash)) {
            $this->fail('password', 'The provided password is incorrect.');
        }

        return $this->publicPortfolioPayload($portfolio, 'private');
    }

    protected function publicPortfolioPayload(CertificatePortfolio $portfolio, string $access): array
    {
        $portfolio->loadMissing(['items.issuance.certificateType:id,name,code']);
        $schoolInfo = $this->certificateSchoolInfo($portfolio->tenant_id);
        $school = array_intersect_key($schoolInfo, array_flip([
            'name', 'name_en', 'name_bn', 'name_short', 'eiin_number', 'address',
            'phone', 'email', 'website', 'logo_url',
        ]));
        $items = $portfolio->items
            ->filter(fn (CertificatePortfolioItem $item) => $item->is_visible && $item->issuance)
            ->map(function (CertificatePortfolioItem $item) {
                $issuance = $item->issuance;
                $payload = $this->itemPayload($item);
                $verification = $payload['verification_status'];

                return [
                    'id' => $item->id,
                    'certificate_number' => $payload['certificate_number'],
                    'certificate_type' => $payload['certificate_type'],
                    'title' => $payload['title'],
                    'display_order' => $payload['display_order'],
                    'is_featured' => $payload['is_featured'],
                    'issue_date' => $payload['issue_date'],
                    'expiry_date' => $payload['expiry_date'],
                    'verification_status' => $verification,
                    'verify_url' => $payload['verify_url'],
                    'thumbnail_url' => $payload['thumbnail_url'],
                    'thumbnail_data_uri' => $payload['thumbnail_data_uri'],
                    'issued_at' => $issuance?->issued_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
        $identifier = $portfolio->slug ?: ($portfolio->holder_code ?: $portfolio->id);
        $professionalIdentifier = $portfolio->holder_code ?: $identifier;
        $publicUrl = $portfolio->public_enabled
            ? url('/api/v1/portfolio/'.rawurlencode((string) $identifier))
            : null;

        return [
            'access' => $access,
            'generated_at' => now()->toIso8601String(),
            'school' => $school,
            'portfolio' => [
                'holder_type' => $portfolio->holder_type,
                'holder_type_label' => CertificatePortfolio::HOLDER_TYPES[$portfolio->holder_type] ?? $portfolio->holder_type,
                'holder_code' => $portfolio->holder_code,
                'holder_name' => $portfolio->holder_name,
                'holder_name_bn' => $portfolio->holder_name_bn,
                'holder_photo_url' => $portfolio->holder_photo_url,
                'holder_class' => $portfolio->holder_class,
                'holder_section' => $portfolio->holder_section,
                'holder_department' => $portfolio->holder_department,
                'holder_designation' => $portfolio->holder_designation,
                'headline' => $portfolio->headline,
                'bio' => $portfolio->bio,
                'slug' => $portfolio->slug,
                'items' => $items,
                'items_count' => count($items),
            ],
            'links' => [
                'public_url' => $publicUrl,
                'professional_url' => url('/api/v1/portfolio/'.rawurlencode((string) $professionalIdentifier)),
                'linkedin_share_url' => $publicUrl
                    ? 'https://www.linkedin.com/sharing/share-offsite/?url='.rawurlencode($publicUrl)
                    : null,
            ],
        ];
    }
}