<?php

namespace Database\Seeders;

use App\Models\NotificationTemplate;
use App\Models\Permission;
use Illuminate\Database\Seeder;

/**
 * Module 26 (System Settings) platform-level defaults:
 * - Settings permission keys (fresh install — req/01.sql চালালে already seeded)
 * - Default notification templates (tenant_id = NULL → সব tenant এর fallback)
 */
class SettingsSeeder extends Seeder
{
    public function run(): void
    {
        // ── Settings permissions (idempotent) ───────────────────────────
        $permissions = [
            ['settings', 'view', 'all', 'settings.view', 'View School Settings', 'Settings'],
            ['settings', 'edit', 'all', 'settings.edit', 'Edit School Settings', 'Settings'],
            ['settings', 'roles', 'all', 'settings.roles', 'Manage Roles & Permissions', 'Settings'],
            ['settings', 'audit', 'all', 'settings.audit', 'View Audit Logs', 'Settings'],
            ['settings', 'backup', 'all', 'settings.backup', 'Manage Backups', 'Settings'],
            ['settings', 'security', 'all', 'settings.security', 'Manage Security Settings', 'Settings'],
        ];

        foreach ($permissions as [$module, $action, $scope, $key, $label, $group]) {
            Permission::firstOrCreate(
                ['key' => $key],
                compact('module', 'action', 'scope', 'key', 'label') + [
                    'group_name' => $group,
                    'status' => 'active',
                ]
            );
        }

        // ── Default notification templates (requirements এর exact text) ──
        // Doc 18 (Certificate Management 3): shared variable superset for certificate notification templates
        $certificateVariables = [
            'message', 'school_name', 'date', 'time', 'subject', 'action', 'status', 'status_label',
            'certificate_type', 'certificate_type_code', 'certificate_number', 'recipient_name',
            'student_name', 'student_code', 'class_name', 'section_name', 'issue_date', 'authority_name',
            'issued_by', 'request_number', 'purpose', 'fee_amount', 'payment_status_label',
            'estimated_delivery_date', 'batch_number', 'batch_title', 'total_items', 'issued_items',
            'pending_approval_items', 'scheduled_items', 'failed_items', 'reason', 'rejection_reason',
            'approver_role', 'approver_roles', 'comments', 'distribution_type', 'delivered_count',
            'failed_count',
            'expiry_date', 'verification_method', 'verification_result', 'verification_result_label',
            'verification_url', 'verifier_ip', 'verifier_location', 'verifier_device', 'verifier_browser',
            'attempt_count', 'report_reason', 'report_reason_label', 'report_description',
            'reporter_name', 'reporter_email', 'reporter_phone', 'location', 'alert_title',
            'alert_message', 'revocation_certificate_number', 'revocation_date',
            'reinstatement_reason', 'revoked_by',
        ];

        // Doc 19 (Alumni Management Phase 1): shared variable superset for alumni notification templates
        $alumniVariables = [
            'message', 'school_name', 'date', 'time', 'subject', 'alumni_name', 'alumni_id',
            'school_student_id', 'batch_name', 'batch_year', 'graduation_year', 'source',
            'profile_completion_percent', 'profile_completion_label', 'missing_fields',
            'channel', 'target', 'verification_url', 'otp_code', 'expiry_minutes', 'expiry_date',
            'campaign_title', 'campaign_year', 'target_count', 'sent_count', 'failed_count',
            'skipped_count', 'verified_count', 'communication_type', 'recipient_count',
            'status_label',
            // Module 19 Phase 2: Alumni Portal
            'activation_url', 'activation_code', 'reset_url', 'login_time', 'login_ip',
            'device', 'login_method', 'suspicious_reason', 'provider', 'requester_name',
            'connection_message', 'sender_name', 'message_preview', 'thread_title',
            'event_title', 'event_type', 'event_date', 'event_time', 'event_venue',
            'rsvp_deadline', 'rsvp_status', 'rsvp_note', 'badge_name', 'badge_description',
            'privacy_label', 'account_status', 'reason', 'profile_url', 'share_url',
            // Module 19 Phase 3: Alumni Donation Management
            'donation_number', 'donation_receipt_number', 'receipt_number', 'donation_amount',
            'donation_campaign', 'donation_payment_method', 'donation_transaction_id',
            'donation_date', 'donation_message', 'donation_verify_url', 'donor_name',
            'receipt_url', 'milestone_percent', 'milestone_title', 'campaign_url',
            'raised_amount', 'target_amount', 'donor_count',
            // Module 19 Phase 4: Alumni Engagement
            'newsletter_title', 'newsletter_summary', 'newsletter_frequency', 'newsletter_url',
            'newsletter_edition', 'reunion_title', 'reunion_type', 'reunion_date', 'reunion_time',
            'reunion_venue', 'reunion_registration_number', 'reunion_fee', 'mentor_name',
            'mentee_name', 'mentorship_type', 'mentorship_status', 'mentor_status', 'review_note',
            'story_title', 'story_status', 'story_url',
        ];

        // Doc 20 (Asset Management Phase 2): shared variable superset for asset allocation notification templates
        $assetAllocationVariables = [
            'message', 'school_name', 'date', 'asset_name', 'asset_code', 'allocation_type',
            'location_or_person', 'allocation_date', 'expected_return_date', 'purpose',
            'condition_at_allocation', 'acknowledgement_reminder_count',
        ];

        // Doc 20 (Asset Management Phase 3): shared variable superset for asset maintenance notification templates
        $assetMaintenanceVariables = [
            'message', 'school_name', 'date', 'time', 'subject', 'asset_name', 'asset_code',
            'schedule_number', 'task_name', 'due_date', 'priority', 'frequency', 'work_order_number',
            'assigned_to', 'assignment_type', 'assignment_type_label', 'request_number', 'issue_type',
            'issue_type_label', 'issue_description', 'urgency_level', 'urgency_label', 'status',
            'status_label', 'previous_status', 'previous_status_label', 'comment', 'asset_location',
            'requester_name', 'request_date', 'sla_hours', 'sla_due_at', 'estimate_number',
            'estimated_total', 'actual_total', 'required_approval_level',
        ];

        $assetDisposalVariables = [
            'message', 'school_name', 'date', 'time', 'subject', 'asset_name', 'asset_code',
            'disposal_number', 'disposal_type', 'disposal_type_label', 'disposal_method',
            'disposal_date', 'current_book_value', 'estimated_value', 'approval_level',
            'submitted_by', 'decision', 'comments',
        ];

        $templates = [
            [
                'event_key' => 'attendance.absent',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'প্রিয় অভিভাবক, {student_name} আজ ({date}) অনুপস্থিত। {school_name}',
                'variables' => ['student_name', 'date', 'school_name'],
            ],
            [
                'event_key' => 'attendance.absent',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'উপস্থিতি সতর্কতা',
                'body_template' => 'উপস্থিতি সতর্কতা: {student_name} অনুপস্থিত',
                'variables' => ['student_name'],
            ],
            [
                'event_key' => 'attendance.absent',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'উপস্থিতি সতর্কতা — {student_name}',
                'body_template' => "প্রিয় অভিভাবক,\n\nআপনার সন্তান {student_name} ({class} - {section}, রোল {roll}) আজ ({date}) স্কুলে অনুপস্থিত।\n\nশুভেচ্ছান্তে\n{school_name}\n{principal_name}",
                'variables' => ['student_name', 'class', 'section', 'roll', 'date', 'school_name', 'principal_name'],
            ],
            [
                'event_key' => 'fee.reminder',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} এর {month} মাসের ফি ৳{amount} বাকি। Due: {due_date}। Pay: {link}',
                'variables' => ['student_name', 'month', 'amount', 'due_date', 'link'],
            ],
            [
                'event_key' => 'fee.reminder',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'ফি পরিশোধের অনুরোধ',
                'body_template' => '{student_name} এর {month} মাসের ফি ৳{amount} বাকি। Due: {due_date}',
                'variables' => ['student_name', 'month', 'amount', 'due_date'],
            ],
            [
                'event_key' => 'fee.payment.received',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} এর ফি ৳{amount} গৃহীত হয়েছে। Receipt: {receipt_no}। {school_name}',
                'variables' => ['student_name', 'amount', 'receipt_no', 'school_name'],
            ],
            [
                'event_key' => 'result.published',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} এর {exam_name} ফলাফল: GPA {gpa}। App এ দেখুন।',
                'variables' => ['student_name', 'exam_name', 'gpa'],
            ],
            [
                'event_key' => 'result.published',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'ফলাফল প্রকাশিত',
                'body_template' => '{student_name} এর {exam_name} ফলাফল প্রকাশিত — GPA {gpa}',
                'variables' => ['student_name', 'exam_name', 'gpa'],
            ],
            [
                'event_key' => 'emergency.alert',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'জরুরি: {emergency_type} - {school_name}। {instructions}',
                'variables' => ['emergency_type', 'school_name', 'instructions'],
            ],
            [
                'event_key' => 'emergency.alert',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'জরুরি সতর্কতা',
                'body_template' => 'জরুরি: {emergency_type} - {school_name}। {instructions}',
                'variables' => ['emergency_type', 'school_name', 'instructions'],
            ],
            [
                'event_key' => 'exam.reminder',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{exam_name} পরীক্ষা {date} তারিখে {time} এ। {student_name} কে প্রস্তুত থাকতে বলুন। {school_name}',
                'variables' => ['exam_name', 'date', 'time', 'student_name', 'school_name'],
            ],
            [
                'event_key' => 'fee.bill.generated',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'আপনার সন্তান {student_name} এর {month} মাসের ফি বিল: ৳{amount}. Due Date: {due_date}.',
                'variables' => ['student_name', 'month', 'amount', 'due_date'],
            ],
            [
                'event_key' => 'fee.bill.generated',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'ফি বিল জারি',
                'body_template' => '{student_name} এর {month} মাসের ফি বিল ৳{amount}। Due: {due_date}',
                'variables' => ['student_name', 'month', 'amount', 'due_date'],
            ],
            [
                'event_key' => 'attendance.regularized',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'উপস্থিতি আবেদন অনুমোদিত',
                'body_template' => '{student_name} এর {attendance_date} তারিখের উপস্থিতি আবেদন অনুমোদিত হয়েছে।',
                'variables' => ['student_name', 'attendance_date'],
            ],
            [
                'event_key' => 'transport.assigned',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} কে {route_name} এ যুক্ত করা হয়েছে। Stop: {stop_name}, Pickup: {pickup_time}। {school_name}',
                'variables' => ['student_name', 'route_name', 'stop_name', 'pickup_time', 'school_name'],
            ],
            [
                'event_key' => 'transport.assigned',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'ট্রান্সপোর্ট অ্যাসাইনমেন্ট',
                'body_template' => '{student_name} — {route_name}, Stop: {stop_name}, Pickup: {pickup_time}',
                'variables' => ['student_name', 'route_name', 'stop_name', 'pickup_time'],
            ],
            [
                'event_key' => 'bus.alert',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} এর {route_name} এ seat available হয়েছে। {school_name}',
                'variables' => ['student_name', 'route_name', 'school_name'],
            ],
            [
                'event_key' => 'transport.document.expiring',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'সতর্কতা: {vehicle_name} ({registration_number}) এর {document_type} {days_left} দিনের মধ্যে expire হবে ({expiry_date})।',
                'variables' => ['vehicle_name', 'registration_number', 'document_type', 'days_left', 'expiry_date'],
            ],
            [
                'event_key' => 'transport.document.expiring',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'যানবাহনের কাগজপত্র expire হচ্ছে — {vehicle_name}',
                'body_template' => "সতর্কতা,\n\n{vehicle_name} ({registration_number}) এর {document_type} {expiry_date} তারিখে expire হবে (বাকি {days_left} দিন)।\n\nযাচাই করে নবায়ন সম্পন্ন করুন।",
                'variables' => ['vehicle_name', 'registration_number', 'document_type', 'days_left', 'expiry_date'],
            ],
            [
                'event_key' => 'transport.license.expiring',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'সতর্কতা: ড্রাইভার {driver_name} এর লাইসেন্স ({license_number}) {days_left} দিনের মধ্যে expire হবে ({expiry_date})।',
                'variables' => ['driver_name', 'license_number', 'days_left', 'expiry_date'],
            ],
            [
                'event_key' => 'transport.license.expiring',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'ড্রাইভার লাইসেন্স expire হচ্ছে — {driver_name}',
                'body_template' => "সতর্কতা,\n\nড্রাইভার {driver_name} এর লাইসেন্স {license_number} ({license_type}) {expiry_date} তারিখে expire হবে (বাকি {days_left} দিন)।\n\nExpired লাইসেন্সে ড্রাইভারকে assign করা যাবে না।",
                'variables' => ['driver_name', 'license_number', 'license_type', 'days_left', 'expiry_date'],
            ],
            [
                'event_key' => 'transport.medical.expiring',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'সতর্কতা: ড্রাইভার {driver_name} এর মেডিকেল ফিটনেস সার্টিফিকেট {expiry_date} তারিখে expire হবে।',
                'variables' => ['driver_name', 'expiry_date'],
            ],
            [
                'event_key' => 'transport.boarding',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'আপনার সন্তান {student_name} বাসে উঠেছে। {time}',
                'variables' => ['student_name', 'time'],
            ],
            [
                'event_key' => 'transport.boarding',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'বাসে উঠেছে',
                'body_template' => 'আপনার সন্তান {student_name} বাসে উঠেছে। {time}',
                'variables' => ['student_name', 'time'],
            ],
            [
                'event_key' => 'transport.dropping',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'আপনার সন্তান {student_name} {stop_name} এ নেমেছে। {time}',
                'variables' => ['student_name', 'stop_name', 'time'],
            ],
            [
                'event_key' => 'transport.dropping',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'নির্ধারিত stop এ নেমেছে',
                'body_template' => 'আপনার সন্তান {student_name} {stop_name} এ নেমেছে। {time}',
                'variables' => ['student_name', 'stop_name', 'time'],
            ],
            [
                'event_key' => 'transport.student.absent',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'আপনার সন্তান {student_name} আজ বাসে উঠেনি ({route_name})। কারণ: {reason}',
                'variables' => ['student_name', 'route_name', 'reason'],
            ],
            [
                'event_key' => 'transport.trip.delay',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{route_name} এর বাস {delay_minutes} মিনিট দেরিতে আসছে। কারণ: {reason}। আনুমানিক সময়: {eta_minutes} মিনিট।',
                'variables' => ['route_name', 'delay_minutes', 'reason', 'eta_minutes'],
            ],
            [
                'event_key' => 'transport.trip.cancelled',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'সতর্কতা: {date} তারিখে {route_name} এর বাস চলবে না। কারণ: {reason}। {suggestion}',
                'variables' => ['date', 'route_name', 'reason', 'suggestion'],
            ],
            [
                'event_key' => 'transport.trip.cancelled',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'বাস বাতিল',
                'body_template' => '{date} তারিখে {route_name} এর বাস বাতিল। কারণ: {reason}',
                'variables' => ['date', 'route_name', 'reason'],
            ],
            [
                'event_key' => 'transport.bus.approaching',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'বাস কাছে আসছে',
                'body_template' => '{route_name} এর বাস আপনার stop ({stop_name}) এর কাছে আসছে — প্রায় {eta_minutes} মিনিট।',
                'variables' => ['route_name', 'stop_name', 'eta_minutes'],
            ],
            [
                'event_key' => 'transport.trip.started',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'Trip শুরু: {route_name} ({vehicle_name}) — {start_time}। Trip ID: {trip_code}',
                'variables' => ['route_name', 'vehicle_name', 'start_time', 'trip_code'],
            ],
            [
                'event_key' => 'transport.driver.absent',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'ড্রাইভার {driver_name} আজ ({date}) {shift} shift এ অনুপস্থিত। বিকল্প ব্যবস্থা নিন।',
                'variables' => ['driver_name', 'date', 'shift'],
            ],
            [
                'event_key' => 'transport.fuel.anomaly',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Fuel anomaly — {vehicle_name}',
                'body_template' => "সতর্কতা,\n\n{vehicle_name} ({registration_number}) এ fuel efficiency অস্বাভাবিক কম: {mileage_kmpl} km/L (expected: {expected_kmpl} km/L)।\n\nঅস্বাভাবিক বেশি fuel use — possible theft বা maintenance দরকার। অনুগ্রহ করে যাচাই করুন।",
                'variables' => ['vehicle_name', 'registration_number', 'mileage_kmpl', 'expected_kmpl'],
            ],
            [
                'event_key' => 'transport.maintenance.due',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'Maintenance {status}: {vehicle_name} ({registration_number}) এর {maintenance_type} — due {due_date} ({days_left} দিন বাকি)।',
                'variables' => ['status', 'vehicle_name', 'registration_number', 'maintenance_type', 'due_date', 'days_left'],
            ],
            [
                'event_key' => 'transport.rent.overdue',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'Rent overdue: {renter_name} এর invoice {invoice_number} (৳{amount}) {due_date} তারিখে due ছিল — এখনো পরিশোধ হয়নি।',
                'variables' => ['renter_name', 'invoice_number', 'amount', 'due_date'],
            ],
            [
                'event_key' => 'hostel.attendance.absent',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'আপনার সন্তান {student_name} আজ {roll_call_type} {roll_call_time} এর Roll Call এ অনুপস্থিত। যোগাযোগ করুন: {warden_name} ({warden_phone})',
                'variables' => ['student_name', 'roll_call_type', 'roll_call_time', 'warden_name', 'warden_phone'],
            ],
            [
                'event_key' => 'hostel.attendance.absent',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'হোস্টেল Roll Call সতর্কতা',
                'body_template' => '{student_name} রোল কলে অনুপস্থিত — যোগাযোগ করুন: {warden_name}',
                'variables' => ['student_name', 'warden_name'],
            ],
            [
                'event_key' => 'hostel.application.submitted',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'নতুন হোস্টেল সিট আবেদন',
                'body_template' => '{student_name} হোস্টেল সিটের জন্য আবেদন করেছেন। আবেদন নম্বর: {application_number}।',
                'variables' => ['student_name', 'application_number'],
            ],
            [
                'event_key' => 'hostel.allocation.assigned',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} কে {building_name} এ Room {room_number}, Bed {bed_number} বরাদ্দ হয়েছে। Check-in: {check_in_date}। মাসিক ফি: ৳{monthly_fee}।',
                'variables' => ['student_name', 'building_name', 'room_number', 'bed_number', 'check_in_date', 'monthly_fee'],
            ],
            [
                'event_key' => 'hostel.allocation.assigned',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'হোস্টেল রুম বরাদ্দ',
                'body_template' => '{student_name} — {building_name}, Room {room_number}, Bed {bed_number}',
                'variables' => ['student_name', 'building_name', 'room_number', 'bed_number'],
            ],
            [
                'event_key' => 'hostel.outpass.requested',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} হোস্টেল Out Pass চাইছে — গন্তব্য: {destination}, বাইরে: {out_time}, ফিরবে: {return_time}। App এ অনুমোদন করুন।',
                'variables' => ['student_name', 'destination', 'out_time', 'return_time'],
            ],
            [
                'event_key' => 'hostel.outpass.approved',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'Out Pass অনুমোদিত। {student_name} — {destination}। ফেরার সময়: {return_time}। Pass ID: {pass_code}',
                'variables' => ['student_name', 'destination', 'return_time', 'pass_code'],
            ],
            [
                'event_key' => 'hostel.outpass.returned',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'আপনার সন্তান {student_name} হোস্টেলে ফিরে এসেছে। {return_time} {late_note}',
                'variables' => ['student_name', 'return_time', 'late_note'],
            ],
            [
                'event_key' => 'hostel.outpass.overdue',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'সতর্কতা: {student_name} এখনো ফিরেনি (নির্ধারিত সময়: {expected_return}, {minutes_late} মিনিট দেরি)। Pass: {pass_code}',
                'variables' => ['student_name', 'expected_return', 'minutes_late', 'pass_code'],
            ],
            [
                'event_key' => 'hostel.violation.recorded',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} এর বিরুদ্ধে হোস্টেল নিয়ম ভঙ্গের রিপোর্ট ({rule}, severity: {severity}) — {date}।',
                'variables' => ['student_name', 'rule', 'severity', 'date'],
            ],
            [
                'event_key' => 'hostel.warning.issued',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} কে হোস্টেলে {warning_type} warning দেওয়া হয়েছে (মোট warning: {warning_count})। {escalation}',
                'variables' => ['student_name', 'warning_type', 'warning_count', 'escalation'],
            ],
            [
                'event_key' => 'hostel.repair.resolved',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'মেরামত সম্পন্ন',
                'body_template' => 'Room {room_number} এর মেরামত সম্পন্ন হয়েছে ({tracking_number}) — confirm করুন।',
                'variables' => ['room_number', 'tracking_number'],
            ],
            [
                // Doc 10 (Canteen §1): "Menu Publish হলে … Notification পাঠানো যাবে"
                'event_key' => 'canteen.menu.published',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'আজকের ক্যান্টিন মেনু',
                'body_template' => '{menu_date} এর মেনু প্রকাশিত হয়েছে। App এ দেখুন।{special_offer_line}',
                'variables' => ['menu_date', 'special_offer_line'],
            ],
            [
                // Doc 10 (Canteen §1): "Weekly Plan Publish হলে Parent App এ দেখাবে / Plan এ পরিবর্তন হলে Notification যাবে"
                'event_key' => 'canteen.mealplan.published',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'সাপ্তাহিক মিল প্ল্যান',
                'body_template' => '{plan_type} সাপ্তাহিক মিল প্ল্যান ({plan_name}, {week_start} থেকে) প্রকাশিত হয়েছে। Parent App এ দেখুন।',
                'variables' => ['plan_type', 'plan_name', 'week_start'],
            ],
            [
                // Doc 10 (Canteen §2): "Recharge হলে সাথে সাথে Student ও Parent কে Notification"
                'event_key' => 'canteen.wallet.recharged',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} এর wallet এ ৳{amount} recharge হয়েছে। বর্তমান Balance: ৳{balance}।',
                'variables' => ['student_name', 'amount', 'balance'],
            ],
            [
                'event_key' => 'canteen.wallet.recharged',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Wallet Recharge',
                'body_template' => '{student_name}: ৳{amount} recharge হয়েছে। Balance: ৳{balance}',
                'variables' => ['student_name', 'amount', 'balance'],
            ],
            [
                // Doc 10 (Canteen §2): "Auto Recharge হলে Notification যাবে"
                'event_key' => 'canteen.wallet.auto_recharged',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} এর wallet balance কম থাকায় ৳{amount} auto recharge হয়েছে। Balance: ৳{balance}।',
                'variables' => ['student_name', 'amount', 'balance'],
            ],
            [
                'event_key' => 'canteen.wallet.auto_recharged',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Auto Recharge',
                'body_template' => '{student_name}: ৳{amount} auto recharge হয়েছে। Balance: ৳{balance}',
                'variables' => ['student_name', 'amount', 'balance'],
            ],
            [
                // Doc 10 (Canteen §2): Low Balance Alert — Parent SMS / App Push / Student App Notification
                'event_key' => 'canteen.wallet.low_balance',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} এর Canteen Wallet balance কমে গেছে (৳{balance})। Recharge করুন।',
                'variables' => ['student_name', 'balance', 'threshold'],
            ],
            [
                'event_key' => 'canteen.wallet.low_balance',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Wallet Balance কম',
                'body_template' => '{student_name} এর balance ৳{balance} — ৳{threshold} এর নিচে। Recharge করুন।',
                'variables' => ['student_name', 'balance', 'threshold'],
            ],
            [
                // Doc 10 (Canteen §2): "Zero Balance হলে Special Alert" + block message
                'event_key' => 'canteen.wallet.zero_balance',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} এর Canteen Wallet Balance শেষ। অভিভাবককে জানান।',
                'variables' => ['student_name', 'balance', 'threshold'],
            ],
            [
                'event_key' => 'canteen.wallet.zero_balance',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Wallet Balance শেষ',
                'body_template' => '{student_name} এর Wallet Balance শেষ। অভিভাবককে জানান।',
                'variables' => ['student_name', 'balance', 'threshold'],
            ],
            [
                // Doc 10 (Canteen §3) — exact text: "৳[Amount] Canteen এ খরচ হয়েছে। বাকি Balance: ৳[Balance]"
                'event_key' => 'canteen.pos.purchase',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Canteen Purchase',
                'body_template' => '৳{amount} Canteen এ খরচ হয়েছে। বাকি Balance: ৳{balance}',
                'variables' => ['amount', 'balance'],
            ],
            [
                // Doc 10 (Canteen §2): "Refund হলে ... Notification যাবে"
                'event_key' => 'canteen.wallet.refunded',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Wallet Refund',
                'body_template' => '{student_name} এর wallet থেকে ৳{amount} refund হয়েছে ({method})।',
                'variables' => ['student_name', 'amount', 'method'],
            ],
            [
                // Doc 10 (Canteen §4): Expiry Alert ৭/৩/০ দিন
                'event_key' => 'canteen.stock.expiring',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Stock Expiry Alert',
                'body_template' => '{material_name} (batch {batch_number}) {expiry_date} তারিখে expire হবে ({alert_level})।',
                'variables' => ['material_name', 'batch_number', 'expiry_date', 'days_left', 'alert_level'],
            ],
            [
                'event_key' => 'canteen.stock.expiring',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Canteen Stock Expiry Alert — {material_name}',
                'body_template' => '{material_name} (batch {batch_number}) {expiry_date} তারিখে expire হবে। বাকি দিন: {days_left}। Alert level: {alert_level}।',
                'variables' => ['material_name', 'batch_number', 'expiry_date', 'days_left', 'alert_level'],
            ],
            [
                // Doc 10 (Canteen §4): Low Stock Alert
                'event_key' => 'canteen.stock.low',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Low Stock Alert',
                'body_template' => '{material_name} stock কমে গেছে: {current_stock} (min: {min_level})। {alert_level}।',
                'variables' => ['material_name', 'current_stock', 'min_level', 'days_left', 'alert_level'],
            ],
            [
                'event_key' => 'canteen.stock.low',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Canteen Low Stock — {material_name}',
                'body_template' => '{material_name} এর stock {current_stock}, reorder level {min_level}। বাকি আছে আনুমানিক {days_left} দিন। {alert_level}।',
                'variables' => ['material_name', 'current_stock', 'min_level', 'days_left', 'alert_level'],
            ],
            [
                // Doc 10 (Canteen §4): "High Variance Alert যাবে"
                'event_key' => 'canteen.stock.variance',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'High Variance Alert',
                'body_template' => '{material_name} এর usage variance {variance_percent}% (৳{variance_cost}) — কারণ document করুন।',
                'variables' => ['material_name', 'variance_percent', 'variance_cost'],
            ],
            [
                'event_key' => 'canteen.stock.variance',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Canteen High Variance — {material_name}',
                'body_template' => '{material_name} এর theoretical vs actual usage variance {variance_percent}% (৳{variance_cost})। কারণ document করুন।',
                'variables' => ['material_name', 'variance_percent', 'variance_cost'],
            ],
            [
                // Doc 10 (Canteen §5): "Contract Expiry এর ৩০ দিন আগে Alert"
                'event_key' => 'canteen.vendor.contract.expiring',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Vendor Contract Expiring',
                'body_template' => '{vendor_name} এর contract {expiry_date} তারিখে শেষ হবে ({days_left} দিন বাকি)। {renewal_option}।',
                'variables' => ['vendor_name', 'expiry_date', 'days_left', 'renewal_option'],
            ],
            [
                'event_key' => 'canteen.vendor.contract.expiring',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Canteen Vendor Contract Expiry — {vendor_name}',
                'body_template' => '{vendor_name} এর contract {expiry_date} তারিখে শেষ হবে। বাকি {days_left} দিন। {renewal_option}। Renewal negotiation শুরু করুন।',
                'variables' => ['vendor_name', 'expiry_date', 'days_left', 'renewal_option'],
            ],
            [
                // Doc 10 (Canteen §5): "Overdue Rent Alert যাবে"
                'event_key' => 'canteen.vendor.rent.overdue',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Vendor Rent Overdue',
                'body_template' => '{vendor_name} এর rent ৳{amount} overdue (due: {due_date})।',
                'variables' => ['vendor_name', 'amount', 'due_date'],
            ],
            [
                'event_key' => 'canteen.vendor.rent.overdue',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Canteen Vendor Rent Overdue — {vendor_name}',
                'body_template' => '{vendor_name} এর rent invoice ৳{amount} overdue হয়েছে (due date: {due_date})। সাথে late penalty apply হয়েছে।',
                'variables' => ['vendor_name', 'amount', 'due_date'],
            ],
            [
                // Doc 10 (Canteen §5): "Score কম হলে Warning দেওয়া হবে"
                'event_key' => 'canteen.vendor.hygiene.warning',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Hygiene Inspection Warning',
                'body_template' => '{vendor_name} এর hygiene score {score} (pass: {min_score}) — warning issued।',
                'variables' => ['vendor_name', 'score', 'min_score'],
            ],
            [
                'event_key' => 'canteen.vendor.hygiene.warning',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Canteen Hygiene Inspection Failed — {vendor_name}',
                'body_template' => '{vendor_name} এর hygiene inspection score {score}, minimum {min_score} এর কম। Warning দেওয়া হয়েছে। Repeated failure হলে contract termination review লাগবে।',
                'variables' => ['vendor_name', 'score', 'min_score'],
            ],
            [
                // Doc 10 (Canteen §5): "Repeat Complaint → Contract Review Trigger"
                'event_key' => 'canteen.vendor.complaint.repeat',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Repeat Complaint — Contract Review',
                'body_template' => '{vendor_name} এর বিরুদ্ধে repeat complaint ({complaint_type}, মোট {repeat_count} বার) — contract review দরকার।',
                'variables' => ['vendor_name', 'complaint_type', 'repeat_count'],
            ],
            [
                'event_key' => 'canteen.vendor.complaint.repeat',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Canteen Repeat Complaint — {vendor_name}',
                'body_template' => '{vendor_name} এর বিরুদ্ধে repeat complaint: {complaint_type} (মোট {repeat_count} বার)। Contract review trigger হয়েছে।',
                'variables' => ['vendor_name', 'complaint_type', 'repeat_count'],
            ],
            [
                // Doc 10 (Canteen §6): "Miss করলে Student কে Notification"
                'event_key' => 'canteen.meal.missed',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Meal Missed',
                'body_template' => '{student_name} আজ {meal_type} খায়নি ({meal_date})।',
                'variables' => ['student_name', 'meal_type', 'meal_date'],
            ],
            [
                // Doc 10 (Canteen §6): "Consecutive Meal Miss → Warden কে Notification + Health Check Suggestion"
                'event_key' => 'canteen.meal.consecutive_missed',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} টানা {consecutive_count} বার {meal_type} miss করেছে। Health Check করানোর পরামর্শ।',
                'variables' => ['student_name', 'meal_type', 'consecutive_count'],
            ],
            [
                'event_key' => 'canteen.meal.consecutive_missed',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Consecutive Meal Miss',
                'body_template' => '{student_name}: টানা {consecutive_count} বার {meal_type} miss — Warden যাচাই করুন, Health Check Suggestion।',
                'variables' => ['student_name', 'meal_type', 'consecutive_count'],
            ],
            [
                // Doc 10 (Canteen §6): "Special Meal Miss হলে Alert"
                'event_key' => 'canteen.meal.special_missed',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'Special diet student {student_name} আজ {meal_type} miss করেছে ({meal_date}) — খোঁজ নিন।',
                'variables' => ['student_name', 'meal_type', 'meal_date'],
            ],
            [
                'event_key' => 'canteen.meal.special_missed',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Special Diet Meal Missed',
                'body_template' => '{student_name} (special diet) আজকের {meal_type} miss করেছে ({meal_date})।',
                'variables' => ['student_name', 'meal_type', 'meal_date'],
            ],
            [
                // Doc 11 (Library): "Due Date Reminder — Due Date এর ৩ দিন আগে, ১ দিন আগে ও Due Date-এ Reminder"
                'event_key' => 'library.due',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name}, "{book_title}" বইটি ফেরত দেওয়ার তারিখ {due_date}। সময়মতো ফেরত দিন।',
                'variables' => ['student_name', 'book_title', 'due_date'],
            ],
            [
                'event_key' => 'library.due',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Book Due Reminder',
                'body_template' => '"{book_title}" ফেরত দেওয়ার তারিখ {due_date}। অনুগ্রহ করে সময়মতো ফেরত দিন।',
                'variables' => ['student_name', 'book_title', 'due_date'],
            ],
            [
                // Doc 11 (Library): Digital queue — seat available হলে notification
                'event_key' => 'library.digital.available',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{member_name}, "{resource_title}" এখন পড়ার জন্য উপলব্ধ। {expires_at} এর মধ্যে গ্রহণ করুন।',
                'variables' => ['member_name', 'resource_title', 'expires_at'],
            ],
            [
                'event_key' => 'library.digital.available',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Digital Resource Available',
                'body_template' => '"{resource_title}" এখন পড়ার জন্য উপলব্ধ। {expires_at} এর মধ্যে গ্রহণ করুন।',
                'variables' => ['member_name', 'resource_title', 'expires_at'],
            ],
            [
                // Doc 11 (Library): Reservation expiry reminder
                'event_key' => 'library.reservation.expiry',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{member_name}, "{resource_title}" এর রিজার্ভেশন {expires_at} এ শেষ হবে। দ্রুত গ্রহণ করুন।',
                'variables' => ['member_name', 'resource_title', 'expires_at'],
            ],
            [
                'event_key' => 'library.reservation.expiry',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Reservation Expiry Reminder',
                'body_template' => '"{resource_title}" এর রিজার্ভেশন {expires_at} এ শেষ হবে। দ্রুত গ্রহণ করুন।',
                'variables' => ['member_name', 'resource_title', 'expires_at'],
            ],
            [
                // Doc 11 (Library): Issue confirmation — "বই Issue হয়েছে: [Title]. Return করুন: [Date] এর মধ্যে।"
                'event_key' => 'library.book.issued',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name}, "{book_title}" ইস্যু হয়েছে। {due_date} এর মধ্যে ফেরত দিন।',
                'variables' => ['student_name', 'book_title', 'due_date'],
            ],
            [
                'event_key' => 'library.book.issued',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Book Issued',
                'body_template' => '"{book_title}" (Accession: {accession_number}) ইস্যু হয়েছে। ফেরত দেওয়ার তারিখ: {due_date}। জরিমানা: {fine_per_day} টাকা/দিন।',
                'variables' => ['student_name', 'book_title', 'issue_date', 'due_date', 'accession_number', 'fine_per_day'],
            ],
            [
                // Doc 11 (Library): Renewal confirmation
                'event_key' => 'library.book.renewed',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name}, "{book_title}" রিনিউ হয়েছে। নতুন ফেরত তারিখ: {due_date}।',
                'variables' => ['student_name', 'book_title', 'due_date'],
            ],
            [
                'event_key' => 'library.book.renewed',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Book Renewed',
                'body_template' => '"{book_title}" রিনিউ করা হয়েছে। নতুন ফেরত তারিখ: {due_date}।',
                'variables' => ['student_name', 'book_title', 'due_date'],
            ],
            [
                // Doc 11 (Library): Reserved book available — "আপনার Reserved বই [Title] পাওয়া যাচ্ছে। [X] দিনের মধ্যে নিন।"
                'event_key' => 'library.reservation.available',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{member_name}, আপনার Reserved বই "{book_title}" পাওয়া যাচ্ছে। {expires_at} এর মধ্যে সংগ্রহ করুন।',
                'variables' => ['member_name', 'book_title', 'expires_at'],
            ],
            [
                'event_key' => 'library.reservation.available',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Reserved Book Available',
                'body_template' => 'আপনার Reserved বই "{book_title}" পাওয়া যাচ্ছে। {expires_at} এর মধ্যে সংগ্রহ করুন।',
                'variables' => ['member_name', 'book_title', 'expires_at'],
            ],
            [
                // Doc 11 (Library): Reservation confirmation — queue position + estimated available date
                'event_key' => 'library.reservation.confirmed',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{member_name}, "{book_title}" রিজার্ভেশন নিশ্চিত হয়েছে। আপনার Queue Position: {queue_position}। আনুমানিক পাওয়ার তারিখ: {estimated_available_date}।',
                'variables' => ['member_name', 'book_title', 'queue_position', 'estimated_available_date'],
            ],
            [
                'event_key' => 'library.reservation.confirmed',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Reservation Confirmed',
                'body_template' => '"{book_title}" বইটির জন্য আপনার Reservation নিশ্চিত হয়েছে। Queue Position: {queue_position}। আনুমানিক পাওয়ার তারিখ: {estimated_available_date}। কপি পাওয়া গেলে জানিয়ে দেওয়া হবে।',
                'variables' => ['member_name', 'book_title', 'queue_position', 'estimated_available_date'],
            ],
            [
                // Doc 11 (Library): Daily overdue notification (max 7 days)
                'event_key' => 'library.overdue',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name}, "{book_title}" বইটি {overdue_days} দিন Overdue। জরিমানা: {fine_amount} টাকা। দ্রুত ফেরত দিন।',
                'variables' => ['student_name', 'book_title', 'due_date', 'overdue_days', 'fine_amount'],
            ],
            [
                'event_key' => 'library.overdue',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Book Overdue',
                'body_template' => '"{book_title}" বইটি {overdue_days} দিন Overdue। জরিমানা: {fine_amount} টাকা। দ্রুত ফেরত দিন।',
                'variables' => ['student_name', 'book_title', 'due_date', 'overdue_days', 'fine_amount'],
            ],
            [
                // Doc 11 (Library): 7 days overdue — Admin Alert
                'event_key' => 'library.overdue.admin',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Overdue Book Alert (7 Days)',
                'body_template' => 'সদস্য {member_name} ({member_id}) এর "{book_title}" বইটি {overdue_days} দিন Overdue। জরিমানা: {fine_amount} টাকা।',
                'variables' => ['member_name', 'member_id', 'book_title', 'due_date', 'overdue_days', 'fine_amount', 'accession_number'],
            ],
            [
                'event_key' => 'library.overdue.admin',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Library Overdue Book Alert (7 Days)',
                'body_template' => 'সদস্য {member_name} ({member_id}) এর "{book_title}" (Accession: {accession_number}) বইটি {overdue_days} দিন Overdue। জরিমানা: {fine_amount} টাকা।',
                'variables' => ['member_name', 'member_id', 'book_title', 'due_date', 'overdue_days', 'fine_amount', 'accession_number'],
            ],
            [
                // Doc 11 (Library): 14 days overdue — Parent notification (student)
                'event_key' => 'library.overdue.parent',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{student_name} এর "{book_title}" বইটি {overdue_days} দিন Overdue। জরিমানা: {fine_amount} টাকা। অনুগ্রহ করে দ্রুত ফেরত দিন।',
                'variables' => ['student_name', 'book_title', 'due_date', 'overdue_days', 'fine_amount'],
            ],
            [
                'event_key' => 'library.overdue.parent',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Overdue Book Notification',
                'body_template' => '{student_name} এর "{book_title}" বইটি {overdue_days} দিন Overdue। জরিমানা: {fine_amount} টাকা। অনুগ্রহ করে দ্রুত ফেরত দিন।',
                'variables' => ['student_name', 'book_title', 'due_date', 'overdue_days', 'fine_amount'],
            ],
            [
                // Doc 12 (Accounting & Finance §3): Expense approval flow — push notification to approver
                'event_key' => 'accounting.expense.approval_requested',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'খরচ অনুমোদনের অনুরোধ',
                'body_template' => 'নতুন {expense_type} খরচ ({expense_number}) অনুমোদনের জন্য অপেক্ষমাণ। খাত: {category}, পরিমাণ: {amount} টাকা, তারিখ: {expense_date}। অনুমোদনকারী: {approver_role}, সময়সীমা: {sla_due_at}। বিবরণ: {description}।',
                'variables' => ['expense_number', 'expense_type', 'category', 'amount', 'expense_date', 'approver_role', 'sla_due_at', 'description'],
            ],
            [
                // Doc 12 (Accounting & Finance, Bank Management): Cheque bounced notification to payer
                'event_key' => 'accounting.cheque.bounced',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'চেক বাউন্স নোটিফিকেশন',
                'body_template' => 'আপনার প্রদানকৃত চেক #{cheque_number} (পরিমাণ: {amount} টাকা) {bank_name} ব্যাংকে বাউন্স হয়েছে। কারণ: {bounce_reason}। ব্যাংক চার্জ: {bank_charge} টাকা। তারিখ: {bounce_date}।',
                'variables' => ['cheque_number', 'amount', 'payer_name', 'bank_name', 'bounce_reason', 'bank_charge', 'bounce_date'],
            ],
            [
                // Doc 12 (Accounting & Finance 9): Budget 80% warning to department head
                'event_key' => 'accounting.budget.warning',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Budget Warning (80%)',
                'body_template' => '{department} - {budget_title}: {account_name} ({account_code}) for {fiscal_year} ({month}) has reached {threshold}% warning level ({usage_percent}%). Budget {budget_amount}, Actual {actual_amount}. Please monitor spending.',
                'variables' => ['budget_title', 'department', 'account_name', 'account_code', 'fiscal_year', 'month', 'budget_amount', 'actual_amount', 'usage_percent', 'threshold', 'variance', 'message'],
            ],
            [
                // Doc 12 (Accounting & Finance 9): Budget 90% alert to department head + admin
                'event_key' => 'accounting.budget.alert',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Budget Alert (90%)',
                'body_template' => '{department} - {budget_title}: {account_name} ({account_code}) for {fiscal_year} ({month}) has reached {threshold}% alert level ({usage_percent}%). Budget {budget_amount}, Actual {actual_amount}. Keep spending under control.',
                'variables' => ['budget_title', 'department', 'account_name', 'account_code', 'fiscal_year', 'month', 'budget_amount', 'actual_amount', 'usage_percent', 'threshold', 'variance', 'message'],
            ],
            [
                'event_key' => 'accounting.budget.alert',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Budget Alert (90%) - {budget_title}',
                'body_template' => '{department} - {budget_title}: {account_name} ({account_code}) for {fiscal_year} ({month}) has reached {threshold}% alert level ({usage_percent}%). Budget {budget_amount}, Actual {actual_amount}.',
                'variables' => ['budget_title', 'department', 'account_name', 'account_code', 'fiscal_year', 'month', 'budget_amount', 'actual_amount', 'usage_percent', 'threshold', 'variance', 'message'],
            ],
            [
                // Doc 12 (Accounting & Finance 9): Budget 100%+ critical alert to admin + principal
                'event_key' => 'accounting.budget.critical',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Budget Critical Alert (100%+)',
                'body_template' => '{department} - {budget_title}: {account_name} ({account_code}) for {fiscal_year} ({month}) has exceeded {threshold}% level ({usage_percent}%). Budget {budget_amount}, Actual {actual_amount}. Immediate action required.',
                'variables' => ['budget_title', 'department', 'account_name', 'account_code', 'fiscal_year', 'month', 'budget_amount', 'actual_amount', 'usage_percent', 'threshold', 'variance', 'message'],
            ],
            [
                'event_key' => 'accounting.budget.critical',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Budget Critical Alert',
                'body_template' => '{budget_title} ({month}): {account_name} budget usage {usage_percent}% (Budget {budget_amount}, Actual {actual_amount}). Immediate action required.',
                'variables' => ['budget_title', 'department', 'account_name', 'account_code', 'fiscal_year', 'month', 'budget_amount', 'actual_amount', 'usage_percent', 'threshold', 'variance', 'message'],
            ],
            [
                'event_key' => 'accounting.budget.critical',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Budget Critical Alert (100%+) - {budget_title}',
                'body_template' => '{department} - {budget_title}: {account_name} ({account_code}) for {fiscal_year} ({month}) has exceeded {threshold}% level ({usage_percent}%). Budget {budget_amount}, Actual {actual_amount}. Immediate management action is required.',
                'variables' => ['budget_title', 'department', 'account_name', 'account_code', 'fiscal_year', 'month', 'budget_amount', 'actual_amount', 'usage_percent', 'threshold', 'variance', 'message'],
            ],
            [
                // Doc 15 (Event Management 1): Task assigned
                'event_key' => 'event.task.assigned',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'New Event Task Assigned',
                'body_template' => '{assigned_to}, a new task "{task_name}" has been assigned to you for event "{event_name}" ({event_code}). Priority: {priority}. Due: {due_date}. Estimated hours: {estimated_hours}.',
                'variables' => ['assigned_to', 'task_name', 'event_name', 'event_code', 'priority', 'due_date', 'estimated_hours', 'status', 'message'],
            ],
            [
                // Doc 15 (Event Management 1): Task updated
                'event_key' => 'event.task.updated',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Event Task Updated',
                'body_template' => '{message} Event: {event_name} ({event_code}). Task: "{task_name}". Status: {status}. Due: {due_date}.',
                'variables' => ['assigned_to', 'task_name', 'event_name', 'event_code', 'priority', 'due_date', 'estimated_hours', 'status', 'message'],
            ],
            [
                // Doc 15 (Event Management 1): Task blocked by dependency
                'event_key' => 'event.task.blocked',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Event Task Blocked',
                'body_template' => '{message} Reason: {blocked_reason}. Event: {event_name} ({event_code}). Please resolve the dependency to continue.',
                'variables' => ['assigned_to', 'task_name', 'event_name', 'event_code', 'priority', 'due_date', 'status', 'blocked_reason', 'message'],
            ],
            [
                // Doc 15 (Event Management 1): Task blocked by dependency (email)
                'event_key' => 'event.task.blocked',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Event Task Blocked - {task_name}',
                'body_template' => '{message} Reason: {blocked_reason}. Event: {event_name} ({event_code}). Please resolve the dependency to continue.',
                'variables' => ['assigned_to', 'task_name', 'event_name', 'event_code', 'priority', 'due_date', 'status', 'blocked_reason', 'message'],
            ],
            [
                // Doc 15 (Event Management 1): Task overdue reminder
                'event_key' => 'event.task.overdue',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Event Task Overdue',
                'body_template' => '{message} Task "{task_name}" ({event_name}) is overdue by {overdue_days} day(s). Due date was {due_date}.',
                'variables' => ['assigned_to', 'task_name', 'event_name', 'event_code', 'priority', 'due_date', 'overdue_days', 'status', 'message'],
            ],
            [
                // Doc 15 (Event Management 1): Task overdue reminder (sms)
                'event_key' => 'event.task.overdue',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Event Task Overdue',
                'body_template' => 'Task "{task_name}" ({event_name}) overdue by {overdue_days} day(s). Due: {due_date}. Please complete urgently.',
                'variables' => ['assigned_to', 'task_name', 'event_name', 'event_code', 'priority', 'due_date', 'overdue_days', 'status', 'message'],
            ],
            [
                // Doc 15 (Event Management 1): Task overdue reminder (email)
                'event_key' => 'event.task.overdue',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Event Task Overdue - {task_name}',
                'body_template' => '{message} Task "{task_name}" for event {event_name} ({event_code}) was due on {due_date} and is overdue by {overdue_days} day(s).',
                'variables' => ['assigned_to', 'task_name', 'event_name', 'event_code', 'priority', 'due_date', 'overdue_days', 'status', 'message'],
            ],
            [
                // Doc 15 (Event Management 1): Budget 90% over-budget warning
                'event_key' => 'event.budget.warning',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Event Budget Warning (90%)',
                'body_template' => '{message} Event: {event_name} ({event_code}). Budget: {budget_title}. Approved: {approved_amount}, Used: {used_amount}, Available: {available_amount}, Usage: {usage_percent}% (Warning threshold: {threshold}%).',
                'variables' => ['event_name', 'event_code', 'budget_title', 'approved_amount', 'used_amount', 'available_amount', 'usage_percent', 'threshold', 'message'],
            ],
            [
                // Doc 15 (Event Management 1): Budget 90% over-budget warning (email)
                'event_key' => 'event.budget.warning',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Event Budget Warning - {event_name}',
                'body_template' => '{message} Event: {event_name} ({event_code}). Budget: {budget_title}. Approved: {approved_amount}, Used: {used_amount}, Available: {available_amount}, Usage: {usage_percent}% (Warning threshold: {threshold}%). Please review expenses and approve a budget revision if needed.',
                'variables' => ['event_name', 'event_code', 'budget_title', 'approved_amount', 'used_amount', 'available_amount', 'usage_percent', 'threshold', 'message'],
            ],
            [
                // Doc 15 (Event Management 1): Checklist incomplete alert
                'event_key' => 'event.checklist.incomplete',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Event Checklist Incomplete',
                'body_template' => '{message} Event: {event_name} ({event_code}). Checklist: {checklist_title} ({checklist_type}). Completed: {completed_items}/{total_items} ({completion_percent}%). Incomplete: {incomplete_count} item(s).',
                'variables' => ['event_name', 'event_code', 'checklist_title', 'checklist_type', 'completion_percent', 'completed_items', 'total_items', 'incomplete_count', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Registration confirmed (email)
                'event_key' => 'event.registration.confirmed',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Registration Confirmed - {event_name}',
                'body_template' => 'Dear {participant_name}, your registration for {event_name} ({event_code}) is confirmed. Registration Number: {registration_number}. Event Date: {event_date}. Venue: {venue}. Entry Pass: {entry_pass}. Pass QR/Code: {entry_pass_qr}. {instructions} Cancellation Policy: {cancellation_policy}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'participant_type', 'event_date', 'venue', 'entry_pass', 'entry_pass_qr', 'instructions', 'cancellation_policy', 'payment_status', 'payment_amount', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Registration confirmed (sms)
                'event_key' => 'event.registration.confirmed',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{participant_name}, your registration for {event_name} is confirmed. Reg No: {registration_number}. Pass: {entry_pass}. Date: {event_date}. Venue: {venue}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'participant_type', 'event_date', 'venue', 'entry_pass', 'entry_pass_qr', 'instructions', 'cancellation_policy', 'payment_status', 'payment_amount', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Registration confirmed (app push)
                'event_key' => 'event.registration.confirmed',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Registration Confirmed',
                'body_template' => 'Your registration for {event_name} is confirmed. Reg No: {registration_number}. Entry Pass: {entry_pass}. Date: {event_date}. Venue: {venue}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'participant_type', 'event_date', 'venue', 'entry_pass', 'entry_pass_qr', 'instructions', 'cancellation_policy', 'payment_status', 'payment_amount', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Waiting list (sms)
                'event_key' => 'event.registration.waitlisted',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{participant_name}, {event_name} is full. You are on the waiting list (position {waiting_position}). Reg No: {registration_number}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'waiting_position', 'event_date', 'venue', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Waiting list (app push)
                'event_key' => 'event.registration.waitlisted',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Added to Waiting List',
                'body_template' => '{event_name} is full. You are on the waiting list (position {waiting_position}). Reg No: {registration_number}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'waiting_position', 'event_date', 'venue', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Waiting list seat offered (email)
                'event_key' => 'event.registration.waitlist_offered',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Seat Available - Confirm Your Registration for {event_name}',
                'body_template' => 'Dear {participant_name}, a seat is available for {event_name} ({event_code}). Please confirm your waiting list registration (Reg No: {registration_number}) before {deadline}. {message}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'deadline', 'waiting_position', 'event_date', 'venue', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Waiting list seat offered (sms)
                'event_key' => 'event.registration.waitlist_offered',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{participant_name}, a seat is available for {event_name}. Confirm Reg No {registration_number} before {deadline}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'deadline', 'waiting_position', 'event_date', 'venue', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Waiting list seat offered (app push)
                'event_key' => 'event.registration.waitlist_offered',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Waiting List Seat Available',
                'body_template' => 'A seat is available for {event_name}. Please confirm Reg No {registration_number} before {deadline}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'deadline', 'waiting_position', 'event_date', 'venue', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Registration cancelled (email)
                'event_key' => 'event.registration.cancelled',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Registration Cancelled - {event_name}',
                'body_template' => 'Dear {participant_name}, your registration {registration_number} for {event_name} ({event_code}) has been cancelled. {message}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'cancellation_policy', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Registration cancelled (sms)
                'event_key' => 'event.registration.cancelled',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'Your registration {registration_number} for {event_name} has been cancelled. {message}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'cancellation_policy', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Registration cancelled (app push)
                'event_key' => 'event.registration.cancelled',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Registration Cancelled',
                'body_template' => 'Your registration {registration_number} for {event_name} has been cancelled. {message}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'cancellation_policy', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - update (email)
                'event_key' => 'event.communication.update',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {participant_name}, {message} Event: {event_name} ({event_code}). Reg No: {registration_number}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - update (sms)
                'event_key' => 'event.communication.update',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{event_name}: {message} Reg No: {registration_number}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - update (app push)
                'event_key' => 'event.communication.update',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Event: {event_name}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - reminder (email)
                'event_key' => 'event.communication.reminder',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {participant_name}, reminder for {event_name}: {message} Event Date: {event_date}. Venue: {venue}. Reg No: {registration_number}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - reminder (sms)
                'event_key' => 'event.communication.reminder',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => 'Reminder - {event_name}: {message}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - reminder (app push)
                'event_key' => 'event.communication.reminder',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Reminder for {event_name}: {message}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - cancellation (email)
                'event_key' => 'event.communication.cancellation',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {participant_name}, {event_name} ({event_code}) cancellation notice: {message} Reg No: {registration_number}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - cancellation (sms)
                'event_key' => 'event.communication.cancellation',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{event_name} cancellation: {message}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - cancellation (app push)
                'event_key' => 'event.communication.cancellation',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{event_name} cancellation notice: {message}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - change notification (email)
                'event_key' => 'event.communication.change',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {participant_name}, there is a change for {event_name} ({event_code}): {message} Reg No: {registration_number}.',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - change notification (sms)
                'event_key' => 'event.communication.change',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{event_name} change: {message}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 2): Participant communication - change notification (app push)
                'event_key' => 'event.communication.change',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{event_name} change notice: {message}',
                'variables' => ['participant_name', 'event_name', 'event_code', 'registration_number', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Ticket purchased (email)
                'event_key' => 'event.ticket.purchased',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {buyer_name}, your payment is confirmed for {event_name} ({event_code}). Order No: {order_number}, Tickets: {ticket_count}, Total: {total_amount}, Payment: {payment_method}. Event: {event_date} at {venue}. {message}',
                'variables' => ['buyer_name', 'event_name', 'event_code', 'order_number', 'ticket_count', 'total_amount', 'payment_method', 'event_date', 'venue', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Ticket purchased (sms)
                'event_key' => 'event.ticket.purchased',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{event_name}: Order {order_number} confirmed. {ticket_count} ticket(s), {total_amount}. {event_date} at {venue}.',
                'variables' => ['buyer_name', 'event_name', 'event_code', 'order_number', 'ticket_count', 'total_amount', 'payment_method', 'event_date', 'venue', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Ticket purchased (app push)
                'event_key' => 'event.ticket.purchased',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Order: {order_number}, Total: {total_amount}.',
                'variables' => ['buyer_name', 'event_name', 'event_code', 'order_number', 'ticket_count', 'total_amount', 'payment_method', 'event_date', 'venue', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer recruitment notice (email)
                'event_key' => 'event.volunteer.recruitment_notice',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {volunteer_name}, {notice_title}: {message} Event: {event_name} ({event_code}) on {event_date}. Deadline: {deadline}. Apply here: {application_link}',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'notice_title', 'message', 'deadline', 'application_link', 'event_date', 'subject'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer recruitment notice (sms)
                'event_key' => 'event.volunteer.recruitment_notice',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{event_name}: {notice_title}. Apply by {deadline}: {application_link}',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'notice_title', 'message', 'deadline', 'application_link', 'event_date', 'subject'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer recruitment notice (app push)
                'event_key' => 'event.volunteer.recruitment_notice',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Apply by {deadline}.',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'notice_title', 'message', 'deadline', 'application_link', 'event_date', 'subject'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer application selected (email)
                'event_key' => 'event.volunteer.selected',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {volunteer_name}, {message} Event: {event_name} ({event_code}) on {event_date}. Preferred role: {role}.',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'event_date', 'role', 'waitlist_position', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer application selected (sms)
                'event_key' => 'event.volunteer.selected',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{event_name}: You are selected as a volunteer. {message}',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'event_date', 'role', 'waitlist_position', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer application selected (app push)
                'event_key' => 'event.volunteer.selected',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message}',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'event_date', 'role', 'waitlist_position', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer application rejected (email)
                'event_key' => 'event.volunteer.rejected',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {volunteer_name}, {message} Event: {event_name} ({event_code}). We thank you for your interest and encourage you to apply for future events.',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'event_date', 'role', 'waitlist_position', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer application rejected (sms)
                'event_key' => 'event.volunteer.rejected',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{event_name}: Thank you for applying. {message}',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'event_date', 'role', 'waitlist_position', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer application rejected (app push)
                'event_key' => 'event.volunteer.rejected',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message}',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'event_date', 'role', 'waitlist_position', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer application waitlisted (email)
                'event_key' => 'event.volunteer.waitlisted',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {volunteer_name}, {message} Event: {event_name} ({event_code}). Waitlist position: {waitlist_position}.',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'event_date', 'role', 'waitlist_position', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer application waitlisted (sms)
                'event_key' => 'event.volunteer.waitlisted',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{event_name}: You are on the volunteer waitlist (position {waitlist_position}).',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'event_date', 'role', 'waitlist_position', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer application waitlisted (app push)
                'event_key' => 'event.volunteer.waitlisted',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message}',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'event_date', 'role', 'waitlist_position', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer assignment (email)
                'event_key' => 'event.volunteer.assignment',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {volunteer_name}, {message} Role: {role_name}. Reporting time: {reporting_time}. Location: {location}. Supervisor: {supervisor_name} ({supervisor_contact}). Dress code: {dress_code}. Instructions: {instructions}',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'role_name', 'role_description', 'reporting_time', 'location', 'supervisor_name', 'supervisor_contact', 'dress_code', 'instructions', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer assignment (sms)
                'event_key' => 'event.volunteer.assignment',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{event_name}: Assigned as {role_name}. Report: {reporting_time} at {location}. Supervisor: {supervisor_name} {supervisor_contact}.',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'role_name', 'role_description', 'reporting_time', 'location', 'supervisor_name', 'supervisor_contact', 'dress_code', 'instructions', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer assignment (app push)
                'event_key' => 'event.volunteer.assignment',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Report at {reporting_time}, {location}.',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'role_name', 'role_description', 'reporting_time', 'location', 'supervisor_name', 'supervisor_contact', 'dress_code', 'instructions', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer briefing (email)
                'event_key' => 'event.volunteer.briefing',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {volunteer_name}, you are invited to a briefing session for {event_name} ({event_code}). Title: {briefing_title}. Role: {role}. Time: {scheduled_at}. Duration: {duration_minutes} minutes. Location: {location}. Link: {meeting_link}.',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'role', 'briefing_title', 'scheduled_at', 'duration_minutes', 'location', 'meeting_link', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer briefing (sms)
                'event_key' => 'event.volunteer.briefing',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{event_name} briefing: {briefing_title} on {scheduled_at} at {location}.',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'role', 'briefing_title', 'scheduled_at', 'duration_minutes', 'location', 'meeting_link', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer briefing (app push)
                'event_key' => 'event.volunteer.briefing',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message}',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'role', 'briefing_title', 'scheduled_at', 'duration_minutes', 'location', 'meeting_link', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer absent alert (app push)
                'event_key' => 'event.volunteer.absent_alert',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Expected at {expected_time} (grace {grace_minutes} min).',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'role_name', 'expected_time', 'grace_minutes', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer absent alert (email)
                'event_key' => 'event.volunteer.absent_alert',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Event: {event_name} ({event_code}). Role: {role_name}. Expected time: {expected_time}. Grace period: {grace_minutes} minutes. Please arrange a replacement.',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'role_name', 'expected_time', 'grace_minutes', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer certificate issued (email)
                'event_key' => 'event.volunteer.certificate',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {volunteer_name}, congratulations! {message} Certificate type: {certificate_type}. Certificate No: {certificate_number}. Verify online: {verify_url}',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'certificate_number', 'certificate_type', 'verify_url', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 3): Volunteer certificate issued (app push)
                'event_key' => 'event.volunteer.certificate',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Certificate No: {certificate_number}.',
                'variables' => ['volunteer_name', 'event_name', 'event_code', 'certificate_number', 'certificate_type', 'verify_url', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Vendor payment requested (app push)
                'event_key' => 'event.vendor_payment.requested',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Event: {event_name} ({event_code}). Vendor: {vendor_name}. Payment: {payment_number}. Amount: {invoice_amount}.',
                'variables' => ['event_name', 'event_code', 'vendor_name', 'payment_number', 'service_description', 'invoice_amount', 'payment_type', 'requested_by', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Vendor payment requested (email)
                'event_key' => 'event.vendor_payment.requested',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Event: {event_name} ({event_code}). Vendor: {vendor_name}. Service: {service_description}. Payment: {payment_number}, Type: {payment_type}, Invoice Amount: {invoice_amount}. Requested by: {requested_by}.',
                'variables' => ['event_name', 'event_code', 'vendor_name', 'payment_number', 'service_description', 'invoice_amount', 'payment_type', 'requested_by', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Vendor payment approved (app push)
                'event_key' => 'event.vendor_payment.approved',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Payment: {payment_number}, Vendor: {vendor_name}, Amount: {invoice_amount}.',
                'variables' => ['event_name', 'event_code', 'vendor_name', 'payment_number', 'invoice_amount', 'approved_by', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Vendor payment approved (email)
                'event_key' => 'event.vendor_payment.approved',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Event: {event_name} ({event_code}), Vendor: {vendor_name}, Payment: {payment_number}, Amount: {invoice_amount}, Approved by: {approved_by}.',
                'variables' => ['event_name', 'event_code', 'vendor_name', 'payment_number', 'invoice_amount', 'approved_by', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Vendor payment rejected (app push)
                'event_key' => 'event.vendor_payment.rejected',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Payment: {payment_number}, Vendor: {vendor_name}.',
                'variables' => ['event_name', 'event_code', 'vendor_name', 'payment_number', 'invoice_amount', 'rejection_reason', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Vendor payment rejected (email)
                'event_key' => 'event.vendor_payment.rejected',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Event: {event_name} ({event_code}), Vendor: {vendor_name}, Payment: {payment_number}, Amount: {invoice_amount}, Reason: {rejection_reason}.',
                'variables' => ['event_name', 'event_code', 'vendor_name', 'payment_number', 'invoice_amount', 'rejection_reason', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Vendor payment paid (email)
                'event_key' => 'event.vendor_payment.paid',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Event: {event_name} ({event_code}), Vendor: {vendor_name}, Payment: {payment_number}, Receipt: {receipt_number}, Invoice: {invoice_number}, Amount: {invoice_amount}, Method: {payment_method}, Paid at: {paid_at}.',
                'variables' => ['event_name', 'event_code', 'vendor_name', 'payment_number', 'receipt_number', 'invoice_number', 'invoice_amount', 'payment_method', 'paid_at', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Vendor payment paid (app push)
                'event_key' => 'event.vendor_payment.paid',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Receipt: {receipt_number}, Amount: {invoice_amount}.',
                'variables' => ['event_name', 'event_code', 'vendor_name', 'payment_number', 'receipt_number', 'invoice_number', 'invoice_amount', 'payment_method', 'paid_at', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Feedback form link (email)
                'event_key' => 'event.feedback.link',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {recipient_name}, {message} Event: {event_name} ({event_code}) on {event_date}. Feedback link: {feedback_url}',
                'variables' => ['name', 'recipient_name', 'event_name', 'event_code', 'event_date', 'feedback_url', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Feedback form link (sms)
                'event_key' => 'event.feedback.link',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{event_name}: {message} {feedback_url}',
                'variables' => ['name', 'recipient_name', 'event_name', 'event_code', 'event_date', 'feedback_url', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Feedback form link (app push)
                'event_key' => 'event.feedback.link',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Event: {event_name}.',
                'variables' => ['name', 'recipient_name', 'event_name', 'event_code', 'event_date', 'feedback_url', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Feedback reminder (email)
                'event_key' => 'event.feedback.reminder',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'Dear {recipient_name}, {message} Event: {event_name} ({event_code}). Link: {feedback_url}',
                'variables' => ['name', 'recipient_name', 'event_name', 'event_code', 'event_date', 'feedback_url', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Feedback reminder (sms)
                'event_key' => 'event.feedback.reminder',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{event_name} feedback reminder: {feedback_url}',
                'variables' => ['name', 'recipient_name', 'event_name', 'event_code', 'event_date', 'feedback_url', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Report shared (email)
                'event_key' => 'event.report.shared',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Event: {event_name} ({event_code}). Report: {report_title} ({report_number}). Shared by: {shared_by}.',
                'variables' => ['event_name', 'event_code', 'report_title', 'report_number', 'shared_by', 'subject', 'message'],
            ],
            [
                // Doc 15 (Event Management 4): Report shared (app push)
                'event_key' => 'event.report.shared',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Report: {report_number}.',
                'variables' => ['event_name', 'event_code', 'report_title', 'report_number', 'shared_by', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Student entry (sms)
                'event_key' => 'security.student.entry',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'প্রিয় {guardian_name}, আপনার সন্তান {student_name} ({class}) আজ {time} তে স্কুলে প্রবেশ করেছে।',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'time', 'date', 'school_name', 'guardian_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Student entry (app push)
                'event_key' => 'security.student.entry',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{student_name} স্কুলে প্রবেশ করেছে',
                'body_template' => '{message} Student: {student_name} ({student_code}), Class: {class} - {section}, Time: {time}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'time', 'date', 'school_name', 'guardian_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Student late entry (sms)
                'event_key' => 'security.student.late_entry',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => 'আপনার সন্তান {student_name} আজ {time} তে স্কুলে এসেছে।',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'time', 'date', 'school_name', 'guardian_name', 'late_level', 'late_level_label', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Student late entry (app push)
                'event_key' => 'security.student.late_entry',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'দেরিতে প্রবেশ - {student_name}',
                'body_template' => '{message} {student_name} ({student_code}) {time} তে দেরিতে স্কুলে এসেছে ({late_level_label})।',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'time', 'date', 'school_name', 'guardian_name', 'late_level', 'late_level_label', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Student unauthorized exit (app push)
                'event_key' => 'security.student.unauthorized_exit',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'অননুমোদিত প্রস্থান - {student_name}',
                'body_template' => '{message} Time: {exit_time}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'exit_time', 'time', 'date', 'school_name', 'guardian_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Student unauthorized exit (sms)
                'event_key' => 'security.student.unauthorized_exit',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{student_name} ({class} - {section}) অনুমতি ছাড়া {exit_time} তে স্কুল ছেড়েছে। অভিভাবককে অবহিত করুন।',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'exit_time', 'time', 'date', 'school_name', 'guardian_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Student unauthorized exit (email)
                'event_key' => 'security.student.unauthorized_exit',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Security Alert: Unauthorized Exit - {student_name}',
                'body_template' => "{message}\nStudent: {student_name} ({student_code})\nClass: {class} - {section}\nExit Time: {exit_time}\nDate: {date}\n{school_name}",
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'exit_time', 'time', 'date', 'school_name', 'guardian_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Student late threshold (app push)
                'event_key' => 'security.student.late_threshold',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Parent Meeting Required - {student_name}',
                'body_template' => '{message} Late count: {late_count}/{threshold} in {month}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'late_count', 'threshold', 'month', 'date', 'school_name', 'guardian_name', 'late_level', 'late_level_label', 'time', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Student late threshold (sms)
                'event_key' => 'security.student.late_threshold',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{student_name} এই মাসে {late_count} বার দেরিতে এসেছে (সীমা: {threshold})। অভিভাবক মিটিং প্রয়োজন।',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'late_count', 'threshold', 'month', 'date', 'school_name', 'guardian_name', 'late_level', 'late_level_label', 'time', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Student late threshold (email)
                'event_key' => 'security.student.late_threshold',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Parent Meeting Required: {student_name}',
                'body_template' => "{message}\nStudent: {student_name} ({student_code})\nClass: {class} - {section}\nLate count: {late_count} (threshold: {threshold}) in {month}\n{school_name}",
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'late_count', 'threshold', 'month', 'date', 'school_name', 'guardian_name', 'late_level', 'late_level_label', 'time', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Staff late entry (app push)
                'event_key' => 'security.staff.late_entry',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Staff Late Entry - {staff_name}',
                'body_template' => '{message} Employee ID: {employee_id}, Department: {department}, Time: {time}.',
                'variables' => ['staff_name', 'employee_id', 'department', 'time', 'date', 'late_level', 'late_level_label', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Staff late entry (email)
                'event_key' => 'security.staff.late_entry',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Staff Late Entry - {staff_name}',
                'body_template' => "{message}\nStaff: {staff_name} ({employee_id})\nDepartment: {department}\nTime: {time}\nDate: {date}\n{school_name}",
                'variables' => ['staff_name', 'employee_id', 'department', 'time', 'date', 'late_level', 'late_level_label', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Staff early exit (app push)
                'event_key' => 'security.staff.early_exit',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Staff Early Exit - {staff_name}',
                'body_template' => '{message} Work hours: {work_hours}, Half day: {half_day}.',
                'variables' => ['staff_name', 'employee_id', 'department', 'time', 'date', 'work_hours', 'half_day', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Staff early exit (email)
                'event_key' => 'security.staff.early_exit',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Staff Early Exit - {staff_name}',
                'body_template' => "{message}\nStaff: {staff_name} ({employee_id})\nDepartment: {department}\nTime: {time}\nWork hours: {work_hours}\nHalf day: {half_day}\n{school_name}",
                'variables' => ['staff_name', 'employee_id', 'department', 'time', 'date', 'work_hours', 'half_day', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Staff after hours exit (app push)
                'event_key' => 'security.staff.after_hours_exit',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'After Hours Exit - {staff_name}',
                'body_template' => '{message} Overtime: {overtime_hours} hrs.',
                'variables' => ['staff_name', 'employee_id', 'department', 'time', 'date', 'work_hours', 'overtime_hours', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Staff after hours exit (email)
                'event_key' => 'security.staff.after_hours_exit',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'After Hours Exit - {staff_name}',
                'body_template' => "{message}\nStaff: {staff_name} ({employee_id})\nDepartment: {department}\nTime: {time}\nWork hours: {work_hours}\nOvertime: {overtime_hours} hrs\n{school_name}",
                'variables' => ['staff_name', 'employee_id', 'department', 'time', 'date', 'work_hours', 'overtime_hours', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Gate pass issued (app push)
                'event_key' => 'security.gate_pass.issued',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Gate Pass Issued - {pass_number}',
                'body_template' => '{message} Holder: {holder_name} ({holder_code}), Type: {pass_type_label}. Expires: {expires_at}.',
                'variables' => ['pass_number', 'holder_name', 'holder_code', 'holder_type', 'pass_type', 'pass_type_label', 'purpose', 'exit_time', 'expected_return_time', 'issued_at', 'expires_at', 'qr_token', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Gate pass issued (sms)
                'event_key' => 'security.gate_pass.issued',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} Pass: {pass_number}, Holder: {holder_name}, Expires: {expires_at}.',
                'variables' => ['pass_number', 'holder_name', 'holder_code', 'holder_type', 'pass_type', 'pass_type_label', 'purpose', 'exit_time', 'expected_return_time', 'issued_at', 'expires_at', 'qr_token', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 1): Gate pass issued (email)
                'event_key' => 'security.gate_pass.issued',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Gate Pass Issued - {pass_number}',
                'body_template' => "{message}\nHolder: {holder_name}\nPass Type: {pass_type_label}\nPurpose: {purpose}\nExit Time: {exit_time}\nExpected Return: {expected_return_time}\nIssued At: {issued_at}\nExpires At: {expires_at}\nQR Token: {qr_token}\n{school_name}",
                'variables' => ['pass_number', 'holder_name', 'holder_code', 'holder_type', 'pass_type', 'pass_type_label', 'purpose', 'exit_time', 'expected_return_time', 'issued_at', 'expires_at', 'qr_token', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Visitor arrival (host push notification)
                'event_key' => 'security.visitor.arrival',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'ভিজিটর আগমন - {visitor_name} ({token_number})',
                'body_template' => '{visitor_name} আপনার সাথে দেখা করতে Gate এ এসেছেন।',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Visitor arrival (host SMS)
                'event_key' => 'security.visitor.arrival',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'ভিজিটর আগমন',
                'body_template' => 'Visitor {visitor_name} আপনার সাথে দেখা করতে এসেছেন। Gate Staff: {staff_phone}',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'message', 'subject'],
            ],
            [
                // Doc 16 (Security Management 2): Host response timeout (push)
                'event_key' => 'security.visitor.host_timeout',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Host Response Timeout - {visitor_name} ({token_number})',
                'body_template' => '{host_name} {host_response_timeout_minutes} মিনিটে Response করেননি। Visitor {visitor_name} (Token: {token_number}) এর জন্য অনুগ্রহ করে সিদ্ধান্ত নিন। Gate: {gate_name}।',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Host response timeout (SMS)
                'event_key' => 'security.visitor.host_timeout',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Host Response Timeout',
                'body_template' => 'Host {host_name} responds করেননি। Visitor {visitor_name} (Token: {token_number}) এর জন্য Security decision প্রয়োজন। Gate: {gate_name}।',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'message', 'subject'],
            ],
            [
                // Doc 16 (Security Management 2): Overstay pre-limit reminder (push)
                'event_key' => 'security.visitor.overstay_reminder',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Visit Limit Reminder - {visitor_name} ({token_number})',
                'body_template' => 'Visitor {visitor_name} (Token: {token_number}) এর visit limit {limit_minutes} মিনিট; আর {minutes_left} মিনিট বাকি (শেষ: {deadline})। অনুগ্রহ করে সময়ের মধ্যে শেষ করুন।',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'limit_minutes', 'minutes_left', 'deadline', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Overstay limit reached security alert (push)
                'event_key' => 'security.visitor.overstay_alert',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Overstay Alert - {visitor_name} ({token_number})',
                'body_template' => 'Visitor {visitor_name} (Token: {token_number}) visit duration limit {limit_minutes} মিনিটে পৌঁছেছে। Host: {host_name}, Entry: {entry_time}, Gate: {gate_name}।',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'limit_minutes', 'deadline', 'entry_time', 'overstay_minutes', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Overstay limit reached security alert (SMS)
                'event_key' => 'security.visitor.overstay_alert',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Overstay Alert',
                'body_template' => 'Visitor {visitor_name} (Token: {token_number}) visit limit {limit_minutes} মিনিটে পৌঁছেছে। Host: {host_name}, Gate: {gate_name}।',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'limit_minutes', 'deadline', 'entry_time', 'overstay_minutes', 'message', 'subject'],
            ],
            [
                // Doc 16 (Security Management 2): Overstay limit reached security alert (email)
                'event_key' => 'security.visitor.overstay_alert',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Overstay Alert - {visitor_name} ({token_number})',
                'body_template' => "{message}\nVisitor: {visitor_name}\nToken: {token_number}\nHost: {host_name}\nGate: {gate_name}\nEntry Time: {entry_time}\nLimit: {limit_minutes} minutes\nDeadline: {deadline}\nSchool: {school_name}",
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'limit_minutes', 'deadline', 'entry_time', 'overstay_minutes', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Overstay limit exceeded (push)
                'event_key' => 'security.visitor.overstay_exceeded',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Overstay Exceeded - {visitor_name} ({token_number})',
                'body_template' => 'Visitor {visitor_name} (Token: {token_number}) {overstay_minutes} মিনিট overstay করেছে। Host: {host_name}, Entry: {entry_time}, Gate: {gate_name}।',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'limit_minutes', 'deadline', 'entry_time', 'overstay_minutes', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Overstay limit exceeded (SMS)
                'event_key' => 'security.visitor.overstay_exceeded',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Overstay Exceeded',
                'body_template' => 'Visitor {visitor_name} (Token: {token_number}) {overstay_minutes} মিনিট overstay করেছে। Host: {host_name}, Gate: {gate_name}।',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'limit_minutes', 'deadline', 'entry_time', 'overstay_minutes', 'message', 'subject'],
            ],
            [
                // Doc 16 (Security Management 2): Overstay limit exceeded (email)
                'event_key' => 'security.visitor.overstay_exceeded',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Overstay Exceeded - {visitor_name} ({token_number})',
                'body_template' => "{message}\nVisitor: {visitor_name}\nToken: {token_number}\nHost: {host_name}\nGate: {gate_name}\nEntry Time: {entry_time}\nDeadline: {deadline}\nOverstay: {overstay_minutes} minutes\nSchool: {school_name}",
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'limit_minutes', 'deadline', 'entry_time', 'overstay_minutes', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Unreturned badge alert (push)
                'event_key' => 'security.visitor.badge_unreturned',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Unreturned Visitor Badge - {badge_number}',
                'body_template' => 'Visitor {visitor_name} (Token: {token_number}, Badge: {badge_number}) এর badge এখনো ফেরত পাওয়া যায়নি। Exit: {exit_time}।',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'exit_time', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Unreturned badge alert (email)
                'event_key' => 'security.visitor.badge_unreturned',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Unreturned Visitor Badge - {badge_number}',
                'body_template' => "{message}\nVisitor: {visitor_name}\nToken: {token_number}\nBadge: {badge_number}\nHost: {host_name}\nExit Time: {exit_time}\nSchool: {school_name}",
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'entry_gate', 'purpose', 'purpose_label', 'relation', 'relation_label', 'time', 'date', 'staff_phone', 'school_name', 'school_phone', 'host_response_timeout_minutes', 'exit_time', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Blacklisted visitor alert (push)
                'event_key' => 'security.visitor.blacklisted_alert',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Blacklisted Visitor Alert - {visitor_name}',
                'body_template' => 'Blacklisted person {visitor_name} Gate এ এসেছে। কারণ: {reason_label} ({reason})। Entry denied. {instructions} Contact: {contact_phone}। Photo: {visitor_photo_url}',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'reason', 'reason_label', 'reason_type', 'instructions', 'contact_phone', 'staff_phone', 'school_name', 'time', 'date', 'message'],
            ],
            [
                // Doc 16 (Security Management 2): Blacklisted visitor alert (SMS)
                'event_key' => 'security.visitor.blacklisted_alert',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Blacklisted Visitor Alert',
                'body_template' => 'Blacklisted person {visitor_name} Gate এ এসেছে। কারণ: {reason_label}। Entry denied। {instructions} Contact: {contact_phone}',
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'reason', 'reason_label', 'reason_type', 'instructions', 'contact_phone', 'staff_phone', 'school_name', 'time', 'date', 'message', 'subject'],
            ],
            [
                // Doc 16 (Security Management 2): Blacklisted visitor alert (email)
                'event_key' => 'security.visitor.blacklisted_alert',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Blacklisted Visitor Alert - {visitor_name}',
                'body_template' => "{message}\nBlacklisted Person: {visitor_name}\nMobile: {visitor_mobile}\nPhoto: {visitor_photo_url}\nReason: {reason_label} - {reason}\nInstructions: {instructions}\nContact: {contact_phone}\nGate: {gate_name}\nSchool: {school_name}",
                'variables' => ['visitor_name', 'visitor_name_bn', 'visitor_mobile', 'visitor_photo_url', 'token_number', 'badge_number', 'host_name', 'gate_name', 'reason', 'reason_label', 'reason_type', 'instructions', 'contact_phone', 'staff_phone', 'school_name', 'time', 'date', 'message'],
            ],
            [
                // Doc 16 (Security Management 3): CCTV camera offline alert (push)
                'event_key' => 'security.cctv.camera_offline',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'CCTV Camera Offline Alert - {camera_name}',
                'body_template' => 'CCTV camera {camera_name} ({camera_code}) is OFFLINE at {location}. {detail} Last seen: {last_seen_at}. Time: {time}, {date}.',
                'variables' => ['camera_name', 'camera_code', 'location', 'status', 'last_seen_at', 'detail', 'time', 'date', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 3): CCTV camera offline alert (SMS)
                'event_key' => 'security.cctv.camera_offline',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'CCTV Camera Offline Alert',
                'body_template' => 'CCTV camera {camera_name} ({camera_code}) at {location} is OFFLINE. {detail} Last seen: {last_seen_at}. Time: {time}, {date}.',
                'variables' => ['camera_name', 'camera_code', 'location', 'status', 'last_seen_at', 'detail', 'time', 'date', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 3): CCTV unauthorized access alert (push)
                'event_key' => 'security.cctv.unauthorized_access',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Unauthorized CCTV Access - {camera_name}',
                'body_template' => 'Unauthorized CCTV access attempt by {user_name} ({user_role}) on camera {camera_name} ({camera_code}) at {camera_location}. Action: {action}. Reason: {reason}. Time: {time}, {date}.',
                'variables' => ['user_name', 'user_role', 'user_email', 'camera_name', 'camera_code', 'camera_location', 'action', 'reason', 'time', 'date', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 3): CCTV unauthorized access alert (SMS)
                'event_key' => 'security.cctv.unauthorized_access',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Unauthorized CCTV Access Alert',
                'body_template' => 'Unauthorized CCTV access attempt by {user_name} ({user_role}) on {camera_name} ({camera_code}). Action: {action}. Reason: {reason}. Time: {time}, {date}.',
                'variables' => ['user_name', 'user_role', 'user_email', 'camera_name', 'camera_code', 'camera_location', 'action', 'reason', 'time', 'date', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 3): CCTV unauthorized access alert (email)
                'event_key' => 'security.cctv.unauthorized_access',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Unauthorized CCTV Access Alert - {camera_name}',
                'body_template' => "{message}\nUser: {user_name} ({user_role})\nEmail: {user_email}\nCamera: {camera_name} ({camera_code})\nLocation: {camera_location}\nAction: {action}\nReason: {reason}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['user_name', 'user_role', 'user_email', 'camera_name', 'camera_code', 'camera_location', 'action', 'reason', 'time', 'date', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 3): CCTV storage low warning (push)
                'event_key' => 'security.cctv.storage_low',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'CCTV Storage Low Warning ({storage_percent}%)',
                'body_template' => 'CCTV storage is at {storage_percent}% (threshold {threshold_percent}%). Used {storage_used_gb} GB of {storage_total_gb} GB, remaining {storage_remaining_gb} GB. Retention: {retention_days} days, remaining days: {remaining_days}.',
                'variables' => ['storage_total_gb', 'storage_used_gb', 'storage_remaining_gb', 'storage_percent', 'threshold_percent', 'retention_days', 'remaining_days', 'action', 'time', 'date', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 3): CCTV storage low warning (email)
                'event_key' => 'security.cctv.storage_low',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'CCTV Storage Low Warning - {storage_percent}% Used',
                'body_template' => "{message}\nTotal Storage: {storage_total_gb} GB\nUsed: {storage_used_gb} GB\nRemaining: {storage_remaining_gb} GB\nUsage: {storage_percent}% (Threshold: {threshold_percent}%)\nRetention: {retention_days} days\nRemaining Days: {remaining_days}\nFull Action: {action}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['storage_total_gb', 'storage_used_gb', 'storage_remaining_gb', 'storage_percent', 'threshold_percent', 'retention_days', 'remaining_days', 'action', 'time', 'date', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 3): CCTV storage full alert (push)
                'event_key' => 'security.cctv.storage_full',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'CCTV Storage Full Alert',
                'body_template' => 'CCTV storage is FULL ({storage_percent}%). Used {storage_used_gb} GB of {storage_total_gb} GB. Action: {action}. Remaining days: {remaining_days}.',
                'variables' => ['storage_total_gb', 'storage_used_gb', 'storage_remaining_gb', 'storage_percent', 'retention_days', 'remaining_days', 'action', 'time', 'date', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 3): CCTV storage full alert (SMS)
                'event_key' => 'security.cctv.storage_full',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'CCTV Storage Full Alert',
                'body_template' => 'CCTV storage FULL: {storage_used_gb} GB / {storage_total_gb} GB ({storage_percent}%). Action: {action}. Time: {time}, {date}.',
                'variables' => ['storage_total_gb', 'storage_used_gb', 'storage_remaining_gb', 'storage_percent', 'retention_days', 'remaining_days', 'action', 'time', 'date', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 3): CCTV storage full alert (email)
                'event_key' => 'security.cctv.storage_full',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'CCTV Storage Full Alert',
                'body_template' => "{message}\nTotal Storage: {storage_total_gb} GB\nUsed: {storage_used_gb} GB\nRemaining: {storage_remaining_gb} GB\nUsage: {storage_percent}%\nRetention: {retention_days} days\nRemaining Days: {remaining_days}\nFull Action: {action}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['storage_total_gb', 'storage_used_gb', 'storage_remaining_gb', 'storage_percent', 'retention_days', 'remaining_days', 'action', 'time', 'date', 'school_name', 'subject', 'message'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency alert (email)
                'event_key' => 'emergency.alert',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'EMERGENCY: {emergency_type} - {school_name}',
                'body_template' => "{message}\nType: {emergency_type}\nLocation: {location}\nInstructions: {instructions}\nAssembly Point: {assembly_point}\nEmergency Contacts: {emergency_contacts}\nAlert Code: {alert_code}\nTarget: {target_group}\nUpdate Link: {update_link}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['message', 'emergency_type', 'emergency_type_code', 'location', 'instructions', 'assembly_point', 'emergency_contacts', 'alert_code', 'target_group', 'update_link', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency alert (WhatsApp)
                'event_key' => 'emergency.alert',
                'channel' => 'whatsapp',
                'language' => 'bn',
                'subject' => 'EMERGENCY: {emergency_type}',
                'body_template' => 'EMERGENCY ALERT: {emergency_type} at {location}. {instructions} Assembly Point: {assembly_point}. Contacts: {emergency_contacts}. Alert Code: {alert_code}. Update: {update_link}. {school_name}',
                'variables' => ['message', 'emergency_type', 'emergency_type_code', 'location', 'instructions', 'assembly_point', 'emergency_contacts', 'alert_code', 'target_group', 'update_link', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency status update (push)
                'event_key' => 'emergency.status_update',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Emergency Status Update - {emergency_type}',
                'body_template' => '{message} Location: {location}. Status: {status}. Alert: {alert_code}. Time: {time}, {date}.',
                'variables' => ['message', 'emergency_type', 'location', 'status', 'alert_code', 'instructions', 'update_link', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency status update (SMS)
                'event_key' => 'emergency.status_update',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Emergency Status Update - {emergency_type}',
                'body_template' => 'EMERGENCY UPDATE: {emergency_type} - {message} Location: {location}. Alert: {alert_code}.',
                'variables' => ['message', 'emergency_type', 'location', 'status', 'alert_code', 'instructions', 'update_link', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency status update (email)
                'event_key' => 'emergency.status_update',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Emergency Status Update - {emergency_type}',
                'body_template' => "{message}\nType: {emergency_type}\nLocation: {location}\nStatus: {status}\nInstructions: {instructions}\nUpdate Link: {update_link}\nAlert Code: {alert_code}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['message', 'emergency_type', 'location', 'status', 'alert_code', 'instructions', 'update_link', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency all clear (push)
                'event_key' => 'emergency.all_clear',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'ALL CLEAR - {emergency_type}',
                'body_template' => 'ALL CLEAR: {message} Type: {emergency_type}. Location: {location}. Alert: {alert_code}. Time: {all_clear_time}.',
                'variables' => ['message', 'emergency_type', 'location', 'alert_code', 'all_clear_time', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency all clear (SMS)
                'event_key' => 'emergency.all_clear',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'ALL CLEAR - {emergency_type}',
                'body_template' => 'ALL CLEAR: {emergency_type} - {message} Time: {all_clear_time}. Alert: {alert_code}.',
                'variables' => ['message', 'emergency_type', 'location', 'alert_code', 'all_clear_time', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency all clear (email)
                'event_key' => 'emergency.all_clear',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'ALL CLEAR - {emergency_type}',
                'body_template' => "{message}\nType: {emergency_type}\nLocation: {location}\nAll Clear Time: {all_clear_time}\nAlert Code: {alert_code}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['message', 'emergency_type', 'location', 'alert_code', 'all_clear_time', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency all clear (WhatsApp)
                'event_key' => 'emergency.all_clear',
                'channel' => 'whatsapp',
                'language' => 'bn',
                'subject' => 'ALL CLEAR - {emergency_type}',
                'body_template' => 'ALL CLEAR: {emergency_type} - {message} Time: {all_clear_time}. {school_name}',
                'variables' => ['message', 'emergency_type', 'location', 'alert_code', 'all_clear_time', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency alert cancelled (push)
                'event_key' => 'emergency.cancelled',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Emergency Alert Cancelled - {emergency_type}',
                'body_template' => 'CANCELLED: {emergency_type} alert cancelled. Reason: {reason}. {message} Alert: {alert_code}.',
                'variables' => ['alert_code', 'emergency_type', 'location', 'reason', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency alert cancelled (SMS)
                'event_key' => 'emergency.cancelled',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Emergency Alert Cancelled - {emergency_type}',
                'body_template' => 'ALERT CANCELLED: {emergency_type} - {message} Reason: {reason}. Alert: {alert_code}.',
                'variables' => ['alert_code', 'emergency_type', 'location', 'reason', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency alert cancelled (email)
                'event_key' => 'emergency.cancelled',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Emergency Alert Cancelled - {emergency_type}',
                'body_template' => "{message}\nType: {emergency_type}\nLocation: {location}\nReason: {reason}\nAlert Code: {alert_code}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['alert_code', 'emergency_type', 'location', 'reason', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency acknowledgement follow-up (push)
                'event_key' => 'emergency.ack_followup',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Emergency Acknowledgement Follow-up - {emergency_type}',
                'body_template' => '{missing_count} of {target_count} staff have not acknowledged the {emergency_type} alert. Missing: {missing_list}. {message}',
                'variables' => ['alert_code', 'emergency_type', 'location', 'missing_count', 'target_count', 'acknowledged_count', 'missing_list', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency acknowledgement follow-up (SMS)
                'event_key' => 'emergency.ack_followup',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Emergency Acknowledgement Follow-up - {emergency_type}',
                'body_template' => 'EMERGENCY FOLLOW-UP: {missing_count}/{target_count} staff not acknowledged ({emergency_type}). {message}',
                'variables' => ['alert_code', 'emergency_type', 'location', 'missing_count', 'target_count', 'acknowledged_count', 'missing_list', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency acknowledgement follow-up (email)
                'event_key' => 'emergency.ack_followup',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Emergency Acknowledgement Follow-up - {emergency_type}',
                'body_template' => "{message}\nType: {emergency_type}\nLocation: {location}\nAcknowledged: {acknowledged_count}/{target_count}\nMissing ({missing_count}): {missing_list}\nAlert Code: {alert_code}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['alert_code', 'emergency_type', 'location', 'missing_count', 'target_count', 'acknowledged_count', 'missing_list', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency protocol updated (push)
                'event_key' => 'emergency.protocol_updated',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Emergency Protocol Updated - {protocol_name}',
                'body_template' => '{protocol_name} ({protocol_code}) updated from v{previous_version} to v{version}. {changes_summary} Reviewed: {last_reviewed_date}.',
                'variables' => ['protocol_name', 'protocol_code', 'emergency_type', 'version', 'previous_version', 'changes_summary', 'last_reviewed_date', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency protocol updated (email)
                'event_key' => 'emergency.protocol_updated',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Emergency Protocol Updated - {protocol_name}',
                'body_template' => "{message}\nProtocol: {protocol_name} ({protocol_code})\nEmergency Type: {emergency_type}\nVersion: {previous_version} -> {version}\nChanges: {changes_summary}\nLast Reviewed: {last_reviewed_date}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['protocol_name', 'protocol_code', 'emergency_type', 'version', 'previous_version', 'changes_summary', 'last_reviewed_date', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency drill reminder (push)
                'event_key' => 'emergency.drill_reminder',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Emergency Drill Reminder - {drill_title}',
                'body_template' => 'Upcoming {drill_type_label} "{drill_title}" on {scheduled_date} at {scheduled_time}. Location: {location}. Coordinator: {coordinator}. Groups: {participating_groups}.',
                'variables' => ['drill_code', 'drill_type', 'drill_type_label', 'drill_title', 'scheduled_date', 'scheduled_time', 'location', 'coordinator', 'expected_duration', 'participating_groups', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency drill reminder (SMS)
                'event_key' => 'emergency.drill_reminder',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Emergency Drill Reminder - {drill_title}',
                'body_template' => 'DRILL REMINDER: {drill_type_label} "{drill_title}" on {scheduled_date} at {scheduled_time} at {location}. Code: {drill_code}.',
                'variables' => ['drill_code', 'drill_type', 'drill_type_label', 'drill_title', 'scheduled_date', 'scheduled_time', 'location', 'coordinator', 'expected_duration', 'participating_groups', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency drill reminder (email)
                'event_key' => 'emergency.drill_reminder',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Emergency Drill Reminder - {drill_title}',
                'body_template' => "{message}\nDrill: {drill_title} ({drill_code})\nType: {drill_type_label}\nDate: {scheduled_date} {scheduled_time}\nLocation: {location}\nCoordinator: {coordinator}\nExpected Duration: {expected_duration}\nParticipating Groups: {participating_groups}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['drill_code', 'drill_type', 'drill_type_label', 'drill_title', 'scheduled_date', 'scheduled_time', 'location', 'coordinator', 'expected_duration', 'participating_groups', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency contact update reminder (push)
                'event_key' => 'emergency.contact_update_reminder',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Emergency Contact Update Reminder',
                'body_template' => '{contacts_count} emergency contact(s) need review (not updated for 6 months). Oldest update: {oldest_update_date}. {message}',
                'variables' => ['contacts_count', 'contacts_list', 'oldest_update_date', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 16 (Security Management 4): Emergency contact update reminder (email)
                'event_key' => 'emergency.contact_update_reminder',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Emergency Contact Update Reminder',
                'body_template' => "{message}\nContacts Due: {contacts_count}\nOldest Update: {oldest_update_date}\nContacts: {contacts_list}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['contacts_count', 'contacts_list', 'oldest_update_date', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Rest room parent notice (SMS)
                'event_key' => 'health.rest.parent_notice',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Medical Room - {student_name}',
                'body_template' => 'Dear Parent, {student_name} ({class}-{section}) is resting in {room_name} (Bed {bed_number}). Expected: {expected_duration}. {message} Started: {started_at}. School: {school_name}',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'bed_number', 'room_name', 'expected_duration', 'expected_duration_minutes', 'started_at', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Rest room parent notice (push)
                'event_key' => 'health.rest.parent_notice',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{student_name} is in the Medical Room',
                'body_template' => '{message} Bed {bed_number}, {room_name}. Expected rest: {expected_duration}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'bed_number', 'room_name', 'expected_duration', 'expected_duration_minutes', 'started_at', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Rest room class teacher notice (push)
                'event_key' => 'health.rest.teacher_notice',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{student_name} resting in Medical Room',
                'body_template' => '{message} Class {class}-{section}, Bed {bed_number}, {room_name}. Started {started_at}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'bed_number', 'room_name', 'expected_duration', 'expected_duration_minutes', 'started_at', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Rest room class teacher notice (email)
                'event_key' => 'health.rest.teacher_notice',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Medical Room Rest Notice - {student_name}',
                'body_template' => "{message}\nClass: {class} {section}\nBed: {bed_number} ({room_name})\nExpected: {expected_duration}\nStarted: {started_at}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['student_name', 'student_code', 'class', 'section', 'bed_number', 'room_name', 'expected_duration', 'expected_duration_minutes', 'started_at', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Referral created (SMS)
                'event_key' => 'health.referral.created',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Health Referral - {referral_code}',
                'body_template' => 'Health referral for {student_name} to {referred_to_name} ({urgency_label}). Call: {nurse_contact}. Reason: {referral_reason}',
                'variables' => ['referral_code', 'patient_name', 'student_name', 'patient_type', 'patient_type_label', 'referred_to_type', 'referred_to_type_label', 'referred_to_name', 'hospital_name', 'specialty', 'destination_address', 'referral_reason', 'referral_note', 'urgency', 'urgency_label', 'referral_date', 'referral_time', 'referring_name', 'nurse_contact', 'contact_number', 'ambulance_contact_number', 'hospital_contact_name', 'hospital_contact_phone', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Referral created (push)
                'event_key' => 'health.referral.created',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Referral created - {patient_name}',
                'body_template' => '{message} Referred to: {referred_to_name} ({urgency_label}). Contact: {nurse_contact}.',
                'variables' => ['referral_code', 'patient_name', 'student_name', 'patient_type', 'patient_type_label', 'referred_to_type', 'referred_to_type_label', 'referred_to_name', 'hospital_name', 'specialty', 'destination_address', 'referral_reason', 'referral_note', 'urgency', 'urgency_label', 'referral_date', 'referral_time', 'referring_name', 'nurse_contact', 'contact_number', 'ambulance_contact_number', 'hospital_contact_name', 'hospital_contact_phone', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Emergency referral parent alert (SMS)
                'event_key' => 'health.referral.emergency_parent',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'EMERGENCY REFERRAL - {patient_name}',
                'body_template' => 'EMERGENCY: {patient_name} is being taken to {hospital_name} ({urgency_label}). Call {referral_code}: {nurse_contact}. Ambulance: {ambulance_contact_number}.',
                'variables' => ['referral_code', 'patient_name', 'student_name', 'patient_type', 'patient_type_label', 'referred_to_type', 'referred_to_type_label', 'referred_to_name', 'hospital_name', 'specialty', 'destination_address', 'referral_reason', 'referral_note', 'urgency', 'urgency_label', 'referral_date', 'referral_time', 'referring_name', 'nurse_contact', 'contact_number', 'ambulance_contact_number', 'hospital_contact_name', 'hospital_contact_phone', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Emergency referral parent alert (push)
                'event_key' => 'health.referral.emergency_parent',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Emergency Referral - {patient_name}',
                'body_template' => '{message} Hospital: {hospital_name}. Contact: {nurse_contact}. Ambulance: {ambulance_contact_number}.',
                'variables' => ['referral_code', 'patient_name', 'student_name', 'patient_type', 'patient_type_label', 'referred_to_type', 'referred_to_type_label', 'referred_to_name', 'hospital_name', 'specialty', 'destination_address', 'referral_reason', 'referral_note', 'urgency', 'urgency_label', 'referral_date', 'referral_time', 'referring_name', 'nurse_contact', 'contact_number', 'ambulance_contact_number', 'hospital_contact_name', 'hospital_contact_phone', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Emergency referral parent alert (email)
                'event_key' => 'health.referral.emergency_parent',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'EMERGENCY REFERRAL - {patient_name}',
                'body_template' => "{message}\nReferral: {referral_code}\nPatient: {patient_name} ({patient_type_label})\nHospital: {hospital_name}\nUrgency: {urgency_label}\nContact: {nurse_contact}\nAmbulance: {ambulance_contact_number}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['referral_code', 'patient_name', 'student_name', 'patient_type', 'patient_type_label', 'referred_to_type', 'referred_to_type_label', 'referred_to_name', 'hospital_name', 'specialty', 'destination_address', 'referral_reason', 'referral_note', 'urgency', 'urgency_label', 'referral_date', 'referral_time', 'referring_name', 'nurse_contact', 'contact_number', 'ambulance_contact_number', 'hospital_contact_name', 'hospital_contact_phone', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Emergency referral admin alert (SMS)
                'event_key' => 'health.referral.emergency_admin',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'EMERGENCY - {patient_name}',
                'body_template' => 'EMERGENCY: {patient_name} referred to {hospital_name}. Ref {referral_code}. Ambulance: {ambulance_contact_number}. Contact: {nurse_contact}.',
                'variables' => ['referral_code', 'patient_name', 'student_name', 'patient_type', 'patient_type_label', 'referred_to_type', 'referred_to_type_label', 'referred_to_name', 'hospital_name', 'specialty', 'destination_address', 'referral_reason', 'referral_note', 'urgency', 'urgency_label', 'referral_date', 'referral_time', 'referring_name', 'nurse_contact', 'contact_number', 'ambulance_contact_number', 'hospital_contact_name', 'hospital_contact_phone', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Emergency referral admin alert (push)
                'event_key' => 'health.referral.emergency_admin',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Emergency Referral Alert - {patient_name}',
                'body_template' => '{message} Ref: {referral_code}. Hospital: {hospital_name}. Contact: {nurse_contact}.',
                'variables' => ['referral_code', 'patient_name', 'student_name', 'patient_type', 'patient_type_label', 'referred_to_type', 'referred_to_type_label', 'referred_to_name', 'hospital_name', 'specialty', 'destination_address', 'referral_reason', 'referral_note', 'urgency', 'urgency_label', 'referral_date', 'referral_time', 'referring_name', 'nurse_contact', 'contact_number', 'ambulance_contact_number', 'hospital_contact_name', 'hospital_contact_phone', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Emergency referral admin alert (email)
                'event_key' => 'health.referral.emergency_admin',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'EMERGENCY - Referral {referral_code}',
                'body_template' => "{message}\nReferral: {referral_code}\nPatient: {patient_name} ({patient_type_label})\nHospital: {hospital_name}\nUrgency: {urgency_label}\nReason: {referral_reason}\nContact: {nurse_contact}\nAmbulance: {ambulance_contact_number}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['referral_code', 'patient_name', 'student_name', 'patient_type', 'patient_type_label', 'referred_to_type', 'referred_to_type_label', 'referred_to_name', 'hospital_name', 'specialty', 'destination_address', 'referral_reason', 'referral_note', 'urgency', 'urgency_label', 'referral_date', 'referral_time', 'referring_name', 'nurse_contact', 'contact_number', 'ambulance_contact_number', 'hospital_contact_name', 'hospital_contact_phone', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Referral follow-up reminder (SMS)
                'event_key' => 'health.referral.followup_reminder',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Follow-up Reminder - {patient_name}',
                'body_template' => 'Reminder: {patient_name} follow-up with {doctor_name} on {appointment_date} (Ref {referral_code}). {followup_instructions} Call {nurse_contact}.',
                'variables' => ['referral_code', 'patient_name', 'student_name', 'patient_type', 'patient_type_label', 'referred_to_type', 'referred_to_type_label', 'referred_to_name', 'hospital_name', 'specialty', 'destination_address', 'referral_reason', 'referral_note', 'urgency', 'urgency_label', 'referral_date', 'referral_time', 'referring_name', 'nurse_contact', 'contact_number', 'ambulance_contact_number', 'hospital_contact_name', 'hospital_contact_phone', 'appointment_date', 'next_appointment_date', 'doctor_name', 'external_diagnosis', 'followup_instructions', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Referral follow-up reminder (push)
                'event_key' => 'health.referral.followup_reminder',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Referral Follow-up Reminder',
                'body_template' => '{message} Doctor: {doctor_name}. Date: {appointment_date}. Next: {next_appointment_date}.',
                'variables' => ['referral_code', 'patient_name', 'student_name', 'patient_type', 'patient_type_label', 'referred_to_type', 'referred_to_type_label', 'referred_to_name', 'hospital_name', 'specialty', 'destination_address', 'referral_reason', 'referral_note', 'urgency', 'urgency_label', 'referral_date', 'referral_time', 'referring_name', 'nurse_contact', 'contact_number', 'ambulance_contact_number', 'hospital_contact_name', 'hospital_contact_phone', 'appointment_date', 'next_appointment_date', 'doctor_name', 'external_diagnosis', 'followup_instructions', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Visiting doctor schedule published (push)
                'event_key' => 'health.doctor.schedule_published',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Doctor Visit - {doctor_name}',
                'body_template' => '{doctor_name} ({doctor_specialty}) visiting on {visit_date}, {start_time} - {end_time} at {location}. Purpose: {purpose_label}. Max patients: {max_patients}.',
                'variables' => ['doctor_name', 'doctor_specialty', 'specialty', 'visit_date', 'start_time', 'end_time', 'purpose', 'purpose_label', 'location', 'max_patients', 'duration_minutes', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Visiting doctor schedule published (SMS)
                'event_key' => 'health.doctor.schedule_published',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Doctor Schedule - {doctor_name}',
                'body_template' => 'Doctor visit: {doctor_name} ({doctor_specialty}) on {visit_date} {start_time}-{end_time} at {location}. Purpose: {purpose_label}. Max: {max_patients}.',
                'variables' => ['doctor_name', 'doctor_specialty', 'specialty', 'visit_date', 'start_time', 'end_time', 'purpose', 'purpose_label', 'location', 'max_patients', 'duration_minutes', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Visiting doctor schedule published (email)
                'event_key' => 'health.doctor.schedule_published',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Visiting Doctor Schedule - {doctor_name}',
                'body_template' => "{message}\nDoctor: {doctor_name} ({doctor_specialty})\nDate: {visit_date}\nTime: {start_time} - {end_time}\nDuration: {duration_minutes} minutes\nLocation: {location}\nPurpose: {purpose_label}\nMax Patients: {max_patients}\nTime: {time}, {date}\nSchool: {school_name}",
                'variables' => ['doctor_name', 'doctor_specialty', 'specialty', 'visit_date', 'start_time', 'end_time', 'purpose', 'purpose_label', 'location', 'max_patients', 'duration_minutes', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Medicine dispensed parent notice (SMS)
                'event_key' => 'health.medicine.dispensed_parent',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Medicine Dispensed - {student_name}',
                'body_template' => '{student_name} received {medicine_name} {medicine_strength} x {quantity} ({dosage_instructions}). Batch: {batch_number}. {message} Ref: {visit_code}.',
                'variables' => ['student_name', 'patient_name', 'medicine_name', 'medicine_strength', 'dosage_instructions', 'quantity', 'batch_number', 'expiry_date', 'dispensed_by', 'prescribed_by', 'prescription_type', 'is_controlled', 'visit_code', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 1): Medicine dispensed parent notice (push)
                'event_key' => 'health.medicine.dispensed_parent',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Medicine Dispensed - {student_name}',
                'body_template' => '{message} Medicine: {medicine_name} {medicine_strength} x {quantity}. Dosage: {dosage_instructions}. Batch: {batch_number}.',
                'variables' => ['student_name', 'patient_name', 'medicine_name', 'medicine_strength', 'dosage_instructions', 'quantity', 'batch_number', 'expiry_date', 'dispensed_by', 'prescribed_by', 'prescription_type', 'is_controlled', 'visit_code', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Vaccination due reminder (SMS)
                'event_key' => 'health.vaccination.due_reminder',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Vaccination Due - {student_name}',
                'body_template' => 'Reminder: {student_name} ({student_code}) vaccination {vaccine_name} dose {dose_number} is due on {due_date}. {message} School: {school_name}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'vaccine_name', 'dose_number', 'due_date', 'missed_days', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Vaccination due reminder (push)
                'event_key' => 'health.vaccination.due_reminder',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Vaccination Due - {student_name}',
                'body_template' => '{message} Vaccine: {vaccine_name} (dose {dose_number}), due date: {due_date}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'vaccine_name', 'dose_number', 'due_date', 'missed_days', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Vaccination missed alert (SMS)
                'event_key' => 'health.vaccination.missed_alert',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Vaccination Overdue - {student_name}',
                'body_template' => 'Alert: {student_name} ({student_code}) vaccination {vaccine_name} dose {dose_number} is overdue since {due_date}. {message} School: {school_name}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'vaccine_name', 'dose_number', 'due_date', 'missed_days', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Vaccination missed alert (push)
                'event_key' => 'health.vaccination.missed_alert',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Vaccination Overdue - {student_name}',
                'body_template' => '{message} Vaccine: {vaccine_name} (dose {dose_number}), due date: {due_date}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'vaccine_name', 'dose_number', 'due_date', 'missed_days', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Abnormal growth alert (SMS)
                'event_key' => 'health.growth.abnormal_alert',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Growth Alert - {student_name}',
                'body_template' => 'Growth alert for {student_name} ({student_code}): {alert_types} (severity: {severity_label}). {message} School: {school_name}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'alert_count', 'alert_types', 'severity', 'severity_label', 'latest_bmi', 'latest_weight', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Abnormal growth alert (push)
                'event_key' => 'health.growth.abnormal_alert',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Growth Alert - {student_name}',
                'body_template' => '{message} Alerts: {alert_types}. Severity: {severity_label}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'alert_count', 'alert_types', 'severity', 'severity_label', 'latest_bmi', 'latest_weight', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Growth report (SMS)
                'event_key' => 'health.growth.report',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Growth Report - {student_name}',
                'body_template' => 'Growth report for {student_name} ({student_code}) {period_from} to {period_to}: Height {height_cm} cm, Weight {weight_kg} kg, BMI {bmi} ({bmi_status}). {message} School: {school_name}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'period_from', 'period_to', 'height_cm', 'weight_kg', 'bmi', 'bmi_status', 'percentile_height', 'percentile_weight', 'percentile_bmi', 'growth_summary', 'recommendations', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Growth report (push)
                'event_key' => 'health.growth.report',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Growth Report - {student_name}',
                'body_template' => '{message} Height: {height_cm} cm, Weight: {weight_kg} kg, BMI: {bmi} ({bmi_status}).',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'period_from', 'period_to', 'height_cm', 'weight_kg', 'bmi', 'bmi_status', 'percentile_height', 'percentile_weight', 'percentile_bmi', 'growth_summary', 'recommendations', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Growth report (email)
                'event_key' => 'health.growth.report',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Growth Report - {student_name} ({period_from} - {period_to})',
                'body_template' => "{message}\nStudent: {student_name} ({student_code})\nClass: {class} {section}\nPeriod: {period_from} - {period_to}\nHeight: {height_cm} cm (percentile {percentile_height})\nWeight: {weight_kg} kg (percentile {percentile_weight})\nBMI: {bmi} ({bmi_status}, percentile {percentile_bmi})\nSummary: {growth_summary}\nRecommendations: {recommendations}\nSchool: {school_name}",
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'period_from', 'period_to', 'height_cm', 'weight_kg', 'bmi', 'bmi_status', 'percentile_height', 'percentile_weight', 'percentile_bmi', 'growth_summary', 'recommendations', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Health checkup parent notice (SMS)
                'event_key' => 'health.checkup.parent_notice',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Health Checkup - {student_name}',
                'body_template' => 'Health checkup for {student_name} ({student_code}) on {checkup_date}: {checkup_type}. Findings: {findings_level}. Referral: {referral_required}. {message} School: {school_name}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'checkup_type', 'checkup_date', 'findings_level', 'findings', 'recommendations', 'referral_required', 'follow_up_date', 'examiner_name', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 2): Health checkup parent notice (push)
                'event_key' => 'health.checkup.parent_notice',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Health Checkup - {student_name}',
                'body_template' => '{message} Type: {checkup_type}, Date: {checkup_date}, Findings: {findings_level}.',
                'variables' => ['student_name', 'student_code', 'class', 'section', 'roll', 'guardian_name', 'checkup_type', 'checkup_date', 'findings_level', 'findings', 'recommendations', 'referral_required', 'follow_up_date', 'examiner_name', 'message', 'school_name', 'time', 'date', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Medicine expiry alert (push)
                'event_key' => 'health.inventory.expiry_alert',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Medicine Expiry Alert - {medicine_name}',
                'body_template' => '{message} Medicine: {medicine_name} ({medicine_code}), Batch: {batch_number}, Expiry: {expiry_date}, Days left: {days_until_expiry}, Quantity: {quantity} {unit}, Level: {alert_level_label}. School: {school_name}.',
                'variables' => ['medicine_name', 'medicine_code', 'batch_number', 'expiry_date', 'days_until_expiry', 'quantity', 'unit', 'alert_level', 'alert_level_label', 'message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Medicine expiry alert (email)
                'event_key' => 'health.inventory.expiry_alert',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Medicine Expiry Alert - {medicine_name} ({alert_level_label})',
                'body_template' => "{message}\nMedicine: {medicine_name} ({medicine_code})\nBatch: {batch_number}\nExpiry Date: {expiry_date} (days left: {days_until_expiry})\nQuantity: {quantity} {unit}\nAlert Level: {alert_level_label}\nDate: {date} {time}\nSchool: {school_name}",
                'variables' => ['medicine_name', 'medicine_code', 'batch_number', 'expiry_date', 'days_until_expiry', 'quantity', 'unit', 'alert_level', 'alert_level_label', 'message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Expired medicine alert (push)
                'event_key' => 'health.inventory.expired_alert',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Expired Medicine - {medicine_name}',
                'body_template' => '{message} Medicine: {medicine_name} ({medicine_code}), Batch: {batch_number}, Expired on: {expiry_date}, Quantity: {quantity} {unit}. Remove immediately and record disposal. School: {school_name}.',
                'variables' => ['medicine_name', 'medicine_code', 'batch_number', 'expiry_date', 'days_until_expiry', 'quantity', 'unit', 'alert_level', 'alert_level_label', 'message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Expired medicine alert (email)
                'event_key' => 'health.inventory.expired_alert',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Expired Medicine Alert - {medicine_name}',
                'body_template' => "{message}\nMedicine: {medicine_name} ({medicine_code})\nBatch: {batch_number}\nExpired on: {expiry_date}\nQuantity: {quantity} {unit}\nAction: Block dispensing, remove immediately and record disposal.\nSchool: {school_name}",
                'variables' => ['medicine_name', 'medicine_code', 'batch_number', 'expiry_date', 'days_until_expiry', 'quantity', 'unit', 'alert_level', 'alert_level_label', 'message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Low stock alert (push)
                'event_key' => 'health.inventory.low_stock_alert',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Low Stock Alert - {medicine_name}',
                'body_template' => '{message} Medicine: {medicine_name} ({medicine_code}), Available: {available_stock} {unit}, Minimum: {min_stock_level}, Level: {alert_level_label}, Suggested Reorder: {suggested_reorder_quantity}. School: {school_name}.',
                'variables' => ['medicine_name', 'medicine_code', 'current_stock', 'available_stock', 'min_stock_level', 'unit', 'alert_level', 'alert_level_label', 'percent_remaining', 'suggested_reorder_quantity', 'message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Weekly stock summary (push)
                'event_key' => 'health.inventory.weekly_summary',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Weekly Medicine Stock Summary ({week_range})',
                'body_template' => '{message} Low stock: {low_stock_count} (Red {red_alert_count}, Orange {orange_alert_count}, Yellow {yellow_alert_count}), Near expiry: {near_expiry_count}, Expired: {expired_count}, Pending stock entries: {pending_stock_entries}, Pending purchase requests: {pending_purchase_requests}, Stock value: {stock_value}. School: {school_name}.',
                'variables' => ['low_stock_count', 'red_alert_count', 'orange_alert_count', 'yellow_alert_count', 'near_expiry_count', 'expired_count', 'pending_stock_entries', 'pending_purchase_requests', 'stock_value', 'week_range', 'message', 'summary_message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Weekly stock summary (email)
                'event_key' => 'health.inventory.weekly_summary',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Weekly Medicine Stock Summary ({week_range})',
                'body_template' => "{message}\nWeek: {week_range}\nLow Stock: {low_stock_count} (Red: {red_alert_count}, Orange: {orange_alert_count}, Yellow: {yellow_alert_count})\nNear Expiry Batches: {near_expiry_count}\nExpired Batches: {expired_count}\nPending Stock Entries: {pending_stock_entries}\nPending Purchase Requests: {pending_purchase_requests}\nTotal Stock Value: {stock_value}\nSchool: {school_name}",
                'variables' => ['low_stock_count', 'red_alert_count', 'orange_alert_count', 'yellow_alert_count', 'near_expiry_count', 'expired_count', 'pending_stock_entries', 'pending_purchase_requests', 'stock_value', 'week_range', 'message', 'summary_message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Stock entry approval required (push)
                'event_key' => 'health.inventory.stock_entry_approval',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Stock Entry Approval Required - {entry_code}',
                'body_template' => '{message} Entry: {entry_code}, Medicine: {medicine_name}, Quantity: {quantity} {unit}, Total Cost: {total_cost} (threshold {threshold}), Batch: {batch_number}, Expiry: {expiry_date}, Supplier: {supplier_name}, Submitted by: {requested_by}. School: {school_name}.',
                'variables' => ['entry_code', 'medicine_name', 'quantity', 'unit', 'unit_price', 'total_cost', 'threshold', 'batch_number', 'expiry_date', 'supplier_name', 'requested_by', 'message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Stock entry approval required (email)
                'event_key' => 'health.inventory.stock_entry_approval',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Stock Entry Approval Required - {entry_code}',
                'body_template' => "{message}\nEntry: {entry_code}\nMedicine: {medicine_name}\nQuantity: {quantity} {unit}\nUnit Price: {unit_price}\nTotal Cost: {total_cost} (threshold: {threshold})\nBatch: {batch_number}\nExpiry Date: {expiry_date}\nSupplier: {supplier_name}\nSubmitted By: {requested_by}\nSchool: {school_name}",
                'variables' => ['entry_code', 'medicine_name', 'quantity', 'unit', 'unit_price', 'total_cost', 'threshold', 'batch_number', 'expiry_date', 'supplier_name', 'requested_by', 'message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Purchase request notification (push)
                'event_key' => 'health.inventory.purchase_request',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Purchase Request {action} - {request_code}',
                'body_template' => '{message} Request: {request_code}, Status: {status_label}, Priority: {priority_label}, Items: {items_count}, Estimated Cost: {total_estimated_cost}. School: {school_name}.',
                'variables' => ['request_code', 'action', 'status', 'status_label', 'priority', 'priority_label', 'items_count', 'total_estimated_cost', 'procurement_reference', 'requested_by', 'message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): Purchase request notification (email)
                'event_key' => 'health.inventory.purchase_request',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Purchase Request {action} - {request_code}',
                'body_template' => "{message}\nRequest: {request_code}\nStatus: {status_label}\nPriority: {priority_label}\nItems: {items_count}\nEstimated Cost: {total_estimated_cost}\nProcurement Reference: {procurement_reference}\nRequested By: {requested_by}\nSchool: {school_name}",
                'variables' => ['request_code', 'action', 'status', 'status_label', 'priority', 'priority_label', 'items_count', 'total_estimated_cost', 'procurement_reference', 'requested_by', 'message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 3): High consumption alert (push)
                'event_key' => 'health.inventory.high_consumption',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'High Consumption Alert - {medicine_name}',
                'body_template' => '{message} Medicine: {medicine_name} ({medicine_code}), Last 7 days: {week_quantity} {unit}, Average Weekly: {average_weekly_quantity}, Threshold: {threshold_quantity}, Multiplier: {multiplier}x. School: {school_name}.',
                'variables' => ['medicine_name', 'medicine_code', 'unit', 'week_quantity', 'average_weekly_quantity', 'threshold_quantity', 'multiplier', 'message', 'school_name', 'date', 'time', 'subject'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign parent notice (sms)
                'event_key' => 'health.campaign.parent_notice',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Health Campaign Notice - {campaign_name}',
                'body_template' => '{message} {student_name} ({class} {section}), Campaign: {campaign_name} on {campaign_date} at {venue}. Consent: {consent_status_label}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'organizer_name', 'organizer_type_label', 'doctor_name', 'health_worker_name', 'service_organization', 'consent_required', 'student_name', 'student_code', 'participant_name', 'participant_code', 'class', 'section', 'roll', 'guardian_name', 'guardian_mobile', 'token_number', 'token_code', 'batch_group', 'scheduled_time', 'consent_status_label', 'participation_status_label'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign parent notice (push)
                'event_key' => 'health.campaign.parent_notice',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Health Campaign - {campaign_name}',
                'body_template' => '{message} {student_name} ({class}), Campaign: {campaign_name} on {campaign_date} at {venue}. Consent: {consent_status_label}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'organizer_name', 'organizer_type_label', 'doctor_name', 'health_worker_name', 'service_organization', 'consent_required', 'student_name', 'student_code', 'participant_name', 'participant_code', 'class', 'section', 'roll', 'guardian_name', 'guardian_mobile', 'token_number', 'token_code', 'batch_group', 'scheduled_time', 'consent_status_label', 'participation_status_label'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign student information (push)
                'event_key' => 'health.campaign.student_info',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Health Campaign - {campaign_name}',
                'body_template' => '{message} Campaign: {campaign_name} on {campaign_date} at {campaign_time}, Venue: {venue}, Token: {token_number}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'organizer_name', 'organizer_type_label', 'doctor_name', 'health_worker_name', 'service_organization', 'consent_required', 'student_name', 'student_code', 'participant_name', 'participant_code', 'class', 'section', 'roll', 'guardian_name', 'guardian_mobile', 'token_number', 'token_code', 'batch_group', 'scheduled_time', 'consent_status_label', 'participation_status_label'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign staff assignment (push)
                'event_key' => 'health.campaign.staff_assignment',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Campaign Staff Assignment - {campaign_name}',
                'body_template' => '{message} Campaign: {campaign_name} on {campaign_date} at {campaign_time}, Venue: {venue}, Organizer: {organizer_name}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'organizer_name', 'organizer_type_label', 'doctor_name', 'health_worker_name', 'service_organization', 'consent_required', 'participants_count', 'required_equipment', 'required_medicines', 'submitted_by', 'action'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign staff assignment (email)
                'event_key' => 'health.campaign.staff_assignment',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Campaign Staff Assignment - {campaign_name}',
                'body_template' => "{message}\nCampaign: {campaign_name} ({campaign_code})\nType: {campaign_type_label}\nDate: {campaign_date} {campaign_time}\nVenue: {venue}\nOrganizer: {organizer_name}\nDoctor: {doctor_name}\nHealth Worker: {health_worker_name}\nParticipants: {participants_count}\nSchool: {school_name}",
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'organizer_name', 'organizer_type_label', 'doctor_name', 'health_worker_name', 'service_organization', 'consent_required', 'participants_count', 'required_equipment', 'required_medicines', 'submitted_by', 'action', 'participant_name', 'participant_code'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign reminder (push)
                'event_key' => 'health.campaign.reminder',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Campaign Reminder - {campaign_name}',
                'body_template' => '{message} Campaign: {campaign_name} on {campaign_date} at {campaign_time}, Venue: {venue}. Student: {student_name}, Token: {token_number}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'organizer_name', 'organizer_type_label', 'doctor_name', 'health_worker_name', 'service_organization', 'consent_required', 'student_name', 'student_code', 'participant_name', 'participant_code', 'class', 'section', 'roll', 'guardian_name', 'guardian_mobile', 'token_number', 'token_code', 'batch_group', 'scheduled_time', 'consent_status_label', 'participation_status_label'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign reminder (sms)
                'event_key' => 'health.campaign.reminder',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Campaign Reminder - {campaign_name}',
                'body_template' => '{message} {student_name}: {campaign_name} on {campaign_date} at {campaign_time}, Venue: {venue}, Token: {token_number}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'organizer_name', 'organizer_type_label', 'doctor_name', 'health_worker_name', 'service_organization', 'consent_required', 'student_name', 'student_code', 'participant_name', 'participant_code', 'class', 'section', 'roll', 'guardian_name', 'guardian_mobile', 'token_number', 'token_code', 'batch_group', 'scheduled_time', 'consent_status_label', 'participation_status_label'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign consent reminder (sms)
                'event_key' => 'health.campaign.consent_reminder',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Consent Reminder - {campaign_name}',
                'body_template' => '{message} {student_name}: please submit consent for {campaign_name} on {campaign_date} at {venue}. Primary contact: {guardian_name}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'organizer_name', 'organizer_type_label', 'doctor_name', 'health_worker_name', 'service_organization', 'consent_required', 'student_name', 'student_code', 'participant_name', 'participant_code', 'class', 'section', 'roll', 'guardian_name', 'guardian_mobile', 'token_number', 'token_code', 'batch_group', 'scheduled_time', 'consent_status_label', 'participation_status_label'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign abnormal result parent alert (push)
                'event_key' => 'health.campaign.abnormal_result',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Campaign Health Result - {student_name}',
                'body_template' => '{message} {student_name}: Service: {service_received}, Findings: {findings_status_label}, Details: {findings_details}, Action: {action_required_label}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'student_name', 'student_code', 'participant_name', 'participant_code', 'class', 'section', 'roll', 'guardian_name', 'guardian_mobile', 'service_type', 'service_received', 'findings_status_label', 'findings_details', 'action_required_label', 'result_summary', 'recorded_by_name', 'letter_number', 'letter_type_label', 'findings_summary', 'recommended_action', 'doctor_suggestion'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign abnormal result parent alert (sms)
                'event_key' => 'health.campaign.abnormal_result',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Campaign Health Result - {student_name}',
                'body_template' => '{message} {student_name}: Service: {service_received}, Findings: {findings_status_label}, Action: {action_required_label}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'student_name', 'student_code', 'participant_name', 'participant_code', 'class', 'section', 'roll', 'guardian_name', 'guardian_mobile', 'service_type', 'service_received', 'findings_status_label', 'findings_details', 'action_required_label', 'result_summary', 'recorded_by_name', 'letter_number', 'letter_type_label', 'findings_summary', 'recommended_action', 'doctor_suggestion'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign follow-up notice (push)
                'event_key' => 'health.campaign.followup',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Campaign Follow-up - {student_name}',
                'body_template' => '{message} {student_name}: Follow-up: {followup_type_label}, Priority: {priority_label}, Due: {due_date}, Details: {description}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'student_name', 'student_code', 'participant_name', 'participant_code', 'class', 'section', 'roll', 'guardian_name', 'guardian_mobile', 'followup_type_label', 'priority_label', 'due_date', 'description', 'outcome', 'notes', 'assigned_to_name'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign follow-up notice (sms)
                'event_key' => 'health.campaign.followup',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => 'Campaign Follow-up - {student_name}',
                'body_template' => '{message} {student_name}: Follow-up: {followup_type_label}, Priority: {priority_label}, Due: {due_date}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'student_name', 'student_code', 'participant_name', 'participant_code', 'class', 'section', 'roll', 'guardian_name', 'guardian_mobile', 'followup_type_label', 'priority_label', 'due_date', 'description', 'outcome', 'notes', 'assigned_to_name'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign approval notice (push)
                'event_key' => 'health.campaign.approval',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Campaign {action} - {campaign_name}',
                'body_template' => '{message} Campaign: {campaign_name} ({campaign_code}), Status: {status_label}, By: {submitted_by}. School: {school_name}.',
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'organizer_name', 'organizer_type_label', 'doctor_name', 'health_worker_name', 'service_organization', 'status', 'status_label', 'action', 'submitted_by', 'rejection_reason', 'comments'],
            ],
            [
                // Doc 17 (Health Management 4): Campaign approval notice (email)
                'event_key' => 'health.campaign.approval',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Campaign {action} - {campaign_name}',
                'body_template' => "{message}\nCampaign: {campaign_name} ({campaign_code})\nType: {campaign_type_label}\nDate: {campaign_date}\nVenue: {venue}\nStatus: {status_label}\nAction By: {submitted_by}\nRejection Reason: {rejection_reason}\nComments: {comments}\nSchool: {school_name}",
                'variables' => ['message', 'school_name', 'date', 'time', 'subject', 'campaign_name', 'campaign_code', 'campaign_type', 'campaign_type_label', 'campaign_date', 'campaign_time', 'venue', 'organizer_name', 'organizer_type_label', 'doctor_name', 'health_worker_name', 'service_organization', 'status', 'status_label', 'action', 'submitted_by', 'rejection_reason', 'comments'],
            ],
            [
                // Doc 20 Phase 2: Asset allocated (push)
                'event_key' => 'asset.allocation_assigned',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Asset Allocated - {asset_code}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Assigned To: {location_or_person}. Date: {allocation_date}.',
                'variables' => $assetAllocationVariables,
            ],
            [
                // Doc 20 Phase 2: Asset allocated (email)
                'event_key' => 'asset.allocation_assigned',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Asset Allocated - {asset_code}',
                'body_template' => "{message}\nAsset: {asset_name} ({asset_code})\nType: {allocation_type}\nLocation/Person: {location_or_person}\nAllocation Date: {allocation_date}\nExpected Return: {expected_return_date}\nPurpose: {purpose}\nCondition at Allocation: {condition_at_allocation}\nSchool: {school_name}",
                'variables' => $assetAllocationVariables,
            ],
            [
                // Doc 20 Phase 2: Allocation acknowledgement request (push)
                'event_key' => 'asset.allocation_ack_request',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Acknowledge Asset Receipt - {asset_code}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Please confirm receipt and condition.',
                'variables' => $assetAllocationVariables,
            ],
            [
                // Doc 20 Phase 2: Allocation acknowledgement request (email)
                'event_key' => 'asset.allocation_ack_request',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Acknowledge Asset Receipt - {asset_code}',
                'body_template' => "{message}\nAsset: {asset_name} ({asset_code})\nLocation/Person: {location_or_person}\nAllocation Date: {allocation_date}\nCondition at Allocation: {condition_at_allocation}\nSchool: {school_name}",
                'variables' => $assetAllocationVariables,
            ],
            [
                // Doc 20 Phase 2: Allocation acknowledgement reminder (push)
                'event_key' => 'asset.allocation_ack_reminder',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Reminder: Acknowledge Asset - {asset_code}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Reminder count: {acknowledgement_reminder_count}.',
                'variables' => $assetAllocationVariables,
            ],
            [
                // Doc 20 Phase 2: Allocation acknowledgement reminder (email)
                'event_key' => 'asset.allocation_ack_reminder',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Reminder: Acknowledge Asset - {asset_code}',
                'body_template' => "{message}\nAsset: {asset_name} ({asset_code})\nLocation/Person: {location_or_person}\nAllocation Date: {allocation_date}\nReminder Count: {acknowledgement_reminder_count}\nSchool: {school_name}",
                'variables' => $assetAllocationVariables,
            ],
            [
                // Doc 20 Phase 3: Preventive maintenance schedule due (push)
                'event_key' => 'asset.maintenance_schedule_due',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Preventive Maintenance Due - {asset_code}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Task: {task_name}. Due: {due_date}. Work Order: {work_order_number}. Assigned: {assigned_to}.',
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Preventive maintenance schedule due (email)
                'event_key' => 'asset.maintenance_schedule_due',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Preventive Maintenance Due - {asset_code}',
                'body_template' => "{message}\nAsset: {asset_name} ({asset_code})\nSchedule: {schedule_number}\nTask: {task_name}\nFrequency: {frequency}\nPriority: {priority}\nDue Date: {due_date}\nWork Order: {work_order_number}\nAssigned To: {assigned_to}\nSchool: {school_name}",
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Preventive maintenance overdue escalation (push)
                'event_key' => 'asset.maintenance_schedule_overdue',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Overdue Preventive Maintenance - {asset_code}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Task: {task_name}. Due: {due_date}. Assigned: {assigned_to}.',
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Preventive maintenance overdue escalation (email)
                'event_key' => 'asset.maintenance_schedule_overdue',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Overdue Preventive Maintenance - {asset_code}',
                'body_template' => "{message}\nAsset: {asset_name} ({asset_code})\nSchedule: {schedule_number}\nTask: {task_name}\nDue Date: {due_date}\nPriority: {priority}\nAssigned To: {assigned_to}\nSchool: {school_name}",
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance request submitted (push)
                'event_key' => 'asset.maintenance_request_submitted',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'New Maintenance Request - {request_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Issue: {issue_type}. Urgency: {urgency_label}.',
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance request submitted (email)
                'event_key' => 'asset.maintenance_request_submitted',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'New Maintenance Request - {request_number}',
                'body_template' => "{message}\nRequest: {request_number}\nAsset: {asset_name} ({asset_code})\nIssue Type: {issue_type}\nDescription: {issue_description}\nUrgency: {urgency_label}\nLocation: {asset_location}\nRequested By: {requester_name}\nSLA Due: {sla_due_at}\nSchool: {school_name}",
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance request assigned (push)
                'event_key' => 'asset.maintenance_request_assigned',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Maintenance Request Assigned - {request_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Assigned To: {assigned_to}. SLA Due: {sla_due_at}.',
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance request assigned (email)
                'event_key' => 'asset.maintenance_request_assigned',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Maintenance Request Assigned - {request_number}',
                'body_template' => "{message}\nRequest: {request_number}\nAsset: {asset_name} ({asset_code})\nIssue: {issue_type}\nUrgency: {urgency_label}\nAssigned To: {assigned_to}\nAssignment Type: {assignment_type_label}\nSLA Due: {sla_due_at}\nSchool: {school_name}",
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance status update to requester (push)
                'event_key' => 'asset.maintenance_status_update',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Maintenance Status Update - {request_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Status: {status_label}. Previous: {previous_status_label}.',
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance status update to requester (email)
                'event_key' => 'asset.maintenance_status_update',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Maintenance Status Update - {request_number}',
                'body_template' => "{message}\nRequest: {request_number}\nAsset: {asset_name} ({asset_code})\nStatus: {status_label}\nPrevious Status: {previous_status_label}\nComment: {comment}\nSchool: {school_name}",
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance management critical update (push)
                'event_key' => 'asset.maintenance_management_update',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Maintenance Management Update - {request_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Urgency: {urgency_label}. Status: {status_label}.',
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance management critical update (email)
                'event_key' => 'asset.maintenance_management_update',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Maintenance Management Update - {request_number}',
                'body_template' => "{message}\nRequest: {request_number}\nAsset: {asset_name} ({asset_code})\nIssue: {issue_type}\nUrgency: {urgency_label}\nStatus: {status_label}\nComment: {comment}\nSchool: {school_name}",
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance SLA breach escalation (push)
                'event_key' => 'asset.maintenance_sla_breached',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'SLA Breach Escalation - {request_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). SLA Due: {sla_due_at}. Assigned: {assigned_to}.',
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance SLA breach escalation (email)
                'event_key' => 'asset.maintenance_sla_breached',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'SLA Breach Escalation - {request_number}',
                'body_template' => "{message}\nRequest: {request_number}\nAsset: {asset_name} ({asset_code})\nUrgency: {urgency_label}\nStatus: {status_label}\nSLA Hours: {sla_hours}\nSLA Due: {sla_due_at}\nAssigned To: {assigned_to}\nSchool: {school_name}",
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance cost approval required (push)
                'event_key' => 'asset.maintenance_cost_approval_required',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Maintenance Cost Approval Required - {estimate_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Estimate: {estimate_number}. Total: {estimated_total}. Approver: {required_approval_level}.',
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance cost approval required (email)
                'event_key' => 'asset.maintenance_cost_approval_required',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Maintenance Cost Approval Required - {estimate_number}',
                'body_template' => "{message}\nRequest: {request_number}\nAsset: {asset_name} ({asset_code})\nEstimate: {estimate_number}\nEstimated Total: {estimated_total}\nRequired Approval: {required_approval_level}\nSchool: {school_name}",
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance cost approved (push)
                'event_key' => 'asset.maintenance_cost_approved',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Maintenance Cost Approved - {estimate_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Estimate: {estimate_number}. Approved Total: {estimated_total}.',
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance cost approved (email)
                'event_key' => 'asset.maintenance_cost_approved',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Maintenance Cost Approved - {estimate_number}',
                'body_template' => "{message}\nRequest: {request_number}\nAsset: {asset_name} ({asset_code})\nEstimate: {estimate_number}\nApproved Total: {estimated_total}\nApproved By Level: {required_approval_level}\nSchool: {school_name}",
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance cost re-approval required (push)
                'event_key' => 'asset.maintenance_cost_reapproval_required',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Maintenance Cost Re-approval Required - {estimate_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Estimate: {estimate_number}. Actual Total: {actual_total}. Approver: {required_approval_level}.',
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 3: Maintenance cost re-approval required (email)
                'event_key' => 'asset.maintenance_cost_reapproval_required',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Maintenance Cost Re-approval Required - {estimate_number}',
                'body_template' => "{message}\nRequest: {request_number}\nAsset: {asset_name} ({asset_code})\nEstimate: {estimate_number}\nEstimated Total: {estimated_total}\nActual Total: {actual_total}\nRequired Approval: {required_approval_level}\nSchool: {school_name}",
                'variables' => $assetMaintenanceVariables,
            ],
            [
                // Doc 20 Phase 4: Asset disposal submitted (push)
                'event_key' => 'asset.disposal_submitted',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Asset Disposal Submitted - {disposal_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Type: {disposal_type_label}. Book Value: {current_book_value}. Approver: {approval_level}.',
                'variables' => $assetDisposalVariables,
            ],
            [
                // Doc 20 Phase 4: Asset disposal submitted (email)
                'event_key' => 'asset.disposal_submitted',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Asset Disposal Submitted - {disposal_number}',
                'body_template' => "{message}\nDisposal: {disposal_number}\nAsset: {asset_name} ({asset_code})\nType: {disposal_type_label}\nMethod: {disposal_method}\nDisposal Date: {disposal_date}\nBook Value: {current_book_value}\nEstimated Value: {estimated_value}\nApproval Level: {approval_level}\nSubmitted By: {submitted_by}\nSchool: {school_name}",
                'variables' => $assetDisposalVariables,
            ],
            [
                // Doc 20 Phase 4: Asset disposal approved (push)
                'event_key' => 'asset.disposal_approved',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Asset Disposal Approved - {disposal_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Type: {disposal_type_label}. Decision: {decision}.',
                'variables' => $assetDisposalVariables,
            ],
            [
                // Doc 20 Phase 4: Asset disposal approved (email)
                'event_key' => 'asset.disposal_approved',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Asset Disposal Approved - {disposal_number}',
                'body_template' => "{message}\nDisposal: {disposal_number}\nAsset: {asset_name} ({asset_code})\nType: {disposal_type_label}\nApproval Level: {approval_level}\nDecision: {decision}\nComments: {comments}\nSchool: {school_name}",
                'variables' => $assetDisposalVariables,
            ],
            [
                // Doc 20 Phase 4: Asset disposal rejected (push)
                'event_key' => 'asset.disposal_rejected',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Asset Disposal Rejected - {disposal_number}',
                'body_template' => '{message} Asset: {asset_name} ({asset_code}). Decision: {decision}. Reason: {comments}.',
                'variables' => $assetDisposalVariables,
            ],
            [
                // Doc 20 Phase 4: Asset disposal rejected (email)
                'event_key' => 'asset.disposal_rejected',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Asset Disposal Rejected - {disposal_number}',
                'body_template' => "{message}\nDisposal: {disposal_number}\nAsset: {asset_name} ({asset_code})\nType: {disposal_type_label}\nApproval Level: {approval_level}\nDecision: {decision}\nReason: {comments}\nSchool: {school_name}",
                'variables' => $assetDisposalVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Issue approval requested (push)
                'event_key' => 'certificate.approval.requested',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Certificate Approval Required - {certificate_type}',
                'body_template' => '{message} Type: {certificate_type}. Recipient: {recipient_name}. Requested by: {issued_by}. Approver: {approver_role}. Certificate No: {certificate_number}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Issue approval requested (email)
                'event_key' => 'certificate.approval.requested',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Certificate Approval Required - {certificate_type}',
                'body_template' => "{message}\nCertificate Type: {certificate_type} ({certificate_type_code})\nRecipient: {recipient_name} ({student_code})\nClass: {class_name} {section_name}\nIssue Date: {issue_date}\nCertificate No: {certificate_number}\nApprover Role: {approver_role}\nApprover Roles: {approver_roles}\nRequested By: {issued_by}\nComments: {comments}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Issue approved (push)
                'event_key' => 'certificate.approval.approved',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Certificate Approved - {certificate_type}',
                'body_template' => '{message} Type: {certificate_type}. Recipient: {recipient_name}. Certificate No: {certificate_number}. Status: {status_label}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Issue approved (email)
                'event_key' => 'certificate.approval.approved',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Certificate Approved - {certificate_type}',
                'body_template' => "{message}\nCertificate Type: {certificate_type} ({certificate_type_code})\nRecipient: {recipient_name} ({student_code})\nClass: {class_name} {section_name}\nCertificate No: {certificate_number}\nIssue Date: {issue_date}\nAuthority: {authority_name}\nApproved By: {issued_by}\nComments: {comments}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Issue rejected (push)
                'event_key' => 'certificate.approval.rejected',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Certificate Rejected - {certificate_type}',
                'body_template' => '{message} Type: {certificate_type}. Recipient: {recipient_name}. Reason: {rejection_reason}. Status: {status_label}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Issue rejected (email)
                'event_key' => 'certificate.approval.rejected',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Certificate Rejected - {certificate_type}',
                'body_template' => "{message}\nCertificate Type: {certificate_type} ({certificate_type_code})\nRecipient: {recipient_name} ({student_code})\nClass: {class_name} {section_name}\nCertificate No: {certificate_number}\nRejection Reason: {rejection_reason}\nRejected By: {issued_by}\nComments: {comments}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Request submitted (push)
                'event_key' => 'certificate.request.submitted',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Certificate Request {request_number}',
                'body_template' => '{message} Request: {request_number}. Type: {certificate_type}. Student: {student_name}. Purpose: {purpose}. Estimated Delivery: {estimated_delivery_date}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Request submitted (email)
                'event_key' => 'certificate.request.submitted',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Certificate Request {request_number}',
                'body_template' => "{message}\nRequest No: {request_number}\nCertificate Type: {certificate_type} ({certificate_type_code})\nStudent: {student_name} ({student_code})\nClass: {class_name} {section_name}\nPurpose: {purpose}\nFee: {fee_amount}\nPayment Status: {payment_status_label}\nEstimated Delivery: {estimated_delivery_date}\nSubmitted By: {issued_by}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Request status updated (push)
                'event_key' => 'certificate.request.status',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Certificate Request {request_number} - {status_label}',
                'body_template' => '{message} Request: {request_number}. Status: {status_label}. Certificate No: {certificate_number}. Estimated Delivery: {estimated_delivery_date}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Request status updated (email)
                'event_key' => 'certificate.request.status',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Certificate Request {request_number} - {status_label}',
                'body_template' => "{message}\nRequest No: {request_number}\nCertificate Type: {certificate_type} ({certificate_type_code})\nStudent: {student_name} ({student_code})\nClass: {class_name} {section_name}\nPurpose: {purpose}\nStatus: {status_label}\nCertificate No: {certificate_number}\nFee: {fee_amount}\nPayment Status: {payment_status_label}\nEstimated Delivery: {estimated_delivery_date}\nReason: {reason}\nComments: {comments}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Bulk issue completed (push)
                'event_key' => 'certificate.bulk.completed',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Bulk Certificate Batch {batch_number} - {status_label}',
                'body_template' => '{message} Batch: {batch_number} ({batch_title}). Type: {certificate_type}. Total: {total_items}, Issued: {issued_items}, Pending Approval: {pending_approval_items}, Scheduled: {scheduled_items}, Failed: {failed_items}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Bulk issue completed (email)
                'event_key' => 'certificate.bulk.completed',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Bulk Certificate Batch {batch_number} - {status_label}',
                'body_template' => "{message}\nBatch: {batch_number} - {batch_title}\nCertificate Type: {certificate_type} ({certificate_type_code})\nIssue Date: {issue_date}\nStatus: {status_label}\nTotal Items: {total_items}\nIssued: {issued_items}\nPending Approval: {pending_approval_items}\nScheduled: {scheduled_items}\nFailed: {failed_items}\nCompleted By: {issued_by}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Certificate issued (push)
                'event_key' => 'certificate.issued',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Certificate Issued - {certificate_type}',
                'body_template' => '{message} Type: {certificate_type}. Recipient: {recipient_name}. Certificate No: {certificate_number}. Issue Date: {issue_date}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Certificate issued (email)
                'event_key' => 'certificate.issued',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Certificate Issued - {certificate_type}',
                'body_template' => "{message}\nCertificate Type: {certificate_type} ({certificate_type_code})\nRecipient: {recipient_name} ({student_code})\nClass: {class_name} {section_name}\nCertificate No: {certificate_number}\nIssue Date: {issue_date}\nAuthority: {authority_name}\nIssued By: {issued_by}\nRequest No: {request_number}\nPurpose: {purpose}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Certificate distributed (push)
                'event_key' => 'certificate.distributed',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Certificate Distributed - {batch_number}',
                'body_template' => '{message} Batch: {batch_number}. Type: {certificate_type}. Distribution: {distribution_type}. Delivered: {delivered_count}, Failed: {failed_count}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 (Certificate Management 3): Certificate distributed (email)
                'event_key' => 'certificate.distributed',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Certificate Distributed - {batch_number}',
                'body_template' => "{message}\nBatch: {batch_number} - {batch_title}\nCertificate Type: {certificate_type}\nRecipient: {recipient_name}\nCertificate No: {certificate_number}\nDistribution: {distribution_type}\nDelivered: {delivered_count}\nFailed: {failed_count}\nDistributed By: {issued_by}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 Phase 3: Repeated fake verification attempt (push)
                'event_key' => 'certificate.verification.fake_attempt',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Fake Certificate Verification Attempt - {certificate_number}',
                'body_template' => '{message} Certificate: {certificate_number}. Attempts: {attempt_count}. IP: {verifier_ip}. Location: {verifier_location}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 Phase 3: Repeated fake verification attempt (email)
                'event_key' => 'certificate.verification.fake_attempt',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Fake Certificate Verification Attempt - {certificate_number}',
                'body_template' => "{message}\nCertificate No: {certificate_number}\nCertificate Type: {certificate_type}\nRecipient: {recipient_name}\nAttempts: {attempt_count}\nMethod: {verification_method}\nIP: {verifier_ip}\nLocation: {verifier_location}\nDevice: {verifier_device} / {verifier_browser}\nReason: {reason}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 Phase 3: Suspicious certificate report (push)
                'event_key' => 'certificate.verification.suspicious_report',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Suspicious Certificate Report - {certificate_number}',
                'body_template' => '{message} Certificate: {certificate_number}. Reason: {report_reason_label}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 Phase 3: Suspicious certificate report (email)
                'event_key' => 'certificate.verification.suspicious_report',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Suspicious Certificate Report - {certificate_number}',
                'body_template' => "{message}\nCertificate No: {certificate_number}\nCertificate Type: {certificate_type}\nRecipient: {recipient_name}\nReport Reason: {report_reason_label}\nDescription: {report_description}\nReporter: {reporter_name} ({reporter_email}, {reporter_phone})\nIP: {verifier_ip}\nLocation: {verifier_location}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 Phase 3: New location verification alert (push)
                'event_key' => 'certificate.verification.new_location',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{alert_title}',
                'body_template' => '{alert_message}',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 Phase 3: New location verification alert (email)
                'event_key' => 'certificate.verification.new_location',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{alert_title}',
                'body_template' => "{alert_message}\nCertificate No: {certificate_number}\nCertificate Type: {certificate_type}\nRecipient: {recipient_name}\nMethod: {verification_method}\nLocation: {location}\nDevice: {verifier_device} / {verifier_browser}\nTime: {date} {time}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 Phase 3: Certificate revoked (push)
                'event_key' => 'certificate.revoked',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Certificate Revoked - {certificate_number}',
                'body_template' => '{message} Certificate: {certificate_number}. Revocation Record: {revocation_certificate_number}.',
                'variables' => $certificateVariables,
            ],
            [
                // Doc 18 Phase 3: Certificate revoked (email)
                'event_key' => 'certificate.revoked',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Certificate Revoked - {certificate_number}',
                'body_template' => "{message}\nCertificate No: {certificate_number}\nCertificate Type: {certificate_type}\nRecipient: {recipient_name}\nIssue Date: {issue_date}\nReason: {reason}\nRevocation Record: {revocation_certificate_number}\nRevocation Date: {revocation_date}\nRevoked By: {revoked_by}\nSchool: {school_name}",
                'variables' => $certificateVariables,
            ],
            [
                // Doc 19 Phase 1: New alumni registered (push)
                'event_key' => 'alumni.registered',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'New Alumni Registered - {alumni_name}',
                'body_template' => '{message} Alumni ID: {alumni_id}. School ID: {school_student_id}. Batch: {batch_name}.',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: New alumni registered (email)
                'event_key' => 'alumni.registered',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'New Alumni Registered - {alumni_name}',
                'body_template' => "{message}\nAlumni ID: {alumni_id}\nSchool ID: {school_student_id}\nGraduation Year: {graduation_year}\nBatch: {batch_name}\nSource: {source}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Incomplete profile reminder (sms)
                'event_key' => 'alumni.profile_incomplete_reminder',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{alumni_name} ({alumni_id}), your alumni profile is {profile_completion_percent}% complete. {message} - {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Incomplete profile reminder (email)
                'event_key' => 'alumni.profile_incomplete_reminder',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Complete Your Alumni Profile - {alumni_name}',
                'body_template' => "{message}\nAlumni ID: {alumni_id}\nProfile Completion: {profile_completion_percent}% ({profile_completion_label})\nMissing Fields: {missing_fields}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Contact verification link (email)
                'event_key' => 'alumni.contact_verification',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Verify Your Alumni Contact Email',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nVerification Link: {verification_url}\nExpires: {expiry_date}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Contact verification OTP (sms)
                'event_key' => 'alumni.contact_verification',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{message} OTP: {otp_code}. Expires in {expiry_minutes} minutes. {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Contact verified (push)
                'event_key' => 'alumni.contact_verified',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Alumni Contact Verified - {alumni_name}',
                'body_template' => '{message} Channel: {channel}. Target: {target}.',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Contact verified (email)
                'event_key' => 'alumni.contact_verified',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Alumni Contact Verified - {alumni_name}',
                'body_template' => "{message}\nAlumni ID: {alumni_id}\nChannel: {channel}\nTarget: {target}\nTime: {date} {time}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Annual verification request (email)
                'event_key' => 'alumni.annual_verification_request',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Annual Alumni Verification - {alumni_name}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nVerification Link: {verification_url}\nExpires: {expiry_date}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Annual verification request (sms)
                'event_key' => 'alumni.annual_verification_request',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{message} Code: {otp_code}. Expires in {expiry_minutes} minutes. {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Annual verification campaign completed (push)
                'event_key' => 'alumni.annual_verification_campaign_completed',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Annual Verification Campaign Completed - {campaign_title}',
                'body_template' => '{message} Year: {campaign_year}. Target: {target_count}, Sent: {sent_count}, Verified: {verified_count}.',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Annual verification campaign completed (email)
                'event_key' => 'alumni.annual_verification_campaign_completed',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Annual Verification Campaign Completed - {campaign_title}',
                'body_template' => "{message}\nCampaign: {campaign_title} ({campaign_year})\nTarget: {target_count}\nSent: {sent_count}\nVerified: {verified_count}\nCompleted: {date}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Mass update request (email)
                'event_key' => 'alumni.mass_update_request',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nBatch: {batch_name}\nCampaign: {campaign_title}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Mass update campaign sent (push)
                'event_key' => 'alumni.mass_update_campaign_sent',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Mass Update Campaign Sent - {campaign_title}',
                'body_template' => '{message} Channel: {channel}. Recipients: {recipient_count}, Sent: {sent_count}, Failed: {failed_count}, Skipped: {skipped_count}.',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Mass update campaign sent (email)
                'event_key' => 'alumni.mass_update_campaign_sent',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Mass Update Campaign Sent - {campaign_title}',
                'body_template' => "{message}\nCampaign: {campaign_title}\nChannel: {channel}\nRecipients: {recipient_count}\nSent: {sent_count}\nFailed: {failed_count}\nSkipped: {skipped_count}\nDate: {date}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Batch communication (email)
                'event_key' => 'alumni.batch_message',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => "{message}\nBatch: {batch_name}\nType: {communication_type}\nAlumni: {alumni_name} ({alumni_id})\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Batch communication (sms)
                'event_key' => 'alumni.batch_message',
                'channel' => 'sms',
                'language' => 'bn',
                'subject' => null,
                'body_template' => '{message} Batch: {batch_name}. {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Batch communication (push)
                'event_key' => 'alumni.batch_message',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => '{subject}',
                'body_template' => '{message} ({batch_name})',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Batch communication sent (push)
                'event_key' => 'alumni.batch_message_sent',
                'channel' => 'push',
                'language' => 'bn',
                'subject' => 'Batch Communication Sent - {batch_name}',
                'body_template' => '{message} Type: {communication_type}. Recipients: {recipient_count}, Sent: {sent_count}, Failed: {failed_count}.',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 1: Batch communication sent (email)
                'event_key' => 'alumni.batch_message_sent',
                'channel' => 'email',
                'language' => 'bn',
                'subject' => 'Batch Communication Sent - {batch_name}',
                'body_template' => "{message}\nBatch: {batch_name}\nType: {communication_type}\nChannel: {channel}\nRecipients: {recipient_count}\nSent: {sent_count}\nFailed: {failed_count}\nDate: {date}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Alumni portal welcome & activation email
                'event_key' => 'alumni.welcome',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Welcome to the Alumni Portal - {alumni_name}',
                'body_template' => "{message}\nAlumni ID: {alumni_id}\nActivation Link: {activation_url}\nProfile: {profile_url}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Account activation OTP (email)
                'event_key' => 'alumni.activation_otp',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Activate Your Alumni Portal Account - {otp_code}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nActivation Code: {activation_code}\nOTP: {otp_code}\nExpires In: {expiry_minutes} minutes ({expiry_date})\nProfile: {profile_url}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Account activation OTP (sms)
                'event_key' => 'alumni.activation_otp',
                'channel' => 'sms',
                'language' => 'en',
                'subject' => null,
                'body_template' => '{message} OTP: {otp_code}. Expires in {expiry_minutes} minutes. {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Mobile login OTP (sms)
                'event_key' => 'alumni.login_otp',
                'channel' => 'sms',
                'language' => 'en',
                'subject' => null,
                'body_template' => '{message} OTP: {otp_code}. Expires in {expiry_minutes} minutes. {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Two-factor authentication code (email)
                'event_key' => 'alumni.two_factor',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Alumni Portal Two-Factor Code - {otp_code}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nLogin Method: {login_method}\nOTP: {otp_code}\nExpires In: {expiry_minutes} minutes ({expiry_date})\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Two-factor authentication code (sms)
                'event_key' => 'alumni.two_factor',
                'channel' => 'sms',
                'language' => 'en',
                'subject' => null,
                'body_template' => '{message} OTP: {otp_code}. Expires in {expiry_minutes} minutes. {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Password reset recovery (email)
                'event_key' => 'alumni.password_reset',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Reset Your Alumni Portal Password',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nReset Link: {reset_url}\nOTP: {otp_code}\nExpires In: {expiry_minutes} minutes ({expiry_date})\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Password reset recovery (sms)
                'event_key' => 'alumni.password_reset',
                'channel' => 'sms',
                'language' => 'en',
                'subject' => null,
                'body_template' => '{message} OTP: {otp_code}. Expires in {expiry_minutes} minutes. {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Suspicious login alert (email)
                'event_key' => 'alumni.suspicious_login_alert',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Suspicious Login Alert - {alumni_name}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nTime: {login_time}\nIP: {login_ip}\nDevice: {device}\nMethod: {login_method}\nReason: {suspicious_reason}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Suspicious login alert (sms)
                'event_key' => 'alumni.suspicious_login_alert',
                'channel' => 'sms',
                'language' => 'en',
                'subject' => null,
                'body_template' => '{message} Time: {login_time}. IP: {login_ip}. {suspicious_reason} {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Date of birth change verification (email)
                'event_key' => 'alumni.dob_verification',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Verify Your Date of Birth - {otp_code}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nVerification Code: {otp_code}\nExpires In: {expiry_minutes} minutes ({expiry_date})\nProfile: {profile_url}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Date of birth change verification (sms)
                'event_key' => 'alumni.dob_verification',
                'channel' => 'sms',
                'language' => 'en',
                'subject' => null,
                'body_template' => '{message} Code: {otp_code}. Expires in {expiry_minutes} minutes. {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Connection request received (email)
                'event_key' => 'alumni.connection_request',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'New Alumni Connection Request - {requester_name}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nRequester: {requester_name}\nMessage: {connection_message}\nConnections: {profile_url}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Connection request accepted (email)
                'event_key' => 'alumni.connection_accepted',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Connection Request Accepted - {requester_name}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nAccepted By: {requester_name}\nConnections: {profile_url}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: New alumni message (email)
                'event_key' => 'alumni.new_message',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'New Alumni Message - {thread_title}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nFrom: {sender_name}\nThread: {thread_title}\nPreview: {message_preview}\nMessages: {profile_url}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Event invitation (email)
                'event_key' => 'alumni.event_invitation',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Alumni Event Invitation - {event_title}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nEvent: {event_title}\nType: {event_type}\nDate: {event_date}\nTime: {event_time}\nVenue: {event_venue}\nRSVP Deadline: {rsvp_deadline}\nEvent Page: {profile_url}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Event RSVP reminder (email)
                'event_key' => 'alumni.event_rsvp_reminder',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'RSVP Reminder - {event_title}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nEvent: {event_title}\nType: {event_type}\nDate: {event_date}\nTime: {event_time}\nVenue: {event_venue}\nRSVP Deadline: {rsvp_deadline}\nCurrent RSVP: {rsvp_status}\nEvent Page: {profile_url}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Badge earned (email)
                'event_key' => 'alumni.badge_earned',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Alumni Badge Earned - {badge_name}',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nBadge: {badge_name}\nDescription: {badge_description}\nBadges: {profile_url}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Account deletion request received (email)
                'event_key' => 'alumni.account_deletion_requested',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Alumni Account Deletion Request Received',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nStatus: {account_status}\nReason: {reason}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Account deactivated (email)
                'event_key' => 'alumni.account_deactivated',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Alumni Account Deactivated',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nStatus: {account_status}\nReason: {reason}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 2: Account reactivated (email)
                'event_key' => 'alumni.account_reactivated',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Alumni Account Reactivated',
                'body_template' => "{message}\nAlumni: {alumni_name} ({alumni_id})\nStatus: {account_status}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 3: Donation receipt (email)
                'event_key' => 'alumni.donation_receipt',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Donation Receipt {donation_receipt_number} - {donation_campaign}',
                'body_template' => "{message}\nReceipt No: {donation_receipt_number}\nDonation No: {donation_number}\nCampaign: {donation_campaign}\nAmount: BDT {donation_amount}\nPayment Method: {donation_payment_method}\nTransaction ID: {donation_transaction_id}\nDate: {donation_date}\nVerify: {donation_verify_url}\nReceipt: {receipt_url}\nSchool: {school_name}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 3: Donation receipt (sms)
                'event_key' => 'alumni.donation_receipt',
                'channel' => 'sms',
                'language' => 'en',
                'subject' => null,
                'body_template' => 'Donation receipt {donation_receipt_number} for BDT {donation_amount} ({donation_campaign}). Thank you! {school_name}',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 3: Donation receipt (push)
                'event_key' => 'alumni.donation_receipt',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Donation Receipt - {donation_receipt_number}',
                'body_template' => '{message} ({donation_campaign})',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 3: Campaign milestone reached (email)
                'event_key' => 'alumni.donation_milestone',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Milestone Reached - {campaign_title} ({milestone_percent}%)',
                'body_template' => "{message}\nCampaign: {campaign_title}\nMilestone: {milestone_percent}%\nRaised: BDT {raised_amount} of BDT {target_amount}\nDonors: {donor_count}\nCampaign Page: {campaign_url}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 3: Campaign milestone reached (push)
                'event_key' => 'alumni.donation_milestone',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Milestone Reached - {campaign_title}',
                'body_template' => '{message} ({campaign_title} - {milestone_percent}%)',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 4: Newsletter published (email)
                'event_key' => 'alumni.newsletter',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Alumni Newsletter - {newsletter_title}',
                'body_template' => "{message}\nNewsletter: {newsletter_title}\nSummary: {newsletter_summary}\nFrequency: {newsletter_frequency}\nEdition: {newsletter_edition}\nRead Online: {newsletter_url}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 4: Newsletter published (push)
                'event_key' => 'alumni.newsletter',
                'channel' => 'push',
                'language' => 'en',
                'subject' => '{newsletter_title}',
                'body_template' => '{message} ({newsletter_summary})',
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 4: Reunion registration confirmed (email)
                'event_key' => 'alumni.reunion_registration',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Reunion Registration Confirmed - {reunion_title}',
                'body_template' => "{message}\nReunion: {reunion_title}\nType: {reunion_type}\nDate: {reunion_date}\nTime: {reunion_time}\nVenue: {reunion_venue}\nRegistration No: {reunion_registration_number}\nFee: BDT {reunion_fee}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 4: Mentor application status (email)
                'event_key' => 'alumni.mentor_application_status',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Mentor Application Status - {mentor_status}',
                'body_template' => "{message}\nMentor: {mentor_name}\nStatus: {mentor_status}\nReview Note: {review_note}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 4: Mentorship request received (email)
                'event_key' => 'alumni.mentorship_request',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'New Mentorship Request - {mentee_name}',
                'body_template' => "{message}\nMentor: {mentor_name}\nMentee: {mentee_name}\nType: {mentorship_type}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 4: Mentorship status updated (email)
                'event_key' => 'alumni.mentorship_status',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Mentorship Status - {mentorship_status}',
                'body_template' => "{message}\nMentor: {mentor_name}\nMentee: {mentee_name}\nType: {mentorship_type}\nStatus: {mentorship_status}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 19 Phase 4: Success story status updated (email)
                'event_key' => 'alumni.story_status',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Success Story Status - {story_status}',
                'body_template' => "{message}\nAlumni: {alumni_name}\nStory: {story_title}\nStatus: {story_status}\nReview Note: {review_note}\nStory Link: {story_url}\nSchool: {school_name}\nDate: {date}",
                'variables' => $alumniVariables,
            ],
            [
                // Doc 22 Phase 1: Student submitted homework (push)
                'event_key' => 'homework.submitted',
                'channel' => 'push',
                'language' => 'en',
                'subject' => 'Homework Submitted - {homework_title}',
                'body_template' => "{student_name} ({student_id}) submitted homework: {homework_title}. Subject: {subject_name}. Submitted At: {submitted_at}. Late: {is_late}.",
                'variables' => ['student_name', 'student_id', 'homework_title', 'subject_name', 'submitted_at', 'is_late'],
            ],
            [
                // Doc 22 Phase 1: Student submitted homework (email)
                'event_key' => 'homework.submitted',
                'channel' => 'email',
                'language' => 'en',
                'subject' => 'Homework Submitted - {homework_title}',
                'body_template' => "{student_name} ({student_id}) submitted homework: {homework_title}.\nSubject: {subject_name}\nSubmitted At: {submitted_at}\nLate: {is_late}",
                'variables' => ['student_name', 'student_id', 'homework_title', 'subject_name', 'submitted_at', 'is_late'],
            ],
        ];

        foreach ($templates as $template) {
            NotificationTemplate::firstOrCreate(
                [
                    'tenant_id' => null,
                    'event_key' => $template['event_key'],
                    'channel' => $template['channel'],
                    'language' => $template['language'],
                ],
                $template + ['is_active' => true, 'status' => 'active']
            );
        }
    }
}
