<?php

namespace App\Services\Library;

use App\Models\LibraryBook;
use App\Models\LibraryBookAuthor;
use App\Models\LibraryBookCopy;
use App\Models\LibraryCopyHistory;
use App\Models\LibraryIssue;
use App\Models\LibraryPurchaseRecommendation;
use App\Models\LibraryPurchaseRequest;
use App\Models\LibraryPurchaseRequestItem;
use App\Models\LibraryReservation;
use App\Models\LibrarySetting;
use App\Models\LibraryStockVerification;
use App\Models\LibraryStockVerificationItem;
use App\Models\LibraryWeedingRecommendation;
use App\Models\LibraryWithdrawal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class LibraryInventoryService
{
    public function settings(string $tenantId): LibrarySetting
    {
        return LibrarySetting::forTenant($tenantId);
    }

    // ── Stock Verification ──────────────────────────────────────

    public function createVerification(string $tenantId, array $data, ?string $userId): LibraryStockVerification
    {
        $scopeQuery = $this->scopeCopiesQuery($tenantId, $data['scope_type'] ?? 'all', $data['section_name'] ?? null, $data['shelf_id'] ?? null);
        $expected = $scopeQuery->count();
        if (($data['verification_type'] ?? null) === LibraryStockVerification::TYPE_RANDOM_SAMPLING && ! empty($data['sample_size'])) {
            $expected = min($expected, (int) $data['sample_size']);
        }

        return LibraryStockVerification::create([
            'tenant_id' => $tenantId,
            'title' => $data['title'],
            'verification_type' => $data['verification_type'] ?? LibraryStockVerification::TYPE_ANNUAL,
            'scope_type' => $data['scope_type'] ?? 'all',
            'section_name' => $data['section_name'] ?? null,
            'shelf_id' => $data['shelf_id'] ?? null,
            'sample_size' => $data['sample_size'] ?? null,
            'scheduled_date' => $data['scheduled_date'] ?? null,
            'status' => LibraryStockVerification::STATUS_PLANNED,
            'expected_count' => $expected,
            'notes' => $data['notes'] ?? null,
            'created_by' => $userId,
        ])->fresh(['shelf']);
    }

    public function startVerification(LibraryStockVerification $verification, ?string $userId): LibraryStockVerification
    {
        if ($verification->status !== LibraryStockVerification::STATUS_PLANNED) {
            throw new InvalidArgumentException('Only planned stock verifications can be started.');
        }

        return DB::transaction(function () use ($verification, $userId) {
            $query = $this->scopeCopiesQuery(
                $verification->tenant_id,
                $verification->scope_type,
                $verification->section_name,
                $verification->shelf_id
            );

            $copyIds = $query->pluck('id')->all();
            if ($verification->verification_type === LibraryStockVerification::TYPE_RANDOM_SAMPLING && $verification->sample_size) {
                $copyIds = collect($copyIds)->shuffle()->take((int) $verification->sample_size)->values()->all();
            }

            $copies = LibraryBookCopy::where('tenant_id', $verification->tenant_id)
                ->whereIn('id', $copyIds)
                ->get(['id', 'book_id', 'accession_number', 'barcode', 'status']);

            foreach ($copies as $copy) {
                LibraryStockVerificationItem::create([
                    'tenant_id' => $verification->tenant_id,
                    'verification_id' => $verification->id,
                    'copy_id' => $copy->id,
                    'book_id' => $copy->book_id,
                    'accession_number' => $copy->accession_number,
                    'barcode' => $copy->barcode,
                    'expected_present' => true,
                    'verification_status' => LibraryStockVerificationItem::STATUS_MISSING,
                    'is_borrowed' => $copy->status === LibraryBookCopy::STATUS_BORROWED,
                ]);
            }

            $verification->update([
                'status' => LibraryStockVerification::STATUS_IN_PROGRESS,
                'started_at' => now(),
                'conducted_by' => $userId,
                'expected_count' => $copies->count(),
            ]);

            $this->recountVerification($verification->fresh());

            return $verification->fresh(['shelf']);
        });
    }

    public function scanVerificationItem(LibraryStockVerification $verification, array $data, ?string $userId): array
    {
        if ($verification->status !== LibraryStockVerification::STATUS_IN_PROGRESS) {
            throw new InvalidArgumentException('Start the stock verification before scanning items.');
        }

        $copy = $this->resolveScannedCopy($verification->tenant_id, $data);
        $now = now();

        if ($copy) {
            $item = LibraryStockVerificationItem::where('tenant_id', $verification->tenant_id)
                ->where('verification_id', $verification->id)
                ->where('copy_id', $copy->id)
                ->first();

            if ($item) {
                $item->update([
                    'verification_status' => LibraryStockVerificationItem::STATUS_PRESENT,
                    'is_borrowed' => false,
                    'scanned_at' => $now,
                    'scanned_by' => $userId,
                ]);
            } else {
                $item = LibraryStockVerificationItem::create([
                    'tenant_id' => $verification->tenant_id,
                    'verification_id' => $verification->id,
                    'copy_id' => $copy->id,
                    'book_id' => $copy->book_id,
                    'accession_number' => $copy->accession_number,
                    'barcode' => $copy->barcode,
                    'expected_present' => false,
                    'verification_status' => LibraryStockVerificationItem::STATUS_EXTRA,
                    'is_borrowed' => false,
                    'scanned_at' => $now,
                    'scanned_by' => $userId,
                    'notes' => 'Scanned copy is not part of this verification scope.',
                ]);
            }
        } else {
            $accession = $data['accession_number'] ?? null;
            $barcode = $data['barcode'] ?? null;
            if (! $accession && ! $barcode && ! empty($data['code'])) {
                $barcode = trim((string) $data['code']);
            }

            $item = LibraryStockVerificationItem::where('tenant_id', $verification->tenant_id)
                ->where('verification_id', $verification->id)
                ->whereNull('copy_id')
                ->where(function ($q) use ($accession, $barcode) {
                    if ($accession) {
                        $q->orWhere('accession_number', $accession);
                    }
                    if ($barcode) {
                        $q->orWhere('barcode', $barcode);
                    }
                })
                ->first();

            if ($item) {
                $item->update(['scanned_at' => $now, 'scanned_by' => $userId]);
            } else {
                $item = LibraryStockVerificationItem::create([
                    'tenant_id' => $verification->tenant_id,
                    'verification_id' => $verification->id,
                    'copy_id' => null,
                    'book_id' => null,
                    'accession_number' => $accession,
                    'barcode' => $barcode,
                    'expected_present' => false,
                    'verification_status' => LibraryStockVerificationItem::STATUS_EXTRA,
                    'is_borrowed' => false,
                    'scanned_at' => $now,
                    'scanned_by' => $userId,
                    'notes' => 'Scanned item was not found in the system catalog for this scope.',
                ]);
            }
        }

        $verification = $this->recountVerification($verification->fresh());

        return [
            'item' => $item->fresh(['copy:id,accession_number,barcode,status,condition', 'book:id,title_bn,title_en']),
            'verification' => $verification,
        ];
    }

    public function completeVerification(LibraryStockVerification $verification, ?string $userId): LibraryStockVerification
    {
        if ($verification->status !== LibraryStockVerification::STATUS_IN_PROGRESS) {
            throw new InvalidArgumentException('Only in-progress stock verifications can be completed.');
        }

        return DB::transaction(function () use ($verification, $userId) {
            $items = LibraryStockVerificationItem::where('verification_id', $verification->id)
                ->where('expected_present', true)
                ->where('verification_status', LibraryStockVerificationItem::STATUS_MISSING)
                ->get();

            foreach ($items as $item) {
                $borrowed = $this->isCopyCurrentlyBorrowed($verification->tenant_id, $item->copy_id);
                $updates = ['is_borrowed' => $borrowed];
                if ($borrowed) {
                    $updates += [
                        'resolution' => 'ok_borrowed',
                        'resolution_reason' => 'Currently borrowed by a member.',
                        'resolved_at' => now(),
                        'resolved_by' => $userId,
                    ];
                }
                $item->update($updates);
            }

            $verification->update([
                'status' => LibraryStockVerification::STATUS_COMPLETED,
                'completed_at' => now(),
                'conducted_by' => $verification->conducted_by ?: $userId,
            ]);

            $verification = $this->recountVerification($verification->fresh());
            $snapshot = $this->discrepancyReport($verification);
            $verification->update(['report_snapshot' => $snapshot]);

            return $verification->fresh(['shelf']);
        });
    }

    public function discrepancyReport(LibraryStockVerification $verification): array
    {
        if ($verification->status === LibraryStockVerification::STATUS_ARCHIVED && is_array($verification->report_snapshot)) {
            return $verification->report_snapshot;
        }

        $items = LibraryStockVerificationItem::where('verification_id', $verification->id)
            ->with([
                'copy:id,accession_number,barcode,status,condition,shelf_id',
                'copy.shelf:id,section_name,row_name,shelf_name,position,location_code',
                'book:id,title_bn,title_en',
                'book.authors:id,book_id,name,name_bn,role,display_order',
            ])
            ->orderBy('verification_status')
            ->orderBy('accession_number')
            ->get();

        $missing = $items->where('verification_status', LibraryStockVerificationItem::STATUS_MISSING)->values();
        $extra = $items->where('verification_status', LibraryStockVerificationItem::STATUS_EXTRA)->values();
        $present = $items->where('verification_status', LibraryStockVerificationItem::STATUS_PRESENT)->values();

        return [
            'verification' => [
                'id' => $verification->id,
                'title' => $verification->title,
                'verification_type' => $verification->verification_type,
                'scope_type' => $verification->scope_type,
                'section_name' => $verification->section_name,
                'shelf_id' => $verification->shelf_id,
                'scheduled_date' => $verification->scheduled_date?->toDateString(),
                'started_at' => $verification->started_at?->toIso8601String(),
                'completed_at' => $verification->completed_at?->toIso8601String(),
                'archived_at' => $verification->archived_at?->toIso8601String(),
                'status' => $verification->status,
            ],
            'summary' => [
                'expected' => $items->where('expected_present', true)->count(),
                'scanned' => $items->whereNotNull('scanned_at')->count(),
                'present' => $present->count(),
                'missing' => $missing->count(),
                'extra' => $extra->count(),
                'borrowed_ok' => $missing->where('resolution', 'ok_borrowed')->count(),
                'unresolved_missing' => $missing->filter(fn ($i) => empty($i->resolution) || $i->resolution === 'investigation')->count(),
            ],
            'missing_books' => $missing->map(fn (LibraryStockVerificationItem $item) => $this->verificationItemPayload($item))->all(),
            'extra_books' => $extra->map(fn (LibraryStockVerificationItem $item) => $this->verificationItemPayload($item))->all(),
            'present_count' => $present->count(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function resolveVerificationItem(
        LibraryStockVerification $verification,
        LibraryStockVerificationItem $item,
        array $data,
        ?string $userId
    ): LibraryStockVerificationItem {
        if ($item->verification_id !== $verification->id) {
            throw new InvalidArgumentException('Item does not belong to this verification.');
        }
        if ($verification->status === LibraryStockVerification::STATUS_ARCHIVED) {
            throw new InvalidArgumentException('Archived verifications cannot be modified.');
        }

        $resolution = $data['resolution'];
        $reason = $data['resolution_reason'] ?? null;

        if (in_array($resolution, ['adjusted_lost', 'adjusted_withdrawn'], true) && empty($reason)) {
            throw new InvalidArgumentException('A reason is required for stock adjustment.');
        }

        $updates = [
            'resolution' => $resolution,
            'resolution_reason' => $reason,
            'resolved_at' => now(),
            'resolved_by' => $userId,
        ];

        if ($resolution === 'confirmed_present') {
            $updates['verification_status'] = LibraryStockVerificationItem::STATUS_PRESENT;
            $updates['is_borrowed'] = false;
        } elseif ($resolution === 'ok_borrowed') {
            $updates['is_borrowed'] = true;
        }

        DB::transaction(function () use ($item, $resolution, $reason, $updates, $verification, $userId) {
            $item->update($updates);

            $copy = $item->copy_id
                ? LibraryBookCopy::where('tenant_id', $item->tenant_id)->find($item->copy_id)
                : null;

            if ($copy && in_array($resolution, ['adjusted_lost', 'adjusted_withdrawn'], true)) {
                if ($copy->status === LibraryBookCopy::STATUS_WITHDRAWN) {
                    throw new InvalidArgumentException('This copy is already withdrawn.');
                }
                if ($resolution === 'adjusted_withdrawn' && $this->isCopyCurrentlyBorrowed($copy->tenant_id, $copy->id)) {
                    throw new InvalidArgumentException('A borrowed copy cannot be withdrawn.');
                }

                $oldStatus = $copy->status;
                $newStatus = $resolution === 'adjusted_lost'
                    ? LibraryBookCopy::STATUS_LOST
                    : LibraryBookCopy::STATUS_WITHDRAWN;

                $copy->update([
                    'status' => $newStatus,
                    'current_borrower_id' => null,
                    'expected_return_date' => null,
                ]);

                LibraryCopyHistory::create([
                    'tenant_id' => $copy->tenant_id,
                    'copy_id' => $copy->id,
                    'action' => LibraryCopyHistory::ACTION_STATUS_CHANGE,
                    'from_status' => $oldStatus,
                    'to_status' => $newStatus,
                    'notes' => 'Stock verification adjustment ('.$resolution.'): '.$reason,
                    'created_by' => $userId,
                ]);
            }

            $verification = $this->recountVerification($verification->fresh());
            if ($verification->status === LibraryStockVerification::STATUS_COMPLETED) {
                $snapshot = $this->discrepancyReport($verification);
                $verification->update(['report_snapshot' => $snapshot]);
            }
        });

        return $item->fresh([
            'copy:id,accession_number,barcode,status,condition',
            'book:id,title_bn,title_en',
        ]);
    }

    public function archiveVerification(LibraryStockVerification $verification, ?string $userId): LibraryStockVerification
    {
        if ($verification->status !== LibraryStockVerification::STATUS_COMPLETED) {
            throw new InvalidArgumentException('Only completed stock verifications can be archived.');
        }

        $snapshot = $this->discrepancyReport($verification);
        $snapshot['verification']['archived_at'] = now()->toIso8601String();
        $snapshot['archived_by'] = $userId;

        $verification->update([
            'status' => LibraryStockVerification::STATUS_ARCHIVED,
            'archived_at' => now(),
            'report_snapshot' => $snapshot,
        ]);

        return $verification->fresh(['shelf']);
    }

    private function scopeCopiesQuery(
        string $tenantId,
        string $scopeType,
        ?string $sectionName,
        ?string $shelfId
    ): Builder {
        $query = LibraryBookCopy::where('tenant_id', $tenantId)
            ->where('status', '!=', LibraryBookCopy::STATUS_WITHDRAWN);

        if ($scopeType === 'section') {
            $query->whereHas('shelf', fn ($q) => $q->where('section_name', $sectionName));
        } elseif ($scopeType === 'shelf') {
            $query->where('shelf_id', $shelfId);
        }

        return $query;
    }

    private function resolveScannedCopy(string $tenantId, array $data): ?LibraryBookCopy
    {
        $candidates = [];
        foreach (['copy_id', 'barcode', 'accession_number', 'code'] as $key) {
            if (! empty($data[$key]) && is_string($data[$key])) {
                $candidates[] = trim($data[$key]);
            }
        }

        if (! empty($data['code'])) {
            $raw = trim((string) $data['code']);
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach (['qr_code', 'copy_id', 'barcode', 'accession_number'] as $key) {
                    if (! empty($decoded[$key]) && is_string($decoded[$key])) {
                        $candidates[] = trim($decoded[$key]);
                    }
                }
            }
            if (preg_match('/LIBQ-[A-Z0-9]+-[A-F0-9]+/i', $raw, $m)) {
                $candidates[] = strtoupper($m[0]);
            }
        }

        $candidates = array_values(array_unique(array_filter($candidates, fn ($c) => $c !== '')));
        if ($candidates === []) {
            return null;
        }

        return LibraryBookCopy::where('tenant_id', $tenantId)
            ->where(function ($q) use ($candidates) {
                foreach ($candidates as $candidate) {
                    $q->orWhere('qr_code', $candidate)
                        ->orWhere('barcode', $candidate)
                        ->orWhere('accession_number', $candidate);
                    if (Str::isUuid($candidate)) {
                        $q->orWhere('id', $candidate);
                    }
                }
            })
            ->first();
    }

    private function isCopyCurrentlyBorrowed(string $tenantId, ?string $copyId): bool
    {
        if (! $copyId) {
            return false;
        }

        $copy = LibraryBookCopy::where('tenant_id', $tenantId)->find($copyId);
        if ($copy && $copy->status === LibraryBookCopy::STATUS_BORROWED) {
            return true;
        }

        return LibraryIssue::where('tenant_id', $tenantId)
            ->where('copy_id', $copyId)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->exists();
    }

    private function recountVerification(LibraryStockVerification $verification): LibraryStockVerification
    {
        $items = LibraryStockVerificationItem::where('verification_id', $verification->id)->get();
        $expected = $items->where('expected_present', true);

        $verification->update([
            'expected_count' => $expected->count(),
            'scanned_count' => $items->whereNotNull('scanned_at')->count(),
            'present_count' => $items->where('verification_status', LibraryStockVerificationItem::STATUS_PRESENT)->count(),
            'missing_count' => $expected->where('verification_status', LibraryStockVerificationItem::STATUS_MISSING)->count(),
            'extra_count' => $items->where('verification_status', LibraryStockVerificationItem::STATUS_EXTRA)->count(),
        ]);

        return $verification->fresh();
    }

    private function verificationItemPayload(LibraryStockVerificationItem $item): array
    {
        return [
            'id' => $item->id,
            'verification_id' => $item->verification_id,
            'copy_id' => $item->copy_id,
            'book_id' => $item->book_id,
            'accession_number' => $item->accession_number,
            'barcode' => $item->barcode,
            'book_title' => $item->book?->displayTitle(),
            'book_author' => $item->book?->authorsByRole('author')[0] ?? null,
            'copy_status' => $item->copy?->status,
            'condition' => $item->copy?->condition,
            'shelf_location' => $item->copy?->shelf?->locationLabel(),
            'verification_status' => $item->verification_status,
            'is_borrowed' => $item->is_borrowed,
            'resolution' => $item->resolution,
            'resolution_reason' => $item->resolution_reason,
            'resolved_at' => $item->resolved_at?->toIso8601String(),
            'scanned_at' => $item->scanned_at?->toIso8601String(),
            'notes' => $item->notes,
        ];
    }

    // ── Weeding Recommendations ─────────────────────────────────

    public function generateWeedingRecommendations(string $tenantId, ?string $userId = null): array
    {
        $settings = $this->settings($tenantId);
        $years = max(1, (int) ($settings->weeding_no_issue_years ?? 5));
        $cutoff = now()->subYears($years)->startOfDay();

        $copies = LibraryBookCopy::where('tenant_id', $tenantId)
            ->whereNotIn('status', [LibraryBookCopy::STATUS_WITHDRAWN, LibraryBookCopy::STATUS_LOST])
            ->with([
                'book:id,title_bn,title_en,publication_year,edition',
                'book.authors:id,book_id,name,name_bn,role,display_order',
            ])
            ->get();

        $issueStats = LibraryIssue::where('tenant_id', $tenantId)
            ->whereNotNull('copy_id')
            ->selectRaw('copy_id, COUNT(*) as issue_count, MAX(issue_date) as last_issue_date')
            ->groupBy('copy_id')
            ->get()
            ->keyBy('copy_id');

        $existingCopyIds = LibraryWeedingRecommendation::where('tenant_id', $tenantId)
            ->pluck('copy_id')
            ->flip()
            ->all();

        $activeCopiesPerBook = LibraryBookCopy::where('tenant_id', $tenantId)
            ->whereNotIn('status', [LibraryBookCopy::STATUS_WITHDRAWN, LibraryBookCopy::STATUS_LOST])
            ->selectRaw('book_id, COUNT(*) as c')
            ->groupBy('book_id')
            ->pluck('c', 'book_id');

        $created = 0;
        $skipped = 0;

        foreach ($copies as $copy) {
            if (isset($existingCopyIds[$copy->id])) {
                $skipped++;
                continue;
            }

            $stat = $issueStats->get($copy->id);
            $issueCount = (int) ($stat->issue_count ?? 0);
            $lastIssue = $stat?->last_issue_date ? Carbon::parse($stat->last_issue_date)->startOfDay() : null;
            $referenceDate = $lastIssue
                ?? ($copy->purchase_date ? Carbon::parse($copy->purchase_date)->startOfDay() : $copy->created_at?->copy()->startOfDay());
            $daysSince = $referenceDate ? $this->daysSince($referenceDate) : null;

            $noIssue = $referenceDate !== null && $referenceDate->lte($cutoff);
            $conditionBad = in_array($copy->condition, ['poor', 'damaged'], true);
            $outdated = $copy->book
                && $copy->book->publication_year
                && (int) $copy->book->publication_year <= now()->year - $years;
            $duplicateCount = (int) ($activeCopiesPerBook[$copy->book_id] ?? 0);
            $duplicate = $duplicateCount >= 4 && $issueCount <= 1;
            $lowUsage = ! $noIssue && $issueCount <= 1 && $referenceDate !== null && $referenceDate->lte(now()->subYear());

            $criteria = [];
            $reasons = [];
            if ($noIssue) {
                $criteria[] = 'no_issue_years';
                $reasons[] = $lastIssue
                    ? "No issue recorded in the last {$years} years"
                    : "Never issued and older than {$years} years";
            }
            if ($conditionBad) {
                $criteria[] = 'condition_poor_damaged';
                $reasons[] = 'Copy condition is '.$copy->condition;
            }
            if ($outdated) {
                $criteria[] = 'outdated_edition';
                $reasons[] = 'Outdated edition/publication year ('.$copy->book->publication_year.')';
            }
            if ($duplicate) {
                $criteria[] = 'duplicate_copies';
                $reasons[] = 'High duplicate copies ('.$duplicateCount.' active copies) with low usage';
            }
            if ($lowUsage) {
                $criteria[] = 'low_usage';
                $reasons[] = 'Low usage statistics (only '.$issueCount.' total issue(s))';
            }

            // Auto-generation triggers per Doc 11: no issue in N years or poor/damaged condition.
            if (! $noIssue && ! $conditionBad) {
                $skipped++;
                continue;
            }

            LibraryWeedingRecommendation::create([
                'tenant_id' => $tenantId,
                'book_id' => $copy->book_id,
                'copy_id' => $copy->id,
                'criteria' => $criteria,
                'reason' => implode('. ', $reasons).'.',
                'last_borrowed_at' => $lastIssue?->toDateString(),
                'days_since_last_issue' => $daysSince,
                'copy_condition' => $copy->condition,
                'duplicate_count' => $duplicateCount,
                'issue_count' => $issueCount,
                'status' => LibraryWeedingRecommendation::STATUS_PENDING,
            ]);

            $created++;
        }

        return [
            'copies_scanned' => $copies->count(),
            'recommendations_created' => $created,
            'skipped' => $skipped,
            'no_issue_years' => $years,
        ];
    }

    public function reviewWeedingRecommendation(
        LibraryWeedingRecommendation $recommendation,
        array $data,
        ?string $userId
    ): LibraryWeedingRecommendation {
        if ($recommendation->status !== LibraryWeedingRecommendation::STATUS_PENDING) {
            throw new InvalidArgumentException('Only pending weeding recommendations can be reviewed.');
        }

        $approved = $data['action'] === 'approve';

        $recommendation->update([
            'status' => $approved
                ? LibraryWeedingRecommendation::STATUS_APPROVED
                : LibraryWeedingRecommendation::STATUS_DISMISSED,
            'reviewed_by' => $userId,
            'reviewed_at' => now(),
            'review_notes' => $data['review_notes'] ?? null,
        ]);

        return $recommendation->fresh(['book', 'copy', 'reviewer']);
    }

    // ── Withdrawal / Disposal ───────────────────────────────────

    public function createWithdrawal(string $tenantId, array $data, ?string $userId): LibraryWithdrawal
    {
        $copy = LibraryBookCopy::where('tenant_id', $tenantId)->find($data['copy_id']);
        if (! $copy) {
            throw new InvalidArgumentException('Book copy not found.');
        }
        if ($copy->status === LibraryBookCopy::STATUS_WITHDRAWN) {
            throw new InvalidArgumentException('This copy is already withdrawn.');
        }
        if ($this->isCopyCurrentlyBorrowed($tenantId, $copy->id)) {
            throw new InvalidArgumentException('A borrowed copy cannot be withdrawn.');
        }
        $held = LibraryReservation::where('tenant_id', $tenantId)
            ->where('copy_id', $copy->id)
            ->where('status', LibraryReservation::STATUS_HELD)
            ->exists();
        if ($held) {
            throw new InvalidArgumentException('A copy with an active hold cannot be withdrawn.');
        }

        $recommendation = null;
        if (! empty($data['weeding_recommendation_id'])) {
            $recommendation = LibraryWeedingRecommendation::where('tenant_id', $tenantId)
                ->find($data['weeding_recommendation_id']);
            if (! $recommendation) {
                throw new InvalidArgumentException('Weeding recommendation not found.');
            }
            if ($recommendation->copy_id !== $copy->id) {
                throw new InvalidArgumentException('Weeding recommendation does not belong to this copy.');
            }
        }

        return DB::transaction(function () use ($tenantId, $data, $userId, $copy, $recommendation) {
            $oldStatus = $copy->status;
            $income = round(max(0, (float) ($data['disposal_income'] ?? 0)), 2);

            $withdrawal = LibraryWithdrawal::create([
                'tenant_id' => $tenantId,
                'copy_id' => $copy->id,
                'book_id' => $copy->book_id,
                'weeding_recommendation_id' => $recommendation?->id,
                'withdrawal_reason' => $data['withdrawal_reason'],
                'reason_notes' => $data['reason_notes'] ?? null,
                'disposal_method' => $data['disposal_method'],
                'disposal_date' => $data['disposal_date'] ?? now()->toDateString(),
                'disposal_notes' => $data['disposal_notes'] ?? null,
                'buyer_or_recipient' => $data['buyer_or_recipient'] ?? null,
                'disposal_income' => $income,
                'withdrawn_by' => $userId,
            ]);

            $copy->update([
                'status' => LibraryBookCopy::STATUS_WITHDRAWN,
                'current_borrower_id' => null,
                'expected_return_date' => null,
            ]);

            LibraryCopyHistory::create([
                'tenant_id' => $tenantId,
                'copy_id' => $copy->id,
                'action' => LibraryCopyHistory::ACTION_STATUS_CHANGE,
                'from_status' => $oldStatus,
                'to_status' => LibraryBookCopy::STATUS_WITHDRAWN,
                'notes' => 'Withdrawn ('.$data['withdrawal_reason'].', disposal: '.$data['disposal_method'].')'
                    .(($data['reason_notes'] ?? null) ? ': '.$data['reason_notes'] : ''),
                'created_by' => $userId,
            ]);

            if ($recommendation) {
                $recommendation->update([
                    'status' => LibraryWeedingRecommendation::STATUS_WITHDRAWN,
                    'reviewed_by' => $recommendation->reviewed_by ?: $userId,
                    'reviewed_at' => $recommendation->reviewed_at ?: now(),
                    'review_notes' => $recommendation->review_notes ?: ($data['reason_notes'] ?? null),
                ]);
            }

            return $withdrawal->fresh(['copy', 'book', 'recommendation', 'withdrawer:id,name_bn,name_en']);
        });
    }

    public function markDisposalIncomeRecorded(LibraryWithdrawal $withdrawal, array $data, ?string $userId): LibraryWithdrawal
    {
        if ($withdrawal->income_recorded_at) {
            throw new InvalidArgumentException('Disposal income has already been recorded.');
        }
        if ((float) $withdrawal->disposal_income <= 0) {
            throw new InvalidArgumentException('This withdrawal has no disposal income to record.');
        }

        $withdrawal->update([
            'income_recorded_at' => now(),
            'income_reference' => $data['income_reference'] ?? null,
        ]);

        return $withdrawal->fresh(['copy', 'book', 'recommendation', 'withdrawer:id,name_bn,name_en']);
    }

    // ── Purchase Recommendations ────────────────────────────────

    public function generatePurchaseRecommendations(string $tenantId, ?string $userId = null): array
    {
        $settings = $this->settings($tenantId);
        $threshold = max(0, (int) ($settings->low_stock_threshold ?? 2));

        $books = LibraryBook::where('tenant_id', $tenantId)
            ->with(['authors:id,book_id,name,name_bn,role,display_order'])
            ->withCount([
                'copies as active_copies_count' => fn ($q) => $q->whereNotIn('status', [
                    LibraryBookCopy::STATUS_WITHDRAWN,
                    LibraryBookCopy::STATUS_LOST,
                ]),
                'copies as available_copies_count' => fn ($q) => $q->where('status', LibraryBookCopy::STATUS_AVAILABLE),
            ])
            ->get();

        $activeReservations = LibraryReservation::where('tenant_id', $tenantId)
            ->whereIn('status', LibraryReservation::ACTIVE_STATUSES)
            ->get(['book_id', 'status'])
            ->groupBy('book_id');

        $recentIssues = LibraryIssue::where('tenant_id', $tenantId)
            ->whereDate('issue_date', '>=', now()->subDays(90)->toDateString())
            ->get(['book_id'])
            ->countBy('book_id');

        $existingBookIds = LibraryPurchaseRecommendation::where('tenant_id', $tenantId)
            ->whereIn('status', [
                LibraryPurchaseRecommendation::STATUS_OPEN,
                LibraryPurchaseRecommendation::STATUS_CONVERTED,
            ])
            ->whereNotNull('book_id')
            ->pluck('book_id')
            ->flip()
            ->all();

        $averagePrices = LibraryBookCopy::where('tenant_id', $tenantId)
            ->selectRaw('book_id, AVG(COALESCE(purchase_price, 0)) as avg_price')
            ->groupBy('book_id')
            ->pluck('avg_price', 'book_id');

        $created = 0;
        $highDemandCount = 0;
        $lowStockCount = 0;

        foreach ($books as $book) {
            if (isset($existingBookIds[$book->id])) {
                continue;
            }

            $activeStock = (int) $book->active_copies_count;
            $available = (int) $book->available_copies_count;
            $reservations = $activeReservations->get($book->id) ?? collect();
            $queueCount = $reservations->count();
            $waitingCount = $reservations->where('status', LibraryReservation::STATUS_WAITING)->count();
            $recentCount = (int) ($recentIssues[$book->id] ?? 0);

            $highDemand = $queueCount >= 2 || ($queueCount >= 1 && $available === 0);
            $lowStock = ! $highDemand && $activeStock > 0 && $available <= $threshold;

            if (! $highDemand && ! $lowStock) {
                continue;
            }

            $demandScore = round(($queueCount * 3) + (min($recentCount, 20) * 0.5), 2);
            $demandIndicator = $demandScore >= 6 ? 'high' : ($demandScore >= 2 ? 'medium' : 'low');
            $recommendedQty = $highDemand
                ? max(2, min(20, $queueCount - $available))
                : max(1, min(20, ($threshold + 1) - $available));

            $unitCost = round((float) ($averagePrices[$book->id] ?? 0), 2);
            $totalCost = round($recommendedQty * $unitCost, 2);

            if ($highDemand) {
                $priority = ($queueCount >= 3 || $available === 0) ? 'high' : 'medium';
                $reason = "High demand: {$queueCount} active reservation(s) ({$waitingCount} waiting) with {$available} available copy(ies).";
                $source = LibraryPurchaseRecommendation::SOURCE_HIGH_DEMAND;
                $highDemandCount++;
            } else {
                $priority = $available === 0 ? 'high' : 'medium';
                $reason = "Low stock: {$available} available copy(ies) at or below threshold of {$threshold} (active stock: {$activeStock}).";
                $source = LibraryPurchaseRecommendation::SOURCE_LOW_STOCK;
                $lowStockCount++;
            }

            $author = $book->authors->where('role', 'author')->first();

            LibraryPurchaseRecommendation::create([
                'tenant_id' => $tenantId,
                'book_id' => $book->id,
                'title' => $book->displayTitle(),
                'author' => $author?->name ?: $author?->name_bn,
                'isbn' => $book->isbn13 ?: $book->isbn10,
                'subject' => $book->subject,
                'class_level' => $book->class_level,
                'source' => $source,
                'current_stock' => $activeStock,
                'available_copies' => $available,
                'reservation_queue_count' => $queueCount,
                'demand_indicator' => $demandIndicator,
                'demand_score' => $demandScore,
                'recommended_quantity' => $recommendedQty,
                'estimated_unit_cost' => $unitCost,
                'estimated_total_cost' => $totalCost,
                'priority' => $priority,
                'reason' => $reason,
                'status' => LibraryPurchaseRecommendation::STATUS_OPEN,
                'recommended_by' => $userId,
            ]);

            $created++;
        }

        return [
            'books_evaluated' => $books->count(),
            'recommendations_created' => $created,
            'high_demand' => $highDemandCount,
            'low_stock' => $lowStockCount,
            'low_stock_threshold' => $threshold,
        ];
    }

    public function createManualRecommendation(string $tenantId, array $data, ?string $userId): LibraryPurchaseRecommendation
    {
        $book = null;
        if (! empty($data['book_id'])) {
            $book = LibraryBook::where('tenant_id', $tenantId)
                ->with('authors')
                ->find($data['book_id']);
            if (! $book) {
                throw new InvalidArgumentException('Book not found.');
            }
        }

        $title = trim((string) ($data['title'] ?? $book?->displayTitle() ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('Title is required.');
        }

        $author = $data['author'] ?? null;
        if (! $author && $book) {
            $author = $book->authors->where('role', 'author')->first()?->name;
        }

        $quantity = max(1, (int) ($data['recommended_quantity'] ?? 1));
        $unitCost = round(max(0, (float) ($data['estimated_unit_cost'] ?? 0)), 2);
        $priority = $data['priority'] ?? 'medium';
        $source = $data['source'];

        $activeStock = 0;
        $available = 0;
        if ($book) {
            $activeStock = LibraryBookCopy::where('tenant_id', $tenantId)
                ->where('book_id', $book->id)
                ->whereNotIn('status', [LibraryBookCopy::STATUS_WITHDRAWN, LibraryBookCopy::STATUS_LOST])
                ->count();
            $available = LibraryBookCopy::where('tenant_id', $tenantId)
                ->where('book_id', $book->id)
                ->where('status', LibraryBookCopy::STATUS_AVAILABLE)
                ->count();
        }

        return LibraryPurchaseRecommendation::create([
            'tenant_id' => $tenantId,
            'book_id' => $book?->id,
            'title' => $title,
            'author' => $author,
            'isbn' => $data['isbn'] ?? ($book?->isbn13 ?: $book?->isbn10),
            'subject' => $data['subject'] ?? $book?->subject,
            'class_level' => $data['class_level'] ?? $book?->class_level,
            'source' => $source,
            'current_stock' => $activeStock,
            'available_copies' => $available,
            'reservation_queue_count' => $book
                ? LibraryReservation::where('tenant_id', $tenantId)
                    ->where('book_id', $book->id)
                    ->whereIn('status', LibraryReservation::ACTIVE_STATUSES)
                    ->count()
                : 0,
            'demand_indicator' => $priority === 'high' ? 'high' : 'medium',
            'demand_score' => 0,
            'recommended_quantity' => $quantity,
            'estimated_unit_cost' => $unitCost,
            'estimated_total_cost' => round($quantity * $unitCost, 2),
            'priority' => $priority,
            'reason' => $data['reason'] ?? null,
            'status' => LibraryPurchaseRecommendation::STATUS_OPEN,
            'recommended_by' => $userId,
        ])->fresh(['book', 'requester:id,name_bn,name_en']);
    }

    public function dismissRecommendation(LibraryPurchaseRecommendation $recommendation): LibraryPurchaseRecommendation
    {
        if ($recommendation->status !== LibraryPurchaseRecommendation::STATUS_OPEN) {
            throw new InvalidArgumentException('Only open purchase recommendations can be dismissed.');
        }

        $recommendation->update(['status' => LibraryPurchaseRecommendation::STATUS_DISMISSED]);

        return $recommendation->fresh(['book', 'requester:id,name_bn,name_en']);
    }

    public function recommendationReport(string $tenantId, array $filters = []): array
    {
        $query = LibraryPurchaseRecommendation::where('tenant_id', $tenantId)
            ->with('book:id,title_bn,title_en');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }
        if (! empty($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }
        if (! empty($filters['demand_indicator'])) {
            $query->where('demand_indicator', $filters['demand_indicator']);
        }

        $recommendations = $query->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END")
            ->orderByDesc('demand_score')
            ->orderByDesc('created_at')
            ->get();

        $rows = $recommendations->map(fn (LibraryPurchaseRecommendation $r) => [
            'id' => $r->id,
            'book_id' => $r->book_id,
            'title' => $r->title,
            'author' => $r->author,
            'isbn' => $r->isbn,
            'subject' => $r->subject,
            'class_level' => $r->class_level,
            'source' => $r->source,
            'current_stock' => $r->current_stock,
            'available_copies' => $r->available_copies,
            'reservation_queue_count' => $r->reservation_queue_count,
            'demand_indicator' => $r->demand_indicator,
            'recommended_quantity' => $r->recommended_quantity,
            'estimated_unit_cost' => (float) $r->estimated_unit_cost,
            'estimated_total_cost' => (float) $r->estimated_total_cost,
            'priority' => $r->priority,
            'reason' => $r->reason,
            'status' => $r->status,
        ])->values()->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'rows' => $rows,
            'totals' => [
                'recommendations' => count($rows),
                'total_quantity' => array_sum(array_column($rows, 'recommended_quantity')),
                'estimated_total_cost' => round(array_sum(array_column($rows, 'estimated_total_cost')), 2),
            ],
        ];
    }

    // ── Purchase Requests ───────────────────────────────────────

    public function createPurchaseRequest(string $tenantId, array $data, ?string $requesterId): LibraryPurchaseRequest
    {
        $recommendation = LibraryPurchaseRecommendation::where('tenant_id', $tenantId)
            ->find($data['recommendation_id']);
        if (! $recommendation) {
            throw new InvalidArgumentException('Purchase recommendation not found.');
        }
        if ($recommendation->status === LibraryPurchaseRecommendation::STATUS_DISMISSED) {
            throw new InvalidArgumentException('A dismissed recommendation cannot be converted to a purchase request.');
        }
        if (in_array($recommendation->status, [
            LibraryPurchaseRecommendation::STATUS_CONVERTED,
            LibraryPurchaseRecommendation::STATUS_FULFILLED,
        ], true)) {
            throw new InvalidArgumentException('This recommendation has already been converted to a purchase request.');
        }

        return DB::transaction(function () use ($tenantId, $data, $requesterId, $recommendation) {
            $quantity = max(1, (int) $recommendation->recommended_quantity);
            $unitCost = (float) $recommendation->estimated_unit_cost;
            $total = round($quantity * $unitCost, 2);

            $request = LibraryPurchaseRequest::create([
                'tenant_id' => $tenantId,
                'request_number' => $this->generateRequestNumber($tenantId),
                'recommendation_id' => $recommendation->id,
                'requested_by' => $requesterId,
                'requested_at' => now(),
                'priority' => $recommendation->priority,
                'status' => LibraryPurchaseRequest::STATUS_PENDING,
                'total_estimated_cost' => $total,
                'notes' => $data['notes'] ?? null,
            ]);

            LibraryPurchaseRequestItem::create([
                'tenant_id' => $tenantId,
                'purchase_request_id' => $request->id,
                'book_id' => $recommendation->book_id,
                'title' => $recommendation->title,
                'author' => $recommendation->author,
                'isbn' => $recommendation->isbn,
                'subject' => $recommendation->subject,
                'quantity' => $quantity,
                'estimated_unit_cost' => $unitCost,
                'estimated_total_cost' => $total,
                'received_quantity' => 0,
            ]);

            $recommendation->update(['status' => LibraryPurchaseRecommendation::STATUS_CONVERTED]);

            return $request->fresh(['items', 'recommendation', 'requester:id,name_bn,name_en']);
        });
    }

    public function approvePurchaseRequest(LibraryPurchaseRequest $request, array $data, ?string $approverId): LibraryPurchaseRequest
    {
        if ($request->status !== LibraryPurchaseRequest::STATUS_PENDING) {
            throw new InvalidArgumentException('Only pending purchase requests can be approved.');
        }

        $reference = $data['procurement_reference'] ?? ('LIB-PROC-'.$request->request_number);

        $request->update([
            'status' => LibraryPurchaseRequest::STATUS_APPROVED,
            'approved_by' => $approverId,
            'approved_at' => now(),
            'sent_to_procurement_at' => now(),
            'procurement_reference' => $reference,
        ]);

        return $request->fresh(['items', 'recommendation', 'approver:id,name_bn,name_en']);
    }

    public function rejectPurchaseRequest(LibraryPurchaseRequest $request, array $data, ?string $reviewerId): LibraryPurchaseRequest
    {
        if ($request->status !== LibraryPurchaseRequest::STATUS_PENDING) {
            throw new InvalidArgumentException('Only pending purchase requests can be rejected.');
        }
        if (empty($data['rejection_reason'])) {
            throw new InvalidArgumentException('A rejection reason is required.');
        }

        return DB::transaction(function () use ($request, $data, $reviewerId) {
            $request->update([
                'status' => LibraryPurchaseRequest::STATUS_REJECTED,
                'approved_by' => $reviewerId,
                'approved_at' => now(),
                'rejection_reason' => $data['rejection_reason'],
            ]);

            if ($request->recommendation_id) {
                LibraryPurchaseRecommendation::where('id', $request->recommendation_id)
                    ->where('status', LibraryPurchaseRecommendation::STATUS_CONVERTED)
                    ->update(['status' => LibraryPurchaseRecommendation::STATUS_OPEN]);
            }

            return $request->fresh(['items', 'recommendation', 'approver:id,name_bn,name_en']);
        });
    }

    public function receivePurchaseRequest(LibraryPurchaseRequest $request, array $data, ?string $receiverId): LibraryPurchaseRequest
    {
        if ($request->status !== LibraryPurchaseRequest::STATUS_APPROVED) {
            throw new InvalidArgumentException('Only approved purchase requests can be received.');
        }

        return DB::transaction(function () use ($request, $data, $receiverId) {
            $items = LibraryPurchaseRequestItem::where('purchase_request_id', $request->id)->get();
            if ($items->isEmpty()) {
                throw new InvalidArgumentException('Purchase request has no items to receive.');
            }

            $payloads = collect($data['items'] ?? [])->keyBy('id');
            $tenantId = $request->tenant_id;
            $purchaseDate = $data['purchase_date'] ?? now()->toDateString();
            $vendorName = $data['vendor_name'] ?? null;

            foreach ($items as $item) {
                $payload = $payloads->get($item->id, []);
                $remaining = max(0, (int) $item->quantity - (int) $item->received_quantity);
                $receiveQty = array_key_exists('received_quantity', $payload) && $payload['received_quantity'] !== null
                    ? (int) $payload['received_quantity']
                    : $remaining;
                $receiveQty = max(0, min($receiveQty, $remaining));
                if ($receiveQty === 0) {
                    continue;
                }

                $actualUnitCost = round(max(0, (float) (
                    $payload['actual_unit_cost']
                    ?? $data['actual_unit_cost']
                    ?? $item->actual_unit_cost
                    ?? $item->estimated_unit_cost
                )), 2);

                $book = $item->book_id
                    ? LibraryBook::where('tenant_id', $tenantId)->find($item->book_id)
                    : null;

                if (! $book && $item->isbn) {
                    $isbn = preg_replace('/[^0-9Xx]/', '', $item->isbn);
                    $book = LibraryBook::where('tenant_id', $tenantId)
                        ->where(function ($q) use ($isbn) {
                            $q->where('isbn13', $isbn)->orWhere('isbn10', $isbn);
                        })
                        ->first();
                }

                if (! $book) {
                    $isbn = $item->isbn ? preg_replace('/[^0-9Xx]/', '', $item->isbn) : null;
                    $book = LibraryBook::create([
                        'tenant_id' => $tenantId,
                        'title_en' => $item->title,
                        'isbn13' => $isbn && strlen($isbn) === 13 ? $isbn : null,
                        'isbn10' => $isbn && strlen($isbn) === 10 ? $isbn : null,
                        'subject' => $item->subject,
                        'created_by' => $receiverId,
                    ]);
                    if ($item->author) {
                        LibraryBookAuthor::create([
                            'tenant_id' => $tenantId,
                            'book_id' => $book->id,
                            'name' => $item->author,
                            'role' => 'author',
                            'display_order' => 1,
                        ]);
                    }
                }

                $nextCopyNumber = (int) LibraryBookCopy::where('tenant_id', $tenantId)
                    ->where('book_id', $book->id)
                    ->max('copy_number') + 1;

                for ($i = 0; $i < $receiveQty; $i++) {
                    $accession = $this->generateAccessionNumber($tenantId);
                    $copy = LibraryBookCopy::create([
                        'tenant_id' => $tenantId,
                        'book_id' => $book->id,
                        'accession_number' => $accession,
                        'accession_date' => $purchaseDate,
                        'copy_number' => $nextCopyNumber,
                        'purchase_price' => $actualUnitCost,
                        'purchase_date' => $purchaseDate,
                        'vendor_name' => $vendorName ?? ($payload['vendor_name'] ?? null),
                        'source' => 'purchased',
                        'condition' => 'new',
                        'status' => LibraryBookCopy::STATUS_AVAILABLE,
                        'barcode' => LibraryBookCopy::generateBarcodeValue($tenantId, 'CODE128', $accession),
                        'barcode_format' => 'CODE128',
                        'qr_code' => LibraryBookCopy::generateQrToken($tenantId),
                        'created_by' => $receiverId,
                    ]);
                    $nextCopyNumber++;

                    LibraryCopyHistory::create([
                        'tenant_id' => $tenantId,
                        'copy_id' => $copy->id,
                        'action' => LibraryCopyHistory::ACTION_CREATED,
                        'to_status' => LibraryBookCopy::STATUS_AVAILABLE,
                        'notes' => 'Added via purchase request '.$request->request_number.($vendorName ? ' (vendor: '.$vendorName.')' : ''),
                        'created_by' => $receiverId,
                    ]);
                }

                $item->update([
                    'book_id' => $book->id,
                    'received_quantity' => (int) $item->received_quantity + $receiveQty,
                    'actual_unit_cost' => $actualUnitCost,
                    'notes' => $payload['notes'] ?? $item->notes,
                ]);
            }

            $items = LibraryPurchaseRequestItem::where('purchase_request_id', $request->id)->get();
            $allReceived = $items->every(fn (LibraryPurchaseRequestItem $i) => (int) $i->received_quantity >= (int) $i->quantity);

            $updates = ['received_by' => $receiverId];
            if ($allReceived) {
                $updates['status'] = LibraryPurchaseRequest::STATUS_COMPLETED;
                $updates['completed_at'] = now();
            }
            $request->update($updates);

            if ($allReceived && $request->recommendation_id) {
                LibraryPurchaseRecommendation::where('id', $request->recommendation_id)
                    ->update(['status' => LibraryPurchaseRecommendation::STATUS_FULFILLED]);
            }

            return $request->fresh(['items', 'recommendation', 'receiver:id,name_bn,name_en']);
        });
    }

    // ── Helpers ─────────────────────────────────────────────────

    public function refreshTenantRecommendations(string $tenantId): array
    {
        $weeding = $this->generateWeedingRecommendations($tenantId);
        $purchase = $this->generatePurchaseRecommendations($tenantId);

        return [
            'weeding_created' => $weeding['recommendations_created'],
            'purchase_created' => $purchase['recommendations_created'],
            'weeding' => $weeding,
            'purchase' => $purchase,
        ];
    }

    private function generateRequestNumber(string $tenantId): string
    {
        $prefix = 'PR-'.now()->format('Y').'-';
        $last = LibraryPurchaseRequest::where('tenant_id', $tenantId)
            ->where('request_number', 'like', $prefix.'%')
            ->orderByDesc('request_number')
            ->value('request_number');

        $next = 1;
        if ($last && str_starts_with($last, $prefix)) {
            $next = ((int) substr($last, strlen($prefix))) + 1;
        }

        do {
            $candidate = $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $next++;
        } while (LibraryPurchaseRequest::where('tenant_id', $tenantId)->where('request_number', $candidate)->exists());

        return $candidate;
    }

    private function generateAccessionNumber(string $tenantId): string
    {
        $prefix = 'ACC-'.now()->format('Y').'-';
        $last = LibraryBookCopy::where('tenant_id', $tenantId)
            ->where('accession_number', 'like', $prefix.'%')
            ->orderByDesc('accession_number')
            ->value('accession_number');

        $next = 1;
        if ($last && str_starts_with($last, $prefix)) {
            $next = ((int) substr($last, strlen($prefix))) + 1;
        }

        do {
            $candidate = $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
            $next++;
        } while (LibraryBookCopy::where('tenant_id', $tenantId)->where('accession_number', $candidate)->exists());

        return $candidate;
    }

    private function daysSince(Carbon $date): int
    {
        return max(0, (int) round(abs($date->copy()->startOfDay()->diffInDays(now()->startOfDay()))));
    }
}
