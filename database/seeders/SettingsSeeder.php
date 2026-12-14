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
