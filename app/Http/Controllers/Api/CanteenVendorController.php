<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CanteenHygieneInspection;
use App\Models\CanteenPosSale;
use App\Models\CanteenVendorComplaint;
use App\Models\CanteenVendorContract;
use App\Models\CanteenVendorContractTerm;
use App\Models\CanteenVendorRenewal;
use App\Models\CanteenVendorRentInvoice;
use App\Models\CanteenVendorRentSetting;
use App\Models\CanteenVendorRevenueShare;
use App\Services\Accounting\AccountingLedgerService;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Canteen Management')]
class CanteenVendorController extends Controller
{
    public function __construct(protected NotificationEngine $notifications, protected AccountingLedgerService $ledger) {}

    // ── ১. Vendor Contract ───────────────────────────────────────

    public function indexContracts(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $contracts = CanteenVendorContract::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('contract_type'), fn ($q, $type) => $q->where('contract_type', $type))
            ->with(['terms', 'rentSetting'])
            ->withCount(['complaints', 'inspections'])
            ->orderByDesc('contract_start_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $contracts,
        ]);
    }

    /**
     * Vendor Contract তৈরি — 4 type (Full Rent / Partial Space / Revenue Sharing / Management)।
     */
    public function storeContract(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vendor_name' => ['required', 'string', 'max:150'],
            'business_name' => ['nullable', 'string', 'max:150'],
            'business_address' => ['nullable', 'string', 'max:255'],
            'owner_name' => ['nullable', 'string', 'max:150'],
            'owner_nid' => ['nullable', 'string', 'max:30'],
            'contact_phone' => ['nullable', 'string', 'max:20'],
            'contact_email' => ['nullable', 'email', 'max:150'],
            'business_registration_no' => ['nullable', 'string', 'max:50'],
            'contract_type' => ['required', Rule::in(CanteenVendorContract::CONTRACT_TYPES)],
            'contract_start_date' => ['required', 'date'],
            'contract_end_date' => ['required', 'date', 'after:contract_start_date'],
            'terms_and_conditions' => ['nullable', 'string', 'max:5000'],
            'penalty_clauses' => ['nullable', 'string', 'max:3000'],
            'renewal_option' => ['nullable', 'boolean'],
            'contract_document_path' => ['nullable', 'string', 'max:255'],
            // Terms: allowed menu, price cap, hours, hygiene, prohibited
            'terms' => ['nullable', 'array'],
            'terms.allowed_menu_items' => ['nullable', 'array'],
            'terms.allowed_menu_items.*' => ['string', 'max:150'],
            'terms.max_price_range' => ['nullable', 'numeric', 'min:0'],
            'terms.operating_hours_from' => ['nullable', 'string', 'max:10'],
            'terms.operating_hours_to' => ['nullable', 'string', 'max:10'],
            'terms.hygiene_standards' => ['nullable', 'string', 'max:2000'],
            'terms.prohibited_items' => ['nullable', 'array'],
            'terms.prohibited_items.*' => ['string', 'max:150'],
            'terms.quality_standards' => ['nullable', 'string', 'max:2000'],
            'terms.inspection_rights' => ['nullable', 'boolean'],
        ]);

        $contract = DB::transaction(function () use ($validated, $tenant, $request) {
            $contract = CanteenVendorContract::create([
                'tenant_id' => $tenant->id,
                'vendor_name' => $validated['vendor_name'],
                'business_name' => $validated['business_name'] ?? null,
                'business_address' => $validated['business_address'] ?? null,
                'owner_name' => $validated['owner_name'] ?? null,
                'owner_nid' => $validated['owner_nid'] ?? null,
                'contact_phone' => $validated['contact_phone'] ?? null,
                'contact_email' => $validated['contact_email'] ?? null,
                'business_registration_no' => $validated['business_registration_no'] ?? null,
                'contract_type' => $validated['contract_type'],
                'contract_start_date' => $validated['contract_start_date'],
                'contract_end_date' => $validated['contract_end_date'],
                'terms_and_conditions' => $validated['terms_and_conditions'] ?? null,
                'penalty_clauses' => $validated['penalty_clauses'] ?? null,
                'renewal_option' => $validated['renewal_option'] ?? true,
                'contract_document_path' => $validated['contract_document_path'] ?? null,
                'status' => CanteenVendorContract::STATUS_ACTIVE,
                'created_by' => $request->user()->id,
            ]);

            if (isset($validated['terms'])) {
                CanteenVendorContractTerm::create([
                    'tenant_id' => $tenant->id,
                    'contract_id' => $contract->id,
                    'allowed_menu_items' => $validated['terms']['allowed_menu_items'] ?? null,
                    'max_price_range' => $validated['terms']['max_price_range'] ?? null,
                    'operating_hours_from' => $validated['terms']['operating_hours_from'] ?? null,
                    'operating_hours_to' => $validated['terms']['operating_hours_to'] ?? null,
                    'hygiene_standards' => $validated['terms']['hygiene_standards'] ?? null,
                    'prohibited_items' => $validated['terms']['prohibited_items'] ?? null,
                    'quality_standards' => $validated['terms']['quality_standards'] ?? null,
                    'inspection_rights' => $validated['terms']['inspection_rights'] ?? true,
                    'created_by' => $request->user()->id,
                ]);
            }

            return $contract;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor contract created.',
            'data' => $contract->load('terms'),
        ], 201);
    }

    public function showContract(Request $request, CanteenVendorContract $contract): JsonResponse
    {
        if ($contract->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $contract->load([
                'terms',
                'rentSetting',
                'rentInvoices' => fn ($q) => $q->orderByDesc('invoice_month')->limit(24),
                'revenueShares' => fn ($q) => $q->orderByDesc('share_month')->limit(12),
                'complaints' => fn ($q) => $q->orderByDesc('complaint_date')->limit(20),
                'inspections' => fn ($q) => $q->orderByDesc('inspection_date')->limit(10),
                'renewals',
            ]),
        ]);
    }

    public function updateContract(Request $request, CanteenVendorContract $contract): JsonResponse
    {
        if ($contract->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'vendor_name' => ['sometimes', 'required', 'string', 'max:150'],
            'business_name' => ['nullable', 'string', 'max:150'],
            'business_address' => ['nullable', 'string', 'max:255'],
            'owner_name' => ['nullable', 'string', 'max:150'],
            'owner_nid' => ['nullable', 'string', 'max:30'],
            'contact_phone' => ['nullable', 'string', 'max:20'],
            'contact_email' => ['nullable', 'email', 'max:150'],
            'business_registration_no' => ['nullable', 'string', 'max:50'],
            'contract_type' => ['sometimes', 'required', Rule::in(CanteenVendorContract::CONTRACT_TYPES)],
            'contract_start_date' => ['sometimes', 'required', 'date'],
            'contract_end_date' => ['sometimes', 'required', 'date', 'after:contract_start_date'],
            'terms_and_conditions' => ['nullable', 'string', 'max:5000'],
            'penalty_clauses' => ['nullable', 'string', 'max:3000'],
            'renewal_option' => ['nullable', 'boolean'],
            'contract_document_path' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in([CanteenVendorContract::STATUS_ACTIVE, CanteenVendorContract::STATUS_EXPIRED])],
        ]);

        $contract->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Contract updated.',
            'data' => $contract->fresh(),
        ]);
    }

    /**
     * Contract Terminate — কারণ Record থাকবে।
     */
    public function terminateContract(Request $request, CanteenVendorContract $contract): JsonResponse
    {
        if ($contract->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'termination_reason' => ['required', 'string', 'max:500'], // কারণ record
        ]);

        $contract->update([
            'status' => CanteenVendorContract::STATUS_TERMINATED,
            'termination_reason' => $validated['termination_reason'],
            'terminated_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Contract terminated with reason recorded.',
            'data' => $contract->fresh(),
        ]);
    }

    /**
     * Renewal — Negotiation Notes + New Contract link।
     */
    public function storeRenewal(Request $request, CanteenVendorContract $contract): JsonResponse
    {
        if ($contract->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'negotiation_notes' => ['required', 'string', 'max:3000'],
            'new_contract_id' => ['nullable', 'uuid'],
            'renewed_start_date' => ['nullable', 'date'],
            'renewed_end_date' => ['nullable', 'date', 'after:renewed_start_date'],
            'status' => ['nullable', Rule::in(['negotiating', 'completed'])],
        ]);

        $renewal = CanteenVendorRenewal::create($validated + [
            'tenant_id' => $contract->tenant_id,
            'contract_id' => $contract->id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Renewal negotiation recorded.',
            'data' => $renewal,
        ], 201);
    }

    // ── ২. Rent Collection ───────────────────────────────────────

    /**
     * Rent Setup — Monthly Rent, Frequency, Due Date, Late Penalty।
     */
    public function setupRent(Request $request, CanteenVendorContract $contract): JsonResponse
    {
        if ($contract->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'monthly_rent' => ['required', 'numeric', 'min:0'],
            'payment_frequency' => ['nullable', Rule::in(CanteenVendorRentSetting::FREQUENCIES)],
            'due_day' => ['nullable', 'integer', 'min:1', 'max:28'],
            'late_penalty_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'auto_invoice' => ['nullable', 'boolean'],
        ]);

        $setting = CanteenVendorRentSetting::updateOrCreate(
            ['contract_id' => $contract->id],
            $validated + [
                'tenant_id' => $contract->tenant_id,
                'payment_frequency' => $validated['payment_frequency'] ?? 'monthly',
                'due_day' => $validated['due_day'] ?? 5,
                'auto_invoice' => $validated['auto_invoice'] ?? true,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Rent settings saved — auto monthly invoice enabled.',
            'data' => $setting->fresh(),
        ]);
    }

    public function indexRentInvoices(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $invoices = CanteenVendorRentInvoice::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('contract_id'), fn ($q, $id) => $q->where('contract_id', $id))
            ->with(['contract:id,vendor_name,contact_phone,contact_email'])
            ->orderByDesc('invoice_month')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $invoices,
        ]);
    }

    /**
     * Payment Record করা যাবে (manual/online)।
     */
    public function payRentInvoice(Request $request, CanteenVendorRentInvoice $invoice): JsonResponse
    {
        if ($invoice->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($invoice->status === CanteenVendorRentInvoice::STATUS_PAID) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invoice is already paid.',
            ], 422);
        }

        $validated = $request->validate([
            'paid_date' => ['required', 'date'],
            'payment_method' => ['required', Rule::in(CanteenVendorRentInvoice::PAYMENT_METHODS)],
            'payment_reference' => ['nullable', 'string', 'max:100'],
        ]);

        $invoice->update([
            'status' => CanteenVendorRentInvoice::STATUS_PAID,
            'paid_date' => $validated['paid_date'],
            'payment_method' => $validated['payment_method'],
            'payment_reference' => $validated['payment_reference'] ?? null,
        ]);

        $this->ledger->safeRecordCanteenVendorRent($invoice->fresh());

        return response()->json([
            'status' => 'success',
            'message' => 'Rent payment recorded.',
            'data' => $invoice->fresh(),
        ]);
    }

    // ── ৩. Revenue Sharing ───────────────────────────────────────

    /**
     * Vendor মাসিক Sales Report Submit — System POS থেকে Data verify করবে।
     */
    public function submitRevenueShare(Request $request, CanteenVendorContract $contract): JsonResponse
    {
        if ($contract->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'share_month' => ['required', 'date'], // Y-m (first day)
            'vendor_reported_sales' => ['required', 'numeric', 'min:0'],
            'school_share_percent' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $shareMonth = Carbon::parse($validated['share_month'])->startOfMonth();

        $exists = CanteenVendorRevenueShare::where('contract_id', $contract->id)
            ->whereDate('share_month', $shareMonth->toDateString())
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'Revenue share for this month already exists.',
            ], 422);
        }

        // POS Integration — Auto Calculate (সেই মাসের canteen sale total)
        $posSales = (float) CanteenPosSale::where('tenant_id', $contract->tenant_id)
            ->where('status', CanteenPosSale::STATUS_COMPLETED)
            ->whereYear('created_at', $shareMonth->year)
            ->whereMonth('created_at', $shareMonth->month)
            ->sum('total_amount');

        $discrepancy = round($validated['vendor_reported_sales'] - $posSales, 2);
        $hasDiscrepancy = abs($discrepancy) > 0.01; // Discrepancy থাকলে Flag

        $schoolShareAmount = round(($validated['vendor_reported_sales'] * $validated['school_share_percent']) / 100, 2);

        $share = CanteenVendorRevenueShare::create([
            'tenant_id' => $contract->tenant_id,
            'contract_id' => $contract->id,
            'share_month' => $shareMonth->toDateString(),
            'vendor_reported_sales' => $validated['vendor_reported_sales'],
            'pos_system_sales' => $posSales,
            'discrepancy_amount' => $discrepancy,
            'has_discrepancy' => $hasDiscrepancy,
            'school_share_percent' => $validated['school_share_percent'],
            'school_share_amount' => $schoolShareAmount,
            'status' => CanteenVendorRevenueShare::STATUS_SUBMITTED,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => $hasDiscrepancy
                ? 'Revenue share submitted — DISCREPANCY flagged (vendor report vs POS data).'
                : 'Revenue share submitted — matches POS data.',
            'data' => $share,
        ], 201);
    }

    /**
     * Reconciliation — Final Amount Agree হলে Invoice Generate হবে।
     */
    public function reconcileRevenueShare(Request $request, CanteenVendorRevenueShare $share): JsonResponse
    {
        if ($share->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($share->status !== CanteenVendorRevenueShare::STATUS_SUBMITTED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only submitted revenue shares can be reconciled.',
            ], 422);
        }

        $validated = $request->validate([
            'final_agreed_amount' => ['required', 'numeric', 'min:0'], // Final Amount Agree
            'reconciliation_notes' => ['nullable', 'string', 'max:500'],
        ]);

        // Invoice Generate (rent invoice এর মতো আলাদা revenue share invoice নেই — rent invoice ব্যবহার হবে না;
        // doc: "Final Amount Agree হলে Invoice Generate হবে" — এখানে status=invoiced দিয়ে record)
        $share->update([
            'final_agreed_amount' => $validated['final_agreed_amount'],
            'reconciliation_notes' => $validated['reconciliation_notes'] ?? null,
            'status' => CanteenVendorRevenueShare::STATUS_INVOICED,
            'reconciled_at' => now(),
        ]);

        $this->ledger->safeRecordCanteenRevenueShare($share->fresh());

        return response()->json([
            'status' => 'success',
            'message' => 'Reconciliation completed — invoice generated for agreed amount.',
            'data' => $share->fresh(),
        ]);
    }

    // ── ৪. Complaint Management ──────────────────────────────────

    public function indexComplaints(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $complaints = CanteenVendorComplaint::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('type'), fn ($q, $type) => $q->where('complaint_type', $type))
            ->when($request->query('contract_id'), fn ($q, $id) => $q->where('contract_id', $id))
            ->with(['contract:id,vendor_name'])
            ->orderByDesc('complaint_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $complaints,
        ]);
    }

    /**
     * Student বা Staff Complaint দিতে পারবে।
     */
    public function storeComplaint(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'contract_id' => ['required', 'uuid'],
            'complaint_type' => ['required', Rule::in(CanteenVendorComplaint::TYPES)],
            'custom_type' => ['required_if:complaint_type,custom', 'nullable', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:2000'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'response_deadline_days' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);

        $contract = CanteenVendorContract::where('tenant_id', $tenant->id)
            ->where('id', $validated['contract_id'])
            ->first();

        if (! $contract) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vendor contract not found.',
            ], 422);
        }

        // Repeat Complaint detection — একই vendor এ গত ৯০ দিনে একই type
        $repeatCount = CanteenVendorComplaint::where('contract_id', $contract->id)
            ->where('complaint_type', $validated['complaint_type'])
            ->where('complaint_date', '>=', now()->subDays(90))
            ->count();

        $isRepeat = $repeatCount >= 1; // আগেও হয়েছে

        $deadlineDays = $validated['response_deadline_days'] ?? 3;

        $complaint = CanteenVendorComplaint::create([
            'tenant_id' => $tenant->id,
            'contract_id' => $contract->id,
            'complaint_type' => $validated['complaint_type'],
            'custom_type' => $validated['custom_type'] ?? null,
            'description' => $validated['description'],
            'photo_path' => $validated['photo_path'] ?? null,
            'complainant_id' => $request->user()->id,
            'complaint_date' => today(),
            'response_deadline' => today()->addDays($deadlineDays),
            'status' => CanteenVendorComplaint::STATUS_OPEN,
            'is_repeat' => $isRepeat,
            'created_by' => $request->user()->id,
        ]);

        // Repeat Complaint → Contract Review Trigger
        $reviewTriggered = false;

        if ($isRepeat) {
            $complaint->update(['contract_review_triggered' => true]);
            $reviewTriggered = true;

            $this->notifications->trigger($tenant->id, 'canteen.vendor.complaint.repeat', [
                'vendor_name' => $contract->vendor_name,
                'complaint_type' => $validated['complaint_type'],
                'repeat_count' => $repeatCount + 1,
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $reviewTriggered
                ? 'Complaint recorded — REPEAT complaint, contract review triggered.'
                : 'Complaint recorded.',
            'data' => $complaint,
        ], 201);
    }

    /**
     * Complaint Vendor কে জানানো হবে (notification mark)।
     */
    public function notifyVendor(Request $request, CanteenVendorComplaint $complaint): JsonResponse
    {
        if ($complaint->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $complaint->update(['notified_vendor' => true]);

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor notified (email/phone out of band).',
            'data' => $complaint->fresh(),
        ]);
    }

    public function vendorResponse(Request $request, CanteenVendorComplaint $complaint): JsonResponse
    {
        if ($complaint->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'vendor_response' => ['required', 'string', 'max:2000'],
        ]);

        $complaint->update([
            'vendor_response' => $validated['vendor_response'],
            'vendor_responded_at' => now(),
            'status' => CanteenVendorComplaint::STATUS_RESPONDED,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Vendor response recorded.',
            'data' => $complaint->fresh(),
        ]);
    }

    public function resolveComplaint(Request $request, CanteenVendorComplaint $complaint): JsonResponse
    {
        if ($complaint->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'resolution_notes' => ['required', 'string', 'max:2000'], // Resolution Track
        ]);

        $complaint->update([
            'resolution_notes' => $validated['resolution_notes'],
            'status' => CanteenVendorComplaint::STATUS_RESOLVED,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Complaint resolved.',
            'data' => $complaint->fresh(),
        ]);
    }

    // ── ৫. Hygiene Inspection ────────────────────────────────────

    public function indexInspections(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $inspections = CanteenHygieneInspection::where('tenant_id', $tenant->id)
            ->when($request->query('contract_id'), fn ($q, $id) => $q->where('contract_id', $id))
            ->when($request->query('failed_only'), fn ($q) => $q->where('passed', false))
            ->with(['contract:id,vendor_name'])
            ->orderByDesc('inspection_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $inspections,
        ]);
    }

    /**
     * Hygiene Inspection — ৮-point checklist, Score Calculate, Minimum Score check।
     * Repeated Failure → Contract Termination flag।
     */
    public function storeInspection(Request $request, CanteenVendorContract $contract): JsonResponse
    {
        if ($contract->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'inspection_date' => ['required', 'date'],
            'food_storage_score' => ['required', 'numeric', 'min:0', 'max:10'],
            'cooking_area_score' => ['required', 'numeric', 'min:0', 'max:10'],
            'staff_hygiene_score' => ['required', 'numeric', 'min:0', 'max:10'],
            'water_quality_score' => ['required', 'numeric', 'min:0', 'max:10'],
            'waste_disposal_score' => ['required', 'numeric', 'min:0', 'max:10'],
            'pest_control_score' => ['required', 'numeric', 'min:0', 'max:10'],
            'temperature_score' => ['required', 'numeric', 'min:0', 'max:10'],
            'expiry_check_score' => ['required', 'numeric', 'min:0', 'max:10'],
            'min_pass_score' => ['nullable', 'numeric', 'min:0', 'max:80'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $totalScore = round(
            (float) $validated['food_storage_score'] + (float) $validated['cooking_area_score']
            + (float) $validated['staff_hygiene_score'] + (float) $validated['water_quality_score']
            + (float) $validated['waste_disposal_score'] + (float) $validated['pest_control_score']
            + (float) $validated['temperature_score'] + (float) $validated['expiry_check_score'],
            2
        );

        $minScore = (float) ($validated['min_pass_score'] ?? 60);
        $passed = $totalScore >= $minScore;

        $inspection = CanteenHygieneInspection::create([
            'tenant_id' => $contract->tenant_id,
            'contract_id' => $contract->id,
            'inspection_date' => $validated['inspection_date'],
            'inspector_id' => $request->user()->id,
            'food_storage_score' => $validated['food_storage_score'],
            'cooking_area_score' => $validated['cooking_area_score'],
            'staff_hygiene_score' => $validated['staff_hygiene_score'],
            'water_quality_score' => $validated['water_quality_score'],
            'waste_disposal_score' => $validated['waste_disposal_score'],
            'pest_control_score' => $validated['pest_control_score'],
            'temperature_score' => $validated['temperature_score'],
            'expiry_check_score' => $validated['expiry_check_score'],
            'total_score' => $totalScore,
            'min_pass_score' => $minScore,
            'passed' => $passed,
            'warning_issued' => ! $passed, // Score কম হলে Warning
            'notes' => $validated['notes'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        $consecutiveFailures = 0;
        $terminationRisk = false;

        if (! $passed) {
            // Warning notification
            $this->notifications->trigger($contract->tenant_id, 'canteen.vendor.hygiene.warning', [
                'vendor_name' => $contract->vendor_name,
                'score' => number_format($totalScore, 1),
                'min_score' => number_format($minScore, 1),
            ]);

            // Repeated Failure check (শেষ ৩টি inspection এ consecutive fail)
            $recent = CanteenHygieneInspection::where('contract_id', $contract->id)
                ->orderByDesc('inspection_date')
                ->limit(3)
                ->pluck('passed');

            $consecutiveFailures = $recent->takeWhile(fn ($p) => $p === false)->count();
            $terminationRisk = $consecutiveFailures >= 3; // Repeated Failure → Contract Termination
        }

        return response()->json([
            'status' => 'success',
            'message' => $terminationRisk
                ? 'Inspection recorded — REPEATED FAILURE (3+), contract termination review required.'
                : ($passed ? 'Inspection recorded — passed.' : 'Inspection recorded — FAILED, warning issued.'),
            'data' => [
                'inspection' => $inspection,
                'consecutive_failures' => $consecutiveFailures,
                'termination_risk' => $terminationRisk,
            ],
        ], 201);
    }

    /**
     * Vendor Performance Track — Sales, Complaint Count, Hygiene Score, Compliance।
     */
    public function vendorPerformance(Request $request, CanteenVendorContract $contract): JsonResponse
    {
        if ($contract->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $inspections = $contract->inspections()->orderByDesc('inspection_date')->get();
        $avgScore = $inspections->isNotEmpty() ? round((float) $inspections->avg('total_score'), 2) : null;

        return response()->json([
            'status' => 'success',
            'data' => [
                'vendor_name' => $contract->vendor_name,
                'contract_status' => $contract->status,
                'contract_type' => $contract->contract_type,
                'hygiene' => [
                    'avg_score' => $avgScore,
                    'last_score' => $inspections->first()?->total_score,
                    'failed_count' => $inspections->where('passed', false)->count(),
                    'total_inspections' => $inspections->count(),
                ],
                'complaints' => [
                    'total' => $contract->complaints()->count(),
                    'open' => $contract->complaints()->where('status', CanteenVendorComplaint::STATUS_OPEN)->count(),
                    'repeat' => $contract->complaints()->where('is_repeat', true)->count(),
                ],
                'rent' => [
                    'invoices_total' => $contract->rentInvoices()->count(),
                    'paid' => $contract->rentInvoices()->where('status', CanteenVendorRentInvoice::STATUS_PAID)->count(),
                    'overdue' => $contract->rentInvoices()->where('status', CanteenVendorRentInvoice::STATUS_OVERDUE)->count(),
                ],
                'revenue_shares' => $contract->revenueShares()->count(),
            ],
        ]);
    }

    // ── shared static (command reuse) ────────────────────────────

    /**
     * প্রতি মাসে Auto Invoice Generate (command থেকে)।
     */
    public static function generateMonthlyRentInvoices(string $tenantId): int
    {
        $created = 0;

        $contracts = CanteenVendorContract::where('tenant_id', $tenantId)
            ->where('status', CanteenVendorContract::STATUS_ACTIVE)
            ->whereHas('rentSetting', fn ($q) => $q->where('auto_invoice', true))
            ->with('rentSetting')
            ->get();

        $currentMonth = now()->startOfMonth();

        foreach ($contracts as $contract) {
            $setting = $contract->rentSetting;

            $exists = CanteenVendorRentInvoice::where('contract_id', $contract->id)
                ->whereDate('invoice_month', $currentMonth->toDateString())
                ->exists();

            if ($exists) {
                continue;
            }

            $dueDate = $currentMonth->copy()->setDay(min($setting->due_day, 28));

            CanteenVendorRentInvoice::create([
                'tenant_id' => $tenantId,
                'contract_id' => $contract->id,
                'invoice_number' => 'VRI-' . now()->format('ym') . '-' . strtoupper(Str::random(4)),
                'invoice_month' => $currentMonth->toDateString(),
                'rent_amount' => $setting->monthly_rent,
                'penalty_amount' => 0,
                'total_amount' => $setting->monthly_rent,
                'due_date' => $dueDate->toDateString(),
                'status' => CanteenVendorRentInvoice::STATUS_PENDING,
            ]);

            $created++;
        }

        return $created;
    }

    /**
     * Overdue Rent check + penalty apply + alert (command থেকে)।
     */
    public static function processOverdueRentInvoices(NotificationEngine $notifications, string $tenantId): int
    {
        $overdue = 0;

        $invoices = CanteenVendorRentInvoice::where('tenant_id', $tenantId)
            ->where('status', CanteenVendorRentInvoice::STATUS_PENDING)
            ->whereDate('due_date', '<', today())
            ->with(['contract:id,vendor_name,contact_phone'])
            ->get();

        foreach ($invoices as $invoice) {
            // Late Payment Penalty apply (আগে apply না হলে)
            if ((float) $invoice->penalty_amount == 0 && (float) $invoice->contract?->rentSetting?->late_penalty_percent > 0) {
                $penalty = round(((float) $invoice->rent_amount * (float) $invoice->contract->rentSetting->late_penalty_percent) / 100, 2);
                $invoice->update([
                    'penalty_amount' => $penalty,
                    'total_amount' => round((float) $invoice->rent_amount + $penalty, 2),
                ]);
            }

            $invoice->update(['status' => CanteenVendorRentInvoice::STATUS_OVERDUE]);

            // Overdue Rent Alert
            $notifications->trigger($tenantId, 'canteen.vendor.rent.overdue', [
                'vendor_name' => $invoice->contract?->vendor_name,
                'amount' => number_format((float) $invoice->fresh()->total_amount, 2),
                'due_date' => $invoice->due_date->format('d-m-Y'),
            ]);

            $overdue++;
        }

        return $overdue;
    }
}
