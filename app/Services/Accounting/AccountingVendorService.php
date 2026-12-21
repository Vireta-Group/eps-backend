<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingVoucher;
use App\Models\CanteenItem;
use App\Models\GoodsReceiptNote;
use App\Models\GoodsReceiptNoteItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\Tenant;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Models\VendorInvoice;
use App\Models\VendorInvoiceItem;
use App\Models\VendorPayment;
use App\Models\VendorPaymentSchedule;
use App\Models\VendorRating;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class AccountingVendorService
{
    private const PAYMENT_METHODS = ['cash', 'cheque', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'card'];

    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingLedgerService $ledger
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function normalizePaymentMethod(?string $method): ?string
    {
        $method = strtolower(trim(str_replace([' ', '-'], '_', (string) $method)));
        if ($method === '') {
            return null;
        }

        $map = [
            'bank' => 'bank_transfer',
            'banktransfer' => 'bank_transfer',
            'net_banking' => 'bank_transfer',
            'check' => 'cheque',
        ];
        $method = $map[$method] ?? $method;

        return in_array($method, self::PAYMENT_METHODS, true) ? $method : null;
    }

    private function nextNumber(string $modelClass, string $tenantId, string $column, string $prefix, int $pad = 3): string
    {
        $numbers = $modelClass::where('tenant_id', $tenantId)
            ->where($column, 'like', $prefix.'%')
            ->pluck($column);

        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            $max = max($max, $pos !== false ? (int) substr((string) $number, $pos + 1) : 0);
        }

        return $prefix.str_pad((string) ($max + 1), $pad, '0', STR_PAD_LEFT);
    }

    private function tenantName(string $tenantId): ?string
    {
        $tenant = Tenant::where('id', $tenantId)->first(['name_en', 'name_bn']);

        return $tenant?->name_en ?: $tenant?->name_bn;
    }

    // ── Vendors ─────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createVendor(string $tenantId, array $data, ?string $userId = null): Vendor
    {
        $this->chart->ensureDefaults($tenantId);

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $this->fail('name', 'Vendor name is required.');
        }

        $vendorType = (string) ($data['vendor_type'] ?? Vendor::TYPE_SUPPLIER);
        if (! in_array($vendorType, Vendor::TYPES, true)) {
            $this->fail('vendor_type', 'Vendor type must be one of: '.implode(', ', Vendor::TYPES).'.');
        }

        $paymentTerms = (string) ($data['payment_terms'] ?? 'net_30');
        if (! in_array($paymentTerms, Vendor::TERMS, true)) {
            $this->fail('payment_terms', 'Payment terms must be one of: '.implode(', ', Vendor::TERMS).'.');
        }

        $status = (string) ($data['status'] ?? Vendor::STATUS_ACTIVE);
        if (! in_array($status, Vendor::STATUSES, true)) {
            $this->fail('status', 'Status must be active or inactive.');
        }

        $creditLimit = round((float) ($data['credit_limit'] ?? 0), 2);
        if ($creditLimit < 0) {
            $this->fail('credit_limit', 'Credit limit cannot be negative.');
        }

        $email = isset($data['email']) ? trim((string) $data['email']) : null;
        if ($email !== null && $email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail('email', 'Vendor email is not valid.');
        }

        $vendor = Vendor::create([
            'tenant_id' => $tenantId,
            'code' => $this->nextNumber(Vendor::class, $tenantId, 'code', 'VEN-', 4),
            'name' => $name,
            'vendor_type' => $vendorType,
            'contact_person' => $data['contact_person'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $email !== '' ? $email : null,
            'address' => $data['address'] ?? null,
            'tin_number' => $data['tin_number'] ?? $data['business_registration_number'] ?? null,
            'business_registration_number' => $data['business_registration_number'] ?? null,
            'bank_name' => $data['bank_name'] ?? null,
            'bank_account_name' => $data['bank_account_name'] ?? null,
            'bank_account_number' => $data['bank_account_number'] ?? null,
            'bank_branch' => $data['bank_branch'] ?? null,
            'payment_terms' => $paymentTerms,
            'credit_limit' => $creditLimit,
            'category' => $data['category'] ?? null,
            'status' => $status,
            'average_rating' => 0,
            'total_ratings' => 0,
            'notes' => $data['notes'] ?? null,
            'is_demo' => false,
            'created_by' => $userId ?: null,
        ]);

        return $vendor->fresh(['documents', 'ratings']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateVendor(Vendor $vendor, array $data): Vendor
    {
        $updates = [];

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                $this->fail('name', 'Vendor name is required.');
            }
            $updates['name'] = $name;
        }

        if (array_key_exists('vendor_type', $data)) {
            if (! in_array($data['vendor_type'], Vendor::TYPES, true)) {
                $this->fail('vendor_type', 'Vendor type must be one of: '.implode(', ', Vendor::TYPES).'.');
            }
            $updates['vendor_type'] = $data['vendor_type'];
        }

        if (array_key_exists('payment_terms', $data)) {
            if (! in_array($data['payment_terms'], Vendor::TERMS, true)) {
                $this->fail('payment_terms', 'Payment terms must be one of: '.implode(', ', Vendor::TERMS).'.');
            }
            $updates['payment_terms'] = $data['payment_terms'];
        }

        if (array_key_exists('status', $data)) {
            if (! in_array($data['status'], Vendor::STATUSES, true)) {
                $this->fail('status', 'Status must be active or inactive.');
            }
            $updates['status'] = $data['status'];
        }

        if (array_key_exists('credit_limit', $data)) {
            $creditLimit = round((float) $data['credit_limit'], 2);
            if ($creditLimit < 0) {
                $this->fail('credit_limit', 'Credit limit cannot be negative.');
            }
            $updates['credit_limit'] = $creditLimit;
        }

        if (array_key_exists('email', $data)) {
            $email = trim((string) $data['email']);
            if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->fail('email', 'Vendor email is not valid.');
            }
            $updates['email'] = $email !== '' ? $email : null;
        }

        $simple = [
            'contact_person', 'phone', 'address', 'tin_number', 'business_registration_number',
            'bank_name', 'bank_account_name', 'bank_account_number', 'bank_branch', 'category', 'notes',
        ];
        foreach ($simple as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }

        if ($updates !== []) {
            $vendor->update($updates);
        }

        return $vendor->fresh(['documents', 'ratings']);
    }

    public function deleteVendor(Vendor $vendor): void
    {
        $hasOrders = PurchaseOrder::where('tenant_id', $vendor->tenant_id)->where('vendor_id', $vendor->id)->exists();
        $hasInvoices = VendorInvoice::where('tenant_id', $vendor->tenant_id)->where('vendor_id', $vendor->id)->exists();
        $hasPayments = VendorPayment::where('tenant_id', $vendor->tenant_id)->where('vendor_id', $vendor->id)->exists();

        if ($hasOrders || $hasInvoices || $hasPayments) {
            $this->fail('vendor', 'Vendor has purchase orders, invoices or payments. Mark the vendor inactive instead.');
        }

        $vendor->delete();
    }

    public function vendorOutstandingAmount(string $tenantId, string $vendorId): float
    {
        return round((float) VendorInvoice::where('tenant_id', $tenantId)
            ->where('vendor_id', $vendorId)
            ->where('status', '!=', VendorInvoice::STATUS_CANCELLED)
            ->where('balance_amount', '>', 0)
            ->sum('balance_amount'), 2);
    }

    /**
     * @return array<string, mixed>
     */
    public function vendorDetails(Vendor $vendor): array
    {
        $vendor->load([
            'documents',
            'ratings' => fn ($q) => $q->latest()->limit(25),
        ]);

        $outstanding = $this->vendorOutstandingAmount($vendor->tenant_id, $vendor->id);
        $overdue = round((float) VendorInvoice::where('tenant_id', $vendor->tenant_id)
            ->where('vendor_id', $vendor->id)
            ->whereNotIn('status', [VendorInvoice::STATUS_CANCELLED, VendorInvoice::STATUS_PAID])
            ->where('balance_amount', '>', 0)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', now()->toDateString())
            ->sum('balance_amount'), 2);

        $creditLimit = round((float) $vendor->credit_limit, 2);

        return [
            'vendor' => $vendor,
            'outstanding' => [
                'total_outstanding' => $outstanding,
                'overdue_amount' => $overdue,
                'current_amount' => round(max($outstanding - $overdue, 0), 2),
            ],
            'credit' => [
                'credit_limit' => $creditLimit,
                'used' => $outstanding,
                'available' => $creditLimit > 0 ? round(max($creditLimit - $outstanding, 0), 2) : null,
                'exceeded' => $creditLimit > 0 && $outstanding > $creditLimit,
            ],
            'stats' => [
                'purchase_orders' => PurchaseOrder::where('tenant_id', $vendor->tenant_id)->where('vendor_id', $vendor->id)->count(),
                'invoices' => VendorInvoice::where('tenant_id', $vendor->tenant_id)->where('vendor_id', $vendor->id)->count(),
                'payments' => VendorPayment::where('tenant_id', $vendor->tenant_id)->where('vendor_id', $vendor->id)->count(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function addVendorDocument(Vendor $vendor, array $data, ?string $userId = null): VendorDocument
    {
        $type = (string) ($data['document_type'] ?? '');
        if (! in_array($type, Vendor::DOCUMENT_TYPES, true)) {
            $this->fail('document_type', 'Document type must be one of: '.implode(', ', Vendor::DOCUMENT_TYPES).'.');
        }

        $filePath = trim((string) ($data['file_path'] ?? ''));
        if ($filePath === '') {
            $this->fail('file_path', 'Document file path is required.');
        }

        return VendorDocument::create([
            'tenant_id' => $vendor->tenant_id,
            'vendor_id' => $vendor->id,
            'document_type' => $type,
            'title' => $data['title'] ?? null,
            'file_path' => $filePath,
            'expiry_date' => $data['expiry_date'] ?? null,
            'notes' => $data['notes'] ?? null,
            'is_demo' => false,
            'created_by' => $userId ?: null,
        ])->fresh();
    }

    public function deleteVendorDocument(VendorDocument $document): void
    {
        $document->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{rating: VendorRating, vendor: Vendor}
     */
    public function rateVendor(Vendor $vendor, array $data, ?string $userId = null): array
    {
        $scores = [];
        foreach (['quality', 'delivery_time', 'price', 'service'] as $criterion) {
            $value = round((float) ($data[$criterion] ?? 0), 2);
            if ($value < 1 || $value > 5) {
                $this->fail($criterion, ucfirst(str_replace('_', ' ', $criterion)).' rating must be between 1 and 5.');
            }
            $scores[$criterion] = $value;
        }

        $purchaseOrderId = $data['purchase_order_id'] ?? null;
        if ($purchaseOrderId) {
            $po = PurchaseOrder::where('tenant_id', $vendor->tenant_id)->where('id', $purchaseOrderId)->first();
            if (! $po) {
                $this->fail('purchase_order_id', 'Purchase order not found.');
            }
            if ($po->vendor_id !== $vendor->id) {
                $this->fail('purchase_order_id', 'Purchase order does not belong to this vendor.');
            }
        }

        $overall = round(($scores['quality'] + $scores['delivery_time'] + $scores['price'] + $scores['service']) / 4, 2);

        $rating = VendorRating::create($scores + [
            'tenant_id' => $vendor->tenant_id,
            'vendor_id' => $vendor->id,
            'purchase_order_id' => $purchaseOrderId ?: null,
            'overall_rating' => $overall,
            'comment' => $data['comment'] ?? null,
            'rated_by' => $userId ?: null,
            'is_demo' => false,
            'created_by' => $userId ?: null,
        ]);

        $aggregate = VendorRating::where('tenant_id', $vendor->tenant_id)
            ->where('vendor_id', $vendor->id)
            ->selectRaw('COUNT(*) as total_ratings, COALESCE(AVG(overall_rating), 0) as average_rating')
            ->first();

        $average = round((float) $aggregate->average_rating, 2);
        $total = (int) $aggregate->total_ratings;
        $vendor->update(['average_rating' => $average, 'total_ratings' => $total]);

        if ($total > 0 && $average < Vendor::LOW_RATING_THRESHOLD) {
            $exists = AccountingAlert::where('tenant_id', $vendor->tenant_id)
                ->where('alert_type', 'vendor_low_rating')
                ->where('is_read', false)
                ->get()
                ->contains(fn (AccountingAlert $a) => ($a->context['vendor_id'] ?? null) === $vendor->id);

            if (! $exists) {
                $this->chart->alert(
                    $vendor->tenant_id,
                    'vendor_low_rating',
                    'Low rating vendor: '.$vendor->name.' ('.$vendor->code.') average rating is '.number_format($average, 2).' after '.$total.' rating(s).',
                    AccountingAlert::SEVERITY_WARNING,
                    [
                        'vendor_id' => $vendor->id,
                        'vendor_code' => $vendor->code,
                        'vendor_name' => $vendor->name,
                        'average_rating' => $average,
                        'total_ratings' => $total,
                        'threshold' => Vendor::LOW_RATING_THRESHOLD,
                    ]
                );
            }
        }

        return [
            'rating' => $rating->fresh(),
            'vendor' => $vendor->fresh(),
        ];
    }

    // ── Purchase Orders ─────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createPurchaseOrder(string $tenantId, array $data, ?string $userId = null): PurchaseOrder
    {
        $this->chart->ensureDefaults($tenantId);

        $vendor = Vendor::where('tenant_id', $tenantId)->where('id', $data['vendor_id'] ?? null)->first();
        if (! $vendor) {
            $this->fail('vendor_id', 'Vendor not found.');
        }
        if ($vendor->status !== Vendor::STATUS_ACTIVE) {
            $this->fail('vendor_id', 'Selected vendor is inactive.');
        }

        $itemsInput = $data['items'] ?? [];
        if (! is_array($itemsInput) || count($itemsInput) === 0) {
            $this->fail('items', 'At least one purchase order item is required.');
        }

        $poAccountId = $data['account_id'] ?? null;
        if ($poAccountId) {
            $this->validateAccount($tenantId, $poAccountId, 'account_id');
        }

        $lines = $this->normalizePurchaseOrderItems($tenantId, $itemsInput, $poAccountId);
        $subtotal = round(array_sum(array_column($lines, 'total_amount')), 2);
        $taxAmount = round((float) ($data['tax_amount'] ?? 0), 2);
        $discountAmount = round((float) ($data['discount_amount'] ?? 0), 2);
        if ($taxAmount < 0) {
            $this->fail('tax_amount', 'Tax amount cannot be negative.');
        }
        if ($discountAmount < 0) {
            $this->fail('discount_amount', 'Discount amount cannot be negative.');
        }
        if ($discountAmount > $subtotal + $taxAmount) {
            $this->fail('discount_amount', 'Discount cannot exceed subtotal plus tax.');
        }
        $total = round($subtotal + $taxAmount - $discountAmount, 2);

        $poDate = ! empty($data['po_date']) ? Carbon::parse($data['po_date'])->toDateString() : now()->toDateString();
        $expectedDate = ! empty($data['expected_delivery_date']) ? Carbon::parse($data['expected_delivery_date'])->toDateString() : null;
        if ($expectedDate && $expectedDate < $poDate) {
            $this->fail('expected_delivery_date', 'Expected delivery date cannot be before the purchase order date.');
        }

        $terms = $data['payment_terms'] ?? $vendor->payment_terms;
        if ($terms !== null && ! in_array($terms, Vendor::TERMS, true)) {
            $this->fail('payment_terms', 'Payment terms must be one of: '.implode(', ', Vendor::TERMS).'.');
        }

        $po = DB::transaction(function () use ($tenantId, $vendor, $data, $userId, $poAccountId, $lines, $subtotal, $taxAmount, $discountAmount, $total, $poDate, $expectedDate, $terms) {
            $poNumber = $this->nextNumber(PurchaseOrder::class, $tenantId, 'po_number', 'PO-'.now()->format('Y').'-');

            $po = PurchaseOrder::create([
                'tenant_id' => $tenantId,
                'vendor_id' => $vendor->id,
                'po_number' => $poNumber,
                'po_date' => $poDate,
                'expected_delivery_date' => $expectedDate,
                'payment_terms' => $terms,
                'delivery_address' => $data['delivery_address'] ?? null,
                'special_instructions' => $data['special_instructions'] ?? null,
                'account_id' => $poAccountId ?: null,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'discount_amount' => $discountAmount,
                'total_amount' => $total,
                'status' => PurchaseOrder::STATUS_PENDING_APPROVAL,
                'is_demo' => false,
                'created_by' => $userId ?: null,
            ]);

            foreach ($lines as $line) {
                PurchaseOrderItem::create($line + [
                    'tenant_id' => $tenantId,
                    'purchase_order_id' => $po->id,
                ]);
            }

            return $po;
        });

        $creditLimit = round((float) $vendor->credit_limit, 2);
        if ($creditLimit > 0) {
            $exposure = round($this->vendorOutstandingAmount($tenantId, $vendor->id) + $total, 2);
            if ($exposure > $creditLimit) {
                $this->chart->alert(
                    $tenantId,
                    'vendor_credit_limit_exceeded',
                    'Purchase order '.$po->po_number.' exceeds credit limit for '.$vendor->name.'. Exposure '.number_format($exposure, 2).' vs limit '.number_format($creditLimit, 2).'.',
                    AccountingAlert::SEVERITY_WARNING,
                    [
                        'vendor_id' => $vendor->id,
                        'vendor_name' => $vendor->name,
                        'purchase_order_id' => $po->id,
                        'po_number' => $po->po_number,
                        'credit_limit' => $creditLimit,
                        'exposure' => $exposure,
                    ]
                );
            }
        }

        return $po->fresh($this->purchaseOrderRelations());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updatePurchaseOrder(PurchaseOrder $po, array $data, ?string $userId = null): PurchaseOrder
    {
        if ($po->status !== PurchaseOrder::STATUS_PENDING_APPROVAL) {
            $this->fail('status', 'Only purchase orders pending approval can be edited.');
        }

        $tenantId = $po->tenant_id;
        $vendorId = array_key_exists('vendor_id', $data) ? $data['vendor_id'] : $po->vendor_id;
        $vendor = Vendor::where('tenant_id', $tenantId)->where('id', $vendorId)->first();
        if (! $vendor) {
            $this->fail('vendor_id', 'Vendor not found.');
        }
        if ($vendor->status !== Vendor::STATUS_ACTIVE) {
            $this->fail('vendor_id', 'Selected vendor is inactive.');
        }

        $poAccountId = array_key_exists('account_id', $data) ? $data['account_id'] : $po->account_id;
        if ($poAccountId) {
            $this->validateAccount($tenantId, $poAccountId, 'account_id');
        }

        $updates = [
            'vendor_id' => $vendor->id,
            'account_id' => $poAccountId ?: null,
        ];

        if (array_key_exists('po_date', $data)) {
            $updates['po_date'] = Carbon::parse($data['po_date'])->toDateString();
        }
        if (array_key_exists('expected_delivery_date', $data)) {
            $updates['expected_delivery_date'] = $data['expected_delivery_date'] ? Carbon::parse($data['expected_delivery_date'])->toDateString() : null;
        }
        foreach (['payment_terms', 'delivery_address', 'special_instructions'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (isset($updates['payment_terms']) && $updates['payment_terms'] !== null && ! in_array($updates['payment_terms'], Vendor::TERMS, true)) {
            $this->fail('payment_terms', 'Payment terms must be one of: '.implode(', ', Vendor::TERMS).'.');
        }

        $poDate = $updates['po_date'] ?? $po->po_date?->toDateString() ?? now()->toDateString();
        $expectedDate = array_key_exists('expected_delivery_date', $updates)
            ? $updates['expected_delivery_date']
            : $po->expected_delivery_date?->toDateString();
        if ($expectedDate && $expectedDate < $poDate) {
            $this->fail('expected_delivery_date', 'Expected delivery date cannot be before the purchase order date.');
        }

        $hasItems = array_key_exists('items', $data);
        if ($hasItems && (! is_array($data['items']) || count($data['items']) === 0)) {
            $this->fail('items', 'At least one purchase order item is required.');
        }
        $lines = $hasItems ? $this->normalizePurchaseOrderItems($tenantId, $data['items'], $poAccountId) : null;

        $subtotal = $hasItems ? round(array_sum(array_column($lines, 'total_amount')), 2) : round((float) $po->subtotal, 2);
        $taxAmount = array_key_exists('tax_amount', $data) ? round((float) $data['tax_amount'], 2) : round((float) $po->tax_amount, 2);
        $discountAmount = array_key_exists('discount_amount', $data) ? round((float) $data['discount_amount'], 2) : round((float) $po->discount_amount, 2);
        if ($taxAmount < 0 || $discountAmount < 0) {
            $this->fail('tax_amount', 'Tax and discount amounts cannot be negative.');
        }
        if ($discountAmount > $subtotal + $taxAmount) {
            $this->fail('discount_amount', 'Discount cannot exceed subtotal plus tax.');
        }
        $total = round($subtotal + $taxAmount - $discountAmount, 2);

        $updates += [
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'discount_amount' => $discountAmount,
            'total_amount' => $total,
        ];

        DB::transaction(function () use ($po, $updates, $lines, $tenantId) {
            $po->update($updates);

            if ($lines !== null) {
                PurchaseOrderItem::where('tenant_id', $tenantId)->where('purchase_order_id', $po->id)->delete();
                foreach ($lines as $line) {
                    PurchaseOrderItem::create($line + [
                        'tenant_id' => $tenantId,
                        'purchase_order_id' => $po->id,
                    ]);
                }
            }
        });

        return $po->fresh($this->purchaseOrderRelations());
    }

    public function approvePurchaseOrder(PurchaseOrder $po, ?string $userId = null): PurchaseOrder
    {
        if ($po->status !== PurchaseOrder::STATUS_PENDING_APPROVAL) {
            $this->fail('status', 'Only purchase orders pending approval can be approved.');
        }

        $po->update([
            'status' => PurchaseOrder::STATUS_APPROVED,
            'approved_by' => $userId ?: null,
            'approved_at' => now(),
            'rejection_reason' => null,
        ]);

        return $po->fresh($this->purchaseOrderRelations());
    }

    public function rejectPurchaseOrder(PurchaseOrder $po, ?string $userId, string $reason): PurchaseOrder
    {
        if ($po->status !== PurchaseOrder::STATUS_PENDING_APPROVAL) {
            $this->fail('status', 'Only purchase orders pending approval can be rejected.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Rejection reason is mandatory.');
        }

        $po->update([
            'status' => PurchaseOrder::STATUS_REJECTED,
            'rejection_reason' => $reason,
            'approved_by' => $userId ?: null,
            'approved_at' => null,
        ]);

        return $po->fresh($this->purchaseOrderRelations());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{purchase_order: PurchaseOrder, printable: array<string, mixed>, mail_sent: bool}
     */
    public function sendPurchaseOrder(PurchaseOrder $po, array $data = []): array
    {
        if (! in_array($po->status, [PurchaseOrder::STATUS_APPROVED, PurchaseOrder::STATUS_SENT], true)) {
            $this->fail('status', 'Purchase order must be approved before it can be sent to the vendor.');
        }

        $po->loadMissing('vendor');
        $email = isset($data['email']) && trim((string) $data['email']) !== ''
            ? trim((string) $data['email'])
            : $po->vendor?->email;

        if ($email && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail('email', 'Recipient email is not valid.');
        }

        $sendEmail = array_key_exists('send_email', $data) ? (bool) $data['send_email'] : true;
        $mailSent = false;

        $po->update([
            'status' => PurchaseOrder::STATUS_SENT,
            'sent_at' => $po->sent_at ?? now(),
            'sent_to_email' => $email ?: $po->sent_to_email,
        ]);
        $po->refresh();

        $payload = $this->purchaseOrderPayload($po);

        if ($sendEmail && $email) {
            try {
                $body = $this->purchaseOrderText($payload);
                Mail::raw($body, function ($message) use ($email, $po, $payload) {
                    $message->to($email)->subject('Purchase Order '.$po->po_number.' - '.($payload['tenant_name'] ?? 'School'));
                });
                $mailSent = true;
            } catch (\Throwable $e) {
                Log::warning('Vendor purchase order email failed', [
                    'tenant_id' => $po->tenant_id,
                    'purchase_order_id' => $po->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'purchase_order' => $po->fresh($this->purchaseOrderRelations()),
            'printable' => $payload,
            'mail_sent' => $mailSent,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function purchaseOrderPayload(PurchaseOrder $po): array
    {
        $po->loadMissing(['vendor', 'items.account', 'account']);

        return [
            'tenant_id' => $po->tenant_id,
            'tenant_name' => $this->tenantName($po->tenant_id),
            'po_number' => $po->po_number,
            'po_date' => $po->po_date?->toDateString(),
            'expected_delivery_date' => $po->expected_delivery_date?->toDateString(),
            'status' => $po->status,
            'payment_terms' => $po->payment_terms,
            'delivery_address' => $po->delivery_address,
            'special_instructions' => $po->special_instructions,
            'vendor' => $po->vendor ? [
                'id' => $po->vendor->id,
                'code' => $po->vendor->code,
                'name' => $po->vendor->name,
                'contact_person' => $po->vendor->contact_person,
                'phone' => $po->vendor->phone,
                'email' => $po->vendor->email,
                'address' => $po->vendor->address,
                'tin_number' => $po->vendor->tin_number,
            ] : null,
            'items' => $po->items->map(fn (PurchaseOrderItem $item) => [
                'id' => $item->id,
                'item_description' => $item->item_description,
                'unit' => $item->unit,
                'quantity' => (float) $item->quantity,
                'received_quantity' => (float) $item->received_quantity,
                'unit_price' => (float) $item->unit_price,
                'total_amount' => (float) $item->total_amount,
                'account_code' => $item->account?->code,
                'account_name' => $item->account?->name_en,
            ])->values()->all(),
            'subtotal' => (float) $po->subtotal,
            'tax_amount' => (float) $po->tax_amount,
            'discount_amount' => (float) $po->discount_amount,
            'total_amount' => (float) $po->total_amount,
            'approved_at' => $po->approved_at?->toDateTimeString(),
            'sent_at' => $po->sent_at?->toDateTimeString(),
            'sent_to_email' => $po->sent_to_email,
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function purchaseOrderText(array $payload): string
    {
        $lines = [];
        $lines[] = ($payload['tenant_name'] ?? 'School').' - Purchase Order';
        $lines[] = 'PO Number: '.$payload['po_number'];
        $lines[] = 'PO Date: '.($payload['po_date'] ?? '-');
        $lines[] = 'Expected Delivery: '.($payload['expected_delivery_date'] ?? '-');
        $lines[] = 'Payment Terms: '.($payload['payment_terms'] ?? '-');
        $lines[] = '';
        $lines[] = 'Vendor: '.($payload['vendor']['name'] ?? '-').' ('.($payload['vendor']['code'] ?? '-').')';
        $lines[] = '';
        $lines[] = 'Items:';
        foreach ($payload['items'] as $index => $item) {
            $lines[] = sprintf(
                ' %d. %s | Qty %s %s x %s = %s',
                $index + 1,
                $item['item_description'],
                number_format((float) $item['quantity'], 2, '.', ''),
                $item['unit'] ?? '',
                number_format((float) $item['unit_price'], 2, '.', ''),
                number_format((float) $item['total_amount'], 2, '.', '')
            );
        }
        $lines[] = '';
        $lines[] = 'Subtotal: '.number_format((float) $payload['subtotal'], 2, '.', '');
        $lines[] = 'Tax: '.number_format((float) $payload['tax_amount'], 2, '.', '');
        $lines[] = 'Discount: '.number_format((float) $payload['discount_amount'], 2, '.', '');
        $lines[] = 'Total: '.number_format((float) $payload['total_amount'], 2, '.', '');
        if (! empty($payload['delivery_address'])) {
            $lines[] = '';
            $lines[] = 'Delivery Address: '.$payload['delivery_address'];
        }
        if (! empty($payload['special_instructions'])) {
            $lines[] = 'Special Instructions: '.$payload['special_instructions'];
        }

        return implode("\n", $lines);
    }

    private function validateAccount(string $tenantId, string $accountId, string $field): Account
    {
        $account = Account::where('tenant_id', $tenantId)
            ->where('id', $accountId)
            ->where('status', Account::STATUS_ACTIVE)
            ->first();
        if (! $account) {
            $this->fail($field, 'Selected account is invalid or inactive.');
        }

        return $account;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function normalizePurchaseOrderItems(string $tenantId, array $items, ?string $poAccountId): array
    {
        $normalized = [];
        foreach (array_values($items) as $index => $row) {
            if (! is_array($row)) {
                $this->fail("items.{$index}", 'Invalid purchase order item.');
            }
            $description = trim((string) ($row['item_description'] ?? $row['description'] ?? ''));
            if ($description === '') {
                $this->fail("items.{$index}.item_description", 'Item description is required.');
            }
            $quantity = round((float) ($row['quantity'] ?? 0), 2);
            if ($quantity <= 0) {
                $this->fail("items.{$index}.quantity", 'Quantity must be greater than zero.');
            }
            $unitPrice = round((float) ($row['unit_price'] ?? 0), 2);
            if ($unitPrice < 0) {
                $this->fail("items.{$index}.unit_price", 'Unit price cannot be negative.');
            }

            $accountId = $row['account_id'] ?? $poAccountId ?: null;
            if ($accountId) {
                $this->validateAccount($tenantId, $accountId, "items.{$index}.account_id");
            }

            $canteenItemId = $row['canteen_item_id'] ?? null;
            if ($canteenItemId) {
                $exists = CanteenItem::where('tenant_id', $tenantId)->where('id', $canteenItemId)->exists();
                if (! $exists) {
                    $this->fail("items.{$index}.canteen_item_id", 'Canteen item not found.');
                }
            }

            $normalized[] = [
                'item_description' => $description,
                'unit' => $row['unit'] ?? null,
                'quantity' => $quantity,
                'received_quantity' => 0,
                'unit_price' => $unitPrice,
                'total_amount' => round($quantity * $unitPrice, 2),
                'account_id' => $accountId ?: null,
                'canteen_item_id' => $canteenItemId ?: null,
            ];
        }

        return $normalized;
    }

    /**
     * @return array<int, string>
     */
    private function purchaseOrderRelations(): array
    {
        return [
            'vendor:id,code,name,vendor_type,phone,email,payment_terms,status',
            'account:id,code,name_en',
            'items.account:id,code,name_en',
            'items.canteenItem:id,name_en',
            'receipts:id,purchase_order_id,grn_number,receipt_date,total_amount',
            'invoices:id,purchase_order_id,invoice_number,invoice_date,total_amount,balance_amount,status',
        ];
    }

    // ── Goods Receipt Notes ─────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createGoodsReceipt(string $tenantId, array $data, ?string $userId = null): GoodsReceiptNote
    {
        $this->chart->ensureDefaults($tenantId);

        $po = PurchaseOrder::where('tenant_id', $tenantId)
            ->where('id', $data['purchase_order_id'] ?? null)
            ->with(['items', 'vendor'])
            ->first();
        if (! $po) {
            $this->fail('purchase_order_id', 'Purchase order not found.');
        }
        if (! in_array($po->status, [PurchaseOrder::STATUS_APPROVED, PurchaseOrder::STATUS_SENT, PurchaseOrder::STATUS_PARTIALLY_RECEIVED], true)) {
            $this->fail('purchase_order_id', 'Goods can only be received against an approved, sent or partially received purchase order.');
        }

        $rawItems = $data['items'] ?? [];
        if (! is_array($rawItems) || count($rawItems) === 0) {
            $this->fail('items', 'At least one received item is required.');
        }

        $poItems = $po->items->keyBy('id');
        $requestedByItem = [];
        $lines = [];

        foreach (array_values($rawItems) as $index => $row) {
            if (! is_array($row)) {
                $this->fail("items.{$index}", 'Invalid goods receipt item.');
            }
            $poItemId = $row['purchase_order_item_id'] ?? null;
            /** @var PurchaseOrderItem|null $poItem */
            $poItem = $poItemId ? $poItems->get($poItemId) : null;
            if (! $poItem) {
                $this->fail("items.{$index}.purchase_order_item_id", 'Item does not belong to the selected purchase order.');
            }

            $quantity = round((float) ($row['received_quantity'] ?? 0), 2);
            if ($quantity <= 0) {
                $this->fail("items.{$index}.received_quantity", 'Received quantity must be greater than zero.');
            }

            $condition = (string) ($row['condition'] ?? 'good');
            if (! in_array($condition, ['good', 'damaged', 'partial'], true)) {
                $this->fail("items.{$index}.condition", 'Condition must be good, damaged or partial.');
            }

            $remaining = round((float) $poItem->quantity - (float) $poItem->received_quantity, 2);
            $alreadyRequested = $requestedByItem[$poItem->id] ?? 0.0;
            if ($alreadyRequested + $quantity - $remaining > 0.0001) {
                $this->fail(
                    "items.{$index}.received_quantity",
                    "Received quantity for '{$poItem->item_description}' exceeds remaining ordered quantity (".number_format(max($remaining, 0), 2, '.', '').').'
                );
            }
            $requestedByItem[$poItem->id] = round($alreadyRequested + $quantity, 2);

            $unitPrice = round((float) $poItem->unit_price, 2);
            $lines[] = [
                'po_item' => $poItem,
                'purchase_order_item_id' => $poItem->id,
                'item_description' => $poItem->item_description,
                'ordered_quantity' => round((float) $poItem->quantity, 2),
                'received_quantity' => $quantity,
                'returned_quantity' => 0,
                'condition' => $condition,
                'unit_price' => $unitPrice,
                'total_amount' => round($quantity * $unitPrice, 2),
                'canteen_item_id' => $poItem->canteen_item_id,
            ];
        }

        $receiptDate = ! empty($data['receipt_date']) ? Carbon::parse($data['receipt_date'])->toDateString() : now()->toDateString();
        $totalAmount = round(array_sum(array_column($lines, 'total_amount')), 2);
        $overallCondition = $data['condition'] ?? null;
        if ($overallCondition !== null && ! in_array($overallCondition, ['good', 'damaged', 'partial'], true)) {
            $this->fail('condition', 'Condition must be good, damaged or partial.');
        }
        if ($overallCondition === null) {
            $conditions = array_unique(array_column($lines, 'condition'));
            $overallCondition = count($conditions) > 1 ? 'partial' : ($conditions[0] ?? 'good');
        }

        $grn = DB::transaction(function () use ($tenantId, $po, $data, $userId, $receiptDate, $totalAmount, $overallCondition, $lines, $requestedByItem) {
            $grnNumber = $this->nextNumber(GoodsReceiptNote::class, $tenantId, 'grn_number', 'GRN-'.now()->format('Y').'-');

            $grn = GoodsReceiptNote::create([
                'tenant_id' => $tenantId,
                'vendor_id' => $po->vendor_id,
                'purchase_order_id' => $po->id,
                'grn_number' => $grnNumber,
                'receipt_date' => $receiptDate,
                'received_by' => $data['received_by'] ?? null,
                'condition' => $overallCondition,
                'delivery_note_number' => $data['delivery_note_number'] ?? null,
                'total_amount' => $totalAmount,
                'notes' => $data['notes'] ?? null,
                'is_demo' => false,
                'created_by' => $userId ?: null,
            ]);

            $debitByAccount = [];

            foreach ($lines as $line) {
                /** @var PurchaseOrderItem $poItem */
                $poItem = $line['po_item'];

                $lockedItem = PurchaseOrderItem::where('tenant_id', $tenantId)
                    ->where('id', $poItem->id)
                    ->lockForUpdate()
                    ->first();
                if (! $lockedItem) {
                    $this->fail('items', 'Purchase order item no longer exists.');
                }

                $remaining = round((float) $lockedItem->quantity - (float) $lockedItem->received_quantity, 2);
                if ($line['received_quantity'] - $remaining > 0.0001) {
                    $this->fail('items', "Received quantity for '{$lockedItem->item_description}' exceeds remaining ordered quantity.");
                }

                $lockedItem->update([
                    'received_quantity' => round((float) $lockedItem->received_quantity + $line['received_quantity'], 2),
                ]);

                unset($line['po_item']);
                GoodsReceiptNoteItem::create($line + [
                    'tenant_id' => $tenantId,
                    'goods_receipt_note_id' => $grn->id,
                ]);

                if ($line['canteen_item_id']) {
                    $this->adjustCanteenStock($tenantId, $line['canteen_item_id'], $line['received_quantity']);
                }

                $account = $this->resolveLineAccount($tenantId, $lockedItem->account_id, $po->account_id);
                $debitByAccount[$account->id] = [
                    'account' => $account,
                    'amount' => round(($debitByAccount[$account->id]['amount'] ?? 0) + $line['total_amount'], 2),
                ];
            }

            if ($totalAmount > 0) {
                $payable = $this->ledger->resolveAccount($tenantId, 'vendor_payable', 'liability');
                $entries = [];
                foreach ($debitByAccount as $bucket) {
                    if ($bucket['amount'] <= 0) {
                        continue;
                    }
                    $entries[] = [
                        'account_id' => $bucket['account']->id,
                        'debit' => $bucket['amount'],
                        'credit' => 0,
                        'description' => 'Goods received - '.$grn->grn_number,
                    ];
                }
                $entries[] = [
                    'account_id' => $payable->id,
                    'debit' => 0,
                    'credit' => $totalAmount,
                    'description' => 'Vendor payable - '.$po->po_number,
                ];

                if (count($entries) >= 2) {
                    $voucher = $this->ledger->postVoucher([
                        'tenant_id' => $tenantId,
                        'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                        'voucher_date' => $receiptDate,
                        'narration' => 'Goods received - '.$po->po_number.' / '.$grn->grn_number.' from '.($po->vendor?->name ?? 'vendor'),
                        'module' => 'accounting_vendor',
                        'reference_type' => 'goods_receipt_note',
                        'reference_id' => $grn->id,
                        'reference_action' => 'post',
                        'entries' => $entries,
                        'created_by' => $userId ?: null,
                        'prepared_by' => $userId ?: null,
                        'approved_by' => $userId ?: null,
                    ]);
                    $grn->update(['payable_voucher_id' => $voucher->id]);
                }
            }

            $this->recalculatePurchaseOrderStatus($po);

            return $grn;
        });

        return $grn->fresh([
            'vendor:id,code,name,phone,email',
            'purchaseOrder:id,po_number,po_date,vendor_id,total_amount,status',
            'items.purchaseOrderItem:id,item_description,quantity,received_quantity,unit_price,account_id',
            'items.canteenItem:id,name_en',
            'payableVoucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
        ]);
    }

    private function resolveLineAccount(string $tenantId, ?string $itemAccountId, ?string $poAccountId): Account
    {
        $accountId = $itemAccountId ?: $poAccountId;
        if ($accountId) {
            $account = Account::where('tenant_id', $tenantId)
                ->where('id', $accountId)
                ->where('status', Account::STATUS_ACTIVE)
                ->first();
            if ($account) {
                return $account;
            }
        }

        return $this->ledger->resolveAccount($tenantId, 'administrative_expense', 'expense');
    }

    private function adjustCanteenStock(string $tenantId, ?string $canteenItemId, float $delta): void
    {
        if (! $canteenItemId || abs($delta) < 0.0001) {
            return;
        }

        $item = CanteenItem::where('tenant_id', $tenantId)
            ->where('id', $canteenItemId)
            ->lockForUpdate()
            ->first();
        if (! $item) {
            return;
        }

        $newStock = round(max(0, (float) $item->current_stock + $delta), 2);
        $item->update(['current_stock' => $newStock]);
    }

    private function recalculatePurchaseOrderStatus(PurchaseOrder $po): void
    {
        if (! in_array($po->status, [
            PurchaseOrder::STATUS_APPROVED,
            PurchaseOrder::STATUS_SENT,
            PurchaseOrder::STATUS_PARTIALLY_RECEIVED,
            PurchaseOrder::STATUS_RECEIVED,
        ], true)) {
            return;
        }

        $items = PurchaseOrderItem::where('tenant_id', $po->tenant_id)
            ->where('purchase_order_id', $po->id)
            ->get();

        $ordered = round((float) $items->sum('quantity'), 2);
        $received = round((float) $items->sum('received_quantity'), 2);

        if ($ordered > 0 && $received >= $ordered - 0.0001) {
            $status = PurchaseOrder::STATUS_RECEIVED;
        } elseif ($received > 0) {
            $status = PurchaseOrder::STATUS_PARTIALLY_RECEIVED;
        } else {
            $status = $po->sent_at ? PurchaseOrder::STATUS_SENT : PurchaseOrder::STATUS_APPROVED;
        }

        if ($status !== $po->status) {
            $po->update(['status' => $status]);
        }
    }

    // ── Purchase Returns ────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createPurchaseReturn(string $tenantId, array $data, ?string $userId = null): PurchaseReturn
    {
        $this->chart->ensureDefaults($tenantId);

        $grn = GoodsReceiptNote::where('tenant_id', $tenantId)
            ->where('id', $data['goods_receipt_note_id'] ?? null)
            ->with(['items', 'purchaseOrder'])
            ->first();
        if (! $grn) {
            $this->fail('goods_receipt_note_id', 'Goods receipt note not found.');
        }
        if (! $grn->purchaseOrder) {
            $this->fail('goods_receipt_note_id', 'Goods receipt note has no linked purchase order.');
        }

        $rawItems = $data['items'] ?? [];
        if (! is_array($rawItems) || count($rawItems) === 0) {
            $this->fail('items', 'At least one return item is required.');
        }

        $grnItems = $grn->items->keyBy('id');
        $requestedByItem = [];
        $lines = [];

        foreach (array_values($rawItems) as $index => $row) {
            if (! is_array($row)) {
                $this->fail("items.{$index}", 'Invalid return item.');
            }
            $grnItemId = $row['goods_receipt_note_item_id'] ?? null;
            /** @var GoodsReceiptNoteItem|null $grnItem */
            $grnItem = $grnItemId ? $grnItems->get($grnItemId) : null;
            if (! $grnItem) {
                $this->fail("items.{$index}.goods_receipt_note_item_id", 'Item does not belong to the selected goods receipt note.');
            }

            $quantity = round((float) ($row['quantity'] ?? 0), 2);
            if ($quantity <= 0) {
                $this->fail("items.{$index}.quantity", 'Return quantity must be greater than zero.');
            }

            $available = round((float) $grnItem->received_quantity - (float) $grnItem->returned_quantity, 2);
            $alreadyRequested = $requestedByItem[$grnItem->id] ?? 0.0;
            if ($alreadyRequested + $quantity - $available > 0.0001) {
                $this->fail(
                    "items.{$index}.quantity",
                    "Return quantity for '{$grnItem->item_description}' exceeds available received quantity (".number_format(max($available, 0), 2, '.', '').').'
                );
            }
            $requestedByItem[$grnItem->id] = round($alreadyRequested + $quantity, 2);

            $unitPrice = round((float) $grnItem->unit_price, 2);
            $lines[] = [
                'grn_item_id' => $grnItem->id,
                'purchase_order_item_id' => $grnItem->purchase_order_item_id,
                'item_description' => $grnItem->item_description,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_amount' => round($quantity * $unitPrice, 2),
                'canteen_item_id' => $grnItem->canteen_item_id,
            ];
        }

        $returnDate = ! empty($data['return_date']) ? Carbon::parse($data['return_date'])->toDateString() : now()->toDateString();
        $totalAmount = round(array_sum(array_column($lines, 'total_amount')), 2);

        $return = DB::transaction(function () use ($tenantId, $grn, $data, $userId, $returnDate, $totalAmount, $lines) {
            $returnNumber = $this->nextNumber(PurchaseReturn::class, $tenantId, 'return_number', 'PRET-'.now()->format('Y').'-');

            $return = PurchaseReturn::create([
                'tenant_id' => $tenantId,
                'vendor_id' => $grn->vendor_id,
                'purchase_order_id' => $grn->purchase_order_id,
                'goods_receipt_note_id' => $grn->id,
                'return_number' => $returnNumber,
                'return_date' => $returnDate,
                'reason' => $data['reason'] ?? null,
                'total_amount' => $totalAmount,
                'status' => 'posted',
                'notes' => $data['notes'] ?? null,
                'is_demo' => false,
                'created_by' => $userId ?: null,
            ]);

            $creditByAccount = [];

            foreach ($lines as $line) {
                $grnItem = GoodsReceiptNoteItem::where('tenant_id', $tenantId)
                    ->where('id', $line['grn_item_id'])
                    ->lockForUpdate()
                    ->first();
                if (! $grnItem) {
                    $this->fail('items', 'Goods receipt item no longer exists.');
                }

                $available = round((float) $grnItem->received_quantity - (float) $grnItem->returned_quantity, 2);
                if ($line['quantity'] - $available > 0.0001) {
                    $this->fail('items', 'Return quantity exceeds available received quantity.');
                }

                $grnItem->update([
                    'returned_quantity' => round((float) $grnItem->returned_quantity + $line['quantity'], 2),
                ]);

                if ($line['purchase_order_item_id']) {
                    $poItem = PurchaseOrderItem::where('tenant_id', $tenantId)
                        ->where('id', $line['purchase_order_item_id'])
                        ->lockForUpdate()
                        ->first();
                    if ($poItem) {
                        $poItem->update([
                            'received_quantity' => round(max(0, (float) $poItem->received_quantity - $line['quantity']), 2),
                        ]);
                    }
                }

                PurchaseReturnItem::create([
                    'tenant_id' => $tenantId,
                    'purchase_return_id' => $return->id,
                    'purchase_order_item_id' => $line['purchase_order_item_id'],
                    'goods_receipt_note_item_id' => $line['grn_item_id'],
                    'item_description' => $line['item_description'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'total_amount' => $line['total_amount'],
                ]);

                if ($line['canteen_item_id']) {
                    $this->adjustCanteenStock($tenantId, $line['canteen_item_id'], -1 * $line['quantity']);
                }

                $poItemAccountId = $line['purchase_order_item_id']
                    ? PurchaseOrderItem::where('tenant_id', $tenantId)->where('id', $line['purchase_order_item_id'])->value('account_id')
                    : null;
                $account = $this->resolveLineAccount($tenantId, $poItemAccountId, $grn->purchaseOrder?->account_id);
                $creditByAccount[$account->id] = [
                    'account' => $account,
                    'amount' => round(($creditByAccount[$account->id]['amount'] ?? 0) + $line['total_amount'], 2),
                ];
            }

            if ($totalAmount > 0) {
                $payable = $this->ledger->resolveAccount($tenantId, 'vendor_payable', 'liability');
                $entries = [[
                    'account_id' => $payable->id,
                    'debit' => $totalAmount,
                    'credit' => 0,
                    'description' => 'Vendor payable reversed - '.$return->return_number,
                ]];
                foreach ($creditByAccount as $bucket) {
                    if ($bucket['amount'] <= 0) {
                        continue;
                    }
                    $entries[] = [
                        'account_id' => $bucket['account']->id,
                        'debit' => 0,
                        'credit' => $bucket['amount'],
                        'description' => 'Purchase return - '.$return->return_number,
                    ];
                }

                if (count($entries) >= 2) {
                    $voucher = $this->ledger->postVoucher([
                        'tenant_id' => $tenantId,
                        'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                        'voucher_date' => $returnDate,
                        'narration' => 'Purchase return - '.$return->return_number.' against '.$grn->grn_number,
                        'module' => 'accounting_vendor',
                        'reference_type' => 'purchase_return',
                        'reference_id' => $return->id,
                        'reference_action' => 'post',
                        'entries' => $entries,
                        'created_by' => $userId ?: null,
                        'prepared_by' => $userId ?: null,
                        'approved_by' => $userId ?: null,
                    ]);
                    $return->update(['voucher_id' => $voucher->id]);
                }
            }

            if ($grn->purchaseOrder) {
                $this->recalculatePurchaseOrderStatus($grn->purchaseOrder);
            }

            return $return;
        });

        return $return->fresh([
            'vendor:id,code,name,phone,email',
            'purchaseOrder:id,po_number,po_date,vendor_id,total_amount,status',
            'goodsReceiptNote:id,grn_number,receipt_date,total_amount',
            'items',
            'voucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
        ]);
    }

    // ── Vendor Invoices & 3-way Matching ────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createVendorInvoice(string $tenantId, array $data, ?string $userId = null): VendorInvoice
    {
        $this->chart->ensureDefaults($tenantId);

        $vendor = Vendor::where('tenant_id', $tenantId)->where('id', $data['vendor_id'] ?? null)->first();
        if (! $vendor) {
            $this->fail('vendor_id', 'Vendor not found.');
        }

        $po = null;
        $grn = null;

        if (! empty($data['purchase_order_id'])) {
            $po = PurchaseOrder::where('tenant_id', $tenantId)->where('id', $data['purchase_order_id'])->first();
            if (! $po) {
                $this->fail('purchase_order_id', 'Purchase order not found.');
            }
            if ($po->vendor_id !== $vendor->id) {
                $this->fail('purchase_order_id', 'Purchase order belongs to a different vendor.');
            }
        }

        if (! empty($data['goods_receipt_note_id'])) {
            $grn = GoodsReceiptNote::where('tenant_id', $tenantId)
                ->where('id', $data['goods_receipt_note_id'])
                ->with('items')
                ->first();
            if (! $grn) {
                $this->fail('goods_receipt_note_id', 'Goods receipt note not found.');
            }
            if ($grn->vendor_id !== $vendor->id) {
                $this->fail('goods_receipt_note_id', 'Goods receipt note belongs to a different vendor.');
            }
            if ($po && $grn->purchase_order_id !== $po->id) {
                $this->fail('goods_receipt_note_id', 'Goods receipt note does not belong to the selected purchase order.');
            }
            if (! $po) {
                $po = PurchaseOrder::where('tenant_id', $tenantId)->where('id', $grn->purchase_order_id)->first();
            }
        }

        $invoiceNumber = trim((string) ($data['invoice_number'] ?? ''));
        if ($invoiceNumber === '') {
            $this->fail('invoice_number', 'Invoice number is required.');
        }
        $duplicate = VendorInvoice::where('tenant_id', $tenantId)
            ->where('vendor_id', $vendor->id)
            ->where('invoice_number', $invoiceNumber)
            ->exists();
        if ($duplicate) {
            $this->fail('invoice_number', 'This invoice number already exists for the selected vendor.');
        }

        $itemsInput = $data['items'] ?? null;
        if ((! is_array($itemsInput) || count($itemsInput) === 0) && $grn) {
            $itemsInput = [];
            foreach ($grn->items as $grnItem) {
                $net = round((float) $grnItem->received_quantity - (float) $grnItem->returned_quantity, 2);
                if ($net <= 0) {
                    continue;
                }
                $itemsInput[] = [
                    'purchase_order_item_id' => $grnItem->purchase_order_item_id,
                    'description' => $grnItem->item_description,
                    'quantity' => $net,
                    'unit_price' => (float) $grnItem->unit_price,
                ];
            }
        }
        if (! is_array($itemsInput) || count($itemsInput) === 0) {
            $this->fail('items', 'At least one invoice item is required.');
        }

        $lines = $this->normalizeInvoiceItems($tenantId, $itemsInput, $po?->id);
        $subtotal = round(array_sum(array_column($lines, 'total_amount')), 2);
        $taxAmount = round((float) ($data['tax_amount'] ?? 0), 2);
        $discountAmount = round((float) ($data['discount_amount'] ?? 0), 2);
        if ($taxAmount < 0) {
            $this->fail('tax_amount', 'Tax amount cannot be negative.');
        }
        if ($discountAmount < 0) {
            $this->fail('discount_amount', 'Discount amount cannot be negative.');
        }
        if ($discountAmount > $subtotal + $taxAmount) {
            $this->fail('discount_amount', 'Discount cannot exceed invoice subtotal plus tax.');
        }
        $total = round($subtotal + $taxAmount - $discountAmount, 2);

        $invoiceDate = ! empty($data['invoice_date']) ? Carbon::parse($data['invoice_date'])->toDateString() : now()->toDateString();
        $dueDate = ! empty($data['due_date'])
            ? Carbon::parse($data['due_date'])->toDateString()
            : $this->computeDueDate($invoiceDate, $po?->payment_terms ?: $vendor->payment_terms);

        $invoice = DB::transaction(function () use ($tenantId, $vendor, $po, $grn, $data, $userId, $invoiceNumber, $invoiceDate, $dueDate, $lines, $subtotal, $taxAmount, $discountAmount, $total) {
            $invoice = VendorInvoice::create([
                'tenant_id' => $tenantId,
                'vendor_id' => $vendor->id,
                'purchase_order_id' => $po?->id,
                'goods_receipt_note_id' => $grn?->id,
                'invoice_number' => $invoiceNumber,
                'invoice_date' => $invoiceDate,
                'due_date' => $dueDate,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'discount_amount' => $discountAmount,
                'total_amount' => $total,
                'paid_amount' => 0,
                'balance_amount' => $total,
                'status' => VendorInvoice::STATUS_PENDING_MATCHING,
                'is_on_hold' => false,
                'invoice_file_path' => $data['invoice_file_path'] ?? null,
                'notes' => $data['notes'] ?? null,
                'is_demo' => false,
                'created_by' => $userId ?: null,
            ]);

            foreach ($lines as $line) {
                VendorInvoiceItem::create($line + [
                    'tenant_id' => $tenantId,
                    'vendor_invoice_id' => $invoice->id,
                ]);
            }

            return $invoice;
        });

        if ($invoice->purchase_order_id && $invoice->goods_receipt_note_id) {
            return $this->matchVendorInvoice($invoice, $userId);
        }

        return $invoice->fresh($this->invoiceRelations());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateVendorInvoice(VendorInvoice $invoice, array $data, ?string $userId = null): VendorInvoice
    {
        if (in_array($invoice->status, [VendorInvoice::STATUS_PAID, VendorInvoice::STATUS_CANCELLED], true)) {
            $this->fail('status', 'Paid or cancelled invoices cannot be edited.');
        }
        if ((float) $invoice->paid_amount > 0) {
            $this->fail('status', 'Invoices with recorded payments cannot be edited.');
        }

        $tenantId = $invoice->tenant_id;
        $updates = [];

        if (array_key_exists('invoice_date', $data)) {
            $updates['invoice_date'] = Carbon::parse($data['invoice_date'])->toDateString();
        }
        if (array_key_exists('due_date', $data)) {
            $updates['due_date'] = $data['due_date'] ? Carbon::parse($data['due_date'])->toDateString() : null;
        }
        foreach (['invoice_file_path', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }

        $taxAmount = array_key_exists('tax_amount', $data) ? round((float) $data['tax_amount'], 2) : round((float) $invoice->tax_amount, 2);
        $discountAmount = array_key_exists('discount_amount', $data) ? round((float) $data['discount_amount'], 2) : round((float) $invoice->discount_amount, 2);
        if ($taxAmount < 0 || $discountAmount < 0) {
            $this->fail('tax_amount', 'Tax and discount amounts cannot be negative.');
        }

        $lines = null;
        if (array_key_exists('items', $data)) {
            $itemsInput = is_array($data['items']) ? $data['items'] : [];
            if (count($itemsInput) === 0) {
                $this->fail('items', 'At least one invoice item is required.');
            }
            $lines = $this->normalizeInvoiceItems($tenantId, $itemsInput, $invoice->purchase_order_id);
        }

        $subtotal = $lines !== null
            ? round(array_sum(array_column($lines, 'total_amount')), 2)
            : round((float) $invoice->subtotal, 2);
        if ($discountAmount > $subtotal + $taxAmount) {
            $this->fail('discount_amount', 'Discount cannot exceed invoice subtotal plus tax.');
        }
        $total = round($subtotal + $taxAmount - $discountAmount, 2);

        DB::transaction(function () use ($invoice, $updates, $lines, $tenantId, $subtotal, $taxAmount, $discountAmount, $total) {
            $invoice->update($updates + [
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'discount_amount' => $discountAmount,
                'total_amount' => $total,
                'paid_amount' => 0,
                'balance_amount' => $total,
                'status' => VendorInvoice::STATUS_PENDING_MATCHING,
                'is_on_hold' => false,
                'discrepancy_notes' => null,
                'matching_result' => null,
            ]);

            if ($lines !== null) {
                VendorInvoiceItem::where('tenant_id', $tenantId)->where('vendor_invoice_id', $invoice->id)->delete();
                foreach ($lines as $line) {
                    VendorInvoiceItem::create($line + [
                        'tenant_id' => $tenantId,
                        'vendor_invoice_id' => $invoice->id,
                    ]);
                }
            }
        });

        $invoice->refresh()->load('items');

        if ($invoice->purchase_order_id && $invoice->goods_receipt_note_id) {
            return $this->matchVendorInvoice($invoice, $userId);
        }

        return $invoice->fresh($this->invoiceRelations());
    }

    public function matchVendorInvoice(VendorInvoice $invoice, ?string $userId = null): VendorInvoice
    {
        $invoice->load(['items', 'vendor']);

        $discrepancies = [];
        $checks = [
            'po_present' => false,
            'grn_present' => false,
            'items_checked' => $invoice->items->count(),
        ];
        $po = null;
        $grn = null;

        if (! $invoice->purchase_order_id || ! $invoice->goods_receipt_note_id) {
            $invoice->update([
                'status' => VendorInvoice::STATUS_PENDING_MATCHING,
                'is_on_hold' => false,
                'discrepancy_notes' => 'Invoice requires both a purchase order and a goods receipt note for 3-way matching.',
                'matching_result' => [
                    'matched_at' => now()->toDateTimeString(),
                    'matched_by' => $userId ?: null,
                    'checks' => $checks,
                    'discrepancies' => ['Purchase order and goods receipt note must both be linked.'],
                    'invoice_total' => round((float) $invoice->total_amount, 2),
                ],
            ]);

            return $invoice->fresh($this->invoiceRelations());
        }

        $po = PurchaseOrder::where('tenant_id', $invoice->tenant_id)
            ->where('id', $invoice->purchase_order_id)
            ->with('items')
            ->first();
        $grn = GoodsReceiptNote::where('tenant_id', $invoice->tenant_id)
            ->where('id', $invoice->goods_receipt_note_id)
            ->with('items')
            ->first();

        $checks['po_present'] = $po !== null;
        $checks['grn_present'] = $grn !== null;

        if (! $po) {
            $discrepancies[] = 'Purchase order not found.';
        }
        if (! $grn) {
            $discrepancies[] = 'Goods receipt note not found.';
        }

        if ($po && $grn) {
            if ($po->vendor_id !== $invoice->vendor_id) {
                $discrepancies[] = 'Purchase order vendor does not match the invoice vendor.';
            }
            if ($grn->purchase_order_id !== $po->id) {
                $discrepancies[] = 'Goods receipt note does not belong to the purchase order.';
            }
            if (in_array($po->status, [PurchaseOrder::STATUS_CANCELLED, PurchaseOrder::STATUS_REJECTED], true)) {
                $discrepancies[] = 'Purchase order is '.str_replace('_', ' ', $po->status).'.';
            }

            $poItems = $po->items->keyBy('id');

            $netReceived = [];
            foreach ($grn->items as $grnItem) {
                $key = $grnItem->purchase_order_item_id;
                $netReceived[$key] = round(($netReceived[$key] ?? 0) + (float) $grnItem->received_quantity - (float) $grnItem->returned_quantity, 2);
            }

            $invoiceQtyByPoItem = [];

            foreach ($invoice->items as $invoiceItem) {
                $poItem = null;
                if ($invoiceItem->purchase_order_item_id) {
                    $poItem = $poItems->get($invoiceItem->purchase_order_item_id);
                    if (! $poItem) {
                        $discrepancies[] = "Invoice item '{$invoiceItem->description}' references an item not present in the purchase order.";
                    }
                } else {
                    $description = strtolower(trim((string) $invoiceItem->description));
                    $poItem = $po->items->first(
                        fn (PurchaseOrderItem $candidate) => strtolower(trim((string) $candidate->item_description)) === $description
                    );
                    if (! $poItem) {
                        $discrepancies[] = "Invoice item '{$invoiceItem->description}' was not found in the purchase order.";
                    }
                }

                if (! $poItem) {
                    continue;
                }

                $invoiceQtyByPoItem[$poItem->id] = round(($invoiceQtyByPoItem[$poItem->id] ?? 0) + (float) $invoiceItem->quantity, 2);

                if ((float) $invoiceItem->quantity - (float) $poItem->quantity > 0.0001) {
                    $discrepancies[] = "Quantity for '{$invoiceItem->description}' exceeds ordered quantity (".number_format((float) $poItem->quantity, 2, '.', '').').';
                }

                $poPrice = round((float) $poItem->unit_price, 2);
                $invoicePrice = round((float) $invoiceItem->unit_price, 2);
                if (abs($invoicePrice - $poPrice) > 0.01) {
                    $discrepancies[] = "Price mismatch for '{$invoiceItem->description}': PO ".number_format($poPrice, 2, '.', '')
                        .' vs invoice '.number_format($invoicePrice, 2, '.', '').'.';
                }
            }

            foreach ($invoiceQtyByPoItem as $poItemId => $invoicedQty) {
                $receivedQty = $netReceived[$poItemId] ?? 0.0;
                if ($invoicedQty - $receivedQty > 0.0001) {
                    $description = $poItems->get($poItemId)?->item_description ?? 'item';
                    $discrepancies[] = "Invoiced quantity for '{$description}' (".number_format($invoicedQty, 2, '.', '')
                        .') exceeds accepted GRN quantity ('.number_format($receivedQty, 2, '.', '').').';
                }
            }
        }

        $discrepancies = array_values(array_unique($discrepancies));
        $hasDiscrepancy = count($discrepancies) > 0;

        $result = [
            'matched_at' => now()->toDateTimeString(),
            'matched_by' => $userId ?: null,
            'checks' => $checks,
            'discrepancies' => $discrepancies,
            'po_number' => $po?->po_number,
            'grn_number' => $grn?->grn_number,
            'po_total' => $po ? round((float) $po->total_amount, 2) : null,
            'grn_total' => $grn ? round((float) $grn->total_amount, 2) : null,
            'invoice_total' => round((float) $invoice->total_amount, 2),
        ];

        $invoice->update([
            'status' => $hasDiscrepancy ? VendorInvoice::STATUS_DISCREPANCY : VendorInvoice::STATUS_MATCHED,
            'is_on_hold' => $hasDiscrepancy,
            'discrepancy_notes' => $hasDiscrepancy ? implode(' | ', $discrepancies) : null,
            'matching_result' => $result,
        ]);

        if ($hasDiscrepancy) {
            $hash = md5(implode('|', $discrepancies));
            $exists = AccountingAlert::where('tenant_id', $invoice->tenant_id)
                ->where('alert_type', 'invoice_discrepancy')
                ->where('is_read', false)
                ->get()
                ->contains(fn (AccountingAlert $a) => ($a->context['invoice_id'] ?? null) === $invoice->id
                    && ($a->context['discrepancy_hash'] ?? null) === $hash);

            if (! $exists) {
                $this->chart->alert(
                    $invoice->tenant_id,
                    'invoice_discrepancy',
                    'Invoice '.$invoice->invoice_number.' failed 3-way matching: '.implode('; ', $discrepancies),
                    AccountingAlert::SEVERITY_WARNING,
                    [
                        'invoice_id' => $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                        'vendor_id' => $invoice->vendor_id,
                        'vendor_name' => $invoice->vendor?->name,
                        'purchase_order_id' => $invoice->purchase_order_id,
                        'goods_receipt_note_id' => $invoice->goods_receipt_note_id,
                        'discrepancies' => $discrepancies,
                        'discrepancy_hash' => $hash,
                        'payment_blocked' => true,
                    ]
                );
            }
        }

        return $invoice->fresh($this->invoiceRelations());
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function normalizeInvoiceItems(string $tenantId, array $items, ?string $poId): array
    {
        $normalized = [];
        foreach (array_values($items) as $index => $row) {
            if (! is_array($row)) {
                $this->fail("items.{$index}", 'Invalid invoice item.');
            }

            $poItemId = $row['purchase_order_item_id'] ?? null;
            $poItem = null;
            if ($poItemId) {
                $query = PurchaseOrderItem::where('tenant_id', $tenantId)->where('id', $poItemId);
                if ($poId) {
                    $query->where('purchase_order_id', $poId);
                }
                $poItem = $query->first();
                if (! $poItem) {
                    $this->fail("items.{$index}.purchase_order_item_id", 'Invoice item does not match an item on the linked purchase order.');
                }
            }

            $description = trim((string) ($row['description'] ?? $row['item_description'] ?? ''));
            if ($description === '' && $poItem) {
                $description = (string) $poItem->item_description;
            }
            if ($description === '') {
                $this->fail("items.{$index}.description", 'Item description is required.');
            }

            $quantity = round((float) ($row['quantity'] ?? 0), 2);
            if ($quantity <= 0) {
                $this->fail("items.{$index}.quantity", 'Quantity must be greater than zero.');
            }
            $unitPrice = round((float) ($row['unit_price'] ?? 0), 2);
            if ($unitPrice < 0) {
                $this->fail("items.{$index}.unit_price", 'Unit price cannot be negative.');
            }

            $normalized[] = [
                'purchase_order_item_id' => $poItem?->id,
                'description' => $description,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_amount' => round($quantity * $unitPrice, 2),
            ];
        }

        return $normalized;
    }

    private function computeDueDate(string $invoiceDate, ?string $terms): string
    {
        $days = match ($terms) {
            'immediate' => 0,
            'net_15' => 15,
            'net_30' => 30,
            'net_45' => 45,
            'net_60' => 60,
            'net_90' => 90,
            default => 30,
        };

        return Carbon::parse($invoiceDate)->addDays($days)->toDateString();
    }

    /**
     * @return array<int, string>
     */
    private function invoiceRelations(): array
    {
        return [
            'vendor:id,code,name,phone,email,payment_terms,status',
            'purchaseOrder:id,po_number,po_date,total_amount,status',
            'goodsReceiptNote:id,grn_number,receipt_date,total_amount',
            'items.purchaseOrderItem:id,item_description,quantity,received_quantity,unit_price',
            'payments:id,vendor_invoice_id,payment_number,payment_date,amount,payment_method,reference_number,voucher_id',
        ];
    }

    // ── Vendor Payments ─────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordVendorPayment(string $tenantId, array $data, ?string $userId = null): VendorPayment
    {
        $this->chart->ensureDefaults($tenantId);

        $vendor = Vendor::where('tenant_id', $tenantId)->where('id', $data['vendor_id'] ?? null)->first();
        if (! $vendor) {
            $this->fail('vendor_id', 'Vendor not found.');
        }

        $invoice = VendorInvoice::where('tenant_id', $tenantId)->where('id', $data['vendor_invoice_id'] ?? null)->first();
        if (! $invoice) {
            $this->fail('vendor_invoice_id', 'Vendor invoice not found.');
        }
        if ($invoice->vendor_id !== $vendor->id) {
            $this->fail('vendor_invoice_id', 'Invoice does not belong to the selected vendor.');
        }
        if ($invoice->status === VendorInvoice::STATUS_CANCELLED) {
            $this->fail('vendor_invoice_id', 'Cancelled invoices cannot be paid.');
        }
        if ($invoice->is_on_hold || $invoice->status === VendorInvoice::STATUS_DISCREPANCY) {
            $this->fail('vendor_invoice_id', 'Invoice is on hold due to a matching discrepancy. Resolve the discrepancy before payment.');
        }
        if ($invoice->status === VendorInvoice::STATUS_PAID) {
            $this->fail('vendor_invoice_id', 'Invoice is already fully paid.');
        }
        if ($invoice->status === VendorInvoice::STATUS_PENDING_MATCHING) {
            $this->fail('vendor_invoice_id', 'Invoice must complete 3-way matching before payment.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Payment amount must be greater than zero.');
        }

        $paymentMethod = $this->normalizePaymentMethod($data['payment_method'] ?? null);
        if ($paymentMethod === null) {
            $this->fail('payment_method', 'Payment method must be one of: '.implode(', ', self::PAYMENT_METHODS).'.');
        }

        $paymentDate = ! empty($data['payment_date']) ? Carbon::parse($data['payment_date'])->toDateString() : now()->toDateString();
        $sendEmail = array_key_exists('send_email', $data) ? (bool) $data['send_email'] : true;
        $actor = $userId ?: null;

        $payment = DB::transaction(function () use ($tenantId, $vendor, $invoice, $amount, $paymentMethod, $paymentDate, $data, $actor) {
            $lockedInvoice = VendorInvoice::where('tenant_id', $tenantId)
                ->where('id', $invoice->id)
                ->lockForUpdate()
                ->first();
            if (! $lockedInvoice) {
                $this->fail('vendor_invoice_id', 'Vendor invoice no longer exists.');
            }
            if ($lockedInvoice->is_on_hold || ! in_array($lockedInvoice->status, [VendorInvoice::STATUS_MATCHED, VendorInvoice::STATUS_PARTIAL], true)) {
                $this->fail('vendor_invoice_id', 'Invoice is not payable in its current status.');
            }

            $balance = round((float) $lockedInvoice->total_amount - (float) $lockedInvoice->paid_amount, 2);
            if ($balance <= 0.004) {
                $this->fail('vendor_invoice_id', 'Invoice is already fully paid.');
            }
            if ($amount - $balance > 0.004) {
                $this->fail(
                    'amount',
                    'Payment amount ('.number_format($amount, 2, '.', '').') exceeds the outstanding invoice balance ('.number_format($balance, 2, '.', '').').'
                );
            }

            $paymentNumber = $this->nextNumber(VendorPayment::class, $tenantId, 'payment_number', 'VPAY-'.now()->format('Y').'-');

            $payment = VendorPayment::create([
                'tenant_id' => $tenantId,
                'vendor_id' => $vendor->id,
                'vendor_invoice_id' => $lockedInvoice->id,
                'payment_number' => $paymentNumber,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'reference_number' => $data['reference_number'] ?? null,
                'note' => $data['note'] ?? null,
                'email_sent' => false,
                'is_demo' => false,
                'created_by' => $actor,
            ]);

            $payable = $this->ledger->resolveAccount($tenantId, 'vendor_payable', 'liability');
            $deposit = $this->ledger->depositAccountFor($tenantId, $paymentMethod);

            $voucher = $this->ledger->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => AccountingVoucher::TYPE_PAYMENT,
                'voucher_date' => $paymentDate,
                'narration' => 'Vendor payment - '.$paymentNumber.' - '.$vendor->name.' ('.$lockedInvoice->invoice_number.')',
                'module' => 'accounting_vendor',
                'reference_type' => 'vendor_payment',
                'reference_id' => $payment->id,
                'reference_action' => 'pay',
                'entries' => [
                    [
                        'account_id' => $payable->id,
                        'debit' => $amount,
                        'credit' => 0,
                        'description' => 'Vendor payable settled - '.$lockedInvoice->invoice_number,
                    ],
                    [
                        'account_id' => $deposit->id,
                        'debit' => 0,
                        'credit' => $amount,
                        'description' => 'Paid via '.$paymentMethod,
                    ],
                ],
                'created_by' => $actor,
                'prepared_by' => $actor,
                'approved_by' => $actor,
            ]);

            $paid = round((float) $lockedInvoice->paid_amount + $amount, 2);
            $newBalance = round((float) $lockedInvoice->total_amount - $paid, 2);

            $lockedInvoice->update([
                'paid_amount' => $paid,
                'balance_amount' => max($newBalance, 0),
                'status' => $newBalance <= 0.004 ? VendorInvoice::STATUS_PAID : VendorInvoice::STATUS_PARTIAL,
            ]);

            $payment->update(['voucher_id' => $voucher->id]);

            return $payment->fresh(['vendor', 'invoice', 'voucher']);
        });

        if ($sendEmail && $vendor->email) {
            try {
                $receipt = $this->paymentReceipt($payment);
                Mail::raw($this->paymentReceiptText($receipt), function ($message) use ($vendor, $payment) {
                    $message->to($vendor->email)->subject('Payment Receipt '.$payment->payment_number);
                });
                $payment->update(['email_sent' => true]);
            } catch (\Throwable $e) {
                Log::warning('Vendor payment receipt email failed', [
                    'tenant_id' => $tenantId,
                    'vendor_payment_id' => $payment->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $payment->fresh(['vendor', 'invoice', 'voucher']);
    }

    /**
     * @return array<string, mixed>
     */
    public function paymentReceipt(VendorPayment $payment): array
    {
        $payment->loadMissing(['vendor', 'invoice', 'voucher']);

        return [
            'tenant_id' => $payment->tenant_id,
            'tenant_name' => $this->tenantName($payment->tenant_id),
            'payment_number' => $payment->payment_number,
            'payment_date' => $payment->payment_date?->toDateString(),
            'amount' => (float) $payment->amount,
            'payment_method' => $payment->payment_method,
            'reference_number' => $payment->reference_number,
            'note' => $payment->note,
            'email_sent' => (bool) $payment->email_sent,
            'vendor' => $payment->vendor ? [
                'id' => $payment->vendor->id,
                'code' => $payment->vendor->code,
                'name' => $payment->vendor->name,
                'phone' => $payment->vendor->phone,
                'email' => $payment->vendor->email,
                'address' => $payment->vendor->address,
            ] : null,
            'invoice' => $payment->invoice ? [
                'id' => $payment->invoice->id,
                'invoice_number' => $payment->invoice->invoice_number,
                'invoice_date' => $payment->invoice->invoice_date?->toDateString(),
                'due_date' => $payment->invoice->due_date?->toDateString(),
                'total_amount' => (float) $payment->invoice->total_amount,
                'paid_amount' => (float) $payment->invoice->paid_amount,
                'balance_amount' => (float) $payment->invoice->balance_amount,
                'status' => $payment->invoice->status,
            ] : null,
            'voucher_number' => $payment->voucher?->voucher_number,
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $receipt
     */
    private function paymentReceiptText(array $receipt): string
    {
        $lines = [];
        $lines[] = ($receipt['tenant_name'] ?? 'School').' - Payment Receipt';
        $lines[] = 'Receipt No: '.$receipt['payment_number'];
        $lines[] = 'Payment Date: '.($receipt['payment_date'] ?? '-');
        $lines[] = 'Vendor: '.($receipt['vendor']['name'] ?? '-').' ('.($receipt['vendor']['code'] ?? '-').')';
        if (! empty($receipt['invoice'])) {
            $lines[] = 'Invoice: '.$receipt['invoice']['invoice_number'];
            $lines[] = 'Invoice Total: '.number_format((float) $receipt['invoice']['total_amount'], 2, '.', '');
            $lines[] = 'Invoice Balance: '.number_format((float) $receipt['invoice']['balance_amount'], 2, '.', '');
        }
        $lines[] = 'Amount Paid: '.number_format((float) $receipt['amount'], 2, '.', '');
        $lines[] = 'Payment Method: '.$receipt['payment_method'];
        if (! empty($receipt['reference_number'])) {
            $lines[] = 'Reference: '.$receipt['reference_number'];
        }
        if (! empty($receipt['voucher_number'])) {
            $lines[] = 'Voucher: '.$receipt['voucher_number'];
        }
        if (! empty($receipt['note'])) {
            $lines[] = 'Note: '.$receipt['note'];
        }

        return implode("\n", $lines);
    }

    // ── Outstanding Management ──────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function outstandingReport(string $tenantId, ?string $vendorId = null, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? now())->copy()->startOfDay();

        $query = VendorInvoice::where('tenant_id', $tenantId)
            ->where('balance_amount', '>', 0)
            ->where('status', '!=', VendorInvoice::STATUS_CANCELLED)
            ->with([
                'vendor:id,code,name,phone,email,payment_terms',
                'purchaseOrder:id,po_number',
            ]);

        if ($vendorId) {
            $query->where('vendor_id', $vendorId);
        }

        $invoices = $query->get();

        $vendors = [];
        $invoiceRows = [];
        $totalOutstanding = 0.0;
        $overdueAmount = 0.0;
        $overdueInvoices = 0;

        foreach ($invoices as $invoice) {
            $balance = round((float) $invoice->balance_amount, 2);
            if ($balance <= 0) {
                continue;
            }

            $due = $invoice->due_date
                ? $invoice->due_date->copy()->startOfDay()
                : ($invoice->invoice_date ? $invoice->invoice_date->copy()->startOfDay() : null);
            $daysOverdue = ($due && $due->lt($asOf)) ? (int) round($asOf->diffInDays($due)) : 0;
            $daysUntilDue = ($due && $due->gte($asOf)) ? (int) round($due->diffInDays($asOf)) : 0;

            $priority = $daysOverdue >= 60
                ? 'critical'
                : ($daysOverdue > 0 ? 'high' : ($daysUntilDue <= 7 ? 'medium' : 'normal'));

            $payable = ! $invoice->is_on_hold
                && in_array($invoice->status, [VendorInvoice::STATUS_MATCHED, VendorInvoice::STATUS_PARTIAL], true);

            $invoiceRows[] = [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'vendor_id' => $invoice->vendor_id,
                'vendor_code' => $invoice->vendor?->code,
                'vendor_name' => $invoice->vendor?->name,
                'po_number' => $invoice->purchaseOrder?->po_number,
                'invoice_date' => $invoice->invoice_date?->toDateString(),
                'due_date' => $due?->toDateString(),
                'total_amount' => (float) $invoice->total_amount,
                'paid_amount' => (float) $invoice->paid_amount,
                'balance_amount' => $balance,
                'status' => $invoice->status,
                'is_on_hold' => (bool) $invoice->is_on_hold,
                'payable' => $payable,
                'days_overdue' => $daysOverdue,
                'days_until_due' => $daysUntilDue,
                'is_overdue' => $daysOverdue > 0,
                'priority' => $priority,
            ];

            $totalOutstanding = round($totalOutstanding + $balance, 2);
            if ($daysOverdue > 0) {
                $overdueAmount = round($overdueAmount + $balance, 2);
                $overdueInvoices++;
            }

            $vid = $invoice->vendor_id;
            if (! isset($vendors[$vid])) {
                $vendors[$vid] = [
                    'vendor_id' => $vid,
                    'vendor_code' => $invoice->vendor?->code,
                    'vendor_name' => $invoice->vendor?->name,
                    'phone' => $invoice->vendor?->phone,
                    'email' => $invoice->vendor?->email,
                    'payment_terms' => $invoice->vendor?->payment_terms,
                    'outstanding_amount' => 0.0,
                    'overdue_amount' => 0.0,
                    'invoice_count' => 0,
                    'overdue_count' => 0,
                    'oldest_due_date' => null,
                    'max_days_overdue' => 0,
                    'priority' => 'normal',
                ];
            }

            $vendors[$vid]['outstanding_amount'] = round($vendors[$vid]['outstanding_amount'] + $balance, 2);
            $vendors[$vid]['invoice_count']++;
            if ($daysOverdue > 0) {
                $vendors[$vid]['overdue_amount'] = round($vendors[$vid]['overdue_amount'] + $balance, 2);
                $vendors[$vid]['overdue_count']++;
                $vendors[$vid]['max_days_overdue'] = max($vendors[$vid]['max_days_overdue'], $daysOverdue);
            }
            $dueString = $due?->toDateString();
            if ($dueString && ($vendors[$vid]['oldest_due_date'] === null || $dueString < $vendors[$vid]['oldest_due_date'])) {
                $vendors[$vid]['oldest_due_date'] = $dueString;
            }
        }

        foreach ($vendors as &$vendorRow) {
            $vendorRow['priority'] = $vendorRow['max_days_overdue'] >= 60
                ? 'critical'
                : ($vendorRow['max_days_overdue'] > 0 ? 'high' : 'normal');
        }
        unset($vendorRow);

        $vendorRows = array_values($vendors);
        usort($vendorRows, fn ($a, $b) => ($b['max_days_overdue'] <=> $a['max_days_overdue'])
            ?: ($b['outstanding_amount'] <=> $a['outstanding_amount']));

        usort($invoiceRows, function ($a, $b) {
            $priorityRank = ['critical' => 4, 'high' => 3, 'medium' => 2, 'normal' => 1];
            $rank = ($priorityRank[$b['priority']] ?? 0) <=> ($priorityRank[$a['priority']] ?? 0);
            if ($rank !== 0) {
                return $rank;
            }
            $days = $b['days_overdue'] <=> $a['days_overdue'];
            if ($days !== 0) {
                return $days;
            }

            return strcmp((string) $a['due_date'], (string) $b['due_date']);
        });

        return [
            'as_of' => $asOf->toDateString(),
            'summary' => [
                'total_outstanding' => $totalOutstanding,
                'overdue_amount' => $overdueAmount,
                'not_due_amount' => round(max($totalOutstanding - $overdueAmount, 0), 2),
                'vendor_count' => count($vendorRows),
                'invoice_count' => count($invoiceRows),
                'overdue_invoice_count' => $overdueInvoices,
            ],
            'vendors' => $vendorRows,
            'invoices' => $invoiceRows,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createPaymentSchedule(string $tenantId, array $data, ?string $userId = null): VendorPaymentSchedule
    {
        $vendor = Vendor::where('tenant_id', $tenantId)->where('id', $data['vendor_id'] ?? null)->first();
        if (! $vendor) {
            $this->fail('vendor_id', 'Vendor not found.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Scheduled amount must be greater than zero.');
        }

        $invoiceId = $data['vendor_invoice_id'] ?? null;
        if ($invoiceId) {
            $invoice = VendorInvoice::where('tenant_id', $tenantId)->where('id', $invoiceId)->first();
            if (! $invoice) {
                $this->fail('vendor_invoice_id', 'Vendor invoice not found.');
            }
            if ($invoice->vendor_id !== $vendor->id) {
                $this->fail('vendor_invoice_id', 'Invoice does not belong to the selected vendor.');
            }
            if ($invoice->status === VendorInvoice::STATUS_CANCELLED) {
                $this->fail('vendor_invoice_id', 'Cancelled invoices cannot be scheduled for payment.');
            }

            $alreadyScheduled = round((float) VendorPaymentSchedule::where('tenant_id', $tenantId)
                ->where('vendor_id', $vendor->id)
                ->where('vendor_invoice_id', $invoice->id)
                ->where('status', VendorPaymentSchedule::STATUS_PENDING)
                ->sum('amount'), 2);

            $balance = round((float) $invoice->balance_amount, 2);
            if ($alreadyScheduled + $amount - $balance > 0.004) {
                $this->fail(
                    'amount',
                    'Scheduled amount exceeds the remaining invoice balance ('.number_format(max($balance - $alreadyScheduled, 0), 2, '.', '').' available to schedule).'
                );
            }
        }

        return VendorPaymentSchedule::create([
            'tenant_id' => $tenantId,
            'vendor_id' => $vendor->id,
            'vendor_invoice_id' => $invoiceId ?: null,
            'scheduled_date' => Carbon::parse($data['scheduled_date'])->toDateString(),
            'amount' => $amount,
            'status' => VendorPaymentSchedule::STATUS_PENDING,
            'notes' => $data['notes'] ?? null,
            'is_demo' => false,
            'created_by' => $userId ?: null,
        ])->fresh(['vendor:id,code,name', 'invoice:id,invoice_number,total_amount,balance_amount,status,due_date']);
    }

    public function cancelPaymentSchedule(VendorPaymentSchedule $schedule): VendorPaymentSchedule
    {
        if ($schedule->status !== VendorPaymentSchedule::STATUS_PENDING) {
            $this->fail('status', 'Only pending payment schedules can be cancelled.');
        }

        $schedule->update(['status' => VendorPaymentSchedule::STATUS_CANCELLED]);

        return $schedule->fresh(['vendor:id,code,name', 'invoice:id,invoice_number,total_amount,balance_amount,status,due_date']);
    }

    /**
     * @return array<string, mixed>
     */
    public function agingReport(string $tenantId, ?string $vendorId = null, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? now())->copy()->startOfDay();

        $query = VendorInvoice::where('tenant_id', $tenantId)
            ->where('balance_amount', '>', 0)
            ->where('status', '!=', VendorInvoice::STATUS_CANCELLED)
            ->with(['vendor:id,code,name,phone,email', 'purchaseOrder:id,po_number']);

        if ($vendorId) {
            $query->where('vendor_id', $vendorId);
        }

        $invoices = $query->get();

        $buckets = ['current', 'days_1_30', 'days_31_60', 'days_61_90', 'days_90_plus'];
        $labels = [
            'current' => 'Current',
            'days_1_30' => '1-30 Days',
            'days_31_60' => '31-60 Days',
            'days_61_90' => '61-90 Days',
            'days_90_plus' => '90+ Days',
        ];
        $colors = [
            'current' => 'green',
            'days_1_30' => 'yellow',
            'days_31_60' => 'orange',
            'days_61_90' => 'red',
            'days_90_plus' => 'red',
        ];

        $byVendor = [];
        $totals = array_fill_keys($buckets, 0.0);
        $grandTotal = 0.0;
        $invoiceRows = [];

        foreach ($invoices as $invoice) {
            $balance = round((float) $invoice->balance_amount, 2);
            if ($balance <= 0) {
                continue;
            }

            $due = $invoice->due_date
                ? $invoice->due_date->copy()->startOfDay()
                : ($invoice->invoice_date ? $invoice->invoice_date->copy()->startOfDay() : $asOf->copy());
            $daysOverdue = $due->lt($asOf) ? (int) round($asOf->diffInDays($due)) : 0;

            if ($daysOverdue <= 0) {
                $bucket = 'current';
            } elseif ($daysOverdue <= 30) {
                $bucket = 'days_1_30';
            } elseif ($daysOverdue <= 60) {
                $bucket = 'days_31_60';
            } elseif ($daysOverdue <= 90) {
                $bucket = 'days_61_90';
            } else {
                $bucket = 'days_90_plus';
            }

            $vid = $invoice->vendor_id;
            if (! isset($byVendor[$vid])) {
                $byVendor[$vid] = [
                    'vendor_id' => $vid,
                    'vendor_code' => $invoice->vendor?->code,
                    'vendor_name' => $invoice->vendor?->name,
                    'phone' => $invoice->vendor?->phone,
                    'email' => $invoice->vendor?->email,
                    'buckets' => array_fill_keys($buckets, 0.0),
                    'total' => 0.0,
                    'invoice_count' => 0,
                    'max_days_overdue' => 0,
                    'is_critical' => false,
                ];
            }

            $byVendor[$vid]['buckets'][$bucket] = round($byVendor[$vid]['buckets'][$bucket] + $balance, 2);
            $byVendor[$vid]['total'] = round($byVendor[$vid]['total'] + $balance, 2);
            $byVendor[$vid]['invoice_count']++;
            $byVendor[$vid]['max_days_overdue'] = max($byVendor[$vid]['max_days_overdue'], $daysOverdue);

            $totals[$bucket] = round($totals[$bucket] + $balance, 2);
            $grandTotal = round($grandTotal + $balance, 2);

            $invoiceRows[] = [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'vendor_id' => $vid,
                'vendor_code' => $invoice->vendor?->code,
                'vendor_name' => $invoice->vendor?->name,
                'po_number' => $invoice->purchaseOrder?->po_number,
                'due_date' => $due->toDateString(),
                'days_overdue' => $daysOverdue,
                'bucket' => $bucket,
                'bucket_label' => $labels[$bucket],
                'color' => $colors[$bucket],
                'balance_amount' => $balance,
                'status' => $invoice->status,
                'is_on_hold' => (bool) $invoice->is_on_hold,
            ];
        }

        foreach ($byVendor as &$vendorRow) {
            $vendorRow['is_critical'] = $vendorRow['max_days_overdue'] >= 60
                || ($vendorRow['buckets']['days_61_90'] + $vendorRow['buckets']['days_90_plus']) > 0;
        }
        unset($vendorRow);

        $vendorRows = array_values($byVendor);
        usort($vendorRows, fn ($a, $b) => ($b['max_days_overdue'] <=> $a['max_days_overdue'])
            ?: ($b['total'] <=> $a['total']));

        $criticalVendors = array_values(array_filter($vendorRows, fn ($row) => $row['is_critical']));

        usort($invoiceRows, fn ($a, $b) => $b['days_overdue'] <=> $a['days_overdue']);

        $bucketMeta = [];
        foreach ($buckets as $bucket) {
            $bucketMeta[$bucket] = [
                'key' => $bucket,
                'label' => $labels[$bucket],
                'color' => $colors[$bucket],
                'amount' => $totals[$bucket],
            ];
        }

        return [
            'as_of' => $asOf->toDateString(),
            'buckets' => $buckets,
            'bucket_meta' => $bucketMeta,
            'color_map' => $colors,
            'vendors' => $vendorRows,
            'invoices' => $invoiceRows,
            'critical_vendors' => $criticalVendors,
            'totals' => [
                'by_bucket' => $totals,
                'total_outstanding' => $grandTotal,
                'vendor_count' => count($vendorRows),
                'invoice_count' => count($invoiceRows),
                'critical_vendor_count' => count($criticalVendors),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function agingCsv(array $report): string
    {
        $handle = fopen('php://temp', 'r+');

        fputcsv($handle, [
            'Vendor Code',
            'Vendor Name',
            'Current',
            '1-30 Days',
            '31-60 Days',
            '61-90 Days',
            '90+ Days',
            'Total',
            'Max Days Overdue',
            'Critical',
        ]);

        foreach ($report['vendors'] ?? [] as $row) {
            fputcsv($handle, [
                $row['vendor_code'] ?? '',
                $row['vendor_name'] ?? '',
                number_format((float) ($row['buckets']['current'] ?? 0), 2, '.', ''),
                number_format((float) ($row['buckets']['days_1_30'] ?? 0), 2, '.', ''),
                number_format((float) ($row['buckets']['days_31_60'] ?? 0), 2, '.', ''),
                number_format((float) ($row['buckets']['days_61_90'] ?? 0), 2, '.', ''),
                number_format((float) ($row['buckets']['days_90_plus'] ?? 0), 2, '.', ''),
                number_format((float) ($row['total'] ?? 0), 2, '.', ''),
                (int) ($row['max_days_overdue'] ?? 0),
                ! empty($row['is_critical']) ? 'Yes' : 'No',
            ]);
        }

        $bucketTotals = $report['totals']['by_bucket'] ?? [];
        fputcsv($handle, [
            '',
            'TOTAL',
            number_format((float) ($bucketTotals['current'] ?? 0), 2, '.', ''),
            number_format((float) ($bucketTotals['days_1_30'] ?? 0), 2, '.', ''),
            number_format((float) ($bucketTotals['days_31_60'] ?? 0), 2, '.', ''),
            number_format((float) ($bucketTotals['days_61_90'] ?? 0), 2, '.', ''),
            number_format((float) ($bucketTotals['days_90_plus'] ?? 0), 2, '.', ''),
            number_format((float) ($report['totals']['total_outstanding'] ?? 0), 2, '.', ''),
            '',
            '',
        ]);

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return (string) $content;
    }

    /**
     * @return array{overdue: int, alerts_created: int}
     */
    public function notifyOverdueVendorPayments(?string $tenantId = null): array
    {
        $today = now()->toDateString();

        $query = VendorInvoice::where('balance_amount', '>', 0)
            ->whereNotIn('status', [VendorInvoice::STATUS_CANCELLED, VendorInvoice::STATUS_PAID])
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', $today)
            ->with('vendor:id,code,name');
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $overdue = $query->get();

        $existingQuery = AccountingAlert::where('alert_type', 'vendor_payment_overdue')
            ->where('is_read', false)
            ->where('created_at', '>=', now()->startOfDay());
        if ($tenantId) {
            $existingQuery->where('tenant_id', $tenantId);
        }

        $existingKeys = [];
        foreach ($existingQuery->get() as $alert) {
            $existingKeys[$alert->tenant_id.'|'.($alert->context['invoice_id'] ?? '').'|'.($alert->context['alert_date'] ?? '')] = true;
        }

        $created = 0;
        foreach ($overdue as $invoice) {
            $due = $invoice->due_date?->copy()->startOfDay();
            if (! $due) {
                continue;
            }
            $daysOverdue = (int) round(now()->startOfDay()->diffInDays($due));
            if ($daysOverdue <= 0) {
                continue;
            }

            $key = $invoice->tenant_id.'|'.$invoice->id.'|'.$today;
            if (isset($existingKeys[$key])) {
                continue;
            }

            $this->chart->alert(
                $invoice->tenant_id,
                'vendor_payment_overdue',
                'Vendor payment overdue: '.($invoice->vendor?->name ?? 'Vendor').' invoice '.$invoice->invoice_number
                    .' is '.$daysOverdue.' day(s) overdue. Outstanding '.number_format((float) $invoice->balance_amount, 2, '.', '').'.',
                $daysOverdue >= 60 ? AccountingAlert::SEVERITY_CRITICAL : AccountingAlert::SEVERITY_WARNING,
                [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'vendor_id' => $invoice->vendor_id,
                    'vendor_code' => $invoice->vendor?->code,
                    'vendor_name' => $invoice->vendor?->name,
                    'due_date' => $invoice->due_date?->toDateString(),
                    'days_overdue' => $daysOverdue,
                    'balance_amount' => (float) $invoice->balance_amount,
                    'alert_date' => $today,
                ]
            );
            $existingKeys[$key] = true;
            $created++;
        }

        return ['overdue' => $overdue->count(), 'alerts_created' => $created];
    }
}
