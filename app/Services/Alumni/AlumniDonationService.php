<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniContact;
use App\Models\AlumniDonation;
use App\Models\AlumniDonationCampaign;
use App\Models\AlumniDonationDuplicateReceiptRequest;
use App\Models\AlumniDonationReceipt;
use App\Models\AlumniDonationRecurring;
use App\Models\AlumniDonationTaxCertificate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Accounting\AccountingIncomeService;
use App\Services\Alumni\Concerns\AlumniHelpers;
use App\Services\Certificate\CertificateQrService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AlumniDonationService
{
    use AlumniHelpers;

    public function __construct(
        protected AlumniDonationCampaignService $campaigns,
        protected AccountingIncomeService $income
    ) {
    }

    public function meta(): array
    {
        return [
            'donation_types' => $this->keyOptions(AlumniDonation::TYPES),
            'recurring_frequencies' => $this->keyOptions(AlumniDonation::FREQUENCIES),
            'payment_methods' => $this->keyOptions(AlumniDonation::PAYMENT_METHODS),
            'online_payment_methods' => AlumniDonation::ONLINE_METHODS,
            'in_kind_categories' => $this->keyOptions(AlumniDonation::IN_KIND_CATEGORIES),
            'payment_statuses' => $this->keyOptions(AlumniDonation::PAYMENT_STATUSES),
            'preset_amounts' => [500, 1000, 2000, 5000],
            'duplicate_request_statuses' => $this->keyOptions(AlumniDonationDuplicateReceiptRequest::STATUSES),
            'tax_certificate_types' => $this->keyOptions(AlumniDonationTaxCertificate::TYPES),
            'recurring_statuses' => $this->keyOptions(AlumniDonationRecurring::STATUSES),
            'corporate_agreement_threshold' => 50000,
            'anonymous_display_name' => 'Anonymous Donor',
        ];
    }

    /**
     * Create a donation (one-time, recurring or in-kind) from admin, portal or public.
     */
    public function createDonation(string $tenantId, array $data, User|AlumniAccount|null $actor = null, bool $strictActive = true): array
    {
        $campaignId = trim((string) ($data['campaign_id'] ?? ''));
        if ($campaignId === '') {
            $this->fail('Campaign is required.', 'campaign_id');
        }
        $campaign = $this->campaigns->findCampaign($tenantId, $campaignId);
        if ($strictActive && $campaign->status !== AlumniDonationCampaign::STATUS_ACTIVE) {
            $this->fail('Donations can only be made to active campaigns.', 'campaign_id');
        }
        if (! $strictActive && in_array($campaign->status, [AlumniDonationCampaign::STATUS_DRAFT, AlumniDonationCampaign::STATUS_CANCELLED], true)) {
            $this->fail('Donations cannot be recorded for draft or cancelled campaigns.', 'campaign_id');
        }

        $type = (string) ($data['donation_type'] ?? AlumniDonation::TYPE_ONE_TIME);
        if (! isset(AlumniDonation::TYPES[$type])) {
            $this->fail('Donation type must be one_time, recurring or in_kind.', 'donation_type');
        }

        $frequency = null;
        if ($type === AlumniDonation::TYPE_RECURRING) {
            if (! $campaign->is_recurring) {
                $this->fail('This campaign does not accept recurring donations.', 'donation_type');
            }
            $frequency = (string) ($data['recurring_frequency'] ?? $campaign->recurring_frequency ?? '');
            if (! isset(AlumniDonation::FREQUENCIES[$frequency])) {
                $this->fail('Recurring frequency must be monthly, quarterly or annual.', 'recurring_frequency');
            }
        }

        $isInKind = $type === AlumniDonation::TYPE_IN_KIND;
        $paymentMethod = $isInKind
            ? AlumniDonation::METHOD_IN_KIND
            : (string) ($data['payment_method'] ?? '');
        if (! isset(AlumniDonation::PAYMENT_METHODS[$paymentMethod])) {
            $this->fail('Payment method is invalid.', 'payment_method');
        }
        if ($isInKind && $paymentMethod !== AlumniDonation::METHOD_IN_KIND) {
            $paymentMethod = AlumniDonation::METHOD_IN_KIND;
        }
        if (! $isInKind && $paymentMethod === AlumniDonation::METHOD_IN_KIND) {
            $this->fail('In-kind donations must use the in_kind donation type.', 'payment_method');
        }

        $amount = 0.0;
        $inKindCategory = null;
        $inKindDescription = null;
        $estimatedValue = null;
        if ($isInKind) {
            $inKindCategory = (string) ($data['in_kind_category'] ?? '');
            if (! isset(AlumniDonation::IN_KIND_CATEGORIES[$inKindCategory])) {
                $this->fail('In-kind category must be books, equipment, furniture or other.', 'in_kind_category');
            }
            $inKindDescription = trim((string) ($data['in_kind_description'] ?? $data['description'] ?? ''));
            if ($inKindDescription === '') {
                $this->fail('In-kind donation description is required.', 'in_kind_description');
            }
            $estimatedValue = round((float) ($data['estimated_value'] ?? $data['amount'] ?? 0), 2);
            if ($estimatedValue <= 0) {
                $this->fail('Estimated value must be greater than zero for in-kind donations.', 'estimated_value');
            }
            $amount = $estimatedValue;
        } else {
            $amount = round((float) ($data['amount'] ?? 0), 2);
            if ($amount <= 0) {
                $this->fail('Donation amount must be greater than zero.', 'amount');
            }
        }

        $alumni = null;
        $alumniId = null;
        $accountId = null;
        $account = null;
        if ($actor instanceof AlumniAccount) {
            $account = $actor;
            $alumniId = $actor->alumni_id;
            $accountId = $actor->id;
            if ($alumniId) {
                $alumni = Alumni::where('tenant_id', $tenantId)->find($alumniId);
            }
        } elseif (! empty($data['alumni_id']) && $actor instanceof User) {
            $alumni = Alumni::where('tenant_id', $tenantId)->find($data['alumni_id']);
            $alumniId = $alumni?->id;
        }

        $donorName = trim((string) ($data['donor_name'] ?? ''));
        if ($donorName === '' && $alumni) {
            $donorName = (string) ($alumni->full_name_en ?: $alumni->full_name_bn ?: '');
        }
        if ($donorName === '') {
            $this->fail('Donor name is required.', 'donor_name');
        }
        if (mb_strlen($donorName) > 200) {
            $this->fail('Donor name must not exceed 200 characters.', 'donor_name');
        }

        $contact = $alumni ? AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first() : null;
        $email = trim((string) ($data['donor_email'] ?? $data['email'] ?? ''));
        if ($email === '' && $account) {
            $email = trim((string) ($account->email ?? ''));
        }
        if ($email === '' && $contact) {
            $email = trim((string) ($contact->email_personal ?: $contact->email_professional ?: ''));
        }
        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail('A valid donor email address is required.', 'donor_email');
        }
        if ($email === '' && in_array($type, [AlumniDonation::TYPE_ONE_TIME, AlumniDonation::TYPE_RECURRING], true)) {
            $this->fail('Donor email is required for online donations.', 'donor_email');
        }

        $mobile = trim((string) ($data['donor_mobile'] ?? $data['mobile'] ?? ''));
        if ($mobile === '' && $account) {
            $mobile = trim((string) ($account->mobile ?? ''));
        }
        if ($mobile === '' && $contact) {
            $mobile = trim((string) ($contact->mobile_primary ?? ''));
        }
        if ($mobile !== '' && ! preg_match('/^[0-9+\-\s]{6,20}$/', $mobile)) {
            $this->fail('Donor mobile number must be 6 to 20 digits and may include +, - or spaces.', 'donor_mobile');
        }

        $organization = trim((string) ($data['organization'] ?? ''));
        $organization = $organization !== '' ? $organization : null;

        $batchYear = $data['batch_year'] ?? $alumni?->graduation_year;
        if ($batchYear !== null && $batchYear !== '') {
            $batchYear = (int) $batchYear;
            if ($batchYear < 1900 || $batchYear > ((int) now()->year + 1)) {
                $this->fail('Batch year is invalid.', 'batch_year');
            }
        } else {
            $batchYear = null;
        }

        $isAnonymous = $this->boolValue($data['is_anonymous'] ?? false);
        $isCorporate = $this->boolValue($data['is_corporate'] ?? false);
        $companyName = null;
        $companyRegistration = null;
        $authorizedName = null;
        $authorizedDesignation = null;
        $authorizedEmail = null;
        $authorizedMobile = null;
        $agreementReference = null;
        $agreementDocumentUrl = null;
        if ($isCorporate) {
            $companyName = trim((string) ($data['company_name'] ?? ''));
            $companyRegistration = trim((string) ($data['company_registration_number'] ?? ''));
            $authorizedName = trim((string) ($data['authorized_person_name'] ?? ''));
            $authorizedDesignation = trim((string) ($data['authorized_person_designation'] ?? ''));
            $authorizedEmail = trim((string) ($data['authorized_person_email'] ?? ''));
            $authorizedMobile = trim((string) ($data['authorized_person_mobile'] ?? ''));
            $agreementReference = trim((string) ($data['agreement_reference'] ?? ''));
            $agreementDocumentUrl = trim((string) ($data['agreement_document_url'] ?? ''));
            if ($companyName === '') {
                $this->fail('Company name is required for corporate donations.', 'company_name');
            }
            if ($companyRegistration === '') {
                $this->fail('Company registration number is required for corporate donations.', 'company_registration_number');
            }
            if ($authorizedName === '') {
                $this->fail('Authorized person name is required for corporate donations.', 'authorized_person_name');
            }
            if ($agreementReference === '' && $agreementDocumentUrl === '' && $amount >= 50000) {
                $this->fail('Agreement reference or document is required for corporate donations of 50,000 or more.', 'agreement_reference');
            }
            $companyRegistration = $companyRegistration !== '' ? $companyRegistration : null;
            $authorizedDesignation = $authorizedDesignation !== '' ? $authorizedDesignation : null;
            $authorizedEmail = $authorizedEmail !== '' ? $authorizedEmail : null;
            $authorizedMobile = $authorizedMobile !== '' ? $authorizedMobile : null;
            $agreementReference = $agreementReference !== '' ? $agreementReference : null;
            $agreementDocumentUrl = $agreementDocumentUrl !== '' ? $agreementDocumentUrl : null;
        }

        $taxApplicable = $this->boolValue($data['tax_exemption_applicable'] ?? false);
        $taxNumber = trim((string) ($data['tax_number'] ?? ''));
        $donorTin = trim((string) ($data['donor_tin'] ?? ''));
        $taxNumber = $taxNumber !== '' ? $taxNumber : null;
        $donorTin = $donorTin !== '' ? $donorTin : null;

        $autoConfirm = array_key_exists('auto_confirm', $data) ? $this->boolValue($data['auto_confirm']) : true;
        if ($isInKind) {
            $autoConfirm = true;
        }
        $transactionId = trim((string) ($data['transaction_id'] ?? ''));
        $transactionId = $transactionId !== '' ? $transactionId : null;
        $paidAt = ! empty($data['paid_at']) ? Carbon::parse($data['paid_at']) : null;
        $userId = $actor instanceof User ? $actor->id : null;

        $donation = DB::transaction(function () use (
            $tenantId, $campaign, $type, $frequency, $isInKind, $paymentMethod, $amount, $inKindCategory,
            $inKindDescription, $estimatedValue, $alumniId, $accountId, $donorName, $email, $mobile,
            $organization, $batchYear, $isAnonymous, $isCorporate, $companyName, $companyRegistration,
            $authorizedName, $authorizedDesignation, $authorizedEmail, $authorizedMobile, $agreementReference,
            $agreementDocumentUrl, $taxApplicable, $taxNumber, $donorTin, $transactionId, $data, $userId, $actor
        ) {
            $donationNumber = $this->nextDonationNumber($tenantId);
            $donation = AlumniDonation::create([
                'tenant_id' => $tenantId,
                'campaign_id' => $campaign->id,
                'alumni_id' => $alumniId,
                'account_id' => $accountId,
                'donation_number' => $donationNumber,
                'donor_name' => $donorName,
                'donor_email' => $email !== '' ? $email : null,
                'donor_mobile' => $mobile !== '' ? $mobile : null,
                'organization' => $organization,
                'batch_year' => $batchYear,
                'message' => isset($data['message']) && trim((string) $data['message']) !== '' ? trim((string) $data['message']) : null,
                'is_anonymous' => $isAnonymous,
                'is_corporate' => $isCorporate,
                'company_name' => $companyName,
                'company_registration_number' => $companyRegistration,
                'authorized_person_name' => $authorizedName,
                'authorized_person_designation' => $authorizedDesignation,
                'authorized_person_email' => $authorizedEmail,
                'authorized_person_mobile' => $authorizedMobile,
                'agreement_reference' => $agreementReference,
                'agreement_document_url' => $agreementDocumentUrl,
                'donation_type' => $type,
                'recurring_frequency' => $frequency,
                'in_kind_category' => $inKindCategory,
                'in_kind_description' => $inKindDescription,
                'estimated_value' => $estimatedValue,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'transaction_id' => $transactionId,
                'payment_status' => AlumniDonation::PAYMENT_STATUS_PENDING,
                'status' => AlumniDonation::PAYMENT_STATUS_PENDING,
                'tax_exemption_applicable' => $taxApplicable,
                'tax_number' => $taxNumber,
                'donor_tin' => $donorTin,
                'accounting_sync_status' => $isInKind ? 'skipped' : 'pending',
                'accounting_fund_id' => $campaign->accounting_fund_id,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
                'metadata' => is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            if ($type === AlumniDonation::TYPE_RECURRING) {
                $recurring = AlumniDonationRecurring::create([
                    'tenant_id' => $tenantId,
                    'campaign_id' => $campaign->id,
                    'alumni_id' => $alumniId,
                    'account_id' => $accountId,
                    'initial_donation_id' => $donation->id,
                    'last_donation_id' => $donation->id,
                    'donor_name' => $donorName,
                    'donor_email' => $email !== '' ? $email : null,
                    'donor_mobile' => $mobile !== '' ? $mobile : null,
                    'amount' => $amount,
                    'frequency' => $frequency,
                    'start_date' => now()->toDateString(),
                    'next_due_date' => $this->nextDueDate((string) $frequency),
                    'status' => AlumniDonationRecurring::STATUS_ACTIVE,
                    'payment_method' => $paymentMethod,
                    'total_collected' => 0,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
                $donation->update(['recurring_id' => $recurring->id]);
            }

            $this->donationAuditLog(
                $tenantId,
                $actor,
                'alumni_donation_created',
                'alumni_donation',
                $donation->id,
                null,
                [
                    'donation_number' => $donation->donation_number,
                    'campaign_id' => $campaign->id,
                    'amount' => $amount,
                    'donation_type' => $type,
                    'payment_method' => $paymentMethod,
                ],
                $campaign->id,
                $donation->id
            );

            return $donation;
        });

        if ($autoConfirm) {
            return $this->confirmDonation($tenantId, $donation->id, array_filter([
                'transaction_id' => $transactionId,
                'paid_at' => $paidAt ? $paidAt->toIso8601String() : null,
            ], fn ($v) => $v !== null), $actor);
        }

        return $this->show($tenantId, $donation->id);
    }

    /**
     * Confirm a pending donation, sync with accounting, update campaign totals,
     * generate + distribute receipt and tax certificate, and celebrate milestones.
     */
    public function confirmDonation(string $tenantId, string $donationId, array $data = [], User|AlumniAccount|null $actor = null): array
    {
        $donation = $this->findDonation($tenantId, $donationId);
        if (in_array($donation->status, ['paid', 'confirmed', 'completed'], true)) {
            return $this->show($tenantId, $donation->id);
        }
        if (in_array($donation->status, ['cancelled'], true) || $donation->payment_status === AlumniDonation::PAYMENT_STATUS_CANCELLED) {
            $this->fail('Cancelled donations cannot be confirmed.', 'status');
        }
        $campaign = $this->campaigns->findCampaign($tenantId, $donation->campaign_id);
        $userId = $actor instanceof User ? $actor->id : null;

        $confirmed = DB::transaction(function () use ($tenantId, $donationId, $data, $actor, $userId) {
            $record = AlumniDonation::where('tenant_id', $tenantId)->lockForUpdate()->find($donationId);
            if (! $record) {
                abort(404);
            }
            if (in_array($record->status, ['paid', 'confirmed', 'completed'], true)) {
                return $record;
            }
            $old = $record->only(['status', 'payment_status', 'paid_at', 'transaction_id', 'accounting_sync_status']);
            $paidAt = ! empty($data['paid_at']) ? Carbon::parse($data['paid_at']) : now();
            $transactionId = trim((string) ($data['transaction_id'] ?? $record->transaction_id ?? ''));
            if ($transactionId === '') {
                $transactionId = 'TXN-'.strtoupper(Str::random(10));
            }
            $amount = $record->donation_type === AlumniDonation::TYPE_IN_KIND
                ? round((float) ($record->estimated_value ?: $record->amount), 2)
                : round((float) $record->amount, 2);

            $record->update([
                'amount' => $amount,
                'transaction_id' => $transactionId,
                'payment_status' => AlumniDonation::PAYMENT_STATUS_PAID,
                'status' => 'paid',
                'paid_at' => $paidAt,
                'updated_by' => $userId ?? $record->updated_by,
            ]);

            $campaign = $this->campaigns->findCampaign($tenantId, $record->campaign_id);
            if ($record->donation_type === AlumniDonation::TYPE_IN_KIND) {
                $record->update(['accounting_sync_status' => 'skipped', 'accounting_sync_error' => null]);
            } else {
                $record = $this->syncAccounting($record->fresh(), $campaign, $userId);
            }

            $this->applyPaidDonationToCampaign($record, $campaign->fresh());
            if ($record->donation_type === AlumniDonation::TYPE_RECURRING && $record->recurring_id) {
                $this->applyRecurringOnConfirm($record);
            }

            $this->donationAuditLog(
                $tenantId,
                $actor,
                'alumni_donation_confirmed',
                'alumni_donation',
                $record->id,
                $old,
                [
                    'status' => 'paid',
                    'amount' => $amount,
                    'transaction_id' => $transactionId,
                    'accounting_sync_status' => $record->accounting_sync_status,
                ],
                $record->campaign_id,
                $record->id
            );

            return $record->fresh();
        });

        $receipt = $this->generateReceiptForDonation($confirmed, $actor);
        if ($receipt) {
            $this->distributeReceipt($receipt, $confirmed, $actor);
        }
        if ($confirmed->tax_exemption_applicable) {
            $this->taxCertificateForDonation($confirmed, $actor);
        }
        $campaign->refresh();
        $this->campaigns->processMilestones($campaign, $actor instanceof User ? $actor : null);

        return $this->show($tenantId, $confirmed->id);
    }

    public function cancelDonation(string $tenantId, string $donationId, array $data = [], User|AlumniAccount|null $actor = null): array
    {
        $donation = $this->findDonation($tenantId, $donationId);
        if (in_array($donation->status, ['paid', 'confirmed', 'completed'], true)) {
            $this->fail('Paid donations cannot be cancelled. Use refund handling in accounting if required.', 'status');
        }
        if ($donation->status === 'cancelled') {
            return $this->show($tenantId, $donation->id);
        }
        $old = $donation->only(['status', 'payment_status']);
        $reason = trim((string) ($data['reason'] ?? ''));
        $donation->update([
            'status' => 'cancelled',
            'payment_status' => AlumniDonation::PAYMENT_STATUS_CANCELLED,
            'notes' => $reason !== '' ? $reason : $donation->notes,
            'updated_by' => $actor instanceof User ? $actor->id : $donation->updated_by,
        ]);
        if ($donation->recurring_id) {
            $recurring = AlumniDonationRecurring::where('tenant_id', $tenantId)->find($donation->recurring_id);
            if ($recurring && $recurring->status !== AlumniDonationRecurring::STATUS_CANCELLED) {
                $recurring->update([
                    'status' => AlumniDonationRecurring::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancel_reason' => $reason !== '' ? $reason : 'Initial donation cancelled.',
                ]);
            }
        }
        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_cancelled',
            'alumni_donation',
            $donation->id,
            $old,
            ['status' => 'cancelled', 'reason' => $reason !== '' ? $reason : null],
            $donation->campaign_id,
            $donation->id
        );

        return $this->show($tenantId, $donation->id);
    }

    public function retryAccountingSync(string $tenantId, string $donationId, User $actor): array
    {
        $donation = $this->findDonation($tenantId, $donationId);
        if (! in_array($donation->status, ['paid', 'confirmed', 'completed'], true)) {
            $this->fail('Accounting sync is only available for paid donations.', 'status');
        }
        if ($donation->donation_type === AlumniDonation::TYPE_IN_KIND) {
            $this->fail('In-kind donations are not posted to accounting.', 'donation_type');
        }
        $campaign = $this->campaigns->findCampaign($tenantId, $donation->campaign_id);
        $this->syncAccounting($donation, $campaign, $actor->id);

        return $this->show($tenantId, $donation->id);
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonation::where('tenant_id', $tenantId)
            ->with(['campaign:id,title,campaign_type,status,slug']);

        if (! empty($filters['campaign_id'])) {
            $query->where('campaign_id', $filters['campaign_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['payment_status'])) {
            $query->where('payment_status', $filters['payment_status']);
        }
        if (! empty($filters['donation_type'])) {
            $query->where('donation_type', $filters['donation_type']);
        }
        if (! empty($filters['payment_method'])) {
            $query->where('payment_method', $filters['payment_method']);
        }
        foreach (['is_anonymous', 'is_corporate', 'tax_exemption_applicable'] as $flag) {
            if (isset($filters[$flag]) && $filters[$flag] !== '') {
                $query->where($flag, filter_var($filters[$flag], FILTER_VALIDATE_BOOLEAN));
            }
        }
        if (! empty($filters['accounting_sync_status'])) {
            $query->where('accounting_sync_status', $filters['accounting_sync_status']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('paid_at', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('paid_at', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('donation_number', 'ilike', '%'.$search.'%')
                    ->orWhere('donor_name', 'ilike', '%'.$search.'%')
                    ->orWhere('donor_email', 'ilike', '%'.$search.'%')
                    ->orWhere('donor_mobile', 'ilike', '%'.$search.'%')
                    ->orWhere('transaction_id', 'ilike', '%'.$search.'%')
                    ->orWhere('company_name', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonation $donation) => $this->donationPayload($donation, true, false, false));
    }

    public function show(string $tenantId, string $id): array
    {
        $donation = $this->findDonation($tenantId, $id);
        $donation->load([
            'campaign:id,title,campaign_type,status,slug,cover_image_url',
            'receipts' => fn ($q) => $q->orderByDesc('created_at'),
            'taxCertificates' => fn ($q) => $q->orderByDesc('created_at'),
            'duplicateRequests' => fn ($q) => $q->orderByDesc('created_at'),
        ]);

        return $this->donationPayload($donation, true, true, false);
    }

    public function portalIndex(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = $this->donorOwnedQuery($account)
            ->with(['campaign:id,title,campaign_type,status,slug']);

        if (! empty($filters['campaign_id'])) {
            $query->where('campaign_id', $filters['campaign_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['donation_type'])) {
            $query->where('donation_type', $filters['donation_type']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('donation_number', 'ilike', '%'.$search.'%')
                    ->orWhere('transaction_id', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonation $donation) => $this->donationPayload($donation, false, false, true));
    }

    public function portalShow(AlumniAccount $account, string $id): array
    {
        $donation = $this->ensurePortalDonation($account, $id);
        $donation->load([
            'campaign:id,title,campaign_type,status,slug,cover_image_url',
            'receipts' => fn ($q) => $q->orderByDesc('created_at'),
            'taxCertificates' => fn ($q) => $q->orderByDesc('created_at'),
            'duplicateRequests' => fn ($q) => $q->orderByDesc('created_at'),
        ]);

        return $this->donationPayload($donation, false, true, true);
    }

    public function donors(string $tenantId, string $campaignId, array $filters = [], int $perPage = 25, bool $admin = false): LengthAwarePaginator
    {
        $campaign = $this->campaigns->findCampaign($tenantId, $campaignId);
        $query = AlumniDonation::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', ['paid', 'confirmed', 'completed'])
            ->with(['campaign:id,title,campaign_type,status,slug']);

        if (! empty($filters['donation_type'])) {
            $query->where('donation_type', $filters['donation_type']);
        }
        if (isset($filters['is_anonymous']) && $filters['is_anonymous'] !== '') {
            $query->where('is_anonymous', filter_var($filters['is_anonymous'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('donor_name', 'ilike', '%'.$search.'%')
                    ->orWhere('organization', 'ilike', '%'.$search.'%')
                    ->orWhere('company_name', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('paid_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonation $donation) => $this->publicDonorPayload($donation, $admin));
    }

    public function publicDonorPayload(AlumniDonation $donation, bool $admin = false): array
    {
        $hide = $donation->is_anonymous && ! $admin;
        $name = $hide
            ? 'Anonymous Donor'
            : ($donation->is_corporate && $donation->company_name ? $donation->company_name : $donation->donor_name);
        $payload = [
            'donor_name' => $name,
            'display_name' => $name,
            'is_anonymous' => (bool) $donation->is_anonymous,
            'is_corporate' => (bool) $donation->is_corporate,
            'organization' => $hide ? null : ($donation->organization ?: $donation->company_name),
            'batch_year' => $hide ? null : $donation->batch_year,
            'message' => $donation->message,
            'amount' => (float) $donation->amount,
            'campaign_id' => $donation->campaign_id,
            'campaign_title' => $donation->campaign?->title,
            'donation_type' => $donation->donation_type,
            'paid_at' => $donation->paid_at?->toIso8601String(),
            'created_at' => $donation->created_at?->toIso8601String(),
        ];

        if ($admin) {
            $payload += [
                'id' => $donation->id,
                'donation_number' => $donation->donation_number,
                'donor_name_real' => $donation->donor_name,
                'donor_email' => $donation->donor_email,
                'donor_mobile' => $donation->donor_mobile,
                'company_name' => $donation->company_name,
                'status' => $donation->status,
                'payment_method' => $donation->payment_method,
                'transaction_id' => $donation->transaction_id,
            ];
        }

        return $payload;
    }

    public function recurringIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationRecurring::where('tenant_id', $tenantId)
            ->with(['campaign:id,title,campaign_type,status,slug']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['campaign_id'])) {
            $query->where('campaign_id', $filters['campaign_id']);
        }
        if (! empty($filters['frequency'])) {
            $query->where('frequency', $filters['frequency']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('donor_name', 'ilike', '%'.$search.'%')
                    ->orWhere('donor_email', 'ilike', '%'.$search.'%')
                    ->orWhere('donor_mobile', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationRecurring $recurring) => $this->recurringPayload($recurring, true));
    }

    public function portalRecurring(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationRecurring::where('tenant_id', $account->tenant_id)
            ->where(function ($q) use ($account) {
                $q->where('alumni_id', $account->alumni_id)
                    ->orWhere('account_id', $account->id);
                if ($account->email) {
                    $q->orWhereRaw('LOWER(donor_email) = ?', [strtolower((string) $account->email)]);
                }
            })
            ->with(['campaign:id,title,campaign_type,status,slug']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationRecurring $recurring) => $this->recurringPayload($recurring, false));
    }

    public function cancelRecurring(string $tenantId, string $id, array $data = [], User|AlumniAccount|null $actor = null, ?AlumniAccount $portalAccount = null): array
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $recurring = AlumniDonationRecurring::where('tenant_id', $tenantId)->find($id);
        if (! $recurring) {
            abort(404);
        }
        if ($portalAccount) {
            $owned = ($recurring->account_id && $recurring->account_id === $portalAccount->id)
                || ($recurring->alumni_id && $recurring->alumni_id === $portalAccount->alumni_id)
                || ($portalAccount->email && strtolower((string) $recurring->donor_email) === strtolower((string) $portalAccount->email));
            if (! $owned) {
                abort(404);
            }
        }
        if ($recurring->status === AlumniDonationRecurring::STATUS_CANCELLED) {
            return $this->recurringPayload($recurring, $portalAccount === null);
        }
        if ($recurring->status === AlumniDonationRecurring::STATUS_COMPLETED) {
            $this->fail('Completed recurring donations cannot be cancelled.', 'status');
        }
        $reason = trim((string) ($data['reason'] ?? $data['cancel_reason'] ?? ''));
        $old = $recurring->only(['status', 'next_due_date']);
        $recurring->update([
            'status' => AlumniDonationRecurring::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancel_reason' => $reason !== '' ? $reason : null,
            'updated_by' => $actor instanceof User ? $actor->id : $recurring->updated_by,
        ]);
        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_recurring_cancelled',
            'alumni_donation_recurring',
            $recurring->id,
            $old,
            ['status' => 'cancelled', 'reason' => $reason !== '' ? $reason : null],
            $recurring->campaign_id,
            $recurring->last_donation_id
        );

        return $this->recurringPayload($recurring->fresh(), $portalAccount === null);
    }

    public function receiptsIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationReceipt::where('tenant_id', $tenantId)
            ->with(['donation:id,donation_number,donor_name,donor_email,donor_mobile,status,amount,payment_method,transaction_id,paid_at', 'campaign:id,title,slug']);

        if (! empty($filters['campaign_id'])) {
            $query->where('campaign_id', $filters['campaign_id']);
        }
        if (! empty($filters['donation_id'])) {
            $query->where('donation_id', $filters['donation_id']);
        }
        if (isset($filters['is_duplicate']) && $filters['is_duplicate'] !== '') {
            $query->where('is_duplicate', filter_var($filters['is_duplicate'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('receipt_number', 'ilike', '%'.$search.'%')
                    ->orWhere('donor_display_name', 'ilike', '%'.$search.'%')
                    ->orWhere('donor_email', 'ilike', '%'.$search.'%')
                    ->orWhere('campaign_title', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationReceipt $receipt) => $this->receiptPayload($receipt, true));
    }

    public function receiptShow(string $tenantId, string $id): array
    {
        $receipt = $this->findReceipt($tenantId, $id);
        $receipt->load(['donation', 'campaign:id,title,campaign_type,status,slug']);

        return $this->receiptPayload($receipt, true);
    }

    public function receiptPrint(string $tenantId, string $id): array
    {
        $receipt = $this->findReceipt($tenantId, $id);
        $receipt->load(['donation', 'campaign:id,title,campaign_type,status,slug']);

        return [
            'receipt' => $this->receiptPayload($receipt, true),
            'print_html' => $this->receiptHtml($receipt),
            'filename' => $receipt->receipt_number.'.html',
            'mime_type' => 'text/html',
        ];
    }

    public function portalReceipts(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationReceipt::where('tenant_id', $account->tenant_id)
            ->with(['donation:id,donation_number,donor_name,donor_email,donor_mobile,status,amount,payment_method,transaction_id,paid_at', 'campaign:id,title,slug'])
            ->whereHas('donation', function ($q) use ($account) {
                $this->applyDonorOwnershipConditions($q, $account);
            });

        if (! empty($filters['campaign_id'])) {
            $query->where('campaign_id', $filters['campaign_id']);
        }
        if (! empty($filters['donation_id'])) {
            $query->where('donation_id', $filters['donation_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('receipt_number', 'ilike', '%'.$search.'%')
                    ->orWhere('campaign_title', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationReceipt $receipt) => $this->receiptPayload($receipt, false, true));
    }

    public function portalReceiptShow(AlumniAccount $account, string $id): array
    {
        $receipt = $this->ensurePortalReceipt($account, $id);
        $receipt->load(['donation', 'campaign:id,title,campaign_type,status,slug']);

        return $this->receiptPayload($receipt, false, true);
    }

    public function portalReceiptPrint(AlumniAccount $account, string $id): array
    {
        $receipt = $this->ensurePortalReceipt($account, $id);
        $receipt->load(['donation', 'campaign:id,title,campaign_type,status,slug']);

        return [
            'receipt' => $this->receiptPayload($receipt, false, true),
            'print_html' => $this->receiptHtml($receipt),
            'filename' => $receipt->receipt_number.'.html',
            'mime_type' => 'text/html',
        ];
    }

    public function requestDuplicateReceipt(string $tenantId, string $receiptId, array $data = [], User|AlumniAccount|null $actor = null, ?AlumniAccount $portalAccount = null): array
    {
        $receipt = $this->findReceipt($tenantId, $receiptId);
        if ($portalAccount && ! $this->receiptOwnedByAccount($receipt, $portalAccount)) {
            abort(404);
        }
        $receipt->loadMissing('donation');
        $donation = $receipt->donation;
        if (! $donation || ! in_array($donation->status, ['paid', 'confirmed', 'completed'], true)) {
            $this->fail('Duplicate receipts can only be requested for paid donations.', 'receipt');
        }
        $pending = AlumniDonationDuplicateReceiptRequest::where('tenant_id', $tenantId)
            ->where('receipt_id', $receipt->id)
            ->where('status', AlumniDonationDuplicateReceiptRequest::STATUS_PENDING)
            ->exists();
        if ($pending) {
            $this->fail('A duplicate receipt request is already pending for this receipt.', 'receipt');
        }

        $requesterName = trim((string) ($data['requester_name'] ?? ''));
        if ($requesterName === '') {
            $requesterName = $portalAccount ? (string) ($donation->donor_name ?: $receipt->donor_display_name) : (string) $receipt->donor_display_name;
        }
        $requesterEmail = trim((string) ($data['requester_email'] ?? $receipt->donor_email ?? ''));
        $requesterMobile = trim((string) ($data['requester_mobile'] ?? $receipt->donor_mobile ?? ''));
        if ($requesterEmail !== '' && ! filter_var($requesterEmail, FILTER_VALIDATE_EMAIL)) {
            $this->fail('Requester email is invalid.', 'requester_email');
        }
        $reason = trim((string) ($data['reason'] ?? ''));

        $request = AlumniDonationDuplicateReceiptRequest::create([
            'tenant_id' => $tenantId,
            'donation_id' => $receipt->donation_id,
            'receipt_id' => $receipt->id,
            'requester_name' => $requesterName !== '' ? $requesterName : 'Anonymous Donor',
            'requester_email' => $requesterEmail !== '' ? $requesterEmail : null,
            'requester_mobile' => $requesterMobile !== '' ? $requesterMobile : null,
            'reason' => $reason !== '' ? $reason : null,
            'status' => AlumniDonationDuplicateReceiptRequest::STATUS_PENDING,
        ]);
        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_duplicate_receipt_requested',
            'alumni_donation_duplicate_receipt_request',
            $request->id,
            null,
            ['receipt_id' => $receipt->id, 'reason' => $reason !== '' ? $reason : null],
            $receipt->campaign_id,
            $receipt->donation_id
        );

        return $this->duplicateRequestPayload($request->fresh(['receipt', 'donation']), true);
    }

    public function duplicateRequests(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationDuplicateReceiptRequest::where('tenant_id', $tenantId)
            ->with(['receipt:id,receipt_number,verify_code,donation_id', 'donation:id,donation_number,donor_name,donor_email,amount,paid_at', 'newReceipt:id,receipt_number,verify_code']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['donation_id'])) {
            $query->where('donation_id', $filters['donation_id']);
        }
        if (! empty($filters['receipt_id'])) {
            $query->where('receipt_id', $filters['receipt_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('requester_name', 'ilike', '%'.$search.'%')
                    ->orWhere('requester_email', 'ilike', '%'.$search.'%')
                    ->orWhere('requester_mobile', 'ilike', '%'.$search.'%')
                    ->orWhereHas('receipt', fn ($r) => $r->where('receipt_number', 'ilike', '%'.$search.'%'));
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationDuplicateReceiptRequest $request) => $this->duplicateRequestPayload($request, true));
    }

    public function portalDuplicateRequests(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationDuplicateReceiptRequest::where('tenant_id', $account->tenant_id)
            ->with(['receipt:id,receipt_number,verify_code,donation_id', 'donation:id,donation_number,donor_name,donor_email,amount,paid_at', 'newReceipt:id,receipt_number,verify_code'])
            ->whereHas('donation', function ($q) use ($account) {
                $this->applyDonorOwnershipConditions($q, $account);
            });
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationDuplicateReceiptRequest $request) => $this->duplicateRequestPayload($request, false));
    }

    public function processDuplicateReceipt(string $tenantId, string $id, array $data, User $actor): array
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $request = AlumniDonationDuplicateReceiptRequest::where('tenant_id', $tenantId)->find($id);
        if (! $request) {
            abort(404);
        }
        if ($request->status !== AlumniDonationDuplicateReceiptRequest::STATUS_PENDING) {
            $this->fail('This duplicate receipt request has already been processed.', 'status');
        }
        $raw = strtolower(trim((string) ($data['status'] ?? $data['action'] ?? 'approve')));
        $approve = in_array($raw, ['approve', 'approved', 'complete', 'completed'], true);
        if (! $approve && ! in_array($raw, ['reject', 'rejected'], true)) {
            $this->fail('Action must be approve or reject.', 'status');
        }

        if (! $approve) {
            $reason = trim((string) ($data['rejection_reason'] ?? $data['reason'] ?? ''));
            $request->update([
                'status' => AlumniDonationDuplicateReceiptRequest::STATUS_REJECTED,
                'processed_by' => $actor->id,
                'processed_at' => now(),
                'rejection_reason' => $reason !== '' ? $reason : null,
            ]);
            $this->donationAuditLog(
                $tenantId,
                $actor,
                'alumni_donation_duplicate_receipt_processed',
                'alumni_donation_duplicate_receipt_request',
                $request->id,
                ['status' => 'pending'],
                ['status' => 'rejected', 'rejection_reason' => $reason !== '' ? $reason : null],
                $request->receipt?->campaign_id,
                $request->donation_id
            );

            return [
                'request' => $this->duplicateRequestPayload($request->fresh(['receipt', 'donation', 'newReceipt']), true),
                'new_receipt' => null,
            ];
        }

        $original = $this->findReceipt($tenantId, $request->receipt_id);
        $original->loadMissing(['donation', 'campaign']);
        $newReceipt = DB::transaction(function () use ($request, $original, $actor, $tenantId) {
            $copy = $this->createDuplicateReceiptCopy($original, $request, $actor);
            $request->update([
                'status' => AlumniDonationDuplicateReceiptRequest::STATUS_APPROVED,
                'processed_by' => $actor->id,
                'processed_at' => now(),
                'new_receipt_id' => $copy->id,
            ]);
            $this->donationAuditLog(
                $tenantId,
                $actor,
                'alumni_donation_duplicate_receipt_processed',
                'alumni_donation_duplicate_receipt_request',
                $request->id,
                ['status' => 'pending'],
                ['status' => 'approved', 'new_receipt_id' => $copy->id, 'receipt_number' => $copy->receipt_number],
                $original->campaign_id,
                $original->donation_id
            );

            return $copy;
        });
        $newReceipt->loadMissing('donation');
        $this->distributeReceipt($newReceipt, $newReceipt->donation ?: $original->donation, $actor);

        return [
            'request' => $this->duplicateRequestPayload($request->fresh(['receipt', 'donation', 'newReceipt']), true),
            'new_receipt' => $this->receiptPayload($newReceipt->fresh(['donation', 'campaign']), true),
        ];
    }

    public function generateTaxCertificate(string $tenantId, string $donationId, array $data, User $actor): array
    {
        $donation = $this->findDonation($tenantId, $donationId);
        if (! in_array($donation->status, ['paid', 'confirmed', 'completed'], true)) {
            $this->fail('Tax certificates can only be generated for paid donations.', 'donation');
        }
        if (! $donation->tax_exemption_applicable) {
            $this->fail('Tax exemption is not applicable for this donation.', 'tax_exemption_applicable');
        }
        $certificate = $this->createTaxCertificateForDonation($donation, $actor, $data);

        return $this->taxCertificatePayload($certificate->fresh(['donation']), true);
    }

    public function generateAnnualTaxCertificate(string $tenantId, array $data, User $actor): array
    {
        $certificate = $this->createAnnualTaxCertificate($tenantId, $data, $actor);

        return $this->taxCertificatePayload($certificate->fresh(['donation']), true);
    }

    public function taxCertificatesIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationTaxCertificate::where('tenant_id', $tenantId)
            ->with(['donation:id,donation_number,campaign_id,amount,paid_at']);

        if (! empty($filters['certificate_type'])) {
            $query->where('certificate_type', $filters['certificate_type']);
        }
        if (! empty($filters['certificate_year'])) {
            $query->where('certificate_year', (int) $filters['certificate_year']);
        }
        if (! empty($filters['donation_id'])) {
            $query->where('donation_id', $filters['donation_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('certificate_number', 'ilike', '%'.$search.'%')
                    ->orWhere('donor_name', 'ilike', '%'.$search.'%')
                    ->orWhere('donor_email', 'ilike', '%'.$search.'%')
                    ->orWhere('donor_tin', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationTaxCertificate $certificate) => $this->taxCertificatePayload($certificate, true));
    }

    public function portalTaxCertificates(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationTaxCertificate::where('tenant_id', $account->tenant_id)
            ->with(['donation:id,donation_number,campaign_id,amount,paid_at'])
            ->where(function ($q) use ($account) {
                if ($account->alumni_id) {
                    $q->where('alumni_id', $account->alumni_id);
                }
                if ($account->email) {
                    $q->orWhereRaw('LOWER(donor_email) = ?', [strtolower((string) $account->email)]);
                }
                if ($account->email) {
                    $q->orWhereHas('donation', function ($d) use ($account) {
                        $this->applyDonorOwnershipConditions($d, $account);
                    });
                }
            });
        if (! empty($filters['certificate_type'])) {
            $query->where('certificate_type', $filters['certificate_type']);
        }
        if (! empty($filters['certificate_year'])) {
            $query->where('certificate_year', (int) $filters['certificate_year']);
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationTaxCertificate $certificate) => $this->taxCertificatePayload($certificate, false, true));
    }

    public function taxCertificateShow(string $tenantId, string $id): array
    {
        $certificate = $this->findTaxCertificate($tenantId, $id);
        $certificate->loadMissing(['donation']);

        return $this->taxCertificatePayload($certificate, true);
    }

    public function taxCertificatePrint(string $tenantId, string $id): array
    {
        $certificate = $this->findTaxCertificate($tenantId, $id);
        $certificate->loadMissing(['donation']);

        return [
            'tax_certificate' => $this->taxCertificatePayload($certificate, true),
            'print_html' => $this->taxCertificateHtml($certificate),
            'filename' => $certificate->certificate_number.'.html',
            'mime_type' => 'text/html',
        ];
    }

    public function portalTaxCertificateShow(AlumniAccount $account, string $id): array
    {
        $certificate = $this->ensurePortalTaxCertificate($account, $id);
        $certificate->loadMissing(['donation']);

        return $this->taxCertificatePayload($certificate, false, true);
    }

    public function portalTaxCertificatePrint(AlumniAccount $account, string $id): array
    {
        $certificate = $this->ensurePortalTaxCertificate($account, $id);
        $certificate->loadMissing(['donation']);

        return [
            'tax_certificate' => $this->taxCertificatePayload($certificate, false, true),
            'print_html' => $this->taxCertificateHtml($certificate),
            'filename' => $certificate->certificate_number.'.html',
            'mime_type' => 'text/html',
        ];
    }

    public function verifyCode(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            return ['valid' => false, 'type' => null, 'message' => 'Verification code is required.'];
        }
        $receipt = AlumniDonationReceipt::where('verify_code', $code)->first();
        if ($receipt) {
            $receipt->load(['donation', 'campaign:id,title,campaign_type,slug,status']);
            $tenant = Tenant::find($receipt->tenant_id);

            return [
                'valid' => true,
                'type' => 'receipt',
                'message' => 'Donation receipt verified successfully.',
                'receipt' => $this->publicReceiptPayload($receipt),
                'donation' => [
                    'donation_number' => $receipt->donation?->donation_number,
                    'amount' => (float) $receipt->amount,
                    'paid_at' => $receipt->paid_at?->toIso8601String(),
                    'payment_method' => $receipt->payment_method,
                    'status' => $receipt->donation?->status,
                ],
                'campaign' => [
                    'title' => $receipt->campaign_title,
                    'campaign_type' => $receipt->campaign?->campaign_type,
                    'slug' => $receipt->campaign?->slug,
                ],
                'school' => [
                    'name' => $receipt->school_name ?: ($tenant?->name_en ?: $tenant?->name_bn),
                    'address' => $receipt->school_address,
                ],
                'verified_at' => now()->toIso8601String(),
            ];
        }

        $certificate = AlumniDonationTaxCertificate::where('verify_code', $code)->first();
        if ($certificate) {
            $tenant = Tenant::find($certificate->tenant_id);

            return [
                'valid' => true,
                'type' => 'tax_certificate',
                'message' => 'Donation tax certificate verified successfully.',
                'tax_certificate' => $this->taxCertificatePayload($certificate, false),
                'school' => [
                    'name' => $tenant?->name_en ?: $tenant?->name_bn,
                ],
                'verified_at' => now()->toIso8601String(),
            ];
        }

        return [
            'valid' => false,
            'type' => null,
            'message' => 'No receipt or tax certificate matches this verification code.',
        ];
    }

    public function portalDashboard(AlumniAccount $account): array
    {
        $paidStatuses = ['paid', 'confirmed', 'completed'];
        $paidQuery = $this->donorOwnedQuery($account)->whereIn('status', $paidStatuses);
        $lifetime = round((float) (clone $paidQuery)->sum('amount'), 2);
        $donationCount = (clone $paidQuery)->count();
        $donations = (clone $paidQuery)
            ->with(['campaign:id,title,campaign_type,status,slug,raised_amount,target_amount'])
            ->orderByDesc('paid_at')
            ->orderByDesc('created_at')
            ->get();

        $campaignHistory = $donations->groupBy('campaign_id')->map(function ($rows) {
            $first = $rows->first();
            $campaign = $first?->campaign;

            return [
                'campaign_id' => $first?->campaign_id,
                'campaign_title' => $campaign?->title,
                'campaign_type' => $campaign?->campaign_type,
                'campaign_status' => $campaign?->status,
                'total_donated' => round((float) $rows->sum('amount'), 2),
                'donation_count' => $rows->count(),
                'first_donation_at' => $rows->min('paid_at')?->toIso8601String(),
                'last_donation_at' => $rows->max('paid_at')?->toIso8601String(),
            ];
        })->sortByDesc('total_donated')->values()->all();

        $recentDonations = $donations->take(20)
            ->map(fn (AlumniDonation $donation) => $this->donationPayload($donation, false, false, true))
            ->values()
            ->all();

        $activeRecurring = AlumniDonationRecurring::where('tenant_id', $account->tenant_id)
            ->where('status', AlumniDonationRecurring::STATUS_ACTIVE)
            ->where(function ($q) use ($account) {
                $q->where('alumni_id', $account->alumni_id)
                    ->orWhere('account_id', $account->id);
                if ($account->email) {
                    $q->orWhereRaw('LOWER(donor_email) = ?', [strtolower((string) $account->email)]);
                }
            })
            ->with(['campaign:id,title,campaign_type,status,slug'])
            ->orderBy('next_due_date')
            ->get()
            ->map(fn (AlumniDonationRecurring $recurring) => $this->recurringPayload($recurring, false))
            ->values()
            ->all();

        $impact = [];
        $campaignTotals = $donations->groupBy('campaign_id')->map(fn ($rows) => (float) $rows->sum('amount'))->sortDesc()->take(10);
        foreach ($campaignTotals as $campaignId => $donatedTotal) {
            $campaign = $donations->firstWhere('campaign_id', $campaignId)?->campaign;
            if (! $campaign) {
                continue;
            }
            $utilized = round((float) \App\Models\AlumniDonationFundUsage::where('tenant_id', $account->tenant_id)
                ->where('campaign_id', $campaignId)
                ->sum('amount'), 2);
            $report = \App\Models\AlumniDonationFundReport::where('tenant_id', $account->tenant_id)
                ->where('campaign_id', $campaignId)
                ->where('is_published', true)
                ->orderByDesc('published_at')
                ->first();
            $statement = $report
                ? ($report->beneficiary_info ?: 'Transparency report "'.$report->title.'" is available for '.$campaign->title.'.')
                : ($utilized > 0
                    ? 'Your support helped '.$campaign->title.' utilize '.number_format($utilized, 2).' for its cause.'
                    : 'Your donation supports '.$campaign->title.' to reach its goal of '.number_format((float) $campaign->target_amount, 2).'.');
            $impact[] = [
                'campaign_id' => $campaign->id,
                'campaign_title' => $campaign->title,
                'campaign_type' => $campaign->campaign_type,
                'your_total_donated' => round($donatedTotal, 2),
                'campaign_raised' => (float) $campaign->raised_amount,
                'campaign_target' => (float) $campaign->target_amount,
                'fund_utilized' => $utilized,
                'latest_report_id' => $report?->id,
                'latest_report_title' => $report?->title,
                'impact_statement' => $statement,
            ];
        }

        $taxCertificates = AlumniDonationTaxCertificate::where('tenant_id', $account->tenant_id)
            ->where(function ($q) use ($account) {
                if ($account->alumni_id) {
                    $q->where('alumni_id', $account->alumni_id);
                }
                if ($account->email) {
                    $q->orWhereRaw('LOWER(donor_email) = ?', [strtolower((string) $account->email)]);
                }
            })
            ->get();
        $certsByYear = $taxCertificates->groupBy('certificate_year')->map->count();
        $annualTaxSummary = $donations->groupBy(fn (AlumniDonation $donation) => (int) ($donation->paid_at?->year ?? $donation->created_at?->year))
            ->map(function ($rows, $year) use ($certsByYear) {
                return [
                    'year' => (int) $year,
                    'total_donated' => round((float) $rows->sum('amount'), 2),
                    'donation_count' => $rows->count(),
                    'tax_exempt_total' => round((float) $rows->where('tax_exemption_applicable', true)->sum('amount'), 2),
                    'tax_certificate_count' => (int) ($certsByYear[$year] ?? 0),
                ];
            })
            ->sortKeysDesc()
            ->values()
            ->all();

        $receiptCount = AlumniDonationReceipt::where('tenant_id', $account->tenant_id)
            ->whereHas('donation', function ($q) use ($account) {
                $this->applyDonorOwnershipConditions($q, $account);
            })
            ->count();

        return [
            'total_donated_lifetime' => $lifetime,
            'total_donations_count' => $donationCount,
            'campaigns_supported' => count($campaignHistory),
            'active_recurring_count' => count($activeRecurring),
            'active_recurring_donations' => $activeRecurring,
            'campaign_donation_history' => $campaignHistory,
            'recent_donations' => $recentDonations,
            'impact_statements' => $impact,
            'annual_tax_summary' => $annualTaxSummary,
            'tax_summary_current_year' => collect($annualTaxSummary)->firstWhere('year', (int) now()->year),
            'receipts_count' => $receiptCount,
            'download_all_receipts_url' => '/api/alumni/portal/donations/receipts/download-all',
        ];
    }

    public function portalDownloadAllReceipts(AlumniAccount $account): array
    {
        $receipts = AlumniDonationReceipt::where('tenant_id', $account->tenant_id)
            ->with(['donation', 'campaign:id,title,campaign_type,status,slug'])
            ->whereHas('donation', function ($q) use ($account) {
                $this->applyDonorOwnershipConditions($q, $account);
            })
            ->orderByDesc('paid_at')
            ->orderByDesc('created_at')
            ->get();

        $sections = [];
        foreach ($receipts as $receipt) {
            $html = $this->receiptHtml($receipt);
            $body = preg_replace('/^<!DOCTYPE html>.*?<body[^>]*>/is', '', $html) ?? $html;
            $body = preg_replace('/<\/body>.*$/is', '', $body) ?? $body;
            $sections[] = '<div class="receipt-page" style="page-break-after:always">'.$body.'</div>';
        }
        $schoolName = e($this->schoolInfo($account->tenant_id)['name'] ?? 'School');
        $combined = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Donation Receipts</title>'
            .'<style>body{font-family:Arial,sans-serif;color:#111827;margin:24px}.receipt-page{page-break-after:always}table{width:100%;border-collapse:collapse}td,th{padding:6px;border-bottom:1px solid #e5e7eb;text-align:left}</style>'
            .'</head><body><h1>'.$schoolName.' - Donation Receipts</h1>'
            .($sections ? implode('', $sections) : '<p>No receipts found.</p>')
            .'</body></html>';

        return [
            'receipt_count' => $receipts->count(),
            'receipts' => $receipts->map(fn (AlumniDonationReceipt $receipt) => [
                'id' => $receipt->id,
                'receipt_number' => $receipt->receipt_number,
                'donation_number' => $receipt->donation?->donation_number,
                'amount' => (float) $receipt->amount,
                'campaign_title' => $receipt->campaign_title,
                'paid_at' => $receipt->paid_at?->toIso8601String(),
                'is_duplicate' => (bool) $receipt->is_duplicate,
            ])->values()->all(),
            'html' => $combined,
            'filename' => 'donation-receipts-'.substr((string) $account->id, 0, 8).'.html',
            'mime_type' => 'text/html',
        ];
    }

    public function receiptHtml(AlumniDonationReceipt $receipt): string
    {
        $receipt->loadMissing(['donation', 'campaign']);
        $e = fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $method = AlumniDonation::PAYMENT_METHODS[$receipt->payment_method] ?? (string) $receipt->payment_method;
        $type = AlumniDonation::TYPES[$receipt->donation_type] ?? (string) $receipt->donation_type;
        $qr = $receipt->qr_payload
            ? '<img src="'.$e($receipt->qr_payload).'" alt="Verification QR Code" style="width:140px;height:140px">'
            : '';
        $taxInfo = $receipt->tax_information
            ? '<tr><th>Tax Information</th><td>'.$e($receipt->tax_information).'</td></tr>'
            : '';
        $duplicate = $receipt->is_duplicate
            ? '<div style="background:#fef3c7;border:1px solid #f59e0b;padding:8px;margin-bottom:12px;font-weight:bold">DUPLICATE RECEIPT</div>'
            : '';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Receipt '.$e($receipt->receipt_number).'</title>'
            .'<style>body{font-family:Arial,sans-serif;color:#111827;margin:24px}table{width:100%;border-collapse:collapse;margin:16px 0}th,td{padding:8px;border-bottom:1px solid #e5e7eb;text-align:left}th{width:36%;color:#475569}.header{display:flex;justify-content:space-between;align-items:flex-start}.footer{margin-top:24px;border-top:1px solid #cbd5e1;padding-top:12px}.verify{color:#475569;font-size:12px}@media print{body{margin:0}}</style>'
            .'</head><body>'.$duplicate
            .'<div class="header"><div><h1>'.$e($receipt->school_name).'</h1><p>'.$e($receipt->school_address).'</p></div><div>'.$qr.'</div></div>'
            .'<h2>Donation Receipt</h2>'
            .'<table>'
            .'<tr><th>Receipt Number</th><td>'.$e($receipt->receipt_number).'</td></tr>'
            .'<tr><th>Donor Name</th><td>'.$e($receipt->donor_display_name).'</td></tr>'
            .'<tr><th>Campaign</th><td>'.$e($receipt->campaign_title ?? $receipt->campaign?->title).'</td></tr>'
            .'<tr><th>Donation Type</th><td>'.$e($type).'</td></tr>'
            .'<tr><th>Donation Amount</th><td>BDT '.$e(number_format((float) $receipt->amount, 2)).'</td></tr>'
            .'<tr><th>Payment Method</th><td>'.$e($method).'</td></tr>'
            .'<tr><th>Transaction ID</th><td>'.$e($receipt->transaction_id ?: '-').'</td></tr>'
            .'<tr><th>Payment Date &amp; Time</th><td>'.$e($receipt->paid_at?->format('d M Y, h:i A') ?? '-').'</td></tr>'
            .$taxInfo.'</table>'
            .'<p>'.$e($receipt->thank_you_message).'</p>'
            .'<div class="footer"><div class="verify">Verify this receipt: '.$e($receipt->verification_url).'</div>'
            .'<div style="margin-top:24px">Authorized Signature: '.$e($receipt->authorized_signature).'</div></div>'
            .'</body></html>';
    }

    public function taxCertificateHtml(AlumniDonationTaxCertificate $certificate): string
    {
        $certificate->loadMissing(['donation']);
        $e = fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $type = AlumniDonationTaxCertificate::TYPES[$certificate->certificate_type] ?? $certificate->certificate_type;
        $tenant = Tenant::find($certificate->tenant_id);
        $schoolName = $tenant?->name_en ?: ($tenant?->name_bn ?: 'School');
        $donationNumbers = collect($certificate->metadata['donation_numbers'] ?? [])->filter()->implode(', ');

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Tax Certificate '.$e($certificate->certificate_number).'</title>'
            .'<style>body{font-family:Arial,sans-serif;color:#111827;margin:24px}table{width:100%;border-collapse:collapse;margin:16px 0}th,td{padding:8px;border-bottom:1px solid #e5e7eb;text-align:left}th{width:36%;color:#475569}.footer{margin-top:24px;border-top:1px solid #cbd5e1;padding-top:12px}</style>'
            .'</head><body>'
            .'<h1>'.$e($schoolName).'</h1>'
            .'<h2>'.$e($type).'</h2>'
            .'<table>'
            .'<tr><th>Certificate Number</th><td>'.$e($certificate->certificate_number).'</td></tr>'
            .'<tr><th>Certificate Type</th><td>'.$e($type).'</td></tr>'
            .'<tr><th>Certificate Year</th><td>'.$e($certificate->certificate_year).'</td></tr>'
            .'<tr><th>Donor Name</th><td>'.$e($certificate->donor_name).'</td></tr>'
            .'<tr><th>Total Donation Amount</th><td>BDT '.$e(number_format((float) $certificate->total_amount, 2)).'</td></tr>'
            .'<tr><th>Donation Count</th><td>'.$e($certificate->donation_count).'</td></tr>'
            .'<tr><th>Tax Number</th><td>'.$e($certificate->tax_number ?: '-').'</td></tr>'
            .'<tr><th>Donor TIN</th><td>'.$e($certificate->donor_tin ?: '-').'</td></tr>'
            .($donationNumbers !== '' ? '<tr><th>Donation Numbers</th><td>'.$e($donationNumbers).'</td></tr>' : '')
            .'<tr><th>Issued Date</th><td>'.$e($certificate->issued_at?->format('d M Y') ?? '-').'</td></tr>'
            .'</table>'
            .'<p>This certificate confirms the donation(s) recorded above for tax exemption purposes.</p>'
            .'<div class="footer">Verify this certificate: '.$e($certificate->verification_url).'</div>'
            .'</body></html>';
    }

    public function donationPayload(AlumniDonation $donation, bool $admin = false, bool $details = false, bool $owner = false): array
    {
        $donation->loadMissing(['campaign:id,title,campaign_type,status,slug,cover_image_url']);
        $display = $donation->is_anonymous
            ? 'Anonymous Donor'
            : ($donation->is_corporate && $donation->company_name ? $donation->company_name : $donation->donor_name);

        $payload = [
            'id' => $donation->id,
            'tenant_id' => $donation->tenant_id,
            'campaign_id' => $donation->campaign_id,
            'campaign_title' => $donation->campaign?->title,
            'campaign_type' => $donation->campaign?->campaign_type,
            'campaign_type_label' => $donation->campaign?->campaign_type
                ? (AlumniDonationCampaign::TYPES[$donation->campaign->campaign_type] ?? $donation->campaign->campaign_type)
                : null,
            'campaign_slug' => $donation->campaign?->slug,
            'donation_number' => $donation->donation_number,
            'display_name' => $display,
            'is_anonymous' => (bool) $donation->is_anonymous,
            'is_corporate' => (bool) $donation->is_corporate,
            'organization' => $donation->organization,
            'batch_year' => $donation->batch_year,
            'message' => $donation->message,
            'donation_type' => $donation->donation_type,
            'donation_type_label' => AlumniDonation::TYPES[$donation->donation_type] ?? $donation->donation_type,
            'recurring_frequency' => $donation->recurring_frequency,
            'recurring_id' => $donation->recurring_id,
            'in_kind_category' => $donation->in_kind_category,
            'in_kind_description' => $donation->in_kind_description,
            'estimated_value' => $donation->estimated_value !== null ? (float) $donation->estimated_value : null,
            'amount' => (float) $donation->amount,
            'payment_method' => $donation->payment_method,
            'payment_method_label' => AlumniDonation::PAYMENT_METHODS[$donation->payment_method] ?? $donation->payment_method,
            'transaction_id' => $donation->transaction_id,
            'payment_status' => $donation->payment_status,
            'payment_status_label' => AlumniDonation::PAYMENT_STATUSES[$donation->payment_status] ?? $donation->payment_status,
            'status' => $donation->status,
            'paid_at' => $donation->paid_at?->toIso8601String(),
            'tax_exemption_applicable' => (bool) $donation->tax_exemption_applicable,
            'accounting_sync_status' => $donation->accounting_sync_status,
            'created_at' => $donation->created_at?->toIso8601String(),
            'updated_at' => $donation->updated_at?->toIso8601String(),
        ];

        if ($admin || $owner) {
            $payload += [
                'donor_name' => $donation->donor_name,
                'donor_email' => $donation->donor_email,
                'donor_mobile' => $donation->donor_mobile,
                'company_name' => $donation->company_name,
                'company_registration_number' => $donation->company_registration_number,
                'authorized_person_name' => $donation->authorized_person_name,
                'authorized_person_designation' => $donation->authorized_person_designation,
                'authorized_person_email' => $donation->authorized_person_email,
                'authorized_person_mobile' => $donation->authorized_person_mobile,
                'agreement_reference' => $donation->agreement_reference,
                'agreement_document_url' => $donation->agreement_document_url,
                'tax_number' => $donation->tax_number,
                'donor_tin' => $donation->donor_tin,
                'notes' => $donation->notes,
            ];
        }
        if ($admin) {
            $payload += [
                'alumni_id' => $donation->alumni_id,
                'account_id' => $donation->account_id,
                'accounting_sync_error' => $donation->accounting_sync_error,
                'accounting_income_entry_id' => $donation->accounting_income_entry_id,
                'accounting_fund_id' => $donation->accounting_fund_id,
                'metadata' => $donation->metadata,
                'created_by' => $donation->created_by,
                'updated_by' => $donation->updated_by,
            ];
        }

        if ($details) {
            $receipts = $donation->relationLoaded('receipts') ? $donation->receipts : $donation->receipts()->get();
            $certificates = $donation->relationLoaded('taxCertificates') ? $donation->taxCertificates : $donation->taxCertificates()->get();
            $payload['receipts'] = $receipts->map(fn (AlumniDonationReceipt $receipt) => $this->receiptPayload($receipt, $admin, $owner))->values()->all();
            $payload['tax_certificates'] = $certificates->map(fn (AlumniDonationTaxCertificate $certificate) => $this->taxCertificatePayload($certificate, $admin, $owner))->values()->all();
            if ($admin || $owner) {
                $requests = $donation->relationLoaded('duplicateRequests') ? $donation->duplicateRequests : $donation->duplicateRequests()->get();
                $payload['duplicate_receipt_requests'] = $requests->map(fn (AlumniDonationDuplicateReceiptRequest $request) => $this->duplicateRequestPayload($request, $admin))->values()->all();
            }
        }

        return $payload;
    }

    public function recurringPayload(AlumniDonationRecurring $recurring, bool $admin = false): array
    {
        $recurring->loadMissing(['campaign:id,title,campaign_type,status,slug']);
        $payload = [
            'id' => $recurring->id,
            'tenant_id' => $recurring->tenant_id,
            'campaign_id' => $recurring->campaign_id,
            'campaign_title' => $recurring->campaign?->title,
            'donor_name' => $recurring->donor_name,
            'amount' => (float) $recurring->amount,
            'frequency' => $recurring->frequency,
            'frequency_label' => AlumniDonation::FREQUENCIES[$recurring->frequency] ?? $recurring->frequency,
            'start_date' => $recurring->start_date?->toDateString(),
            'next_due_date' => $recurring->next_due_date?->toDateString(),
            'end_date' => $recurring->end_date?->toDateString(),
            'status' => $recurring->status,
            'status_label' => AlumniDonationRecurring::STATUSES[$recurring->status] ?? $recurring->status,
            'payment_method' => $recurring->payment_method,
            'payment_method_label' => $recurring->payment_method
                ? (AlumniDonation::PAYMENT_METHODS[$recurring->payment_method] ?? $recurring->payment_method)
                : null,
            'total_collected' => (float) $recurring->total_collected,
            'cancelled_at' => $recurring->cancelled_at?->toIso8601String(),
            'cancel_reason' => $recurring->cancel_reason,
            'created_at' => $recurring->created_at?->toIso8601String(),
            'updated_at' => $recurring->updated_at?->toIso8601String(),
        ];
        if ($admin) {
            $payload += [
                'alumni_id' => $recurring->alumni_id,
                'account_id' => $recurring->account_id,
                'initial_donation_id' => $recurring->initial_donation_id,
                'last_donation_id' => $recurring->last_donation_id,
                'donor_email' => $recurring->donor_email,
                'donor_mobile' => $recurring->donor_mobile,
                'metadata' => $recurring->metadata,
            ];
        } else {
            $payload += [
                'donor_email' => $recurring->donor_email,
                'donor_mobile' => $recurring->donor_mobile,
            ];
        }

        return $payload;
    }

    public function receiptPayload(AlumniDonationReceipt $receipt, bool $admin = false, bool $owner = false): array
    {
        $receipt->loadMissing(['campaign:id,title,campaign_type,status,slug']);
        $payload = [
            'id' => $receipt->id,
            'tenant_id' => $receipt->tenant_id,
            'donation_id' => $receipt->donation_id,
            'campaign_id' => $receipt->campaign_id,
            'receipt_number' => $receipt->receipt_number,
            'verify_code' => $receipt->verify_code,
            'donor_display_name' => $receipt->donor_display_name,
            'is_anonymous' => (bool) $receipt->is_anonymous,
            'campaign_title' => $receipt->campaign_title ?: $receipt->campaign?->title,
            'amount' => (float) $receipt->amount,
            'donation_type' => $receipt->donation_type,
            'donation_type_label' => $receipt->donation_type
                ? (AlumniDonation::TYPES[$receipt->donation_type] ?? $receipt->donation_type)
                : null,
            'payment_method' => $receipt->payment_method,
            'payment_method_label' => $receipt->payment_method
                ? (AlumniDonation::PAYMENT_METHODS[$receipt->payment_method] ?? $receipt->payment_method)
                : null,
            'transaction_id' => $receipt->transaction_id,
            'paid_at' => $receipt->paid_at?->toIso8601String(),
            'school_name' => $receipt->school_name,
            'school_address' => $receipt->school_address,
            'authorized_signature' => $receipt->authorized_signature,
            'tax_information' => $receipt->tax_information,
            'thank_you_message' => $receipt->thank_you_message,
            'verification_url' => $receipt->verification_url,
            'qr_payload' => $receipt->qr_payload,
            'is_duplicate' => (bool) $receipt->is_duplicate,
            'original_receipt_id' => $receipt->original_receipt_id,
            'email_sent_at' => $receipt->email_sent_at?->toIso8601String(),
            'sms_sent_at' => $receipt->sms_sent_at?->toIso8601String(),
            'app_notified_at' => $receipt->app_notified_at?->toIso8601String(),
            'created_at' => $receipt->created_at?->toIso8601String(),
            'updated_at' => $receipt->updated_at?->toIso8601String(),
        ];
        if ($admin || $owner) {
            $payload += [
                'donor_email' => $receipt->donor_email,
                'donor_mobile' => $receipt->donor_mobile,
            ];
            if ($receipt->relationLoaded('donation')) {
                $payload['donation_number'] = $receipt->donation?->donation_number;
            }
        }
        if ($admin) {
            $payload['metadata'] = $receipt->metadata;
            $payload['created_by'] = $receipt->created_by;
        }

        return $payload;
    }

    public function duplicateRequestPayload(AlumniDonationDuplicateReceiptRequest $request, bool $admin = false): array
    {
        $payload = [
            'id' => $request->id,
            'tenant_id' => $request->tenant_id,
            'donation_id' => $request->donation_id,
            'receipt_id' => $request->receipt_id,
            'requester_name' => $request->requester_name,
            'requester_email' => $request->requester_email,
            'requester_mobile' => $request->requester_mobile,
            'reason' => $request->reason,
            'status' => $request->status,
            'status_label' => AlumniDonationDuplicateReceiptRequest::STATUSES[$request->status] ?? $request->status,
            'processed_by' => $request->processed_by,
            'processed_at' => $request->processed_at?->toIso8601String(),
            'new_receipt_id' => $request->new_receipt_id,
            'rejection_reason' => $request->rejection_reason,
            'created_at' => $request->created_at?->toIso8601String(),
            'updated_at' => $request->updated_at?->toIso8601String(),
        ];
        if ($request->relationLoaded('receipt') && $request->receipt) {
            $payload['receipt'] = [
                'id' => $request->receipt->id,
                'receipt_number' => $request->receipt->receipt_number,
                'verify_code' => $request->receipt->verify_code,
            ];
        }
        if ($request->relationLoaded('newReceipt') && $request->newReceipt) {
            $payload['new_receipt'] = [
                'id' => $request->newReceipt->id,
                'receipt_number' => $request->newReceipt->receipt_number,
                'verify_code' => $request->newReceipt->verify_code,
            ];
        }
        if ($request->relationLoaded('donation') && $request->donation) {
            $payload['donation'] = [
                'id' => $request->donation->id,
                'donation_number' => $request->donation->donation_number,
                'amount' => (float) $request->donation->amount,
            ] + ($admin ? [
                'donor_name' => $request->donation->donor_name,
                'donor_email' => $request->donation->donor_email,
                'paid_at' => $request->donation->paid_at?->toIso8601String(),
            ] : []);
        }

        return $payload;
    }

    public function taxCertificatePayload(AlumniDonationTaxCertificate $certificate, bool $admin = false, bool $owner = false): array
    {
        $payload = [
            'id' => $certificate->id,
            'tenant_id' => $certificate->tenant_id,
            'donation_id' => $certificate->donation_id,
            'certificate_number' => $certificate->certificate_number,
            'certificate_type' => $certificate->certificate_type,
            'certificate_type_label' => AlumniDonationTaxCertificate::TYPES[$certificate->certificate_type] ?? $certificate->certificate_type,
            'certificate_year' => (int) $certificate->certificate_year,
            'donor_name' => $certificate->donor_name,
            'total_amount' => (float) $certificate->total_amount,
            'donation_count' => (int) $certificate->donation_count,
            'verify_code' => $certificate->verify_code,
            'verification_url' => $certificate->verification_url,
            'issued_at' => $certificate->issued_at?->toIso8601String(),
            'created_at' => $certificate->created_at?->toIso8601String(),
            'updated_at' => $certificate->updated_at?->toIso8601String(),
        ];
        if ($admin || $owner) {
            $payload += [
                'alumni_id' => $certificate->alumni_id,
                'donor_email' => $certificate->donor_email,
                'donor_mobile' => $certificate->donor_mobile,
                'donor_tin' => $certificate->donor_tin,
                'tax_number' => $certificate->tax_number,
                'notes' => $certificate->notes,
            ];
            if ($certificate->relationLoaded('donation')) {
                $payload['donation_number'] = $certificate->donation?->donation_number;
            }
        }
        if ($admin) {
            $payload += [
                'issued_by' => $certificate->issued_by,
                'metadata' => $certificate->metadata,
            ];
        }

        return $payload;
    }

    public function publicReceiptPayload(AlumniDonationReceipt $receipt): array
    {
        return [
            'receipt_number' => $receipt->receipt_number,
            'verify_code' => $receipt->verify_code,
            'donor_display_name' => $receipt->donor_display_name,
            'is_anonymous' => (bool) $receipt->is_anonymous,
            'donor_email' => $this->maskEmail($receipt->donor_email),
            'donor_mobile' => $this->maskMobile($receipt->donor_mobile),
            'campaign_title' => $receipt->campaign_title,
            'amount' => (float) $receipt->amount,
            'donation_type' => $receipt->donation_type,
            'payment_method' => $receipt->payment_method,
            'payment_method_label' => $receipt->payment_method
                ? (AlumniDonation::PAYMENT_METHODS[$receipt->payment_method] ?? $receipt->payment_method)
                : null,
            'transaction_id' => $receipt->transaction_id,
            'paid_at' => $receipt->paid_at?->toIso8601String(),
            'school_name' => $receipt->school_name,
            'school_address' => $receipt->school_address,
            'authorized_signature' => $receipt->authorized_signature,
            'tax_information' => $receipt->tax_information,
            'thank_you_message' => $receipt->thank_you_message,
            'verification_url' => $receipt->verification_url,
            'is_duplicate' => (bool) $receipt->is_duplicate,
            'issued_at' => $receipt->created_at?->toIso8601String(),
        ];
    }

    protected function findDonation(string $tenantId, string $id): AlumniDonation
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $donation = AlumniDonation::where('tenant_id', $tenantId)->find($id);
        if (! $donation) {
            abort(404);
        }

        return $donation;
    }

    protected function findReceipt(string $tenantId, string $id): AlumniDonationReceipt
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $receipt = AlumniDonationReceipt::where('tenant_id', $tenantId)->find($id);
        if (! $receipt) {
            abort(404);
        }

        return $receipt;
    }

    protected function findTaxCertificate(string $tenantId, string $id): AlumniDonationTaxCertificate
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $certificate = AlumniDonationTaxCertificate::where('tenant_id', $tenantId)->find($id);
        if (! $certificate) {
            abort(404);
        }

        return $certificate;
    }

    protected function donorOwnedQuery(AlumniAccount $account): \Illuminate\Database\Eloquent\Builder
    {
        return AlumniDonation::where('tenant_id', $account->tenant_id)
            ->where(function ($q) use ($account) {
                $this->applyDonorOwnershipConditions($q, $account);
            });
    }

    protected function applyDonorOwnershipConditions($query, AlumniAccount $account): void
    {
        $query->where('account_id', $account->id);
        if ($account->alumni_id) {
            $query->orWhere('alumni_id', $account->alumni_id);
        }
        if ($account->email) {
            $query->orWhereRaw('LOWER(donor_email) = ?', [strtolower((string) $account->email)]);
        }
    }

    protected function ensurePortalDonation(AlumniAccount $account, string $id): AlumniDonation
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $donation = $this->donorOwnedQuery($account)->find($id);
        if (! $donation) {
            abort(404);
        }

        return $donation;
    }

    protected function ensurePortalReceipt(AlumniAccount $account, string $id): AlumniDonationReceipt
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $receipt = AlumniDonationReceipt::where('tenant_id', $account->tenant_id)
            ->where('id', $id)
            ->whereHas('donation', function ($q) use ($account) {
                $this->applyDonorOwnershipConditions($q, $account);
            })
            ->first();
        if (! $receipt) {
            abort(404);
        }

        return $receipt;
    }

    protected function ensurePortalTaxCertificate(AlumniAccount $account, string $id): AlumniDonationTaxCertificate
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $certificate = AlumniDonationTaxCertificate::where('tenant_id', $account->tenant_id)
            ->where('id', $id)
            ->where(function ($q) use ($account) {
                if ($account->alumni_id) {
                    $q->where('alumni_id', $account->alumni_id);
                }
                if ($account->email) {
                    $q->orWhereRaw('LOWER(donor_email) = ?', [strtolower((string) $account->email)]);
                    $q->orWhereHas('donation', function ($d) use ($account) {
                        $this->applyDonorOwnershipConditions($d, $account);
                    });
                }
            })
            ->first();
        if (! $certificate) {
            abort(404);
        }

        return $certificate;
    }

    protected function receiptOwnedByAccount(AlumniDonationReceipt $receipt, AlumniAccount $account): bool
    {
        return $this->donorOwnedQuery($account)->whereKey($receipt->donation_id)->exists();
    }

    protected function syncAccounting(AlumniDonation $donation, AlumniDonationCampaign $campaign, ?string $userId): AlumniDonation
    {
        if ($donation->donation_type === AlumniDonation::TYPE_IN_KIND) {
            $donation->update(['accounting_sync_status' => 'skipped', 'accounting_sync_error' => null]);

            return $donation->fresh();
        }
        try {
            $fund = $this->campaigns->ensureCampaignFund($campaign, $userId);
            $entry = $this->income->createIncome($donation->tenant_id, [
                'income_kind' => 'donation',
                'amount' => round((float) $donation->amount, 2),
                'entry_date' => ($donation->paid_at ?: now())->toDateString(),
                'payment_method' => $this->accountingPaymentMethod($donation->payment_method),
                'donor_name' => $donation->is_anonymous ? 'Anonymous Donor' : $donation->donor_name,
                'donor_info' => trim(implode(' | ', array_filter([
                    $donation->donor_email,
                    $donation->donor_mobile,
                    $donation->organization,
                    $donation->is_corporate ? $donation->company_name : null,
                    'Campaign: '.$campaign->title,
                    'Donation: '.$donation->donation_number,
                ]))),
                'donation_type' => $this->campaigns->accountingDonationType($campaign->campaign_type),
                'fund_id' => $fund->id,
                'fund_name' => $fund->name,
                'reference_number' => $donation->donation_number,
                'notes' => 'Alumni donation '.$donation->donation_number.' for campaign: '.$campaign->title,
            ], $userId);
            $donation->update([
                'accounting_sync_status' => 'synced',
                'accounting_sync_error' => null,
                'accounting_income_entry_id' => $entry->id,
                'accounting_fund_id' => $fund->id,
            ]);
        } catch (\Throwable $e) {
            $donation->update([
                'accounting_sync_status' => 'failed',
                'accounting_sync_error' => Str::limit($e->getMessage(), 1000, ''),
            ]);
        }

        return $donation->fresh();
    }

    protected function applyPaidDonationToCampaign(AlumniDonation $donation, AlumniDonationCampaign $campaign): void
    {
        $amount = round((float) $donation->amount, 2);
        $isNewDonor = $this->isNewCampaignDonor($donation);
        $campaign->refresh();
        $campaign->raised_amount = round((float) $campaign->raised_amount + $amount, 2);
        $campaign->collected_amount = round((float) $campaign->collected_amount + $amount, 2);
        if ($isNewDonor) {
            $campaign->donor_count = (int) $campaign->donor_count + 1;
        }
        $campaign->save();
    }

    protected function isNewCampaignDonor(AlumniDonation $donation): bool
    {
        $query = AlumniDonation::where('tenant_id', $donation->tenant_id)
            ->where('campaign_id', $donation->campaign_id)
            ->whereIn('status', ['paid', 'confirmed', 'completed'])
            ->where('id', '!=', $donation->id);
        if ($donation->alumni_id) {
            $query->where('alumni_id', $donation->alumni_id);
        } elseif ($donation->donor_email) {
            $query->whereRaw('LOWER(donor_email) = ?', [strtolower((string) $donation->donor_email)]);
        } elseif ($donation->donor_mobile) {
            $query->where('donor_mobile', $donation->donor_mobile);
        } else {
            $query->where('donor_name', $donation->donor_name);
        }

        return ! $query->exists();
    }

    protected function applyRecurringOnConfirm(AlumniDonation $donation): void
    {
        $recurring = AlumniDonationRecurring::where('tenant_id', $donation->tenant_id)->find($donation->recurring_id);
        if (! $recurring || $recurring->status === AlumniDonationRecurring::STATUS_CANCELLED) {
            return;
        }
        $base = $donation->paid_at ? Carbon::instance($donation->paid_at) : now();
        $recurring->update([
            'last_donation_id' => $donation->id,
            'initial_donation_id' => $recurring->initial_donation_id ?: $donation->id,
            'total_collected' => round((float) $recurring->total_collected + (float) $donation->amount, 2),
            'next_due_date' => $this->nextDueDate((string) $recurring->frequency, $base),
        ]);
    }

    protected function nextDueDate(string $frequency, ?Carbon $base = null): string
    {
        $from = ($base ? $base->copy() : now()->copy());
        $next = match ($frequency) {
            AlumniDonation::FREQUENCY_QUARTERLY => $from->addMonthsNoOverflow(3),
            AlumniDonation::FREQUENCY_ANNUAL => $from->addYearNoOverflow(),
            default => $from->addMonthNoOverflow(),
        };

        return $next->toDateString();
    }

    protected function generateReceiptForDonation(AlumniDonation $donation, User|AlumniAccount|null $actor = null): ?AlumniDonationReceipt
    {
        $tenantId = $donation->tenant_id;
        $existing = AlumniDonationReceipt::where('tenant_id', $tenantId)
            ->where('donation_id', $donation->id)
            ->where('is_duplicate', false)
            ->first();
        if ($existing) {
            return $existing;
        }
        $campaign = $donation->campaign ?: $this->campaigns->findCampaign($tenantId, $donation->campaign_id);
        $school = $this->schoolInfo($tenantId);
        $displayName = $donation->is_anonymous
            ? 'Anonymous Donor'
            : ($donation->is_corporate && $donation->company_name ? $donation->company_name : $donation->donor_name);
        $receiptNumber = $this->nextReceiptNumber($tenantId);
        $verifyCode = $this->nextVerifyCode();
        $verifyUrl = $this->verifyUrl($verifyCode);
        $taxInformation = null;
        if ($donation->tax_exemption_applicable) {
            $parts = ['Tax Exemption Applicable'];
            if ($donation->tax_number) {
                $parts[] = 'Tax Number: '.$donation->tax_number;
            }
            if ($donation->donor_tin) {
                $parts[] = 'Donor TIN: '.$donation->donor_tin;
            }
            $parts[] = 'School TIN: '.($school['tin_number'] ?: 'N/A');
            $taxInformation = implode(' | ', $parts);
        }
        $thankYou = 'Thank you for your generous donation to '.$campaign->title.'. Your contribution makes a lasting difference.';

        $receipt = AlumniDonationReceipt::create([
            'tenant_id' => $tenantId,
            'donation_id' => $donation->id,
            'campaign_id' => $campaign->id,
            'receipt_number' => $receiptNumber,
            'verify_code' => $verifyCode,
            'donor_display_name' => $displayName,
            'donor_email' => $donation->donor_email,
            'donor_mobile' => $donation->donor_mobile,
            'is_anonymous' => (bool) $donation->is_anonymous,
            'campaign_title' => $campaign->title,
            'amount' => round((float) $donation->amount, 2),
            'donation_type' => $donation->donation_type,
            'payment_method' => $donation->payment_method,
            'transaction_id' => $donation->transaction_id,
            'paid_at' => $donation->paid_at ?: now(),
            'school_name' => $school['name'],
            'school_address' => $school['address'],
            'authorized_signature' => $school['authorized_signature'],
            'tax_information' => $taxInformation,
            'thank_you_message' => $thankYou,
            'verification_url' => $verifyUrl,
            'qr_payload' => $this->qrDataUri($verifyUrl),
            'is_duplicate' => false,
            'metadata' => [
                'campaign_type' => $campaign->campaign_type,
                'campaign_slug' => $campaign->slug,
                'in_kind_category' => $donation->in_kind_category,
                'school_email' => $school['email'],
                'school_phone' => $school['phone'],
                'school_logo_url' => $school['logo_url'],
            ],
            'created_by' => $actor instanceof User ? $actor->id : null,
        ]);
        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_receipt_generated',
            'alumni_donation_receipt',
            $receipt->id,
            null,
            ['receipt_number' => $receipt->receipt_number, 'donation_id' => $donation->id, 'amount' => (float) $receipt->amount],
            $campaign->id,
            $donation->id
        );

        return $receipt;
    }

    protected function distributeReceipt(AlumniDonationReceipt $receipt, ?AlumniDonation $donation, User|AlumniAccount|null $actor = null): AlumniDonationReceipt
    {
        $receipt = $receipt->fresh();
        if (! $receipt) {
            return $receipt;
        }
        $variables = $this->receiptVariables($receipt, $donation);
        $tenantId = $receipt->tenant_id;
        $emailSent = false;
        $smsSent = false;
        $appNotified = false;
        if ($receipt->donor_email) {
            $emailSent = $this->sendAlumniNotification(
                $tenantId,
                'alumni.donation_receipt',
                'email',
                $variables,
                $receipt->donor_email,
                $receipt->donor_mobile
            );
        }
        if ($receipt->donor_mobile) {
            $smsSent = $this->sendAlumniNotification(
                $tenantId,
                'alumni.donation_receipt',
                'sms',
                $variables,
                null,
                $receipt->donor_mobile
            );
        }
        $account = $donation && $donation->account_id ? AlumniAccount::find($donation->account_id) : null;
        if ($account) {
            $portal = $this->notifyPortal(
                $account,
                'Donation Receipt '.$receipt->receipt_number,
                $receipt->thank_you_message,
                'system',
                'alumni.donation_receipt',
                ['receipt_id' => $receipt->id, 'donation_id' => $receipt->donation_id, 'verify_url' => $receipt->verification_url],
                $variables['receipt_url'],
                'alumni_donation_receipt',
                $receipt->id
            );
            $pushSent = $this->sendAlumniNotification(
                $tenantId,
                'alumni.donation_receipt',
                'push',
                $variables,
                $receipt->donor_email,
                $receipt->donor_mobile
            );
            $appNotified = $portal !== null || $pushSent;
        }
        $updates = [];
        if ($emailSent && ! $receipt->email_sent_at) {
            $updates['email_sent_at'] = now();
        }
        if ($smsSent && ! $receipt->sms_sent_at) {
            $updates['sms_sent_at'] = now();
        }
        if ($appNotified && ! $receipt->app_notified_at) {
            $updates['app_notified_at'] = now();
        }
        if ($updates) {
            $receipt->update($updates);
        }
        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_receipt_sent',
            'alumni_donation_receipt',
            $receipt->id,
            null,
            ['email_sent' => $emailSent, 'sms_sent' => $smsSent, 'app_notified' => $appNotified],
            $receipt->campaign_id,
            $receipt->donation_id
        );

        return $receipt->fresh();
    }

    protected function receiptVariables(AlumniDonationReceipt $receipt, ?AlumniDonation $donation): array
    {
        $school = $this->schoolInfo($receipt->tenant_id);
        $receiptUrl = rtrim((string) config('app.url'), '/').'/alumni/donations/receipts/'.$receipt->receipt_number;

        return [
            'message' => $receipt->thank_you_message ?: 'Thank you for your donation.',
            'alumni_name' => $receipt->donor_display_name,
            'donor_name' => $receipt->donor_display_name,
            'school_name' => $receipt->school_name ?: $school['name'],
            'donation_receipt_number' => $receipt->receipt_number,
            'donation_number' => $donation?->donation_number,
            'receipt_number' => $receipt->receipt_number,
            'donation_amount' => number_format((float) $receipt->amount, 2),
            'donation_campaign' => $receipt->campaign_title,
            'donation_payment_method' => AlumniDonation::PAYMENT_METHODS[$receipt->payment_method] ?? (string) $receipt->payment_method,
            'donation_transaction_id' => $receipt->transaction_id ?: '-',
            'donation_date' => $receipt->paid_at?->format('d M Y, h:i A'),
            'donation_message' => $receipt->thank_you_message,
            'donation_verify_url' => $receipt->verification_url,
            'receipt_url' => $receiptUrl,
            'date' => now()->toDateString(),
        ];
    }

    protected function createDuplicateReceiptCopy(AlumniDonationReceipt $original, AlumniDonationDuplicateReceiptRequest $request, User $actor): AlumniDonationReceipt
    {
        $tenantId = $original->tenant_id;
        $verifyCode = $this->nextVerifyCode();
        $verifyUrl = $this->verifyUrl($verifyCode);
        $receipt = AlumniDonationReceipt::create([
            'tenant_id' => $tenantId,
            'donation_id' => $original->donation_id,
            'campaign_id' => $original->campaign_id,
            'receipt_number' => $this->nextReceiptNumber($tenantId),
            'verify_code' => $verifyCode,
            'donor_display_name' => $original->donor_display_name,
            'donor_email' => $original->donor_email,
            'donor_mobile' => $original->donor_mobile,
            'is_anonymous' => $original->is_anonymous,
            'campaign_title' => $original->campaign_title,
            'amount' => $original->amount,
            'donation_type' => $original->donation_type,
            'payment_method' => $original->payment_method,
            'transaction_id' => $original->transaction_id,
            'paid_at' => $original->paid_at,
            'school_name' => $original->school_name,
            'school_address' => $original->school_address,
            'authorized_signature' => $original->authorized_signature,
            'tax_information' => $original->tax_information,
            'thank_you_message' => $original->thank_you_message,
            'verification_url' => $verifyUrl,
            'qr_payload' => $this->qrDataUri($verifyUrl),
            'is_duplicate' => true,
            'original_receipt_id' => $original->id,
            'metadata' => array_merge($original->metadata ?? [], [
                'duplicate_of' => $original->receipt_number,
                'duplicate_request_id' => $request->id,
                'duplicated_at' => now()->toIso8601String(),
            ]),
            'created_by' => $actor->id,
        ]);
        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_receipt_generated',
            'alumni_donation_receipt',
            $receipt->id,
            null,
            ['receipt_number' => $receipt->receipt_number, 'is_duplicate' => true, 'original_receipt_id' => $original->id],
            $original->campaign_id,
            $original->donation_id
        );

        return $receipt;
    }

    protected function taxCertificateForDonation(AlumniDonation $donation, User|AlumniAccount|null $actor = null): ?AlumniDonationTaxCertificate
    {
        if (! $donation->tax_exemption_applicable) {
            return null;
        }

        return $this->createTaxCertificateForDonation($donation, $actor);
    }

    protected function createTaxCertificateForDonation(AlumniDonation $donation, User|AlumniAccount|null $actor = null, array $data = []): AlumniDonationTaxCertificate
    {
        $existing = AlumniDonationTaxCertificate::where('tenant_id', $donation->tenant_id)
            ->where('donation_id', $donation->id)
            ->where('certificate_type', AlumniDonationTaxCertificate::TYPE_SINGLE)
            ->first();
        if ($existing) {
            return $existing;
        }
        $campaign = $donation->campaign ?: $this->campaigns->findCampaign($donation->tenant_id, $donation->campaign_id);
        $school = $this->schoolInfo($donation->tenant_id);
        $year = (int) ($donation->paid_at?->year ?? now()->year);
        $certificateNumber = $this->nextCertificateNumber($donation->tenant_id, 'TAX', $year);
        $verifyCode = $this->nextVerifyCode();
        $certificate = AlumniDonationTaxCertificate::create([
            'tenant_id' => $donation->tenant_id,
            'donation_id' => $donation->id,
            'alumni_id' => $donation->alumni_id,
            'certificate_number' => $certificateNumber,
            'certificate_type' => AlumniDonationTaxCertificate::TYPE_SINGLE,
            'certificate_year' => $year,
            'donor_name' => trim((string) ($data['donor_name'] ?? '')) ?: $donation->donor_name,
            'donor_email' => trim((string) ($data['donor_email'] ?? '')) ?: $donation->donor_email,
            'donor_mobile' => trim((string) ($data['donor_mobile'] ?? '')) ?: $donation->donor_mobile,
            'donor_tin' => trim((string) ($data['donor_tin'] ?? '')) ?: $donation->donor_tin,
            'tax_number' => trim((string) ($data['tax_number'] ?? '')) ?: ($donation->tax_number ?: $school['tin_number']),
            'total_amount' => round((float) $donation->amount, 2),
            'donation_count' => 1,
            'verify_code' => $verifyCode,
            'verification_url' => $this->verifyUrl($verifyCode),
            'issued_at' => now(),
            'issued_by' => $actor instanceof User ? $actor->id : null,
            'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
            'metadata' => [
                'donation_number' => $donation->donation_number,
                'campaign_id' => $campaign->id,
                'campaign_title' => $campaign->title,
                'payment_method' => $donation->payment_method,
                'paid_at' => $donation->paid_at?->toIso8601String(),
                'school_name' => $school['name'],
                'school_tin' => $school['tin_number'],
            ],
        ]);
        $this->donationAuditLog(
            $donation->tenant_id,
            $actor,
            'alumni_donation_tax_certificate_generated',
            'alumni_donation_tax_certificate',
            $certificate->id,
            null,
            ['certificate_number' => $certificate->certificate_number, 'donation_id' => $donation->id, 'amount' => (float) $donation->amount],
            $campaign->id,
            $donation->id
        );

        return $certificate->fresh(['donation']);
    }

    protected function createAnnualTaxCertificate(string $tenantId, array $data, User $actor): AlumniDonationTaxCertificate
    {
        $year = (int) ($data['certificate_year'] ?? $data['year'] ?? now()->year);
        if ($year < 2000 || $year > ((int) now()->year + 1)) {
            $this->fail('Certificate year is invalid.', 'certificate_year');
        }
        $alumniId = trim((string) ($data['alumni_id'] ?? ''));
        $donorEmail = trim((string) ($data['donor_email'] ?? ''));
        $donorTin = trim((string) ($data['donor_tin'] ?? ''));
        if ($donorEmail !== '' && ! filter_var($donorEmail, FILTER_VALIDATE_EMAIL)) {
            $this->fail('Donor email is invalid.', 'donor_email');
        }
        if ($alumniId === '' && $donorEmail === '' && $donorTin === '') {
            $this->fail('Provide donor email, donor TIN or alumni id to generate an annual tax certificate.', 'donor_email');
        }

        $query = AlumniDonation::where('tenant_id', $tenantId)
            ->whereIn('status', ['paid', 'confirmed', 'completed'])
            ->where('tax_exemption_applicable', true)
            ->whereYear('paid_at', $year);
        if ($alumniId !== '') {
            $query->where('alumni_id', $alumniId);
        } elseif ($donorEmail !== '') {
            $query->whereRaw('LOWER(donor_email) = ?', [strtolower($donorEmail)]);
        } else {
            $query->where('donor_tin', $donorTin);
        }
        $donations = $query->orderByDesc('paid_at')->get();
        if ($donations->isEmpty()) {
            $this->fail('No tax-exempt paid donations were found for the given donor and year.', 'certificate_year');
        }
        $latest = $donations->first();
        $school = $this->schoolInfo($tenantId);
        $certificateNumber = $this->nextCertificateNumber($tenantId, 'ATC', $year);
        $verifyCode = $this->nextVerifyCode();
        $certificate = AlumniDonationTaxCertificate::create([
            'tenant_id' => $tenantId,
            'donation_id' => null,
            'alumni_id' => $alumniId !== '' ? $alumniId : $latest->alumni_id,
            'certificate_number' => $certificateNumber,
            'certificate_type' => AlumniDonationTaxCertificate::TYPE_ANNUAL,
            'certificate_year' => $year,
            'donor_name' => trim((string) ($data['donor_name'] ?? '')) ?: $latest->donor_name,
            'donor_email' => $donorEmail !== '' ? $donorEmail : $latest->donor_email,
            'donor_mobile' => trim((string) ($data['donor_mobile'] ?? '')) ?: $latest->donor_mobile,
            'donor_tin' => $donorTin !== '' ? $donorTin : $latest->donor_tin,
            'tax_number' => trim((string) ($data['tax_number'] ?? '')) ?: ($latest->tax_number ?: $school['tin_number']),
            'total_amount' => round((float) $donations->sum('amount'), 2),
            'donation_count' => $donations->count(),
            'verify_code' => $verifyCode,
            'verification_url' => $this->verifyUrl($verifyCode),
            'issued_at' => now(),
            'issued_by' => $actor->id,
            'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
            'metadata' => [
                'donation_ids' => $donations->pluck('id')->values()->all(),
                'donation_numbers' => $donations->pluck('donation_number')->filter()->values()->all(),
                'campaign_ids' => $donations->pluck('campaign_id')->unique()->values()->all(),
                'school_name' => $school['name'],
                'school_tin' => $school['tin_number'],
            ],
        ]);
        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_tax_certificate_generated',
            'alumni_donation_tax_certificate',
            $certificate->id,
            null,
            [
                'certificate_number' => $certificate->certificate_number,
                'certificate_type' => 'annual',
                'certificate_year' => $year,
                'donation_count' => $donations->count(),
                'total_amount' => round((float) $donations->sum('amount'), 2),
            ]
        );

        return $certificate->fresh(['donation']);
    }

    protected function nextDonationNumber(string $tenantId): string
    {
        $prefix = 'DON-'.now()->format('Ym').'-';
        $last = AlumniDonation::where('tenant_id', $tenantId)
            ->where('donation_number', 'like', $prefix.'%')
            ->orderByDesc('donation_number')
            ->value('donation_number');
        $seq = $last ? ((int) substr((string) $last, -4)) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    protected function nextReceiptNumber(string $tenantId): string
    {
        $prefix = 'RCP-'.now()->format('Ym').'-';
        $last = AlumniDonationReceipt::where('tenant_id', $tenantId)
            ->where('receipt_number', 'like', $prefix.'%')
            ->orderByDesc('receipt_number')
            ->value('receipt_number');
        $seq = $last ? ((int) substr((string) $last, -4)) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    protected function nextCertificateNumber(string $tenantId, string $prefix, int $year): string
    {
        $base = $prefix.'-'.$year.'-';
        $last = AlumniDonationTaxCertificate::where('tenant_id', $tenantId)
            ->where('certificate_number', 'like', $base.'%')
            ->orderByDesc('certificate_number')
            ->value('certificate_number');
        $seq = $last ? ((int) substr((string) $last, -4)) + 1 : 1;

        return $base.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    protected function nextVerifyCode(): string
    {
        do {
            $code = strtoupper(Str::random(32));
            $exists = AlumniDonationReceipt::where('verify_code', $code)->exists()
                || AlumniDonationTaxCertificate::where('verify_code', $code)->exists();
        } while ($exists);

        return $code;
    }

    protected function verifyUrl(string $code): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/alumni/donations/receipts/verify/'.$code;
    }

    protected function qrDataUri(string $value): ?string
    {
        try {
            $svg = app(CertificateQrService::class)->buildSvg($value, ['size' => 240]);

            return 'data:image/svg+xml;base64,'.base64_encode($svg);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function accountingPaymentMethod(string $method): ?string
    {
        return match ($method) {
            AlumniDonation::METHOD_BKASH => 'bkash',
            AlumniDonation::METHOD_NAGAD => 'nagad',
            AlumniDonation::METHOD_ROCKET => 'rocket',
            AlumniDonation::METHOD_CARD => 'card',
            AlumniDonation::METHOD_BANK_TRANSFER, AlumniDonation::METHOD_PAYPAL => 'bank_transfer',
            default => null,
        };
    }

    protected function schoolInfo(string $tenantId): array
    {
        $tenant = Tenant::find($tenantId);
        $name = $tenant?->name_en ?: ($tenant?->name_bn ?: (string) config('app.name'));
        $address = null;
        $signature = null;
        if ($tenant) {
            try {
                $addressRow = $tenant->addresses()->where('is_primary', true)->first() ?: $tenant->addresses()->first();
                if ($addressRow) {
                    $address = $addressRow->full_address ?: trim(implode(', ', array_filter([
                        $addressRow->village_area ?? null,
                        $addressRow->upazila ?? null,
                        $addressRow->district ?? null,
                        $addressRow->division ?? null,
                        $addressRow->post_code ?? null,
                    ])));
                    $address = $address !== '' ? $address : null;
                }
            } catch (\Throwable) {
                $address = null;
            }
            try {
                $contact = $tenant->contacts()->orderByDesc('is_primary')->first();
                if ($contact) {
                    $signature = $contact->name_en ?: $contact->name_bn;
                }
            } catch (\Throwable) {
                $signature = null;
            }
        }

        return [
            'name' => $name,
            'address' => $address,
            'authorized_signature' => $signature ?: ($name.' - Principal'),
            'email' => $tenant?->email,
            'phone' => $tenant?->phone_primary,
            'tin_number' => $tenant?->tin_number,
            'logo_url' => $tenant?->logo_url,
        ];
    }

    protected function maskEmail(?string $email): ?string
    {
        if (! $email || ! str_contains($email, '@')) {
            return $email;
        }
        [$user, $domain] = explode('@', $email, 2);
        $visible = substr($user, 0, 2);
        $masked = $visible.str_repeat('*', max(1, strlen($user) - strlen($visible)));

        return $masked.'@'.$domain;
    }

    protected function maskMobile(?string $mobile): ?string
    {
        if (! $mobile) {
            return null;
        }
        $len = strlen($mobile);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return substr($mobile, 0, 2).str_repeat('*', $len - 4).substr($mobile, -2);
    }

    protected function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? false;
    }
}
