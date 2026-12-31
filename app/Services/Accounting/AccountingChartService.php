<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\AccountingAlert;
use App\Models\AccountingIncomeCategory;
use App\Models\AccountingIncomeEntry;
use App\Models\AccountingRecurringIncome;
use App\Models\AccountingRestrictedFund;
use App\Models\AccountingSetting;
use App\Models\AccountingVoucherEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountingChartService
{
    /**
     * Default chart of accounts seeded for every tenant (doc Section 1).
     * Each row: [code, name_en, account_group, parent_code|null, account_category|null, sub_category|null, account_type|null]
     *
     * @return array<int, array<int, string|null>>
     */
    public function defaultChart(): array
    {
        return [
            // ── Asset (1000-1999) ───────────────────────────────────
            ['1000', 'Asset', 'asset', null, null, null, null],
            ['1100', 'Current Assets', 'asset', '1000', 'Current Asset', null, null],
            ['1110', 'Cash & Cash Equivalents', 'asset', '1100', 'Current Asset', 'Cash', null],
            ['1111', 'Cash in Hand', 'asset', '1110', 'Current Asset', 'Cash', null],
            ['1112', 'Petty Cash Fund', 'asset', '1110', 'Current Asset', 'Cash', null],
            ['1113', 'Cash in Transit', 'asset', '1110', 'Current Asset', 'Cash', null],
            ['1120', 'Bank Accounts', 'asset', '1100', 'Current Asset', 'Bank', null],
            ['1121', 'Bank Account - Dutch Bangla', 'asset', '1120', 'Current Asset', 'Bank', null],
            ['1122', 'Bank Account - Islami Bank', 'asset', '1120', 'Current Asset', 'Bank', null],
            ['1130', 'Mobile Banking', 'asset', '1100', 'Current Asset', 'Mobile Banking', null],
            ['1131', 'bKash Account', 'asset', '1130', 'Current Asset', 'Mobile Banking', null],
            ['1132', 'Nagad Account', 'asset', '1130', 'Current Asset', 'Mobile Banking', null],
            ['1133', 'Rocket Account', 'asset', '1130', 'Current Asset', 'Mobile Banking', null],
            ['1140', 'Student Fee Receivable', 'asset', '1100', 'Current Asset', 'Receivable', null],
            ['1145', 'TDS Receivable', 'asset', '1100', 'Current Asset', 'Receivable', null],
            ['1150', 'Advance to Staff', 'asset', '1100', 'Current Asset', 'Advance', null],
            ['1160', 'Prepaid Expenses', 'asset', '1100', 'Current Asset', 'Prepaid', null],
            ['1170', 'Short-term Investment', 'asset', '1100', 'Current Asset', 'Investment', null],
            ['1180', 'Inventory (Library Books, Stationery)', 'asset', '1100', 'Current Asset', 'Inventory', null],
            ['1190', 'Other Current Assets', 'asset', '1100', 'Current Asset', 'Other', null],
            ['1200', 'Fixed Assets', 'asset', '1000', 'Fixed Asset', null, null],
            ['1210', 'Land & Building', 'asset', '1200', 'Fixed Asset', 'Land & Building', null],
            ['1220', 'Furniture & Fixture', 'asset', '1200', 'Fixed Asset', 'Furniture', null],
            ['1230', 'Computer & Equipment', 'asset', '1200', 'Fixed Asset', 'Equipment', null],
            ['1240', 'Vehicle (Transport)', 'asset', '1200', 'Fixed Asset', 'Vehicle', null],
            ['1250', 'Library Books (Asset)', 'asset', '1200', 'Fixed Asset', 'Library', null],
            ['1260', 'Laboratory Equipment', 'asset', '1200', 'Fixed Asset', 'Equipment', null],
            ['1270', 'Sports Equipment', 'asset', '1200', 'Fixed Asset', 'Equipment', null],
            ['1280', 'Musical Instrument', 'asset', '1200', 'Fixed Asset', 'Equipment', null],
            ['1290', 'Accumulated Depreciation (Contra Account)', 'asset', '1200', 'Fixed Asset', 'Depreciation', Account::TYPE_CREDIT_NORMAL],
            ['1295', 'Other Fixed Assets', 'asset', '1200', 'Fixed Asset', 'Other', null],

            // ── Liability (2000-2999) ───────────────────────────────
            ['2000', 'Liability', 'liability', null, null, null, null],
            ['2100', 'Current Liabilities', 'liability', '2000', 'Current Liability', null, null],
            ['2101', 'Accounts Payable (Vendor)', 'liability', '2100', 'Current Liability', 'Payable', null],
            ['2102', 'Salary Payable', 'liability', '2100', 'Current Liability', 'Payable', null],
            ['2103', 'Tax Payable (TDS, VAT)', 'liability', '2100', 'Current Liability', 'Payable', null],
            ['2104', 'Student Fee Advance (Prepaid Fee)', 'liability', '2100', 'Current Liability', 'Advance', null],
            ['2105', 'Security Deposit Payable (Student/Staff)', 'liability', '2100', 'Current Liability', 'Deposit', null],
            ['2106', 'Canteen Wallet Liability', 'liability', '2100', 'Current Liability', 'Wallet', null],
            ['2109', 'Other Current Liabilities', 'liability', '2100', 'Current Liability', 'Other', null],
            ['2200', 'Long-term Liabilities', 'liability', '2000', 'Long-term Liability', null, null],
            ['2201', 'Bank Loan', 'liability', '2200', 'Long-term Liability', 'Loan', null],
            ['2202', 'Long-term Lease Obligation', 'liability', '2200', 'Long-term Liability', 'Lease', null],
            ['2203', 'Provident Fund Liability', 'liability', '2200', 'Long-term Liability', 'Fund', null],
            ['2204', 'Gratuity Liability', 'liability', '2200', 'Long-term Liability', 'Fund', null],
            ['2209', 'Other Long-term Liabilities', 'liability', '2200', 'Long-term Liability', 'Other', null],

            // ── Equity (3000-3999) ──────────────────────────────────
            ['3000', 'Equity', 'equity', null, null, null, null],
            ['3101', 'Opening Capital/Fund', 'equity', '3000', 'Fund/Equity', 'Capital', null],
            ['3102', 'Retained Surplus', 'equity', '3000', 'Fund/Equity', 'Surplus', null],
            ['3103', 'Current Year Surplus/Deficit', 'equity', '3000', 'Fund/Equity', 'Surplus', null],
            ['3104', 'Restricted Fund (Scholarship)', 'equity', '3000', 'Fund/Equity', 'Restricted Fund', null],
            ['3105', 'Restricted Fund (Infrastructure)', 'equity', '3000', 'Fund/Equity', 'Restricted Fund', null],
            ['3106', 'Restricted Fund (Other Restricted)', 'equity', '3000', 'Fund/Equity', 'Restricted Fund', null],
            ['3107', 'Development Fund', 'equity', '3000', 'Fund/Equity', 'Fund', null],
            ['3108', 'Reserve Fund', 'equity', '3000', 'Fund/Equity', 'Fund', null],
            ['3199', 'Income Summary', 'equity', '3000', 'Fund/Equity', 'Closing', null],

            // ── Income (4000-4999) ──────────────────────────────────
            ['4000', 'Income', 'income', null, null, null, null],
            ['4001', 'Student Fee Income', 'income', '4000', 'Fee Income', 'Student Fee', null],
            ['4011', 'Tuition Fee Income', 'income', '4001', 'Fee Income', 'Tuition Fee', null],
            ['4012', 'Examination Fee Income', 'income', '4001', 'Fee Income', 'Exam Fee', null],
            ['4013', 'Admission Fee Income', 'income', '4001', 'Fee Income', 'Admission Fee', null],
            ['4014', 'Custom Fee Income', 'income', '4001', 'Fee Income', 'Custom Fee', null],
            ['4002', 'Transport Income', 'income', '4000', 'Transport Income', 'Transport', null],
            ['4021', 'Student Transport Fee Income', 'income', '4002', 'Transport Income', 'Student Transport Fee', null],
            ['4022', 'Charter Trip Income', 'income', '4002', 'Transport Income', 'Charter Trip', null],
            ['4023', 'Vehicle Rent Income', 'income', '4002', 'Transport Income', 'Vehicle Rent', null],
            ['4003', 'Canteen Income', 'income', '4000', 'Canteen Income', 'Canteen', null],
            ['4031', 'Counter Sales Income', 'income', '4003', 'Canteen Income', 'Counter Sales', null],
            ['4032', 'Wallet Recharge Commission', 'income', '4003', 'Canteen Income', 'Wallet Commission', null],
            ['4033', 'Vendor Rent Income', 'income', '4003', 'Canteen Income', 'Vendor Rent', null],
            ['4034', 'Revenue Sharing Income', 'income', '4003', 'Canteen Income', 'Revenue Sharing', null],
            ['4004', 'Hostel Income', 'income', '4000', 'Hostel Income', 'Hostel', null],
            ['4041', 'Room Rent Income', 'income', '4004', 'Hostel Income', 'Room Rent', null],
            ['4042', 'Meal Income', 'income', '4004', 'Hostel Income', 'Meal', null],
            ['4043', 'Hostel Utility Income', 'income', '4004', 'Hostel Income', 'Utility', null],
            ['4044', 'Damage Recovery Income', 'income', '4004', 'Hostel Income', 'Damage Recovery', null],
            ['4005', 'Library Fine Income', 'income', '4000', 'Library Income', 'Fine', null],
            ['4008', 'Donation Income', 'income', '4000', 'Donation & Grant', 'Donation', null],
            ['4009', 'Government Grant', 'income', '4000', 'Donation & Grant', 'Grant', null],
            ['4010', 'Bank Interest Income', 'income', '4000', 'Other Income', 'Bank Interest', null],
            ['4050', 'Event Income', 'income', '4000', 'Other Income', 'Event', null],
            ['4090', 'Other Income', 'income', '4000', 'Other Income', 'Other', null],
            ['4095', 'Gain on Disposal of Fixed Assets', 'income', '4000', 'Other Income', 'Gain on Disposal', null],

            // ── Expense (5000-5999) ─────────────────────────────────
            ['5000', 'Expense', 'expense', null, null, null, null],
            ['5001', 'Salary & Allowance', 'expense', '5000', 'Salary Expense', 'Salary', null],
            ['5011', 'Teaching Staff Salary', 'expense', '5001', 'Salary Expense', 'Teaching Staff', null],
            ['5012', 'Non-Teaching Staff Salary', 'expense', '5001', 'Salary Expense', 'Non-Teaching Staff', null],
            ['5013', 'Part-time Salary', 'expense', '5001', 'Salary Expense', 'Part-time', null],
            ['5014', 'Contract Staff Payment', 'expense', '5001', 'Salary Expense', 'Contract', null],
            ['5002', 'Utility Expense', 'expense', '5000', 'Utility Expense', 'Utility', null],
            ['5021', 'Electricity Bill', 'expense', '5002', 'Utility Expense', 'Electricity', null],
            ['5022', 'Water Bill', 'expense', '5002', 'Utility Expense', 'Water', null],
            ['5023', 'Gas Bill', 'expense', '5002', 'Utility Expense', 'Gas', null],
            ['5024', 'Internet Bill', 'expense', '5002', 'Utility Expense', 'Internet', null],
            ['5025', 'Phone Bill', 'expense', '5002', 'Utility Expense', 'Phone', null],
            ['5003', 'Rent Expense', 'expense', '5000', 'Administrative Expense', 'Rent', null],
            ['5004', 'Maintenance & Repair', 'expense', '5000', 'Maintenance', 'Maintenance', null],
            ['5041', 'Building Maintenance', 'expense', '5004', 'Maintenance', 'Building', null],
            ['5042', 'Equipment Repair', 'expense', '5004', 'Maintenance', 'Equipment', null],
            ['5043', 'Vehicle Maintenance', 'expense', '5004', 'Maintenance', 'Vehicle', null],
            ['5044', 'Computer & IT Maintenance', 'expense', '5004', 'Maintenance', 'IT', null],
            ['5045', 'Furniture Repair', 'expense', '5004', 'Maintenance', 'Furniture', null],
            ['5046', 'Plumbing & Electrical', 'expense', '5004', 'Maintenance', 'Plumbing & Electrical', null],
            ['5005', 'Academic Expense', 'expense', '5000', 'Academic Expense', 'Academic', null],
            ['5006', 'Administrative Expense', 'expense', '5000', 'Administrative Expense', 'Administrative', null],
            ['5007', 'Communication Expense', 'expense', '5000', 'Administrative Expense', 'Communication', null],
            ['5008', 'Transport Expense', 'expense', '5000', 'Transport Expense', 'Transport', null],
            ['5009', 'Food & Catering', 'expense', '5000', 'Food & Catering', 'Food', null],
            ['5010', 'Depreciation', 'expense', '5000', 'Depreciation', 'Depreciation', null],
            ['5015', 'Bank Charge', 'expense', '5000', 'Administrative Expense', 'Bank Charge', null],
            ['5016', 'Legal & Professional Fee', 'expense', '5000', 'Administrative Expense', 'Legal', null],
            ['5017', 'Provident Fund Contribution', 'expense', '5000', 'Salary Expense', 'PF Contribution', null],
            ['5018', 'Gratuity Expense', 'expense', '5000', 'Salary Expense', 'Gratuity', null],
            ['5019', 'Miscellaneous Expense', 'expense', '5000', 'Administrative Expense', 'Miscellaneous', null],
            ['5095', 'Loss on Disposal of Fixed Assets', 'expense', '5000', 'Administrative Expense', 'Loss on Disposal', null],
            ['5096', 'Donation Expense (Asset Donation)', 'expense', '5000', 'Administrative Expense', 'Donation Expense', null],
        ];
    }

    /**
     * Default account mappings (doc Section 1: Default Account Mapping).
     * key => [expected_group, account_code, label]
     *
     * @return array<string, array{group: string, account_code: string, label: string}>
     */
    public function defaultMappings(): array
    {
        return [
            // Fee Management
            'fee_payment' => ['group' => 'income', 'account_code' => '4001', 'label' => 'Fee Payment'],
            'fee_tuition' => ['group' => 'income', 'account_code' => '4011', 'label' => 'Tuition Fee Income'],
            'fee_exam' => ['group' => 'income', 'account_code' => '4012', 'label' => 'Exam Fee Income'],
            'fee_admission' => ['group' => 'income', 'account_code' => '4013', 'label' => 'Admission Fee Income'],
            'fee_custom' => ['group' => 'income', 'account_code' => '4014', 'label' => 'Custom Fee Income'],
            'fee_lab' => ['group' => 'income', 'account_code' => '4014', 'label' => 'Lab Fee Income'],
            'fee_transport' => ['group' => 'income', 'account_code' => '4002', 'label' => 'Transport Fee Income'],
            'fee_library_fine' => ['group' => 'income', 'account_code' => '4005', 'label' => 'Library Fine Income'],
            'fee_residential' => ['group' => 'income', 'account_code' => '4041', 'label' => 'Residential (Hostel Room) Fee'],
            'fee_meal' => ['group' => 'income', 'account_code' => '4042', 'label' => 'Meal Fee Income'],

            // Deposit / Asset accounts by payment method
            'asset_cash' => ['group' => 'asset', 'account_code' => '1111', 'label' => 'Cash in Hand'],
            'asset_bank' => ['group' => 'asset', 'account_code' => '1121', 'label' => 'Bank Account'],
            'asset_mobile_bkash' => ['group' => 'asset', 'account_code' => '1131', 'label' => 'bKash Account'],
            'asset_mobile_nagad' => ['group' => 'asset', 'account_code' => '1132', 'label' => 'Nagad Account'],
            'asset_mobile_rocket' => ['group' => 'asset', 'account_code' => '1133', 'label' => 'Rocket Account'],
            'tds_receivable' => ['group' => 'asset', 'account_code' => '1145', 'label' => 'TDS Receivable'],

            // Transport
            'transport_student_fee' => ['group' => 'income', 'account_code' => '4021', 'label' => 'Student Transport Fee Income'],
            'transport_charter' => ['group' => 'income', 'account_code' => '4022', 'label' => 'Charter Trip Income'],
            'transport_rent' => ['group' => 'income', 'account_code' => '4023', 'label' => 'Vehicle Rent Income'],

            // Canteen
            'canteen_sale' => ['group' => 'income', 'account_code' => '4031', 'label' => 'Canteen Counter Sales Income'],
            'canteen_wallet_recharge_commission' => ['group' => 'income', 'account_code' => '4032', 'label' => 'Wallet Recharge Commission'],
            'canteen_vendor_rent' => ['group' => 'income', 'account_code' => '4033', 'label' => 'Vendor Rent Income'],
            'canteen_revenue_share' => ['group' => 'income', 'account_code' => '4034', 'label' => 'Revenue Sharing Income'],
            'canteen_wallet_liability' => ['group' => 'liability', 'account_code' => '2106', 'label' => 'Canteen Wallet Liability'],

            // Hostel
            'hostel_room_rent' => ['group' => 'income', 'account_code' => '4041', 'label' => 'Hostel Room Rent Income'],
            'hostel_meal' => ['group' => 'income', 'account_code' => '4042', 'label' => 'Hostel Meal Income'],
            'hostel_utility' => ['group' => 'income', 'account_code' => '4043', 'label' => 'Hostel Utility Income'],
            'hostel_damage_recovery' => ['group' => 'income', 'account_code' => '4044', 'label' => 'Damage Recovery Income'],
            'hostel_security_deposit' => ['group' => 'liability', 'account_code' => '2105', 'label' => 'Security Deposit Payable'],

            // Donation / Grant / Other Income
            'donation' => ['group' => 'income', 'account_code' => '4008', 'label' => 'Donation Income'],
            'government_grant' => ['group' => 'income', 'account_code' => '4009', 'label' => 'Government Grant'],
            'bank_interest' => ['group' => 'income', 'account_code' => '4010', 'label' => 'Bank Interest Income'],
            'event_income' => ['group' => 'income', 'account_code' => '4050', 'label' => 'Event Income'],
            'other_income' => ['group' => 'income', 'account_code' => '4090', 'label' => 'Other Income'],
            'restricted_fund_scholarship' => ['group' => 'equity', 'account_code' => '3104', 'label' => 'Restricted Fund (Scholarship)'],
            'restricted_fund_infrastructure' => ['group' => 'equity', 'account_code' => '3105', 'label' => 'Restricted Fund (Infrastructure)'],
            'restricted_fund_custom' => ['group' => 'equity', 'account_code' => '3106', 'label' => 'Restricted Fund (Other)'],

            // Salary / Expense (used by later phases too)
            'salary_payment' => ['group' => 'expense', 'account_code' => '5001', 'label' => 'Salary & Allowance'],
            'salary_payable' => ['group' => 'liability', 'account_code' => '2102', 'label' => 'Salary Payable'],
            'vendor_payable' => ['group' => 'liability', 'account_code' => '2101', 'label' => 'Accounts Payable (Vendor)'],
            'utility_expense' => ['group' => 'expense', 'account_code' => '5002', 'label' => 'Utility Expense'],
            'rent_expense' => ['group' => 'expense', 'account_code' => '5003', 'label' => 'Rent Expense'],
            'maintenance_expense' => ['group' => 'expense', 'account_code' => '5004', 'label' => 'Maintenance & Repair'],
            'academic_expense' => ['group' => 'expense', 'account_code' => '5005', 'label' => 'Academic Expense'],
            'administrative_expense' => ['group' => 'expense', 'account_code' => '5006', 'label' => 'Administrative Expense'],
            'depreciation_expense' => ['group' => 'expense', 'account_code' => '5010', 'label' => 'Depreciation Expense'],
            'bank_charge' => ['group' => 'expense', 'account_code' => '5015', 'label' => 'Bank Charge'],
            'tax_payable' => ['group' => 'liability', 'account_code' => '2103', 'label' => 'Tax Payable (TDS, VAT)'],
            'fee_advance' => ['group' => 'liability', 'account_code' => '2104', 'label' => 'Student Fee Advance'],
            'retained_surplus' => ['group' => 'equity', 'account_code' => '3102', 'label' => 'Retained Surplus'],
            'opening_capital' => ['group' => 'equity', 'account_code' => '3101', 'label' => 'Opening Capital/Fund'],

            // Expense Management (Phase 2 — salary, utility, maintenance, petty cash)
            'pf_contribution_expense' => ['group' => 'expense', 'account_code' => '5017', 'label' => 'Provident Fund Contribution'],
            'pf_payable' => ['group' => 'liability', 'account_code' => '2203', 'label' => 'Provident Fund Payable'],
            'other_payable' => ['group' => 'liability', 'account_code' => '2109', 'label' => 'Other Payable'],
            'petty_cash' => ['group' => 'asset', 'account_code' => '1112', 'label' => 'Petty Cash Fund'],
            'legal_expense' => ['group' => 'expense', 'account_code' => '5016', 'label' => 'Legal & Professional Fee'],
            'utility_electricity' => ['group' => 'expense', 'account_code' => '5021', 'label' => 'Electricity Bill'],
            'utility_water' => ['group' => 'expense', 'account_code' => '5022', 'label' => 'Water Bill'],
            'utility_gas' => ['group' => 'expense', 'account_code' => '5023', 'label' => 'Gas Bill'],
            'utility_internet' => ['group' => 'expense', 'account_code' => '5024', 'label' => 'Internet Bill'],
            'utility_phone' => ['group' => 'expense', 'account_code' => '5025', 'label' => 'Phone Bill'],
            'maintenance_building' => ['group' => 'expense', 'account_code' => '5041', 'label' => 'Building Maintenance'],
            'maintenance_equipment' => ['group' => 'expense', 'account_code' => '5042', 'label' => 'Equipment Repair'],
            'maintenance_vehicle' => ['group' => 'expense', 'account_code' => '5043', 'label' => 'Vehicle Maintenance'],
            'maintenance_it' => ['group' => 'expense', 'account_code' => '5044', 'label' => 'Computer & IT Maintenance'],
            'maintenance_furniture' => ['group' => 'expense', 'account_code' => '5045', 'label' => 'Furniture Repair'],
            'maintenance_plumbing_electrical' => ['group' => 'expense', 'account_code' => '5046', 'label' => 'Plumbing & Electrical'],
            'salary_teaching' => ['group' => 'expense', 'account_code' => '5011', 'label' => 'Teaching Staff Salary'],
            'salary_non_teaching' => ['group' => 'expense', 'account_code' => '5012', 'label' => 'Non-Teaching Staff Salary'],
            'salary_part_time' => ['group' => 'expense', 'account_code' => '5013', 'label' => 'Part-time Salary'],
            'salary_contract' => ['group' => 'expense', 'account_code' => '5014', 'label' => 'Contract Staff Payment'],

            // Bank / Cashbook (Phase 3)
            'miscellaneous_expense' => ['group' => 'expense', 'account_code' => '5019', 'label' => 'Miscellaneous Expense'],

            // Final Accounts / Fixed Assets (Phase 4)
            'income_summary' => ['group' => 'equity', 'account_code' => '3199', 'label' => 'Income Summary'],
            'gain_on_disposal' => ['group' => 'income', 'account_code' => '4095', 'label' => 'Gain on Disposal of Fixed Assets'],
            'loss_on_disposal' => ['group' => 'expense', 'account_code' => '5095', 'label' => 'Loss on Disposal of Fixed Assets'],
            'accumulated_depreciation' => ['group' => 'asset', 'account_code' => '1290', 'label' => 'Accumulated Depreciation'],
            'fixed_asset_cost' => ['group' => 'asset', 'account_code' => '1200', 'label' => 'Fixed Assets - Cost'],
            'donation_expense' => ['group' => 'expense', 'account_code' => '5096', 'label' => 'Donation Expense (Asset Donation)'],
        ];
    }

    public function settingsFor(string $tenantId): AccountingSetting
    {
        $setting = AccountingSetting::forTenant($tenantId);
        $ranges = is_array($setting->code_ranges) ? $setting->code_ranges : [];
        if (empty($ranges)) {
            $setting->code_ranges = AccountingSetting::DEFAULT_CODE_RANGES;
            $setting->save();
        }

        return $setting;
    }

    /**
     * @return array<string, array{start: int, end: int}>
     */
    public function codeRanges(string $tenantId): array
    {
        $setting = $this->settingsFor($tenantId);
        $ranges = AccountingSetting::DEFAULT_CODE_RANGES;
        foreach ($ranges as $group => $default) {
            if (isset($setting->code_ranges[$group]['start'], $setting->code_ranges[$group]['end'])) {
                $ranges[$group] = [
                    'start' => (int) $setting->code_ranges[$group]['start'],
                    'end' => (int) $setting->code_ranges[$group]['end'],
                ];
            }
        }

        return $ranges;
    }

    /**
     * @param  array<string, array{start: int|string, end: int|string}>  $ranges
     */
    public function updateCodeRanges(string $tenantId, array $ranges, ?string $userId = null): AccountingSetting
    {
        $normalized = [];
        foreach (Account::GROUPS as $group) {
            if (! isset($ranges[$group]['start'], $ranges[$group]['end'])) {
                throw ValidationException::withMessages(['code_ranges' => "Code range for {$group} is required."]);
            }
            $start = (int) $ranges[$group]['start'];
            $end = (int) $ranges[$group]['end'];
            if ($start < 1000 || $end > 9999 || $start >= $end) {
                throw ValidationException::withMessages([
                    'code_ranges' => "Code range for {$group} must be 4-digit with start < end (between 1000 and 9999).",
                ]);
            }
            $normalized[$group] = ['start' => $start, 'end' => $end];
        }

        // Ranges must not overlap each other
        $all = array_values($normalized);
        usort($all, fn ($a, $b) => $a['start'] <=> $b['start']);
        for ($i = 1; $i < count($all); $i++) {
            if ($all[$i]['start'] <= $all[$i - 1]['end']) {
                throw ValidationException::withMessages(['code_ranges' => 'Account code ranges must not overlap.']);
            }
        }

        $setting = $this->settingsFor($tenantId);
        $setting->update([
            'code_ranges' => $normalized,
            'updated_by' => $userId,
        ]);

        // Warn when existing accounts fall outside the newly configured ranges
        $outside = Account::where('tenant_id', $tenantId)
            ->get(['id', 'code', 'account_group'])
            ->filter(fn (Account $a) => ! $this->isCodeInRange((string) $a->code, $a->account_group, $normalized))
            ->count();
        if ($outside > 0) {
            $this->alert(
                $tenantId,
                'code_range_mismatch',
                "{$outside} existing account(s) fall outside the updated code ranges.",
                AccountingAlert::SEVERITY_WARNING,
                ['outside_count' => $outside]
            );
        }

        return $setting->fresh();
    }

    /**
     * Idempotently seed the default chart of accounts and default mappings for a tenant.
     *
     * @return array{accounts_created: int, mappings_created: int}
     */
    public function ensureDefaults(string $tenantId): array
    {
        $this->settingsFor($tenantId);

        $accounts = Account::where('tenant_id', $tenantId)->get();
        /** @var array<string, Account> $byCode */
        $byCode = [];
        foreach ($accounts as $account) {
            $byCode[(string) $account->code] = $account;
        }

        $accountsCreated = 0;

        foreach ($this->defaultChart() as $row) {
            [$code, $nameEn, $group, $parentCode, $category, $subCategory, $type] = $row;
            if (isset($byCode[$code])) {
                continue;
            }

            $parent = $parentCode ? ($byCode[$parentCode] ?? null) : null;
            $account = Account::create([
                'tenant_id' => $tenantId,
                'parent_id' => $parent?->id,
                'code' => $code,
                'name_bn' => null,
                'name_en' => $nameEn,
                'account_group' => $group,
                'account_category' => $category,
                'sub_category' => $subCategory,
                'level' => $parent ? $parent->level + 1 : 1,
                'account_type' => $type ?? Account::defaultTypeForGroup($group),
                'description' => null,
                'tags' => null,
                'status' => Account::STATUS_ACTIVE,
                'opening_balance' => 0,
                'is_demo' => false,
                'created_by' => null,
            ]);
            $byCode[$code] = $account;
            $accountsCreated++;
        }

        $existingMappingKeys = AccountMapping::where('tenant_id', $tenantId)
            ->pluck('mapping_key')
            ->all();
        $existingMappingKeys = array_flip($existingMappingKeys);

        $mappingsCreated = 0;
        foreach ($this->defaultMappings() as $key => $def) {
            if (isset($existingMappingKeys[$key])) {
                continue;
            }
            $account = $byCode[$def['account_code']] ?? null;
            if (! $account || $account->account_group !== $def['group']) {
                continue;
            }
            AccountMapping::create([
                'tenant_id' => $tenantId,
                'mapping_key' => $key,
                'label' => $def['label'],
                'account_id' => $account->id,
                'description' => null,
            ]);
            $mappingsCreated++;
        }

        return [
            'accounts_created' => $accountsCreated,
            'mappings_created' => $mappingsCreated,
        ];
    }

    /**
     * @param  array<string, array{start: int, end: int}>  $ranges
     */
    public function isCodeInRange(string $code, string $group, array $ranges): bool
    {
        if (! isset($ranges[$group])) {
            return false;
        }
        if (! preg_match('/^\d{4,5}$/', $code)) {
            return false;
        }
        $normalized = (int) substr($code, 0, 4);

        return $normalized >= $ranges[$group]['start'] && $normalized <= $ranges[$group]['end'];
    }

    public function nextCode(string $tenantId, string $group, ?Account $parent = null): string
    {
        if (! in_array($group, Account::GROUPS, true)) {
            throw ValidationException::withMessages(['account_group' => 'Invalid account group.']);
        }
        $ranges = $this->codeRanges($tenantId);
        $existing = Account::where('tenant_id', $tenantId)->pluck('code')->map(fn ($c) => (string) $c)->flip()->all();

        if (! $parent) {
            $candidate = (int) $ranges[$group]['start'];
            $step = 10;
        } else {
            $base = (int) $parent->code;
            if ($parent->level === 1) {
                $candidate = $base + 100;
                $step = 100;
            } elseif ($parent->level === 2) {
                $candidate = $base + 10;
                $step = 10;
            } elseif ($parent->level === 3) {
                $candidate = $base + 1;
                $step = 1;
            } else {
                $candidate = ($base * 10) + 1;
                $step = 1;
            }
        }

        for ($i = 0; $i < 9000; $i++) {
            $code = (string) $candidate;
            if (! isset($existing[$code]) && $this->isCodeInRange($code, $group, $ranges)) {
                return $code;
            }
            $candidate += $step;
        }

        throw ValidationException::withMessages([
            'code' => 'No available account code in the configured range. Please enter a code manually.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createAccount(string $tenantId, array $data, ?string $userId = null): Account
    {
        $this->ensureDefaults($tenantId);

        $group = (string) ($data['account_group'] ?? '');
        if (! in_array($group, Account::GROUPS, true)) {
            throw ValidationException::withMessages(['account_group' => 'Account group must be asset, liability, equity, income or expense.']);
        }

        $parent = null;
        if (! empty($data['parent_id'])) {
            $parent = Account::where('tenant_id', $tenantId)->where('id', $data['parent_id'])->first();
            if (! $parent) {
                throw ValidationException::withMessages(['parent_id' => 'Parent account not found.']);
            }
            if ($parent->account_group !== $group) {
                throw ValidationException::withMessages(['parent_id' => 'Parent account must belong to the same account group.']);
            }
            if ($parent->level >= 5) {
                throw ValidationException::withMessages(['parent_id' => 'Maximum 5 hierarchy levels are allowed.']);
            }
        }

        $level = $parent ? $parent->level + 1 : 1;
        $ranges = $this->codeRanges($tenantId);
        $code = trim((string) ($data['code'] ?? ''));
        if ($code === '') {
            $code = $this->nextCode($tenantId, $group, $parent);
        } else {
            if (! $this->isCodeInRange($code, $group, $ranges)) {
                throw ValidationException::withMessages([
                    'code' => "Account code must be within {$ranges[$group]['start']}-{$ranges[$group]['end']} for {$group} accounts (4 or 5 digits).",
                ]);
            }
            if (Account::where('tenant_id', $tenantId)->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => 'Account code already exists.']);
            }
        }

        $type = (string) ($data['account_type'] ?? Account::defaultTypeForGroup($group));
        if (! in_array($type, Account::TYPES, true)) {
            throw ValidationException::withMessages(['account_type' => 'Account type must be debit_normal or credit_normal.']);
        }

        $status = (string) ($data['status'] ?? Account::STATUS_ACTIVE);
        if (! in_array($status, Account::STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'Status must be active or inactive.']);
        }

        $tags = $data['tags'] ?? null;
        if (is_array($tags)) {
            $tags = array_values(array_filter(array_map(fn ($t) => trim((string) $t), $tags), fn ($t) => $t !== ''));
            $tags = $tags ?: null;
        } else {
            $tags = null;
        }

        return Account::create([
            'tenant_id' => $tenantId,
            'parent_id' => $parent?->id,
            'code' => $code,
            'name_bn' => $data['name_bn'] ?? null,
            'name_en' => $data['name_en'],
            'account_group' => $group,
            'account_category' => $data['account_category'] ?? null,
            'sub_category' => $data['sub_category'] ?? null,
            'level' => $level,
            'account_type' => $type,
            'description' => $data['description'] ?? null,
            'tags' => $tags,
            'status' => $status,
            'opening_balance' => round((float) ($data['opening_balance'] ?? 0), 2),
            'is_demo' => false,
            'created_by' => $userId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateAccount(Account $account, array $data): Account
    {
        if (isset($data['account_group']) && $data['account_group'] !== $account->account_group) {
            throw ValidationException::withMessages(['account_group' => 'Account group cannot be changed after creation.']);
        }

        $ranges = $this->codeRanges($account->tenant_id);

        if (array_key_exists('code', $data) && $data['code'] !== null && trim((string) $data['code']) !== '') {
            $newCode = trim((string) $data['code']);
            if ($newCode !== (string) $account->code) {
                if (! $this->isCodeInRange($newCode, $account->account_group, $ranges)) {
                    throw ValidationException::withMessages([
                        'code' => "Account code must be within {$ranges[$account->account_group]['start']}-{$ranges[$account->account_group]['end']} for {$account->account_group} accounts.",
                    ]);
                }
                if (Account::where('tenant_id', $account->tenant_id)->where('code', $newCode)->where('id', '!=', $account->id)->exists()) {
                    throw ValidationException::withMessages(['code' => 'Account code already exists.']);
                }
                $account->code = $newCode;
            }
        }

        if (array_key_exists('parent_id', $data)) {
            $newParentId = $data['parent_id'] ?: null;
            if ($newParentId !== $account->parent_id) {
                $newParent = null;
                if ($newParentId) {
                    if ($newParentId === $account->id) {
                        throw ValidationException::withMessages(['parent_id' => 'An account cannot be its own parent.']);
                    }
                    $newParent = Account::where('tenant_id', $account->tenant_id)->where('id', $newParentId)->first();
                    if (! $newParent) {
                        throw ValidationException::withMessages(['parent_id' => 'Parent account not found.']);
                    }
                    if ($newParent->account_group !== $account->account_group) {
                        throw ValidationException::withMessages(['parent_id' => 'Parent account must belong to the same account group.']);
                    }
                    $cursor = $newParent;
                    while ($cursor) {
                        if ($cursor->id === $account->id) {
                            throw ValidationException::withMessages(['parent_id' => 'Cannot move account under one of its own descendants.']);
                        }
                        $cursor = $cursor->parent;
                    }
                }
                $newLevel = $newParent ? $newParent->level + 1 : 1;
                $height = $this->subtreeHeight($account); // number of levels including self
                if (($newLevel + $height - 1) > 5) {
                    throw ValidationException::withMessages(['parent_id' => 'Maximum 5 hierarchy levels are allowed.']);
                }
                $delta = $newLevel - $account->level;
                $account->parent_id = $newParent?->id;
                $account->level = $newLevel;
                $account->save();
                if ($delta !== 0) {
                    $this->shiftDescendantLevels($account, $delta);
                }
            }
        }

        if (array_key_exists('account_type', $data) && $data['account_type'] !== null) {
            if (! in_array($data['account_type'], Account::TYPES, true)) {
                throw ValidationException::withMessages(['account_type' => 'Account type must be debit_normal or credit_normal.']);
            }
            $account->account_type = $data['account_type'];
        }

        if (array_key_exists('status', $data) && $data['status'] !== null) {
            if (! in_array($data['status'], Account::STATUSES, true)) {
                throw ValidationException::withMessages(['status' => 'Status must be active or inactive.']);
            }
            $account->status = $data['status'];
        }

        foreach (['name_bn', 'name_en', 'account_category', 'sub_category', 'description'] as $field) {
            if (array_key_exists($field, $data)) {
                $account->{$field} = $data[$field];
            }
        }

        if (array_key_exists('opening_balance', $data) && $data['opening_balance'] !== null) {
            $account->opening_balance = round((float) $data['opening_balance'], 2);
        }

        if (array_key_exists('tags', $data)) {
            $tags = $data['tags'];
            if (is_array($tags)) {
                $tags = array_values(array_filter(array_map(fn ($t) => trim((string) $t), $tags), fn ($t) => $t !== ''));
                $account->tags = $tags ?: null;
            } else {
                $account->tags = null;
            }
        }

        $account->save();

        return $account->fresh(['parent', 'children']);
    }

    public function deleteAccount(Account $account): void
    {
        if ($account->voucherEntries()->exists()) {
            throw ValidationException::withMessages(['account' => 'Account cannot be deleted because it has transactions. Use merge or mark it inactive instead.']);
        }
        if ($account->children()->exists()) {
            throw ValidationException::withMessages(['account' => 'Account cannot be deleted because it has sub-accounts.']);
        }
        if ($account->mappings()->exists()
            || $account->incomeCategories()->exists()
            || $account->restrictedFunds()->exists()
            || $account->recurringIncomes()->exists()
            || $account->incomeEntries()->exists()
            || AccountingIncomeEntry::where('tenant_id', $account->tenant_id)
                ->where(fn ($q) => $q->where('received_in_account_id', $account->id)
                    ->orWhere('tds_account_id', $account->id)
                    ->orWhere('bank_account_id', $account->id))
                ->exists()) {
            throw ValidationException::withMessages(['account' => 'Account cannot be deleted because it is used by mappings or income records.']);
        }

        $account->delete();
    }

    public function mergeAccount(Account $source, Account $target): Account
    {
        if ($source->id === $target->id) {
            throw ValidationException::withMessages(['target_account_id' => 'Source and target account must be different.']);
        }
        if ($source->tenant_id !== $target->tenant_id) {
            throw ValidationException::withMessages(['target_account_id' => 'Target account must belong to the same tenant.']);
        }
        if ($source->account_group !== $target->account_group) {
            throw ValidationException::withMessages(['target_account_id' => 'Accounts can only be merged within the same account group.']);
        }
        if ($target->status !== Account::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['target_account_id' => 'Target account must be active.']);
        }
        if ($source->merged_into_id) {
            throw ValidationException::withMessages(['account' => 'This account has already been merged.']);
        }

        DB::transaction(function () use ($source, $target) {
            $tenantId = $source->tenant_id;

            AccountingVoucherEntry::where('tenant_id', $tenantId)
                ->where('account_id', $source->id)
                ->update(['account_id' => $target->id]);

            AccountMapping::where('tenant_id', $tenantId)
                ->where('account_id', $source->id)
                ->update(['account_id' => $target->id]);

            AccountingIncomeCategory::where('tenant_id', $tenantId)
                ->where('account_id', $source->id)
                ->update(['account_id' => $target->id]);

            AccountingRestrictedFund::where('tenant_id', $tenantId)
                ->where('account_id', $source->id)
                ->update(['account_id' => $target->id]);

            AccountingRecurringIncome::where('tenant_id', $tenantId)
                ->where('income_account_id', $source->id)
                ->update(['income_account_id' => $target->id]);

            AccountingIncomeEntry::where('tenant_id', $tenantId)
                ->where('income_account_id', $source->id)
                ->update(['income_account_id' => $target->id]);
            AccountingIncomeEntry::where('tenant_id', $tenantId)
                ->where('received_in_account_id', $source->id)
                ->update(['received_in_account_id' => $target->id]);
            AccountingIncomeEntry::where('tenant_id', $tenantId)
                ->where('tds_account_id', $source->id)
                ->update(['tds_account_id' => $target->id]);
            AccountingIncomeEntry::where('tenant_id', $tenantId)
                ->where('bank_account_id', $source->id)
                ->update(['bank_account_id' => $target->id]);

            // Move sub-accounts under the target account and fix their levels
            $children = Account::where('tenant_id', $tenantId)->where('parent_id', $source->id)->get();
            foreach ($children as $child) {
                $newLevel = $target->level + 1;
                if ($newLevel > 5) {
                    throw ValidationException::withMessages(['target_account_id' => 'Merging would exceed the maximum 5 hierarchy levels.']);
                }
                $delta = $newLevel - $child->level;
                $child->parent_id = $target->id;
                $child->level = $newLevel;
                $child->save();
                if ($delta !== 0) {
                    $this->shiftDescendantLevels($child, $delta);
                }
            }

            $target->opening_balance = round((float) $target->opening_balance + (float) $source->opening_balance, 2);
            $target->save();

            $source->opening_balance = 0;
            $source->status = Account::STATUS_INACTIVE;
            $source->merged_into_id = $target->id;
            $source->save();
        });

        return $source->fresh(['mergedInto']);
    }

    public function updateMapping(string $tenantId, string $mappingKey, string $accountId): AccountMapping
    {
        $this->ensureDefaults($tenantId);

        $definitions = $this->defaultMappings();
        if (! isset($definitions[$mappingKey])) {
            throw ValidationException::withMessages(['mapping_key' => 'Unknown account mapping key.']);
        }
        $definition = $definitions[$mappingKey];

        $account = Account::where('tenant_id', $tenantId)->where('id', $accountId)->first();
        if (! $account) {
            throw ValidationException::withMessages(['account_id' => 'Account not found.']);
        }

        if ($account->status !== Account::STATUS_ACTIVE) {
            $message = "Invalid mapping for {$definition['label']}: selected account {$account->code} - {$account->name_en} is inactive.";
            $this->alert($tenantId, 'mapping_invalid', $message, AccountingAlert::SEVERITY_WARNING, [
                'mapping_key' => $mappingKey,
                'account_id' => $account->id,
            ]);
            throw ValidationException::withMessages(['account_id' => $message]);
        }

        if ($account->account_group !== $definition['group']) {
            $message = "Invalid mapping for {$definition['label']}: expected a {$definition['group']} account but {$account->name_en} is {$account->account_group}.";
            $this->alert($tenantId, 'mapping_invalid', $message, AccountingAlert::SEVERITY_WARNING, [
                'mapping_key' => $mappingKey,
                'account_id' => $account->id,
                'expected_group' => $definition['group'],
                'actual_group' => $account->account_group,
            ]);
            throw ValidationException::withMessages(['account_id' => $message]);
        }

        $mapping = AccountMapping::updateOrCreate(
            ['tenant_id' => $tenantId, 'mapping_key' => $mappingKey],
            [
                'label' => $definition['label'],
                'account_id' => $account->id,
            ]
        );

        return $mapping->fresh(['account']);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listMappings(string $tenantId): array
    {
        $this->ensureDefaults($tenantId);
        $definitions = $this->defaultMappings();
        $mappings = AccountMapping::where('tenant_id', $tenantId)->with(['account'])->get()->keyBy('mapping_key');
        $out = [];
        foreach ($definitions as $key => $def) {
            $mapping = $mappings->get($key);
            $out[] = [
                'mapping_key' => $key,
                'label' => $def['label'],
                'expected_group' => $def['group'],
                'account_id' => $mapping?->account_id,
                'account' => $mapping?->account ? [
                    'id' => $mapping->account->id,
                    'code' => $mapping->account->code,
                    'name_en' => $mapping->account->name_en,
                    'account_group' => $mapping->account->account_group,
                    'status' => $mapping->account->status,
                ] : null,
                'is_valid' => $mapping?->account
                    && $mapping->account->account_group === $def['group']
                    && $mapping->account->status === Account::STATUS_ACTIVE,
            ];
        }

        return $out;
    }

    public function alert(string $tenantId, string $type, string $message, string $severity = AccountingAlert::SEVERITY_WARNING, array $context = []): AccountingAlert
    {
        if (! in_array($severity, AccountingAlert::SEVERITIES, true)) {
            $severity = AccountingAlert::SEVERITY_WARNING;
        }

        return AccountingAlert::create([
            'tenant_id' => $tenantId,
            'alert_type' => $type,
            'severity' => $severity,
            'message' => $message,
            'context' => $context ?: null,
            'is_read' => false,
        ]);
    }

    private function subtreeHeight(Account $account): int
    {
        $children = Account::where('tenant_id', $account->tenant_id)->where('parent_id', $account->id)->get();
        if ($children->isEmpty()) {
            return 1;
        }
        $max = 0;
        foreach ($children as $child) {
            $max = max($max, $this->subtreeHeight($child));
        }

        return $max + 1;
    }

    private function shiftDescendantLevels(Account $account, int $delta): void
    {
        $children = Account::where('tenant_id', $account->tenant_id)->where('parent_id', $account->id)->get();
        foreach ($children as $child) {
            $child->level = max(1, min(5, $child->level + $delta));
            $child->save();
            $this->shiftDescendantLevels($child, $delta);
        }
    }
}
