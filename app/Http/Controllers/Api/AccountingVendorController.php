<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\GoodsReceiptNote;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Models\VendorInvoice;
use App\Models\VendorPayment;
use App\Models\VendorPaymentSchedule;
use App\Services\Accounting\AccountingVendorService;
use Carbon\Carbon;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Vendor management: vendor profiles, documents, ratings, purchase orders, goods receipt, purchase returns, 3-way invoice matching, payments, schedules, outstanding and aging reports.', weight: 99)]
class AccountingVendorController extends Controller
{
    use InteractsWithAccounting;

    private const PAYMENT_METHODS = ['cash', 'cheque', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'card'];

    private const RECEIPT_CONDITIONS = ['good', 'damaged', 'partial'];

    public function __construct(
        protected AccountingVendorService $vendors
    ) {
    }

    // ── Vendors ─────────────────────────────────────────────────────

    public function indexVendors(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view vendors.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(Vendor::STATUSES)],
            'vendor_type' => ['nullable', Rule::in(Vendor::TYPES)],
            'category' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Vendor::where('tenant_id', $tenant->id)
            ->withCount(['purchaseOrders', 'invoices', 'payments']);

        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['vendor_type'] ?? null) {
            $query->where('vendor_type', $validated['vendor_type']);
        }
        if ($validated['category'] ?? null) {
            $query->where('category', $validated['category']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', '%'.$search.'%')
                    ->orWhere('name', 'like', '%'.$search.'%')
                    ->orWhere('contact_person', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('tin_number', 'like', '%'.$search.'%');
            });
        }

        $vendors = $query->orderBy('name')->paginate($validated['per_page'] ?? 25);

        $outstanding = VendorInvoice::where('tenant_id', $tenant->id)
            ->where('balance_amount', '>', 0)
            ->where('status', '!=', VendorInvoice::STATUS_CANCELLED)
            ->selectRaw('vendor_id, COALESCE(SUM(balance_amount), 0) as outstanding_amount')
            ->groupBy('vendor_id')
            ->pluck('outstanding_amount', 'vendor_id');

        $vendors->getCollection()->transform(function (Vendor $vendor) use ($outstanding) {
            $vendor->setAttribute('outstanding_amount', round((float) ($outstanding[$vendor->id] ?? 0), 2));

            return $vendor;
        });

        return response()->json([
            'status' => 'success',
            'data' => $vendors,
        ]);
    }

    public function storeVendor(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create vendors.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'vendor_type' => ['nullable', Rule::in(Vendor::TYPES)],
            'contact_person' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:2000'],
            'tin_number' => ['nullable', 'string', 'max:60'],
            'business_registration_number' => ['nullable', 'string', 'max:80'],
            'bank_name' => ['nullable', 'string', 'max:150'],
            'bank_account_name' => ['nullable', 'string', 'max:150'],
            'bank_account_number' => ['nullable', 'string', 'max:60'],
            'bank_branch' => ['nullable', 'string', 'max:150'],
            'payment_terms' => ['nullable', Rule::in(Vendor::TERMS)],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'category' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(Vendor::STATUSES)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $vendor = $this->vendors->createVendor($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor created.',
            'data' => $vendor,
        ], 201);
    }

    public function showVendor(Request $request, Vendor $vendor): JsonResponse
    {
        $this->ensureAccountingTenant($request, $vendor->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view this vendor.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->vendors->vendorDetails($vendor),
        ]);
    }

    public function updateVendor(Request $request, Vendor $vendor): JsonResponse
    {
        $this->ensureAccountingTenant($request, $vendor->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update this vendor.', 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'vendor_type' => ['sometimes', Rule::in(Vendor::TYPES)],
            'contact_person' => ['sometimes', 'nullable', 'string', 'max:150'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tin_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'business_registration_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'bank_account_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'bank_account_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'bank_branch' => ['sometimes', 'nullable', 'string', 'max:150'],
            'payment_terms' => ['sometimes', Rule::in(Vendor::TERMS)],
            'credit_limit' => ['sometimes', 'numeric', 'min:0'],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', Rule::in(Vendor::STATUSES)],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $updated = $this->vendors->updateVendor($vendor, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor updated.',
            'data' => $updated,
        ]);
    }

    public function deleteVendor(Request $request, Vendor $vendor): JsonResponse
    {
        $this->ensureAccountingTenant($request, $vendor->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to delete this vendor.', 403);
        }

        try {
            $this->vendors->deleteVendor($vendor);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor deleted.',
        ]);
    }

    public function addDocument(Request $request, Vendor $vendor): JsonResponse
    {
        $this->ensureAccountingTenant($request, $vendor->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to upload vendor documents.', 403);
        }

        $validated = $request->validate([
            'document_type' => ['required', Rule::in(Vendor::DOCUMENT_TYPES)],
            'title' => ['nullable', 'string', 'max:150'],
            'file_path' => ['required', 'string', 'max:500'],
            'expiry_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $document = $this->vendors->addVendorDocument($vendor, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor document uploaded.',
            'data' => $document,
        ], 201);
    }

    public function deleteDocument(Request $request, Vendor $vendor, VendorDocument $document): JsonResponse
    {
        $this->ensureAccountingTenant($request, $vendor->tenant_id);

        if ($document->vendor_id !== $vendor->id || $document->tenant_id !== $vendor->tenant_id) {
            abort(404);
        }

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to delete vendor documents.', 403);
        }

        $this->vendors->deleteVendorDocument($document);

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor document deleted.',
        ]);
    }

    public function rateVendor(Request $request, Vendor $vendor): JsonResponse
    {
        $this->ensureAccountingTenant($request, $vendor->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to rate vendors.', 403);
        }

        $validated = $request->validate([
            'quality' => ['required', 'numeric', 'min:1', 'max:5'],
            'delivery_time' => ['required', 'numeric', 'min:1', 'max:5'],
            'price' => ['required', 'numeric', 'min:1', 'max:5'],
            'service' => ['required', 'numeric', 'min:1', 'max:5'],
            'purchase_order_id' => ['nullable', 'uuid'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $result = $this->vendors->rateVendor($vendor, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor rating recorded.',
            'data' => $result,
        ], 201);
    }

    // ── Outstanding & Aging ─────────────────────────────────────────

    public function outstanding(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view outstanding payables.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid'],
            'as_of_date' => ['nullable', 'date'],
        ]);

        $asOf = ! empty($validated['as_of_date']) ? Carbon::parse($validated['as_of_date']) : null;

        return response()->json([
            'status' => 'success',
            'data' => $this->vendors->outstandingReport($tenant->id, $validated['vendor_id'] ?? null, $asOf),
        ]);
    }

    public function aging(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view payable aging.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid'],
            'as_of_date' => ['nullable', 'date'],
        ]);

        $asOf = ! empty($validated['as_of_date']) ? Carbon::parse($validated['as_of_date']) : null;

        return response()->json([
            'status' => 'success',
            'data' => $this->vendors->agingReport($tenant->id, $validated['vendor_id'] ?? null, $asOf),
        ]);
    }

    public function exportAging(Request $request): Response|JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to export payable aging.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid'],
            'as_of_date' => ['nullable', 'date'],
        ]);

        $asOf = ! empty($validated['as_of_date']) ? Carbon::parse($validated['as_of_date']) : null;
        $report = $this->vendors->agingReport($tenant->id, $validated['vendor_id'] ?? null, $asOf);
        $csv = $this->vendors->agingCsv($report);
        $filename = 'accounting_vendor_aging_'.now()->format('Ymd').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    // ── Purchase Orders ─────────────────────────────────────────────

    public function indexPurchaseOrders(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view purchase orders.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(PurchaseOrder::STATUSES)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PurchaseOrder::where('tenant_id', $tenant->id)
            ->with([
                'vendor:id,code,name,vendor_type,phone,email,payment_terms,status',
                'account:id,code,name_en',
                'items.account:id,code,name_en',
                'items.canteenItem:id,name_en',
            ]);

        if ($validated['vendor_id'] ?? null) {
            $query->where('vendor_id', $validated['vendor_id']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('po_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('po_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('po_number', 'like', '%'.$search.'%')
                    ->orWhere('delivery_address', 'like', '%'.$search.'%')
                    ->orWhereHas('vendor', function ($vendorQuery) use ($search) {
                        $vendorQuery->where('name', 'like', '%'.$search.'%')
                            ->orWhere('code', 'like', '%'.$search.'%');
                    });
            });
        }

        $orders = $query->orderByDesc('po_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $orders,
        ]);
    }

    public function storePurchaseOrder(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create purchase orders.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['required', 'uuid'],
            'po_date' => ['nullable', 'date'],
            'expected_delivery_date' => ['nullable', 'date'],
            'payment_terms' => ['nullable', Rule::in(Vendor::TERMS)],
            'delivery_address' => ['nullable', 'string', 'max:2000'],
            'special_instructions' => ['nullable', 'string', 'max:2000'],
            'account_id' => ['nullable', 'uuid'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_description' => ['required', 'string', 'max:255'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.account_id' => ['nullable', 'uuid'],
            'items.*.canteen_item_id' => ['nullable', 'uuid'],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $po = $this->vendors->createPurchaseOrder($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase order created and submitted for approval.',
            'data' => $po,
        ], 201);
    }

    public function showPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccountingTenant($request, $purchaseOrder->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view this purchase order.', 403);
        }

        $purchaseOrder->load([
            'vendor:id,code,name,vendor_type,phone,email,payment_terms,status',
            'account:id,code,name_en',
            'items.account:id,code,name_en',
            'items.canteenItem:id,name_en',
            'receipts:id,vendor_id,purchase_order_id,grn_number,receipt_date,total_amount,condition',
            'invoices:id,vendor_id,purchase_order_id,invoice_number,invoice_date,total_amount,balance_amount,status',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'purchase_order' => $purchaseOrder,
                'printable' => $this->vendors->purchaseOrderPayload($purchaseOrder),
            ],
        ]);
    }

    public function updatePurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccountingTenant($request, $purchaseOrder->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update this purchase order.', 403);
        }

        $validated = $request->validate([
            'vendor_id' => ['sometimes', 'required', 'uuid'],
            'po_date' => ['sometimes', 'date'],
            'expected_delivery_date' => ['sometimes', 'nullable', 'date'],
            'payment_terms' => ['sometimes', 'nullable', Rule::in(Vendor::TERMS)],
            'delivery_address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'special_instructions' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'account_id' => ['sometimes', 'nullable', 'uuid'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.item_description' => ['required_with:items', 'string', 'max:255'],
            'items.*.unit' => ['nullable', 'string', 'max:30'],
            'items.*.quantity' => ['required_with:items', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required_with:items', 'numeric', 'min:0'],
            'items.*.account_id' => ['nullable', 'uuid'],
            'items.*.canteen_item_id' => ['nullable', 'uuid'],
            'tax_amount' => ['sometimes', 'numeric', 'min:0'],
            'discount_amount' => ['sometimes', 'numeric', 'min:0'],
        ]);

        try {
            $updated = $this->vendors->updatePurchaseOrder($purchaseOrder, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase order updated.',
            'data' => $updated,
        ]);
    }

    public function approvePurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccountingTenant($request, $purchaseOrder->tenant_id);

        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to approve purchase orders.', 403);
        }

        try {
            $approved = $this->vendors->approvePurchaseOrder($purchaseOrder, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase order approved.',
            'data' => $approved,
        ]);
    }

    public function rejectPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccountingTenant($request, $purchaseOrder->tenant_id);

        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to reject purchase orders.', 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $rejected = $this->vendors->rejectPurchaseOrder($purchaseOrder, $request->user()->id, $validated['reason']);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase order rejected.',
            'data' => $rejected,
        ]);
    }

    public function sendPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccountingTenant($request, $purchaseOrder->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to send purchase orders.', 403);
        }

        $validated = $request->validate([
            'email' => ['nullable', 'email', 'max:150'],
            'send_email' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->vendors->sendPurchaseOrder($purchaseOrder, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase order marked as sent.',
            'data' => $result,
        ]);
    }

    public function printPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccountingTenant($request, $purchaseOrder->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to print purchase orders.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->vendors->purchaseOrderPayload($purchaseOrder),
        ]);
    }

    // ── Goods Receipt Notes ─────────────────────────────────────────

    public function indexGoodsReceipts(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view goods receipts.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid'],
            'purchase_order_id' => ['nullable', 'uuid'],
            'condition' => ['nullable', Rule::in(self::RECEIPT_CONDITIONS)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = GoodsReceiptNote::where('tenant_id', $tenant->id)
            ->with([
                'vendor:id,code,name,phone,email',
                'purchaseOrder:id,po_number,po_date,vendor_id,total_amount,status',
                'items.purchaseOrderItem:id,item_description,quantity,received_quantity,unit_price,account_id',
                'items.canteenItem:id,name_en',
                'payableVoucher:id,voucher_number,voucher_type,voucher_date,status,total_debit,total_credit',
            ]);

        if ($validated['vendor_id'] ?? null) {
            $query->where('vendor_id', $validated['vendor_id']);
        }
        if ($validated['purchase_order_id'] ?? null) {
            $query->where('purchase_order_id', $validated['purchase_order_id']);
        }
        if ($validated['condition'] ?? null) {
            $query->where('condition', $validated['condition']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('receipt_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('receipt_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('grn_number', 'like', '%'.$search.'%')
                    ->orWhere('delivery_note_number', 'like', '%'.$search.'%')
                    ->orWhere('received_by', 'like', '%'.$search.'%');
            });
        }

        $receipts = $query->orderByDesc('receipt_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $receipts,
        ]);
    }

    public function storeGoodsReceipt(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to record goods receipts.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'purchase_order_id' => ['required', 'uuid'],
            'receipt_date' => ['nullable', 'date'],
            'received_by' => ['nullable', 'string', 'max:150'],
            'condition' => ['nullable', Rule::in(self::RECEIPT_CONDITIONS)],
            'delivery_note_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['required', 'uuid'],
            'items.*.received_quantity' => ['required', 'numeric', 'min:0.01'],
            'items.*.condition' => ['nullable', Rule::in(self::RECEIPT_CONDITIONS)],
        ]);

        try {
            $grn = $this->vendors->createGoodsReceipt($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Goods receipt recorded and posted to the ledger.',
            'data' => $grn,
        ], 201);
    }

    public function showGoodsReceipt(Request $request, GoodsReceiptNote $goodsReceipt): JsonResponse
    {
        $this->ensureAccountingTenant($request, $goodsReceipt->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view this goods receipt.', 403);
        }

        $goodsReceipt->load([
            'vendor:id,code,name,phone,email,address',
            'purchaseOrder:id,po_number,po_date,vendor_id,account_id,subtotal,tax_amount,discount_amount,total_amount,status',
            'items.purchaseOrderItem:id,item_description,quantity,received_quantity,unit_price,account_id',
            'items.canteenItem:id,name_en',
            'payableVoucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
            'payableVoucher.entries.account:id,code,name_en',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $goodsReceipt,
        ]);
    }

    // ── Purchase Returns ────────────────────────────────────────────

    public function indexPurchaseReturns(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view purchase returns.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid'],
            'purchase_order_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = PurchaseReturn::where('tenant_id', $tenant->id)
            ->with([
                'vendor:id,code,name,phone,email',
                'purchaseOrder:id,po_number,po_date,vendor_id,total_amount,status',
                'goodsReceiptNote:id,grn_number,receipt_date,total_amount',
                'items',
                'voucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
            ]);

        if ($validated['vendor_id'] ?? null) {
            $query->where('vendor_id', $validated['vendor_id']);
        }
        if ($validated['purchase_order_id'] ?? null) {
            $query->where('purchase_order_id', $validated['purchase_order_id']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('return_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('return_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('return_number', 'like', '%'.$search.'%')
                    ->orWhere('reason', 'like', '%'.$search.'%');
            });
        }

        $returns = $query->orderByDesc('return_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $returns,
        ]);
    }

    public function storePurchaseReturn(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to record purchase returns.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'goods_receipt_note_id' => ['required', 'uuid'],
            'return_date' => ['nullable', 'date'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.goods_receipt_note_item_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.01'],
        ]);

        try {
            $return = $this->vendors->createPurchaseReturn($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase return recorded and posted to the ledger.',
            'data' => $return,
        ], 201);
    }

    public function showPurchaseReturn(Request $request, PurchaseReturn $purchaseReturn): JsonResponse
    {
        $this->ensureAccountingTenant($request, $purchaseReturn->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view this purchase return.', 403);
        }

        $purchaseReturn->load([
            'vendor:id,code,name,phone,email,address',
            'purchaseOrder:id,po_number,po_date,vendor_id,total_amount,status',
            'goodsReceiptNote:id,grn_number,receipt_date,total_amount,condition',
            'items',
            'voucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
            'voucher.entries.account:id,code,name_en',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $purchaseReturn,
        ]);
    }

    // ── Vendor Invoices & 3-way Matching ────────────────────────────

    public function indexInvoices(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view vendor invoices.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in(VendorInvoice::STATUSES)],
            'purchase_order_id' => ['nullable', 'uuid'],
            'is_on_hold' => ['nullable', 'boolean'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = VendorInvoice::where('tenant_id', $tenant->id)
            ->with([
                'vendor:id,code,name,phone,email,payment_terms,status',
                'purchaseOrder:id,po_number,po_date,total_amount,status',
                'goodsReceiptNote:id,grn_number,receipt_date,total_amount',
                'items.purchaseOrderItem:id,item_description,quantity,received_quantity,unit_price',
                'payments:id,vendor_invoice_id,payment_number,payment_date,amount,payment_method,reference_number,voucher_id',
            ]);

        if ($validated['vendor_id'] ?? null) {
            $query->where('vendor_id', $validated['vendor_id']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['purchase_order_id'] ?? null) {
            $query->where('purchase_order_id', $validated['purchase_order_id']);
        }
        if (array_key_exists('is_on_hold', $validated) && $validated['is_on_hold'] !== null) {
            $query->where('is_on_hold', (bool) $validated['is_on_hold']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('invoice_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('invoice_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', '%'.$search.'%')
                    ->orWhereHas('vendor', function ($vendorQuery) use ($search) {
                        $vendorQuery->where('name', 'like', '%'.$search.'%')
                            ->orWhere('code', 'like', '%'.$search.'%');
                    });
            });
        }

        $invoices = $query->orderByDesc('invoice_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $invoices,
        ]);
    }

    public function storeInvoice(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to record vendor invoices.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['required', 'uuid'],
            'purchase_order_id' => ['nullable', 'uuid'],
            'goods_receipt_note_id' => ['nullable', 'uuid'],
            'invoice_number' => ['required', 'string', 'max:100'],
            'invoice_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'invoice_file_path' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['nullable', 'array'],
            'items.*.purchase_order_item_id' => ['nullable', 'uuid'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required_with:items', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required_with:items', 'numeric', 'min:0'],
        ]);

        try {
            $invoice = $this->vendors->createVendorInvoice($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor invoice recorded.',
            'data' => $invoice,
        ], 201);
    }

    public function showInvoice(Request $request, VendorInvoice $invoice): JsonResponse
    {
        $this->ensureAccountingTenant($request, $invoice->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view this vendor invoice.', 403);
        }

        $invoice->load([
            'vendor:id,code,name,vendor_type,phone,email,address,payment_terms,status',
            'purchaseOrder:id,po_number,po_date,subtotal,tax_amount,discount_amount,total_amount,status',
            'goodsReceiptNote:id,grn_number,receipt_date,total_amount,condition',
            'items.purchaseOrderItem:id,item_description,quantity,received_quantity,unit_price',
            'payments.voucher:id,voucher_number,voucher_type,voucher_date,status,total_debit,total_credit',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $invoice,
        ]);
    }

    public function updateInvoice(Request $request, VendorInvoice $invoice): JsonResponse
    {
        $this->ensureAccountingTenant($request, $invoice->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update this vendor invoice.', 403);
        }

        $validated = $request->validate([
            'invoice_date' => ['sometimes', 'date'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'tax_amount' => ['sometimes', 'numeric', 'min:0'],
            'discount_amount' => ['sometimes', 'numeric', 'min:0'],
            'invoice_file_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.purchase_order_item_id' => ['nullable', 'uuid'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required_with:items', 'numeric', 'min:0.01'],
            'items.*.unit_price' => ['required_with:items', 'numeric', 'min:0'],
        ]);

        try {
            $updated = $this->vendors->updateVendorInvoice($invoice, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor invoice updated.',
            'data' => $updated,
        ]);
    }

    public function matchInvoice(Request $request, VendorInvoice $invoice): JsonResponse
    {
        $this->ensureAccountingTenant($request, $invoice->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to match vendor invoices.', 403);
        }

        try {
            $matched = $this->vendors->matchVendorInvoice($invoice, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        $isDiscrepancy = $matched->status === VendorInvoice::STATUS_DISCREPANCY;

        return response()->json([
            'status' => 'success',
            'message' => $isDiscrepancy
                ? 'Invoice matched with discrepancies. Payment is blocked until resolved.'
                : 'Invoice matched successfully.',
            'data' => $matched,
        ]);
    }

    // ── Vendor Payments ─────────────────────────────────────────────

    public function indexPayments(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view vendor payments.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid'],
            'vendor_invoice_id' => ['nullable', 'uuid'],
            'payment_method' => ['nullable', Rule::in(self::PAYMENT_METHODS)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = VendorPayment::where('tenant_id', $tenant->id)
            ->with([
                'vendor:id,code,name,phone,email',
                'invoice:id,invoice_number,invoice_date,due_date,total_amount,paid_amount,balance_amount,status',
                'voucher:id,voucher_number,voucher_type,voucher_date,status,total_debit,total_credit',
            ]);

        if ($validated['vendor_id'] ?? null) {
            $query->where('vendor_id', $validated['vendor_id']);
        }
        if ($validated['vendor_invoice_id'] ?? null) {
            $query->where('vendor_invoice_id', $validated['vendor_invoice_id']);
        }
        if ($validated['payment_method'] ?? null) {
            $query->where('payment_method', $validated['payment_method']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('payment_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('payment_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', '%'.$search.'%')
                    ->orWhere('reference_number', 'like', '%'.$search.'%')
                    ->orWhereHas('vendor', function ($vendorQuery) use ($search) {
                        $vendorQuery->where('name', 'like', '%'.$search.'%')
                            ->orWhere('code', 'like', '%'.$search.'%');
                    });
            });
        }

        $payments = $query->orderByDesc('payment_date')->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $payments,
        ]);
    }

    public function storePayment(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to record vendor payments.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['required', 'uuid'],
            'vendor_invoice_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', Rule::in(self::PAYMENT_METHODS)],
            'payment_date' => ['nullable', 'date'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:2000'],
            'send_email' => ['nullable', 'boolean'],
        ]);

        try {
            $payment = $this->vendors->recordVendorPayment($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor payment recorded and posted to the ledger.',
            'data' => $payment,
        ], 201);
    }

    public function showPayment(Request $request, VendorPayment $payment): JsonResponse
    {
        $this->ensureAccountingTenant($request, $payment->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view this vendor payment.', 403);
        }

        $payment->load([
            'vendor:id,code,name,phone,email,address',
            'invoice:id,invoice_number,invoice_date,due_date,total_amount,paid_amount,balance_amount,status',
            'voucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'payment' => $payment,
                'receipt' => $this->vendors->paymentReceipt($payment),
            ],
        ]);
    }

    public function paymentReceipt(Request $request, VendorPayment $payment): JsonResponse
    {
        $this->ensureAccountingTenant($request, $payment->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view payment receipts.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->vendors->paymentReceipt($payment),
        ]);
    }

    // ── Payment Schedules ───────────────────────────────────────────

    public function indexPaymentSchedules(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view payment schedules.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['nullable', 'uuid'],
            'vendor_invoice_id' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in([VendorPaymentSchedule::STATUS_PENDING, VendorPaymentSchedule::STATUS_CANCELLED])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = VendorPaymentSchedule::where('tenant_id', $tenant->id)
            ->with([
                'vendor:id,code,name,phone,email',
                'invoice:id,invoice_number,total_amount,balance_amount,status,due_date',
            ]);

        if ($validated['vendor_id'] ?? null) {
            $query->where('vendor_id', $validated['vendor_id']);
        }
        if ($validated['vendor_invoice_id'] ?? null) {
            $query->where('vendor_invoice_id', $validated['vendor_invoice_id']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('scheduled_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('scheduled_date', '<=', $validated['date_to']);
        }

        $schedules = $query->orderBy('scheduled_date')->paginate($validated['per_page'] ?? 25);

        $pendingByDate = VendorPaymentSchedule::where('tenant_id', $tenant->id)
            ->where('status', VendorPaymentSchedule::STATUS_PENDING)
            ->whereDate('scheduled_date', '>=', now()->toDateString())
            ->selectRaw('scheduled_date, COALESCE(SUM(amount), 0) as amount')
            ->groupBy('scheduled_date')
            ->orderBy('scheduled_date')
            ->get()
            ->map(fn ($row) => [
                'scheduled_date' => $row->scheduled_date instanceof \Carbon\CarbonInterface
                    ? $row->scheduled_date->toDateString()
                    : (string) $row->scheduled_date,
                'amount' => round((float) $row->amount, 2),
            ])
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => $schedules,
            'upcoming_calendar' => $pendingByDate,
        ]);
    }

    public function storePaymentSchedule(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create payment schedules.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_id' => ['required', 'uuid'],
            'vendor_invoice_id' => ['nullable', 'uuid'],
            'scheduled_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $schedule = $this->vendors->createPaymentSchedule($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Payment schedule created.',
            'data' => $schedule,
        ], 201);
    }

    public function cancelPaymentSchedule(Request $request, VendorPaymentSchedule $schedule): JsonResponse
    {
        $this->ensureAccountingTenant($request, $schedule->tenant_id);

        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to cancel payment schedules.', 403);
        }

        try {
            $cancelled = $this->vendors->cancelPaymentSchedule($schedule);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Payment schedule cancelled.',
            'data' => $cancelled,
        ]);
    }

    public function checkOverduePayments(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to run overdue payment checks.', 403);
        }

        $tenant = $request->user()->tenant;
        $result = $this->vendors->notifyOverdueVendorPayments($tenant->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Overdue vendor payment check completed.',
            'data' => $result,
        ]);
    }
}
