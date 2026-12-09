<?php

namespace Database\Seeders;

use App\Models\NotificationTriggerRule;
use Illuminate\Database\Seeder;

/**
 * Module 48 — platform default trigger rules (tenant_id = NULL → সব tenant এর fallback)।
 * Tenant নিজের rule বানালে সেটাই priority পায়।
 */
class NotificationEngineSeeder extends Seeder
{
    public function run(): void
    {
        $rules = [
            [
                'rule_name' => 'Absent Guardian Alert',
                'event_key' => 'attendance.absent',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'normal',
                'cooldown_minutes' => 240, // একই student এ ৪ ঘণ্টায় একবার
                'quiet_hours' => ['enabled' => true, 'start' => '21:00', 'end' => '07:00'],
            ],
            [
                'rule_name' => 'Fee Due Reminder',
                'event_key' => 'fee.reminder',
                'channels' => ['sms', 'push', 'email'],
                'audience' => ['type' => 'parents'],
                'priority' => 'normal',
                'cooldown_minutes' => 720, // ১২ ঘণ্টা
                'quiet_hours' => ['enabled' => true, 'start' => '21:00', 'end' => '08:00'],
            ],
            [
                'rule_name' => 'Payment Confirmation',
                'event_key' => 'fee.payment.received',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'normal',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Result Published Alert',
                'event_key' => 'result.published',
                'channels' => ['sms', 'push', 'email'],
                'audience' => ['type' => 'parents'],
                'priority' => 'high',
                'cooldown_minutes' => 60,
                'quiet_hours' => ['enabled' => true, 'start' => '22:00', 'end' => '07:00'],
            ],
            [
                'rule_name' => 'Exam Reminder',
                'event_key' => 'exam.reminder',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'normal',
                'cooldown_minutes' => 720,
                'quiet_hours' => ['enabled' => true, 'start' => '20:00', 'end' => '07:00'],
            ],
            [
                'rule_name' => 'Emergency Broadcast',
                'event_key' => 'emergency.alert',
                'channels' => ['sms', 'push', 'email', 'whatsapp'],
                'audience' => ['type' => 'all'],
                'priority' => 'high',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false], // high priority — quiet hours bypass
            ],
            [
                'rule_name' => 'Notice Board Push',
                'event_key' => 'notice.published',
                'channels' => ['push', 'email'],
                'audience' => ['type' => 'all'],
                'priority' => 'low',
                'cooldown_minutes' => 60,
                'quiet_hours' => ['enabled' => true, 'start' => '20:00', 'end' => '08:00'],
            ],
            [
                'rule_name' => 'Homework Assignment Push',
                'event_key' => 'homework.assigned',
                'channels' => ['push', 'whatsapp'],
                'audience' => ['type' => 'students'],
                'priority' => 'low',
                'cooldown_minutes' => 60,
                'quiet_hours' => ['enabled' => true, 'start' => '20:00', 'end' => '07:00'],
            ],
            [
                'rule_name' => 'Library Book Due',
                'event_key' => 'library.due',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'students'],
                'priority' => 'low',
                'cooldown_minutes' => 1440, // দিনে একবার
                'quiet_hours' => ['enabled' => true, 'start' => '20:00', 'end' => '08:00'],
            ],
            [
                'rule_name' => 'Transport Bus Alert',
                'event_key' => 'bus.alert',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'high',
                'cooldown_minutes' => 30,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Bill Generated Notification',
                'event_key' => 'fee.bill.generated',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'normal',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => true, 'start' => '21:00', 'end' => '08:00'],
            ],
            [
                'rule_name' => 'Result Published — Student',
                'event_key' => 'result.published',
                'channels' => ['push', 'email'],
                'audience' => ['type' => 'students'],
                'priority' => 'normal',
                'cooldown_minutes' => 60,
                'quiet_hours' => ['enabled' => true, 'start' => '22:00', 'end' => '07:00'],
            ],
            [
                'rule_name' => 'Regularization Approved',
                'event_key' => 'attendance.regularized',
                'channels' => ['push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'normal',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Transport Assigned — Parent',
                'event_key' => 'transport.assigned',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'normal',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Transport Assigned — Student',
                'event_key' => 'transport.assigned',
                'channels' => ['push'],
                'audience' => ['type' => 'students'],
                'priority' => 'normal',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Vehicle Document Expiry Alert',
                'event_key' => 'transport.document.expiring',
                'channels' => ['sms', 'email', 'push'],
                'audience' => ['type' => 'roles', 'role_slugs' => ['school_admin', 'transport_manager']],
                'priority' => 'high',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Driver License Expiry Alert',
                'event_key' => 'transport.license.expiring',
                'channels' => ['sms', 'email', 'push'],
                'audience' => ['type' => 'roles', 'role_slugs' => ['school_admin', 'transport_manager']],
                'priority' => 'high',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Driver Medical Fitness Expiry Alert',
                'event_key' => 'transport.medical.expiring',
                'channels' => ['sms', 'email', 'push'],
                'audience' => ['type' => 'roles', 'role_slugs' => ['school_admin', 'transport_manager']],
                'priority' => 'high',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Trip Started — Manager',
                'event_key' => 'transport.trip.started',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'roles', 'role_slugs' => ['school_admin', 'transport_manager']],
                'priority' => 'normal',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Student Boarding — Parent',
                'event_key' => 'transport.boarding',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'high',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Student Dropping — Parent',
                'event_key' => 'transport.dropping',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'high',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Student Not Boarded — Parent',
                'event_key' => 'transport.student.absent',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'high',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Trip Delay — Parent',
                'event_key' => 'transport.trip.delay',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'high',
                'cooldown_minutes' => 30,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Trip Cancelled — Parent',
                'event_key' => 'transport.trip.cancelled',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'high',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Bus Approaching Stop — Parent',
                'event_key' => 'transport.bus.approaching',
                'channels' => ['push'],
                'audience' => ['type' => 'parents'],
                'priority' => 'normal',
                'cooldown_minutes' => 10,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Driver Absent — Manager',
                'event_key' => 'transport.driver.absent',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'roles', 'role_slugs' => ['school_admin', 'transport_manager']],
                'priority' => 'high',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Fuel Anomaly — Admin',
                'event_key' => 'transport.fuel.anomaly',
                'channels' => ['email', 'push'],
                'audience' => ['type' => 'roles', 'role_slugs' => ['school_admin', 'transport_manager']],
                'priority' => 'high',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Maintenance Due — Admin',
                'event_key' => 'transport.maintenance.due',
                'channels' => ['sms', 'push'],
                'audience' => ['type' => 'roles', 'role_slugs' => ['school_admin', 'transport_manager']],
                'priority' => 'normal',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => false],
            ],
            [
                'rule_name' => 'Rent Invoice Overdue — Admin',
                'event_key' => 'transport.rent.overdue',
                'channels' => ['sms', 'email'],
                'audience' => ['type' => 'roles', 'role_slugs' => ['school_admin', 'transport_manager']],
                'priority' => 'normal',
                'cooldown_minutes' => 0,
                'quiet_hours' => ['enabled' => true, 'start' => '21:00', 'end' => '08:00'],
            ],
        ];

        foreach ($rules as $rule) {
            NotificationTriggerRule::firstOrCreate(
                [
                    'tenant_id' => null,
                    'event_key' => $rule['event_key'],
                    'rule_name' => $rule['rule_name'],
                ],
                $rule + ['is_active' => true, 'status' => 'active']
            );
        }
    }
}
