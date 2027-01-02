<?php

namespace App\Services\Notifications;

use App\Models\NotificationTriggerRule;
use App\Models\NotificationUnsubscribe;
use App\Models\Student;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Module 48 — Central Notification Hub।
 *
 * যেকোনো Module থেকে একটা মাত্র কল:
 *   app(NotificationEngine::class)->trigger($tenantId, 'fee.reminder', $variables, $context);
 *
 * Flow: event → trigger rules → audience resolve → unsubscribe/cooldown/quiet-hours check
 *       → NotificationDispatchService::queue() (template + channel matrix + user preference)
 *       → scheduler command পাঠায়।
 */
class NotificationEngine
{
    /** সিস্টেমের জানা event registry (trigger rule তৈরির সময় সাজেশন হিসেবে কাজ করে)। */
    public const EVENT_REGISTRY = [
        ['event_key' => 'attendance.absent', 'label' => 'Attendance — অনুপস্থিতি Alert', 'channels' => ['sms', 'push', 'email']],
        ['event_key' => 'attendance.regularized', 'label' => 'Attendance — Regularization', 'channels' => ['push']],
        ['event_key' => 'fee.bill.generated', 'label' => 'Fee — Bill Generate', 'channels' => ['sms', 'push']],
        ['event_key' => 'fee.reminder', 'label' => 'Fee — বাকি/Due Reminder', 'channels' => ['sms', 'email', 'push']],
        ['event_key' => 'fee.payment.received', 'label' => 'Fee — Payment Confirmation', 'channels' => ['sms', 'push']],
        ['event_key' => 'exam.reminder', 'label' => 'Exam — পরীক্ষার Reminder', 'channels' => ['sms', 'push']],
        ['event_key' => 'result.published', 'label' => 'Result — ফলাফল প্রকাশ', 'channels' => ['sms', 'push', 'email']],
        ['event_key' => 'homework.assigned', 'label' => 'Homework — নতুন Assignment', 'channels' => ['push', 'whatsapp']],
        ['event_key' => 'homework.submitted', 'label' => 'Homework — Student Submission', 'channels' => ['push', 'email']],
        ['event_key' => 'notice.published', 'label' => 'Notice Board — নতুন Notice', 'channels' => ['push', 'email', 'whatsapp']],
        ['event_key' => 'library.due', 'label' => 'Library - Book Due Reminder', 'channels' => ['sms', 'push']],
        ['event_key' => 'library.digital.available', 'label' => 'Library - Digital Resource Available (Queue)', 'channels' => ['sms', 'push']],
        ['event_key' => 'library.reservation.expiry', 'label' => 'Library - Reservation Expiry Reminder', 'channels' => ['sms', 'push']],
        ['event_key' => 'library.book.issued', 'label' => 'Library - Book Issued', 'channels' => ['sms', 'push']],
        ['event_key' => 'library.book.renewed', 'label' => 'Library - Book Renewed', 'channels' => ['sms', 'push']],
        ['event_key' => 'library.reservation.available', 'label' => 'Library - Reserved Book Available', 'channels' => ['sms', 'push']],
        ['event_key' => 'library.reservation.confirmed', 'label' => 'Library - Reservation Confirmed (Queue)', 'channels' => ['sms', 'push']],
        ['event_key' => 'library.overdue', 'label' => 'Library - Overdue Book Reminder', 'channels' => ['sms', 'push']],
        ['event_key' => 'library.overdue.admin', 'label' => 'Library - Overdue Admin Alert (7 Days)', 'channels' => ['push', 'email']],
        ['event_key' => 'library.overdue.parent', 'label' => 'Library - Overdue Parent Alert (14 Days)', 'channels' => ['sms', 'push']],
        ['event_key' => 'bus.alert', 'label' => 'Transport — Bus Alert', 'channels' => ['sms', 'push']],
        ['event_key' => 'transport.assigned', 'label' => 'Transport — Student Assignment (Route/Stop/Pickup)', 'channels' => ['sms', 'push']],
        ['event_key' => 'transport.document.expiring', 'label' => 'Transport — Vehicle Document Expiry (60/30/7)', 'channels' => ['sms', 'email', 'push']],
        ['event_key' => 'transport.license.expiring', 'label' => 'Transport — Driver License Expiry (60/30/7)', 'channels' => ['sms', 'email', 'push']],
        ['event_key' => 'transport.medical.expiring', 'label' => 'Transport — Driver Medical Fitness Expiry', 'channels' => ['sms', 'email', 'push']],
        ['event_key' => 'transport.trip.started', 'label' => 'Transport — Trip Start (Manager)', 'channels' => ['sms', 'push']],
        ['event_key' => 'transport.boarding', 'label' => 'Transport — Student Boarding (Real-time)', 'channels' => ['sms', 'push']],
        ['event_key' => 'transport.dropping', 'label' => 'Transport — Student Dropping (Real-time)', 'channels' => ['sms', 'push']],
        ['event_key' => 'transport.student.absent', 'label' => 'Transport — Student Not Boarded', 'channels' => ['sms', 'push']],
        ['event_key' => 'transport.trip.delay', 'label' => 'Transport — Trip Delay', 'channels' => ['sms', 'push']],
        ['event_key' => 'transport.trip.cancelled', 'label' => 'Transport — Trip Cancelled', 'channels' => ['sms', 'push']],
        ['event_key' => 'transport.bus.approaching', 'label' => 'Transport — Bus Approaching Stop', 'channels' => ['push']],
        ['event_key' => 'transport.driver.absent', 'label' => 'Transport — Driver Absent (Manager)', 'channels' => ['sms', 'push']],
        ['event_key' => 'transport.fuel.anomaly', 'label' => 'Transport — Fuel Anomaly / Theft Signal', 'channels' => ['email', 'push']],
        ['event_key' => 'transport.maintenance.due', 'label' => 'Transport — Maintenance Due', 'channels' => ['sms', 'push']],
        ['event_key' => 'transport.rent.overdue', 'label' => 'Transport — Rent Invoice Overdue', 'channels' => ['sms', 'email']],
        ['event_key' => 'hostel.application.submitted', 'label' => 'Hostel — Seat Application Submitted', 'channels' => ['push']],
        ['event_key' => 'hostel.allocation.assigned', 'label' => 'Hostel — Room Allotment (Student+Parent)', 'channels' => ['sms', 'push']],
        ['event_key' => 'hostel.attendance.absent', 'label' => 'Hostel — Roll Call Absent (Parent+Admin)', 'channels' => ['sms', 'push']],
        ['event_key' => 'hostel.outpass.requested', 'label' => 'Hostel — Out Pass Parent Confirmation', 'channels' => ['sms', 'push']],
        ['event_key' => 'hostel.outpass.approved', 'label' => 'Hostel — Out Pass Approved', 'channels' => ['sms', 'push']],
        ['event_key' => 'hostel.outpass.returned', 'label' => 'Hostel — Student Returned', 'channels' => ['sms', 'push']],
        ['event_key' => 'hostel.outpass.overdue', 'label' => 'Hostel — Out Pass Late Return (Escalation)', 'channels' => ['sms', 'push']],
        ['event_key' => 'hostel.violation.recorded', 'label' => 'Hostel — Rule Violation Recorded', 'channels' => ['sms', 'push']],
        ['event_key' => 'hostel.warning.issued', 'label' => 'Hostel — Warning Issued (Parent)', 'channels' => ['sms', 'push']],
        ['event_key' => 'hostel.repair.resolved', 'label' => 'Hostel — Repair Resolved (Student Confirm)', 'channels' => ['push']],
        ['event_key' => 'canteen.menu.published', 'label' => 'Canteen — Daily Menu Published (Student+Parent)', 'channels' => ['push']],
        ['event_key' => 'canteen.mealplan.published', 'label' => 'Canteen — Weekly Meal Plan Published (Parent)', 'channels' => ['push']],
        ['event_key' => 'canteen.wallet.recharged', 'label' => 'Canteen — Wallet Recharged (Student+Parent)', 'channels' => ['sms', 'push']],
        ['event_key' => 'canteen.wallet.auto_recharged', 'label' => 'Canteen — Auto Recharge Executed (Parent)', 'channels' => ['sms', 'push']],
        ['event_key' => 'canteen.wallet.low_balance', 'label' => 'Canteen — Wallet Low Balance Alert (Parent+Student)', 'channels' => ['sms', 'push']],
        ['event_key' => 'canteen.wallet.zero_balance', 'label' => 'Canteen — Wallet Zero Balance (Special Alert)', 'channels' => ['sms', 'push']],
        ['event_key' => 'canteen.pos.purchase', 'label' => 'Canteen — POS Purchase (Student+Parent)', 'channels' => ['push']],
        ['event_key' => 'canteen.wallet.refunded', 'label' => 'Canteen — Wallet Refund Paid (Student+Parent)', 'channels' => ['push']],
        ['event_key' => 'canteen.stock.expiring', 'label' => 'Canteen — Stock Expiry Alert (7/3/0 days)', 'channels' => ['push', 'email']],
        ['event_key' => 'canteen.stock.low', 'label' => 'Canteen — Low Stock Alert (Manager+Admin)', 'channels' => ['push', 'email']],
        ['event_key' => 'canteen.stock.variance', 'label' => 'Canteen — High Variance Alert', 'channels' => ['email', 'push']],
        ['event_key' => 'canteen.vendor.contract.expiring', 'label' => 'Canteen — Vendor Contract Expiry (30-day)', 'channels' => ['email', 'push']],
        ['event_key' => 'canteen.vendor.rent.overdue', 'label' => 'Canteen — Vendor Rent Overdue', 'channels' => ['email', 'push']],
        ['event_key' => 'canteen.vendor.hygiene.warning', 'label' => 'Canteen — Hygiene Inspection Warning', 'channels' => ['email', 'push']],
        ['event_key' => 'canteen.vendor.complaint.repeat', 'label' => 'Canteen — Repeat Complaint (Contract Review)', 'channels' => ['email', 'push']],
        ['event_key' => 'canteen.meal.missed', 'label' => 'Canteen — Meal Missed (Student)', 'channels' => ['push']],
        ['event_key' => 'canteen.meal.consecutive_missed', 'label' => 'Canteen — Consecutive Meal Miss (Warden)', 'channels' => ['sms', 'push']],
        ['event_key' => 'canteen.meal.special_missed', 'label' => 'Canteen — Special Diet Meal Missed (Alert)', 'channels' => ['sms', 'push']],
        ['event_key' => 'accounting.expense.approval_requested', 'label' => 'Accounting - Expense Approval Requested', 'channels' => ['push']],
        ['event_key' => 'accounting.cheque.bounced', 'label' => 'Accounting - Cheque Bounced', 'channels' => ['push']],
        ['event_key' => 'accounting.budget.warning', 'label' => 'Accounting - Budget Warning (80%)', 'channels' => ['push']],
        ['event_key' => 'accounting.budget.alert', 'label' => 'Accounting - Budget Alert (90%)', 'channels' => ['push', 'email']],
        ['event_key' => 'accounting.budget.critical', 'label' => 'Accounting - Budget Critical Alert (100%+)', 'channels' => ['sms', 'push', 'email']],
        ['event_key' => 'event.task.assigned', 'label' => 'Event - Task Assigned', 'channels' => ['push']],
        ['event_key' => 'event.task.updated', 'label' => 'Event - Task Updated', 'channels' => ['push']],
        ['event_key' => 'event.task.blocked', 'label' => 'Event - Task Blocked by Dependency', 'channels' => ['push', 'email']],
        ['event_key' => 'event.task.overdue', 'label' => 'Event - Task Overdue Reminder', 'channels' => ['sms', 'push', 'email']],
        ['event_key' => 'event.budget.warning', 'label' => 'Event - Budget Over-Budget Warning (90%)', 'channels' => ['push', 'email']],
        ['event_key' => 'event.checklist.incomplete', 'label' => 'Event - Checklist Incomplete Alert', 'channels' => ['push']],
        ['event_key' => 'event.registration.confirmed', 'label' => 'Event - Registration Confirmed', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.registration.waitlisted', 'label' => 'Event - Added to Waiting List', 'channels' => ['sms', 'push']],
        ['event_key' => 'event.registration.waitlist_offered', 'label' => 'Event - Waiting List Seat Offered', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.registration.cancelled', 'label' => 'Event - Registration Cancelled', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.communication.update', 'label' => 'Event - Participant Communication Update', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.communication.reminder', 'label' => 'Event - Participant Reminder', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.communication.cancellation', 'label' => 'Event - Cancellation Notification', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.communication.change', 'label' => 'Event - Event Change Notification', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.ticket.purchased', 'label' => 'Event - Ticket Purchased', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.volunteer.recruitment_notice', 'label' => 'Event - Volunteer Recruitment Notice', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.volunteer.selected', 'label' => 'Event - Volunteer Application Selected', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.volunteer.rejected', 'label' => 'Event - Volunteer Application Rejected', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.volunteer.waitlisted', 'label' => 'Event - Volunteer Application Waitlisted', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.volunteer.assignment', 'label' => 'Event - Volunteer Assignment', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.volunteer.briefing', 'label' => 'Event - Volunteer Briefing Session', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.volunteer.absent_alert', 'label' => 'Event - Volunteer Absent Alert', 'channels' => ['push', 'email']],
        ['event_key' => 'event.volunteer.certificate', 'label' => 'Event - Volunteer Certificate Issued', 'channels' => ['email', 'push']],
        ['event_key' => 'event.vendor_payment.requested', 'label' => 'Event - Vendor Payment Requested', 'channels' => ['push', 'email']],
        ['event_key' => 'event.vendor_payment.approved', 'label' => 'Event - Vendor Payment Approved', 'channels' => ['push', 'email']],
        ['event_key' => 'event.vendor_payment.rejected', 'label' => 'Event - Vendor Payment Rejected', 'channels' => ['push', 'email']],
        ['event_key' => 'event.vendor_payment.paid', 'label' => 'Event - Vendor Payment Paid', 'channels' => ['email', 'push']],
        ['event_key' => 'event.feedback.link', 'label' => 'Event - Feedback Form Link', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'event.feedback.reminder', 'label' => 'Event - Feedback Reminder', 'channels' => ['email', 'sms']],
        ['event_key' => 'event.report.shared', 'label' => 'Event - Report Shared', 'channels' => ['push']],
        ['event_key' => 'security.student.entry', 'label' => 'Security - Student Entry', 'channels' => ['sms', 'push']],
        ['event_key' => 'security.student.late_entry', 'label' => 'Security - Student Late Entry', 'channels' => ['sms', 'push']],
        ['event_key' => 'security.student.unauthorized_exit', 'label' => 'Security - Student Unauthorized Exit', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'security.student.late_threshold', 'label' => 'Security - Student Late Threshold Parent Meeting', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'security.staff.late_entry', 'label' => 'Security - Staff Late Entry', 'channels' => ['push', 'email']],
        ['event_key' => 'security.staff.early_exit', 'label' => 'Security - Staff Early Exit', 'channels' => ['push', 'email']],
        ['event_key' => 'security.staff.after_hours_exit', 'label' => 'Security - Staff After Hours Exit', 'channels' => ['push', 'email']],
        ['event_key' => 'security.gate_pass.issued', 'label' => 'Security - Gate Pass Issued', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'security.visitor.arrival', 'label' => 'Security - Visitor Arrival (Host Notification)', 'channels' => ['push', 'sms']],
        ['event_key' => 'security.visitor.host_timeout', 'label' => 'Security - Visitor Host Response Timeout', 'channels' => ['push', 'sms']],
        ['event_key' => 'security.visitor.overstay_reminder', 'label' => 'Security - Visitor Overstay Reminder', 'channels' => ['push']],
        ['event_key' => 'security.visitor.overstay_alert', 'label' => 'Security - Visitor Overstay Limit Alert', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'security.visitor.overstay_exceeded', 'label' => 'Security - Visitor Overstay Exceeded', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'security.visitor.badge_unreturned', 'label' => 'Security - Visitor Badge Unreturned', 'channels' => ['push', 'email']],
        ['event_key' => 'security.visitor.blacklisted_alert', 'label' => 'Security - Blacklisted Visitor Alert', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'security.cctv.camera_offline', 'label' => 'Security - CCTV Camera Offline Alert', 'channels' => ['push', 'sms']],
        ['event_key' => 'security.cctv.unauthorized_access', 'label' => 'Security - CCTV Unauthorized Access Alert', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'security.cctv.storage_low', 'label' => 'Security - CCTV Storage Low Warning', 'channels' => ['push', 'email']],
        ['event_key' => 'security.cctv.storage_full', 'label' => 'Security - CCTV Storage Full Alert', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'emergency.alert', 'label' => 'Emergency — জরুরি Alert (locked on)', 'channels' => ['sms', 'push', 'email', 'whatsapp']],
        ['event_key' => 'emergency.status_update', 'label' => 'Emergency - Status Update', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'emergency.all_clear', 'label' => 'Emergency - All Clear Alert', 'channels' => ['push', 'sms', 'email', 'whatsapp']],
        ['event_key' => 'emergency.cancelled', 'label' => 'Emergency - Alert Cancelled (False Alarm)', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'emergency.ack_followup', 'label' => 'Emergency - Acknowledgement Follow-up Reminder', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'emergency.protocol_updated', 'label' => 'Emergency - Protocol Updated', 'channels' => ['push', 'email']],
        ['event_key' => 'emergency.drill_reminder', 'label' => 'Emergency - Drill Reminder', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'emergency.contact_update_reminder', 'label' => 'Emergency - Contact Update Reminder', 'channels' => ['push', 'email']],
        ['event_key' => 'birthday.wishes', 'label' => 'Birthday Wishes', 'channels' => ['sms', 'push']],
        ['event_key' => 'general.notice', 'label' => 'General Notice', 'channels' => ['push', 'email']],
        ['event_key' => 'broadcast', 'label' => 'Manual Broadcast (Bulk)', 'channels' => ['sms', 'email', 'push', 'whatsapp']],
        ['event_key' => 'health.rest.parent_notice', 'label' => 'Health - Rest Room Parent Notice', 'channels' => ['sms', 'push']],
        ['event_key' => 'health.rest.teacher_notice', 'label' => 'Health - Rest Room Class Teacher Notice', 'channels' => ['push', 'email']],
        ['event_key' => 'health.referral.created', 'label' => 'Health - Referral Created', 'channels' => ['sms', 'push']],
        ['event_key' => 'health.referral.emergency_parent', 'label' => 'Health - Emergency Referral Parent Alert', 'channels' => ['sms', 'push', 'email']],
        ['event_key' => 'health.referral.emergency_admin', 'label' => 'Health - Emergency Referral Admin Alert', 'channels' => ['sms', 'push', 'email']],
        ['event_key' => 'health.referral.followup_reminder', 'label' => 'Health - Referral Follow-up Reminder', 'channels' => ['sms', 'push']],
        ['event_key' => 'health.doctor.schedule_published', 'label' => 'Health - Visiting Doctor Schedule Published', 'channels' => ['push', 'sms', 'email']],
        ['event_key' => 'health.medicine.dispensed_parent', 'label' => 'Health - Medicine Dispensed Parent Notice', 'channels' => ['sms', 'push']],
        ['event_key' => 'health.vaccination.due_reminder', 'label' => 'Health - Vaccination Due Reminder', 'channels' => ['sms', 'push']],
        ['event_key' => 'health.vaccination.missed_alert', 'label' => 'Health - Vaccination Missed Alert', 'channels' => ['sms', 'push']],
        ['event_key' => 'health.growth.abnormal_alert', 'label' => 'Health - Abnormal Growth Alert', 'channels' => ['sms', 'push']],
        ['event_key' => 'health.growth.report', 'label' => 'Health - Growth Report', 'channels' => ['sms', 'push', 'email']],
        ['event_key' => 'health.checkup.parent_notice', 'label' => 'Health - Checkup Parent Notice', 'channels' => ['sms', 'push']],
        ['event_key' => 'health.inventory.expiry_alert', 'label' => 'Health - Medicine Expiry Alert', 'channels' => ['push', 'email']],
        ['event_key' => 'health.inventory.expired_alert', 'label' => 'Health - Expired Medicine Alert', 'channels' => ['push', 'email']],
        ['event_key' => 'health.inventory.low_stock_alert', 'label' => 'Health - Medicine Low Stock Alert', 'channels' => ['push']],
        ['event_key' => 'health.inventory.weekly_summary', 'label' => 'Health - Weekly Medicine Stock Summary', 'channels' => ['push', 'email']],
        ['event_key' => 'health.inventory.stock_entry_approval', 'label' => 'Health - Stock Entry Approval Required', 'channels' => ['push', 'email']],
        ['event_key' => 'health.inventory.purchase_request', 'label' => 'Health - Medicine Purchase Request', 'channels' => ['push', 'email']],
        ['event_key' => 'health.inventory.high_consumption', 'label' => 'Health - High Medicine Consumption Alert', 'channels' => ['push']],
        ['event_key' => 'health.campaign.parent_notice', 'label' => 'Health - Campaign Parent Notice', 'channels' => ['sms', 'push']],
        ['event_key' => 'health.campaign.student_info', 'label' => 'Health - Campaign Student Information', 'channels' => ['push']],
        ['event_key' => 'health.campaign.staff_assignment', 'label' => 'Health - Campaign Staff Assignment', 'channels' => ['push', 'email']],
        ['event_key' => 'health.campaign.reminder', 'label' => 'Health - Campaign Reminder', 'channels' => ['push', 'sms']],
        ['event_key' => 'health.campaign.consent_reminder', 'label' => 'Health - Campaign Consent Reminder', 'channels' => ['sms']],
        ['event_key' => 'health.campaign.abnormal_result', 'label' => 'Health - Campaign Abnormal Result Parent Alert', 'channels' => ['push', 'sms']],
        ['event_key' => 'health.campaign.followup', 'label' => 'Health - Campaign Follow-up Notice', 'channels' => ['push', 'sms']],
        ['event_key' => 'health.campaign.approval', 'label' => 'Health - Campaign Approval Notice', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.approval.requested', 'label' => 'Certificate - Issue Approval Requested', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.approval.approved', 'label' => 'Certificate - Issue Approved', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.approval.rejected', 'label' => 'Certificate - Issue Rejected', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.request.submitted', 'label' => 'Certificate - Request Submitted', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.request.status', 'label' => 'Certificate - Request Status Updated', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.bulk.completed', 'label' => 'Certificate - Bulk Issue Completed', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.issued', 'label' => 'Certificate - Certificate Issued', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.distributed', 'label' => 'Certificate - Certificate Distributed', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.verification.fake_attempt', 'label' => 'Certificate - Repeated Fake Verification Attempt', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.verification.suspicious_report', 'label' => 'Certificate - Suspicious Certificate Report', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.verification.new_location', 'label' => 'Certificate - Verified From New Location', 'channels' => ['push', 'email']],
        ['event_key' => 'certificate.revoked', 'label' => 'Certificate - Certificate Revoked', 'channels' => ['push', 'email']],
        ['event_key' => 'alumni.registered', 'label' => 'Alumni - New Alumni Registered', 'channels' => ['push', 'email']],
        ['event_key' => 'alumni.profile_incomplete_reminder', 'label' => 'Alumni - Incomplete Profile Reminder', 'channels' => ['sms', 'email']],
        ['event_key' => 'alumni.contact_verification', 'label' => 'Alumni - Contact Verification Request', 'channels' => ['email', 'sms']],
        ['event_key' => 'alumni.contact_verified', 'label' => 'Alumni - Contact Verified', 'channels' => ['push', 'email']],
        ['event_key' => 'alumni.annual_verification_request', 'label' => 'Alumni - Annual Verification Request', 'channels' => ['email', 'sms']],
        ['event_key' => 'alumni.annual_verification_campaign_completed', 'label' => 'Alumni - Annual Verification Campaign Completed', 'channels' => ['push', 'email']],
        ['event_key' => 'alumni.mass_update_request', 'label' => 'Alumni - Mass Update Request', 'channels' => ['email']],
        ['event_key' => 'alumni.mass_update_campaign_sent', 'label' => 'Alumni - Mass Update Campaign Sent', 'channels' => ['push', 'email']],
        ['event_key' => 'alumni.batch_message', 'label' => 'Alumni - Batch Communication', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'alumni.batch_message_sent', 'label' => 'Alumni - Batch Communication Sent', 'channels' => ['push', 'email']],
        // Module 19 Phase 2: Alumni Portal
        ['event_key' => 'alumni.welcome', 'label' => 'Alumni Portal - Welcome & Activation Email', 'channels' => ['email']],
        ['event_key' => 'alumni.activation_otp', 'label' => 'Alumni Portal - Account Activation OTP', 'channels' => ['email', 'sms']],
        ['event_key' => 'alumni.login_otp', 'label' => 'Alumni Portal - Mobile Login OTP', 'channels' => ['sms']],
        ['event_key' => 'alumni.two_factor', 'label' => 'Alumni Portal - Two-Factor Authentication Code', 'channels' => ['email', 'sms']],
        ['event_key' => 'alumni.password_reset', 'label' => 'Alumni Portal - Password Reset', 'channels' => ['email', 'sms']],
        ['event_key' => 'alumni.suspicious_login_alert', 'label' => 'Alumni Portal - Suspicious Login Alert', 'channels' => ['email', 'sms']],
        ['event_key' => 'alumni.dob_verification', 'label' => 'Alumni Portal - Date of Birth Verification OTP', 'channels' => ['email', 'sms']],
        ['event_key' => 'alumni.connection_request', 'label' => 'Alumni Portal - Connection Request Received', 'channels' => ['email']],
        ['event_key' => 'alumni.connection_accepted', 'label' => 'Alumni Portal - Connection Request Accepted', 'channels' => ['email']],
        ['event_key' => 'alumni.new_message', 'label' => 'Alumni Portal - New Message', 'channels' => ['email']],
        ['event_key' => 'alumni.event_invitation', 'label' => 'Alumni Portal - Event Invitation', 'channels' => ['email']],
        ['event_key' => 'alumni.event_rsvp_reminder', 'label' => 'Alumni Portal - Event RSVP Reminder', 'channels' => ['email']],
        ['event_key' => 'alumni.badge_earned', 'label' => 'Alumni Portal - Badge Earned', 'channels' => ['email']],
        ['event_key' => 'alumni.account_deletion_requested', 'label' => 'Alumni Portal - Account Deletion Requested', 'channels' => ['email']],
        ['event_key' => 'alumni.account_deactivated', 'label' => 'Alumni Portal - Account Deactivated', 'channels' => ['email']],
        ['event_key' => 'alumni.account_reactivated', 'label' => 'Alumni Portal - Account Reactivated', 'channels' => ['email']],
        // Module 19 Phase 3: Alumni Donation Management
        ['event_key' => 'alumni.donation_receipt', 'label' => 'Alumni Donation - Donation Receipt', 'channels' => ['email', 'sms', 'push']],
        ['event_key' => 'alumni.donation_milestone', 'label' => 'Alumni Donation - Campaign Milestone Reached', 'channels' => ['email', 'push']],
        // Module 19 Phase 4: Alumni Engagement
        ['event_key' => 'alumni.newsletter', 'label' => 'Alumni Engagement - Newsletter Published', 'channels' => ['email', 'push']],
        ['event_key' => 'alumni.reunion_registration', 'label' => 'Alumni Engagement - Reunion Registration', 'channels' => ['email']],
        ['event_key' => 'alumni.mentor_application_status', 'label' => 'Alumni Engagement - Mentor Application Status', 'channels' => ['email']],
        ['event_key' => 'alumni.mentorship_request', 'label' => 'Alumni Engagement - Mentorship Request', 'channels' => ['email']],
        ['event_key' => 'alumni.mentorship_status', 'label' => 'Alumni Engagement - Mentorship Status', 'channels' => ['email']],
        ['event_key' => 'alumni.story_status', 'label' => 'Alumni Engagement - Success Story Status', 'channels' => ['email']],
        // Module 20 Phase 2: Asset Allocation
        ['event_key' => 'asset.allocation_assigned', 'label' => 'Asset Management - Asset Allocated', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.allocation_ack_request', 'label' => 'Asset Management - Allocation Acknowledgement Request', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.allocation_ack_reminder', 'label' => 'Asset Management - Allocation Acknowledgement Reminder', 'channels' => ['push', 'email']],
        // Module 20 Phase 3: Maintenance Management
        ['event_key' => 'asset.maintenance_schedule_due', 'label' => 'Asset Management - Preventive Maintenance Schedule Due', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.maintenance_schedule_overdue', 'label' => 'Asset Management - Preventive Maintenance Overdue Escalation', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.maintenance_request_submitted', 'label' => 'Asset Management - Maintenance Request Submitted', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.maintenance_request_assigned', 'label' => 'Asset Management - Maintenance Request Assigned', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.maintenance_status_update', 'label' => 'Asset Management - Maintenance Request Status Update', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.maintenance_management_update', 'label' => 'Asset Management - Maintenance Management Critical Update', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.maintenance_sla_breached', 'label' => 'Asset Management - Maintenance SLA Breach Escalation', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.maintenance_cost_approval_required', 'label' => 'Asset Management - Maintenance Cost Approval Required', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.maintenance_cost_approved', 'label' => 'Asset Management - Maintenance Cost Approved', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.maintenance_cost_reapproval_required', 'label' => 'Asset Management - Maintenance Cost Re-approval Required', 'channels' => ['push', 'email']],
        // Module 20 Phase 4: Asset Disposal
        ['event_key' => 'asset.disposal_submitted', 'label' => 'Asset Management - Asset Disposal Submitted', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.disposal_approved', 'label' => 'Asset Management - Asset Disposal Approved', 'channels' => ['push', 'email']],
        ['event_key' => 'asset.disposal_rejected', 'label' => 'Asset Management - Asset Disposal Rejected', 'channels' => ['push', 'email']],
    ];

    public function __construct(private readonly NotificationDispatchService $dispatcher) {}

    /**
     * কোন Event ঘটলে rule অনুযায়ী notification queue হয়।
     *
     * @param  array  $context  optional narrow-down: ['student_ids' => [], 'user_ids' => []]
     * @return array{rules: int, recipients: int, queued: int, skipped_unsubscribed: int, skipped_cooldown: int, skipped_no_channel: int}
     */
    public function trigger(string $tenantId, string $eventKey, array $variables = [], array $context = []): array
    {
        $rules = $this->activeRules($tenantId, $eventKey);

        $result = [
            'rules' => $rules->count(),
            'recipients' => 0,
            'queued' => 0,
            'skipped_unsubscribed' => 0,
            'skipped_cooldown' => 0,
            'skipped_no_channel' => 0,
        ];

        foreach ($rules as $rule) {
            // Event-level narrow-down (যেমন attendance.absent এ নির্দিষ্ট student এর parents)
            $recipients = isset($context['user_ids'])
                ? $this->usersByIds($tenantId, $context['user_ids'])
                : $this->resolveAudience($tenantId, $rule->audience ?? [], $context);

            $recipients = $recipients->unique('id')->values();
            $result['recipients'] += $recipients->count();

            $scheduleAt = $this->applyQuietHours($tenantId, $rule);

            foreach ($recipients as $recipient) {
                foreach ((array) $rule->channels as $channel) {
                    if ($this->isUnsubscribed($recipient->id, $eventKey, $channel)) {
                        $result['skipped_unsubscribed']++;
                        continue;
                    }

                    if ($this->inCooldown($recipient->id, $eventKey, $rule->cooldown_minutes)) {
                        $result['skipped_cooldown']++;
                        continue;
                    }

                    $notification = $this->dispatcher->queue(
                        $tenantId,
                        $eventKey,
                        $channel,
                        $this->recipientVariables($recipient) + $variables,
                        $recipient->id,
                        $recipient->user_type,
                        $recipient->phone,
                        $recipient->email
                    );

                    if ($notification === null) {
                        $result['skipped_no_channel']++; // channel matrix/user preference এ বন্ধ
                        continue;
                    }

                    // Scheduled notification — quiet hours এ পড়লে window শেষে যাবে
                    if ($scheduleAt !== null) {
                        $notification->update(['scheduled_at' => $scheduleAt]);
                    }

                    $result['queued']++;
                }
            }
        }

        return $result;
    }

    /**
     * Bulk/Broadcast notification — audience × channels, raw message বা template event।
     */
    public function bulk(
        string $tenantId,
        array $channels,
        array $audience,
        string $body,
        ?string $subject = null,
        ?Carbon $scheduleAt = null,
        string $eventKey = 'broadcast'
    ): array {
        $recipients = $this->resolveAudience($tenantId, $audience)->unique('id')->values();

        $queued = 0;
        $skipped = 0;

        foreach ($recipients as $recipient) {
            foreach ($channels as $channel) {
                if ($this->isUnsubscribed($recipient->id, $eventKey, $channel)) {
                    $skipped++;
                    continue;
                }

                $notification = SystemNotification::create([
                    'tenant_id' => $tenantId,
                    'recipient_id' => $recipient->id,
                    'recipient_type' => $recipient->user_type,
                    'recipient_phone' => $recipient->phone,
                    'recipient_email' => $recipient->email,
                    'channel' => $channel,
                    'event_key' => $eventKey,
                    'subject' => $subject,
                    'body' => $body,
                    'notif_status' => SystemNotification::STATUS_PENDING,
                    'scheduled_at' => $scheduleAt ?? now(),
                ]);

                if ($notification) {
                    $queued++;
                }
            }
        }

        return [
            'recipients' => $recipients->count(),
            'queued' => $queued,
            'skipped_unsubscribed' => $skipped,
            'scheduled_at' => $scheduleAt?->toIso8601String(),
        ];
    }

    /**
     * Audience resolve — সব Module এর recipient এক জায়গায়।
     *
     * @return Collection<int, User>
     */
    public function resolveAudience(string $tenantId, array $audience, array $context = []): Collection
    {
        $type = $audience['type'] ?? 'all';

        // Event context এ student_ids দিলে — সেই student দের নিজেদের/parents এর account
        $studentIds = $context['student_ids'] ?? $audience['student_ids'] ?? null;

        return match ($type) {
            'users' => $this->usersByIds($tenantId, (array) ($audience['user_ids'] ?? [])),
            'roles' => $this->usersByRoles($tenantId, (array) ($audience['role_slugs'] ?? [])),
            'students' => $this->studentUsers($tenantId, $studentIds, $audience),
            'parents' => $this->parentUsers($tenantId, $studentIds, $audience),
            default => User::where('tenant_id', $tenantId)
                ->where('user_status', 'active')
                ->get(['id', 'user_type', 'phone', 'email']),
        };
    }

    /**
     * Unsubscribe check — global ('*') বা per-event/per-channel।
     * Emergency event কখনো unsubscribe হয় না।
     */
    public function isUnsubscribed(string $userId, string $eventKey, ?string $channel = null): bool
    {
        if (str_starts_with($eventKey, 'emergency.')) {
            return false;
        }

        $rows = NotificationUnsubscribe::where('user_id', $userId)
            ->whereNull('resubscribed_at')
            ->get(['event_key', 'channel']);

        foreach ($rows as $row) {
            $eventMatch = $row->event_key === NotificationUnsubscribe::EVENT_ALL || $row->event_key === $eventKey;
            $channelMatch = $row->channel === NotificationUnsubscribe::CHANNEL_ALL || $row->channel === $channel;

            if ($eventMatch && $channelMatch) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delivery stats — Delivery Status Track (per channel/event/status/day)।
     */
    public function stats(string $tenantId, int $days = 30): array
    {
        $since = now()->subDays($days);

        $base = SystemNotification::where('tenant_id', $tenantId)->where('created_at', '>=', $since);

        $byStatus = (clone $base)->toBase()
            ->selectRaw('notif_status, COUNT(*) as total')
            ->groupBy('notif_status')
            ->pluck('total', 'notif_status');

        $byChannel = (clone $base)->toBase()
            ->selectRaw('channel, COUNT(*) as total, SUM(CASE WHEN notif_status IN (\'sent\',\'delivered\') THEN 1 ELSE 0 END) as sent, SUM(CASE WHEN notif_status = \'failed\' THEN 1 ELSE 0 END) as failed')
            ->groupBy('channel')
            ->get();

        $byEvent = (clone $base)->toBase()
            ->selectRaw('event_key, COUNT(*) as total')
            ->groupBy('event_key')
            ->orderByDesc('total')
            ->limit(15)
            ->get();

        $daily = (clone $base)->toBase()
            ->selectRaw("TO_CHAR(created_at, 'YYYY-MM-DD') as day, COUNT(*) as total, SUM(CASE WHEN notif_status IN ('sent','delivered') THEN 1 ELSE 0 END) as sent, SUM(CASE WHEN notif_status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        $total = (int) $byStatus->sum();

        return [
            'period_days' => $days,
            'total' => $total,
            'by_status' => $byStatus,
            'by_channel' => $byChannel,
            'top_events' => $byEvent,
            'daily_trend' => $daily,
            'success_rate' => $total > 0 ? round(($byStatus->get('sent', 0) + $byStatus->get('delivered', 0)) / $total * 100, 2) : 0,
        ];
    }

    // ── Internals ─────────────────────────────────────────────────────

    /**
     * Tenant-specific rule থাকলে সেটাই, নাহলে platform default (tenant_id null)।
     *
     * @return Collection<int, NotificationTriggerRule>
     */
    protected function activeRules(string $tenantId, string $eventKey): Collection
    {
        $tenantRules = NotificationTriggerRule::where('tenant_id', $tenantId)
            ->where('event_key', $eventKey)
            ->where('is_active', true)
            ->where('status', 'active')
            ->get();

        if ($tenantRules->isNotEmpty()) {
            return $tenantRules;
        }

        return NotificationTriggerRule::whereNull('tenant_id')
            ->where('event_key', $eventKey)
            ->where('is_active', true)
            ->where('status', 'active')
            ->get();
    }

    protected function usersByIds(string $tenantId, array $userIds): Collection
    {
        if ($userIds === []) {
            return collect();
        }

        return User::where('tenant_id', $tenantId)
            ->whereIn('id', $userIds)
            ->where('user_status', 'active')
            ->get(['id', 'user_type', 'phone', 'email']);
    }

    /**
     * Role অনুযায়ী active user গুলো।
     */
    protected function usersByRoles(string $tenantId, array $roleSlugs): Collection
    {
        if ($roleSlugs === []) {
            return collect();
        }

        return User::where('tenant_id', $tenantId)
            ->where('user_status', 'active')
            ->whereHas('roles', fn ($q) => $q->whereIn('slug', $roleSlugs))
            ->get(['id', 'user_type', 'phone', 'email']);
    }

    /**
     * Student দের নিজেদের user account (Student Portal)।
     */
    protected function studentUsers(string $tenantId, ?array $studentIds, array $audience): Collection
    {
        $studentQuery = Student::where('tenant_id', $tenantId)->where('is_active', true);

        if ($studentIds !== null && $studentIds !== []) {
            $studentQuery->whereIn('id', $studentIds);
        } else {
            // Audience এর class/section অনুযায়ী (দুটোই খালি হলে সব student)
            $classIds = (array) ($audience['class_ids'] ?? []);
            $sectionIds = (array) ($audience['section_ids'] ?? []);

            if ($classIds !== [] || $sectionIds !== []) {
                $studentQuery->whereHas('currentAcademic', function ($q) use ($classIds, $sectionIds) {
                    if ($classIds !== []) {
                        $q->whereIn('school_class_id', $classIds);
                    }
                    if ($sectionIds !== []) {
                        $q->whereIn('school_section_id', $sectionIds);
                    }
                });
            }
        }

        $ids = $studentQuery->pluck('id');

        if ($ids->isEmpty()) {
            return collect();
        }

        // Student এর নিজের portal account (profile_type = student)
        return User::where('tenant_id', $tenantId)
            ->where('user_status', 'active')
            ->where('profile_type', 'student')
            ->whereIn('profile_id', $ids)
            ->get(['id', 'user_type', 'phone', 'email']);
    }

    /**
     * Student দের Guardian/Parent এর user account।
     */
    protected function parentUsers(string $tenantId, ?array $studentIds, array $audience): Collection
    {
        $studentQuery = Student::query()->where('tenant_id', $tenantId)->where('is_active', true);

        if ($studentIds !== null && $studentIds !== []) {
            $studentQuery->whereIn('id', $studentIds);
        } elseif ($studentIds === null) {
            $classIds = (array) ($audience['class_ids'] ?? []);
            $sectionIds = (array) ($audience['section_ids'] ?? []);

            if ($classIds !== [] || $sectionIds !== []) {
                $studentQuery->whereHas('currentAcademic', function ($q) use ($classIds, $sectionIds) {
                    if ($classIds !== []) {
                        $q->whereIn('school_class_id', $classIds);
                    }
                    if ($sectionIds !== []) {
                        $q->whereIn('school_section_id', $sectionIds);
                    }
                });
            }
        }

        $students = $studentQuery->with('parents:id,user_type,phone,email,tenant_id,user_status')->get();

        return $students
            ->flatMap(fn ($student) => $student->parents)
            ->filter(fn ($parent) => $parent->tenant_id === $tenantId && $parent->user_status === 'active')
            ->unique('id')
            ->values();
    }

    /**
     * Recipient-specific variables ({parent_name}, {student_name} ইত্যাদি template এ বসে)।
     */
    protected function recipientVariables(User $recipient): array
    {
        return [
            'parent_name' => $recipient->name_bn ?? $recipient->name_en,
        ];
    }

    /**
     * Cooldown — একই recipient এ একই event বারবার যাবে না।
     */
    protected function inCooldown(string $userId, string $eventKey, int $cooldownMinutes): bool
    {
        if ($cooldownMinutes <= 0) {
            return false;
        }

        return SystemNotification::where('recipient_id', $userId)
            ->where('event_key', $eventKey)
            ->where('created_at', '>=', now()->subMinutes($cooldownMinutes))
            ->exists();
    }

    /**
     * Quiet hours — রাতের বেলা না গিয়ে window শেষ হওয়ার সময়ে schedule হয়
     * (high priority bypass)।
     */
    protected function applyQuietHours(string $tenantId, NotificationTriggerRule $rule): ?Carbon
    {
        $quiet = $rule->quiet_hours;

        if (! is_array($quiet) || ! ($quiet['enabled'] ?? false)) {
            return null;
        }

        if ($rule->priority === NotificationTriggerRule::PRIORITY_HIGH) {
            return null;
        }

        $start = Carbon::createFromFormat('H:i', (string) ($quiet['start'] ?? '22:00'));
        $end = Carbon::createFromFormat('H:i', (string) ($quiet['end'] ?? '07:00'));
        $now = Carbon::now();

        $start->setDateFrom($now);
        $end->setDateFrom($now);

        // রাত জুড়ে থাকা window (22:00 → 07:00)
        if ($end->lessThan($start)) {
            if ($now->lessThan($end)) {
                return $end->copy(); // ভোরের আগে — window শেষে
            }
            if ($now->greaterThanOrEqualTo($start)) {
                return $end->copy()->addDay();
            }

            return null;
        }

        // সাধারণ window (দিনের মধ্যে)
        if ($now->between($start, $end)) {
            return $end->copy();
        }

        return null;
    }
}
