<?php

use App\Http\Controllers\Api\AcademicYearController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BehaviourController;
use App\Http\Controllers\Api\ClassController;
use App\Http\Controllers\Api\DropoutController;
use App\Http\Controllers\Api\FileUploadController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\IdCardController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\OnboardingWizardController;
use App\Http\Controllers\Api\ParentPortalController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SalaryController;
use App\Http\Controllers\Api\SectionController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\StudentDocumentController;
use App\Http\Controllers\Api\StudentPhotoController;
use App\Http\Controllers\Api\StudentPortalController;
use App\Http\Controllers\Api\StudentTimelineController;
use App\Http\Controllers\Api\SubjectController;
use App\Http\Controllers\Api\TeacherAttendanceController;
use App\Http\Controllers\Api\TeacherController;
use App\Http\Controllers\Api\TeacherSeparationController;
use App\Http\Controllers\Api\TeacherSettlementController;
use App\Http\Controllers\Api\RecruitmentController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\TenantRegistrationController;
use App\Http\Controllers\Api\TransferCertificateController;
use App\Http\Controllers\Api\AppraisalController;
use App\Http\Controllers\Api\ExamConfigurationController;
use App\Http\Controllers\Api\ExamAdmitCardController;
use App\Http\Controllers\Api\ExamManagementController;
use App\Http\Controllers\Api\ExamPaperController;
use App\Http\Controllers\Api\ExamResultController;
use App\Http\Controllers\Api\HrAnalyticsController;
use App\Http\Controllers\Api\LoanController;
use App\Http\Controllers\Api\PayrollController;
use App\Http\Controllers\Api\FeeStructureController;
use App\Http\Controllers\Api\FeeDiscountController;
use App\Http\Controllers\Api\FeeBillController;
use App\Http\Controllers\Api\FeePaymentController;
use App\Http\Controllers\Api\FeeFineController;
use App\Http\Controllers\Api\FeeRefundController;
use App\Http\Controllers\Api\FeeBlockController;
use App\Http\Controllers\Api\FeeReportController;
use App\Http\Controllers\Api\TransportVehicleController;
use App\Http\Controllers\Api\TransportDriverController;
use App\Http\Controllers\Api\TransportRouteController;
use App\Http\Controllers\Api\TransportAssignmentController;
use App\Http\Controllers\Api\TransportMaintenanceController;
use App\Http\Controllers\Api\TransportFuelController;
use App\Http\Controllers\Api\TransportTripController;
use App\Http\Controllers\Api\TransportStaffController;
use App\Http\Controllers\Api\TransportFinanceController;
use App\Http\Controllers\Api\HostelRoomController;
use App\Http\Controllers\Api\HostelAdmissionController;
use App\Http\Controllers\Api\HostelAttendanceController;
use App\Http\Controllers\Api\HostelVisitorController;
use App\Http\Controllers\Api\HostelDisciplineController;
use App\Http\Controllers\Api\HostelMaintenanceController;
use App\Http\Controllers\Api\HostelFinanceController;
use App\Http\Controllers\Api\CanteenMenuController;
use App\Http\Controllers\Api\CanteenDailyMenuController;
use App\Http\Controllers\Api\CanteenPriceController;
use App\Http\Controllers\Api\CanteenWalletController;
use App\Http\Controllers\Api\CanteenPosController;
use App\Http\Controllers\Api\CanteenInventoryController;
use App\Http\Controllers\Api\CanteenVendorController;
use App\Http\Controllers\Api\CanteenMealController;
use App\Http\Controllers\Api\CanteenFinanceController;
use App\Http\Controllers\Api\LibraryCategoryController;
use App\Http\Controllers\Api\LibraryShelfController;
use App\Http\Controllers\Api\LibraryBookController;
use App\Http\Controllers\Api\LibraryCopyController;
use App\Http\Controllers\Api\LibrarySettingController;
use App\Http\Controllers\Api\LibraryDigitalResourceController;
use App\Http\Controllers\Api\LibraryDigitalBorrowingController;
use App\Http\Controllers\Api\LibraryMemberController;
use App\Http\Controllers\Api\LibraryPolicyController;
use App\Http\Controllers\Api\LibraryCardController;
use App\Http\Controllers\Api\LibraryCirculationController;
use App\Http\Controllers\Api\LibraryFineController;
use App\Http\Controllers\Api\LibraryInventoryController;
use App\Http\Controllers\Api\LibraryAssetController;
use App\Http\Controllers\Api\LibraryOpacController;
use App\Http\Controllers\Api\LibraryMemberActivityController;
use App\Http\Controllers\Api\LibraryReportController;
use App\Http\Controllers\Api\LibraryPublicOpacController;
use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AccountingVoucherController;
use App\Http\Controllers\Api\AccountingIncomeController;
use App\Http\Controllers\Api\AccountingExpenseController;
use App\Http\Controllers\Api\AccountingVendorController;
use App\Http\Controllers\Api\AccountingPettyCashController;
use App\Http\Controllers\Api\AccountingBankController;
use App\Http\Controllers\Api\AccountingChequeController;
use App\Http\Controllers\Api\AccountingCashbookController;
use App\Http\Controllers\Api\AccountingMonthlyController;
use App\Http\Controllers\Api\AccountingTrialBalanceController;
use App\Http\Controllers\Api\AccountingAnnualController;
use App\Http\Controllers\Api\AccountingBudgetController;
use App\Http\Controllers\Api\AccountingFixedAssetController;
use App\Http\Controllers\Api\AccountingAuditorController;
use App\Http\Controllers\Api\AccountingReportController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\EventBudgetController;
use App\Http\Controllers\Api\EventTaskController;
use App\Http\Controllers\Api\EventTimelineController;
use App\Http\Controllers\Api\EventChecklistController;
use App\Http\Controllers\Api\EventRegistrationController;
use App\Http\Controllers\Api\EventEntryPassController;
use App\Http\Controllers\Api\PublicEventRegistrationController;
use App\Http\Controllers\Api\EventTicketController;
use App\Http\Controllers\Api\PublicEventTicketController;
use App\Http\Controllers\Api\EventVolunteerController;
use App\Http\Controllers\Api\PublicEventVolunteerController;
use App\Http\Controllers\Api\EventExpenseController;
use App\Http\Controllers\Api\EventAnalyticsController;
use App\Http\Controllers\Api\EventFeedbackController;
use App\Http\Controllers\Api\PublicEventFeedbackController;
use App\Http\Controllers\Api\SecurityGateController;
use App\Http\Controllers\Api\SecurityGatePassController;
use App\Http\Controllers\Api\VisitorController;
use App\Http\Controllers\Api\VisitorVisitController;
use App\Http\Controllers\Api\VisitorBlacklistController;
use App\Http\Controllers\Api\CctvCameraController;
use App\Http\Controllers\Api\CctvRecordingController;
use App\Http\Controllers\Api\SecurityIncidentController;
use App\Http\Controllers\Api\EmergencyAlertController;
use App\Http\Controllers\Api\EmergencyProtocolController;
use App\Http\Controllers\Api\EmergencyContactController;
use App\Http\Controllers\Api\EmergencyDrillController;
use App\Http\Controllers\Api\SecurityAnalyticsController;
use App\Http\Controllers\Api\MedicalRoomController;
use App\Http\Controllers\Api\HealthRestRoomController;
use App\Http\Controllers\Api\HealthReferralController;
use App\Http\Controllers\Api\HealthDoctorController;
use App\Http\Controllers\Api\HealthMedicineController;
use App\Http\Controllers\Api\HealthInventoryController;
use App\Http\Controllers\Api\HealthReorderController;
use App\Http\Controllers\Api\HealthInventoryReportController;
use App\Http\Controllers\Api\StudentHealthProfileController;
use App\Http\Controllers\Api\HealthVaccinationController;
use App\Http\Controllers\Api\HealthAllergyController;
use App\Http\Controllers\Api\HealthConditionController;
use App\Http\Controllers\Api\HealthCheckupController;
use App\Http\Controllers\Api\HealthGrowthController;
use App\Http\Controllers\Api\HealthCampaignController;
use App\Http\Controllers\Api\HealthCampaignResultController;
use App\Http\Controllers\Api\HealthAnalyticsController;
use App\Http\Controllers\Api\CertificateTypeController;
use App\Http\Controllers\Api\CertificateTemplateController;
use App\Http\Controllers\Api\CertificateAssetController;
use App\Http\Controllers\Api\CertificateNumberController;
use App\Http\Controllers\Api\CertificateIssueController;
use App\Http\Controllers\Api\CertificateQrController;
use App\Http\Controllers\Api\CertificateRevocationController;
use App\Http\Controllers\Api\CertificateVerificationController;
use App\Http\Controllers\Api\PublicCertificateVerificationController;
use App\Http\Controllers\Api\ExternalCertificateVerificationController;
use App\Http\Controllers\Api\CertificateBulkController;
use App\Http\Controllers\Api\CertificateRequestController;
use App\Http\Controllers\Api\CertificateAnalyticsController;
use App\Http\Controllers\Api\CertificateReportController;
use App\Http\Controllers\Api\CertificateAuditController;
use App\Http\Controllers\Api\CertificatePortfolioController;
use App\Http\Controllers\Api\PublicCertificatePortfolioController;
use App\Http\Controllers\Api\CertificateBlockchainController;
use App\Http\Controllers\Api\PublicCertificateBlockchainController;
use App\Http\Controllers\Api\CertificateIntegrationController;
use App\Http\Controllers\Api\AlumniController;
use App\Http\Controllers\Api\AlumniRegistrationController;
use App\Http\Controllers\Api\AlumniProfessionalController;
use App\Http\Controllers\Api\AlumniLocationController;
use App\Http\Controllers\Api\AlumniContactController;
use App\Http\Controllers\Api\AlumniBatchController;
use App\Http\Controllers\Api\AlumniCampaignController;
use App\Http\Controllers\Api\PublicAlumniVerificationController;
use App\Http\Controllers\Api\PublicAlumniAuthController;
use App\Http\Controllers\Api\AlumniPortalController;
use App\Http\Controllers\Api\AlumniPortalAccountController;
use App\Http\Controllers\Api\AlumniPortalProfileController;
use App\Http\Controllers\Api\AlumniPortalDirectoryController;
use App\Http\Controllers\Api\AlumniPortalMessageController;
use App\Http\Controllers\Api\AlumniPortalEventController;
use App\Http\Controllers\Api\AlumniPortalBadgeController;
use App\Http\Controllers\Api\AlumniPortalAdminController;
use App\Http\Controllers\Api\AlumniPortalEventAdminController;
use App\Http\Controllers\Api\AlumniDonationAdminController;
use App\Http\Controllers\Api\AlumniPortalDonationController;
use App\Http\Controllers\Api\AlumniDonationAuditorController;
use App\Http\Controllers\Api\PublicAlumniDonationController;
use App\Http\Controllers\Api\AlumniNewsletterAdminController;
use App\Http\Controllers\Api\AlumniReunionAdminController;
use App\Http\Controllers\Api\AlumniMentorshipAdminController;
use App\Http\Controllers\Api\AlumniStoryAdminController;
use App\Http\Controllers\Api\AlumniPortalNewsletterController;
use App\Http\Controllers\Api\AlumniPortalReunionController;
use App\Http\Controllers\Api\AlumniPortalMentorshipController;
use App\Http\Controllers\Api\AlumniPortalStoryController;
use App\Http\Controllers\Api\PublicAlumniEngagementController;
use App\Http\Controllers\Api\AlumniAnalyticsController;
use App\Http\Controllers\Api\AssetCategoryController;
use App\Http\Controllers\Api\AssetRegisterController;
use App\Http\Controllers\Api\AssetWarrantyController;
use App\Http\Controllers\Api\AssetDepreciationController;
use App\Http\Controllers\Api\AssetAllocationController;
use App\Http\Controllers\Api\AssetReturnController;
use App\Http\Controllers\Api\AssetMaintenanceScheduleController;
use App\Http\Controllers\Api\AssetMaintenanceRequestController;
use App\Http\Controllers\Api\AssetMaintenanceRuleController;
use App\Http\Controllers\Api\AssetMaintenanceCostController;
use App\Http\Controllers\Api\AssetMaintenanceReportController;
use App\Http\Controllers\Api\AssetDisposalController;
use App\Http\Controllers\Api\AssetAnalyticsController;
use App\Http\Controllers\Api\AssetReportController;
use App\Http\Controllers\Api\AssetAuditController;
use App\Http\Controllers\Api\PublicHealthEmergencyController;
use App\Http\Controllers\Api\SchoolProfileController;
use App\Http\Controllers\Api\RolePermissionController;
use App\Http\Controllers\Api\NotificationSettingsController;
use App\Http\Controllers\Api\IntegrationSettingsController;
use App\Http\Controllers\Api\SecuritySettingsController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\ApiKeyManagementController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Controllers\Api\NotificationEngineController;
use Illuminate\Support\Facades\Route;

Route::post('/register', [TenantRegistrationController::class, 'register']);
Route::post('/check/email', [TenantRegistrationController::class, 'checkEmail']);
Route::post('/check/phone', [TenantRegistrationController::class, 'checkPhone']);

Route::prefix('auth')->group(function () {
    // authevent middleware — Login/Logout audit log + login_attempts রেকর্ড
    Route::post('/login', [AuthController::class, 'login'])->middleware('authevent:login');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/upload', [FileUploadController::class, 'upload']);

    Route::prefix('auth')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout'])->middleware('authevent:logout');
        Route::get('/me', [AuthController::class, 'me']);
    });

    Route::prefix('setup')->group(function () {
        Route::get('/status', [OnboardingWizardController::class, 'status']);
        Route::get('/step/{step}', [OnboardingWizardController::class, 'showStep']);
        Route::post('/step/1', [OnboardingWizardController::class, 'saveStep1']);
        Route::post('/step/2', [OnboardingWizardController::class, 'saveStep2']);
        Route::post('/step/3', [OnboardingWizardController::class, 'saveStep3']);
        Route::post('/step/4', [OnboardingWizardController::class, 'saveStep4']);
        Route::post('/step/{step}', [OnboardingWizardController::class, 'saveStep']);
        Route::post('/finish', [OnboardingWizardController::class, 'finish']);
    });

    Route::prefix('academic')->name('academic.')->group(function () {
        Route::get('/years', [AcademicYearController::class, 'index'])->name('years.index');
        Route::post('/years', [AcademicYearController::class, 'store'])->name('years.store');
        Route::get('/years/{year}', [AcademicYearController::class, 'show'])->name('years.show');
        Route::post('/years/{year}/activate', [AcademicYearController::class, 'activate'])->name('years.activate');
        Route::post('/years/{year}/archive', [AcademicYearController::class, 'archive'])->name('years.archive');
        Route::post('/years/{year}/copy', [AcademicYearController::class, 'copy'])->name('years.copy');

        Route::get('/classes', [ClassController::class, 'index'])->name('classes.index');
        Route::post('/classes', [ClassController::class, 'store'])->name('classes.store');
        Route::get('/classes/{school_class}', [ClassController::class, 'show'])->name('classes.show');
        Route::post('/classes/{school_class}/update', [ClassController::class, 'update'])->name('classes.update');
        Route::post('/classes/{school_class}/activate', [ClassController::class, 'activate'])->name('classes.activate');
        Route::post('/classes/{school_class}/inactivate', [ClassController::class, 'inactivate'])->name('classes.inactivate');
        Route::post('/classes/{school_class}/delete', [ClassController::class, 'delete'])->name('classes.delete');

        Route::get('/sections', [SectionController::class, 'index'])->name('sections.index');
        Route::post('/sections', [SectionController::class, 'store'])->name('sections.store');
        Route::get('/sections/{section}', [SectionController::class, 'show'])->name('sections.show');
        Route::post('/sections/{section}/update', [SectionController::class, 'update'])->name('sections.update');
        Route::post('/sections/{section}/activate', [SectionController::class, 'activate'])->name('sections.activate');
        Route::post('/sections/{section}/inactivate', [SectionController::class, 'inactivate'])->name('sections.inactivate');
        Route::post('/sections/{section}/delete', [SectionController::class, 'delete'])->name('sections.delete');

        Route::get('/subjects', [SubjectController::class, 'index'])->name('subjects.index');
        Route::post('/subjects', [SubjectController::class, 'store'])->name('subjects.store');
        Route::get('/subjects/{subject}', [SubjectController::class, 'show'])->name('subjects.show');
        Route::post('/subjects/{subject}/update', [SubjectController::class, 'update'])->name('subjects.update');
        Route::post('/subjects/{subject}/activate', [SubjectController::class, 'activate'])->name('subjects.activate');
        Route::post('/subjects/{subject}/inactivate', [SubjectController::class, 'inactivate'])->name('subjects.inactivate');
        Route::post('/subjects/{subject}/delete', [SubjectController::class, 'delete'])->name('subjects.delete');
    });

    Route::prefix('students')->name('students.')->group(function () {
        Route::get('/', [StudentController::class, 'index'])->name('index');
        Route::post('/', [StudentController::class, 'store'])->name('store');
        Route::get('/by-class', [StudentController::class, 'byClass'])->name('byClass');
        Route::get('/by-section', [StudentController::class, 'bySection'])->name('bySection');
        Route::get('/{student}', [StudentController::class, 'show'])->name('show');
        Route::post('/{student}/activate', [StudentController::class, 'activate'])->name('activate');
        Route::post('/{student}/inactivate', [StudentController::class, 'inactivate'])->name('inactivate');
        Route::post('/{student}/delete', [StudentController::class, 'delete'])->name('delete');
        Route::post('/{student}/update', [StudentController::class, 'update'])->name('update');
        Route::post('/{student}/change-class', [StudentController::class, 'changeClass'])->name('changeClass');
        Route::post('/{student}/change-section', [StudentController::class, 'changeSection'])->name('changeSection');
        Route::post('/{student}/assign-section', [StudentController::class, 'assignSection'])->name('assignSection');
        Route::post('/{student}/set-roll', [StudentController::class, 'setRoll'])->name('setRoll');
        Route::get('/{student}/guardians', [StudentController::class, 'guardians'])->name('guardians');
        Route::post('/{student}/guardians', [StudentController::class, 'addGuardian'])->name('addGuardian');
        Route::post('/{student}/guardians/{guardian}/primary', [StudentController::class, 'setPrimaryGuardian'])->name('setPrimaryGuardian');
        Route::post('/{student}/guardians/{guardian}/delete', [StudentController::class, 'deleteGuardian'])->name('deleteGuardian');

        Route::get('/{student}/documents', [StudentDocumentController::class, 'index'])->name('documents');
        Route::post('/{student}/documents', [StudentDocumentController::class, 'store'])->name('documents.store');
        Route::post('/{student}/documents/{document}/delete', [StudentDocumentController::class, 'delete'])->name('documents.delete');

        Route::get('/{student}/photo', [StudentPhotoController::class, 'show'])->name('photo');
        Route::post('/{student}/photo', [StudentPhotoController::class, 'store'])->name('photo.store');
        Route::get('/{student}/photos/history', [StudentPhotoController::class, 'history'])->name('photo.history');

        Route::get('/{student}/timeline', [StudentTimelineController::class, 'index'])->name('timeline');

        Route::get('/id-card/templates', [IdCardController::class, 'templates'])->name('idCard.templates');
        Route::post('/id-card/templates', [IdCardController::class, 'storeTemplate'])->name('idCard.templates.store');
        Route::get('/{student}/id-card', [IdCardController::class, 'generate'])->name('idCard.generate');
        Route::post('/id-card/bulk-generate', [IdCardController::class, 'bulkGenerate'])->name('idCard.bulkGenerate');
    });

    Route::prefix('parent')->group(function () {
        Route::post('/link', [ParentPortalController::class, 'link'])->name('parent.link');
        Route::get('/children', [ParentPortalController::class, 'children'])->name('parent.children');
        Route::get('/dashboard', [ParentPortalController::class, 'dashboard'])->name('parent.dashboard');
        Route::get('/notifications', [ParentPortalController::class, 'notificationPrefs'])->name('parent.notifications');
        Route::post('/notifications', [ParentPortalController::class, 'updateNotificationPrefs'])->name('parent.notifications.update');
    });

    Route::prefix('behaviour')->group(function () {
        Route::get('/incidents', [BehaviourController::class, 'incidents']);
        Route::post('/incidents', [BehaviourController::class, 'storeIncident']);
        Route::get('/incidents/{incident}', [BehaviourController::class, 'showIncident']);
        Route::post('/incidents/{incident}/update', [BehaviourController::class, 'updateIncident']);
        Route::post('/incidents/{incident}/delete', [BehaviourController::class, 'deleteIncident']);
        Route::get('/actions', [BehaviourController::class, 'actions']);
        Route::post('/actions', [BehaviourController::class, 'storeAction']);
        Route::post('/actions/{action}/complete', [BehaviourController::class, 'completeAction']);
        Route::get('/positive', [BehaviourController::class, 'positiveBehaviours']);
        Route::post('/positive', [BehaviourController::class, 'storePositiveBehaviour']);
    });

    Route::prefix('health')->group(function () {
        Route::get('/records', [HealthController::class, 'healthRecords']);
        Route::post('/records', [HealthController::class, 'storeHealthRecord']);
        Route::get('/records/growth', [HealthController::class, 'growthChart']);
        Route::get('/vaccinations', [HealthController::class, 'vaccinations']);
        Route::post('/vaccinations', [HealthController::class, 'storeVaccination']);
        Route::get('/vaccinations/due', [HealthController::class, 'dueVaccinations']);
        Route::get('/medical-conditions', [HealthController::class, 'medicalConditions']);
        Route::post('/medical-conditions', [HealthController::class, 'storeMedicalCondition']);
        Route::get('/allergies', [HealthController::class, 'allergies']);
        Route::post('/allergies', [HealthController::class, 'storeAllergy']);
        Route::get('/allergies/critical', [HealthController::class, 'criticalAllergies']);
        Route::get('/checkups', [HealthController::class, 'checkups']);
        Route::post('/checkups', [HealthController::class, 'storeCheckup']);
        Route::get('/emergency-contacts', [HealthController::class, 'emergencyContacts']);
        Route::post('/emergency-contacts', [HealthController::class, 'storeEmergencyContact']);
        Route::post('/emergency-contacts/{contact}/set-primary', [HealthController::class, 'setPrimaryContact']);
        Route::get('/students/{student}/summary', [HealthController::class, 'studentHealthSummary']);
    });

    Route::prefix('tc')->group(function () {
        Route::get('/', [TransferCertificateController::class, 'index']);
        Route::post('/issue', [TransferCertificateController::class, 'issue']);
        Route::get('/{transferCertificate}', [TransferCertificateController::class, 'show']);
        Route::post('/{transferCertificate}/duplicate', [TransferCertificateController::class, 'issueDuplicate']);
        Route::post('/receive', [TransferCertificateController::class, 'receive']);
        Route::post('/{transferCertificate}/verify', [TransferCertificateController::class, 'verify']);
        Route::post('/verify-by-number', [TransferCertificateController::class, 'verifyByNumber']);
        Route::post('/{transferCertificate}/cancel', [TransferCertificateController::class, 'cancel']);
    });

    Route::prefix('dropouts')->group(function () {
        Route::get('/', [DropoutController::class, 'index']);
        Route::post('/', [DropoutController::class, 'store']);
        Route::get('/analytics', [DropoutController::class, 'analytics']);
        Route::get('/{dropoutRecord}', [DropoutController::class, 'show']);
        Route::post('/{dropoutRecord}/readmit', [DropoutController::class, 'readmit']);
        Route::get('/{dropoutRecord}/readmissions', [DropoutController::class, 'readmissionHistory']);
    });

    Route::prefix('attendance')->group(function () {
        Route::get('/periods', [AttendanceController::class, 'periods']);
        Route::post('/periods', [AttendanceController::class, 'storePeriod']);
        Route::post('/periods/{period}/update', [AttendanceController::class, 'updatePeriod']);
        Route::post('/periods/{period}/delete', [AttendanceController::class, 'deletePeriod']);

        Route::get('/', [AttendanceController::class, 'index']);
        Route::post('/', [AttendanceController::class, 'store']);
        Route::post('/bulk', [AttendanceController::class, 'markBulk']);

        Route::get('/regularizations', [AttendanceController::class, 'regularizationRequests']);
        Route::post('/regularizations', [AttendanceController::class, 'requestRegularization']);
        Route::post('/regularizations/{regularization}/review', [AttendanceController::class, 'reviewRegularization']);

        Route::get('/fingerprint-devices', [AttendanceController::class, 'devices']);
        Route::post('/fingerprint-devices', [AttendanceController::class, 'storeDevice']);
        Route::post('/fingerprint-devices/{device}/update', [AttendanceController::class, 'updateDevice']);
        Route::get('/fingerprint-logs', [AttendanceController::class, 'fingerprintLogs']);
        Route::post('/fingerprint-logs', [AttendanceController::class, 'storeFingerprintLog']);

        Route::get('/reports/daily', [AttendanceController::class, 'dailyReport']);
        Route::get('/reports/monthly', [AttendanceController::class, 'monthlyReport']);

        Route::get('/{attendance}', [AttendanceController::class, 'show']);
    });

    Route::prefix('reports')->group(function () {
        Route::get('/admission', [ReportController::class, 'admission']);
        Route::get('/student-summary', [ReportController::class, 'studentSummary']);
        Route::get('/health-summary', [ReportController::class, 'healthSummary']);
        Route::get('/attendance-summary', [ReportController::class, 'attendanceSummary']);
        Route::get('/behaviour-summary', [ReportController::class, 'behaviourSummary']);
    });

    Route::prefix('teachers')->group(function () {
        Route::get('/', [TeacherController::class, 'index']);
        Route::post('/', [TeacherController::class, 'store']);

        Route::post('/assign-subject', [TeacherController::class, 'assignSubject']);
        Route::post('/subject-assignments/{assignment}/remove', [TeacherController::class, 'removeSubjectAssignment']);

        Route::post('/assign-class-teacher', [TeacherController::class, 'assignClassTeacher']);
        Route::get('/class-teacher-assignments', [TeacherController::class, 'classTeacherAssignments']);
        Route::post('/class-teacher-assignments/{assignment}/remove', [TeacherController::class, 'removeClassTeacherAssignment']);

        Route::get('/workload', [TeacherController::class, 'workload']);

        Route::get('/{teacher}', [TeacherController::class, 'show']);
        Route::post('/{teacher}/update', [TeacherController::class, 'update']);
        Route::post('/{teacher}/activate', [TeacherController::class, 'activate']);
        Route::post('/{teacher}/inactivate', [TeacherController::class, 'inactivate']);

        Route::get('/{teacher}/qualifications', [TeacherController::class, 'qualifications']);
        Route::post('/{teacher}/qualifications', [TeacherController::class, 'addQualification']);
        Route::post('/{teacher}/qualifications/{qualification}/delete', [TeacherController::class, 'deleteQualification']);

        Route::get('/{teacher}/trainings', [TeacherController::class, 'trainings']);
        Route::post('/{teacher}/trainings', [TeacherController::class, 'addTraining']);
        Route::post('/{teacher}/trainings/{training}/delete', [TeacherController::class, 'deleteTraining']);

        Route::get('/{teacher}/experiences', [TeacherController::class, 'experiences']);
        Route::post('/{teacher}/experiences', [TeacherController::class, 'addExperience']);
        Route::post('/{teacher}/experiences/{experience}/delete', [TeacherController::class, 'deleteExperience']);

        Route::get('/{teacher}/documents', [TeacherController::class, 'documents']);
        Route::post('/{teacher}/documents', [TeacherController::class, 'addDocument']);
        Route::post('/{teacher}/documents/{document}/verify', [TeacherController::class, 'verifyDocument']);
        Route::post('/{teacher}/documents/{document}/delete', [TeacherController::class, 'deleteDocument']);

        Route::get('/{teacher}/subject-assignments', [TeacherController::class, 'subjectAssignments']);
    });

    Route::prefix('teacher-attendance')->controller(TeacherAttendanceController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'mark');
        Route::post('/bulk', 'bulk');
        Route::get('/sheet', 'sheet');
        Route::get('/pending', 'pending');
        Route::get('/{attendance}', 'show')->whereUuid('attendance');
        Route::post('/{attendance}/update', 'update')->whereUuid('attendance');
        Route::get('/{attendance}/audit', 'audit')->whereUuid('attendance');
        Route::get('/regularizations', 'regularizations');
        Route::post('/regularizations', 'requestRegularization');
        Route::post('/regularizations/{regularization}/review', 'reviewRegularization')->whereUuid('regularization');
        Route::get('/reports/daily', 'dailyReport');
        Route::get('/reports/monthly', 'monthlyReport');
        Route::get('/reports/leave-period', 'leavePeriodReport');
        Route::post('/finalize', 'finalize');
        Route::get('/finalization', 'finalizationStatus');
        Route::get('/salary-preview', 'salaryPreview');
        Route::get('/settings', 'showSettings');
        Route::post('/settings', 'updateSettings');
        Route::get('/fingerprints', 'fingerprints');
        Route::post('/fingerprints', 'enrollFingerprint');
        Route::post('/fingerprints/{fingerprint}/delete', 'deleteFingerprint')->whereUuid('fingerprint');
        Route::get('/fingerprint-punches', 'fingerprintPunches');
        Route::post('/fingerprint-punches', 'storeFingerprintPunches');
        Route::post('/fingerprint-punches/process', 'processFingerprintPunches');
    });

    Route::prefix('leaves')->controller(LeaveController::class)->group(function () {
        Route::get('/types', 'leaveTypes');
        Route::post('/types', 'storeLeaveType');
        Route::post('/types/{leaveType}/update', 'updateLeaveType')->whereUuid('leaveType');
        Route::post('/types/{leaveType}/delete', 'deleteLeaveType')->whereUuid('leaveType');
        Route::get('/balances', 'balances');
        Route::post('/balances', 'createBalance');
        Route::get('/applications', 'applications');
        Route::post('/apply', 'apply');
        Route::post('/applications/{application}/review', 'review')->whereUuid('application');
        Route::post('/applications/{application}/cancel', 'cancel')->whereUuid('application');
    });

    Route::prefix('salary')->controller(SalaryController::class)->group(function () {
        Route::get('/structures', 'structures');
        Route::post('/structures', 'storeStructure');
        Route::post('/structures/{structure}/update', 'updateStructure')->whereUuid('structure');
        Route::post('/structures/{structure}/delete', 'deleteStructure')->whereUuid('structure');

        Route::get('/teacher-salaries', 'salaries');
        Route::post('/teacher-salaries', 'storeSalary');
        Route::post('/teacher-salaries/{salary}/update', 'updateSalary')->whereUuid('salary');

        Route::get('/payslips', 'payslips');
        Route::post('/payslips/generate', 'generatePayslips');
        Route::post('/payslips/{payslip}/mark-paid', 'markPaid')->whereUuid('payslip');
    });

    Route::prefix('teacher-separations')->controller(TeacherSeparationController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('/{separation}', 'show')->whereUuid('separation');
        Route::post('/{separation}/review', 'review')->whereUuid('separation');
        Route::post('/{separation}/withdraw', 'withdraw')->whereUuid('separation');
        Route::get('/{separation}/documents', 'documents')->whereUuid('separation');
        Route::post('/{separation}/documents', 'storeDocument')->whereUuid('separation');
        Route::post('/{separation}/documents/{document}/delete', 'deleteDocument')->whereUuid('separation')->whereUuid('document');
        Route::get('/{separation}/letter', 'letter')->whereUuid('separation');
    });

    Route::prefix('teacher-settlements')->controller(TeacherSettlementController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/preview', 'preview');
        Route::post('/', 'store');
        Route::get('/{settlement}', 'show')->whereUuid('settlement');
        Route::post('/{settlement}/approve', 'approve')->whereUuid('settlement');
        Route::post('/{settlement}/pay', 'pay')->whereUuid('settlement');
        Route::get('/{settlement}/receipt', 'receipt')->whereUuid('settlement');
    });

    Route::prefix('recruitment')->controller(RecruitmentController::class)->group(function () {
        Route::get('/jobs', 'index');
        Route::post('/jobs', 'store');
        Route::post('/apply', 'apply');
        Route::get('/jobs/{jobPost}/applications', 'applications')->whereUuid('jobPost');
        Route::post('/applications/{application}/status', 'updateStatus')->whereUuid('application');
        Route::post('/applications/{application}/interview', 'scheduleInterview')->whereUuid('application');
        Route::post('/interviews/{schedule}/feedback', 'submitFeedback')->whereUuid('schedule');
        Route::post('/applications/{application}/offer', 'sendOffer')->whereUuid('application');
        Route::post('/offers/{offer}/response', 'offerResponse')->whereUuid('offer');
    });

    Route::prefix('onboarding')->controller(OnboardingController::class)->group(function () {
        Route::get('/{application}/tasks', 'index')->whereUuid('application');
        Route::post('/{application}/tasks', 'store')->whereUuid('application');
        Route::post('/tasks/{task}/complete', 'complete')->whereUuid('task');
        Route::delete('/tasks/{task}', 'destroy')->whereUuid('task');
    });

    Route::prefix('exam')->group(function () {
        Route::get('types', [ExamConfigurationController::class, 'indexTypes']);
        Route::post('types', [ExamConfigurationController::class, 'storeType']);
        Route::get('grading-systems', [ExamConfigurationController::class, 'indexGradingSystems']);
        Route::post('grading-systems', [ExamConfigurationController::class, 'storeGradingSystem']);
        Route::post('grading-systems/{system}/rules', [ExamConfigurationController::class, 'storeGradingRule'])->whereUuid('system');
        Route::post('subject-configs', [ExamConfigurationController::class, 'storeSubjectConfig']);
        Route::post('calculate-grade', [ExamConfigurationController::class, 'calculate']);
        Route::get('calendars', [ExamManagementController::class, 'indexCalendars']);
        Route::post('calendars', [ExamManagementController::class, 'storeCalendar']);
        Route::get('schedules', [ExamManagementController::class, 'indexSchedules']);
        Route::post('schedules', [ExamManagementController::class, 'storeSchedule']);
        Route::post('schedules/{schedule}/seating/auto-allocate', [ExamManagementController::class, 'autoAllocateSeating'])->whereUuid('schedule');
        Route::get('rooms', [ExamManagementController::class, 'indexRooms']);
        Route::post('rooms', [ExamManagementController::class, 'storeRoom']);
        Route::get('papers', [ExamPaperController::class, 'index']);
        Route::post('papers', [ExamPaperController::class, 'generate']);
        Route::get('papers/{paper}', [ExamPaperController::class, 'show'])->whereUuid('paper');
        Route::get('admit-cards', [ExamAdmitCardController::class, 'index']);
        Route::post('admit-cards', [ExamAdmitCardController::class, 'generate']);
        Route::post('admit-cards/bulk-generate', [ExamAdmitCardController::class, 'bulkGenerate']);
        Route::post('admit-cards/verify', [ExamAdmitCardController::class, 'verify']);
        Route::get('marks', [ExamResultController::class, 'indexMarks']);
        Route::post('marks/bulk', [ExamResultController::class, 'enterMarks']);
        Route::post('marks/{mark}/verify', [ExamResultController::class, 'verifyMark'])->whereUuid('mark');
        Route::get('results', [ExamResultController::class, 'indexResults']);
        Route::post('results/publish', [ExamResultController::class, 'publishResults']);
        Route::get('results/{result}', [ExamResultController::class, 'showResult'])->whereUuid('result');
    });
    Route::prefix('payroll')->group(function () {
        Route::get('processes', [PayrollController::class, 'indexProcesses']);
        Route::get('processes/{id}', [PayrollController::class, 'showProcess']);
        Route::post('bulk-process', [PayrollController::class, 'processBulk']);
        Route::post('bulk-lock/{id}', [PayrollController::class, 'lockProcess']);
        Route::get('components', [PayrollController::class, 'indexComponents']);
        Route::post('components', [PayrollController::class, 'storeComponent']);
        Route::get('grades', [PayrollController::class, 'indexGrades']);
        Route::post('grades', [PayrollController::class, 'storeGrade']);
        Route::get('tax-slabs', [PayrollController::class, 'indexTaxSlabs']);
        Route::post('tax-slabs', [PayrollController::class, 'storeTaxSlab']);
        Route::post('calculate-preview', [PayrollController::class, 'calculatePreview']);
    });

    Route::prefix('loans')->group(function () {
        Route::get('/', [LoanController::class, 'index']);
        Route::post('/', [LoanController::class, 'store']);
        Route::get('/{loan}', [LoanController::class, 'show'])->whereUuid('loan');
        Route::post('/{loan}/approve', [LoanController::class, 'approve'])->whereUuid('loan');
    });

    Route::prefix('appraisal')->group(function () {
        Route::get('kpis', [AppraisalController::class, 'indexKpis']);
        Route::post('kpis', [AppraisalController::class, 'storeKpi']);
        Route::post('submit-review', [AppraisalController::class, 'submitReview']);
        Route::post('finalize-review/{review}', [AppraisalController::class, 'finalizeReview'])->whereUuid('review');
        Route::post('grant-increment/{review}', [AppraisalController::class, 'grantIncrement'])->whereUuid('review');
        Route::get('reviews', [AppraisalController::class, 'indexReviews']);
    });

    Route::prefix('hr-analytics')->group(function () {
        Route::get('dashboard', [HrAnalyticsController::class, 'dashboard']);
        Route::get('payroll-cost', [HrAnalyticsController::class, 'payrollCostAnalysis']);
    });

    // ── Module 7: Fee Management ─────────────────────────────────────────
    Route::prefix('fees')->group(function () {

        // Fee Structures (Academic Year অনুযায়ী — Draft → Publish → Archive)
        Route::get('structures', [FeeStructureController::class, 'indexStructures']);
        Route::post('structures', [FeeStructureController::class, 'storeStructure']);
        Route::get('structures/{structure}', [FeeStructureController::class, 'showStructure']);
        Route::post('structures/{structure}/update', [FeeStructureController::class, 'updateStructure']);
        Route::post('structures/{structure}/publish', [FeeStructureController::class, 'publishStructure']);
        Route::post('structures/{structure}/archive', [FeeStructureController::class, 'archiveStructure']);

        // Fee Heads (fee categories incl. custom)
        Route::get('heads', [FeeStructureController::class, 'indexHeads']);
        Route::post('heads', [FeeStructureController::class, 'storeHead']);
        Route::post('heads/{head}/update', [FeeStructureController::class, 'updateHead']);
        Route::post('heads/{head}/delete', [FeeStructureController::class, 'deleteHead']);

        // Fee Structure Items — fee matrix (class × fee type, section/shift override, bulk % update)
        Route::get('structures/{structure}/items', [FeeStructureController::class, 'indexItems']);
        Route::post('structures/{structure}/items', [FeeStructureController::class, 'storeItems']);
        Route::post('structures/{structure}/items/bulk-update', [FeeStructureController::class, 'bulkUpdateItems']);
        Route::post('items/{item}/update', [FeeStructureController::class, 'updateItem']);
        Route::post('items/{item}/delete', [FeeStructureController::class, 'deleteItem']);

        // Fee Settings (generation day, due day, proration, partial payment, block rules, sibling/staff rates)
        Route::get('settings', [FeeStructureController::class, 'showSettings']);
        Route::post('settings', [FeeStructureController::class, 'updateSettings']);

        // Student Fee Profiles (residential / meal / transport applicability)
        Route::get('students/{student}/profile', [FeeStructureController::class, 'showFeeProfile']);
        Route::post('students/{student}/profile', [FeeStructureController::class, 'updateFeeProfile']);

        // Scholarships
        Route::get('scholarships', [FeeDiscountController::class, 'indexScholarships']);
        Route::post('scholarships', [FeeDiscountController::class, 'storeScholarship']);
        Route::post('scholarships/{scholarship}/update', [FeeDiscountController::class, 'updateScholarship']);
        Route::post('scholarships/{scholarship}/delete', [FeeDiscountController::class, 'deleteScholarship']);
        Route::post('scholarships/assign', [FeeDiscountController::class, 'assignScholarship']);
        Route::post('scholarship-assignments/{assignment}/remove', [FeeDiscountController::class, 'removeScholarshipAssignment']);
        Route::get('scholarships/reminders', [FeeDiscountController::class, 'scholarshipReminders']);

        // Discounts (sibling / staff-child / custom)
        Route::get('discounts', [FeeDiscountController::class, 'indexDiscounts']);
        Route::post('discounts', [FeeDiscountController::class, 'storeDiscount']);
        Route::post('discounts/{discount}/update', [FeeDiscountController::class, 'updateDiscount']);
        Route::post('discounts/{discount}/delete', [FeeDiscountController::class, 'deleteDiscount']);
        Route::post('discounts/recalculate-siblings', [FeeDiscountController::class, 'recalculateSiblings']);
        Route::post('discounts/recalculate-staff-child', [FeeDiscountController::class, 'recalculateStaffChild']);

        // Waivers
        Route::get('waivers', [FeeDiscountController::class, 'indexWaivers']);
        Route::post('waivers', [FeeDiscountController::class, 'storeWaiver']);
        Route::post('waivers/{waiver}/review', [FeeDiscountController::class, 'reviewWaiver']);

        // Bills
        Route::get('bills', [FeeBillController::class, 'index']);
        Route::get('bills/search-students', [FeeBillController::class, 'searchStudents']);
        Route::post('bills/generate-preview', [FeeBillController::class, 'generatePreview']);
        Route::post('bills/generate', [FeeBillController::class, 'generate']);
        Route::get('bills/aging-report', [FeeBillController::class, 'agingReport']);
        Route::get('bills/{bill}', [FeeBillController::class, 'show']);
        Route::post('bills/{bill}/items', [FeeBillController::class, 'addBillItem']);
        Route::post('bills/{bill}/items/{item}/update', [FeeBillController::class, 'updateBillItem']);
        Route::post('bills/{bill}/items/{item}/delete', [FeeBillController::class, 'deleteBillItem']);
        Route::post('bills/{bill}/lock', [FeeBillController::class, 'lockBill']);
        Route::post('bills/{bill}/unlock', [FeeBillController::class, 'unlockBill']);
        Route::post('bills/{bill}/cancel', [FeeBillController::class, 'cancelBill']);

        // Payments
        Route::get('payments', [FeePaymentController::class, 'index']);
        Route::post('payments/counter', [FeePaymentController::class, 'payCounter']);
        Route::post('payments/online', [FeePaymentController::class, 'payOnline']);
        Route::get('payments/{payment}', [FeePaymentController::class, 'show']);
        Route::post('payments/{payment}/confirm', [FeePaymentController::class, 'confirmOnline']);
        Route::post('payments/{payment}/fail', [FeePaymentController::class, 'failOnline']);
        Route::post('payments/{payment}/verify-bank', [FeePaymentController::class, 'verifyBankTransfer']);
        Route::get('payments/{payment}/receipt', [FeePaymentController::class, 'receipt']);
        Route::post('payments/{payment}/duplicate-receipt', [FeePaymentController::class, 'duplicateReceipt']);
        Route::post('payments/{payment}/cancel', [FeePaymentController::class, 'cancel']);

        // Late Fines
        Route::get('fines/settings', [FeeFineController::class, 'showSettings']);
        Route::post('fines/settings', [FeeFineController::class, 'updateSettings']);
        Route::post('fines/recalculate', [FeeFineController::class, 'recalculate']);
        Route::post('fines/waive', [FeeFineController::class, 'waive']);
        Route::post('fines/waive/bulk', [FeeFineController::class, 'bulkWaive']);
        Route::get('fines/waiver-history', [FeeFineController::class, 'waiverHistory']);

        // Refunds
        Route::get('refunds', [FeeRefundController::class, 'index']);
        Route::post('refunds/tc', [FeeRefundController::class, 'tcRefund']);
        Route::post('refunds/overpayment', [FeeRefundController::class, 'overpaymentRefund']);
        Route::post('refunds/security-deposit', [FeeRefundController::class, 'securityDepositRefund']);
        Route::get('refunds/{refund}', [FeeRefundController::class, 'show']);
        Route::post('refunds/{refund}/approve', [FeeRefundController::class, 'approve']);
        Route::post('refunds/{refund}/reject', [FeeRefundController::class, 'reject']);
        Route::post('refunds/{refund}/pay', [FeeRefundController::class, 'pay']);
        Route::get('refunds/{refund}/receipt', [FeeRefundController::class, 'receipt']);

        // Fee Blocks
        Route::get('blocks', [FeeBlockController::class, 'index']);
        Route::get('blocks/students/{student}', [FeeBlockController::class, 'checkStudent']);
        Route::post('blocks/recalculate', [FeeBlockController::class, 'recalculateAll']);
        Route::post('blocks/{block}/override', [FeeBlockController::class, 'override']);
        Route::post('blocks/{block}/remove-override', [FeeBlockController::class, 'removeOverride']);

        // Reports
        Route::get('reports/collection', [FeeReportController::class, 'collection']);
        Route::get('reports/outstanding', [FeeReportController::class, 'outstanding']);
        Route::get('reports/discounts', [FeeReportController::class, 'discounts']);
        Route::get('reports/financial-summary', [FeeReportController::class, 'financialSummary']);
    });

    // ── Module 8: Transport Management ─────────────────────────────────
    Route::prefix('transport')->group(function () {

        // ১. Vehicles
        Route::get('vehicles', [TransportVehicleController::class, 'index']);
        Route::get('vehicles/status-summary', [TransportVehicleController::class, 'statusSummary']);
        Route::post('vehicles', [TransportVehicleController::class, 'store']);
        Route::get('vehicles/{vehicle}', [TransportVehicleController::class, 'show']);
        Route::post('vehicles/{vehicle}/update', [TransportVehicleController::class, 'update']);
        Route::post('vehicles/{vehicle}/delete', [TransportVehicleController::class, 'delete']);
        Route::post('vehicles/{vehicle}/status', [TransportVehicleController::class, 'changeStatus']);
        Route::get('vehicles/{vehicle}/status-logs', [TransportVehicleController::class, 'statusLogs']);

        // Vehicle Documents (expiry tracking)
        Route::get('documents/expiring', [TransportVehicleController::class, 'expiringDocuments']);
        Route::get('vehicles/{vehicle}/documents', [TransportVehicleController::class, 'indexDocuments']);
        Route::post('vehicles/{vehicle}/documents', [TransportVehicleController::class, 'storeDocument']);
        Route::post('vehicle-documents/{document}/update', [TransportVehicleController::class, 'updateDocument']);
        Route::post('vehicle-documents/{document}/delete', [TransportVehicleController::class, 'deleteDocument']);

        // Vehicle Photos
        Route::get('vehicles/{vehicle}/photos', [TransportVehicleController::class, 'indexPhotos']);
        Route::post('vehicles/{vehicle}/photos', [TransportVehicleController::class, 'storePhoto']);
        Route::post('vehicle-photos/{photo}/delete', [TransportVehicleController::class, 'deletePhoto']);

        // ২. Drivers
        Route::get('drivers', [TransportDriverController::class, 'index']);
        Route::post('drivers', [TransportDriverController::class, 'store']);
        Route::get('drivers/{driver}', [TransportDriverController::class, 'show']);
        Route::post('drivers/{driver}/update', [TransportDriverController::class, 'update']);
        Route::post('drivers/{driver}/delete', [TransportDriverController::class, 'delete']);

        // Driver Licenses (renewal history সহ)
        Route::get('drivers/{driver}/licenses', [TransportDriverController::class, 'indexLicenses']);
        Route::post('drivers/{driver}/licenses', [TransportDriverController::class, 'storeLicense']);
        Route::post('driver-licenses/{license}/update', [TransportDriverController::class, 'updateLicense']);

        // Driver Medical Fitness
        Route::get('drivers/{driver}/medical-certificates', [TransportDriverController::class, 'indexMedicalCertificates']);
        Route::post('drivers/{driver}/medical-certificates', [TransportDriverController::class, 'storeMedicalCertificate']);
        Route::post('driver-medical-certificates/{certificate}/update', [TransportDriverController::class, 'updateMedicalCertificate']);
        Route::post('driver-medical-certificates/{certificate}/delete', [TransportDriverController::class, 'deleteMedicalCertificate']);

        // Helpers (conductor)
        Route::get('helpers', [TransportDriverController::class, 'indexHelpers']);
        Route::post('helpers', [TransportDriverController::class, 'storeHelper']);
        Route::get('helpers/{helper}', [TransportDriverController::class, 'showHelper']);
        Route::post('helpers/{helper}/update', [TransportDriverController::class, 'updateHelper']);
        Route::post('helpers/{helper}/delete', [TransportDriverController::class, 'deleteHelper']);
        Route::post('helpers/{helper}/assign', [TransportDriverController::class, 'assignHelper']);
        Route::get('helpers/{helper}/assignments', [TransportDriverController::class, 'indexHelperAssignments']);

        // ৩. Routes + Stops + Stop Fees
        Route::get('routes', [TransportRouteController::class, 'index']);
        Route::post('routes', [TransportRouteController::class, 'store']);
        Route::get('routes/{route}', [TransportRouteController::class, 'show']);
        Route::post('routes/{route}/update', [TransportRouteController::class, 'update']);
        Route::post('routes/{route}/delete', [TransportRouteController::class, 'delete']);

        Route::get('routes/{route}/stops', [TransportRouteController::class, 'indexStops']);
        Route::post('routes/{route}/stops', [TransportRouteController::class, 'storeStop']);
        Route::post('route-stops/{stop}/update', [TransportRouteController::class, 'updateStop']);
        Route::post('route-stops/{stop}/delete', [TransportRouteController::class, 'deleteStop']);
        Route::post('routes/{route}/stops/reorder', [TransportRouteController::class, 'reorderStops']);

        Route::get('routes/{route}/stop-fees', [TransportRouteController::class, 'indexStopFees']);
        Route::post('routes/{route}/stop-fees', [TransportRouteController::class, 'storeStopFees']);

        // Vehicle-Route Assignments (conflict check + emergency swap)
        Route::get('assignments/vehicles', [TransportAssignmentController::class, 'indexVehicleAssignments']);
        Route::get('assignments/available', [TransportAssignmentController::class, 'availableForRoute']);
        Route::post('assignments/vehicles', [TransportAssignmentController::class, 'storeVehicleAssignment']);
        Route::post('assignments/vehicles/{assignment}/end', [TransportAssignmentController::class, 'endVehicleAssignment']);
        Route::post('assignments/vehicles/{assignment}/swap', [TransportAssignmentController::class, 'swapVehicle']);

        // ৪. Student Transport Assignments (capacity + waitlist + fee link)
        Route::get('assignments/students', [TransportAssignmentController::class, 'indexStudentAssignments']);
        Route::post('assignments/students', [TransportAssignmentController::class, 'storeStudentAssignment']);
        Route::post('assignments/students/{assignment}/update', [TransportAssignmentController::class, 'updateStudentAssignment']);
        Route::post('assignments/students/{assignment}/cancel', [TransportAssignmentController::class, 'cancelStudentAssignment']);
        Route::get('routes/{route}/capacity', [TransportAssignmentController::class, 'routeCapacityReport']);
        Route::get('routes/{route}/waitlist', [TransportAssignmentController::class, 'routeWaitlist']);

        // ১. Maintenance (schedule + records + history/analysis)
        Route::get('maintenance/schedules', [TransportMaintenanceController::class, 'indexSchedules']);
        Route::post('maintenance/schedules', [TransportMaintenanceController::class, 'storeSchedule']);
        Route::post('maintenance/schedules/{schedule}/update', [TransportMaintenanceController::class, 'updateSchedule']);
        Route::post('maintenance/schedules/{schedule}/delete', [TransportMaintenanceController::class, 'deleteSchedule']);
        Route::get('maintenance/schedules/due', [TransportMaintenanceController::class, 'dueSchedules']);
        Route::get('maintenance/records', [TransportMaintenanceController::class, 'indexRecords']);
        Route::post('maintenance/records', [TransportMaintenanceController::class, 'storeRecord']);
        Route::post('maintenance/records/{record}/complete', [TransportMaintenanceController::class, 'completeRecord']);
        Route::post('maintenance/records/{record}/delete', [TransportMaintenanceController::class, 'deleteRecord']);
        Route::get('vehicles/{vehicle}/maintenance-history', [TransportMaintenanceController::class, 'vehicleHistory']);

        // ১. Fuel Management (entries + bulk + approve + efficiency + budget)
        Route::get('fuel/entries', [TransportFuelController::class, 'index']);
        Route::post('fuel/entries', [TransportFuelController::class, 'store']);
        Route::post('fuel/entries/bulk', [TransportFuelController::class, 'storeBulk']);
        Route::post('fuel/entries/{entry}/approve', [TransportFuelController::class, 'approve']);
        Route::post('fuel/entries/{entry}/delete', [TransportFuelController::class, 'deleteEntry']);
        Route::get('fuel/efficiency-report', [TransportFuelController::class, 'efficiencyReport']);
        Route::get('fuel/budgets', [TransportFuelController::class, 'indexBudgets']);
        Route::post('fuel/budgets', [TransportFuelController::class, 'storeBudget']);

        // ৫. Daily Trip Management (checklist start/end + GPS + boarding + delay + cancel)
        Route::get('trips', [TransportTripController::class, 'index']);
        Route::post('trips/start', [TransportTripController::class, 'start']);
        Route::post('trips/{trip}/end', [TransportTripController::class, 'end']);
        Route::post('trips/{trip}/review', [TransportTripController::class, 'review']);
        Route::post('trips/{trip}/location', [TransportTripController::class, 'recordLocation']);
        Route::get('trips/{trip}/live-position', [TransportTripController::class, 'livePosition']);
        Route::get('trips/{trip}/stops/{stop}/students', [TransportTripController::class, 'stopStudents']);
        Route::post('trips/{trip}/board', [TransportTripController::class, 'boardStudent']);
        Route::post('trips/{trip}/not-boarded', [TransportTripController::class, 'markNotBoarded']);
        Route::post('trips/{trip}/drop', [TransportTripController::class, 'dropStudent']);
        Route::post('trips/{trip}/delay', [TransportTripController::class, 'reportDelay']);
        Route::post('trips/cancel', [TransportTripController::class, 'cancel']);
        Route::get('trips/cancellations', [TransportTripController::class, 'cancellations']);

        // ২. Driver Attendance + Salary (payslip generate/pay)
        Route::get('driver-attendance', [TransportStaffController::class, 'indexAttendance']);
        Route::post('driver-attendance', [TransportStaffController::class, 'markAttendance']);
        Route::post('driver-attendance/{attendance}/assign-alternative', [TransportStaffController::class, 'assignAlternativeDriver']);
        Route::get('driver-salary/components', [TransportStaffController::class, 'indexSalaryComponents']);
        Route::post('driver-salary/components', [TransportStaffController::class, 'storeSalaryComponent']);
        Route::get('driver-salary/payslips', [TransportStaffController::class, 'indexPayslips']);
        Route::post('driver-salary/payslips/generate', [TransportStaffController::class, 'generatePayslip']);
        Route::post('driver-salary/payslips/{payslip}/pay', [TransportStaffController::class, 'payPayslip']);

        // ৬. Charter Trip + Vehicle Rent Income
        Route::get('charter-trips', [TransportFinanceController::class, 'indexCharterTrips']);
        Route::post('charter-trips', [TransportFinanceController::class, 'storeCharterTrip']);
        Route::post('charter-trips/{charter}/confirm', [TransportFinanceController::class, 'confirmCharterTrip']);
        Route::post('charter-trips/{charter}/complete', [TransportFinanceController::class, 'completeCharterTrip']);
        Route::post('charter-trips/{charter}/cancel', [TransportFinanceController::class, 'cancelCharterTrip']);
        Route::get('rent/contracts', [TransportFinanceController::class, 'indexRentContracts']);
        Route::post('rent/contracts', [TransportFinanceController::class, 'storeRentContract']);
        Route::post('rent/contracts/{contract}/end', [TransportFinanceController::class, 'endRentContract']);
        Route::get('rent/invoices', [TransportFinanceController::class, 'indexRentInvoices']);
        Route::post('rent/invoices/{invoice}/pay', [TransportFinanceController::class, 'payRentInvoice']);

        // ৭. Expense Ledger + ৮. Depreciation
        Route::get('expenses', [TransportFinanceController::class, 'indexExpenses']);
        Route::post('expenses', [TransportFinanceController::class, 'storeExpense']);
        Route::post('expenses/{expense}/delete', [TransportFinanceController::class, 'deleteExpense']);
        Route::get('depreciation/settings', [TransportFinanceController::class, 'indexDepreciation']);
        Route::post('depreciation/settings', [TransportFinanceController::class, 'storeDepreciation']);

        // ৮. P&L Reports (daily / monthly / annual / vehicle / route / dashboard)
        Route::get('pnl/daily', [TransportFinanceController::class, 'dailyPnl']);
        Route::get('pnl/monthly', [TransportFinanceController::class, 'monthlyPnl']);
        Route::get('pnl/annual', [TransportFinanceController::class, 'annualPnl']);
        Route::get('pnl/vehicles', [TransportFinanceController::class, 'vehiclePnl']);
        Route::get('pnl/routes', [TransportFinanceController::class, 'routePnl']);
        Route::get('pnl/dashboard', [TransportFinanceController::class, 'pnlDashboard']);
    });

    // ── Module 9: Hostel / Residential Management ─────────────────────
    Route::prefix('hostel')->group(function () {

        // ১. Buildings / Floors / Room Types / Rooms / Beds
        Route::get('buildings', [HostelRoomController::class, 'indexBuildings']);
        Route::post('buildings', [HostelRoomController::class, 'storeBuilding']);
        Route::post('buildings/{building}/update', [HostelRoomController::class, 'updateBuilding']);
        Route::post('buildings/{building}/status', [HostelRoomController::class, 'changeBuildingStatus']);
        Route::post('buildings/{building}/delete', [HostelRoomController::class, 'deleteBuilding']);

        Route::get('buildings/{building}/floors', [HostelRoomController::class, 'indexFloors']);
        Route::post('buildings/{building}/floors', [HostelRoomController::class, 'storeFloor']);
        Route::post('floors/{floor}/update', [HostelRoomController::class, 'updateFloor']);

        Route::get('room-types', [HostelRoomController::class, 'indexRoomTypes']);
        Route::post('room-types', [HostelRoomController::class, 'storeRoomType']);
        Route::post('room-types/{roomType}/update', [HostelRoomController::class, 'updateRoomType']);

        Route::get('rooms', [HostelRoomController::class, 'indexRooms']);
        Route::post('rooms', [HostelRoomController::class, 'storeRoom']);
        Route::post('rooms/{room}/update', [HostelRoomController::class, 'updateRoom']);
        Route::get('rooms/{room}/beds', [HostelRoomController::class, 'indexBeds']);
        Route::post('rooms/{room}/beds', [HostelRoomController::class, 'storeBed']);
        Route::post('beds/{bed}/update', [HostelRoomController::class, 'updateBed']);

        // Occupancy (color-coded dashboard + available rooms)
        Route::get('occupancy-report', [HostelRoomController::class, 'occupancyReport']);
        Route::get('available-rooms', [HostelRoomController::class, 'availableRooms']);

        // ২. Admission (applications + assign + allocation + deposit + room change)
        Route::post('applications', [HostelAdmissionController::class, 'storeApplication']);
        Route::get('applications', [HostelAdmissionController::class, 'indexApplications']);
        Route::post('applications/{application}/review', [HostelAdmissionController::class, 'reviewApplication']);
        Route::post('applications/assign-seat', [HostelAdmissionController::class, 'assignSeat']);
        Route::post('applications/batch-allocation-preview', [HostelAdmissionController::class, 'batchAllocationPreview']);

        Route::get('allocations', [HostelAdmissionController::class, 'indexAllocations']);
        Route::post('allocations', [HostelAdmissionController::class, 'storeAllocation']);
        Route::post('allocations/{allocation}/vacate', [HostelAdmissionController::class, 'vacateAllocation']);

        Route::get('deposits', [HostelAdmissionController::class, 'indexDeposits']);
        Route::post('deposits/{deposit}/pay', [HostelAdmissionController::class, 'payDeposit']);
        Route::post('deposit-refunds', [HostelAdmissionController::class, 'requestRefund']);
        Route::post('deposit-refunds/{refund}/review', [HostelAdmissionController::class, 'approveRefund']);
        Route::post('deposit-refunds/{refund}/pay', [HostelAdmissionController::class, 'payRefund']);

        Route::post('room-changes', [HostelAdmissionController::class, 'storeRoomChange']);
        Route::post('room-changes/{change}/review', [HostelAdmissionController::class, 'approveRoomChange']);
        Route::get('room-changes', [HostelAdmissionController::class, 'indexRoomChanges']);

        // ৩. Attendance (roll call + out pass)
        Route::get('roll-calls', [HostelAttendanceController::class, 'indexRollCalls']);
        Route::post('roll-calls', [HostelAttendanceController::class, 'storeRollCall']);
        Route::get('roll-calls/{rollCall}/attendances', [HostelAttendanceController::class, 'rollCallAttendances']);
        Route::get('attendance-report', [HostelAttendanceController::class, 'attendanceReport']);

        Route::post('out-passes', [HostelAttendanceController::class, 'storeOutPass']);
        Route::get('out-passes', [HostelAttendanceController::class, 'indexOutPasses']);
        Route::post('out-passes/{outPass}/parent-respond', [HostelAttendanceController::class, 'parentRespondOutPass']);
        Route::post('out-passes/{outPass}/warden-respond', [HostelAttendanceController::class, 'wardenRespondOutPass']);
        Route::post('out-passes/{outPass}/mark-out', [HostelAttendanceController::class, 'markOut']);
        Route::post('out-passes/{outPass}/mark-returned', [HostelAttendanceController::class, 'markReturned']);
        Route::get('out-passes/late-return-report', [HostelAttendanceController::class, 'lateReturnReport']);

        // ৪. Visitors (entry log + allowed list + blacklist + settings)
        Route::post('visitors', [HostelVisitorController::class, 'storeVisitor']);
        Route::get('visitors', [HostelVisitorController::class, 'indexVisitors']);
        Route::get('visitors/active', [HostelVisitorController::class, 'activeVisitors']);
        Route::post('visitors/{visitor}/host-respond', [HostelVisitorController::class, 'hostRespond']);
        Route::post('visitors/{visitor}/exit', [HostelVisitorController::class, 'markExit']);
        Route::post('visitors/{visitor}/extend', [HostelVisitorController::class, 'extendVisit']);

        Route::get('allowed-visitors', [HostelVisitorController::class, 'indexAllowedVisitors']);
        Route::post('allowed-visitors', [HostelVisitorController::class, 'storeAllowedVisitor']);
        Route::post('allowed-visitors/{allowedVisitor}/delete', [HostelVisitorController::class, 'deleteAllowedVisitor']);

        Route::get('visitor-blacklist', [HostelVisitorController::class, 'indexBlacklist']);
        Route::post('visitor-blacklist', [HostelVisitorController::class, 'storeBlacklist']);
        Route::post('visitor-blacklist/{blacklist}/remove', [HostelVisitorController::class, 'removeBlacklist']);

        Route::get('settings', [HostelVisitorController::class, 'showSettings']);
        Route::post('settings', [HostelVisitorController::class, 'updateSettings']);

        // ৫. Discipline (rules + violations + warnings + actions)
        Route::get('rules', [HostelDisciplineController::class, 'indexRules']);
        Route::post('rules', [HostelDisciplineController::class, 'storeRule']);
        Route::post('rules/{rule}/update', [HostelDisciplineController::class, 'updateRule']);
        Route::post('violations', [HostelDisciplineController::class, 'storeViolation']);
        Route::get('violations', [HostelDisciplineController::class, 'indexViolations']);
        Route::post('warnings', [HostelDisciplineController::class, 'issueWarning']);
        Route::get('warnings', [HostelDisciplineController::class, 'indexWarnings']);
        Route::post('warnings/{warning}/acknowledge', [HostelDisciplineController::class, 'acknowledgeWarning']);
        Route::post('disciplinary-actions', [HostelDisciplineController::class, 'storeAction']);
        Route::get('disciplinary-actions', [HostelDisciplineController::class, 'indexActions']);
        Route::get('discipline-profile', [HostelDisciplineController::class, 'studentDisciplineProfile']);

        // ৬. Maintenance (repair requests + costs + schedules + inspections)
        Route::post('repair-requests', [HostelMaintenanceController::class, 'storeRepairRequest']);
        Route::get('repair-requests', [HostelMaintenanceController::class, 'indexRepairRequests']);
        Route::post('repair-requests/{repairRequest}/status', [HostelMaintenanceController::class, 'updateRepairStatus']);
        Route::post('repair-requests/{repairRequest}/confirm', [HostelMaintenanceController::class, 'confirmRepair']);
        Route::post('repair-costs', [HostelMaintenanceController::class, 'storeRepairCost']);
        Route::get('repair-cost-report', [HostelMaintenanceController::class, 'repairCostReport']);
        Route::get('maintenance-schedules', [HostelMaintenanceController::class, 'indexSchedules']);
        Route::post('maintenance-schedules', [HostelMaintenanceController::class, 'storeSchedule']);
        Route::post('maintenance-schedules/{schedule}/complete', [HostelMaintenanceController::class, 'completeSchedule']);
        Route::post('inspections', [HostelMaintenanceController::class, 'storeInspection']);
        Route::get('inspections', [HostelMaintenanceController::class, 'indexInspections']);
        Route::get('poor-condition-rooms', [HostelMaintenanceController::class, 'poorConditionRooms']);

        // ৭. Finance (utilities + expenses + P&L)
        Route::post('utility-bills', [HostelFinanceController::class, 'storeUtilityBill']);
        Route::get('utility-bills', [HostelFinanceController::class, 'indexUtilityBills']);
        Route::post('utility-bills/{bill}/pay', [HostelFinanceController::class, 'payUtilityBill']);
        Route::get('expenses', [HostelFinanceController::class, 'indexExpenses']);
        Route::post('expenses', [HostelFinanceController::class, 'storeExpense']);
        Route::post('expenses/{expense}/delete', [HostelFinanceController::class, 'deleteExpense']);
        Route::get('pnl/monthly', [HostelFinanceController::class, 'monthlyPnl']);
        Route::get('pnl/buildings', [HostelFinanceController::class, 'buildingPnl']);
        Route::get('pnl/utility-trend', [HostelFinanceController::class, 'utilityTrend']);
    });

    // ── Module 10: Canteen Management (Phase 1 — Menu + Pricing) ──────
    Route::prefix('canteen')->group(function () {

        // ১. Categories (default + custom, reorder, inactive → items hide)
        Route::get('categories', [CanteenMenuController::class, 'indexCategories']);
        Route::post('categories', [CanteenMenuController::class, 'storeCategory']);
        Route::get('categories/{category}', [CanteenMenuController::class, 'showCategory']);
        Route::post('categories/{category}/update', [CanteenMenuController::class, 'updateCategory']);
        Route::post('categories/{category}/delete', [CanteenMenuController::class, 'deleteCategory']);
        Route::post('categories/reorder', [CanteenMenuController::class, 'reorderCategories']);

        // ২. Items (type, food type, unit, dual price, barcode, min stock, bulk)
        Route::get('items', [CanteenMenuController::class, 'indexItems']);
        Route::post('items', [CanteenMenuController::class, 'storeItem']);
        Route::get('items/{item}', [CanteenMenuController::class, 'showItem']);
        Route::post('items/{item}/update', [CanteenMenuController::class, 'updateItem']);
        Route::post('items/{item}/delete', [CanteenMenuController::class, 'deleteItem']);
        Route::post('items/barcode-lookup', [CanteenMenuController::class, 'lookupBarcode']);

        // Item Variants (চা Small/Medium/Large)
        Route::get('items/{item}/variants', [CanteenMenuController::class, 'indexVariants']);
        Route::post('items/{item}/variants', [CanteenMenuController::class, 'storeVariant']);
        Route::post('variants/{variant}/update', [CanteenMenuController::class, 'updateVariant']);
        Route::post('variants/{variant}/delete', [CanteenMenuController::class, 'deleteVariant']);

        // Nutrition (per serving)
        Route::get('items/{item}/nutrition', [CanteenMenuController::class, 'showNutrition']);
        Route::post('items/{item}/nutrition', [CanteenMenuController::class, 'updateNutrition']);

        // Allergens + Student Health Record match alert
        Route::post('items/{item}/allergens', [CanteenMenuController::class, 'storeAllergen']);
        Route::post('item-allergens/{allergen}/delete', [CanteenMenuController::class, 'deleteAllergen']);
        Route::post('items/{item}/allergen-check', [CanteenMenuController::class, 'checkAllergenMatch']);

        // ৩. Daily Menu (publish → notification, update কারণসহ, copy previous day)
        Route::get('daily-menus', [CanteenDailyMenuController::class, 'indexMenus']);
        Route::post('daily-menus', [CanteenDailyMenuController::class, 'storeMenu']);
        Route::get('daily-menus/{menu}', [CanteenDailyMenuController::class, 'showMenu']);
        Route::post('daily-menus/{menu}/update', [CanteenDailyMenuController::class, 'updateMenu']);
        Route::post('daily-menus/{menu}/delete', [CanteenDailyMenuController::class, 'deleteMenu']);
        Route::post('daily-menus/{menu}/items', [CanteenDailyMenuController::class, 'attachMenuItems']);
        Route::post('daily-menu-items/{menuItem}/delete', [CanteenDailyMenuController::class, 'detachMenuItem']);
        Route::post('daily-menus/{menu}/publish', [CanteenDailyMenuController::class, 'publishMenu']);
        Route::post('daily-menus/copy-previous-day', [CanteenDailyMenuController::class, 'copyPreviousDay']);
        Route::post('daily-menus/populate-from-plan', [CanteenDailyMenuController::class, 'populateFromPlan']);

        // Student App — আজকের Menu (category সাজানো, out-of-stock grayed, allergen)
        Route::get('today-menu', [CanteenDailyMenuController::class, 'todayMenu']);

        // ৪. Weekly Meal Plan (residential / day-student, publish, archive, estimate)
        Route::get('weekly-plans', [CanteenDailyMenuController::class, 'indexPlans']);
        Route::post('weekly-plans', [CanteenDailyMenuController::class, 'storePlan']);
        Route::get('weekly-plans/{plan}', [CanteenDailyMenuController::class, 'showPlan']);
        Route::post('weekly-plans/{plan}/update', [CanteenDailyMenuController::class, 'updatePlan']);
        Route::post('weekly-plans/{plan}/delete', [CanteenDailyMenuController::class, 'deletePlan']);
        Route::post('weekly-plans/{plan}/publish', [CanteenDailyMenuController::class, 'publishPlan']);
        Route::post('weekly-plans/{plan}/archive', [CanteenDailyMenuController::class, 'archivePlan']);
        Route::get('weekly-plans/{plan}/raw-material-estimate', [CanteenDailyMenuController::class, 'planRawMaterialEstimate']);

        // Plan Templates → Weekly Plan generate
        Route::get('plan-templates', [CanteenDailyMenuController::class, 'indexTemplates']);
        Route::post('plan-templates', [CanteenDailyMenuController::class, 'storeTemplate']);
        Route::post('plan-templates/{template}/delete', [CanteenDailyMenuController::class, 'deleteTemplate']);
        Route::post('plan-templates/generate-plan', [CanteenDailyMenuController::class, 'generatePlanFromTemplate']);

        // ৫. Price Management (effective date, reason, preview, % threshold, history)
        Route::get('price-changes', [CanteenPriceController::class, 'indexPriceChanges']);
        Route::post('price-changes', [CanteenPriceController::class, 'storePriceChange']);
        Route::post('price-changes/{change}/approve', [CanteenPriceController::class, 'approvePriceChange']);
        Route::post('price-changes/{change}/reject', [CanteenPriceController::class, 'rejectPriceChange']);
        Route::post('price-changes/apply-due', [CanteenPriceController::class, 'applyDuePriceChanges']);
        Route::get('items/{item}/price-history', [CanteenPriceController::class, 'itemPriceHistory']);
        Route::get('items/{item}/effective-price', [CanteenPriceController::class, 'effectivePrice']);

        // Special Pricing (Eid / Anniversary / End of Day discount)
        Route::get('special-prices', [CanteenPriceController::class, 'indexSpecialPrices']);
        Route::post('special-prices', [CanteenPriceController::class, 'storeSpecialPrice']);
        Route::post('special-prices/{special}/delete', [CanteenPriceController::class, 'deleteSpecialPrice']);

        // Combo / Bundle Offer (Lunch Set)
        Route::get('combos', [CanteenPriceController::class, 'indexCombos']);
        Route::post('combos', [CanteenPriceController::class, 'storeCombo']);
        Route::post('combos/{combo}/update', [CanteenPriceController::class, 'updateCombo']);
        Route::post('combos/{combo}/delete', [CanteenPriceController::class, 'deleteCombo']);

        // ৬. Digital Wallet (auto-create, recharge, auto-recharge, limits, refund)
        Route::get('wallets', [CanteenWalletController::class, 'indexWallets']);
        Route::post('wallets/ensure', [CanteenWalletController::class, 'ensureWallet']);
        Route::post('wallets/lookup', [CanteenWalletController::class, 'lookupWallet']);
        Route::get('wallets/{wallet}', [CanteenWalletController::class, 'showWallet']);
        Route::get('wallets/{wallet}/statement', [CanteenWalletController::class, 'walletStatement']);
        Route::post('wallets/recharge', [CanteenWalletController::class, 'recharge']);
        Route::post('wallets/auto-recharge', [CanteenWalletController::class, 'setupAutoRecharge']);
        Route::post('wallets/limits', [CanteenWalletController::class, 'setLimits']);
        Route::get('wallet-settings', [CanteenWalletController::class, 'showSettings']);
        Route::post('wallet-settings', [CanteenWalletController::class, 'updateSettings']);

        // Wallet Refund (TC / year-end / close / error)
        Route::post('wallet-refunds', [CanteenWalletController::class, 'storeRefundRequest']);
        Route::get('wallet-refunds', [CanteenWalletController::class, 'indexRefunds']);
        Route::post('wallet-refunds/{refund}/approve', [CanteenWalletController::class, 'approveRefund']);
        Route::post('wallet-refunds/{refund}/pay', [CanteenWalletController::class, 'payRefund']);

        // ৭. POS (counter sale, mixed/split payment, void, receipt, quick sale, rush mode)
        Route::post('pos/sales', [CanteenPosController::class, 'storeSale']);
        Route::post('pos/sales/{sale}/cancel', [CanteenPosController::class, 'cancelSale']);
        Route::post('pos/sales/{sale}/void', [CanteenPosController::class, 'voidSale']);
        Route::get('pos/sales/{sale}/receipt', [CanteenPosController::class, 'showReceipt']);
        Route::post('pos/receipt/verify', [CanteenPosController::class, 'verifyReceiptQr']);

        // Quick Sale Buttons (fast-moving items)
        Route::get('pos/quick-sale', [CanteenPosController::class, 'indexQuickSale']);
        Route::post('pos/quick-sale', [CanteenPosController::class, 'storeQuickSaleButton']);
        Route::post('pos/quick-sale/{button}/delete', [CanteenPosController::class, 'deleteQuickSaleButton']);

        // Dynamic QR (mobile one-time, 5 min validity)
        Route::post('pos/dynamic-qr', [CanteenPosController::class, 'generateDynamicQr']);

        // ৮. Inventory — Raw Materials (category, unit, min/max stock, perishable)
        Route::get('raw-materials', [CanteenInventoryController::class, 'indexMaterials']);
        Route::post('raw-materials', [CanteenInventoryController::class, 'storeMaterial']);
        Route::get('raw-materials/{material}', [CanteenInventoryController::class, 'showMaterial']);
        Route::post('raw-materials/{material}/update', [CanteenInventoryController::class, 'updateMaterial']);
        Route::post('raw-materials/{material}/delete', [CanteenInventoryController::class, 'deleteMaterial']);

        // Stock Entries (batch, mfg/expiry, QC pass/fail, approve, FIFO)
        Route::get('stock-entries', [CanteenInventoryController::class, 'indexStockEntries']);
        Route::post('stock-entries', [CanteenInventoryController::class, 'storeStockEntry']);
        Route::post('stock-entries/{entry}/approve', [CanteenInventoryController::class, 'approveStockEntry']);
        Route::post('stock-entries/{entry}/reject', [CanteenInventoryController::class, 'rejectStockEntry']);

        // Stock Adjustments (wastage/theft/correction — reason mandatory, approve)
        Route::get('stock-adjustments', [CanteenInventoryController::class, 'indexAdjustments']);
        Route::post('stock-adjustments', [CanteenInventoryController::class, 'storeAdjustment']);
        Route::post('stock-adjustments/{adjustment}/approve', [CanteenInventoryController::class, 'approveAdjustment']);
        Route::post('stock-adjustments/{adjustment}/reject', [CanteenInventoryController::class, 'rejectAdjustment']);

        // Recipes (ingredients + auto cost) + Production (bulk cook, FIFO deduct)
        Route::get('recipes', [CanteenInventoryController::class, 'indexRecipes']);
        Route::post('recipes', [CanteenInventoryController::class, 'storeRecipe']);
        Route::post('recipes/{recipe}/update', [CanteenInventoryController::class, 'updateRecipe']);
        Route::post('production-entries', [CanteenInventoryController::class, 'storeProduction']);

        // Variance (Theoretical vs Actual, high variance alert)
        Route::get('variances', [CanteenInventoryController::class, 'indexVariances']);
        Route::post('variances', [CanteenInventoryController::class, 'storeVariance']);

        // Purchase Orders (auto draft from low stock, approve, receive → stock)
        Route::get('purchase-orders', [CanteenInventoryController::class, 'indexPurchaseOrders']);
        Route::post('purchase-orders/auto-generate', [CanteenInventoryController::class, 'generateAutoPurchaseOrder']);
        Route::post('purchase-orders/{order}/approve', [CanteenInventoryController::class, 'approvePurchaseOrder']);
        Route::post('purchase-orders/{order}/receive', [CanteenInventoryController::class, 'receivePurchaseOrder']);

        // Inventory Dashboard (low stock, expiring, stock value, wastage)
        Route::get('inventory-report', [CanteenInventoryController::class, 'inventoryReport']);

        // ৯. Vendor — Contracts (4 type, terms, renewal, terminate)
        Route::get('vendor-contracts', [CanteenVendorController::class, 'indexContracts']);
        Route::post('vendor-contracts', [CanteenVendorController::class, 'storeContract']);
        Route::get('vendor-contracts/{contract}', [CanteenVendorController::class, 'showContract']);
        Route::post('vendor-contracts/{contract}/update', [CanteenVendorController::class, 'updateContract']);
        Route::post('vendor-contracts/{contract}/terminate', [CanteenVendorController::class, 'terminateContract']);
        Route::post('vendor-contracts/{contract}/renewals', [CanteenVendorController::class, 'storeRenewal']);
        Route::get('vendor-contracts/{contract}/performance', [CanteenVendorController::class, 'vendorPerformance']);

        // Rent (setup, monthly auto invoice, payment record)
        Route::post('vendor-contracts/{contract}/rent-setup', [CanteenVendorController::class, 'setupRent']);
        Route::get('vendor-rent-invoices', [CanteenVendorController::class, 'indexRentInvoices']);
        Route::post('vendor-rent-invoices/{invoice}/pay', [CanteenVendorController::class, 'payRentInvoice']);

        // Revenue Sharing (POS verify, discrepancy flag, reconciliation)
        Route::post('vendor-contracts/{contract}/revenue-shares', [CanteenVendorController::class, 'submitRevenueShare']);
        Route::post('vendor-revenue-shares/{share}/reconcile', [CanteenVendorController::class, 'reconcileRevenueShare']);

        // Complaints (6 type, repeat → contract review)
        Route::get('vendor-complaints', [CanteenVendorController::class, 'indexComplaints']);
        Route::post('vendor-complaints', [CanteenVendorController::class, 'storeComplaint']);
        Route::post('vendor-complaints/{complaint}/notify-vendor', [CanteenVendorController::class, 'notifyVendor']);
        Route::post('vendor-complaints/{complaint}/respond', [CanteenVendorController::class, 'vendorResponse']);
        Route::post('vendor-complaints/{complaint}/resolve', [CanteenVendorController::class, 'resolveComplaint']);

        // Hygiene Inspection (8-point checklist, score, repeated failure → termination)
        Route::get('hygiene-inspections', [CanteenVendorController::class, 'indexInspections']);
        Route::post('vendor-contracts/{contract}/inspections', [CanteenVendorController::class, 'storeInspection']);

        // ১০. Residential Meal — attendance (QR/manual/fingerprint, miss → notify)
        Route::post('meal-attendance', [CanteenMealController::class, 'storeAttendance']);
        Route::get('meal-attendance/count', [CanteenMealController::class, 'mealCountReport']);
        Route::get('students/{student}/meal-status', [CanteenMealController::class, 'studentMealStatus']);
        Route::post('meal-attendance/{attendance}/special-served', [CanteenMealController::class, 'markSpecialServed']);

        // Special Diet (profile, kitchen list, change request → approve)
        Route::post('diet-profiles', [CanteenMealController::class, 'storeDietProfile']);
        Route::get('kitchen/diet-list', [CanteenMealController::class, 'kitchenDietList']);
        Route::post('diet-change-requests', [CanteenMealController::class, 'storeDietChangeRequest']);
        Route::get('diet-change-requests', [CanteenMealController::class, 'indexDietChangeRequests']);
        Route::post('diet-change-requests/{changeRequest}/review', [CanteenMealController::class, 'reviewDietChangeRequest']);

        // Guest Meal (pre-book/walk-in, cash or host wallet)
        Route::post('guest-meals', [CanteenMealController::class, 'storeGuestMeal']);
        Route::get('guest-meals', [CanteenMealController::class, 'indexGuestMeals']);
        Route::post('guest-meals/{guestMeal}/pay', [CanteenMealController::class, 'payGuestMeal']);

        // Monthly Meal Bill (3 method, confirm → Fee Module)
        Route::post('meal-bills/generate', [CanteenMealController::class, 'generateMonthBills']);
        Route::get('meal-bills', [CanteenMealController::class, 'indexMealBills']);
        Route::get('meal-bills/{bill}', [CanteenMealController::class, 'showMealBill']);
        Route::post('meal-bills/{bill}/confirm', [CanteenMealController::class, 'confirmMealBill']);
        Route::get('meal-settings', [CanteenMealController::class, 'showMealSettings']);
        Route::post('meal-settings', [CanteenMealController::class, 'updateMealSettings']);

        // ১১. P&L — daily, day-end (cash count + discrepancy), expense ledger
        Route::get('pnl/daily', [CanteenFinanceController::class, 'dailyPnl']);
        Route::get('reports/daily-sales', [CanteenFinanceController::class, 'dailySalesReport']);
        Route::post('day-ends', [CanteenFinanceController::class, 'storeDayEnd']);
        Route::get('day-ends', [CanteenFinanceController::class, 'indexDayEnds']);
        Route::get('expenses', [CanteenFinanceController::class, 'indexExpenses']);
        Route::post('expenses', [CanteenFinanceController::class, 'storeExpense']);

        // Item Margin + ABC Analysis + Annual P&L
        Route::get('reports/item-margins', [CanteenFinanceController::class, 'itemMargins']);
        Route::get('pnl/annual', [CanteenFinanceController::class, 'annualPnl']);

        // Dashboards — Sales / Wallet / Compliance
        Route::get('dashboard/sales', [CanteenFinanceController::class, 'salesDashboard']);
        Route::get('dashboard/wallet', [CanteenFinanceController::class, 'walletDashboard']);
        Route::get('dashboard/compliance', [CanteenFinanceController::class, 'complianceDashboard']);
    });

    // ── Module 26: System Settings ─────────────────────────────────────
    Route::prefix('settings')->group(function () {

        // ১. School Profile — identity, branding, contact, legal, address
        Route::middleware('permission:settings.view')->group(function () {
            Route::get('/profile', [SchoolProfileController::class, 'index']);
            Route::get('/profile/working-days', [SchoolProfileController::class, 'showWorkingDays']);
            Route::get('/profile/working-days/monthly-count', [SchoolProfileController::class, 'monthlyWorkingDayCount']);
            Route::get('/profile/year-transition', [SchoolProfileController::class, 'showYearTransition']);
            Route::get('/languages', [SchoolProfileController::class, 'indexLanguages']);
            Route::get('/export', [SchoolProfileController::class, 'exportSettings']);
        });

        Route::middleware('permission:settings.edit')->group(function () {
            Route::post('/profile/update', [SchoolProfileController::class, 'update']);
            Route::post('/profile/address', [SchoolProfileController::class, 'saveAddress']);
            Route::post('/profile/contact', [SchoolProfileController::class, 'saveContact']);
            Route::post('/profile/working-days', [SchoolProfileController::class, 'updateWorkingDays']);
            Route::post('/profile/year-transition', [SchoolProfileController::class, 'updateYearTransition']);
            Route::post('/import', [SchoolProfileController::class, 'importSettings']);
            Route::post('/rollback/{auditLog}', [SchoolProfileController::class, 'rollbackSetting'])->whereUuid('auditLog');
        });

        // Languages (Settings Management)
        Route::middleware('permission:settings.edit')->group(function () {
            Route::post('/languages', [SchoolProfileController::class, 'storeLanguage']);
            Route::post('/languages/{language}/set-default', [SchoolProfileController::class, 'setDefaultLanguage'])->whereUuid('language');
            Route::post('/languages/{language}/delete', [SchoolProfileController::class, 'deleteLanguage'])->whereUuid('language');
        });

        // Holiday Calendar
        Route::middleware('permission:settings.view')->group(function () {
            Route::get('/holidays', [SchoolProfileController::class, 'indexHolidays']);
            Route::get('/holidays/{holiday}', [SchoolProfileController::class, 'showHoliday'])->whereUuid('holiday');
        });
        Route::middleware('permission:settings.edit')->group(function () {
            Route::post('/holidays', [SchoolProfileController::class, 'storeHoliday']);
            Route::post('/holidays/bulk-import', [SchoolProfileController::class, 'bulkImportHolidays']);
            Route::post('/holidays/{holiday}/update', [SchoolProfileController::class, 'updateHoliday'])->whereUuid('holiday');
            Route::post('/holidays/{holiday}/delete', [SchoolProfileController::class, 'deleteHoliday'])->whereUuid('holiday');
        });

        // ২. Role & Permission
        Route::middleware('permission:settings.roles')->group(function () {
            Route::get('/roles', [RolePermissionController::class, 'indexRoles']);
            Route::post('/roles', [RolePermissionController::class, 'storeRole']);
            Route::get('/roles/{role}', [RolePermissionController::class, 'showRole'])->whereUuid('role');
            Route::post('/roles/{role}/update', [RolePermissionController::class, 'updateRole'])->whereUuid('role');
            Route::post('/roles/{role}/delete', [RolePermissionController::class, 'deleteRole'])->whereUuid('role');
            Route::get('/roles/{role}/matrix', [RolePermissionController::class, 'roleMatrix'])->whereUuid('role');
            Route::post('/roles/{role}/matrix', [RolePermissionController::class, 'saveRoleMatrix'])->whereUuid('role');
            Route::get('/roles/compare/{roleA}/{roleB}', [RolePermissionController::class, 'compareRoles'])->whereUuid(['roleA', 'roleB']);
            Route::get('/roles/{role}/users', [RolePermissionController::class, 'roleUsers'])->whereUuid('role');
            Route::post('/roles/assign', [RolePermissionController::class, 'assignRole']);
            Route::post('/roles/{role}/users/{user}/remove', [RolePermissionController::class, 'removeUserRole'])->whereUuid(['role', 'user']);
            Route::get('/permissions', [RolePermissionController::class, 'indexPermissions']);
            Route::get('/users/{user}/permissions', [RolePermissionController::class, 'userEffectivePermissions'])->whereUuid('user');
            Route::post('/users/{user}/permissions', [RolePermissionController::class, 'storeUserPermission'])->whereUuid('user');
            Route::post('/users/{user}/permissions/{permission}/remove', [RolePermissionController::class, 'removeUserPermission'])->whereUuid(['user', 'permission']);
        });

        // নিজের permission দেখা — সব authenticated user পারবে
        Route::get('/my/permissions', [RolePermissionController::class, 'myPermissions']);

        // ৩. Notification Settings
        Route::middleware('permission:settings.view')->group(function () {
            Route::get('/notification/channels', [NotificationSettingsController::class, 'showChannels']);
            Route::get('/notification/providers', [NotificationSettingsController::class, 'showProviders']);
            Route::get('/notification/sms-balance', [NotificationSettingsController::class, 'smsBalance']);
            Route::get('/notification/templates', [NotificationSettingsController::class, 'indexTemplates']);
        });
        Route::middleware('permission:settings.edit')->group(function () {
            Route::post('/notification/channels', [NotificationSettingsController::class, 'updateChannels']);
            Route::post('/notification/providers', [NotificationSettingsController::class, 'updateProviders']);
            Route::post('/notification/test-send', [NotificationSettingsController::class, 'testSend']);
            Route::post('/notification/templates', [NotificationSettingsController::class, 'storeTemplate']);
            Route::post('/notification/templates/preview', [NotificationSettingsController::class, 'previewTemplate']);
            Route::post('/notification/templates/{template}/update', [NotificationSettingsController::class, 'updateTemplate'])->whereUuid('template');
            Route::post('/notification/templates/{template}/delete', [NotificationSettingsController::class, 'deleteTemplate'])->whereUuid('template');
        });

        // User notification preferences + notification list (self-service)
        Route::get('/notification/preferences', [NotificationSettingsController::class, 'myPreferences']);
        Route::post('/notification/preferences', [NotificationSettingsController::class, 'updateMyPreferences']);
        Route::get('/notifications', [NotificationSettingsController::class, 'myNotifications']);
        Route::post('/notifications/{notification}/read', [NotificationSettingsController::class, 'markNotificationRead'])->whereUuid('notification');

        // ৪. Integration Settings
        Route::middleware('permission:settings.view')->group(function () {
            Route::get('/integrations', [IntegrationSettingsController::class, 'index']);
        });
        Route::middleware('permission:settings.edit')->group(function () {
            Route::post('/integrations', [IntegrationSettingsController::class, 'store']);
            Route::post('/integrations/{integration}/update', [IntegrationSettingsController::class, 'update'])->whereUuid('integration');
            Route::post('/integrations/{integration}/test', [IntegrationSettingsController::class, 'test'])->whereUuid('integration');
            Route::post('/integrations/{integration}/toggle', [IntegrationSettingsController::class, 'toggle'])->whereUuid('integration');
        });

        // ৫. Security Settings — password policy, session policy, IP whitelist, login attempts
        Route::middleware('permission:settings.view')->group(function () {
            Route::get('/security/password-policy', [SecuritySettingsController::class, 'showPasswordPolicy']);
            Route::get('/security/session-policy', [SecuritySettingsController::class, 'showSessionPolicy']);
            Route::get('/security/ip-whitelist', [SecuritySettingsController::class, 'indexIpWhitelist']);
            Route::get('/security/login-attempts', [SecuritySettingsController::class, 'indexLoginAttempts']);
            Route::get('/security/locked-users', [SecuritySettingsController::class, 'indexLockedUsers']);
            Route::get('/security/2fa/users/{user}', [SecuritySettingsController::class, 'user2faStatus'])->whereUuid('user');
        });
        Route::middleware('permission:settings.edit')->group(function () {
            Route::post('/security/password-policy', [SecuritySettingsController::class, 'updatePasswordPolicy']);
            Route::post('/security/session-policy', [SecuritySettingsController::class, 'updateSessionPolicy']);
            Route::post('/security/ip-whitelist', [SecuritySettingsController::class, 'storeIpWhitelist']);
            Route::post('/security/ip-whitelist/{entry}/update', [SecuritySettingsController::class, 'updateIpWhitelist'])->whereUuid('entry');
            Route::post('/security/ip-whitelist/{entry}/delete', [SecuritySettingsController::class, 'deleteIpWhitelist'])->whereUuid('entry');
            Route::post('/security/users/{user}/unlock', [SecuritySettingsController::class, 'unlockUser'])->whereUuid('user');
        });

        // 2FA + Trusted Devices + Sessions (self-service — নিজের account)
        Route::post('/security/change-password', [SecuritySettingsController::class, 'changePassword']);
        Route::post('/security/2fa/setup', [SecuritySettingsController::class, 'setup2fa']);
        Route::post('/security/2fa/verify', [SecuritySettingsController::class, 'verify2fa']);
        Route::post('/security/2fa/backup-codes/regenerate', [SecuritySettingsController::class, 'regenerateBackupCodes']);
        Route::post('/security/2fa/disable', [SecuritySettingsController::class, 'disable2fa']);
        Route::get('/security/trusted-devices', [SecuritySettingsController::class, 'indexTrustedDevices']);
        Route::post('/security/trusted-devices/{device}/revoke', [SecuritySettingsController::class, 'revokeTrustedDevice'])->whereUuid('device');
        Route::get('/security/sessions', [SecuritySettingsController::class, 'indexSessions']);
        Route::post('/security/sessions/{id}/terminate', [SecuritySettingsController::class, 'terminateSession'])->whereNumber('id');
        Route::post('/security/sessions/terminate-others', [SecuritySettingsController::class, 'terminateOtherSessions']);

        // ৬. Audit Log
        Route::middleware('permission:settings.view')->group(function () {
            Route::get('/audit-logs', [AuditLogController::class, 'index']);
            Route::get('/audit-logs/verify', [AuditLogController::class, 'verifyChain']);
            Route::get('/audit-logs/suspicious', [AuditLogController::class, 'suspicious']);
            Route::get('/audit-logs/export', [AuditLogController::class, 'export']);
            Route::get('/audit-logs/timeline/{user}', [AuditLogController::class, 'timeline'])->whereUuid('user');
            Route::get('/audit-logs/{log}', [AuditLogController::class, 'show'])->whereUuid('log');
        });

        // ৭. Backup & Restore
        Route::middleware('permission:settings.view')->group(function () {
            Route::get('/backups/settings', [BackupController::class, 'showSettings']);
            Route::get('/backups', [BackupController::class, 'index']);
            Route::get('/backups/{backup}', [BackupController::class, 'show'])->whereUuid('backup');
            Route::get('/backups/{backup}/download', [BackupController::class, 'download'])->whereUuid('backup');
        });
        Route::middleware('permission:settings.edit')->group(function () {
            Route::post('/backups/settings', [BackupController::class, 'updateSettings']);
            Route::post('/backups', [BackupController::class, 'store']);
            Route::post('/backups/{backup}/verify', [BackupController::class, 'verify'])->whereUuid('backup');
            Route::post('/backups/{backup}/restore', [BackupController::class, 'restore'])->whereUuid('backup');
            Route::post('/backups/retention/run', [BackupController::class, 'runRetention']);
        });

        // ৮. API Management — API Keys + Third Party Apps
        Route::middleware('permission:settings.roles')->group(function () {
            Route::get('/api-keys', [ApiKeyManagementController::class, 'index']);
            Route::post('/api-keys', [ApiKeyManagementController::class, 'store']);
            Route::post('/api-keys/{apiKey}/revoke', [ApiKeyManagementController::class, 'revoke'])->whereUuid('apiKey');
            Route::post('/api-keys/{apiKey}/rotate', [ApiKeyManagementController::class, 'rotate'])->whereUuid('apiKey');
            Route::get('/api-keys/{apiKey}/logs', [ApiKeyManagementController::class, 'keyLogs'])->whereUuid('apiKey');
            Route::get('/api-logs', [ApiKeyManagementController::class, 'indexLogs']);
            Route::get('/api-analytics', [ApiKeyManagementController::class, 'analytics']);

            // Third Party Access Control (Register → Approval → Revoke)
            Route::get('/third-party-apps', [ApiKeyManagementController::class, 'indexThirdPartyApps']);
            Route::post('/third-party-apps', [ApiKeyManagementController::class, 'storeThirdPartyApp']);
            Route::post('/third-party-apps/{app}/approve', [ApiKeyManagementController::class, 'approveThirdPartyApp'])->whereUuid('app');
            Route::post('/third-party-apps/{app}/reject', [ApiKeyManagementController::class, 'rejectThirdPartyApp'])->whereUuid('app');
            Route::post('/third-party-apps/{app}/revoke', [ApiKeyManagementController::class, 'revokeThirdPartyApp'])->whereUuid('app');
        });

        // ৮. Webhooks
        Route::middleware('permission:settings.roles')->group(function () {
            Route::get('/webhooks', [WebhookController::class, 'index']);
            Route::post('/webhooks', [WebhookController::class, 'store']);
            Route::get('/webhooks/{webhook}', [WebhookController::class, 'show'])->whereUuid('webhook');
            Route::post('/webhooks/{webhook}/update', [WebhookController::class, 'update'])->whereUuid('webhook');
            Route::post('/webhooks/{webhook}/delete', [WebhookController::class, 'destroy'])->whereUuid('webhook');
            Route::post('/webhooks/{webhook}/test', [WebhookController::class, 'test'])->whereUuid('webhook');
            Route::get('/webhooks/{webhook}/deliveries', [WebhookController::class, 'deliveries'])->whereUuid('webhook');
            Route::post('/webhook-deliveries/{delivery}/retry', [WebhookController::class, 'retryDelivery'])->whereUuid('delivery');
        });
    });

    // ── Module 11: Library Management (Phase 1 — Book Catalog, Copies, Shelves, Import, Barcode/QR) ──
    Route::prefix('library')->group(function () {

        // Categories (custom hierarchy: Main → Sub → Sub-sub + stats)
        Route::get('categories', [LibraryCategoryController::class, 'indexCategories']);
        Route::get('categories/stats', [LibraryCategoryController::class, 'categoryStats']);
        Route::post('categories', [LibraryCategoryController::class, 'storeCategory']);
        Route::get('categories/{category}', [LibraryCategoryController::class, 'showCategory']);
        Route::post('categories/{category}/update', [LibraryCategoryController::class, 'updateCategory']);
        Route::post('categories/{category}/delete', [LibraryCategoryController::class, 'deleteCategory']);

        // Tags (multiple per book, popular tags, tag cloud)
        Route::get('tags', [LibraryCategoryController::class, 'indexTags']);
        Route::post('tags', [LibraryCategoryController::class, 'storeTag']);
        Route::post('tags/{tag}/update', [LibraryCategoryController::class, 'updateTag']);
        Route::post('tags/{tag}/delete', [LibraryCategoryController::class, 'deleteTag']);

        // Shelves (Section → Row → Shelf → Position, capacity, Dewey auto suggestion, location label)
        Route::get('shelves', [LibraryShelfController::class, 'indexShelves']);
        Route::get('shelves/suggest', [LibraryShelfController::class, 'suggestShelf']);
        Route::post('shelves', [LibraryShelfController::class, 'storeShelf']);
        Route::get('shelves/{shelf}', [LibraryShelfController::class, 'showShelf']);
        Route::post('shelves/{shelf}/update', [LibraryShelfController::class, 'updateShelf']);
        Route::post('shelves/{shelf}/delete', [LibraryShelfController::class, 'deleteShelf']);
        Route::get('shelves/{shelf}/label', [LibraryShelfController::class, 'shelfLabel']);
        Route::get('dewey', [LibraryShelfController::class, 'deweyClasses']);

        // Books (catalog, ISBN validation/Google Books auto-fill, uploads, bulk import)
        Route::get('books', [LibraryBookController::class, 'indexBooks']);
        Route::get('books/isbn/validate', [LibraryBookController::class, 'validateIsbn']);
        Route::get('books/isbn/lookup', [LibraryBookController::class, 'lookupIsbn']);
        Route::get('books/import-template', [LibraryBookController::class, 'importTemplate']);
        Route::post('books/import', [LibraryBookController::class, 'importBooks']);
        Route::post('books/cover-upload', [LibraryBookController::class, 'uploadCover']);
        Route::post('books/toc-upload', [LibraryBookController::class, 'uploadTableOfContents']);
        Route::post('books', [LibraryBookController::class, 'storeBook']);
        Route::get('books/{book}', [LibraryBookController::class, 'showBook']);
        Route::post('books/{book}/update', [LibraryBookController::class, 'updateBook']);
        Route::post('books/{book}/delete', [LibraryBookController::class, 'deleteBook']);

        // Copies (multiple copies per title, accession, status summary, history, misplaced)
        Route::get('books/{book}/copies', [LibraryCopyController::class, 'indexCopies']);
        Route::get('books/{book}/copies/summary', [LibraryCopyController::class, 'copySummary']);
        Route::post('books/{book}/copies', [LibraryCopyController::class, 'storeCopy']);
        Route::get('copies/misplaced', [LibraryCopyController::class, 'misplacedCopies']);
        Route::get('copies/{copy}', [LibraryCopyController::class, 'showCopy']);
        Route::post('copies/{copy}/update', [LibraryCopyController::class, 'updateCopy']);
        Route::post('copies/{copy}/delete', [LibraryCopyController::class, 'deleteCopy']);
        Route::get('copies/{copy}/history', [LibraryCopyController::class, 'copyHistory']);
        Route::post('copies/{copy}/barcode', [LibraryCopyController::class, 'regenerateBarcode']);
        Route::get('copies/{copy}/label', [LibraryCopyController::class, 'copyLabel']);
        Route::get('copies/{copy}/qr', [LibraryCopyController::class, 'copyQr']);

        // Bulk Labels & Scanner Integration (USB / Bluetooth / Mobile camera)
        Route::post('labels/bulk', [LibraryCopyController::class, 'bulkLabels']);
        Route::post('scan', [LibraryCopyController::class, 'scanLookup']);

        // Import Batches (summary, error report, rollback)
        Route::get('import-batches', [LibraryBookController::class, 'indexImportBatches']);
        Route::get('import-batches/{batch}', [LibraryBookController::class, 'showImportBatch']);
        Route::get('import-batches/{batch}/error-report', [LibraryBookController::class, 'importErrorReport']);
        Route::post('import-batches/{batch}/rollback', [LibraryBookController::class, 'rollbackImportBatch']);

        // ── Phase 2: Digital Resource, Online Reading & Analytics ──
        Route::get('settings', [LibrarySettingController::class, 'showSettings']);
        Route::post('settings/update', [LibrarySettingController::class, 'updateSettings']);

        Route::get('digital-resources', [LibraryDigitalResourceController::class, 'indexResources']);
        Route::get('digital-resources/popular', [LibraryDigitalResourceController::class, 'popularResources']);
        Route::post('digital-resources', [LibraryDigitalResourceController::class, 'storeResource']);
        Route::get('digital-resources/{resource}', [LibraryDigitalResourceController::class, 'showResource'])->whereUuid('resource');
        Route::post('digital-resources/{resource}/update', [LibraryDigitalResourceController::class, 'updateResource'])->whereUuid('resource');
        Route::post('digital-resources/{resource}/delete', [LibraryDigitalResourceController::class, 'deleteResource'])->whereUuid('resource');
        Route::get('digital-resources/{resource}/stream', [LibraryDigitalResourceController::class, 'streamResource'])->whereUuid('resource');
        Route::get('digital-resources/{resource}/reader', [LibraryDigitalResourceController::class, 'readerConfig'])->whereUuid('resource');
        Route::post('digital-resources/{resource}/reader/start-session', [LibraryDigitalResourceController::class, 'startReading'])->whereUuid('resource');
        Route::get('digital-resources/{resource}/progress', [LibraryDigitalResourceController::class, 'showProgress'])->whereUuid('resource');
        Route::post('digital-resources/{resource}/progress', [LibraryDigitalResourceController::class, 'saveReadingProgress'])->whereUuid('resource');
        Route::get('digital-resources/{resource}/bookmarks', [LibraryDigitalResourceController::class, 'indexBookmarks'])->whereUuid('resource');
        Route::post('digital-resources/{resource}/bookmarks', [LibraryDigitalResourceController::class, 'storeBookmark'])->whereUuid('resource');
        Route::get('digital-resources/{resource}/analytics', [LibraryDigitalResourceController::class, 'resourceAnalytics'])->whereUuid('resource');
        Route::get('digital-resources/{resource}/queue', [LibraryDigitalBorrowingController::class, 'queueStatus'])->whereUuid('resource');
        Route::post('digital-resources/{resource}/borrow', [LibraryDigitalBorrowingController::class, 'borrowResource'])->whereUuid('resource');
        Route::post('digital-resources/{resource}/reserve', [LibraryDigitalBorrowingController::class, 'reserveResource'])->whereUuid('resource');
        Route::get('digital-analytics/overview', [LibraryDigitalResourceController::class, 'overviewAnalytics']);

        Route::post('reading-sessions/{session}/heartbeat', [LibraryDigitalResourceController::class, 'heartbeatSession'])->whereUuid('session');
        Route::post('reading-sessions/{session}/end', [LibraryDigitalResourceController::class, 'endSession'])->whereUuid('session');
        Route::post('reading-bookmarks/{bookmark}/update', [LibraryDigitalResourceController::class, 'updateBookmark'])->whereUuid('bookmark');
        Route::post('reading-bookmarks/{bookmark}/delete', [LibraryDigitalResourceController::class, 'deleteBookmark'])->whereUuid('bookmark');

        // ── Phase 2: Digital Borrowing & Reservation Queue ─────────
        Route::get('digital-borrowings', [LibraryDigitalBorrowingController::class, 'indexBorrowings']);
        Route::post('digital-borrowings/{borrowing}/renew', [LibraryDigitalBorrowingController::class, 'renewBorrowing'])->whereUuid('borrowing');
        Route::post('digital-borrowings/{borrowing}/return', [LibraryDigitalBorrowingController::class, 'returnBorrowing'])->whereUuid('borrowing');
        Route::get('digital-reservations', [LibraryDigitalBorrowingController::class, 'indexReservations']);
        Route::post('digital-reservations/{reservation}/cancel', [LibraryDigitalBorrowingController::class, 'cancelReservation'])->whereUuid('reservation');

        // ── Phase 2: Member Management (Policies, Cards, Members) ──
        Route::get('policies', [LibraryPolicyController::class, 'indexPolicies']);
        Route::get('policies/defaults', [LibraryPolicyController::class, 'policyDefaults']);
        Route::post('policies', [LibraryPolicyController::class, 'storePolicy']);
        Route::get('policies/{policy}', [LibraryPolicyController::class, 'showPolicy'])->whereUuid('policy');
        Route::post('policies/{policy}/update', [LibraryPolicyController::class, 'updatePolicy'])->whereUuid('policy');
        Route::post('policies/{policy}/delete', [LibraryPolicyController::class, 'deletePolicy'])->whereUuid('policy');

        Route::get('card-templates', [LibraryCardController::class, 'indexTemplates']);
        Route::post('card-templates', [LibraryCardController::class, 'storeTemplate']);
        Route::get('card-templates/{template}', [LibraryCardController::class, 'showTemplate'])->whereUuid('template');
        Route::post('card-templates/{template}/update', [LibraryCardController::class, 'updateTemplate'])->whereUuid('template');
        Route::post('card-templates/{template}/delete', [LibraryCardController::class, 'deleteTemplate'])->whereUuid('template');
        Route::post('card-templates/{template}/default', [LibraryCardController::class, 'setDefaultTemplate'])->whereUuid('template');

        Route::get('members', [LibraryMemberController::class, 'indexMembers']);
        Route::get('members/identify', [LibraryMemberController::class, 'identify']);
        Route::post('members', [LibraryMemberController::class, 'storeMember']);
        Route::get('members/{member}', [LibraryMemberController::class, 'showMember'])->whereUuid('member');
        Route::post('members/{member}/update', [LibraryMemberController::class, 'updateMember'])->whereUuid('member');
        Route::post('members/{member}/status', [LibraryMemberController::class, 'updateStatus'])->whereUuid('member');
        Route::get('members/{member}/status-history', [LibraryMemberController::class, 'statusHistory'])->whereUuid('member');
        Route::get('members/{member}/dashboard', [LibraryMemberController::class, 'dashboard'])->whereUuid('member');
        Route::get('members/{member}/limits', [LibraryMemberController::class, 'limits'])->whereUuid('member');
        Route::post('members/{member}/limit-overrides', [LibraryMemberController::class, 'grantOverride'])->whereUuid('member');
        Route::post('limit-overrides/{override}/revoke', [LibraryMemberController::class, 'revokeOverride'])->whereUuid('override');
        Route::get('members/{member}/cards', [LibraryCardController::class, 'memberCards'])->whereUuid('member');
        Route::post('members/{member}/cards', [LibraryCardController::class, 'issueCard'])->whereUuid('member');

        Route::get('cards', [LibraryCardController::class, 'indexCards']);
        Route::post('cards/scan', [LibraryCardController::class, 'scanCard']);
        Route::post('cards/{card}/reissue', [LibraryCardController::class, 'reissueCard'])->whereUuid('card');
        Route::post('cards/{card}/lost', [LibraryCardController::class, 'markCardLost'])->whereUuid('card');
        Route::post('cards/{card}/invalidate', [LibraryCardController::class, 'invalidateCard'])->whereUuid('card');
        Route::get('cards/{card}/print-data', [LibraryCardController::class, 'cardPrintData'])->whereUuid('card');
        Route::get('cards/{card}/digital-card', [LibraryCardController::class, 'digitalCard'])->whereUuid('card');
        Route::get('cards/{card}/history', [LibraryCardController::class, 'cardHistory'])->whereUuid('card');

        // ── Phase 3: Issue/Return, Renewal, Reservation/Hold, Overdue, Lost Book ──
        Route::get('issues', [LibraryCirculationController::class, 'indexIssues']);
        Route::get('issues/overdue', [LibraryCirculationController::class, 'overdueList']);
        Route::get('issues/overdue-reports', [LibraryCirculationController::class, 'overdueReports']);
        Route::post('issues', [LibraryCirculationController::class, 'issueBook']);
        Route::get('issues/{issue}', [LibraryCirculationController::class, 'showIssue'])->whereUuid('issue');
        Route::get('issues/{issue}/receipt', [LibraryCirculationController::class, 'issueReceiptData'])->whereUuid('issue');
        Route::post('issues/{issue}/return', [LibraryCirculationController::class, 'returnBook'])->whereUuid('issue');
        Route::post('issues/{issue}/renew', [LibraryCirculationController::class, 'renewIssue'])->whereUuid('issue');
        Route::post('issues/{issue}/lost', [LibraryCirculationController::class, 'markLost'])->whereUuid('issue');

        Route::get('members/{member}/issues', [LibraryCirculationController::class, 'memberIssues'])->whereUuid('member');
        Route::get('members/{member}/borrowing-eligibility', [LibraryCirculationController::class, 'eligibility'])->whereUuid('member');
        Route::post('members/{member}/borrowing-privilege', [LibraryCirculationController::class, 'updateBorrowingPrivilege'])->whereUuid('member');

        Route::get('reservations', [LibraryCirculationController::class, 'indexReservations']);
        Route::post('reservations', [LibraryCirculationController::class, 'reserveBook']);
        Route::post('reservations/{reservation}/cancel', [LibraryCirculationController::class, 'cancelReservation'])->whereUuid('reservation');
        Route::post('reservations/{reservation}/hold', [LibraryCirculationController::class, 'updateHold'])->whereUuid('reservation');
        Route::get('books/{book}/queue', [LibraryCirculationController::class, 'queueStatus'])->whereUuid('book');

        Route::get('lost-books', [LibraryCirculationController::class, 'indexLostBooks']);
        Route::post('lost-books/{lostBook}/recover', [LibraryCirculationController::class, 'recoverLost'])->whereUuid('lostBook');

        // ── Phase 3: Fine Management (Overdue/Damage/Lost, Payment, Waiver, Dispute) ──
        Route::get('fines', [LibraryFineController::class, 'indexFines']);
        Route::get('fines/dashboard', [LibraryFineController::class, 'dashboard']);
        Route::get('fines/reports/monthly-waivers', [LibraryFineController::class, 'monthlyWaiverReport']);
        Route::get('fines/{fine}', [LibraryFineController::class, 'showFine'])->whereUuid('fine');
        Route::post('fines/{fine}/payments', [LibraryFineController::class, 'recordPayment'])->whereUuid('fine');
        Route::post('fines/{fine}/waivers', [LibraryFineController::class, 'recordWaiver'])->whereUuid('fine');
        Route::post('fines/{fine}/disputes', [LibraryFineController::class, 'createDispute'])->whereUuid('fine');

        Route::get('fine-payments', [LibraryFineController::class, 'indexPayments']);
        Route::get('fine-payments/{payment}/receipt', [LibraryFineController::class, 'paymentReceipt'])->whereUuid('payment');
        Route::get('fine-waivers', [LibraryFineController::class, 'indexWaivers']);
        Route::post('fine-waivers/{waiver}/approve', [LibraryFineController::class, 'approveWaiver'])->whereUuid('waiver');
        Route::post('fine-waivers/{waiver}/reject', [LibraryFineController::class, 'rejectWaiver'])->whereUuid('waiver');

        Route::get('damage-assessments', [LibraryFineController::class, 'indexDamageAssessments']);
        Route::get('damage-assessments/{assessment}', [LibraryFineController::class, 'showDamageAssessment'])->whereUuid('assessment');
        Route::get('damage-disputes', [LibraryFineController::class, 'indexDamageDisputes']);
        Route::post('damage-disputes/{dispute}/review', [LibraryFineController::class, 'reviewDamageDispute'])->whereUuid('dispute');

        Route::get('members/{member}/fine-statement', [LibraryFineController::class, 'memberStatement'])->whereUuid('member');

        // ── Phase 4: Inventory Management (Stock Verification, Weeding, Withdrawal, Purchase, Asset Valuation) ──
        Route::prefix('inventory')->group(function () {
            // Stock Verification
            Route::get('stock-verifications', [LibraryInventoryController::class, 'indexVerifications']);
            Route::get('stock-verifications/schedule', [LibraryInventoryController::class, 'verificationSchedule']);
            Route::post('stock-verifications', [LibraryInventoryController::class, 'storeVerification']);
            Route::get('stock-verifications/{verification}', [LibraryInventoryController::class, 'showVerification'])->whereUuid('verification');
            Route::post('stock-verifications/{verification}/start', [LibraryInventoryController::class, 'startVerification'])->whereUuid('verification');
            Route::post('stock-verifications/{verification}/scan', [LibraryInventoryController::class, 'scanVerification'])->whereUuid('verification');
            Route::post('stock-verifications/{verification}/complete', [LibraryInventoryController::class, 'completeVerification'])->whereUuid('verification');
            Route::get('stock-verifications/{verification}/discrepancy-report', [LibraryInventoryController::class, 'verificationDiscrepancyReport'])->whereUuid('verification');
            Route::post('stock-verifications/{verification}/archive', [LibraryInventoryController::class, 'archiveVerification'])->whereUuid('verification');
            Route::post('stock-verifications/{verification}/items/{item}/resolve', [LibraryInventoryController::class, 'resolveVerificationItem'])->whereUuid('verification')->whereUuid('item');

            // Weeding
            Route::get('weeding', [LibraryInventoryController::class, 'indexWeeding']);
            Route::post('weeding/generate', [LibraryInventoryController::class, 'generateWeeding']);
            Route::get('weeding/{recommendation}', [LibraryInventoryController::class, 'showWeeding'])->whereUuid('recommendation');
            Route::post('weeding/{recommendation}/review', [LibraryInventoryController::class, 'reviewWeeding'])->whereUuid('recommendation');

            // Withdrawal / Disposal
            Route::get('withdrawals', [LibraryInventoryController::class, 'indexWithdrawals']);
            Route::get('withdrawals/archive', [LibraryInventoryController::class, 'withdrawalArchive']);
            Route::post('withdrawals', [LibraryInventoryController::class, 'storeWithdrawal']);
            Route::get('withdrawals/{withdrawal}', [LibraryInventoryController::class, 'showWithdrawal'])->whereUuid('withdrawal');
            Route::post('withdrawals/{withdrawal}/record-income', [LibraryInventoryController::class, 'recordDisposalIncome'])->whereUuid('withdrawal');

            // Purchase Recommendations
            Route::get('purchase-recommendations', [LibraryInventoryController::class, 'indexPurchaseRecommendations']);
            Route::get('purchase-recommendations/report', [LibraryInventoryController::class, 'purchaseRecommendationReport']);
            Route::post('purchase-recommendations/generate', [LibraryInventoryController::class, 'generatePurchaseRecommendations']);
            Route::post('purchase-recommendations', [LibraryInventoryController::class, 'storePurchaseRecommendation']);
            Route::get('purchase-recommendations/{recommendation}', [LibraryInventoryController::class, 'showPurchaseRecommendation'])->whereUuid('recommendation');
            Route::post('purchase-recommendations/{recommendation}/dismiss', [LibraryInventoryController::class, 'dismissRecommendation'])->whereUuid('recommendation');

            // Purchase Requests
            Route::get('purchase-requests', [LibraryInventoryController::class, 'indexPurchaseRequests']);
            Route::post('purchase-requests', [LibraryInventoryController::class, 'storePurchaseRequest']);
            Route::get('purchase-requests/{purchaseRequest}', [LibraryInventoryController::class, 'showPurchaseRequest'])->whereUuid('purchaseRequest');
            Route::post('purchase-requests/{purchaseRequest}/approve', [LibraryInventoryController::class, 'approvePurchaseRequest'])->whereUuid('purchaseRequest');
            Route::post('purchase-requests/{purchaseRequest}/reject', [LibraryInventoryController::class, 'rejectPurchaseRequest'])->whereUuid('purchaseRequest');
            Route::post('purchase-requests/{purchaseRequest}/receive', [LibraryInventoryController::class, 'receivePurchaseRequest'])->whereUuid('purchaseRequest');
        });

        // Asset Valuation / Depreciation / Annual Asset Report
        Route::prefix('assets')->group(function () {
            Route::get('valuation', [LibraryAssetController::class, 'valuation']);
            Route::get('depreciation', [LibraryAssetController::class, 'depreciation']);
            Route::get('annual-report', [LibraryAssetController::class, 'annualReport']);
            Route::get('annual-records', [LibraryAssetController::class, 'indexAnnualRecords']);
            Route::post('annual-records', [LibraryAssetController::class, 'generateAnnualRecord']);
            Route::get('annual-records/{record}', [LibraryAssetController::class, 'showAnnualRecord'])->whereUuid('record');
            Route::post('annual-records/{record}/mark-recorded', [LibraryAssetController::class, 'markAnnualRecordRecorded'])->whereUuid('record');
        });

        // ── Phase 4: OPAC (Online Public Access Catalog) ──
        Route::prefix('opac')->group(function () {
            Route::get('search', [LibraryOpacController::class, 'search']);
            Route::get('suggest', [LibraryOpacController::class, 'suggest']);
            Route::get('popular-searches', [LibraryOpacController::class, 'popularSearches']);
            Route::get('search-history', [LibraryOpacController::class, 'searchHistory']);

            Route::get('books/{book}', [LibraryOpacController::class, 'showBook'])->whereUuid('book');
            Route::get('books/{book}/reviews', [LibraryOpacController::class, 'listReviews'])->whereUuid('book');
            Route::post('books/{book}/reviews', [LibraryOpacController::class, 'upsertReview'])->whereUuid('book');
            Route::get('books/{book}/similar', [LibraryOpacController::class, 'similarBooks'])->whereUuid('book');
            Route::get('books/{book}/reservation-info', [LibraryOpacController::class, 'reservationInfo'])->whereUuid('book');
            Route::post('books/{book}/reserve', [LibraryOpacController::class, 'reserveBook'])->whereUuid('book');
            Route::post('reservations/{reservation}/cancel', [LibraryOpacController::class, 'cancelReservation'])->whereUuid('reservation');

            // Reading Lists
            Route::get('reading-lists', [LibraryOpacController::class, 'indexReadingLists']);
            Route::post('reading-lists', [LibraryOpacController::class, 'storeReadingList']);
            Route::get('reading-lists/{list}', [LibraryOpacController::class, 'showReadingList'])->whereUuid('list');
            Route::post('reading-lists/{list}/update', [LibraryOpacController::class, 'updateReadingList'])->whereUuid('list');
            Route::delete('reading-lists/{list}', [LibraryOpacController::class, 'deleteReadingList'])->whereUuid('list');
            Route::post('reading-lists/{list}/books', [LibraryOpacController::class, 'addBookToList'])->whereUuid('list');
            Route::delete('reading-lists/{list}/books/{book}', [LibraryOpacController::class, 'removeBookFromList'])->whereUuid('list')->whereUuid('book');

            // Reading Statistics, Achievement Badges, Borrowing History & Member Fine Dashboard
            Route::get('reading-stats', [LibraryMemberActivityController::class, 'readingStats']);
            Route::get('badges', [LibraryMemberActivityController::class, 'badges']);
            Route::post('badges', [LibraryMemberActivityController::class, 'storeBadge']);
            Route::delete('badges/{badge}', [LibraryMemberActivityController::class, 'deleteBadge'])->whereUuid('badge');
            Route::get('borrowing-history', [LibraryMemberActivityController::class, 'borrowingHistory']);
            Route::get('borrowing-history/export', [LibraryMemberActivityController::class, 'borrowingHistoryExport']);
            Route::get('fines', [LibraryMemberActivityController::class, 'fines']);
        });

        // ── Phase 4: Reporting & Analytics ──
        Route::prefix('reports')->group(function () {
            Route::get('circulation', [LibraryReportController::class, 'circulation']);
            Route::get('collection', [LibraryReportController::class, 'collection']);
            Route::get('members', [LibraryReportController::class, 'members']);
            Route::get('financial', [LibraryReportController::class, 'financial']);
            Route::get('usage', [LibraryReportController::class, 'usage']);
        });
    });

    // ── Module 12: Accounting & Finance ─────────────────────────────────
    Route::prefix('accounting')->group(function () {
        // Settings (code ranges)
        Route::get('settings', [AccountController::class, 'settings']);
        Route::put('settings', [AccountController::class, 'updateSettings']);

        // Chart of Accounts
        Route::get('accounts', [AccountController::class, 'indexAccounts']);
        Route::get('accounts/next-code', [AccountController::class, 'nextCode']);
        Route::post('accounts', [AccountController::class, 'storeAccount']);
        Route::get('accounts/{account}', [AccountController::class, 'showAccount'])->whereUuid('account');
        Route::put('accounts/{account}', [AccountController::class, 'updateAccount'])->whereUuid('account');
        Route::delete('accounts/{account}', [AccountController::class, 'deleteAccount'])->whereUuid('account');
        Route::post('accounts/{account}/merge', [AccountController::class, 'mergeAccount'])->whereUuid('account');

        // Account Mappings
        Route::get('mappings', [AccountController::class, 'indexMappings']);
        Route::put('mappings/{mappingKey}', [AccountController::class, 'updateMapping']);

        // Alerts
        Route::get('alerts', [AccountController::class, 'indexAlerts']);
        Route::post('alerts/read-all', [AccountController::class, 'markAllAlertsRead']);
        Route::post('alerts/{alert}/read', [AccountController::class, 'markAlertRead'])->whereUuid('alert');

        // Vouchers (double-entry)
        Route::get('vouchers', [AccountingVoucherController::class, 'index']);
        Route::post('vouchers', [AccountingVoucherController::class, 'store']);
        Route::get('vouchers/{voucher}', [AccountingVoucherController::class, 'show'])->whereUuid('voucher');
        Route::post('vouchers/{voucher}/reverse', [AccountingVoucherController::class, 'reverse'])->whereUuid('voucher');

        // Income entries
        Route::get('income', [AccountingIncomeController::class, 'index']);
        Route::post('income', [AccountingIncomeController::class, 'store']);
        Route::get('income/reports/fee-summary', [AccountingIncomeController::class, 'feeSummary']);
        Route::get('income/reports/transport', [AccountingIncomeController::class, 'transportReport']);
        Route::get('income/reports/canteen', [AccountingIncomeController::class, 'canteenReport']);
        Route::get('income/reports/hostel', [AccountingIncomeController::class, 'hostelReport']);
        Route::get('income/reports/bank-interest', [AccountingIncomeController::class, 'bankInterestReport']);
        Route::get('income/reports/event', [AccountingIncomeController::class, 'eventReport']);
        Route::get('income/reports/custom-category', [AccountingIncomeController::class, 'customCategoryReport']);
        Route::get('income/reports/grant-utilization', [AccountingIncomeController::class, 'grantUtilizationReport']);
        Route::post('income/{entry}/utilization', [AccountingIncomeController::class, 'updateGrantUtilization'])->whereUuid('entry');
        Route::get('income/{entry}/acknowledgement', [AccountingIncomeController::class, 'acknowledgement'])->whereUuid('entry');
        Route::get('income/{entry}', [AccountingIncomeController::class, 'show'])->whereUuid('entry');

        // Custom income categories
        Route::get('income-categories', [AccountingIncomeController::class, 'indexCategories']);
        Route::post('income-categories', [AccountingIncomeController::class, 'storeCategory']);
        Route::put('income-categories/{category}', [AccountingIncomeController::class, 'updateCategory'])->whereUuid('category');

        // Restricted funds
        Route::get('restricted-funds/report', [AccountingIncomeController::class, 'fundReport']);
        Route::get('restricted-funds', [AccountingIncomeController::class, 'indexFunds']);
        Route::post('restricted-funds', [AccountingIncomeController::class, 'storeFund']);
        Route::get('restricted-funds/{fund}', [AccountingIncomeController::class, 'showFund'])->whereUuid('fund');
        Route::put('restricted-funds/{fund}', [AccountingIncomeController::class, 'updateFund'])->whereUuid('fund');
        Route::post('restricted-funds/{fund}/usages', [AccountingIncomeController::class, 'recordFundUsage'])->whereUuid('fund');

        // Recurring incomes
        Route::get('recurring-incomes/dashboard', [AccountingIncomeController::class, 'recurringDashboard']);
        Route::get('recurring-incomes/upcoming', [AccountingIncomeController::class, 'upcomingRecurring']);
        Route::post('recurring-incomes/process', [AccountingIncomeController::class, 'processRecurring']);
        Route::get('recurring-incomes', [AccountingIncomeController::class, 'indexRecurring']);
        Route::post('recurring-incomes', [AccountingIncomeController::class, 'storeRecurring']);
        Route::put('recurring-incomes/{recurring}', [AccountingIncomeController::class, 'updateRecurring'])->whereUuid('recurring');

        // ── Expense Management (Phase 2) ────────────────────────────
        Route::get('expenses/summary', [AccountingExpenseController::class, 'summary']);
        Route::post('expenses/check-overdue', [AccountingExpenseController::class, 'checkSlaOverdue']);
        Route::get('expenses/utility-trend', [AccountingExpenseController::class, 'utilityTrend']);
        Route::get('expenses/salary-allocation', [AccountingExpenseController::class, 'salaryAllocation']);
        Route::get('expenses/approval-levels', [AccountingExpenseController::class, 'indexApprovalLevels']);
        Route::put('expenses/approval-levels', [AccountingExpenseController::class, 'syncApprovalLevels']);
        Route::get('expenses/warranty-claims', [AccountingExpenseController::class, 'indexWarrantyClaims']);
        Route::post('expenses/warranty-claims', [AccountingExpenseController::class, 'storeWarrantyClaim']);
        Route::put('expenses/warranty-claims/{claim}', [AccountingExpenseController::class, 'updateWarrantyClaim'])->whereUuid('claim');
        Route::delete('expenses/warranty-claims/{claim}', [AccountingExpenseController::class, 'deleteWarrantyClaim'])->whereUuid('claim');
        Route::get('expenses/recurring/calendar', [AccountingExpenseController::class, 'recurringCalendar']);
        Route::get('expenses/recurring/upcoming', [AccountingExpenseController::class, 'upcomingRecurring']);
        Route::post('expenses/recurring/process', [AccountingExpenseController::class, 'processRecurring']);
        Route::get('expenses/recurring', [AccountingExpenseController::class, 'indexRecurring']);
        Route::post('expenses/recurring', [AccountingExpenseController::class, 'storeRecurring']);
        Route::put('expenses/recurring/{recurring}', [AccountingExpenseController::class, 'updateRecurring'])->whereUuid('recurring');
        Route::delete('expenses/recurring/{recurring}', [AccountingExpenseController::class, 'deleteRecurring'])->whereUuid('recurring');
        Route::get('expenses', [AccountingExpenseController::class, 'index']);
        Route::post('expenses', [AccountingExpenseController::class, 'store']);
        Route::get('expenses/{expense}', [AccountingExpenseController::class, 'show'])->whereUuid('expense');
        Route::put('expenses/{expense}', [AccountingExpenseController::class, 'update'])->whereUuid('expense');
        Route::post('expenses/{expense}/submit', [AccountingExpenseController::class, 'submit'])->whereUuid('expense');
        Route::post('expenses/{expense}/approve', [AccountingExpenseController::class, 'approve'])->whereUuid('expense');
        Route::post('expenses/{expense}/reject', [AccountingExpenseController::class, 'reject'])->whereUuid('expense');
        Route::post('expenses/{expense}/send-back', [AccountingExpenseController::class, 'sendBack'])->whereUuid('expense');
        Route::post('expenses/{expense}/pay', [AccountingExpenseController::class, 'pay'])->whereUuid('expense');

        // ── Vendor Management (Phase 2) ─────────────────────────────
        Route::get('vendors/outstanding', [AccountingVendorController::class, 'outstanding']);
        Route::get('vendors/aging/export', [AccountingVendorController::class, 'exportAging']);
        Route::get('vendors/aging', [AccountingVendorController::class, 'aging']);
        Route::get('vendors/payment-schedules', [AccountingVendorController::class, 'indexPaymentSchedules']);
        Route::post('vendors/payment-schedules', [AccountingVendorController::class, 'storePaymentSchedule']);
        Route::post('vendors/payment-schedules/{schedule}/cancel', [AccountingVendorController::class, 'cancelPaymentSchedule'])->whereUuid('schedule');
        Route::get('vendors/payments', [AccountingVendorController::class, 'indexPayments']);
        Route::post('vendors/payments', [AccountingVendorController::class, 'storePayment']);
        Route::get('vendors/payments/{payment}/receipt', [AccountingVendorController::class, 'paymentReceipt'])->whereUuid('payment');
        Route::get('vendors/payments/{payment}', [AccountingVendorController::class, 'showPayment'])->whereUuid('payment');
        Route::get('vendors/invoices', [AccountingVendorController::class, 'indexInvoices']);
        Route::post('vendors/invoices', [AccountingVendorController::class, 'storeInvoice']);
        Route::post('vendors/invoices/{invoice}/match', [AccountingVendorController::class, 'matchInvoice'])->whereUuid('invoice');
        Route::get('vendors/invoices/{invoice}', [AccountingVendorController::class, 'showInvoice'])->whereUuid('invoice');
        Route::put('vendors/invoices/{invoice}', [AccountingVendorController::class, 'updateInvoice'])->whereUuid('invoice');
        Route::get('vendors/purchase-orders', [AccountingVendorController::class, 'indexPurchaseOrders']);
        Route::post('vendors/purchase-orders', [AccountingVendorController::class, 'storePurchaseOrder']);
        Route::post('vendors/purchase-orders/{purchaseOrder}/approve', [AccountingVendorController::class, 'approvePurchaseOrder'])->whereUuid('purchaseOrder');
        Route::post('vendors/purchase-orders/{purchaseOrder}/reject', [AccountingVendorController::class, 'rejectPurchaseOrder'])->whereUuid('purchaseOrder');
        Route::post('vendors/purchase-orders/{purchaseOrder}/send', [AccountingVendorController::class, 'sendPurchaseOrder'])->whereUuid('purchaseOrder');
        Route::get('vendors/purchase-orders/{purchaseOrder}/print', [AccountingVendorController::class, 'printPurchaseOrder'])->whereUuid('purchaseOrder');
        Route::get('vendors/purchase-orders/{purchaseOrder}', [AccountingVendorController::class, 'showPurchaseOrder'])->whereUuid('purchaseOrder');
        Route::put('vendors/purchase-orders/{purchaseOrder}', [AccountingVendorController::class, 'updatePurchaseOrder'])->whereUuid('purchaseOrder');
        Route::get('vendors/goods-receipts', [AccountingVendorController::class, 'indexGoodsReceipts']);
        Route::post('vendors/goods-receipts', [AccountingVendorController::class, 'storeGoodsReceipt']);
        Route::get('vendors/goods-receipts/{goodsReceipt}', [AccountingVendorController::class, 'showGoodsReceipt'])->whereUuid('goodsReceipt');
        Route::get('vendors/purchase-returns', [AccountingVendorController::class, 'indexPurchaseReturns']);
        Route::post('vendors/purchase-returns', [AccountingVendorController::class, 'storePurchaseReturn']);
        Route::get('vendors/purchase-returns/{purchaseReturn}', [AccountingVendorController::class, 'showPurchaseReturn'])->whereUuid('purchaseReturn');
        Route::post('vendors/check-overdue', [AccountingVendorController::class, 'checkOverduePayments']);
        Route::get('vendors', [AccountingVendorController::class, 'indexVendors']);
        Route::post('vendors', [AccountingVendorController::class, 'storeVendor']);
        Route::post('vendors/{vendor}/documents', [AccountingVendorController::class, 'addDocument'])->whereUuid('vendor');
        Route::delete('vendors/{vendor}/documents/{document}', [AccountingVendorController::class, 'deleteDocument'])->whereUuid('vendor')->whereUuid('document');
        Route::post('vendors/{vendor}/ratings', [AccountingVendorController::class, 'rateVendor'])->whereUuid('vendor');
        Route::get('vendors/{vendor}', [AccountingVendorController::class, 'showVendor'])->whereUuid('vendor');
        Route::put('vendors/{vendor}', [AccountingVendorController::class, 'updateVendor'])->whereUuid('vendor');
        Route::delete('vendors/{vendor}', [AccountingVendorController::class, 'deleteVendor'])->whereUuid('vendor');

        // ── Petty Cash (Phase 2) ────────────────────────────────────
        Route::get('petty-cash/funds', [AccountingPettyCashController::class, 'indexFunds']);
        Route::post('petty-cash/funds', [AccountingPettyCashController::class, 'storeFund']);
        Route::get('petty-cash/funds/{fund}', [AccountingPettyCashController::class, 'showFund'])->whereUuid('fund');
        Route::put('petty-cash/funds/{fund}', [AccountingPettyCashController::class, 'updateFund'])->whereUuid('fund');
        Route::get('petty-cash/requests', [AccountingPettyCashController::class, 'indexRequests']);
        Route::post('petty-cash/requests', [AccountingPettyCashController::class, 'storeRequest']);
        Route::post('petty-cash/requests/{pettyRequest}/approve', [AccountingPettyCashController::class, 'approveRequest'])->whereUuid('pettyRequest');
        Route::post('petty-cash/requests/{pettyRequest}/issue', [AccountingPettyCashController::class, 'issueRequest'])->whereUuid('pettyRequest');
        Route::post('petty-cash/requests/{pettyRequest}/reject', [AccountingPettyCashController::class, 'rejectRequest'])->whereUuid('pettyRequest');
        Route::get('petty-cash/vouchers', [AccountingPettyCashController::class, 'indexVouchers']);
        Route::post('petty-cash/vouchers', [AccountingPettyCashController::class, 'storeVoucher']);
        Route::get('petty-cash/replenishments', [AccountingPettyCashController::class, 'indexReplenishments']);
        Route::post('petty-cash/replenishments', [AccountingPettyCashController::class, 'storeReplenishment']);
        Route::post('petty-cash/replenishments/{replenishment}/approve', [AccountingPettyCashController::class, 'approveReplenishment'])->whereUuid('replenishment');
        Route::post('petty-cash/replenishments/{replenishment}/reject', [AccountingPettyCashController::class, 'rejectReplenishment'])->whereUuid('replenishment');
        Route::get('petty-cash/reconciliations', [AccountingPettyCashController::class, 'indexReconciliations']);
        Route::post('petty-cash/reconciliations', [AccountingPettyCashController::class, 'storeReconciliation']);

        // Phase 3: Bank Management
        Route::get('banks/dashboard', [AccountingBankController::class, 'dashboard']);
        Route::get('banks', [AccountingBankController::class, 'indexBankAccounts']);
        Route::post('banks', [AccountingBankController::class, 'storeBankAccount']);
        Route::get('banks/{bankAccount}', [AccountingBankController::class, 'showBankAccount'])->whereUuid('bankAccount');
        Route::put('banks/{bankAccount}', [AccountingBankController::class, 'updateBankAccount'])->whereUuid('bankAccount');
        Route::delete('banks/{bankAccount}', [AccountingBankController::class, 'deleteBankAccount'])->whereUuid('bankAccount');
        Route::get('bank-transactions', [AccountingBankController::class, 'indexTransactions']);
        Route::post('bank-transactions', [AccountingBankController::class, 'storeTransaction']);
        Route::get('bank-transactions/{transaction}', [AccountingBankController::class, 'showTransaction'])->whereUuid('transaction');
        Route::put('bank-transactions/{transaction}', [AccountingBankController::class, 'updateTransaction'])->whereUuid('transaction');
        Route::delete('bank-transactions/{transaction}', [AccountingBankController::class, 'deleteTransaction'])->whereUuid('transaction');
        Route::post('bank-transactions/{transaction}/approve', [AccountingBankController::class, 'approveTransaction'])->whereUuid('transaction');
        Route::post('bank-transactions/{transaction}/reverse', [AccountingBankController::class, 'reverseTransaction'])->whereUuid('transaction');
        Route::get('bank-statements', [AccountingBankController::class, 'indexStatements']);
        Route::post('bank-statements/import', [AccountingBankController::class, 'importStatement']);
        Route::get('bank-statements/{statement}', [AccountingBankController::class, 'showStatement'])->whereUuid('statement');
        Route::post('bank-statements/{statement}/auto-match', [AccountingBankController::class, 'autoMatchStatement'])->whereUuid('statement');
        Route::post('bank-statement-lines/{line}/match', [AccountingBankController::class, 'matchStatementLine'])->whereUuid('line');
        Route::post('bank-statement-lines/{line}/unmatch', [AccountingBankController::class, 'unmatchStatementLine'])->whereUuid('line');
        Route::get('bank-reconciliations', [AccountingBankController::class, 'indexReconciliations']);
        Route::get('bank-reconciliations/unreconciled-items', [AccountingBankController::class, 'unreconciledItems']);
        Route::post('bank-reconciliations', [AccountingBankController::class, 'storeReconciliation']);
        Route::get('bank-reconciliations/{reconciliation}', [AccountingBankController::class, 'showReconciliation'])->whereUuid('reconciliation');
        Route::put('bank-reconciliations/{reconciliation}', [AccountingBankController::class, 'updateReconciliation'])->whereUuid('reconciliation');
        Route::post('bank-reconciliations/{reconciliation}/sync-items', [AccountingBankController::class, 'syncReconciliationItems'])->whereUuid('reconciliation');
        Route::post('bank-reconciliations/{reconciliation}/items', [AccountingBankController::class, 'addReconciliationItem'])->whereUuid('reconciliation');
        Route::delete('bank-reconciliations/{reconciliation}/items/{item}', [AccountingBankController::class, 'deleteReconciliationItem'])->whereUuid('reconciliation')->whereUuid('item');
        Route::post('bank-reconciliations/{reconciliation}/auto-match', [AccountingBankController::class, 'autoMatchReconciliation'])->whereUuid('reconciliation');
        Route::post('bank-reconciliations/{reconciliation}/lock', [AccountingBankController::class, 'lockReconciliation'])->whereUuid('reconciliation');
        Route::get('bank-reconciliations/{reconciliation}/report', [AccountingBankController::class, 'reconciliationReport'])->whereUuid('reconciliation');

        // Phase 3: Cheque Management
        Route::get('cheque-books', [AccountingChequeController::class, 'indexChequeBooks']);
        Route::post('cheque-books', [AccountingChequeController::class, 'storeChequeBook']);
        Route::get('cheque-books/{chequeBook}', [AccountingChequeController::class, 'showChequeBook'])->whereUuid('chequeBook');
        Route::put('cheque-books/{chequeBook}', [AccountingChequeController::class, 'updateChequeBook'])->whereUuid('chequeBook');
        Route::delete('cheque-books/{chequeBook}', [AccountingChequeController::class, 'deleteChequeBook'])->whereUuid('chequeBook');
        Route::get('cheque-books/{chequeBook}/next-number', [AccountingChequeController::class, 'nextChequeNumber'])->whereUuid('chequeBook');
        Route::get('cheque-issues', [AccountingChequeController::class, 'indexChequeIssues']);
        Route::post('cheque-issues', [AccountingChequeController::class, 'storeChequeIssue']);
        Route::get('cheque-issues/{chequeIssue}', [AccountingChequeController::class, 'showChequeIssue'])->whereUuid('chequeIssue');
        Route::post('cheque-issues/{chequeIssue}/deliver', [AccountingChequeController::class, 'deliverChequeIssue'])->whereUuid('chequeIssue');
        Route::post('cheque-issues/{chequeIssue}/clear', [AccountingChequeController::class, 'clearChequeIssue'])->whereUuid('chequeIssue');
        Route::post('cheque-issues/{chequeIssue}/bounce', [AccountingChequeController::class, 'bounceChequeIssue'])->whereUuid('chequeIssue');
        Route::post('cheque-issues/{chequeIssue}/cancel', [AccountingChequeController::class, 'cancelChequeIssue'])->whereUuid('chequeIssue');
        Route::post('cheque-issues/{chequeIssue}/stale', [AccountingChequeController::class, 'staleChequeIssue'])->whereUuid('chequeIssue');
        Route::post('cheque-issues/{chequeIssue}/recollect', [AccountingChequeController::class, 'recollectChequeIssue'])->whereUuid('chequeIssue');
        Route::get('cheque-receipts', [AccountingChequeController::class, 'indexChequeReceipts']);
        Route::post('cheque-receipts', [AccountingChequeController::class, 'storeChequeReceipt']);
        Route::get('cheque-receipts/{chequeReceipt}', [AccountingChequeController::class, 'showChequeReceipt'])->whereUuid('chequeReceipt');
        Route::put('cheque-receipts/{chequeReceipt}', [AccountingChequeController::class, 'updateChequeReceipt'])->whereUuid('chequeReceipt');
        Route::post('cheque-receipts/{chequeReceipt}/deposit', [AccountingChequeController::class, 'depositChequeReceipt'])->whereUuid('chequeReceipt');
        Route::post('cheque-receipts/{chequeReceipt}/clear', [AccountingChequeController::class, 'clearChequeReceipt'])->whereUuid('chequeReceipt');
        Route::post('cheque-receipts/{chequeReceipt}/bounce', [AccountingChequeController::class, 'bounceChequeReceipt'])->whereUuid('chequeReceipt');
        Route::post('cheque-receipts/{chequeReceipt}/recollect', [AccountingChequeController::class, 'recollectChequeReceipt'])->whereUuid('chequeReceipt');

        // Phase 3: Daily Cashbook
        Route::get('cashbook/settings', [AccountingCashbookController::class, 'getSettings']);
        Route::put('cashbook/settings', [AccountingCashbookController::class, 'updateSettings']);
        Route::get('cashbook/opening-balance', [AccountingCashbookController::class, 'openingBalance']);
        Route::get('cashbook/days', [AccountingCashbookController::class, 'indexDays']);
        Route::post('cashbook/days/start', [AccountingCashbookController::class, 'startDay']);
        Route::get('cashbook/days/{day}', [AccountingCashbookController::class, 'showDay'])->whereUuid('day');
        Route::get('cashbook/days/{day}/transactions', [AccountingCashbookController::class, 'dayTransactions'])->whereUuid('day');
        Route::get('cashbook/days/{day}/balance-trend', [AccountingCashbookController::class, 'balanceTrend'])->whereUuid('day');
        Route::post('cashbook/days/{day}/end', [AccountingCashbookController::class, 'endDay'])->whereUuid('day');
        Route::get('cashbook/days/{day}/report', [AccountingCashbookController::class, 'dayReport'])->whereUuid('day');

        // Phase 4: Monthly Accounts
        Route::get('monthly/income-statement', [AccountingMonthlyController::class, 'incomeStatement']);
        Route::get('monthly/comparative', [AccountingMonthlyController::class, 'comparative']);
        Route::get('monthly/expense-summary', [AccountingMonthlyController::class, 'expenseSummary']);
        Route::get('monthly/checklist', [AccountingMonthlyController::class, 'checklist']);
        Route::post('monthly/close', [AccountingMonthlyController::class, 'close']);
        Route::get('monthly/closings', [AccountingMonthlyController::class, 'closings']);
        Route::get('monthly/closings/{closing}/logs', [AccountingMonthlyController::class, 'closingLogs'])->whereUuid('closing');
        Route::post('monthly/closings/{closing}/reopen', [AccountingMonthlyController::class, 'reopen'])->whereUuid('closing');
        Route::get('monthly/closings/{closing}', [AccountingMonthlyController::class, 'showClosing'])->whereUuid('closing');

        // Phase 4: Trial Balance
        Route::get('trial-balance', [AccountingTrialBalanceController::class, 'index']);
        Route::get('trial-balance/comparative', [AccountingTrialBalanceController::class, 'comparative']);
        Route::get('trial-balance/errors', [AccountingTrialBalanceController::class, 'errors']);

        // Phase 4: Annual Final Accounts
        Route::get('annual/income-statement', [AccountingAnnualController::class, 'incomeStatement']);
        Route::get('annual/balance-sheet', [AccountingAnnualController::class, 'balanceSheet']);
        Route::get('annual/cash-flow', [AccountingAnnualController::class, 'cashFlow']);
        Route::get('annual/checklist', [AccountingAnnualController::class, 'checklist']);
        Route::post('annual/close', [AccountingAnnualController::class, 'close']);
        Route::get('annual/closings', [AccountingAnnualController::class, 'closings']);
        Route::get('annual/closings/{closing}/audit-package', [AccountingAnnualController::class, 'auditPackage'])->whereUuid('closing');
        Route::get('annual/closings/{closing}', [AccountingAnnualController::class, 'showClosing'])->whereUuid('closing');

        // Phase 4: Budget Management
        Route::get('budgets', [AccountingBudgetController::class, 'index']);
        Route::post('budgets', [AccountingBudgetController::class, 'store']);
        Route::get('budgets/summary', [AccountingBudgetController::class, 'summary']);
        Route::get('budgets/calendar', [AccountingBudgetController::class, 'calendar']);
        Route::get('budgets/budget-vs-actual', [AccountingBudgetController::class, 'budgetVsActual']);
        Route::post('budgets/check-alerts', [AccountingBudgetController::class, 'checkAlerts']);
        Route::get('budgets/revisions', [AccountingBudgetController::class, 'revisions']);
        Route::post('budgets/revisions/{revision}/approve', [AccountingBudgetController::class, 'approveRevision'])->whereUuid('revision');
        Route::post('budgets/revisions/{revision}/reject', [AccountingBudgetController::class, 'rejectRevision'])->whereUuid('revision');
        Route::get('budgets/exceptions', [AccountingBudgetController::class, 'exceptions']);
        Route::post('budgets/exceptions', [AccountingBudgetController::class, 'storeException']);
        Route::post('budgets/exceptions/{exception}/approve', [AccountingBudgetController::class, 'approveException'])->whereUuid('exception');
        Route::post('budgets/exceptions/{exception}/reject', [AccountingBudgetController::class, 'rejectException'])->whereUuid('exception');
        Route::post('budgets/{budget}/consolidate', [AccountingBudgetController::class, 'consolidate'])->whereUuid('budget');
        Route::post('budgets/{budget}/approve', [AccountingBudgetController::class, 'approve'])->whereUuid('budget');
        Route::post('budgets/{budget}/reject', [AccountingBudgetController::class, 'reject'])->whereUuid('budget');
        Route::get('budgets/{budget}/snapshot', [AccountingBudgetController::class, 'snapshot'])->whereUuid('budget');
        Route::get('budgets/{budget}/calendar', [AccountingBudgetController::class, 'budgetCalendar'])->whereUuid('budget');
        Route::post('budgets/{budget}/revisions', [AccountingBudgetController::class, 'requestRevision'])->whereUuid('budget');
        Route::get('budgets/{budget}', [AccountingBudgetController::class, 'show'])->whereUuid('budget');
        Route::put('budgets/{budget}', [AccountingBudgetController::class, 'update'])->whereUuid('budget');
        Route::delete('budgets/{budget}', [AccountingBudgetController::class, 'destroy'])->whereUuid('budget');

        // Phase 4: Fixed Asset Management
        Route::get('asset-categories', [AccountingFixedAssetController::class, 'indexCategories']);
        Route::post('asset-categories', [AccountingFixedAssetController::class, 'storeCategory']);
        Route::get('asset-categories/{category}', [AccountingFixedAssetController::class, 'showCategory'])->whereUuid('category');
        Route::put('asset-categories/{category}', [AccountingFixedAssetController::class, 'updateCategory'])->whereUuid('category');
        Route::delete('asset-categories/{category}', [AccountingFixedAssetController::class, 'destroyCategory'])->whereUuid('category');
        Route::get('assets', [AccountingFixedAssetController::class, 'indexAssets']);
        Route::post('assets', [AccountingFixedAssetController::class, 'storeAsset']);
        Route::get('assets/next-code', [AccountingFixedAssetController::class, 'nextCode']);
        Route::get('assets/summary', [AccountingFixedAssetController::class, 'summary']);
        Route::get('assets/schedule', [AccountingFixedAssetController::class, 'schedule']);
        Route::get('assets/fully-depreciated', [AccountingFixedAssetController::class, 'fullyDepreciated']);
        Route::get('assets/lost-report', [AccountingFixedAssetController::class, 'lostReport']);
        Route::post('assets/depreciation/post', [AccountingFixedAssetController::class, 'postDepreciation']);
        Route::get('depreciation', [AccountingFixedAssetController::class, 'indexDepreciation']);
        Route::get('assets/{asset}/label', [AccountingFixedAssetController::class, 'label'])->whereUuid('asset');
        Route::get('assets/{asset}/depreciation-preview', [AccountingFixedAssetController::class, 'depreciationPreview'])->whereUuid('asset');
        Route::get('assets/{asset}/depreciation-history', [AccountingFixedAssetController::class, 'depreciationHistory'])->whereUuid('asset');
        Route::post('assets/{asset}/disposals', [AccountingFixedAssetController::class, 'storeDisposal'])->whereUuid('asset');
        Route::post('assets/{asset}/transfers', [AccountingFixedAssetController::class, 'storeTransfer'])->whereUuid('asset');
        Route::post('assets/{asset}/checkouts', [AccountingFixedAssetController::class, 'storeCheckout'])->whereUuid('asset');
        Route::get('assets/{asset}', [AccountingFixedAssetController::class, 'showAsset'])->whereUuid('asset');
        Route::put('assets/{asset}', [AccountingFixedAssetController::class, 'updateAsset'])->whereUuid('asset');
        Route::delete('assets/{asset}', [AccountingFixedAssetController::class, 'destroyAsset'])->whereUuid('asset');
        Route::get('disposals', [AccountingFixedAssetController::class, 'indexDisposals']);
        Route::get('disposals/{disposal}', [AccountingFixedAssetController::class, 'showDisposal'])->whereUuid('disposal');
        Route::post('disposals/{disposal}/approve', [AccountingFixedAssetController::class, 'approveDisposal'])->whereUuid('disposal');
        Route::post('disposals/{disposal}/reject', [AccountingFixedAssetController::class, 'rejectDisposal'])->whereUuid('disposal');
        Route::get('transfers', [AccountingFixedAssetController::class, 'indexTransfers']);
        Route::get('transfers/{transfer}', [AccountingFixedAssetController::class, 'showTransfer'])->whereUuid('transfer');
        Route::post('transfers/{transfer}/approve', [AccountingFixedAssetController::class, 'approveTransfer'])->whereUuid('transfer');
        Route::post('transfers/{transfer}/reject', [AccountingFixedAssetController::class, 'rejectTransfer'])->whereUuid('transfer');
        Route::get('checkouts', [AccountingFixedAssetController::class, 'indexCheckouts']);
        Route::post('checkouts/{checkout}/checkin', [AccountingFixedAssetController::class, 'checkin'])->whereUuid('checkout');
        Route::get('audits', [AccountingFixedAssetController::class, 'indexAudits']);
        Route::post('audits', [AccountingFixedAssetController::class, 'storeAudit']);
        Route::get('audits/{audit}', [AccountingFixedAssetController::class, 'showAudit'])->whereUuid('audit');
        Route::post('audits/{audit}/scan', [AccountingFixedAssetController::class, 'scanAuditItem'])->whereUuid('audit');
        Route::get('audits/{audit}/report', [AccountingFixedAssetController::class, 'auditReport'])->whereUuid('audit');
        Route::post('audits/{audit}/complete', [AccountingFixedAssetController::class, 'completeAudit'])->whereUuid('audit');

        // Phase 4: Auditor Access (admin)
        Route::get('auditor-accesses', [AccountingAuditorController::class, 'indexAccesses']);
        Route::post('auditor-accesses', [AccountingAuditorController::class, 'storeAccess']);
        Route::post('auditor-accesses/{access}/revoke', [AccountingAuditorController::class, 'revokeAccess'])->whereUuid('access');
        Route::get('auditor-accesses/{access}/activity', [AccountingAuditorController::class, 'accessActivity'])->whereUuid('access');
        Route::get('auditor-accesses/{access}/notes', [AccountingAuditorController::class, 'accessNotes'])->whereUuid('access');
        Route::get('auditor-accesses/{access}', [AccountingAuditorController::class, 'showAccess'])->whereUuid('access');

        // Phase 4: Auditor Portal (read-only)
        Route::get('auditor/me', [AccountingAuditorController::class, 'me']);
        Route::get('auditor/income-statement', [AccountingAuditorController::class, 'incomeStatement']);
        Route::get('auditor/balance-sheet', [AccountingAuditorController::class, 'balanceSheet']);
        Route::get('auditor/cash-flow', [AccountingAuditorController::class, 'cashFlow']);
        Route::get('auditor/trial-balance', [AccountingAuditorController::class, 'trialBalance']);
        Route::get('auditor/vouchers', [AccountingAuditorController::class, 'vouchers']);
        Route::get('auditor/vouchers/{voucher}', [AccountingAuditorController::class, 'showVoucher'])->whereUuid('voucher');
        Route::get('auditor/bank-statements', [AccountingAuditorController::class, 'bankStatements']);
        Route::get('auditor/supporting-documents', [AccountingAuditorController::class, 'supportingDocuments']);
        Route::get('auditor/notes', [AccountingAuditorController::class, 'notes']);
        Route::post('auditor/notes', [AccountingAuditorController::class, 'storeNote']);

        // Phase 4: Reporting & Analytics
        Route::get('reports/dashboard', [AccountingReportController::class, 'dashboard']);
        Route::get('reports/daily-cashbook', [AccountingReportController::class, 'dailyCashbook']);
        Route::get('reports/weekly-summary', [AccountingReportController::class, 'weeklySummary']);
        Route::get('reports/monthly-profit-loss', [AccountingReportController::class, 'monthlyProfitLoss']);
        Route::get('reports/monthly-balance-sheet', [AccountingReportController::class, 'monthlyBalanceSheet']);
        Route::get('reports/cash-flow', [AccountingReportController::class, 'cashFlow']);
        Route::get('reports/budget-vs-actual', [AccountingReportController::class, 'budgetVsActual']);
        Route::get('reports/trial-balance', [AccountingReportController::class, 'trialBalance']);
        Route::get('reports/vendor-aging', [AccountingReportController::class, 'vendorAging']);
        Route::get('reports/bank-reconciliations', [AccountingReportController::class, 'bankReconciliations']);
        Route::get('reports/bank-reconciliations/{reconciliation}', [AccountingReportController::class, 'bankReconciliationStatement'])->whereUuid('reconciliation');
        Route::get('reports/executive-summary', [AccountingReportController::class, 'executiveSummary']);
        Route::get('reports/department-cost', [AccountingReportController::class, 'departmentCost']);
        Route::get('reports/yoy-comparison', [AccountingReportController::class, 'yoyComparison']);
        Route::get('reports/kpi-dashboard', [AccountingReportController::class, 'kpiDashboard']);
    });

    // Module 16: Security Management (Phase 1: Gate Management)
    Route::prefix('security')->group(function () {
        Route::get('meta', [SecurityGateController::class, 'meta']);
        Route::get('settings', [SecurityGateController::class, 'settingsShow']);
        Route::post('settings', [SecurityGateController::class, 'settingsUpdate']);
        Route::get('gates', [SecurityGateController::class, 'gatesIndex']);
        Route::post('gates', [SecurityGateController::class, 'gatesStore']);
        Route::get('gates/{gate}', [SecurityGateController::class, 'gatesShow'])->whereUuid('gate');
        Route::post('gates/{gate}/update', [SecurityGateController::class, 'gatesUpdate'])->whereUuid('gate');
        Route::post('gates/{gate}/delete', [SecurityGateController::class, 'gatesDestroy'])->whereUuid('gate');
        Route::post('gates/{gate}/set-default', [SecurityGateController::class, 'gatesSetDefault'])->whereUuid('gate');
        Route::get('staff-locations', [SecurityGateController::class, 'staffLocationsIndex']);
        Route::post('staff-locations', [SecurityGateController::class, 'staffLocationsStore']);
        Route::post('staff-locations/{assignment}/update', [SecurityGateController::class, 'staffLocationsUpdate'])->whereUuid('assignment');
        Route::post('staff-locations/{assignment}/delete', [SecurityGateController::class, 'staffLocationsDestroy'])->whereUuid('assignment');
        Route::get('lookup', [SecurityGateController::class, 'lookup']);
        Route::get('logs', [SecurityGateController::class, 'logsIndex']);
        Route::get('logs/{log}', [SecurityGateController::class, 'logsShow'])->whereUuid('log');
        Route::post('student/entry', [SecurityGateController::class, 'studentEntry']);
        Route::post('student/exit', [SecurityGateController::class, 'studentExit']);
        Route::post('staff/entry', [SecurityGateController::class, 'staffEntry']);
        Route::post('staff/exit', [SecurityGateController::class, 'staffExit']);
        Route::post('offline-sync', [SecurityGateController::class, 'offlineSync']);
        Route::get('late-slips', [SecurityGateController::class, 'lateSlipsIndex']);
        Route::post('late-slips', [SecurityGateController::class, 'lateSlipsStore']);
        Route::get('late-slips/{slip}', [SecurityGateController::class, 'lateSlipsShow'])->whereUuid('slip');
        Route::post('late-slips/{slip}/confirm', [SecurityGateController::class, 'lateSlipsConfirm'])->whereUuid('slip');
        Route::get('late-slips/{slip}/print', [SecurityGateController::class, 'lateSlipsPrint'])->whereUuid('slip');
        Route::get('releases', [SecurityGateController::class, 'releasesIndex']);
        Route::post('releases', [SecurityGateController::class, 'releasesStore']);
        Route::get('releases/{release}', [SecurityGateController::class, 'releasesShow'])->whereUuid('release');
        Route::get('dashboard', [SecurityGateController::class, 'dashboard']);
        Route::get('reports/daily-summary', [SecurityGateController::class, 'dailySummary']);
        Route::get('reports/late', [SecurityGateController::class, 'lateReport']);
        Route::get('reports/early-departure', [SecurityGateController::class, 'earlyDepartureReport']);
        Route::get('reports/unauthorized-exit', [SecurityGateController::class, 'unauthorizedExitReport']);
        Route::get('gate-passes', [SecurityGatePassController::class, 'index']);
        Route::post('gate-passes', [SecurityGatePassController::class, 'store']);
        Route::post('gate-passes/verify-token', [SecurityGatePassController::class, 'verifyToken']);
        Route::post('gate-passes/expire-overdue', [SecurityGatePassController::class, 'expireOverdue']);
        Route::get('gate-passes/{pass}', [SecurityGatePassController::class, 'show'])->whereUuid('pass');
        Route::post('gate-passes/{pass}/approve', [SecurityGatePassController::class, 'approve'])->whereUuid('pass');
        Route::post('gate-passes/{pass}/reject', [SecurityGatePassController::class, 'reject'])->whereUuid('pass');
        Route::post('gate-passes/{pass}/issue', [SecurityGatePassController::class, 'issue'])->whereUuid('pass');
        Route::post('gate-passes/{pass}/cancel', [SecurityGatePassController::class, 'cancel'])->whereUuid('pass');
        Route::post('gate-passes/{pass}/use', [SecurityGatePassController::class, 'use'])->whereUuid('pass');
        Route::get('gate-passes/{pass}/print', [SecurityGatePassController::class, 'print'])->whereUuid('pass');

        // Doc 16 (Security Management 2): Visitor Management
        Route::get('visitors/meta', [VisitorController::class, 'meta']);
        Route::get('visitors/settings', [VisitorController::class, 'settingsShow']);
        Route::post('visitors/settings', [VisitorController::class, 'settingsUpdate']);
        Route::get('visitors/lookup', [VisitorController::class, 'lookup']);
        Route::get('visitors/registry', [VisitorController::class, 'visitorsIndex']);
        Route::post('visitors/registry', [VisitorController::class, 'visitorsStore']);
        Route::get('visitors/registry/{visitor}', [VisitorController::class, 'visitorsShow'])->whereUuid('visitor');
        Route::post('visitors/registry/{visitor}/update', [VisitorController::class, 'visitorsUpdate'])->whereUuid('visitor');
        Route::post('visitors/registry/{visitor}/delete', [VisitorController::class, 'visitorsDestroy'])->whereUuid('visitor');
        Route::post('visitors/verify', [VisitorController::class, 'verify']);
        Route::get('visitors/verifications', [VisitorController::class, 'verificationsIndex']);

        Route::get('visitors/meeting-rooms', [VisitorVisitController::class, 'meetingRoomsIndex']);
        Route::post('visitors/meeting-rooms', [VisitorVisitController::class, 'meetingRoomsStore']);
        Route::get('visitors/meeting-rooms/availability', [VisitorVisitController::class, 'meetingRoomsAvailability']);
        Route::post('visitors/meeting-rooms/{room}/update', [VisitorVisitController::class, 'meetingRoomsUpdate'])->whereUuid('room');
        Route::post('visitors/meeting-rooms/{room}/delete', [VisitorVisitController::class, 'meetingRoomsDestroy'])->whereUuid('room');

        Route::get('visitors/pre-registrations', [VisitorVisitController::class, 'preRegistrationsIndex']);
        Route::post('visitors/pre-registrations', [VisitorVisitController::class, 'preRegistrationsStore']);
        Route::get('visitors/quick-find', [VisitorVisitController::class, 'quickFind']);
        Route::post('visitors/pre-registrations/{visit}/confirm', [VisitorVisitController::class, 'confirmPreRegistration'])->whereUuid('visit');
        Route::post('visitors/walk-in', [VisitorVisitController::class, 'walkIn']);

        Route::get('visitors/visits', [VisitorVisitController::class, 'visitsIndex']);
        Route::get('visitors/visits/{visit}', [VisitorVisitController::class, 'visitsShow'])->whereUuid('visit');
        Route::post('visitors/visits/{visit}/host-response', [VisitorVisitController::class, 'hostResponse'])->whereUuid('visit');
        Route::post('visitors/visits/{visit}/decision', [VisitorVisitController::class, 'securityDecision'])->whereUuid('visit');
        Route::post('visitors/visits/{visit}/entry', [VisitorVisitController::class, 'entry'])->whereUuid('visit');
        Route::post('visitors/visits/{visit}/exit', [VisitorVisitController::class, 'exit'])->whereUuid('visit');
        Route::post('visitors/visits/{visit}/book-room', [VisitorVisitController::class, 'bookRoom'])->whereUuid('visit');
        Route::post('visitors/visits/{visit}/badge-print', [VisitorVisitController::class, 'badgePrint'])->whereUuid('visit');
        Route::post('visitors/visits/{visit}/badge-return', [VisitorVisitController::class, 'badgeReturn'])->whereUuid('visit');
        Route::post('visitors/visits/{visit}/extension-request', [VisitorVisitController::class, 'extensionRequest'])->whereUuid('visit');
        Route::post('visitors/visits/{visit}/extension-decision', [VisitorVisitController::class, 'extensionDecision'])->whereUuid('visit');

        Route::get('visitors/dashboard', [VisitorVisitController::class, 'dashboard']);
        Route::get('visitors/reports/analytics', [VisitorVisitController::class, 'analyticsReport']);
        Route::get('visitors/reports/export', [VisitorVisitController::class, 'exportReport']);

        Route::get('visitors/blacklists', [VisitorBlacklistController::class, 'index']);
        Route::post('visitors/blacklists', [VisitorBlacklistController::class, 'store']);
        Route::get('visitors/blacklists/export', [VisitorBlacklistController::class, 'export']);
        Route::get('visitors/blacklists/histories', [VisitorBlacklistController::class, 'histories']);
        Route::get('visitors/blacklists/{blacklist}', [VisitorBlacklistController::class, 'show'])->whereUuid('blacklist');
        Route::post('visitors/blacklists/{blacklist}/remove', [VisitorBlacklistController::class, 'remove'])->whereUuid('blacklist');

        Route::get('visitors/incidents', [VisitorBlacklistController::class, 'incidentsIndex']);
        Route::get('visitors/incidents/{incident}', [VisitorBlacklistController::class, 'incidentsShow'])->whereUuid('incident');
        Route::post('visitors/incidents/{incident}/update', [VisitorBlacklistController::class, 'incidentsUpdate'])->whereUuid('incident');

        // Module 16 Phase 3: CCTV Integration
        Route::get('cctv/meta', [CctvCameraController::class, 'meta']);
        Route::get('cctv/cameras', [CctvCameraController::class, 'camerasIndex']);
        Route::post('cctv/cameras', [CctvCameraController::class, 'camerasStore']);
        Route::get('cctv/health-summary', [CctvCameraController::class, 'healthSummary']);
        Route::get('cctv/health-checks', [CctvCameraController::class, 'healthChecksIndex']);
        Route::get('cctv/live-dashboard', [CctvCameraController::class, 'liveDashboard']);
        Route::get('cctv/live/{camera}', [CctvCameraController::class, 'liveFeed'])->whereUuid('camera');
        Route::get('cctv/maintenance', [CctvCameraController::class, 'maintenanceIndex']);
        Route::get('cctv/cameras/{camera}', [CctvCameraController::class, 'camerasShow'])->whereUuid('camera');
        Route::post('cctv/cameras/{camera}/update', [CctvCameraController::class, 'camerasUpdate'])->whereUuid('camera');
        Route::post('cctv/cameras/{camera}/delete', [CctvCameraController::class, 'camerasDestroy'])->whereUuid('camera');
        Route::post('cctv/cameras/{camera}/health', [CctvCameraController::class, 'cameraHealthStore'])->whereUuid('camera');
        Route::get('cctv/cameras/{camera}/health-checks', [CctvCameraController::class, 'cameraHealthChecks'])->whereUuid('camera');
        Route::get('cctv/cameras/{camera}/maintenance', [CctvCameraController::class, 'cameraMaintenanceIndex'])->whereUuid('camera');
        Route::post('cctv/cameras/{camera}/maintenance', [CctvCameraController::class, 'cameraMaintenanceStore'])->whereUuid('camera');
        Route::get('cctv/maintenance/{record}', [CctvCameraController::class, 'maintenanceShow'])->whereUuid('record');
        Route::post('cctv/maintenance/{record}/update', [CctvCameraController::class, 'maintenanceUpdate'])->whereUuid('record');
        Route::post('cctv/maintenance/{record}/delete', [CctvCameraController::class, 'maintenanceDestroy'])->whereUuid('record');
        Route::get('cctv/floor-maps', [CctvCameraController::class, 'floorMapsIndex']);
        Route::post('cctv/floor-maps', [CctvCameraController::class, 'floorMapsStore']);
        Route::get('cctv/floor-maps/{floorMap}', [CctvCameraController::class, 'floorMapsShow'])->whereUuid('floorMap');
        Route::get('cctv/floor-maps/{floorMap}/view', [CctvCameraController::class, 'floorMapsView'])->whereUuid('floorMap');
        Route::post('cctv/floor-maps/{floorMap}/update', [CctvCameraController::class, 'floorMapsUpdate'])->whereUuid('floorMap');
        Route::post('cctv/floor-maps/{floorMap}/delete', [CctvCameraController::class, 'floorMapsDestroy'])->whereUuid('floorMap');
        Route::get('cctv/blind-spots', [CctvCameraController::class, 'blindSpotsIndex']);
        Route::post('cctv/blind-spots', [CctvCameraController::class, 'blindSpotsStore']);
        Route::post('cctv/blind-spots/{blindSpot}/update', [CctvCameraController::class, 'blindSpotsUpdate'])->whereUuid('blindSpot');
        Route::post('cctv/blind-spots/{blindSpot}/delete', [CctvCameraController::class, 'blindSpotsDestroy'])->whereUuid('blindSpot');
        Route::get('cctv/permissions', [CctvCameraController::class, 'permissionsIndex']);
        Route::post('cctv/permissions', [CctvCameraController::class, 'permissionsStore']);
        Route::post('cctv/permissions/{permission}/update', [CctvCameraController::class, 'permissionsUpdate'])->whereUuid('permission');
        Route::post('cctv/permissions/{permission}/delete', [CctvCameraController::class, 'permissionsDestroy'])->whereUuid('permission');
        Route::get('cctv/access-logs', [CctvCameraController::class, 'accessLogsIndex']);
        Route::get('cctv/cameras/{camera}/ptz/presets', [CctvCameraController::class, 'ptzPresetsIndex'])->whereUuid('camera');
        Route::post('cctv/cameras/{camera}/ptz/presets', [CctvCameraController::class, 'ptzPresetsStore'])->whereUuid('camera');
        Route::post('cctv/cameras/{camera}/ptz/presets/{preset}/update', [CctvCameraController::class, 'ptzPresetsUpdate'])->whereUuid('camera')->whereUuid('preset');
        Route::post('cctv/cameras/{camera}/ptz/presets/{preset}/delete', [CctvCameraController::class, 'ptzPresetsDestroy'])->whereUuid('camera')->whereUuid('preset');
        Route::get('cctv/cameras/{camera}/ptz/patrols', [CctvCameraController::class, 'ptzPatrolsIndex'])->whereUuid('camera');
        Route::post('cctv/cameras/{camera}/ptz/patrols', [CctvCameraController::class, 'ptzPatrolsStore'])->whereUuid('camera');
        Route::post('cctv/cameras/{camera}/ptz/patrols/{patrol}/update', [CctvCameraController::class, 'ptzPatrolsUpdate'])->whereUuid('camera')->whereUuid('patrol');
        Route::post('cctv/cameras/{camera}/ptz/patrols/{patrol}/delete', [CctvCameraController::class, 'ptzPatrolsDestroy'])->whereUuid('camera')->whereUuid('patrol');
        Route::post('cctv/cameras/{camera}/ptz/control', [CctvCameraController::class, 'ptzControl'])->whereUuid('camera');
        Route::get('cctv/layouts', [CctvCameraController::class, 'layoutsIndex']);
        Route::post('cctv/layouts', [CctvCameraController::class, 'layoutsStore']);
        Route::post('cctv/layouts/{layout}/update', [CctvCameraController::class, 'layoutsUpdate'])->whereUuid('layout');
        Route::post('cctv/layouts/{layout}/delete', [CctvCameraController::class, 'layoutsDestroy'])->whereUuid('layout');

        // Module 16 Phase 3: CCTV Recording, Storage, Quality & Schedules
        Route::get('cctv/recordings/settings', [CctvRecordingController::class, 'settingsShow']);
        Route::post('cctv/recordings/settings', [CctvRecordingController::class, 'settingsUpdate']);
        Route::get('cctv/recordings/storage', [CctvRecordingController::class, 'storageOverview']);
        Route::get('cctv/recording-schedules', [CctvRecordingController::class, 'schedulesIndex']);
        Route::post('cctv/recording-schedules', [CctvRecordingController::class, 'schedulesStore']);
        Route::post('cctv/recording-schedules/{schedule}/update', [CctvRecordingController::class, 'schedulesUpdate'])->whereUuid('schedule');
        Route::post('cctv/recording-schedules/{schedule}/delete', [CctvRecordingController::class, 'schedulesDestroy'])->whereUuid('schedule');
        Route::get('cctv/cameras/{camera}/quality', [CctvRecordingController::class, 'cameraQualityShow'])->whereUuid('camera');
        Route::post('cctv/cameras/{camera}/quality', [CctvRecordingController::class, 'cameraQualityUpdate'])->whereUuid('camera');
        Route::get('cctv/recordings', [CctvRecordingController::class, 'recordingsIndex']);
        Route::post('cctv/recordings', [CctvRecordingController::class, 'recordingsStore']);
        Route::get('cctv/recordings/{recording}', [CctvRecordingController::class, 'recordingsShow'])->whereUuid('recording');
        Route::post('cctv/recordings/{recording}/preserve', [CctvRecordingController::class, 'recordingsPreserve'])->whereUuid('recording');
        Route::post('cctv/recordings/{recording}/delete', [CctvRecordingController::class, 'recordingsDestroy'])->whereUuid('recording');

        // Module 16 Phase 3: Security Incident Log, Investigation, Evidence & Analytics
        Route::get('cctv/incidents', [SecurityIncidentController::class, 'index']);
        Route::post('cctv/incidents', [SecurityIncidentController::class, 'store']);
        Route::get('cctv/incidents/analytics', [SecurityIncidentController::class, 'analytics']);
        Route::get('cctv/incidents/{incident}', [SecurityIncidentController::class, 'show'])->whereUuid('incident');
        Route::post('cctv/incidents/{incident}/update', [SecurityIncidentController::class, 'update'])->whereUuid('incident');
        Route::post('cctv/incidents/{incident}/delete', [SecurityIncidentController::class, 'destroy'])->whereUuid('incident');
        Route::post('cctv/incidents/{incident}/assign-investigator', [SecurityIncidentController::class, 'assignInvestigator'])->whereUuid('incident');
        Route::post('cctv/incidents/{incident}/notes', [SecurityIncidentController::class, 'addNote'])->whereUuid('incident');
        Route::post('cctv/incidents/{incident}/status', [SecurityIncidentController::class, 'updateStatus'])->whereUuid('incident');
        Route::post('cctv/incidents/{incident}/final-report', [SecurityIncidentController::class, 'generateFinalReport'])->whereUuid('incident');
        Route::post('cctv/incidents/{incident}/followups', [SecurityIncidentController::class, 'followupsStore'])->whereUuid('incident');
        Route::post('cctv/incidents/{incident}/followups/{followup}/update', [SecurityIncidentController::class, 'followupsUpdate'])->whereUuid('incident')->whereUuid('followup');
        Route::post('cctv/incidents/{incident}/followups/{followup}/delete', [SecurityIncidentController::class, 'followupsDestroy'])->whereUuid('incident')->whereUuid('followup');
        Route::post('cctv/incidents/{incident}/evidence', [SecurityIncidentController::class, 'evidenceStore'])->whereUuid('incident');
        Route::post('cctv/incidents/{incident}/video-clip', [SecurityIncidentController::class, 'videoClipMark'])->whereUuid('incident');
        Route::post('cctv/incidents/{incident}/evidence/{evidence}/share', [SecurityIncidentController::class, 'evidenceShare'])->whereUuid('incident')->whereUuid('evidence');
        Route::get('cctv/incidents/{incident}/evidence/{evidence}/download', [SecurityIncidentController::class, 'evidenceDownload'])->whereUuid('incident')->whereUuid('evidence');

        // Module 16 Phase 4: Emergency Alert System
        Route::get('emergency/meta', [EmergencyAlertController::class, 'meta']);
        Route::get('emergency/alerts/dashboard', [EmergencyAlertController::class, 'dashboard']);
        Route::get('emergency/alerts/ack-stats', [EmergencyAlertController::class, 'alertsAckStats']);
        Route::get('emergency/types', [EmergencyAlertController::class, 'typesIndex']);
        Route::post('emergency/types', [EmergencyAlertController::class, 'typesStore']);
        Route::get('emergency/types/{type}', [EmergencyAlertController::class, 'typesShow'])->whereUuid('type');
        Route::post('emergency/types/{type}/update', [EmergencyAlertController::class, 'typesUpdate'])->whereUuid('type');
        Route::post('emergency/types/{type}/delete', [EmergencyAlertController::class, 'typesDestroy'])->whereUuid('type');
        Route::get('emergency/alerts', [EmergencyAlertController::class, 'alertsIndex']);
        Route::post('emergency/alerts', [EmergencyAlertController::class, 'alertsStore']);
        Route::get('emergency/alerts/{alert}', [EmergencyAlertController::class, 'alertsShow'])->whereUuid('alert');
        Route::post('emergency/alerts/{alert}/cancel', [EmergencyAlertController::class, 'alertsCancel'])->whereUuid('alert');
        Route::post('emergency/alerts/{alert}/status-update', [EmergencyAlertController::class, 'alertsStatusUpdate'])->whereUuid('alert');
        Route::post('emergency/alerts/{alert}/all-clear', [EmergencyAlertController::class, 'alertsAllClear'])->whereUuid('alert');
        Route::get('emergency/alerts/{alert}/acknowledgements', [EmergencyAlertController::class, 'alertsAcknowledgementDashboard'])->whereUuid('alert');
        Route::post('emergency/alerts/{alert}/acknowledge', [EmergencyAlertController::class, 'alertsAcknowledge'])->whereUuid('alert');
        Route::post('emergency/alerts/{alert}/followup', [EmergencyAlertController::class, 'alertsFollowupReminder'])->whereUuid('alert');

        // Module 16 Phase 4: Emergency Protocols & Quick Reference
        Route::get('emergency/protocols/meta', [EmergencyProtocolController::class, 'meta']);
        Route::get('emergency/protocols', [EmergencyProtocolController::class, 'index']);
        Route::post('emergency/protocols', [EmergencyProtocolController::class, 'store']);
        Route::get('emergency/protocols/{protocol}', [EmergencyProtocolController::class, 'show'])->whereUuid('protocol');
        Route::post('emergency/protocols/{protocol}/update', [EmergencyProtocolController::class, 'update'])->whereUuid('protocol');
        Route::post('emergency/protocols/{protocol}/publish', [EmergencyProtocolController::class, 'publish'])->whereUuid('protocol');
        Route::post('emergency/protocols/{protocol}/delete', [EmergencyProtocolController::class, 'destroy'])->whereUuid('protocol');
        Route::get('emergency/protocols/{protocol}/versions', [EmergencyProtocolController::class, 'versions'])->whereUuid('protocol');
        Route::post('emergency/protocols/{protocol}/review', [EmergencyProtocolController::class, 'review'])->whereUuid('protocol');
        Route::get('emergency/protocols/{protocol}/acknowledgements', [EmergencyProtocolController::class, 'acknowledgements'])->whereUuid('protocol');
        Route::post('emergency/protocols/{protocol}/acknowledge', [EmergencyProtocolController::class, 'acknowledge'])->whereUuid('protocol');
        Route::get('emergency/protocols/{protocol}/quick-reference', [EmergencyProtocolController::class, 'quickReference'])->whereUuid('protocol');

        // Module 16 Phase 4: Emergency Contact Directory & Quick Dial
        Route::get('emergency/contacts/meta', [EmergencyContactController::class, 'meta']);
        Route::get('emergency/contacts/dashboard', [EmergencyContactController::class, 'dashboard']);
        Route::get('emergency/contacts/offline', [EmergencyContactController::class, 'offline']);
        Route::get('emergency/contacts/pdf', [EmergencyContactController::class, 'contactListPdf']);
        Route::get('emergency/contacts/quick-access', [EmergencyContactController::class, 'quickAccess']);
        Route::get('emergency/contacts/most-called', [EmergencyContactController::class, 'mostCalled']);
        Route::get('emergency/contacts/speed-dials', [EmergencyContactController::class, 'speedDialsIndex']);
        Route::post('emergency/contacts/speed-dials', [EmergencyContactController::class, 'speedDialsStore']);
        Route::post('emergency/contacts/speed-dials/{speedDial}/update', [EmergencyContactController::class, 'speedDialsUpdate'])->whereUuid('speedDial');
        Route::post('emergency/contacts/speed-dials/{speedDial}/delete', [EmergencyContactController::class, 'speedDialsDestroy'])->whereUuid('speedDial');
        Route::get('emergency/contacts', [EmergencyContactController::class, 'index']);
        Route::post('emergency/contacts', [EmergencyContactController::class, 'store']);
        Route::get('emergency/contacts/{contact}', [EmergencyContactController::class, 'show'])->whereUuid('contact');
        Route::post('emergency/contacts/{contact}/update', [EmergencyContactController::class, 'update'])->whereUuid('contact');
        Route::post('emergency/contacts/{contact}/delete', [EmergencyContactController::class, 'destroy'])->whereUuid('contact');
        Route::post('emergency/contacts/{contact}/dial', [EmergencyContactController::class, 'dial'])->whereUuid('contact');

        // Module 16 Phase 4: Emergency Drills, Evaluations, Reports & Certificates
        Route::get('emergency/drills/meta', [EmergencyDrillController::class, 'meta']);
        Route::get('emergency/drills/history', [EmergencyDrillController::class, 'history']);
        Route::get('emergency/drills/trend', [EmergencyDrillController::class, 'trend']);
        Route::get('emergency/drills/compliance', [EmergencyDrillController::class, 'compliance']);
        Route::get('emergency/drills/authority-report', [EmergencyDrillController::class, 'authorityReport']);
        Route::get('emergency/drills/year-comparison', [EmergencyDrillController::class, 'yearComparison']);
        Route::get('emergency/drills/certificates', [EmergencyDrillController::class, 'certificatesIndex']);
        Route::post('emergency/drills/certificates', [EmergencyDrillController::class, 'certificatesStore']);
        Route::get('emergency/drills/certificates/{certificate}', [EmergencyDrillController::class, 'certificatesShow'])->whereUuid('certificate');
        Route::post('emergency/drills/certificates/{certificate}/print', [EmergencyDrillController::class, 'certificatePrint'])->whereUuid('certificate');
        Route::get('emergency/drills', [EmergencyDrillController::class, 'index']);
        Route::post('emergency/drills', [EmergencyDrillController::class, 'store']);
        Route::get('emergency/drills/{drill}', [EmergencyDrillController::class, 'show'])->whereUuid('drill');
        Route::post('emergency/drills/{drill}/update', [EmergencyDrillController::class, 'update'])->whereUuid('drill');
        Route::post('emergency/drills/{drill}/delete', [EmergencyDrillController::class, 'destroy'])->whereUuid('drill');
        Route::post('emergency/drills/{drill}/reminder', [EmergencyDrillController::class, 'reminder'])->whereUuid('drill');
        Route::post('emergency/drills/{drill}/start', [EmergencyDrillController::class, 'start'])->whereUuid('drill');
        Route::post('emergency/drills/{drill}/complete', [EmergencyDrillController::class, 'complete'])->whereUuid('drill');
        Route::post('emergency/drills/{drill}/cancel', [EmergencyDrillController::class, 'cancel'])->whereUuid('drill');
        Route::post('emergency/drills/{drill}/evaluation', [EmergencyDrillController::class, 'evaluationSave'])->whereUuid('drill');
        Route::post('emergency/drills/{drill}/action-items', [EmergencyDrillController::class, 'actionItemsStore'])->whereUuid('drill');
        Route::post('emergency/drills/{drill}/action-items/{item}/update', [EmergencyDrillController::class, 'actionItemsUpdate'])->whereUuid(['drill', 'item']);
        Route::post('emergency/drills/{drill}/action-items/{item}/delete', [EmergencyDrillController::class, 'actionItemsDestroy'])->whereUuid(['drill', 'item']);

        // Module 16 Phase 4: Security Analytics & Reporting
        Route::prefix('analytics')->group(function () {
            Route::get('dashboard', [SecurityAnalyticsController::class, 'dashboard']);
            Route::get('weekly-summary', [SecurityAnalyticsController::class, 'weeklySummary']);
            Route::get('monthly-incident-report', [SecurityAnalyticsController::class, 'monthlyIncidentReport']);
            Route::get('visitor-traffic', [SecurityAnalyticsController::class, 'visitorTrafficAnalysis']);
            Route::get('late-entry-trend', [SecurityAnalyticsController::class, 'lateEntryTrend']);
            Route::get('camera-uptime', [SecurityAnalyticsController::class, 'cameraUptime']);
            Route::get('entry-exit-summary', [SecurityAnalyticsController::class, 'entryExitSummary']);
            Route::get('late-entry-report', [SecurityAnalyticsController::class, 'lateEntryReport']);
            Route::get('early-departure-report', [SecurityAnalyticsController::class, 'earlyDepartureReport']);
            Route::get('gate-pass-usage', [SecurityAnalyticsController::class, 'gatePassUsageReport']);
            Route::get('unauthorized-exit-report', [SecurityAnalyticsController::class, 'unauthorizedExitReport']);
            Route::get('visitor-traffic-report', [SecurityAnalyticsController::class, 'visitorTrafficReport']);
            Route::get('incidents/monthly-summary', [SecurityAnalyticsController::class, 'monthlyIncidentSummary']);
            Route::get('incidents/by-type', [SecurityAnalyticsController::class, 'incidentsByType']);
            Route::get('incidents/by-location', [SecurityAnalyticsController::class, 'incidentsByLocation']);
            Route::get('incidents/resolution-time', [SecurityAnalyticsController::class, 'resolutionTimeReport']);
            Route::get('incidents/open', [SecurityAnalyticsController::class, 'openIncidentsList']);
            Route::get('incidents/critical', [SecurityAnalyticsController::class, 'criticalIncidentsReport']);
            Route::get('compliance/drill-completion', [SecurityAnalyticsController::class, 'drillCompletionReport']);
            Route::get('compliance/protocol-review-status', [SecurityAnalyticsController::class, 'protocolReviewStatus']);
            Route::get('compliance/contact-update-status', [SecurityAnalyticsController::class, 'contactUpdateStatus']);
            Route::get('compliance/cctv-coverage', [SecurityAnalyticsController::class, 'cctvCoverageReport']);
            Route::get('compliance/audit-checklist', [SecurityAnalyticsController::class, 'securityAuditChecklist']);
        });
    });

    // Module 17: Health Management (Phase 1: Medical Room Management)
    Route::prefix('health/medical')->group(function () {
        // Medical room meta & patient lookup
        Route::get('meta', [MedicalRoomController::class, 'meta']);
        Route::get('lookup', [MedicalRoomController::class, 'lookup']);

        // Patient visits
        Route::get('visits', [MedicalRoomController::class, 'visitsIndex']);
        Route::post('visits', [MedicalRoomController::class, 'visitsStore']);
        Route::get('visits/{visit}', [MedicalRoomController::class, 'visitsShow'])->whereUuid('visit');
        Route::post('visits/{visit}/update', [MedicalRoomController::class, 'visitsUpdate'])->whereUuid('visit');
        Route::post('visits/{visit}/status', [MedicalRoomController::class, 'visitsStatus'])->whereUuid('visit');
        Route::get('patients/{patientType}/{patient}/history', [MedicalRoomController::class, 'patientHistory']);

        // Visit queue
        Route::get('queue', [MedicalRoomController::class, 'queueIndex']);
        Route::post('visits/{visit}/queue', [MedicalRoomController::class, 'queueStore'])->whereUuid('visit');
        Route::post('queue/{queue}/call', [MedicalRoomController::class, 'queueCall'])->whereUuid('queue');
        Route::post('queue/{queue}/start', [MedicalRoomController::class, 'queueStart'])->whereUuid('queue');
        Route::post('queue/{queue}/complete', [MedicalRoomController::class, 'queueComplete'])->whereUuid('queue');
        Route::post('queue/{queue}/cancel', [MedicalRoomController::class, 'queueCancel'])->whereUuid('queue');

        // Diagnosis & treatment
        Route::get('visits/{visit}/diagnosis', [MedicalRoomController::class, 'diagnosisShow'])->whereUuid('visit');
        Route::post('visits/{visit}/diagnosis', [MedicalRoomController::class, 'diagnosisSave'])->whereUuid('visit');
        Route::get('visits/{visit}/treatment', [MedicalRoomController::class, 'treatmentShow'])->whereUuid('visit');
        Route::post('visits/{visit}/treatment', [MedicalRoomController::class, 'treatmentSave'])->whereUuid('visit');

        // Rest room management
        Route::get('rest/meta', [HealthRestRoomController::class, 'meta']);
        Route::get('rest/beds', [HealthRestRoomController::class, 'bedsIndex']);
        Route::post('rest/beds', [HealthRestRoomController::class, 'bedsStore']);
        Route::get('rest/beds/{bed}', [HealthRestRoomController::class, 'bedsShow'])->whereUuid('bed');
        Route::post('rest/beds/{bed}/update', [HealthRestRoomController::class, 'bedsUpdate'])->whereUuid('bed');
        Route::post('rest/beds/{bed}/delete', [HealthRestRoomController::class, 'bedsDestroy'])->whereUuid('bed');
        Route::get('rest/active', [HealthRestRoomController::class, 'activeRest']);
        Route::get('rest/records', [HealthRestRoomController::class, 'restRecordsIndex']);
        Route::post('rest/records', [HealthRestRoomController::class, 'restRecordsStore']);
        Route::get('rest/records/{rest}', [HealthRestRoomController::class, 'restRecordsShow'])->whereUuid('rest');
        Route::post('rest/records/{rest}/discharge', [HealthRestRoomController::class, 'restDischarge'])->whereUuid('rest');

        // Referrals
        Route::get('referrals/meta', [HealthReferralController::class, 'meta']);
        Route::get('referrals', [HealthReferralController::class, 'index']);
        Route::post('referrals', [HealthReferralController::class, 'store']);
        Route::post('referrals/emergency', [HealthReferralController::class, 'emergencyStore']);
        Route::post('referrals/followups/{followup}/remind', [HealthReferralController::class, 'followupRemind'])->whereUuid('followup');
        Route::get('referrals/{referral}', [HealthReferralController::class, 'show'])->whereUuid('referral');
        Route::post('referrals/{referral}/update', [HealthReferralController::class, 'update'])->whereUuid('referral');
        Route::post('referrals/{referral}/ambulance-call', [HealthReferralController::class, 'ambulanceCall'])->whereUuid('referral');
        Route::post('referrals/{referral}/followups', [HealthReferralController::class, 'followupStore'])->whereUuid('referral');

        // Visiting doctors & schedules
        Route::get('doctors/meta', [HealthDoctorController::class, 'meta']);
        Route::get('doctors', [HealthDoctorController::class, 'doctorsIndex']);
        Route::post('doctors', [HealthDoctorController::class, 'doctorsStore']);
        Route::get('doctors/{doctor}', [HealthDoctorController::class, 'doctorsShow'])->whereUuid('doctor');
        Route::post('doctors/{doctor}/update', [HealthDoctorController::class, 'doctorsUpdate'])->whereUuid('doctor');
        Route::post('doctors/{doctor}/delete', [HealthDoctorController::class, 'doctorsDestroy'])->whereUuid('doctor');
        Route::get('doctor-schedules/calendar', [HealthDoctorController::class, 'schedulesCalendar']);
        Route::get('doctor-schedules', [HealthDoctorController::class, 'schedulesIndex']);
        Route::post('doctor-schedules', [HealthDoctorController::class, 'schedulesStore']);
        Route::get('doctor-schedules/{schedule}', [HealthDoctorController::class, 'schedulesShow'])->whereUuid('schedule');
        Route::post('doctor-schedules/{schedule}/update', [HealthDoctorController::class, 'schedulesUpdate'])->whereUuid('schedule');
        Route::post('doctor-schedules/{schedule}/publish', [HealthDoctorController::class, 'schedulesPublish'])->whereUuid('schedule');
        Route::post('doctor-schedules/{schedule}/remind', [HealthDoctorController::class, 'schedulesRemind'])->whereUuid('schedule');
        Route::post('doctor-schedules/{schedule}/delete', [HealthDoctorController::class, 'schedulesDestroy'])->whereUuid('schedule');

        // Appointments
        Route::get('appointments', [HealthDoctorController::class, 'appointmentsIndex']);
        Route::post('appointments', [HealthDoctorController::class, 'appointmentsStore']);
        Route::get('appointments/{appointment}', [HealthDoctorController::class, 'appointmentsShow'])->whereUuid('appointment');
        Route::post('appointments/{appointment}/check-in', [HealthDoctorController::class, 'appointmentsCheckIn'])->whereUuid('appointment');
        Route::post('appointments/{appointment}/start', [HealthDoctorController::class, 'appointmentsStart'])->whereUuid('appointment');
        Route::post('appointments/{appointment}/complete', [HealthDoctorController::class, 'appointmentsComplete'])->whereUuid('appointment');
        Route::post('appointments/{appointment}/cancel', [HealthDoctorController::class, 'appointmentsCancel'])->whereUuid('appointment');
        Route::get('doctor-dashboard', [HealthDoctorController::class, 'doctorDashboard']);
    });

    Route::prefix('health/inventory')->group(function () {
        // Medicine inventory meta & medicines
        Route::get('meta', [HealthMedicineController::class, 'meta']);
        Route::get('medicines', [HealthMedicineController::class, 'medicinesIndex']);
        Route::post('medicines', [HealthMedicineController::class, 'medicinesStore']);
        Route::get('medicines/{medicine}', [HealthMedicineController::class, 'medicinesShow'])->whereUuid('medicine');
        Route::post('medicines/{medicine}/update', [HealthMedicineController::class, 'medicinesUpdate'])->whereUuid('medicine');
        Route::post('medicines/{medicine}/delete', [HealthMedicineController::class, 'medicinesDestroy'])->whereUuid('medicine');

        // Stock batches & current stock summary
        Route::get('batches', [HealthMedicineController::class, 'batchesIndex']);
        Route::post('batches', [HealthMedicineController::class, 'batchesStore']);
        Route::get('stock-summary', [HealthMedicineController::class, 'stockSummary']);

        // Prescriptions
        Route::get('visits/{visit}/prescriptions', [HealthMedicineController::class, 'visitPrescriptions'])->whereUuid('visit');
        Route::post('prescriptions', [HealthMedicineController::class, 'prescriptionsStore']);
        Route::get('prescriptions/{prescription}', [HealthMedicineController::class, 'prescriptionsShow'])->whereUuid('prescription');
        Route::post('prescriptions/{prescription}/cancel', [HealthMedicineController::class, 'prescriptionsCancel'])->whereUuid('prescription');

        // Dispensing
        Route::get('dispensings', [HealthMedicineController::class, 'dispensingsIndex']);
        Route::post('dispensings', [HealthMedicineController::class, 'dispensingsStore']);
        Route::get('dispensings/{dispensing}', [HealthMedicineController::class, 'dispensingsShow'])->whereUuid('dispensing');

        // Controlled medicine logs
        Route::get('controlled-logs/monthly', [HealthMedicineController::class, 'controlledLogsMonthly']);
        Route::get('controlled-logs', [HealthMedicineController::class, 'controlledLogsIndex']);

        // Module 17 Phase 3: Medicine Inventory
        Route::get('inventory-meta', [HealthInventoryController::class, 'meta']);
        Route::get('settings', [HealthInventoryController::class, 'settingsShow']);
        Route::post('settings', [HealthInventoryController::class, 'settingsUpdate']);

        // Suppliers
        Route::get('suppliers', [HealthInventoryController::class, 'suppliersIndex']);
        Route::post('suppliers', [HealthInventoryController::class, 'suppliersStore']);
        Route::get('suppliers/{supplier}', [HealthInventoryController::class, 'suppliersShow'])->whereUuid('supplier');
        Route::post('suppliers/{supplier}/update', [HealthInventoryController::class, 'suppliersUpdate'])->whereUuid('supplier');
        Route::post('suppliers/{supplier}/delete', [HealthInventoryController::class, 'suppliersDestroy'])->whereUuid('supplier');

        // Stock entries & approval
        Route::get('stock-entries', [HealthInventoryController::class, 'stockEntriesIndex']);
        Route::post('stock-entries', [HealthInventoryController::class, 'stockEntriesStore']);
        Route::get('stock-entries/{entry}', [HealthInventoryController::class, 'stockEntriesShow'])->whereUuid('entry');
        Route::post('stock-entries/{entry}/approve', [HealthInventoryController::class, 'stockEntriesApprove'])->whereUuid('entry');
        Route::post('stock-entries/{entry}/reject', [HealthInventoryController::class, 'stockEntriesReject'])->whereUuid('entry');

        // Current stock & history
        Route::get('current-stock', [HealthInventoryController::class, 'currentStock']);
        Route::get('current-stock/export', [HealthInventoryController::class, 'currentStockExport']);
        Route::get('stock-movements', [HealthInventoryController::class, 'movementsIndex']);

        // FEFO / FIFO batch suggestion
        Route::get('batches/suggest', [HealthInventoryController::class, 'batchSuggest']);
        Route::post('batches/confirm-suggestion', [HealthInventoryController::class, 'batchConfirmSuggestion']);

        // Expiry tracking & near expiry management
        Route::get('near-expiry', [HealthInventoryController::class, 'nearExpiry']);
        Route::post('batches/{batch}/near-expiry-action', [HealthInventoryController::class, 'nearExpiryAction'])->whereUuid('batch');
        Route::get('expired-batches', [HealthInventoryController::class, 'expiredBatches']);
        Route::get('expiry-alerts', [HealthInventoryController::class, 'expiryAlertsIndex']);
        Route::post('expiry-alerts/run', [HealthInventoryController::class, 'expiryAlertsRun']);

        // Disposal & accounts write-off
        Route::get('disposals', [HealthInventoryController::class, 'disposalsIndex']);
        Route::post('disposals', [HealthInventoryController::class, 'disposalsStore']);
        Route::get('disposals/{disposal}', [HealthInventoryController::class, 'disposalsShow'])->whereUuid('disposal');
        Route::post('disposals/{disposal}/record-write-off', [HealthInventoryController::class, 'disposalsRecordWriteOff'])->whereUuid('disposal');

        // Low stock alerts & weekly summary
        Route::get('low-stock', [HealthInventoryController::class, 'lowStockDashboard']);
        Route::get('low-stock/alerts', [HealthInventoryController::class, 'lowStockAlertsIndex']);
        Route::post('low-stock/alerts/run', [HealthInventoryController::class, 'lowStockAlertsRun']);
        Route::post('weekly-summary/send', [HealthInventoryController::class, 'weeklySummarySend']);

        // Reorder suggestions & purchase requests
        Route::get('reorder/suggestions', [HealthReorderController::class, 'suggestions']);
        Route::get('purchase-requests', [HealthReorderController::class, 'requestsIndex']);
        Route::post('purchase-requests', [HealthReorderController::class, 'requestsStore']);
        Route::get('purchase-requests/{purchaseRequest}', [HealthReorderController::class, 'requestsShow'])->whereUuid('purchaseRequest');
        Route::post('purchase-requests/{purchaseRequest}/approve', [HealthReorderController::class, 'requestsApprove'])->whereUuid('purchaseRequest');
        Route::post('purchase-requests/{purchaseRequest}/reject', [HealthReorderController::class, 'requestsReject'])->whereUuid('purchaseRequest');

        // Stock reports & dispensing reports
        Route::get('reports/monthly-statement', [HealthInventoryReportController::class, 'monthlyStatement']);
        Route::get('reports/monthly-statement/export', [HealthInventoryReportController::class, 'monthlyStatementExport']);
        Route::get('reports/abc-analysis', [HealthInventoryReportController::class, 'abcAnalysis']);
        Route::get('reports/consumption-rate', [HealthInventoryReportController::class, 'consumptionRate']);
        Route::get('reports/dead-stock', [HealthInventoryReportController::class, 'deadStock']);
        Route::get('reports/dispensing/analytics', [HealthInventoryReportController::class, 'dispensingAnalytics']);
        Route::get('reports/dispensing/high-consumption', [HealthInventoryReportController::class, 'highConsumption']);
        Route::get('reports/dispensing/daily', [HealthInventoryReportController::class, 'dispensingDaily']);
        Route::get('reports/dispensing/monthly', [HealthInventoryReportController::class, 'dispensingMonthly']);
        Route::get('reports/dispensing/per-patient', [HealthInventoryReportController::class, 'dispensingPerPatient']);
        Route::get('reports/dispensing/per-medicine', [HealthInventoryReportController::class, 'dispensingPerMedicine']);
        Route::get('reports/dispensing/controlled', [HealthInventoryReportController::class, 'dispensingControlled']);
        Route::get('reports/dispensing/export', [HealthInventoryReportController::class, 'dispensingExport']);
    });

    // Module 17: Health Management (Phase 2: Student Health Profile)
    Route::prefix('health/profile')->group(function () {
        // Health profile & emergency QR
        Route::get('meta', [StudentHealthProfileController::class, 'meta']);
        Route::get('students', [StudentHealthProfileController::class, 'studentsIndex']);
        Route::get('students/{student}', [StudentHealthProfileController::class, 'studentShow']);
        Route::post('students/{student}/profile', [StudentHealthProfileController::class, 'studentUpsert']);
        Route::post('students/{student}/qr', [StudentHealthProfileController::class, 'qrGenerate']);
        Route::get('students/{student}/card', [StudentHealthProfileController::class, 'cardPrint']);

        // Vaccination records, reminders, reports & campaigns
        Route::prefix('vaccinations')->group(function () {
            Route::get('meta', [HealthVaccinationController::class, 'meta']);
            Route::get('schedule', [HealthVaccinationController::class, 'schedule']);
            Route::get('students/{student}', [HealthVaccinationController::class, 'studentIndex']);
            Route::get('students/{student}/status', [HealthVaccinationController::class, 'studentStatus']);
            Route::post('students/{student}/remind', [HealthVaccinationController::class, 'remindStudent']);
            Route::post('records', [HealthVaccinationController::class, 'store']);
            Route::get('records/{record}', [HealthVaccinationController::class, 'show'])->whereUuid('record');
            Route::post('records/{record}/update', [HealthVaccinationController::class, 'update'])->whereUuid('record');
            Route::post('records/{record}/delete', [HealthVaccinationController::class, 'destroy'])->whereUuid('record');
            Route::post('records/{record}/verify', [HealthVaccinationController::class, 'verify'])->whereUuid('record');
            Route::post('records/{record}/remind', [HealthVaccinationController::class, 'remindRecord'])->whereUuid('record');
            Route::get('reports/coverage', [HealthVaccinationController::class, 'coverageReport']);
            Route::get('reports/pending', [HealthVaccinationController::class, 'pendingReport']);
            Route::get('reports/overdue', [HealthVaccinationController::class, 'overdueReport']);
            Route::get('reports/by-class', [HealthVaccinationController::class, 'byClassReport']);
            Route::get('reports/export', [HealthVaccinationController::class, 'exportReport']);
            Route::get('campaigns', [HealthVaccinationController::class, 'campaignsIndex']);
            Route::post('campaigns', [HealthVaccinationController::class, 'campaignStore']);
            Route::get('campaigns/{campaign}', [HealthVaccinationController::class, 'campaignShow'])->whereUuid('campaign');
            Route::post('campaigns/{campaign}/update', [HealthVaccinationController::class, 'campaignUpdate'])->whereUuid('campaign');
            Route::post('campaigns/{campaign}/delete', [HealthVaccinationController::class, 'campaignDestroy'])->whereUuid('campaign');
            Route::get('campaigns/{campaign}/coverage', [HealthVaccinationController::class, 'campaignCoverage'])->whereUuid('campaign');
        });

        // Allergy management
        Route::prefix('allergies')->group(function () {
            Route::get('meta', [HealthAllergyController::class, 'meta']);
            Route::get('critical', [HealthAllergyController::class, 'criticalList']);
            Route::get('students/{student}', [HealthAllergyController::class, 'studentIndex']);
            Route::post('students/{student}', [HealthAllergyController::class, 'store']);
            Route::get('{allergy}', [HealthAllergyController::class, 'show'])->whereUuid('allergy');
            Route::post('{allergy}/update', [HealthAllergyController::class, 'update'])->whereUuid('allergy');
            Route::post('{allergy}/delete', [HealthAllergyController::class, 'destroy'])->whereUuid('allergy');
        });

        // Medical conditions & sharing
        Route::prefix('conditions')->group(function () {
            Route::get('meta', [HealthConditionController::class, 'meta']);
            Route::get('shared-with-me', [HealthConditionController::class, 'sharedWithMe']);
            Route::get('students/{student}', [HealthConditionController::class, 'studentIndex']);
            Route::post('students/{student}', [HealthConditionController::class, 'store']);
            Route::post('shares/{share}/revoke', [HealthConditionController::class, 'shareRevoke'])->whereUuid('share');
            Route::get('{condition}', [HealthConditionController::class, 'show'])->whereUuid('condition');
            Route::post('{condition}/update', [HealthConditionController::class, 'update'])->whereUuid('condition');
            Route::post('{condition}/delete', [HealthConditionController::class, 'destroy'])->whereUuid('condition');
            Route::post('{condition}/share', [HealthConditionController::class, 'share'])->whereUuid('condition');
            Route::get('{condition}/shares', [HealthConditionController::class, 'shares'])->whereUuid('condition');
        });

        // Health checkups
        Route::prefix('checkups')->group(function () {
            Route::get('meta', [HealthCheckupController::class, 'meta']);
            Route::get('summary', [HealthCheckupController::class, 'summary']);
            Route::get('schedules', [HealthCheckupController::class, 'schedulesIndex']);
            Route::post('schedules', [HealthCheckupController::class, 'scheduleStore']);
            Route::get('schedules/{schedule}', [HealthCheckupController::class, 'scheduleShow'])->whereUuid('schedule');
            Route::post('schedules/{schedule}/update', [HealthCheckupController::class, 'scheduleUpdate'])->whereUuid('schedule');
            Route::post('schedules/{schedule}/delete', [HealthCheckupController::class, 'scheduleDestroy'])->whereUuid('schedule');
            Route::post('schedules/{schedule}/generate', [HealthCheckupController::class, 'scheduleGenerate'])->whereUuid('schedule');
            Route::get('records', [HealthCheckupController::class, 'checkupsIndex']);
            Route::post('records', [HealthCheckupController::class, 'checkupStore']);
            Route::get('records/{checkup}', [HealthCheckupController::class, 'checkupShow'])->whereUuid('checkup');
            Route::post('records/{checkup}/update', [HealthCheckupController::class, 'checkupUpdate'])->whereUuid('checkup');
            Route::post('records/{checkup}/delete', [HealthCheckupController::class, 'checkupDestroy'])->whereUuid('checkup');
            Route::post('records/{checkup}/status', [HealthCheckupController::class, 'checkupStatus'])->whereUuid('checkup');
            Route::post('records/{checkup}/notify-parent', [HealthCheckupController::class, 'notifyParent'])->whereUuid('checkup');
        });

        // Growth monitoring & analytics
        Route::prefix('growth')->group(function () {
            Route::get('meta', [HealthGrowthController::class, 'meta']);
            Route::get('class-analytics', [HealthGrowthController::class, 'classAnalytics']);
            Route::get('gender-analytics', [HealthGrowthController::class, 'genderAnalytics']);
            Route::get('year-analytics', [HealthGrowthController::class, 'yearAnalytics']);
            Route::get('national-analytics', [HealthGrowthController::class, 'nationalAnalytics']);
            Route::get('alerts', [HealthGrowthController::class, 'alertsIndex']);
            Route::post('alerts/{alert}/resolve', [HealthGrowthController::class, 'alertResolve'])->whereUuid('alert');
            Route::get('students/{student}/measurements', [HealthGrowthController::class, 'measurementsIndex']);
            Route::post('students/{student}/measurements', [HealthGrowthController::class, 'measurementStore']);
            Route::get('students/{student}/growth-chart', [HealthGrowthController::class, 'growthChart']);
            Route::post('students/{student}/send-report', [HealthGrowthController::class, 'sendReport']);
            Route::post('measurements/bulk', [HealthGrowthController::class, 'measurementsBulkStore']);
            Route::get('measurements/{measurement}', [HealthGrowthController::class, 'measurementShow'])->whereUuid('measurement');
            Route::post('measurements/{measurement}/update', [HealthGrowthController::class, 'measurementUpdate'])->whereUuid('measurement');
            Route::post('measurements/{measurement}/delete', [HealthGrowthController::class, 'measurementDestroy'])->whereUuid('measurement');
        });
    });

    // Module 17: Health Management (Phase 4: Health Campaign Management)
    Route::prefix('health/campaigns')->group(function () {
        // Campaign static endpoints
        Route::get('meta', [HealthCampaignController::class, 'meta']);
        Route::get('dashboard', [HealthCampaignController::class, 'dashboard']);
        Route::post('process-reminders', [HealthCampaignController::class, 'processReminders']);

        // Result static endpoints
        Route::post('auto-identify-followups', [HealthCampaignResultController::class, 'autoIdentifyFollowups']);
        Route::get('results/{result}', [HealthCampaignResultController::class, 'resultsShow'])->whereUuid('result');
        Route::post('results/{result}/update', [HealthCampaignResultController::class, 'resultsUpdate'])->whereUuid('result');
        Route::post('results/{result}/delete', [HealthCampaignResultController::class, 'resultsDestroy'])->whereUuid('result');

        // Follow-ups global endpoints
        Route::get('followups', [HealthCampaignResultController::class, 'followupsIndex']);
        Route::get('followups/dashboard', [HealthCampaignResultController::class, 'followupDashboard']);
        Route::get('followups/{followup}', [HealthCampaignResultController::class, 'followupsShow'])->whereUuid('followup');
        Route::post('followups/{followup}/update', [HealthCampaignResultController::class, 'followupsUpdate'])->whereUuid('followup');
        Route::post('followups/{followup}/delete', [HealthCampaignResultController::class, 'followupsDestroy'])->whereUuid('followup');
        Route::post('followups/{followup}/notify-parent', [HealthCampaignResultController::class, 'followupNotifyParent'])->whereUuid('followup');

        // Certificates global endpoints
        Route::get('certificates', [HealthCampaignResultController::class, 'certificatesIndex']);
        Route::get('certificates/{certificate}', [HealthCampaignResultController::class, 'certificateShow'])->whereUuid('certificate');
        Route::get('certificates/{certificate}/print', [HealthCampaignResultController::class, 'certificatePrint'])->whereUuid('certificate');
        Route::get('certificates/{certificate}/download', [HealthCampaignResultController::class, 'certificateDownload'])->whereUuid('certificate');
        Route::post('certificates/{certificate}/send-parent', [HealthCampaignResultController::class, 'certificateSendParent'])->whereUuid('certificate');

        // Parent communications global endpoints
        Route::get('parent-communications', [HealthCampaignResultController::class, 'parentCommunicationsIndex']);
        Route::get('parent-communications/{communication}', [HealthCampaignResultController::class, 'parentCommunicationShow'])->whereUuid('communication');
        Route::post('parent-communications/{communication}/notify', [HealthCampaignResultController::class, 'parentCommunicationNotify'])->whereUuid('communication');
        Route::post('parent-communications/{communication}/respond', [HealthCampaignResultController::class, 'parentCommunicationRespond'])->whereUuid('communication');
        Route::post('parent-communications/{communication}/schedule-meeting', [HealthCampaignResultController::class, 'parentCommunicationScheduleMeeting'])->whereUuid('communication');

        // Campaign CRUD, approval workflow, checklist & announcements
        Route::get('/', [HealthCampaignController::class, 'index']);
        Route::post('/', [HealthCampaignController::class, 'store']);
        Route::get('{campaign}', [HealthCampaignController::class, 'show'])->whereUuid('campaign');
        Route::post('{campaign}/update', [HealthCampaignController::class, 'update'])->whereUuid('campaign');
        Route::post('{campaign}/delete', [HealthCampaignController::class, 'destroy'])->whereUuid('campaign');
        Route::post('{campaign}/submit', [HealthCampaignController::class, 'submit'])->whereUuid('campaign');
        Route::post('{campaign}/approve', [HealthCampaignController::class, 'approve'])->whereUuid('campaign');
        Route::post('{campaign}/reject', [HealthCampaignController::class, 'reject'])->whereUuid('campaign');
        Route::get('{campaign}/approval-history', [HealthCampaignController::class, 'approvalHistory'])->whereUuid('campaign');
        Route::get('{campaign}/checklist', [HealthCampaignController::class, 'checklist'])->whereUuid('campaign');
        Route::post('{campaign}/checklist', [HealthCampaignController::class, 'checklistUpdate'])->whereUuid('campaign');
        Route::post('{campaign}/announce', [HealthCampaignController::class, 'announce'])->whereUuid('campaign');
        Route::post('{campaign}/consent-reminders', [HealthCampaignController::class, 'consentReminders'])->whereUuid('campaign');

        // Participant list management
        Route::get('{campaign}/participants', [HealthCampaignController::class, 'participantsIndex'])->whereUuid('campaign');
        Route::post('{campaign}/participants', [HealthCampaignController::class, 'storeParticipant'])->whereUuid('campaign');
        Route::post('{campaign}/participants/generate', [HealthCampaignController::class, 'generateParticipants'])->whereUuid('campaign');
        Route::post('{campaign}/participants/schedule', [HealthCampaignController::class, 'scheduleParticipants'])->whereUuid('campaign');
        Route::post('{campaign}/participants/assign-tokens', [HealthCampaignController::class, 'assignTokens'])->whereUuid('campaign');
        Route::post('{campaign}/participants/{participant}/update', [HealthCampaignController::class, 'updateParticipant'])->whereUuid(['campaign', 'participant']);
        Route::post('{campaign}/participants/{participant}/delete', [HealthCampaignController::class, 'destroyParticipant'])->whereUuid(['campaign', 'participant']);
        Route::post('{campaign}/participants/{participant}/status', [HealthCampaignController::class, 'participantStatus'])->whereUuid(['campaign', 'participant']);
        Route::post('{campaign}/participants/{participant}/consent', [HealthCampaignController::class, 'recordConsent'])->whereUuid(['campaign', 'participant']);

        // Consent management
        Route::get('{campaign}/consents', [HealthCampaignController::class, 'consentsIndex'])->whereUuid('campaign');
        Route::post('{campaign}/consents/auto-exclude', [HealthCampaignController::class, 'autoExcludeNonConsented'])->whereUuid('campaign');

        // Check-in & live tracking
        Route::post('{campaign}/check-in', [HealthCampaignController::class, 'checkIn'])->whereUuid('campaign');
        Route::get('{campaign}/live', [HealthCampaignController::class, 'live'])->whereUuid('campaign');

        // Campaign-scoped results
        Route::get('{campaign}/results', [HealthCampaignResultController::class, 'resultsIndex'])->whereUuid('campaign');
        Route::post('{campaign}/results', [HealthCampaignResultController::class, 'resultsStore'])->whereUuid('campaign');
        Route::get('{campaign}/results/template', [HealthCampaignResultController::class, 'resultTemplate'])->whereUuid('campaign');
        Route::post('{campaign}/results/bulk-import', [HealthCampaignResultController::class, 'resultBulkImport'])->whereUuid('campaign');
        Route::get('{campaign}/results/report', [HealthCampaignResultController::class, 'campaignReport'])->whereUuid('campaign');

        // Campaign-scoped follow-ups, certificates & parent letters
        Route::post('{campaign}/followups', [HealthCampaignResultController::class, 'followupsStore'])->whereUuid('campaign');
        Route::post('{campaign}/certificates/generate', [HealthCampaignResultController::class, 'certificateGenerate'])->whereUuid('campaign');
        Route::post('{campaign}/certificates/bulk-generate', [HealthCampaignResultController::class, 'certificatesBulkGenerate'])->whereUuid('campaign');
        Route::post('{campaign}/parent-communications/generate', [HealthCampaignResultController::class, 'parentCommunicationGenerate'])->whereUuid('campaign');
    });

    // Module 17: Health Management (Phase 4: Health Analytics & Reporting)
    Route::prefix('health/analytics')->group(function () {
        Route::get('meta', [HealthAnalyticsController::class, 'meta']);
        Route::get('dashboard', [HealthAnalyticsController::class, 'dashboard']);
        Route::get('monthly-summary', [HealthAnalyticsController::class, 'monthlySummary']);
        Route::get('morbidity-report', [HealthAnalyticsController::class, 'morbidityReport']);
        Route::get('medicine-report', [HealthAnalyticsController::class, 'medicineReport']);
        Route::get('campaign-report', [HealthAnalyticsController::class, 'campaignReport']);
        Route::get('annual-report', [HealthAnalyticsController::class, 'annualReport']);
        Route::get('annual-report/export', [HealthAnalyticsController::class, 'annualExport']);
    });

    // Module 18: Certificate Management (Phase 1: Certificate Types & Template Management)
    Route::prefix('certificate')->group(function () {
        // Certificate Types & Custom Fields
        Route::prefix('types')->group(function () {
            Route::get('meta', [CertificateTypeController::class, 'meta']);
            Route::get('/', [CertificateTypeController::class, 'index']);
            Route::post('/', [CertificateTypeController::class, 'store']);
            Route::get('{type}', [CertificateTypeController::class, 'show'])->whereUuid('type');
            Route::post('{type}/update', [CertificateTypeController::class, 'update'])->whereUuid('type');
            Route::post('{type}/delete', [CertificateTypeController::class, 'destroy'])->whereUuid('type');
            Route::get('{type}/fields', [CertificateTypeController::class, 'fieldsIndex'])->whereUuid('type');
            Route::post('{type}/fields', [CertificateTypeController::class, 'fieldStore'])->whereUuid('type');
            Route::post('{type}/fields/{field}/update', [CertificateTypeController::class, 'fieldUpdate'])->whereUuid(['type', 'field']);
            Route::post('{type}/fields/{field}/delete', [CertificateTypeController::class, 'fieldDestroy'])->whereUuid(['type', 'field']);
        });

        // Certificate Templates
        Route::prefix('templates')->group(function () {
            Route::get('meta', [CertificateTemplateController::class, 'meta']);
            Route::get('/', [CertificateTemplateController::class, 'index']);
            Route::post('/', [CertificateTemplateController::class, 'store']);
            Route::get('{template}', [CertificateTemplateController::class, 'show'])->whereUuid('template');
            Route::post('{template}/update', [CertificateTemplateController::class, 'update'])->whereUuid('template');
            Route::post('{template}/delete', [CertificateTemplateController::class, 'destroy'])->whereUuid('template');
            Route::post('{template}/publish', [CertificateTemplateController::class, 'publish'])->whereUuid('template');
            Route::get('{template}/versions', [CertificateTemplateController::class, 'versions'])->whereUuid('template');
            Route::get('{template}/versions/{version}', [CertificateTemplateController::class, 'versionShow'])->whereUuid('template')->whereNumber('version');
            Route::get('{template}/compare', [CertificateTemplateController::class, 'compare'])->whereUuid('template');
            Route::post('{template}/rollback', [CertificateTemplateController::class, 'rollback'])->whereUuid('template');
            Route::get('{template}/preview', [CertificateTemplateController::class, 'preview'])->whereUuid('template');
            Route::post('{template}/batch-preview', [CertificateTemplateController::class, 'batchPreview'])->whereUuid('template');
            Route::post('{template}/test-generate', [CertificateTemplateController::class, 'testGenerate'])->whereUuid('template');
        });

        // Certificate Logo, Signature & Seal Library
        Route::prefix('assets')->group(function () {
            Route::get('meta', [CertificateAssetController::class, 'meta']);

            Route::get('logos', [CertificateAssetController::class, 'logosIndex']);
            Route::post('logos', [CertificateAssetController::class, 'logoStore']);
            Route::get('logos/{logo}', [CertificateAssetController::class, 'logoShow'])->whereUuid('logo');
            Route::post('logos/{logo}/update', [CertificateAssetController::class, 'logoUpdate'])->whereUuid('logo');
            Route::post('logos/{logo}/delete', [CertificateAssetController::class, 'logoDestroy'])->whereUuid('logo');
            Route::post('logos/{logo}/set-default', [CertificateAssetController::class, 'logoSetDefault'])->whereUuid('logo');

            Route::get('signatures', [CertificateAssetController::class, 'signaturesIndex']);
            Route::post('signatures', [CertificateAssetController::class, 'signatureStore']);
            Route::get('signatures/{signature}', [CertificateAssetController::class, 'signatureShow'])->whereUuid('signature');
            Route::post('signatures/{signature}/update', [CertificateAssetController::class, 'signatureUpdate'])->whereUuid('signature');
            Route::post('signatures/{signature}/delete', [CertificateAssetController::class, 'signatureDestroy'])->whereUuid('signature');
            Route::post('signatures/{signature}/set-default', [CertificateAssetController::class, 'signatureSetDefault'])->whereUuid('signature');
            Route::get('signatures/{signature}/verify', [CertificateAssetController::class, 'signatureVerify'])->whereUuid('signature');

            Route::get('seals', [CertificateAssetController::class, 'sealsIndex']);
            Route::post('seals', [CertificateAssetController::class, 'sealStore']);
            Route::get('seals/{seal}', [CertificateAssetController::class, 'sealShow'])->whereUuid('seal');
            Route::post('seals/{seal}/update', [CertificateAssetController::class, 'sealUpdate'])->whereUuid('seal');
            Route::post('seals/{seal}/delete', [CertificateAssetController::class, 'sealDestroy'])->whereUuid('seal');
            Route::post('seals/{seal}/set-default', [CertificateAssetController::class, 'sealSetDefault'])->whereUuid('seal');
            Route::get('seals/{seal}/verify', [CertificateAssetController::class, 'sealVerify'])->whereUuid('seal');
        });

        // Phase 2: Unique Certificate Number Management
        Route::prefix('numbers')->group(function () {
            Route::get('meta', [CertificateNumberController::class, 'meta']);
            Route::get('formats', [CertificateNumberController::class, 'formatsIndex']);
            Route::post('formats', [CertificateNumberController::class, 'formatStore']);
            Route::get('formats/{format}', [CertificateNumberController::class, 'formatShow'])->whereUuid('format');
            Route::post('formats/{format}/update', [CertificateNumberController::class, 'formatUpdate'])->whereUuid('format');
            Route::post('formats/{format}/delete', [CertificateNumberController::class, 'formatDestroy'])->whereUuid('format');
            Route::post('formats/{format}/set-default', [CertificateNumberController::class, 'setDefault'])->whereUuid('format');
            Route::post('preview', [CertificateNumberController::class, 'preview']);
            Route::get('sequences', [CertificateNumberController::class, 'sequences']);
            Route::post('reset', [CertificateNumberController::class, 'reset']);
            Route::get('reset-history', [CertificateNumberController::class, 'resetHistory']);
            Route::get('reserved-ranges', [CertificateNumberController::class, 'reservedIndex']);
            Route::post('reserved-ranges', [CertificateNumberController::class, 'reservedStore']);
            Route::post('reserved-ranges/{range}/update', [CertificateNumberController::class, 'reservedUpdate'])->whereUuid('range');
            Route::post('reserved-ranges/{range}/delete', [CertificateNumberController::class, 'reservedDestroy'])->whereUuid('range');
            Route::get('serials', [CertificateNumberController::class, 'serials']);
            Route::get('last-used', [CertificateNumberController::class, 'lastUsed']);
            Route::get('lookup', [CertificateNumberController::class, 'lookup']);
        });

        // Phase 2: Certificate Issue (Individual Issue, Issue Approval, Multi-signature)
        Route::prefix('issues')->group(function () {
            Route::get('meta', [CertificateIssueController::class, 'meta']);
            Route::get('recipients', [CertificateIssueController::class, 'recipientsSearch']);
            Route::post('preview', [CertificateIssueController::class, 'preview']);
            Route::get('by-number', [CertificateIssueController::class, 'byNumber']);
            Route::get('approvals', [CertificateIssueController::class, 'approvalsIndex']);
            Route::post('approvals/{approval}/approve', [CertificateIssueController::class, 'approve'])->whereUuid('approval');
            Route::post('approvals/{approval}/reject', [CertificateIssueController::class, 'reject'])->whereUuid('approval');
            Route::get('/', [CertificateIssueController::class, 'index']);
            Route::post('/', [CertificateIssueController::class, 'store']);
            Route::get('{issuance}', [CertificateIssueController::class, 'show'])->whereUuid('issuance');
            Route::get('{issuance}/print', [CertificateIssueController::class, 'print'])->whereUuid('issuance');
            Route::post('{issuance}/signatures', [CertificateIssueController::class, 'signatureStore'])->whereUuid('issuance');
            Route::post('{issuance}/signatures/{signature}/delete', [CertificateIssueController::class, 'signatureDestroy'])->whereUuid(['issuance', 'signature']);
        });

        // Phase 2: Bulk Issue & Bulk Distribution
        Route::prefix('bulk')->group(function () {
            Route::get('meta', [CertificateBulkController::class, 'meta']);
            Route::get('recipients-preview', [CertificateBulkController::class, 'recipientsPreview']);
            Route::post('recipients-preview', [CertificateBulkController::class, 'recipientsPreview']);
            Route::get('import-template', [CertificateBulkController::class, 'importTemplate']);
            Route::post('import-preview', [CertificateBulkController::class, 'importPreview']);
            Route::post('preview', [CertificateBulkController::class, 'preview']);
            Route::get('batches', [CertificateBulkController::class, 'batchesIndex']);
            Route::post('batches', [CertificateBulkController::class, 'batchStore']);
            Route::get('batches/{batch}', [CertificateBulkController::class, 'batchShow'])->whereUuid('batch');
            Route::get('batches/{batch}/items', [CertificateBulkController::class, 'batchItems'])->whereUuid('batch');
            Route::post('batches/{batch}/process', [CertificateBulkController::class, 'batchProcess'])->whereUuid('batch');
            Route::get('batches/{batch}/progress', [CertificateBulkController::class, 'batchProgress'])->whereUuid('batch');
            Route::get('batches/{batch}/failed-items', [CertificateBulkController::class, 'batchFailedItems'])->whereUuid('batch');
            Route::post('batches/{batch}/retry', [CertificateBulkController::class, 'batchRetry'])->whereUuid('batch');
            Route::post('batches/{batch}/cancel', [CertificateBulkController::class, 'batchCancel'])->whereUuid('batch');
            Route::post('batches/{batch}/distribute-zip', [CertificateBulkController::class, 'distributeZip'])->whereUuid('batch');
            Route::post('batches/{batch}/distribute-single-pdf', [CertificateBulkController::class, 'distributeSinglePdf'])->whereUuid('batch');
            Route::post('batches/{batch}/distribute-email', [CertificateBulkController::class, 'distributeEmail'])->whereUuid('batch');
            Route::post('batches/{batch}/distribute-app', [CertificateBulkController::class, 'distributeApp'])->whereUuid('batch');
            Route::get('distributions', [CertificateBulkController::class, 'distributionsIndex']);
            Route::get('distributions/{distribution}', [CertificateBulkController::class, 'distributionShow'])->whereUuid('distribution');
        });

        // Phase 2: Certificate Request System
        Route::prefix('requests')->group(function () {
            Route::get('meta', [CertificateRequestController::class, 'meta']);
            Route::get('track', [CertificateRequestController::class, 'track']);
            Route::get('/', [CertificateRequestController::class, 'index']);
            Route::post('/', [CertificateRequestController::class, 'store']);
            Route::get('{certificateRequest}', [CertificateRequestController::class, 'show'])->whereUuid('certificateRequest');
            Route::post('{certificateRequest}/cancel', [CertificateRequestController::class, 'cancel'])->whereUuid('certificateRequest');
            Route::post('{certificateRequest}/pay', [CertificateRequestController::class, 'pay'])->whereUuid('certificateRequest');
            Route::get('{certificateRequest}/payments', [CertificateRequestController::class, 'payments'])->whereUuid('certificateRequest');
            Route::post('{certificateRequest}/payments/{payment}/confirm', [CertificateRequestController::class, 'confirmPayment'])->whereUuid(['certificateRequest', 'payment']);
            Route::post('{certificateRequest}/payments/{payment}/fail', [CertificateRequestController::class, 'failPayment'])->whereUuid(['certificateRequest', 'payment']);
            Route::post('{certificateRequest}/review', [CertificateRequestController::class, 'review'])->whereUuid('certificateRequest');
            Route::post('{certificateRequest}/status', [CertificateRequestController::class, 'updateStatus'])->whereUuid('certificateRequest');
            Route::post('{certificateRequest}/reject', [CertificateRequestController::class, 'reject'])->whereUuid('certificateRequest');
            Route::post('{certificateRequest}/issue', [CertificateRequestController::class, 'issue'])->whereUuid('certificateRequest');
            Route::post('{certificateRequest}/deliver', [CertificateRequestController::class, 'deliver'])->whereUuid('certificateRequest');
        });

        // Phase 3: QR Code Generation & Download
        Route::prefix('qr')->group(function () {
            Route::get('meta', [CertificateQrController::class, 'meta']);
            Route::get('issuances/{issuance}', [CertificateQrController::class, 'showForIssuance'])->whereUuid('issuance');
            Route::post('issuances/{issuance}/generate', [CertificateQrController::class, 'generateForIssuance'])->whereUuid('issuance');
            Route::get('issuances/{issuance}/download', [CertificateQrController::class, 'downloadForIssuance'])->whereUuid('issuance');
        });

        // Phase 3: Certificate Revocation & Reinstatement
        Route::prefix('revocations')->group(function () {
            Route::get('/', [CertificateRevocationController::class, 'index']);
            Route::get('issuances/{issuance}/history', [CertificateRevocationController::class, 'issuanceHistory'])->whereUuid('issuance');
            Route::post('issuances/{issuance}/revoke', [CertificateRevocationController::class, 'revoke'])->whereUuid('issuance');
            Route::post('issuances/{issuance}/reinstate', [CertificateRevocationController::class, 'reinstate'])->whereUuid('issuance');
            Route::get('{revocation}', [CertificateRevocationController::class, 'show'])->whereUuid('revocation');
            Route::get('{revocation}/certificate', [CertificateRevocationController::class, 'certificate'])->whereUuid('revocation');
            Route::get('{revocation}/print', [CertificateRevocationController::class, 'printRevocationCertificate'])->whereUuid('revocation');
        });

        // Phase 3: Digital Verification administration
        Route::prefix('verification')->group(function () {
            Route::get('meta', [CertificateVerificationController::class, 'meta']);
            Route::get('settings', [CertificateVerificationController::class, 'settingsShow']);
            Route::post('settings', [CertificateVerificationController::class, 'settingsUpdate']);
            Route::get('logs', [CertificateVerificationController::class, 'logsIndex']);
            Route::get('logs/verify', [CertificateVerificationController::class, 'logVerify']);
            Route::get('logs/{log}', [CertificateVerificationController::class, 'logShow'])->whereUuid('log');
            Route::get('fake-attempts', [CertificateVerificationController::class, 'fakeAttempts']);
            Route::get('suspicious-reports', [CertificateVerificationController::class, 'suspiciousReports']);
            Route::get('suspicious-reports/{report}', [CertificateVerificationController::class, 'suspiciousReportShow'])->whereUuid('report');
            Route::post('suspicious-reports/{report}/investigate', [CertificateVerificationController::class, 'suspiciousReportInvestigate'])->whereUuid('report');
            Route::post('suspicious-reports/{report}/resolve', [CertificateVerificationController::class, 'suspiciousReportResolve'])->whereUuid('report');
            Route::get('analytics', [CertificateVerificationController::class, 'analytics']);
            Route::get('api-usage', [CertificateVerificationController::class, 'apiUsage']);
        });

        // Phase 3: Certificate Holder dashboard & alerts
        Route::prefix('holder')->group(function () {
            Route::get('dashboard', [CertificateVerificationController::class, 'holderDashboard']);
            Route::get('alerts', [CertificateVerificationController::class, 'holderAlerts']);
            Route::post('alerts/{alert}/read', [CertificateVerificationController::class, 'holderAlertRead'])->whereUuid('alert');
        });

        // Phase 4: Certificate Analytics Dashboard
        Route::get('analytics/dashboard', [CertificateAnalyticsController::class, 'dashboard']);

        // Phase 4: Certificate Reports & Official Register
        Route::prefix('reports')->group(function () {
            Route::get('issue', [CertificateReportController::class, 'issue']);
            Route::get('issue/export', [CertificateReportController::class, 'issueExport']);
            Route::get('verification', [CertificateReportController::class, 'verification']);
            Route::get('verification/export', [CertificateReportController::class, 'verificationExport']);
            Route::get('register', [CertificateReportController::class, 'register']);
            Route::get('register/export', [CertificateReportController::class, 'registerExport']);
            Route::get('register/print', [CertificateReportController::class, 'registerPrint']);
        });

        // Phase 4: Certificate Audit Trail
        Route::prefix('audit')->group(function () {
            Route::get('meta', [CertificateAuditController::class, 'meta']);
            Route::get('/', [CertificateAuditController::class, 'index']);
            Route::get('report', [CertificateAuditController::class, 'report']);
            Route::get('export', [CertificateAuditController::class, 'export']);
            Route::get('verify', [CertificateAuditController::class, 'verify']);
            Route::get('{audit}', [CertificateAuditController::class, 'show'])->whereUuid('audit');
        });

        // Phase 4: Digital Certificate Portfolio
        Route::prefix('portfolio')->group(function () {
            Route::get('meta', [CertificatePortfolioController::class, 'meta']);
            Route::post('sync', [CertificatePortfolioController::class, 'syncAll']);
            Route::get('portfolios', [CertificatePortfolioController::class, 'index']);
            Route::post('portfolios', [CertificatePortfolioController::class, 'store']);
            Route::get('portfolios/{portfolio}', [CertificatePortfolioController::class, 'show'])->whereUuid('portfolio');
            Route::post('portfolios/{portfolio}/update', [CertificatePortfolioController::class, 'update'])->whereUuid('portfolio');
            Route::post('portfolios/{portfolio}/sync', [CertificatePortfolioController::class, 'syncPortfolio'])->whereUuid('portfolio');
            Route::post('portfolios/{portfolio}/public', [CertificatePortfolioController::class, 'setPublic'])->whereUuid('portfolio');
            Route::post('portfolios/{portfolio}/private', [CertificatePortfolioController::class, 'privateUpdate'])->whereUuid('portfolio');
            Route::post('portfolios/{portfolio}/private/disable', [CertificatePortfolioController::class, 'privateDisable'])->whereUuid('portfolio');
            Route::get('portfolios/{portfolio}/export', [CertificatePortfolioController::class, 'exportPdf'])->whereUuid('portfolio');
            Route::get('portfolios/{portfolio}/share-links', [CertificatePortfolioController::class, 'shareLinks'])->whereUuid('portfolio');
        });

        // Phase 4: Blockchain Certificate Verification (optional premium)
        Route::prefix('blockchain')->group(function () {
            Route::get('meta', [CertificateBlockchainController::class, 'meta']);
            Route::get('settings', [CertificateBlockchainController::class, 'settingsShow']);
            Route::post('settings', [CertificateBlockchainController::class, 'settingsUpdate']);
            Route::get('records', [CertificateBlockchainController::class, 'records']);
            Route::get('records/{record}', [CertificateBlockchainController::class, 'recordShow'])->whereUuid('record');
            Route::get('records/{record}/verify', [CertificateBlockchainController::class, 'recordVerify'])->whereUuid('record');
            Route::get('records/{record}/proof', [CertificateBlockchainController::class, 'recordProof'])->whereUuid('record');
            Route::post('issuances/{issuance}/anchor', [CertificateBlockchainController::class, 'anchor'])->whereUuid('issuance');
        });

        // Phase 4: External System Integration
        Route::prefix('integrations')->group(function () {
            Route::get('meta', [CertificateIntegrationController::class, 'meta']);
            Route::get('settings', [CertificateIntegrationController::class, 'settingsIndex']);
            Route::get('settings/{type}', [CertificateIntegrationController::class, 'settingsShow']);
            Route::post('settings/{type}', [CertificateIntegrationController::class, 'settingsUpdate']);
            Route::get('submissions', [CertificateIntegrationController::class, 'submissionsIndex']);
            Route::post('submissions', [CertificateIntegrationController::class, 'submit']);
            Route::get('submissions/{submission}', [CertificateIntegrationController::class, 'submissionShow'])->whereUuid('submission');
            Route::post('submissions/{submission}/retry', [CertificateIntegrationController::class, 'retry'])->whereUuid('submission');
            Route::post('professional-body/verify', [CertificateIntegrationController::class, 'professionalBodyVerify']);
            Route::post('hr-system/validate', [CertificateIntegrationController::class, 'validateHrCertificate']);
        });
    });

    // Module 19 Phase 1: Alumni Management (Alumni Database)
    Route::prefix('alumni')->group(function () {
        Route::get('meta', [AlumniController::class, 'meta']);

        // Registration / graduation
        Route::prefix('registration')->group(function () {
            Route::get('meta', [AlumniRegistrationController::class, 'meta']);
            Route::get('eligible-students', [AlumniRegistrationController::class, 'eligibleStudents']);
            Route::post('graduate', [AlumniRegistrationController::class, 'graduate']);
            Route::post('student/{student}', [AlumniRegistrationController::class, 'registerFromStudent']);
        });

        // Batches
        Route::prefix('batches')->group(function () {
            Route::get('meta', [AlumniBatchController::class, 'meta']);
            Route::get('/', [AlumniBatchController::class, 'index']);
            Route::post('/', [AlumniBatchController::class, 'store']);
            Route::get('{batch}', [AlumniBatchController::class, 'show'])->whereUuid('batch');
            Route::post('{batch}/update', [AlumniBatchController::class, 'update'])->whereUuid('batch');
            Route::get('{batch}/members', [AlumniBatchController::class, 'members'])->whereUuid('batch');
            Route::get('{batch}/stats', [AlumniBatchController::class, 'stats'])->whereUuid('batch');
            Route::post('{batch}/representative', [AlumniBatchController::class, 'assignRepresentative'])->whereUuid('batch');
            Route::get('{batch}/communications', [AlumniBatchController::class, 'communications'])->whereUuid('batch');
            Route::post('{batch}/communications', [AlumniBatchController::class, 'sendCommunication'])->whereUuid('batch');
            Route::get('{batch}/communications/{communication}/print', [AlumniBatchController::class, 'communicationPrint'])->whereUuid(['batch', 'communication']);
        });

        // Mass Update Request (Letter / Email Campaign)
        Route::prefix('campaigns')->group(function () {
            Route::get('meta', [AlumniCampaignController::class, 'meta']);
            Route::get('/', [AlumniCampaignController::class, 'index']);
            Route::post('/', [AlumniCampaignController::class, 'store']);
            Route::get('{campaign}', [AlumniCampaignController::class, 'show'])->whereUuid('campaign');
            Route::post('{campaign}/update', [AlumniCampaignController::class, 'update'])->whereUuid('campaign');
            Route::post('{campaign}/send', [AlumniCampaignController::class, 'send'])->whereUuid('campaign');
            Route::post('{campaign}/cancel', [AlumniCampaignController::class, 'cancel'])->whereUuid('campaign');
            Route::get('{campaign}/recipients', [AlumniCampaignController::class, 'recipients'])->whereUuid('campaign');
            Route::get('{campaign}/letter-print', [AlumniCampaignController::class, 'letterPrint'])->whereUuid('campaign');
        });

        // Annual Verification Campaigns
        Route::prefix('verification-campaigns')->group(function () {
            Route::get('meta', [AlumniContactController::class, 'annualCampaignMeta']);
            Route::get('/', [AlumniContactController::class, 'annualCampaignIndex']);
            Route::post('/', [AlumniContactController::class, 'annualCampaignStore']);
            Route::get('{campaign}', [AlumniContactController::class, 'annualCampaignShow'])->whereUuid('campaign');
            Route::post('{campaign}/update', [AlumniContactController::class, 'annualCampaignUpdate'])->whereUuid('campaign');
            Route::post('{campaign}/start', [AlumniContactController::class, 'annualCampaignStart'])->whereUuid('campaign');
            Route::post('{campaign}/send', [AlumniContactController::class, 'annualCampaignSend'])->whereUuid('campaign');
            Route::post('{campaign}/complete', [AlumniContactController::class, 'annualCampaignComplete'])->whereUuid('campaign');
            Route::post('{campaign}/cancel', [AlumniContactController::class, 'annualCampaignCancel'])->whereUuid('campaign');
        });

        // Module 19 Phase 2: Alumni Portal
        Route::prefix('portal')->group(function () {
            Route::get('dashboard', [AlumniPortalController::class, 'dashboard']);
            Route::get('news/meta', [AlumniPortalController::class, 'newsMeta']);
            Route::get('news', [AlumniPortalController::class, 'newsIndex']);
            Route::get('news/{news}', [AlumniPortalController::class, 'newsShow'])->whereUuid('news');
            Route::get('notifications/summary', [AlumniPortalController::class, 'notificationSummary']);
            Route::post('notifications/read-all', [AlumniPortalController::class, 'readAllNotifications']);
            Route::get('notifications', [AlumniPortalController::class, 'notifications']);
            Route::post('notifications/{notification}/read', [AlumniPortalController::class, 'readNotification'])->whereUuid('notification');

            // Portal account & security
            Route::prefix('account')->group(function () {
                Route::get('/', [AlumniPortalAccountController::class, 'account']);
                Route::post('password/change', [AlumniPortalAccountController::class, 'changePassword']);
                Route::post('two-factor/enable', [AlumniPortalAccountController::class, 'enableTwoFactor']);
                Route::post('two-factor/disable', [AlumniPortalAccountController::class, 'disableTwoFactor']);
                Route::get('login-history', [AlumniPortalAccountController::class, 'loginHistory']);
                Route::get('security', [AlumniPortalAccountController::class, 'securityOverview']);
                Route::post('deactivate', [AlumniPortalAccountController::class, 'deactivate']);
                Route::post('delete-request', [AlumniPortalAccountController::class, 'requestDeletion']);
                Route::get('data-export', [AlumniPortalAccountController::class, 'dataExport']);
                Route::post('logout', [AlumniPortalAccountController::class, 'logout']);
            });

            // Portal profile update & privacy
            Route::prefix('profile')->group(function () {
                Route::get('meta', [AlumniPortalProfileController::class, 'meta']);
                Route::get('/', [AlumniPortalProfileController::class, 'profile']);
                Route::post('personal', [AlumniPortalProfileController::class, 'updatePersonal']);
                Route::post('photo', [AlumniPortalProfileController::class, 'updatePhoto']);
                Route::post('bio', [AlumniPortalProfileController::class, 'updateBio']);
                Route::post('dob/verification-request', [AlumniPortalProfileController::class, 'requestDobVerification']);
                Route::post('dob/verify', [AlumniPortalProfileController::class, 'verifyDob']);
                Route::post('contact', [AlumniPortalProfileController::class, 'updateContact']);
                Route::post('professional', [AlumniPortalProfileController::class, 'updateProfessional']);
                Route::post('skills', [AlumniPortalProfileController::class, 'updateSkills']);
                Route::get('career', [AlumniPortalProfileController::class, 'careerIndex']);
                Route::post('career', [AlumniPortalProfileController::class, 'careerStore']);
                Route::post('career/{career}/update', [AlumniPortalProfileController::class, 'careerUpdate'])->whereUuid('career');
                Route::post('career/{career}/delete', [AlumniPortalProfileController::class, 'careerDelete'])->whereUuid('career');
                Route::get('education', [AlumniPortalProfileController::class, 'educationIndex']);
                Route::post('education', [AlumniPortalProfileController::class, 'educationStore']);
                Route::post('education/{education}/update', [AlumniPortalProfileController::class, 'educationUpdate'])->whereUuid('education');
                Route::post('education/{education}/delete', [AlumniPortalProfileController::class, 'educationDelete'])->whereUuid('education');
                Route::post('location', [AlumniPortalProfileController::class, 'updateLocation']);
                Route::get('privacy', [AlumniPortalProfileController::class, 'privacySettings']);
                Route::post('privacy', [AlumniPortalProfileController::class, 'updatePrivacy']);
            });

            // Network directory
            Route::prefix('directory')->group(function () {
                Route::get('meta', [AlumniPortalDirectoryController::class, 'meta']);
                Route::get('/', [AlumniPortalDirectoryController::class, 'index']);
                Route::get('{alumni}', [AlumniPortalDirectoryController::class, 'show'])->whereUuid('alumni');
                Route::get('{alumni}/connection-status', [AlumniPortalDirectoryController::class, 'connectionStatus'])->whereUuid('alumni');
                Route::get('{alumni}/mutual-connections', [AlumniPortalDirectoryController::class, 'mutual'])->whereUuid('alumni');
            });

            // Connections
            Route::prefix('connections')->group(function () {
                Route::get('meta', [AlumniPortalDirectoryController::class, 'connectionMeta']);
                Route::get('pending/received', [AlumniPortalDirectoryController::class, 'pendingReceived']);
                Route::get('pending/sent', [AlumniPortalDirectoryController::class, 'pendingSent']);
                Route::get('/', [AlumniPortalDirectoryController::class, 'connections']);
                Route::post('request', [AlumniPortalDirectoryController::class, 'connect']);
                Route::post('{connection}/accept', [AlumniPortalDirectoryController::class, 'accept'])->whereUuid('connection');
                Route::post('{connection}/ignore', [AlumniPortalDirectoryController::class, 'ignore'])->whereUuid('connection');
                Route::post('{connection}/cancel', [AlumniPortalDirectoryController::class, 'cancel'])->whereUuid('connection');
                Route::post('{connection}/remove', [AlumniPortalDirectoryController::class, 'remove'])->whereUuid('connection');
            });

            // Messaging
            Route::prefix('messages')->group(function () {
                Route::get('meta', [AlumniPortalMessageController::class, 'meta']);
                Route::get('unread', [AlumniPortalMessageController::class, 'unread']);
                Route::get('threads', [AlumniPortalMessageController::class, 'index']);
                Route::post('threads/direct', [AlumniPortalMessageController::class, 'startDirect']);
                Route::post('threads/batch', [AlumniPortalMessageController::class, 'startBatch']);
                Route::get('threads/{thread}', [AlumniPortalMessageController::class, 'show'])->whereUuid('thread');
                Route::post('threads/{thread}/send', [AlumniPortalMessageController::class, 'sendMessage'])->whereUuid('thread');
                Route::post('threads/{thread}/read', [AlumniPortalMessageController::class, 'markRead'])->whereUuid('thread');
                Route::post('threads/{thread}/accept', [AlumniPortalMessageController::class, 'acceptRequest'])->whereUuid('thread');
                Route::post('threads/{thread}/decline', [AlumniPortalMessageController::class, 'declineRequest'])->whereUuid('thread');
            });

            // Event invitations & RSVP
            Route::prefix('events')->group(function () {
                Route::get('/', [AlumniPortalEventController::class, 'index']);
                Route::get('{event}', [AlumniPortalEventController::class, 'show'])->whereUuid('event');
                Route::post('{event}/rsvp', [AlumniPortalEventController::class, 'rsvp'])->whereUuid('event');
            });

            // Profile badges
            Route::prefix('badges')->group(function () {
                Route::get('meta', [AlumniPortalBadgeController::class, 'meta']);
                Route::get('/', [AlumniPortalBadgeController::class, 'index']);
                Route::post('{badge}/share', [AlumniPortalBadgeController::class, 'share'])->whereUuid('badge');
            });

            // Module 19 Phase 3: Alumni Donations
            Route::prefix('donations')->group(function () {
                Route::get('meta', [AlumniPortalDonationController::class, 'meta']);
                Route::get('dashboard', [AlumniPortalDonationController::class, 'dashboard']);
                Route::post('donate', [AlumniPortalDonationController::class, 'donate']);
                Route::get('campaigns/featured', [AlumniPortalDonationController::class, 'featuredCampaigns']);
                Route::get('campaigns/recurring', [AlumniPortalDonationController::class, 'recurringCampaigns']);
                Route::get('campaigns', [AlumniPortalDonationController::class, 'campaignsIndex']);
                Route::get('campaigns/{campaign}/updates', [AlumniPortalDonationController::class, 'campaignUpdates']);
                Route::get('campaigns/{campaign}/share-links', [AlumniPortalDonationController::class, 'campaignShareLinks']);
                Route::post('campaigns/{campaign}/share', [AlumniPortalDonationController::class, 'campaignShare']);
                Route::get('campaigns/{campaign}/donors', [AlumniPortalDonationController::class, 'campaignDonors']);
                Route::post('campaigns/{campaign}/donate', [AlumniPortalDonationController::class, 'campaignDonate']);
                Route::get('campaigns/{campaign}', [AlumniPortalDonationController::class, 'campaignShow']);
                Route::get('recurring', [AlumniPortalDonationController::class, 'recurringIndex']);
                Route::post('recurring/{recurring}/cancel', [AlumniPortalDonationController::class, 'recurringCancel'])->whereUuid('recurring');
                Route::get('receipts/download-all', [AlumniPortalDonationController::class, 'receiptsDownloadAll']);
                Route::get('receipts', [AlumniPortalDonationController::class, 'receiptsIndex']);
                Route::get('receipts/{receipt}', [AlumniPortalDonationController::class, 'receiptsShow'])->whereUuid('receipt');
                Route::get('receipts/{receipt}/print', [AlumniPortalDonationController::class, 'receiptsPrint'])->whereUuid('receipt');
                Route::post('receipts/{receipt}/duplicate-request', [AlumniPortalDonationController::class, 'receiptsRequestDuplicate'])->whereUuid('receipt');
                Route::get('duplicate-receipt-requests', [AlumniPortalDonationController::class, 'duplicateRequestsIndex']);
                Route::get('tax-certificates', [AlumniPortalDonationController::class, 'taxCertificatesIndex']);
                Route::get('tax-certificates/{certificate}', [AlumniPortalDonationController::class, 'taxCertificatesShow'])->whereUuid('certificate');
                Route::get('tax-certificates/{certificate}/print', [AlumniPortalDonationController::class, 'taxCertificatesPrint'])->whereUuid('certificate');
                Route::get('fund-reports', [AlumniPortalDonationController::class, 'fundReportsIndex']);
                Route::get('fund-reports/{report}', [AlumniPortalDonationController::class, 'fundReportsShow'])->whereUuid('report');
                Route::get('/', [AlumniPortalDonationController::class, 'donationsIndex']);
                Route::get('{donation}', [AlumniPortalDonationController::class, 'donationsShow'])->whereUuid('donation');
            });

            // Module 19 Phase 4: Alumni Engagement (Portal)
            Route::prefix('newsletters')->group(function () {
                Route::get('meta', [AlumniPortalNewsletterController::class, 'meta']);
                Route::post('unsubscribe', [AlumniPortalNewsletterController::class, 'unsubscribe']);
                Route::get('preferences', [AlumniPortalNewsletterController::class, 'preferences']);
                Route::post('preferences', [AlumniPortalNewsletterController::class, 'updatePreferences']);
                Route::get('/', [AlumniPortalNewsletterController::class, 'archive']);
                Route::get('{newsletter}', [AlumniPortalNewsletterController::class, 'show']);
                Route::post('{newsletter}/track-open', [AlumniPortalNewsletterController::class, 'trackOpen']);
                Route::post('{newsletter}/track-click', [AlumniPortalNewsletterController::class, 'trackClick']);
                Route::get('{newsletter}/share-links', [AlumniPortalNewsletterController::class, 'shareLinks']);
                Route::post('{newsletter}/share', [AlumniPortalNewsletterController::class, 'share']);
            });
            Route::prefix('reunions')->group(function () {
                Route::get('meta', [AlumniPortalReunionController::class, 'meta']);
                Route::post('registrations/{registration}/cancel', [AlumniPortalReunionController::class, 'cancelRegistration'])->whereUuid('registration');
                Route::get('/', [AlumniPortalReunionController::class, 'index']);
                Route::get('{reunion}', [AlumniPortalReunionController::class, 'show']);
                Route::post('{reunion}/register', [AlumniPortalReunionController::class, 'register']);
                Route::get('{reunion}/my-registration', [AlumniPortalReunionController::class, 'myRegistration']);
                Route::get('{reunion}/photos', [AlumniPortalReunionController::class, 'photos']);
                Route::post('{reunion}/photos', [AlumniPortalReunionController::class, 'uploadPhoto']);
                Route::get('{reunion}/memories', [AlumniPortalReunionController::class, 'memories']);
                Route::post('{reunion}/memories', [AlumniPortalReunionController::class, 'addMemory']);
            });
            Route::prefix('coordinator/batches')->group(function () {
                Route::get('/', [AlumniPortalReunionController::class, 'coordinatorBatches']);
                Route::get('{batch}/dashboard', [AlumniPortalReunionController::class, 'coordinatorDashboard'])->whereUuid('batch');
                Route::get('{batch}/members', [AlumniPortalReunionController::class, 'coordinatorMembers'])->whereUuid('batch');
                Route::get('{batch}/communications', [AlumniPortalReunionController::class, 'coordinatorCommunications'])->whereUuid('batch');
                Route::post('{batch}/communications', [AlumniPortalReunionController::class, 'coordinatorSendCommunication'])->whereUuid('batch');
                Route::get('{batch}/news', [AlumniPortalReunionController::class, 'coordinatorBatchNews'])->whereUuid('batch');
                Route::post('{batch}/news', [AlumniPortalReunionController::class, 'coordinatorCreateBatchNews'])->whereUuid('batch');
                Route::get('{batch}/reunions', [AlumniPortalReunionController::class, 'coordinatorReunions'])->whereUuid('batch');
                Route::post('{batch}/reunions', [AlumniPortalReunionController::class, 'coordinatorOrganizeReunion'])->whereUuid('batch');
            });
            Route::prefix('mentorship')->group(function () {
                Route::get('meta', [AlumniPortalMentorshipController::class, 'meta']);
                Route::get('programs', [AlumniPortalMentorshipController::class, 'programs']);
                Route::get('programs/{program}', [AlumniPortalMentorshipController::class, 'programShow'])->whereUuid('program');
                Route::get('mentor-profile', [AlumniPortalMentorshipController::class, 'mentorProfile']);
                Route::post('mentor-apply', [AlumniPortalMentorshipController::class, 'mentorApply']);
                Route::get('mentors', [AlumniPortalMentorshipController::class, 'mentors']);
                Route::get('mentors/{mentor}', [AlumniPortalMentorshipController::class, 'mentorShow'])->whereUuid('mentor');
                Route::get('applications', [AlumniPortalMentorshipController::class, 'applications']);
                Route::post('applications', [AlumniPortalMentorshipController::class, 'submitApplication']);
                Route::get('applications/{application}', [AlumniPortalMentorshipController::class, 'applicationShow'])->whereUuid('application');
                Route::get('applications/{application}/suggestions', [AlumniPortalMentorshipController::class, 'suggestions'])->whereUuid('application');
                Route::post('applications/{application}/select-mentor', [AlumniPortalMentorshipController::class, 'selectMentor'])->whereUuid('application');
                Route::get('mentorships', [AlumniPortalMentorshipController::class, 'mentorships']);
                Route::get('mentorships/{mentorship}', [AlumniPortalMentorshipController::class, 'mentorshipShow'])->whereUuid('mentorship');
                Route::post('mentorships/{mentorship}/approve', [AlumniPortalMentorshipController::class, 'approveMentorship'])->whereUuid('mentorship');
                Route::post('mentorships/{mentorship}/decline', [AlumniPortalMentorshipController::class, 'declineMentorship'])->whereUuid('mentorship');
                Route::post('mentorships/{mentorship}/sessions', [AlumniPortalMentorshipController::class, 'logSession'])->whereUuid('mentorship');
                Route::post('mentorships/{mentorship}/sessions/{session}/complete', [AlumniPortalMentorshipController::class, 'completeSession'])->whereUuid(['mentorship', 'session']);
                Route::post('mentorships/{mentorship}/complete', [AlumniPortalMentorshipController::class, 'completeMentorship'])->whereUuid('mentorship');
                Route::post('sessions/{session}/feedback', [AlumniPortalMentorshipController::class, 'sessionFeedback'])->whereUuid('session');
                Route::post('mentorships/{mentorship}/rate', [AlumniPortalMentorshipController::class, 'rateMentorship'])->whereUuid('mentorship');
            });
            Route::prefix('stories')->group(function () {
                Route::get('meta', [AlumniPortalStoryController::class, 'meta']);
                Route::post('comments/{comment}/delete', [AlumniPortalStoryController::class, 'deleteComment'])->whereUuid('comment');
                Route::get('/', [AlumniPortalStoryController::class, 'index']);
                Route::post('/', [AlumniPortalStoryController::class, 'store']);
                Route::get('{story}', [AlumniPortalStoryController::class, 'show']);
                Route::post('{story}/update', [AlumniPortalStoryController::class, 'update'])->whereUuid('story');
                Route::post('{story}/react', [AlumniPortalStoryController::class, 'react']);
                Route::get('{story}/comments', [AlumniPortalStoryController::class, 'comments']);
                Route::post('{story}/comments', [AlumniPortalStoryController::class, 'comment']);
                Route::get('{story}/share-links', [AlumniPortalStoryController::class, 'shareLinks']);
                Route::post('{story}/share', [AlumniPortalStoryController::class, 'share']);
                Route::post('{story}/connect', [AlumniPortalStoryController::class, 'connect']);
            });
        });

        // Module 19 Phase 2: Alumni Portal Administration
        Route::prefix('portal-admin')->group(function () {
            Route::prefix('accounts')->group(function () {
                Route::get('meta', [AlumniPortalAdminController::class, 'accountsMeta']);
                Route::get('/', [AlumniPortalAdminController::class, 'accounts']);
                Route::get('{account}', [AlumniPortalAdminController::class, 'accountShow'])->whereUuid('account');
                Route::post('{account}/resend-activation', [AlumniPortalAdminController::class, 'resendActivation'])->whereUuid('account');
            });
            Route::prefix('deletion-requests')->group(function () {
                Route::get('/', [AlumniPortalAdminController::class, 'deletionRequests']);
                Route::post('{account}/review', [AlumniPortalAdminController::class, 'reviewDeletion'])->whereUuid('account');
            });
            Route::prefix('news')->group(function () {
                Route::get('meta', [AlumniPortalAdminController::class, 'newsMeta']);
                Route::get('/', [AlumniPortalAdminController::class, 'newsIndex']);
                Route::post('/', [AlumniPortalAdminController::class, 'newsStore']);
                Route::get('{news}', [AlumniPortalAdminController::class, 'newsShow'])->whereUuid('news');
                Route::post('{news}/update', [AlumniPortalAdminController::class, 'newsUpdate'])->whereUuid('news');
                Route::post('{news}/delete', [AlumniPortalAdminController::class, 'newsDelete'])->whereUuid('news');
            });
            Route::prefix('badges')->group(function () {
                Route::get('meta', [AlumniPortalAdminController::class, 'badgesMeta']);
                Route::get('/', [AlumniPortalAdminController::class, 'badgeIndex']);
                Route::post('award/{alumni}', [AlumniPortalAdminController::class, 'badgeAward'])->whereUuid('alumni');
                Route::post('{badge}/revoke', [AlumniPortalAdminController::class, 'badgeRevoke'])->whereUuid('badge');
            });
            Route::prefix('events')->group(function () {
                Route::get('meta', [AlumniPortalEventAdminController::class, 'meta']);
                Route::get('/', [AlumniPortalEventAdminController::class, 'index']);
                Route::post('/', [AlumniPortalEventAdminController::class, 'store']);
                Route::get('{event}', [AlumniPortalEventAdminController::class, 'show'])->whereUuid('event');
                Route::post('{event}/update', [AlumniPortalEventAdminController::class, 'update'])->whereUuid('event');
                Route::post('{event}/send-invitations', [AlumniPortalEventAdminController::class, 'sendInvitations'])->whereUuid('event');
                Route::post('{event}/send-reminders', [AlumniPortalEventAdminController::class, 'sendReminders'])->whereUuid('event');
                Route::post('{event}/complete', [AlumniPortalEventAdminController::class, 'complete'])->whereUuid('event');
                Route::post('{event}/cancel', [AlumniPortalEventAdminController::class, 'cancel'])->whereUuid('event');
                Route::get('{event}/invitees', [AlumniPortalEventAdminController::class, 'invitees'])->whereUuid('event');
            });

            // Module 19 Phase 3: Alumni Donation Administration
            Route::prefix('donations')->group(function () {
                Route::get('meta', [AlumniDonationAdminController::class, 'meta']);
                Route::get('campaigns/meta', [AlumniDonationAdminController::class, 'campaignsMeta']);
                Route::get('campaigns', [AlumniDonationAdminController::class, 'campaignsIndex']);
                Route::post('campaigns', [AlumniDonationAdminController::class, 'campaignsStore']);
                Route::get('campaigns/{campaign}', [AlumniDonationAdminController::class, 'campaignsShow'])->whereUuid('campaign');
                Route::post('campaigns/{campaign}/update', [AlumniDonationAdminController::class, 'campaignsUpdate'])->whereUuid('campaign');
                Route::get('campaigns/{campaign}/updates', [AlumniDonationAdminController::class, 'campaignUpdatesIndex'])->whereUuid('campaign');
                Route::post('campaigns/{campaign}/updates', [AlumniDonationAdminController::class, 'campaignUpdatesStore'])->whereUuid('campaign');
                Route::post('campaigns/{campaign}/updates/{update}/delete', [AlumniDonationAdminController::class, 'campaignUpdatesDelete'])->whereUuid(['campaign', 'update']);
                Route::get('campaigns/{campaign}/share-links', [AlumniDonationAdminController::class, 'campaignShareLinks'])->whereUuid('campaign');
                Route::post('campaigns/{campaign}/share', [AlumniDonationAdminController::class, 'campaignShare'])->whereUuid('campaign');
                Route::get('campaigns/{campaign}/progress', [AlumniDonationAdminController::class, 'campaignProgress'])->whereUuid('campaign');
                Route::post('campaigns/{campaign}/milestones/process', [AlumniDonationAdminController::class, 'campaignMilestonesProcess'])->whereUuid('campaign');
                Route::get('campaigns/{campaign}/donors', [AlumniDonationAdminController::class, 'campaignDonors'])->whereUuid('campaign');
                Route::get('donations/meta', [AlumniDonationAdminController::class, 'donationsMeta']);
                Route::get('recurring', [AlumniDonationAdminController::class, 'recurringIndex']);
                Route::post('recurring/{recurring}/cancel', [AlumniDonationAdminController::class, 'recurringCancel'])->whereUuid('recurring');
                Route::get('receipts', [AlumniDonationAdminController::class, 'receiptsIndex']);
                Route::get('receipts/{receipt}', [AlumniDonationAdminController::class, 'receiptsShow'])->whereUuid('receipt');
                Route::get('receipts/{receipt}/print', [AlumniDonationAdminController::class, 'receiptsPrint'])->whereUuid('receipt');
                Route::post('receipts/{receipt}/duplicate-request', [AlumniDonationAdminController::class, 'receiptsRequestDuplicate'])->whereUuid('receipt');
                Route::get('duplicate-receipt-requests', [AlumniDonationAdminController::class, 'duplicateRequestsIndex']);
                Route::post('duplicate-receipt-requests/{duplicateRequest}/process', [AlumniDonationAdminController::class, 'duplicateRequestsProcess'])->whereUuid('duplicateRequest');
                Route::get('tax-certificates', [AlumniDonationAdminController::class, 'taxCertificatesIndex']);
                Route::post('tax-certificates/annual', [AlumniDonationAdminController::class, 'taxCertificatesAnnualStore']);
                Route::get('tax-certificates/{certificate}', [AlumniDonationAdminController::class, 'taxCertificatesShow'])->whereUuid('certificate');
                Route::get('tax-certificates/{certificate}/print', [AlumniDonationAdminController::class, 'taxCertificatesPrint'])->whereUuid('certificate');
                Route::get('fund-usages', [AlumniDonationAdminController::class, 'fundUsagesIndex']);
                Route::post('fund-usages', [AlumniDonationAdminController::class, 'fundUsagesStore']);
                Route::get('fund-reports', [AlumniDonationAdminController::class, 'fundReportsIndex']);
                Route::post('fund-reports', [AlumniDonationAdminController::class, 'fundReportsStore']);
                Route::get('fund-reports/{report}', [AlumniDonationAdminController::class, 'fundReportsShow'])->whereUuid('report');
                Route::post('fund-reports/{report}/publish', [AlumniDonationAdminController::class, 'fundReportsPublish'])->whereUuid('report');
                Route::get('fund-reports/{report}/print', [AlumniDonationAdminController::class, 'fundReportsPrint'])->whereUuid('report');
                Route::get('auditor-access', [AlumniDonationAdminController::class, 'auditorAccessIndex']);
                Route::post('auditor-access', [AlumniDonationAdminController::class, 'auditorAccessStore']);
                Route::get('auditor-access/{access}', [AlumniDonationAdminController::class, 'auditorAccessShow'])->whereUuid('access');
                Route::post('auditor-access/{access}/revoke', [AlumniDonationAdminController::class, 'auditorAccessRevoke'])->whereUuid('access');
                Route::get('audit-trail', [AlumniDonationAdminController::class, 'auditTrail']);
                Route::get('/', [AlumniDonationAdminController::class, 'donationsIndex']);
                Route::post('/', [AlumniDonationAdminController::class, 'donationsStore']);
                Route::get('{donation}', [AlumniDonationAdminController::class, 'donationsShow'])->whereUuid('donation');
                Route::post('{donation}/confirm', [AlumniDonationAdminController::class, 'donationsConfirm'])->whereUuid('donation');
                Route::post('{donation}/cancel', [AlumniDonationAdminController::class, 'donationsCancel'])->whereUuid('donation');
                Route::post('{donation}/retry-accounting', [AlumniDonationAdminController::class, 'donationsRetryAccounting'])->whereUuid('donation');
                Route::post('{donation}/tax-certificate', [AlumniDonationAdminController::class, 'donationsGenerateTaxCertificate'])->whereUuid('donation');
            });

            // Module 19 Phase 4: Alumni Engagement Administration
            Route::prefix('engagement')->group(function () {
                Route::prefix('newsletters')->group(function () {
                    Route::get('meta', [AlumniNewsletterAdminController::class, 'meta']);
                    Route::get('analytics/overview', [AlumniNewsletterAdminController::class, 'analyticsOverview']);
                    Route::get('subscriptions', [AlumniNewsletterAdminController::class, 'subscriptions']);
                    Route::get('/', [AlumniNewsletterAdminController::class, 'index']);
                    Route::post('/', [AlumniNewsletterAdminController::class, 'store']);
                    Route::get('{newsletter}', [AlumniNewsletterAdminController::class, 'show'])->whereUuid('newsletter');
                    Route::post('{newsletter}/update', [AlumniNewsletterAdminController::class, 'update'])->whereUuid('newsletter');
                    Route::post('{newsletter}/delete', [AlumniNewsletterAdminController::class, 'delete'])->whereUuid('newsletter');
                    Route::get('{newsletter}/articles', [AlumniNewsletterAdminController::class, 'articles'])->whereUuid('newsletter');
                    Route::post('{newsletter}/articles', [AlumniNewsletterAdminController::class, 'storeArticle'])->whereUuid('newsletter');
                    Route::post('{newsletter}/articles/{article}/update', [AlumniNewsletterAdminController::class, 'updateArticle'])->whereUuid(['newsletter', 'article']);
                    Route::post('{newsletter}/articles/{article}/delete', [AlumniNewsletterAdminController::class, 'deleteArticle'])->whereUuid(['newsletter', 'article']);
                    Route::post('{newsletter}/send', [AlumniNewsletterAdminController::class, 'send'])->whereUuid('newsletter');
                    Route::get('{newsletter}/recipients', [AlumniNewsletterAdminController::class, 'recipients'])->whereUuid('newsletter');
                    Route::get('{newsletter}/analytics', [AlumniNewsletterAdminController::class, 'newsletterAnalytics'])->whereUuid('newsletter');
                    Route::get('{newsletter}/share-links', [AlumniNewsletterAdminController::class, 'shareLinks'])->whereUuid('newsletter');
                    Route::post('{newsletter}/share', [AlumniNewsletterAdminController::class, 'share'])->whereUuid('newsletter');
                });
                Route::prefix('reunions')->group(function () {
                    Route::get('meta', [AlumniReunionAdminController::class, 'meta']);
                    Route::get('batch-news', [AlumniReunionAdminController::class, 'batchNewsIndex']);
                    Route::post('batch-news', [AlumniReunionAdminController::class, 'createBatchNews']);
                    Route::get('coordinators', [AlumniReunionAdminController::class, 'coordinators']);
                    Route::post('coordinators', [AlumniReunionAdminController::class, 'assignCoordinator']);
                    Route::post('coordinators/{coordinator}/status', [AlumniReunionAdminController::class, 'updateCoordinatorStatus'])->whereUuid('coordinator');
                    Route::post('registrations/{registration}/fee', [AlumniReunionAdminController::class, 'updateFee'])->whereUuid('registration');
                    Route::post('photos/{photo}/approve', [AlumniReunionAdminController::class, 'approvePhoto'])->whereUuid('photo');
                    Route::post('photos/{photo}/delete', [AlumniReunionAdminController::class, 'deletePhoto'])->whereUuid('photo');
                    Route::post('memories/{memory}/approve', [AlumniReunionAdminController::class, 'approveMemory'])->whereUuid('memory');
                    Route::post('memories/{memory}/delete', [AlumniReunionAdminController::class, 'deleteMemory'])->whereUuid('memory');
                    Route::get('/', [AlumniReunionAdminController::class, 'index']);
                    Route::post('/', [AlumniReunionAdminController::class, 'store']);
                    Route::get('{reunion}', [AlumniReunionAdminController::class, 'show'])->whereUuid('reunion');
                    Route::post('{reunion}/update', [AlumniReunionAdminController::class, 'update'])->whereUuid('reunion');
                    Route::post('{reunion}/delete', [AlumniReunionAdminController::class, 'delete'])->whereUuid('reunion');
                    Route::post('{reunion}/status', [AlumniReunionAdminController::class, 'updateStatus'])->whereUuid('reunion');
                    Route::post('{reunion}/link-event', [AlumniReunionAdminController::class, 'linkEvent'])->whereUuid('reunion');
                    Route::get('{reunion}/registrations', [AlumniReunionAdminController::class, 'registrations'])->whereUuid('reunion');
                    Route::get('{reunion}/photos', [AlumniReunionAdminController::class, 'photos'])->whereUuid('reunion');
                    Route::get('{reunion}/memories', [AlumniReunionAdminController::class, 'memories'])->whereUuid('reunion');
                });
                Route::prefix('mentorship')->group(function () {
                    Route::get('meta', [AlumniMentorshipAdminController::class, 'meta']);
                    Route::get('dashboard', [AlumniMentorshipAdminController::class, 'dashboard']);
                    Route::get('analytics', [AlumniMentorshipAdminController::class, 'analytics']);
                    Route::get('programs', [AlumniMentorshipAdminController::class, 'programsIndex']);
                    Route::post('programs', [AlumniMentorshipAdminController::class, 'programsStore']);
                    Route::get('programs/{program}', [AlumniMentorshipAdminController::class, 'programsShow'])->whereUuid('program');
                    Route::post('programs/{program}/update', [AlumniMentorshipAdminController::class, 'programsUpdate'])->whereUuid('program');
                    Route::post('programs/{program}/delete', [AlumniMentorshipAdminController::class, 'programsDelete'])->whereUuid('program');
                    Route::get('mentors', [AlumniMentorshipAdminController::class, 'mentorsIndex']);
                    Route::get('mentors/{mentor}', [AlumniMentorshipAdminController::class, 'mentorShow'])->whereUuid('mentor');
                    Route::post('mentors/{mentor}/approve', [AlumniMentorshipAdminController::class, 'approveMentor'])->whereUuid('mentor');
                    Route::post('mentors/{mentor}/reject', [AlumniMentorshipAdminController::class, 'rejectMentor'])->whereUuid('mentor');
                    Route::get('applications', [AlumniMentorshipAdminController::class, 'applicationsIndex']);
                    Route::get('applications/{application}', [AlumniMentorshipAdminController::class, 'applicationShow'])->whereUuid('application');
                    Route::get('applications/{application}/suggestions', [AlumniMentorshipAdminController::class, 'suggestions'])->whereUuid('application');
                    Route::get('mentorships', [AlumniMentorshipAdminController::class, 'mentorshipsIndex']);
                    Route::get('mentorships/{mentorship}', [AlumniMentorshipAdminController::class, 'mentorshipShow'])->whereUuid('mentorship');
                    Route::post('mentorships/{mentorship}/approve', [AlumniMentorshipAdminController::class, 'approveMentorship'])->whereUuid('mentorship');
                    Route::post('mentorships/{mentorship}/decline', [AlumniMentorshipAdminController::class, 'declineMentorship'])->whereUuid('mentorship');
                    Route::post('mentorships/{mentorship}/sessions', [AlumniMentorshipAdminController::class, 'logSession'])->whereUuid('mentorship');
                    Route::post('mentorships/{mentorship}/sessions/{session}/complete', [AlumniMentorshipAdminController::class, 'completeSession'])->whereUuid(['mentorship', 'session']);
                    Route::post('mentorships/{mentorship}/complete', [AlumniMentorshipAdminController::class, 'completeMentorship'])->whereUuid('mentorship');
                });
                Route::prefix('stories')->group(function () {
                    Route::get('meta', [AlumniStoryAdminController::class, 'meta']);
                    Route::post('comments/{comment}/delete', [AlumniStoryAdminController::class, 'deleteComment'])->whereUuid('comment');
                    Route::get('/', [AlumniStoryAdminController::class, 'index']);
                    Route::post('/', [AlumniStoryAdminController::class, 'store']);
                    Route::get('{story}', [AlumniStoryAdminController::class, 'show'])->whereUuid('story');
                    Route::post('{story}/update', [AlumniStoryAdminController::class, 'update'])->whereUuid('story');
                    Route::post('{story}/approve', [AlumniStoryAdminController::class, 'approve'])->whereUuid('story');
                    Route::post('{story}/reject', [AlumniStoryAdminController::class, 'reject'])->whereUuid('story');
                    Route::post('{story}/request-revision', [AlumniStoryAdminController::class, 'requestRevision'])->whereUuid('story');
                    Route::post('{story}/feature', [AlumniStoryAdminController::class, 'feature'])->whereUuid('story');
                    Route::post('{story}/delete', [AlumniStoryAdminController::class, 'delete'])->whereUuid('story');
                    Route::get('{story}/engagement', [AlumniStoryAdminController::class, 'engagement'])->whereUuid('story');
                });
            });

            // Module 19 Phase 5: Alumni Analytics & Reporting
            Route::prefix('analytics')->group(function () {
                Route::get('meta', [AlumniAnalyticsController::class, 'meta']);
                Route::get('dashboard', [AlumniAnalyticsController::class, 'dashboard']);
                Route::get('reports/directory', [AlumniAnalyticsController::class, 'directoryReport']);
                Route::get('reports/donation', [AlumniAnalyticsController::class, 'donationReport']);
                Route::get('reports/engagement', [AlumniAnalyticsController::class, 'engagementReport']);
                Route::get('reports/impact', [AlumniAnalyticsController::class, 'impactReport']);
            });
        });

        // Module 19 Phase 3: External Auditor Donation Oversight (Read-Only)
        Route::prefix('auditor/donations')->group(function () {
            Route::get('meta', [AlumniDonationAuditorController::class, 'meta']);
            Route::get('access', [AlumniDonationAuditorController::class, 'access']);
            Route::get('campaigns', [AlumniDonationAuditorController::class, 'campaigns']);
            Route::get('campaigns/{campaign}', [AlumniDonationAuditorController::class, 'campaignShow'])->whereUuid('campaign');
            Route::get('donations', [AlumniDonationAuditorController::class, 'donations']);
            Route::get('donations/{donation}', [AlumniDonationAuditorController::class, 'donationShow'])->whereUuid('donation');
            Route::get('receipts', [AlumniDonationAuditorController::class, 'receipts']);
            Route::get('receipts/{receipt}', [AlumniDonationAuditorController::class, 'receiptShow'])->whereUuid('receipt');
            Route::get('fund-reports', [AlumniDonationAuditorController::class, 'fundReports']);
            Route::get('fund-reports/{report}', [AlumniDonationAuditorController::class, 'fundReportShow'])->whereUuid('report');
            Route::get('audit-trail', [AlumniDonationAuditorController::class, 'auditTrail']);
        });

        // Static paths before {alumni}
        Route::get('location/meta', [AlumniLocationController::class, 'meta']);
        Route::get('contact/meta', [AlumniContactController::class, 'meta']);
        Route::post('profile-reminder', [AlumniController::class, 'sendProfileReminder']);

        // Alumni profiles
        Route::get('/', [AlumniController::class, 'index']);
        Route::get('{alumni}', [AlumniController::class, 'show'])->whereUuid('alumni');
        Route::post('{alumni}/update', [AlumniController::class, 'update'])->whereUuid('alumni');
        Route::post('{alumni}/status', [AlumniController::class, 'status'])->whereUuid('alumni');
        Route::get('{alumni}/completion', [AlumniController::class, 'completion'])->whereUuid('alumni');
        Route::post('{alumni}/recalculate', [AlumniController::class, 'recalculation'])->whereUuid('alumni');

        // Professional profile, skills & career history
        Route::get('{alumni}/professional', [AlumniProfessionalController::class, 'show'])->whereUuid('alumni');
        Route::post('{alumni}/professional', [AlumniProfessionalController::class, 'update'])->whereUuid('alumni');
        Route::get('{alumni}/career', [AlumniProfessionalController::class, 'careerIndex'])->whereUuid('alumni');
        Route::post('{alumni}/career', [AlumniProfessionalController::class, 'careerStore'])->whereUuid('alumni');
        Route::post('{alumni}/career/{career}/update', [AlumniProfessionalController::class, 'careerUpdate'])->whereUuid(['alumni', 'career']);
        Route::post('{alumni}/career/{career}/delete', [AlumniProfessionalController::class, 'careerDelete'])->whereUuid(['alumni', 'career']);

        // Location tracking
        Route::get('{alumni}/location', [AlumniLocationController::class, 'show'])->whereUuid('alumni');
        Route::post('{alumni}/location', [AlumniLocationController::class, 'update'])->whereUuid('alumni');

        // Contact information, verification & history
        Route::get('{alumni}/contact', [AlumniContactController::class, 'show'])->whereUuid('alumni');
        Route::post('{alumni}/contact', [AlumniContactController::class, 'update'])->whereUuid('alumni');
        Route::post('{alumni}/contact/verify-request', [AlumniContactController::class, 'requestVerification'])->whereUuid('alumni');
        Route::post('{alumni}/contact/verifications/{verification}/verify', [AlumniContactController::class, 'verifyRequest'])->whereUuid(['alumni', 'verification']);
    });

    // Module 15: Event Management (Phase 1: Event Planning)
    Route::prefix('events')->group(function () {
        // Static paths first
        Route::get('meta', [EventController::class, 'meta']);
        Route::get('calendar', [EventController::class, 'calendar']);
        Route::get('stats', [EventController::class, 'stats']);
        Route::get('checklist-templates', [EventChecklistController::class, 'templatesIndex']);
        Route::post('checklist-templates', [EventChecklistController::class, 'templatesStore']);
        Route::post('checklist-templates/{template}/update', [EventChecklistController::class, 'templatesUpdate'])->whereUuid('template');
        Route::post('checklist-templates/{template}/delete', [EventChecklistController::class, 'templatesDelete'])->whereUuid('template');
        Route::get('volunteers', [EventVolunteerController::class, 'volunteersIndex']);
        Route::get('volunteers/{volunteer}', [EventVolunteerController::class, 'volunteerShow'])->whereUuid('volunteer');

        // Events CRUD and approval workflow
        Route::get('/', [EventController::class, 'index']);
        Route::post('/', [EventController::class, 'store']);
        Route::get('{event}', [EventController::class, 'show'])->whereUuid('event');
        Route::post('{event}/update', [EventController::class, 'update'])->whereUuid('event');
        Route::post('{event}/delete', [EventController::class, 'destroy'])->whereUuid('event');
        Route::post('{event}/submit', [EventController::class, 'submit'])->whereUuid('event');
        Route::post('{event}/department-review', [EventController::class, 'departmentReview'])->whereUuid('event');
        Route::post('{event}/approve', [EventController::class, 'approve'])->whereUuid('event');
        Route::post('{event}/reject', [EventController::class, 'reject'])->whereUuid('event');
        Route::post('{event}/status', [EventController::class, 'updateStatus'])->whereUuid('event');
        Route::post('{event}/duplicate', [EventController::class, 'duplicate'])->whereUuid('event');
        Route::get('{event}/approval-logs', [EventController::class, 'approvalLogs'])->whereUuid('event');
        Route::post('{event}/committee', [EventController::class, 'storeCommitteeMember'])->whereUuid('event');
        Route::post('{event}/committee/{member}/update', [EventController::class, 'updateCommitteeMember'])->whereUuid(['event', 'member']);
        Route::post('{event}/committee/{member}/delete', [EventController::class, 'deleteCommitteeMember'])->whereUuid(['event', 'member']);

        // Budget planning
        Route::get('{event}/budget', [EventBudgetController::class, 'showBudget'])->whereUuid('event');
        Route::post('{event}/budget', [EventBudgetController::class, 'saveBudget'])->whereUuid('event');
        Route::post('{event}/budget/update', [EventBudgetController::class, 'updateBudget'])->whereUuid('event');
        Route::post('{event}/budget/submit', [EventBudgetController::class, 'submitBudget'])->whereUuid('event');
        Route::post('{event}/budget/review', [EventBudgetController::class, 'reviewBudget'])->whereUuid('event');
        Route::post('{event}/budget/approve', [EventBudgetController::class, 'approveBudget'])->whereUuid('event');
        Route::post('{event}/budget/reject', [EventBudgetController::class, 'rejectBudget'])->whereUuid('event');
        Route::get('{event}/budget/overview', [EventBudgetController::class, 'overview'])->whereUuid('event');
        Route::get('{event}/budget/revisions', [EventBudgetController::class, 'revisions'])->whereUuid('event');
        Route::post('{event}/budget/revisions', [EventBudgetController::class, 'storeRevision'])->whereUuid('event');
        Route::post('{event}/budget/revisions/{revision}/approve', [EventBudgetController::class, 'approveRevision'])->whereUuid(['event', 'revision']);
        Route::post('{event}/budget/revisions/{revision}/reject', [EventBudgetController::class, 'rejectRevision'])->whereUuid(['event', 'revision']);

        // Tasks
        Route::get('{event}/tasks', [EventTaskController::class, 'index'])->whereUuid('event');
        Route::post('{event}/tasks', [EventTaskController::class, 'store'])->whereUuid('event');
        Route::get('{event}/tasks/board', [EventTaskController::class, 'board'])->whereUuid('event');
        Route::get('{event}/tasks/team-dashboard', [EventTaskController::class, 'teamDashboard'])->whereUuid('event');
        Route::get('{event}/tasks/{task}', [EventTaskController::class, 'show'])->whereUuid(['event', 'task']);
        Route::post('{event}/tasks/{task}/update', [EventTaskController::class, 'update'])->whereUuid(['event', 'task']);
        Route::post('{event}/tasks/{task}/delete', [EventTaskController::class, 'destroy'])->whereUuid(['event', 'task']);
        Route::post('{event}/tasks/{task}/status', [EventTaskController::class, 'updateStatus'])->whereUuid(['event', 'task']);
        Route::post('{event}/tasks/{task}/complete', [EventTaskController::class, 'complete'])->whereUuid(['event', 'task']);
        Route::post('{event}/tasks/{task}/dependencies', [EventTaskController::class, 'addDependencies'])->whereUuid(['event', 'task']);
        Route::post('{event}/tasks/{task}/dependencies/{dependency}/delete', [EventTaskController::class, 'removeDependency'])->whereUuid(['event', 'task', 'dependency']);

        // Timeline, Gantt and milestones
        Route::get('{event}/timeline', [EventTimelineController::class, 'timeline'])->whereUuid('event');
        Route::get('{event}/timeline/print', [EventTimelineController::class, 'printTimeline'])->whereUuid('event');
        Route::get('{event}/timeline/delay-impact', [EventTimelineController::class, 'delayImpact'])->whereUuid('event');
        Route::get('{event}/milestones', [EventTimelineController::class, 'indexMilestones'])->whereUuid('event');
        Route::post('{event}/milestones', [EventTimelineController::class, 'storeMilestone'])->whereUuid('event');
        Route::post('{event}/milestones/{milestone}/update', [EventTimelineController::class, 'updateMilestone'])->whereUuid(['event', 'milestone']);
        Route::post('{event}/milestones/{milestone}/delete', [EventTimelineController::class, 'deleteMilestone'])->whereUuid(['event', 'milestone']);
        Route::post('{event}/milestones/{milestone}/complete', [EventTimelineController::class, 'completeMilestone'])->whereUuid(['event', 'milestone']);

        // Event day minute-by-minute schedule
        Route::get('{event}/schedule', [EventTimelineController::class, 'scheduleIndex'])->whereUuid('event');
        Route::post('{event}/schedule', [EventTimelineController::class, 'scheduleStore'])->whereUuid('event');
        Route::post('{event}/schedule/seed-default', [EventTimelineController::class, 'seedDefaultSchedule'])->whereUuid('event');
        Route::post('{event}/schedule/reorder', [EventTimelineController::class, 'scheduleReorder'])->whereUuid('event');
        Route::get('{event}/schedule/print', [EventTimelineController::class, 'printSchedule'])->whereUuid('event');
        Route::post('{event}/schedule/{slot}/update', [EventTimelineController::class, 'scheduleUpdate'])->whereUuid(['event', 'slot']);
        Route::post('{event}/schedule/{slot}/delete', [EventTimelineController::class, 'scheduleDelete'])->whereUuid(['event', 'slot']);

        // Checklists
        Route::get('{event}/checklists', [EventChecklistController::class, 'checklistIndex'])->whereUuid('event');
        Route::post('{event}/checklists', [EventChecklistController::class, 'checklistStore'])->whereUuid('event');
        Route::get('{event}/checklists/summary', [EventChecklistController::class, 'checklistSummary'])->whereUuid('event');
        Route::post('{event}/checklists/apply-template', [EventChecklistController::class, 'applyChecklistTemplate'])->whereUuid('event');
        Route::post('{event}/checklists/incomplete-alert', [EventChecklistController::class, 'sendIncompleteAlert'])->whereUuid('event');
        Route::post('{event}/checklists/{checklist}/update', [EventChecklistController::class, 'checklistUpdate'])->whereUuid(['event', 'checklist']);
        Route::post('{event}/checklists/{checklist}/delete', [EventChecklistController::class, 'checklistDelete'])->whereUuid(['event', 'checklist']);
        Route::post('{event}/checklists/{checklist}/save-template', [EventChecklistController::class, 'saveChecklistTemplate'])->whereUuid(['event', 'checklist']);
        Route::post('{event}/checklists/{checklist}/items', [EventChecklistController::class, 'itemStore'])->whereUuid(['event', 'checklist']);
        Route::post('{event}/checklists/{checklist}/items/{item}/update', [EventChecklistController::class, 'itemUpdate'])->whereUuid(['event', 'checklist', 'item']);
        Route::post('{event}/checklists/{checklist}/items/{item}/toggle', [EventChecklistController::class, 'itemToggle'])->whereUuid(['event', 'checklist', 'item']);
        Route::post('{event}/checklists/{checklist}/items/{item}/delete', [EventChecklistController::class, 'itemDelete'])->whereUuid(['event', 'checklist', 'item']);
    });

    // Module 15: Event Management (Phase 2: Event Registration, Entry Pass & Attendance)
    Route::prefix('events')->group(function () {
        // Registration form & share
        Route::get('{event}/registration-form', [EventRegistrationController::class, 'formShow'])->whereUuid('event');
        Route::post('{event}/registration-form', [EventRegistrationController::class, 'formSave'])->whereUuid('event');
        Route::get('{event}/registration-form/share', [EventRegistrationController::class, 'formShare'])->whereUuid('event');

        // Internal registration & participant management (static paths first)
        Route::get('{event}/registrations/prefill', [EventRegistrationController::class, 'prefill'])->whereUuid('event');
        Route::post('{event}/registrations/one-click', [EventRegistrationController::class, 'oneClick'])->whereUuid('event');
        Route::post('{event}/registrations/class-bulk', [EventRegistrationController::class, 'classBulk'])->whereUuid('event');
        Route::get('{event}/registrations/export', [EventRegistrationController::class, 'export'])->whereUuid('event');
        Route::get('{event}/registrations/waiting-list', [EventRegistrationController::class, 'waitingList'])->whereUuid('event');
        Route::get('{event}/registrations/import-template', [EventRegistrationController::class, 'importTemplate'])->whereUuid('event');
        Route::post('{event}/registrations/import', [EventRegistrationController::class, 'import'])->whereUuid('event');
        Route::post('{event}/registrations/bulk-action', [EventRegistrationController::class, 'bulkAction'])->whereUuid('event');
        Route::post('{event}/registrations/communicate', [EventRegistrationController::class, 'communicate'])->whereUuid('event');
        Route::get('{event}/registrations/communications', [EventRegistrationController::class, 'communications'])->whereUuid('event');
        Route::get('{event}/registrations', [EventRegistrationController::class, 'index'])->whereUuid('event');
        Route::post('{event}/registrations', [EventRegistrationController::class, 'storeManual'])->whereUuid('event');
        Route::get('{event}/registrations/{participant}', [EventRegistrationController::class, 'show'])->whereUuid(['event', 'participant']);
        Route::post('{event}/registrations/{participant}/update', [EventRegistrationController::class, 'update'])->whereUuid(['event', 'participant']);
        Route::post('{event}/registrations/{participant}/confirm', [EventRegistrationController::class, 'confirm'])->whereUuid(['event', 'participant']);
        Route::post('{event}/registrations/{participant}/cancel', [EventRegistrationController::class, 'cancel'])->whereUuid(['event', 'participant']);

        // Entry passes
        Route::get('{event}/passes/summary', [EventEntryPassController::class, 'summary'])->whereUuid('event');
        Route::get('{event}/passes', [EventEntryPassController::class, 'index'])->whereUuid('event');
        Route::get('{event}/passes/{pass}', [EventEntryPassController::class, 'show'])->whereUuid(['event', 'pass']);
        Route::get('{event}/passes/{pass}/print', [EventEntryPassController::class, 'print'])->whereUuid(['event', 'pass']);
        Route::get('{event}/passes/{pass}/digital', [EventEntryPassController::class, 'digital'])->whereUuid(['event', 'pass']);
        Route::post('{event}/passes/{pass}/send-email', [EventEntryPassController::class, 'sendEmail'])->whereUuid(['event', 'pass']);

        // Entry gates
        Route::get('{event}/gates', [EventEntryPassController::class, 'gatesIndex'])->whereUuid('event');
        Route::post('{event}/gates', [EventEntryPassController::class, 'gateStore'])->whereUuid('event');
        Route::post('{event}/gates/{gate}/update', [EventEntryPassController::class, 'gateUpdate'])->whereUuid(['event', 'gate']);
        Route::post('{event}/gates/{gate}/delete', [EventEntryPassController::class, 'gateDelete'])->whereUuid(['event', 'gate']);

        // Gate scanning & offline mode
        Route::get('{event}/scan/offline-preload', [EventEntryPassController::class, 'offlinePreload'])->whereUuid('event');
        Route::post('{event}/scan/offline-sync', [EventEntryPassController::class, 'offlineSync'])->whereUuid('event');
        Route::post('{event}/scan', [EventEntryPassController::class, 'scan'])->whereUuid('event');

        // Real-time attendance & report
        Route::get('{event}/attendance/live', [EventEntryPassController::class, 'live'])->whereUuid('event');
        Route::get('{event}/attendance/report', [EventEntryPassController::class, 'report'])->whereUuid('event');
        Route::get('{event}/attendance/report/export', [EventEntryPassController::class, 'reportExport'])->whereUuid('event');
    });

    // Module 15: Event Management (Phase 3: Ticket Management & Volunteer Management)
    Route::prefix('events')->group(function () {
        // Ticket types
        Route::get('{event}/tickets/types', [EventTicketController::class, 'typesIndex'])->whereUuid('event');
        Route::post('{event}/tickets/types', [EventTicketController::class, 'typeStore'])->whereUuid('event');
        Route::get('{event}/tickets/types/{ticketType}', [EventTicketController::class, 'typeShow'])->whereUuid(['event', 'ticketType']);
        Route::post('{event}/tickets/types/{ticketType}/update', [EventTicketController::class, 'typeUpdate'])->whereUuid(['event', 'ticketType']);
        Route::post('{event}/tickets/types/{ticketType}/delete', [EventTicketController::class, 'typeDelete'])->whereUuid(['event', 'ticketType']);

        // Promo codes
        Route::get('{event}/tickets/promos', [EventTicketController::class, 'promosIndex'])->whereUuid('event');
        Route::post('{event}/tickets/promos', [EventTicketController::class, 'promoStore'])->whereUuid('event');
        Route::post('{event}/tickets/promos/{promo}/update', [EventTicketController::class, 'promoUpdate'])->whereUuid(['event', 'promo']);
        Route::post('{event}/tickets/promos/{promo}/delete', [EventTicketController::class, 'promoDelete'])->whereUuid(['event', 'promo']);
        Route::get('{event}/tickets/promos/{promo}/usage', [EventTicketController::class, 'promoUsage'])->whereUuid(['event', 'promo']);

        // Ticket orders
        Route::get('{event}/tickets/orders', [EventTicketController::class, 'ordersIndex'])->whereUuid('event');
        Route::post('{event}/tickets/orders', [EventTicketController::class, 'orderStore'])->whereUuid('event');
        Route::get('{event}/tickets/orders/{order}', [EventTicketController::class, 'orderShow'])->whereUuid(['event', 'order']);
        Route::post('{event}/tickets/orders/{order}/confirm-payment', [EventTicketController::class, 'orderConfirmPayment'])->whereUuid(['event', 'order']);
        Route::post('{event}/tickets/orders/{order}/mark-failed', [EventTicketController::class, 'orderMarkFailed'])->whereUuid(['event', 'order']);
        Route::post('{event}/tickets/orders/{order}/retry-payment', [EventTicketController::class, 'orderRetryPayment'])->whereUuid(['event', 'order']);
        Route::post('{event}/tickets/orders/{order}/cancel', [EventTicketController::class, 'orderCancel'])->whereUuid(['event', 'order']);
        Route::post('{event}/tickets/orders/{order}/send-email', [EventTicketController::class, 'orderSendEmail'])->whereUuid(['event', 'order']);
        Route::post('{event}/tickets/orders/{order}/send-sms', [EventTicketController::class, 'orderSendSms'])->whereUuid(['event', 'order']);
        Route::get('{event}/tickets/orders/{order}/download', [EventTicketController::class, 'orderDownload'])->whereUuid(['event', 'order']);
        Route::get('{event}/tickets/orders/{order}/print', [EventTicketController::class, 'orderPrint'])->whereUuid(['event', 'order']);
        Route::post('{event}/tickets/orders/{order}/refund-request', [EventTicketController::class, 'orderRefundRequest'])->whereUuid(['event', 'order']);

        // Issued tickets
        Route::get('{event}/tickets/issued', [EventTicketController::class, 'issuedIndex'])->whereUuid('event');
        Route::post('{event}/tickets/issued/bulk-download', [EventTicketController::class, 'issuedBulkDownload'])->whereUuid('event');
        Route::get('{event}/tickets/issued/{ticket}', [EventTicketController::class, 'issuedShow'])->whereUuid(['event', 'ticket']);
        Route::get('{event}/tickets/issued/{ticket}/download', [EventTicketController::class, 'issuedDownload'])->whereUuid(['event', 'ticket']);
        Route::get('{event}/tickets/issued/{ticket}/print', [EventTicketController::class, 'issuedPrint'])->whereUuid(['event', 'ticket']);
        Route::post('{event}/tickets/issued/{ticket}/reissue', [EventTicketController::class, 'issuedReissue'])->whereUuid(['event', 'ticket']);
        Route::post('{event}/tickets/issued/{ticket}/transfer', [EventTicketController::class, 'issuedTransfer'])->whereUuid(['event', 'ticket']);

        // Refunds
        Route::get('{event}/tickets/refunds', [EventTicketController::class, 'refundsIndex'])->whereUuid('event');
        Route::post('{event}/tickets/refunds/{refund}/process', [EventTicketController::class, 'refundProcess'])->whereUuid(['event', 'refund']);
        Route::post('{event}/tickets/refunds/{refund}/reject', [EventTicketController::class, 'refundReject'])->whereUuid(['event', 'refund']);

        // Gate scanning & offline
        Route::get('{event}/tickets/scan/offline-preload', [EventTicketController::class, 'offlinePreload'])->whereUuid('event');
        Route::post('{event}/tickets/scan/offline-sync', [EventTicketController::class, 'offlineSync'])->whereUuid('event');
        Route::post('{event}/tickets/scan', [EventTicketController::class, 'scan'])->whereUuid('event');

        // Sales dashboard & reports
        Route::get('{event}/tickets/dashboard', [EventTicketController::class, 'dashboard'])->whereUuid('event');
        Route::get('{event}/tickets/reports/sales', [EventTicketController::class, 'salesReport'])->whereUuid('event');
        Route::get('{event}/tickets/reports/financial', [EventTicketController::class, 'financialReport'])->whereUuid('event');
        Route::get('{event}/tickets/reports/reconciliation', [EventTicketController::class, 'reconciliation'])->whereUuid('event');
        Route::get('{event}/tickets/reports/export', [EventTicketController::class, 'export'])->whereUuid('event');

        // Volunteer recruitment
        Route::get('{event}/volunteers/recruitment', [EventVolunteerController::class, 'recruitmentShow'])->whereUuid('event');
        Route::post('{event}/volunteers/recruitment', [EventVolunteerController::class, 'recruitmentSave'])->whereUuid('event');
        Route::get('{event}/volunteers/recruitment/share', [EventVolunteerController::class, 'recruitmentShare'])->whereUuid('event');
        Route::post('{event}/volunteers/recruitment/notice', [EventVolunteerController::class, 'recruitmentNotice'])->whereUuid('event');

        // Volunteer applications
        Route::get('{event}/volunteers/applications', [EventVolunteerController::class, 'applicationsIndex'])->whereUuid('event');
        Route::post('{event}/volunteers/applications', [EventVolunteerController::class, 'applicationStore'])->whereUuid('event');
        Route::get('{event}/volunteers/applications/{application}', [EventVolunteerController::class, 'applicationShow'])->whereUuid(['event', 'application']);
        Route::post('{event}/volunteers/applications/{application}/review', [EventVolunteerController::class, 'applicationReview'])->whereUuid(['event', 'application']);
        Route::post('{event}/volunteers/applications/{application}/withdraw', [EventVolunteerController::class, 'applicationWithdraw'])->whereUuid(['event', 'application']);

        // Volunteer roles
        Route::get('{event}/volunteers/roles', [EventVolunteerController::class, 'rolesIndex'])->whereUuid('event');
        Route::post('{event}/volunteers/roles', [EventVolunteerController::class, 'roleStore'])->whereUuid('event');
        Route::get('{event}/volunteers/roles/{role}', [EventVolunteerController::class, 'roleShow'])->whereUuid(['event', 'role']);
        Route::post('{event}/volunteers/roles/{role}/update', [EventVolunteerController::class, 'roleUpdate'])->whereUuid(['event', 'role']);
        Route::post('{event}/volunteers/roles/{role}/delete', [EventVolunteerController::class, 'roleDelete'])->whereUuid(['event', 'role']);

        // Volunteer assignments
        Route::get('{event}/volunteers/assignments', [EventVolunteerController::class, 'assignmentsIndex'])->whereUuid('event');
        Route::post('{event}/volunteers/assignments', [EventVolunteerController::class, 'assignmentStore'])->whereUuid('event');
        Route::post('{event}/volunteers/assignments/assign-next', [EventVolunteerController::class, 'assignmentAssignNext'])->whereUuid('event');
        Route::get('{event}/volunteers/assignments/{assignment}', [EventVolunteerController::class, 'assignmentShow'])->whereUuid(['event', 'assignment']);
        Route::post('{event}/volunteers/assignments/{assignment}/accept', [EventVolunteerController::class, 'assignmentAccept'])->whereUuid(['event', 'assignment']);
        Route::post('{event}/volunteers/assignments/{assignment}/decline', [EventVolunteerController::class, 'assignmentDecline'])->whereUuid(['event', 'assignment']);
        Route::post('{event}/volunteers/assignments/{assignment}/update', [EventVolunteerController::class, 'assignmentUpdate'])->whereUuid(['event', 'assignment']);
        Route::post('{event}/volunteers/assignments/{assignment}/replace', [EventVolunteerController::class, 'assignmentReplace'])->whereUuid(['event', 'assignment']);

        // Volunteer shifts
        Route::get('{event}/volunteers/shifts', [EventVolunteerController::class, 'shiftsIndex'])->whereUuid('event');
        Route::post('{event}/volunteers/shifts', [EventVolunteerController::class, 'shiftStore'])->whereUuid('event');
        Route::get('{event}/volunteers/shifts/calendar', [EventVolunteerController::class, 'shiftCalendar'])->whereUuid('event');
        Route::get('{event}/volunteers/shifts/coverage', [EventVolunteerController::class, 'shiftCoverage'])->whereUuid('event');
        Route::post('{event}/volunteers/shifts/{shift}/update', [EventVolunteerController::class, 'shiftUpdate'])->whereUuid(['event', 'shift']);
        Route::post('{event}/volunteers/shifts/{shift}/delete', [EventVolunteerController::class, 'shiftDelete'])->whereUuid(['event', 'shift']);

        // Shift swap requests
        Route::get('{event}/volunteers/swap-requests', [EventVolunteerController::class, 'swapsIndex'])->whereUuid('event');
        Route::post('{event}/volunteers/swap-requests', [EventVolunteerController::class, 'swapStore'])->whereUuid('event');
        Route::post('{event}/volunteers/swap-requests/{swapRequest}/review', [EventVolunteerController::class, 'swapReview'])->whereUuid(['event', 'swapRequest']);
        Route::post('{event}/volunteers/swap-requests/{swapRequest}/cancel', [EventVolunteerController::class, 'swapCancel'])->whereUuid(['event', 'swapRequest']);

        // Volunteer attendance
        Route::get('{event}/volunteers/attendance/dashboard', [EventVolunteerController::class, 'attendanceDashboard'])->whereUuid('event');
        Route::post('{event}/volunteers/attendance/check-in', [EventVolunteerController::class, 'attendanceCheckIn'])->whereUuid('event');
        Route::post('{event}/volunteers/attendance/{attendance}/check-out', [EventVolunteerController::class, 'attendanceCheckOut'])->whereUuid(['event', 'attendance']);
        Route::get('{event}/volunteers/attendance/report', [EventVolunteerController::class, 'attendanceReport'])->whereUuid('event');

        // Volunteer ratings
        Route::get('{event}/volunteers/ratings', [EventVolunteerController::class, 'ratingsIndex'])->whereUuid('event');
        Route::post('{event}/volunteers/ratings', [EventVolunteerController::class, 'ratingStore'])->whereUuid('event');
        Route::post('{event}/volunteers/ratings/{rating}/update', [EventVolunteerController::class, 'ratingUpdate'])->whereUuid(['event', 'rating']);

        // Volunteer briefings
        Route::get('{event}/volunteers/briefings', [EventVolunteerController::class, 'briefingsIndex'])->whereUuid('event');
        Route::post('{event}/volunteers/briefings', [EventVolunteerController::class, 'briefingStore'])->whereUuid('event');
        Route::post('{event}/volunteers/briefings/{briefing}/update', [EventVolunteerController::class, 'briefingUpdate'])->whereUuid(['event', 'briefing']);
        Route::post('{event}/volunteers/briefings/{briefing}/delete', [EventVolunteerController::class, 'briefingDelete'])->whereUuid(['event', 'briefing']);
        Route::post('{event}/volunteers/briefings/{briefing}/notify', [EventVolunteerController::class, 'briefingNotify'])->whereUuid(['event', 'briefing']);

        // Volunteer certificates
        Route::get('{event}/volunteers/certificates', [EventVolunteerController::class, 'certificatesIndex'])->whereUuid('event');
        Route::post('{event}/volunteers/certificates', [EventVolunteerController::class, 'certificateGenerate'])->whereUuid('event');
        Route::post('{event}/volunteers/certificates/bulk-generate', [EventVolunteerController::class, 'certificateBulkGenerate'])->whereUuid('event');
        Route::get('{event}/volunteers/certificates/{certificate}', [EventVolunteerController::class, 'certificateShow'])->whereUuid(['event', 'certificate']);
        Route::get('{event}/volunteers/certificates/{certificate}/print', [EventVolunteerController::class, 'certificatePrint'])->whereUuid(['event', 'certificate']);
        Route::get('{event}/volunteers/certificates/{certificate}/download', [EventVolunteerController::class, 'certificateDownload'])->whereUuid(['event', 'certificate']);
        Route::post('{event}/volunteers/certificates/{certificate}/email', [EventVolunteerController::class, 'certificateEmail'])->whereUuid(['event', 'certificate']);
    });

    // Module 15: Event Management (Phase 4: Event Expense, Analytics, Reporting & Feedback)
    Route::prefix('events')->group(function () {
        // Budget vs actual, variance & expense entries
        Route::get('{event}/expenses/budget-vs-actual', [EventExpenseController::class, 'budgetVsActual'])->whereUuid('event');
        Route::get('{event}/expenses/variance', [EventExpenseController::class, 'varianceReport'])->whereUuid('event');
        Route::post('{event}/expenses/variance', [EventExpenseController::class, 'saveVariance'])->whereUuid('event');
        Route::post('{event}/expenses/variance/{analysis}/delete', [EventExpenseController::class, 'deleteVariance'])->whereUuid(['event', 'analysis']);
        Route::get('{event}/expenses/timeline', [EventExpenseController::class, 'expenseTimeline'])->whereUuid('event');
        Route::get('{event}/expenses', [EventExpenseController::class, 'expensesIndex'])->whereUuid('event');
        Route::post('{event}/expenses', [EventExpenseController::class, 'expenseStore'])->whereUuid('event');
        Route::get('{event}/expenses/{expense}', [EventExpenseController::class, 'expenseShow'])->whereUuid(['event', 'expense']);
        Route::post('{event}/expenses/{expense}/update', [EventExpenseController::class, 'expenseUpdate'])->whereUuid(['event', 'expense']);
        Route::post('{event}/expenses/{expense}/delete', [EventExpenseController::class, 'expenseDelete'])->whereUuid(['event', 'expense']);
        Route::post('{event}/expenses/{expense}/approve', [EventExpenseController::class, 'expenseApprove'])->whereUuid(['event', 'expense']);
        Route::post('{event}/expenses/{expense}/reject', [EventExpenseController::class, 'expenseReject'])->whereUuid(['event', 'expense']);

        // Petty cash
        Route::get('{event}/petty-cash', [EventExpenseController::class, 'pettyCashIndex'])->whereUuid('event');
        Route::post('{event}/petty-cash', [EventExpenseController::class, 'pettyCashStore'])->whereUuid('event');
        Route::get('{event}/petty-cash/{pettyCash}', [EventExpenseController::class, 'pettyCashShow'])->whereUuid(['event', 'pettyCash']);
        Route::post('{event}/petty-cash/{pettyCash}/replenish', [EventExpenseController::class, 'pettyCashReplenish'])->whereUuid(['event', 'pettyCash']);
        Route::post('{event}/petty-cash/{pettyCash}/close', [EventExpenseController::class, 'pettyCashClose'])->whereUuid(['event', 'pettyCash']);
        Route::get('{event}/petty-cash/{pettyCash}/reconcile', [EventExpenseController::class, 'pettyCashReconcile'])->whereUuid(['event', 'pettyCash']);

        // Vendors & vendor payments
        Route::get('{event}/vendors', [EventExpenseController::class, 'vendorsIndex'])->whereUuid('event');
        Route::post('{event}/vendors', [EventExpenseController::class, 'vendorStore'])->whereUuid('event');
        Route::get('{event}/vendors/{vendor}', [EventExpenseController::class, 'vendorShow'])->whereUuid(['event', 'vendor']);
        Route::post('{event}/vendors/{vendor}/update', [EventExpenseController::class, 'vendorUpdate'])->whereUuid(['event', 'vendor']);
        Route::post('{event}/vendors/{vendor}/delete', [EventExpenseController::class, 'vendorDelete'])->whereUuid(['event', 'vendor']);
        Route::post('{event}/vendors/{vendor}/blacklist', [EventExpenseController::class, 'vendorBlacklist'])->whereUuid(['event', 'vendor']);
        Route::get('{event}/vendor-payments', [EventExpenseController::class, 'vendorPaymentsIndex'])->whereUuid('event');
        Route::post('{event}/vendor-payments', [EventExpenseController::class, 'vendorPaymentStore'])->whereUuid('event');
        Route::get('{event}/vendor-payments/{vendorPayment}', [EventExpenseController::class, 'vendorPaymentShow'])->whereUuid(['event', 'vendorPayment']);
        Route::post('{event}/vendor-payments/{vendorPayment}/approve', [EventExpenseController::class, 'vendorPaymentApprove'])->whereUuid(['event', 'vendorPayment']);
        Route::post('{event}/vendor-payments/{vendorPayment}/reject', [EventExpenseController::class, 'vendorPaymentReject'])->whereUuid(['event', 'vendorPayment']);
        Route::post('{event}/vendor-payments/{vendorPayment}/pay', [EventExpenseController::class, 'vendorPaymentPay'])->whereUuid(['event', 'vendorPayment']);
        Route::get('{event}/vendor-payments/{vendorPayment}/receipt', [EventExpenseController::class, 'vendorPaymentReceipt'])->whereUuid(['event', 'vendorPayment']);

        // Vendor disputes
        Route::get('{event}/vendor-disputes', [EventExpenseController::class, 'disputesIndex'])->whereUuid('event');
        Route::post('{event}/vendor-disputes', [EventExpenseController::class, 'disputeStore'])->whereUuid('event');
        Route::get('{event}/vendor-disputes/{dispute}', [EventExpenseController::class, 'disputeShow'])->whereUuid(['event', 'dispute']);
        Route::post('{event}/vendor-disputes/{dispute}/respond', [EventExpenseController::class, 'disputeRespond'])->whereUuid(['event', 'dispute']);
        Route::post('{event}/vendor-disputes/{dispute}/resolve', [EventExpenseController::class, 'disputeResolve'])->whereUuid(['event', 'dispute']);

        // Other income & P&L
        Route::get('{event}/incomes', [EventExpenseController::class, 'incomesIndex'])->whereUuid('event');
        Route::post('{event}/incomes', [EventExpenseController::class, 'incomeStore'])->whereUuid('event');
        Route::post('{event}/incomes/{income}/update', [EventExpenseController::class, 'incomeUpdate'])->whereUuid(['event', 'income']);
        Route::post('{event}/incomes/{income}/delete', [EventExpenseController::class, 'incomeDelete'])->whereUuid(['event', 'income']);
        Route::get('{event}/pnl', [EventExpenseController::class, 'pnl'])->whereUuid('event');
        Route::get('{event}/financial-summary', [EventExpenseController::class, 'financialSummary'])->whereUuid('event');

        // Analytics dashboard
        Route::get('{event}/analytics/dashboard', [EventAnalyticsController::class, 'dashboard'])->whereUuid('event');
        Route::get('{event}/analytics/pre-event', [EventAnalyticsController::class, 'preEvent'])->whereUuid('event');
        Route::get('{event}/analytics/post-event', [EventAnalyticsController::class, 'postEvent'])->whereUuid('event');

        // Comprehensive reports
        Route::get('{event}/reports', [EventAnalyticsController::class, 'reportsIndex'])->whereUuid('event');
        Route::post('{event}/reports', [EventAnalyticsController::class, 'reportStore'])->whereUuid('event');
        Route::get('{event}/reports/{report}', [EventAnalyticsController::class, 'reportShow'])->whereUuid(['event', 'report']);
        Route::post('{event}/reports/{report}/update', [EventAnalyticsController::class, 'reportUpdate'])->whereUuid(['event', 'report']);
        Route::post('{event}/reports/{report}/regenerate', [EventAnalyticsController::class, 'reportRegenerate'])->whereUuid(['event', 'report']);
        Route::post('{event}/reports/{report}/finalize', [EventAnalyticsController::class, 'reportFinalize'])->whereUuid(['event', 'report']);
        Route::post('{event}/reports/{report}/delete', [EventAnalyticsController::class, 'reportDelete'])->whereUuid(['event', 'report']);
        Route::get('{event}/reports/{report}/print', [EventAnalyticsController::class, 'reportPrint'])->whereUuid(['event', 'report']);
        Route::get('{event}/reports/{report}/download', [EventAnalyticsController::class, 'reportDownload'])->whereUuid(['event', 'report']);
        Route::post('{event}/reports/{report}/email', [EventAnalyticsController::class, 'reportEmail'])->whereUuid(['event', 'report']);
        Route::post('{event}/reports/{report}/share', [EventAnalyticsController::class, 'reportShare'])->whereUuid(['event', 'report']);
        Route::post('{event}/reports/{report}/archive', [EventAnalyticsController::class, 'reportArchive'])->whereUuid(['event', 'report']);

        // Feedback form, distribution, responses & analytics
        Route::get('{event}/feedback/form', [EventFeedbackController::class, 'formShow'])->whereUuid('event');
        Route::post('{event}/feedback/form', [EventFeedbackController::class, 'formSave'])->whereUuid('event');
        Route::get('{event}/feedback/qr', [EventFeedbackController::class, 'qr'])->whereUuid('event');
        Route::post('{event}/feedback/send-links', [EventFeedbackController::class, 'sendLinks'])->whereUuid('event');
        Route::post('{event}/feedback/send-reminder', [EventFeedbackController::class, 'sendReminder'])->whereUuid('event');
        Route::get('{event}/feedback/responses', [EventFeedbackController::class, 'responsesIndex'])->whereUuid('event');
        Route::get('{event}/feedback/responses/{response}', [EventFeedbackController::class, 'responseShow'])->whereUuid(['event', 'response']);
        Route::get('{event}/feedback/analytics', [EventFeedbackController::class, 'analytics'])->whereUuid('event');
        Route::get('{event}/feedback/year-over-year', [EventFeedbackController::class, 'yearOverYear'])->whereUuid('event');
    });

    // ── Module 48: Notification & Alert Engine (Central Hub) ────────────
    Route::prefix('notifications')->group(function () {

        // Trigger Rules (admin)
        Route::middleware('permission:settings.view')->group(function () {
            Route::get('/events', [NotificationEngineController::class, 'eventRegistry']);
            Route::get('/rules', [NotificationEngineController::class, 'indexRules']);
            Route::get('/log', [NotificationEngineController::class, 'indexLog']);
            Route::get('/stats', [NotificationEngineController::class, 'stats']);
        });
        Route::middleware('permission:settings.edit')->group(function () {
            Route::post('/rules', [NotificationEngineController::class, 'storeRule']);
            Route::post('/rules/{rule}/update', [NotificationEngineController::class, 'updateRule'])->whereUuid('rule');
            Route::post('/rules/{rule}/toggle', [NotificationEngineController::class, 'toggleRule'])->whereUuid('rule');
            Route::post('/rules/{rule}/delete', [NotificationEngineController::class, 'deleteRule'])->whereUuid('rule');
            Route::post('/trigger', [NotificationEngineController::class, 'triggerEvent']);
            Route::post('/bulk', [NotificationEngineController::class, 'bulkSend']);
            Route::post('/schedule', [NotificationEngineController::class, 'scheduleSingle']);
        });

        // Unsubscribe Management (self-service — user নিজে নির্ধারণ করবে)
        Route::get('/unsubscribes', [NotificationEngineController::class, 'myUnsubscribes']);
        Route::post('/unsubscribes', [NotificationEngineController::class, 'unsubscribe']);
        Route::post('/unsubscribes/{unsubscribe}/resubscribe', [NotificationEngineController::class, 'resubscribe'])->whereUuid('unsubscribe');
    });

    // Module 20 Phase 1: Asset Management (Asset Register) + Phase 2: Asset Allocation & Return
    Route::prefix('asset-management')->group(function () {
        Route::get('meta', [AssetRegisterController::class, 'meta']);

        // Asset Categories
        Route::get('categories/meta', [AssetCategoryController::class, 'meta']);
        Route::get('categories', [AssetCategoryController::class, 'index']);
        Route::post('categories', [AssetCategoryController::class, 'store']);
        Route::get('categories/{category}', [AssetCategoryController::class, 'show'])->whereUuid('category');
        Route::post('categories/{category}/update', [AssetCategoryController::class, 'update'])->whereUuid('category');
        Route::post('categories/{category}/delete', [AssetCategoryController::class, 'destroy'])->whereUuid('category');
        Route::get('categories/{category}/stats', [AssetCategoryController::class, 'stats'])->whereUuid('category');
        Route::get('categories/{category}/assets', [AssetCategoryController::class, 'assets'])->whereUuid('category');

        // Asset Register
        Route::get('assets', [AssetRegisterController::class, 'index']);
        Route::post('assets', [AssetRegisterController::class, 'store']);
        Route::get('assets/{asset}', [AssetRegisterController::class, 'show'])->whereUuid('asset');
        Route::post('assets/{asset}/update', [AssetRegisterController::class, 'update'])->whereUuid('asset');
        Route::post('assets/{asset}/delete', [AssetRegisterController::class, 'destroy'])->whereUuid('asset');
        Route::get('assets/{asset}/photos', [AssetRegisterController::class, 'photos'])->whereUuid('asset');
        Route::post('assets/{asset}/photos', [AssetRegisterController::class, 'addPhotos'])->whereUuid('asset');
        Route::post('assets/{asset}/photos/{photo}/delete', [AssetRegisterController::class, 'deletePhoto'])->whereUuid(['asset', 'photo']);
        Route::post('assets/{asset}/photos/{photo}/primary', [AssetRegisterController::class, 'setPrimaryPhoto'])->whereUuid(['asset', 'photo']);
        Route::get('assets/{asset}/barcode-qr', [AssetRegisterController::class, 'barcodeQr'])->whereUuid('asset');
        Route::get('assets/{asset}/label', [AssetRegisterController::class, 'label'])->whereUuid('asset');
        Route::post('labels/bulk', [AssetRegisterController::class, 'bulkLabels']);

        // Warranty & AMC
        Route::get('warranty-alerts', [AssetWarrantyController::class, 'alerts']);
        Route::get('assets/{asset}/warranty', [AssetWarrantyController::class, 'warrantyShow'])->whereUuid('asset');
        Route::post('assets/{asset}/warranty', [AssetWarrantyController::class, 'warrantySave'])->whereUuid('asset');

        // Warranty Claims
        Route::get('warranty-claims/meta', [AssetWarrantyController::class, 'claimMeta']);
        Route::get('warranty-claims', [AssetWarrantyController::class, 'claimsIndex']);
        Route::get('assets/{asset}/warranty-claims', [AssetWarrantyController::class, 'assetClaims'])->whereUuid('asset');
        Route::post('assets/{asset}/warranty-claims', [AssetWarrantyController::class, 'claimStore'])->whereUuid('asset');
        Route::get('warranty-claims/{claim}', [AssetWarrantyController::class, 'claimShow'])->whereUuid('claim');
        Route::post('warranty-claims/{claim}/update', [AssetWarrantyController::class, 'claimUpdate'])->whereUuid('claim');

        // Depreciation & Reports
        Route::get('depreciation/meta', [AssetDepreciationController::class, 'meta']);
        Route::get('depreciation/preview', [AssetDepreciationController::class, 'preview']);
        Route::post('depreciation/post', [AssetDepreciationController::class, 'postMonthly']);
        Route::get('assets/{asset}/schedule', [AssetDepreciationController::class, 'schedule'])->whereUuid('asset');
        Route::get('reports/annual-depreciation', [AssetDepreciationController::class, 'annualReport']);
        Route::get('reports/year-end-summary', [AssetDepreciationController::class, 'yearEndSummary']);
        Route::get('reports/valuation', [AssetDepreciationController::class, 'valuationReport']);
        Route::get('reports/annual-register', [AssetDepreciationController::class, 'annualRegisterReport']);

        // Phase 2: Asset Allocation
        Route::get('allocations/meta', [AssetAllocationController::class, 'meta']);
        Route::get('allocations/recipients', [AssetAllocationController::class, 'recipients']);
        Route::get('allocations/history/export', [AssetAllocationController::class, 'exportHistory']);
        Route::get('allocations', [AssetAllocationController::class, 'index']);
        Route::post('allocations', [AssetAllocationController::class, 'store']);
        Route::get('allocations/{allocation}', [AssetAllocationController::class, 'show'])->whereUuid('allocation');
        Route::post('allocations/{allocation}/acknowledge', [AssetAllocationController::class, 'acknowledge'])->whereUuid('allocation');
        Route::post('allocations/{allocation}/send-reminder', [AssetAllocationController::class, 'sendReminder'])->whereUuid('allocation');
        Route::get('allocations/{allocation}/handover-form', [AssetAllocationController::class, 'handoverForm'])->whereUuid('allocation');
        Route::get('assets/{asset}/allocation-history', [AssetAllocationController::class, 'assetHistory'])->whereUuid('asset');

        // Phase 2: Allocation Reports & Tracking
        Route::get('reports/current-allocation', [AssetAllocationController::class, 'currentReport']);
        Route::get('reports/allocations/by-person', [AssetAllocationController::class, 'byPersonReport']);
        Route::get('reports/allocations/by-department', [AssetAllocationController::class, 'byDepartmentReport']);
        Route::get('reports/allocations/by-location', [AssetAllocationController::class, 'byLocationReport']);
        Route::get('reports/allocations/unallocated', [AssetAllocationController::class, 'unallocatedReport']);
        Route::get('reports/allocations/long-term', [AssetAllocationController::class, 'longTermReport']);
        Route::get('tracking/scan', [AssetAllocationController::class, 'scan']);
        Route::post('tracking/quick-check', [AssetAllocationController::class, 'quickCheck']);
        Route::get('tracking/location-map', [AssetAllocationController::class, 'locationMap']);

        // Phase 2: Asset Return
        Route::get('returns/meta', [AssetReturnController::class, 'meta']);
        Route::get('returns', [AssetReturnController::class, 'index']);
        Route::post('returns', [AssetReturnController::class, 'store']);
        Route::get('returns/{return}', [AssetReturnController::class, 'show'])->whereUuid('return');
        Route::post('returns/{return}/process-charge', [AssetReturnController::class, 'processCharge'])->whereUuid('return');

        // Phase 3: Preventive Maintenance Schedules
        Route::get('maintenance/schedules/meta', [AssetMaintenanceScheduleController::class, 'meta']);
        Route::get('maintenance/schedules/upcoming', [AssetMaintenanceScheduleController::class, 'upcoming']);
        Route::post('maintenance/schedules/apply-defaults', [AssetMaintenanceScheduleController::class, 'applyDefaults']);
        Route::post('maintenance/schedules/process-due', [AssetMaintenanceScheduleController::class, 'processDue']);
        Route::get('maintenance/schedules', [AssetMaintenanceScheduleController::class, 'index']);
        Route::post('maintenance/schedules', [AssetMaintenanceScheduleController::class, 'store']);
        Route::get('maintenance/schedules/{schedule}', [AssetMaintenanceScheduleController::class, 'show'])->whereUuid('schedule');
        Route::post('maintenance/schedules/{schedule}/update', [AssetMaintenanceScheduleController::class, 'update'])->whereUuid('schedule');
        Route::post('maintenance/schedules/{schedule}/usage', [AssetMaintenanceScheduleController::class, 'recordUsage'])->whereUuid('schedule');

        // Phase 3: Maintenance Requests, Work Orders & Status Tracking
        Route::get('maintenance/requests/meta', [AssetMaintenanceRequestController::class, 'meta']);
        Route::get('maintenance/requests/track/{requestNumber}', [AssetMaintenanceRequestController::class, 'track']);
        Route::get('maintenance/requests', [AssetMaintenanceRequestController::class, 'index']);
        Route::post('maintenance/requests', [AssetMaintenanceRequestController::class, 'store']);
        Route::get('maintenance/requests/{maintenanceRequest}', [AssetMaintenanceRequestController::class, 'show'])->whereUuid('maintenanceRequest');
        Route::post('maintenance/requests/{maintenanceRequest}/assign', [AssetMaintenanceRequestController::class, 'assign'])->whereUuid('maintenanceRequest');
        Route::post('maintenance/requests/{maintenanceRequest}/status', [AssetMaintenanceRequestController::class, 'updateStatus'])->whereUuid('maintenanceRequest');
        Route::post('maintenance/requests/{maintenanceRequest}/comments', [AssetMaintenanceRequestController::class, 'addComment'])->whereUuid('maintenanceRequest');
        Route::post('maintenance/requests/{maintenanceRequest}/progress-photos', [AssetMaintenanceRequestController::class, 'addProgressPhotos'])->whereUuid('maintenanceRequest');

        // Phase 3: Auto-Assign Rules
        Route::get('maintenance/rules/meta', [AssetMaintenanceRuleController::class, 'meta']);
        Route::get('maintenance/rules', [AssetMaintenanceRuleController::class, 'index']);
        Route::post('maintenance/rules', [AssetMaintenanceRuleController::class, 'store']);
        Route::get('maintenance/rules/{rule}', [AssetMaintenanceRuleController::class, 'show'])->whereUuid('rule');
        Route::post('maintenance/rules/{rule}/update', [AssetMaintenanceRuleController::class, 'update'])->whereUuid('rule');
        Route::post('maintenance/rules/{rule}/delete', [AssetMaintenanceRuleController::class, 'destroy'])->whereUuid('rule');

        // Phase 3: Maintenance Costs, Estimates, Approvals & Accounting
        Route::get('maintenance/costs/meta', [AssetMaintenanceCostController::class, 'meta']);
        Route::get('maintenance/costs/analytics', [AssetMaintenanceCostController::class, 'analytics']);
        Route::get('maintenance/costs/expense-report', [AssetMaintenanceCostController::class, 'expenseReport']);
        Route::get('maintenance/costs', [AssetMaintenanceCostController::class, 'index']);
        Route::get('maintenance/costs/{cost}', [AssetMaintenanceCostController::class, 'show'])->whereUuid('cost');
        Route::post('maintenance/costs/{cost}/post', [AssetMaintenanceCostController::class, 'post'])->whereUuid('cost');
        Route::post('maintenance/requests/{maintenanceRequest}/estimates', [AssetMaintenanceCostController::class, 'submitEstimate'])->whereUuid('maintenanceRequest');
        Route::post('maintenance/estimates/{estimate}/approve', [AssetMaintenanceCostController::class, 'approveEstimate'])->whereUuid('estimate');
        Route::post('maintenance/requests/{maintenanceRequest}/costs', [AssetMaintenanceCostController::class, 'recordCost'])->whereUuid('maintenanceRequest');

        // Phase 3: Service History, Certificates & Performance Reports
        Route::get('maintenance/reports/meta', [AssetMaintenanceReportController::class, 'meta']);
        Route::get('maintenance/reports/service-history/{asset}', [AssetMaintenanceReportController::class, 'serviceHistory'])->whereUuid('asset');
        Route::get('maintenance/reports/warranty-work', [AssetMaintenanceReportController::class, 'warrantyWork']);
        Route::get('maintenance/reports/performance-overview', [AssetMaintenanceReportController::class, 'performanceOverview']);
        Route::get('maintenance/reports/performance/{asset}', [AssetMaintenanceReportController::class, 'performance'])->whereUuid('asset');
        Route::get('maintenance/certificates/meta', [AssetMaintenanceReportController::class, 'certificatesMeta']);
        Route::get('maintenance/certificates', [AssetMaintenanceReportController::class, 'certificatesIndex']);
        Route::post('maintenance/certificates', [AssetMaintenanceReportController::class, 'storeCertificate']);
        Route::get('maintenance/certificates/{certificate}', [AssetMaintenanceReportController::class, 'showCertificate'])->whereUuid('certificate');

        // Phase 4: Asset Disposal & Approval
        Route::get('disposal/meta', [AssetDisposalController::class, 'meta']);
        Route::get('disposal/summary', [AssetDisposalController::class, 'summary']);
        Route::get('disposal/committees/meta', [AssetDisposalController::class, 'committeeMeta']);
        Route::get('disposal/committees', [AssetDisposalController::class, 'committeeIndex']);
        Route::post('disposal/committees', [AssetDisposalController::class, 'committeeStore']);
        Route::get('disposal/committees/{committee}', [AssetDisposalController::class, 'committeeShow'])->whereUuid('committee');
        Route::post('disposal/committees/{committee}/update', [AssetDisposalController::class, 'committeeUpdate'])->whereUuid('committee');
        Route::post('disposal/committees/{committee}/members', [AssetDisposalController::class, 'addMember'])->whereUuid('committee');
        Route::post('disposal/committees/{committee}/members/{member}/update', [AssetDisposalController::class, 'updateMember'])->whereUuid('committee')->whereUuid('member');
        Route::post('disposal/committees/{committee}/members/{member}/remove', [AssetDisposalController::class, 'removeMember'])->whereUuid('committee')->whereUuid('member');
        Route::post('disposal/committees/{committee}/schedule-meeting', [AssetDisposalController::class, 'scheduleMeeting'])->whereUuid('committee');
        Route::post('disposal/committees/{committee}/minutes', [AssetDisposalController::class, 'recordMinutes'])->whereUuid('committee');
        Route::post('disposal/committees/{committee}/report', [AssetDisposalController::class, 'generateCommitteeReport'])->whereUuid('committee');
        Route::post('disposal/committees/{committee}/official-approval', [AssetDisposalController::class, 'generateOfficialApproval'])->whereUuid('committee');
        Route::get('disposal', [AssetDisposalController::class, 'index']);
        Route::post('disposal', [AssetDisposalController::class, 'store']);
        Route::get('disposal/{disposal}', [AssetDisposalController::class, 'show'])->whereUuid('disposal');
        Route::post('disposal/{disposal}/update', [AssetDisposalController::class, 'update'])->whereUuid('disposal');
        Route::post('disposal/{disposal}/submit', [AssetDisposalController::class, 'submit'])->whereUuid('disposal');
        Route::post('disposal/{disposal}/decide', [AssetDisposalController::class, 'decide'])->whereUuid('disposal');
        Route::get('disposal/{disposal}/approvals', [AssetDisposalController::class, 'approvals'])->whereUuid('disposal');
        Route::post('disposal/{disposal}/checklist', [AssetDisposalController::class, 'updateChecklist'])->whereUuid('disposal');
        Route::post('disposal/{disposal}/confirm', [AssetDisposalController::class, 'confirm'])->whereUuid('disposal');
        Route::post('disposal/{disposal}/post-accounting', [AssetDisposalController::class, 'postAccounting'])->whereUuid('disposal');
        Route::get('disposal/{disposal}/financial-impact', [AssetDisposalController::class, 'financialImpact'])->whereUuid('disposal');

        // Phase 4: Asset Analytics
        Route::get('analytics/overview', [AssetAnalyticsController::class, 'overview']);
        Route::get('analytics/financial-overview', [AssetAnalyticsController::class, 'financialOverview']);
        Route::get('analytics/dashboard', [AssetAnalyticsController::class, 'dashboard']);

        // Phase 4: Asset Reports
        Route::get('reports/meta', [AssetReportController::class, 'meta']);
        Route::get('reports/asset-register', [AssetReportController::class, 'assetRegister']);
        Route::get('reports/asset-register/export', [AssetReportController::class, 'assetRegisterExport']);
        Route::get('reports/depreciation', [AssetReportController::class, 'depreciation']);
        Route::get('reports/depreciation/export', [AssetReportController::class, 'depreciationExport']);
        Route::get('reports/maintenance', [AssetReportController::class, 'maintenance']);
        Route::get('reports/maintenance/export', [AssetReportController::class, 'maintenanceExport']);
        Route::get('reports/disposal', [AssetReportController::class, 'disposal']);
        Route::get('reports/disposal/export', [AssetReportController::class, 'disposalExport']);
        Route::get('reports/audit', [AssetReportController::class, 'audit']);
        Route::get('reports/audit/export', [AssetReportController::class, 'auditExport']);

        // Phase 4: Physical Asset Audit
        Route::get('audit/meta', [AssetAuditController::class, 'meta']);
        Route::get('audit/adjustments', [AssetAuditController::class, 'adjustments']);
        Route::post('audit/adjustments/{adjustment}/review', [AssetAuditController::class, 'reviewAdjustment'])->whereUuid('adjustment');
        Route::post('audit/adjustments/{adjustment}/apply', [AssetAuditController::class, 'applyAdjustment'])->whereUuid('adjustment');
        Route::get('audit/campaigns', [AssetAuditController::class, 'index']);
        Route::post('audit/campaigns', [AssetAuditController::class, 'store']);
        Route::get('audit/campaigns/{campaign}', [AssetAuditController::class, 'show'])->whereUuid('campaign');
        Route::post('audit/campaigns/{campaign}/update', [AssetAuditController::class, 'update'])->whereUuid('campaign');
        Route::post('audit/campaigns/{campaign}/generate-asset-list', [AssetAuditController::class, 'generateAssetList'])->whereUuid('campaign');
        Route::get('audit/campaigns/{campaign}/asset-list', [AssetAuditController::class, 'assetList'])->whereUuid('campaign');
        Route::get('audit/campaigns/{campaign}/asset-list/download', [AssetAuditController::class, 'downloadAssetList'])->whereUuid('campaign');
        Route::post('audit/campaigns/{campaign}/items/{item}/physical-visit', [AssetAuditController::class, 'physicalVisit'])->whereUuid('campaign')->whereUuid('item');
        Route::post('audit/campaigns/{campaign}/scan', [AssetAuditController::class, 'scan'])->whereUuid('campaign');
        Route::post('audit/campaigns/{campaign}/items/{item}/result', [AssetAuditController::class, 'updateResult'])->whereUuid('campaign')->whereUuid('item');
        Route::post('audit/campaigns/{campaign}/items/{item}/adjustments', [AssetAuditController::class, 'requestAdjustment'])->whereUuid('campaign')->whereUuid('item');
        Route::get('audit/campaigns/{campaign}/discrepancy-report', [AssetAuditController::class, 'discrepancyReport'])->whereUuid('campaign');
        Route::post('audit/campaigns/{campaign}/certificate', [AssetAuditController::class, 'generateCertificate'])->whereUuid('campaign');
    });

    // Module 22 Phase 1: Student Portal (Academic Dashboard, Routine, Attendance, Upcoming Exam & Homework)
    Route::prefix('student-portal')->group(function () {
        Route::get('meta', [StudentPortalController::class, 'meta']);
        Route::get('dashboard', [StudentPortalController::class, 'dashboard']);
        Route::get('routine/today', [StudentPortalController::class, 'routineToday']);
        Route::get('routine/weekly', [StudentPortalController::class, 'routineWeekly']);
        Route::get('routine/changes', [StudentPortalController::class, 'routineChanges']);
        Route::get('attendance', [StudentPortalController::class, 'attendance']);
        Route::get('attendance/calendar', [StudentPortalController::class, 'attendanceCalendar']);
        Route::get('attendance/trend', [StudentPortalController::class, 'attendanceTrend']);
        Route::get('exams/upcoming', [StudentPortalController::class, 'examsUpcoming']);
        Route::get('exams/calendar', [StudentPortalController::class, 'examsCalendar']);
        Route::get('exams/{schedule}/admit-card', [StudentPortalController::class, 'admitCard'])->whereUuid('schedule');
        Route::get('homework', [StudentPortalController::class, 'homeworkIndex']);
        Route::get('homework/calendar', [StudentPortalController::class, 'homeworkCalendar']);
        Route::get('homework/{homework}', [StudentPortalController::class, 'homeworkShow'])->whereUuid('homework');
        Route::post('homework/{homework}/save-draft', [StudentPortalController::class, 'homeworkSaveDraft'])->whereUuid('homework');
        Route::post('homework/{homework}/submit', [StudentPortalController::class, 'homeworkSubmit'])->whereUuid('homework');
    });

});

// Module 11: Public OPAC (School Website) — tenant slug/UUID দিয়ে resolve হয়,
// LibrarySetting::opac_public_enabled true হলে guest users search/detail দেখতে পারবে
Route::prefix('public/library/{tenant}/opac')->group(function () {
    Route::get('search', [LibraryPublicOpacController::class, 'search']);
    Route::get('suggest', [LibraryPublicOpacController::class, 'suggest']);
    Route::get('popular-searches', [LibraryPublicOpacController::class, 'popularSearches']);
    Route::get('books/{book}', [LibraryPublicOpacController::class, 'showBook'])->whereUuid('book');
    Route::get('books/{book}/reviews', [LibraryPublicOpacController::class, 'bookReviews'])->whereUuid('book');
    Route::get('books/{book}/similar', [LibraryPublicOpacController::class, 'similarBooks'])->whereUuid('book');
});

// Module 19 Phase 1: Public Alumni Email Verification (no login required)
Route::get('v1/alumni/verify/email/{token}', [PublicAlumniVerificationController::class, 'verifyEmail']);

// Module 19 Phase 2: Public Alumni Portal Authentication (no login required)
Route::prefix('v1/alumni/auth')->group(function () {
    Route::get('meta', [PublicAlumniAuthController::class, 'meta']);
    Route::get('activation-status', [PublicAlumniAuthController::class, 'activationStatus']);
    Route::get('activate', [PublicAlumniAuthController::class, 'activationStatus']);
    Route::post('activate', [PublicAlumniAuthController::class, 'activate']);
    Route::post('resend-activation', [PublicAlumniAuthController::class, 'resendActivation']);
    Route::post('login', [PublicAlumniAuthController::class, 'login']);
    Route::post('login/otp/request', [PublicAlumniAuthController::class, 'requestLoginOtp']);
    Route::post('login/otp/verify', [PublicAlumniAuthController::class, 'verifyLoginOtp']);
    Route::post('login/two-factor/verify', [PublicAlumniAuthController::class, 'verifyTwoFactor']);
    Route::post('login/google', [PublicAlumniAuthController::class, 'googleLogin']);
    Route::post('login/facebook', [PublicAlumniAuthController::class, 'facebookLogin']);
    Route::post('forgot-password', [PublicAlumniAuthController::class, 'forgotPassword']);
    Route::get('reset-password', [PublicAlumniAuthController::class, 'resetPasswordStatus']);
    Route::post('reset-password', [PublicAlumniAuthController::class, 'resetPassword']);
    Route::post('reactivate', [PublicAlumniAuthController::class, 'reactivate']);
});

// Module 19 Phase 3: Public Alumni Donations (no login required)
Route::prefix('public/alumni/{tenant}/donations')->group(function () {
    Route::get('meta', [PublicAlumniDonationController::class, 'meta']);
    Route::get('campaigns/featured', [PublicAlumniDonationController::class, 'featuredCampaigns']);
    Route::get('campaigns/recurring', [PublicAlumniDonationController::class, 'recurringCampaigns']);
    Route::get('campaigns', [PublicAlumniDonationController::class, 'campaigns']);
    Route::get('campaigns/{campaign}/updates', [PublicAlumniDonationController::class, 'campaignUpdates']);
    Route::get('campaigns/{campaign}/share-links', [PublicAlumniDonationController::class, 'campaignShareLinks']);
    Route::post('campaigns/{campaign}/share', [PublicAlumniDonationController::class, 'campaignShare']);
    Route::get('campaigns/{campaign}/donors', [PublicAlumniDonationController::class, 'campaignDonors']);
    Route::get('campaigns/{campaign}/fund-reports', [PublicAlumniDonationController::class, 'campaignFundReports']);
    Route::post('campaigns/{campaign}/donate', [PublicAlumniDonationController::class, 'campaignDonate']);
    Route::get('campaigns/{campaign}', [PublicAlumniDonationController::class, 'campaignShow']);
    Route::post('donate', [PublicAlumniDonationController::class, 'donate']);
    Route::get('fund-reports', [PublicAlumniDonationController::class, 'fundReports']);
    Route::get('fund-reports/{report}', [PublicAlumniDonationController::class, 'fundReportShow'])->whereUuid('report');
});
Route::get('v1/alumni/donations/receipts/verify/{code}', [PublicAlumniDonationController::class, 'verifyReceipt'])->where('code', '.*');

// Module 19 Phase 4: Public Alumni Engagement (no login required)
Route::prefix('public/alumni/{tenant}/engagement')->group(function () {
    Route::get('meta', [PublicAlumniEngagementController::class, 'meta']);
    Route::get('newsletters', [PublicAlumniEngagementController::class, 'newsletters']);
    Route::post('newsletters/unsubscribe', [PublicAlumniEngagementController::class, 'newsletterUnsubscribe']);
    Route::post('newsletters/{newsletter}/track-open', [PublicAlumniEngagementController::class, 'newsletterTrackOpen']);
    Route::post('newsletters/{newsletter}/track-click', [PublicAlumniEngagementController::class, 'newsletterTrackClick']);
    Route::get('newsletters/{newsletter}/share-links', [PublicAlumniEngagementController::class, 'newsletterShareLinks']);
    Route::post('newsletters/{newsletter}/share', [PublicAlumniEngagementController::class, 'newsletterShare']);
    Route::get('newsletters/{newsletter}', [PublicAlumniEngagementController::class, 'newsletterShow']);
    Route::get('reunions', [PublicAlumniEngagementController::class, 'reunions']);
    Route::get('reunions/{reunion}/photos', [PublicAlumniEngagementController::class, 'reunionPhotos']);
    Route::get('reunions/{reunion}/memories', [PublicAlumniEngagementController::class, 'reunionMemories']);
    Route::get('reunions/{reunion}', [PublicAlumniEngagementController::class, 'reunionShow']);
    Route::get('stories/featured', [PublicAlumniEngagementController::class, 'storiesFeatured']);
    Route::get('stories/most-read', [PublicAlumniEngagementController::class, 'storiesMostRead']);
    Route::get('stories', [PublicAlumniEngagementController::class, 'stories']);
    Route::post('stories/{story}/react', [PublicAlumniEngagementController::class, 'storyReact']);
    Route::get('stories/{story}/comments', [PublicAlumniEngagementController::class, 'storyComments']);
    Route::post('stories/{story}/comments', [PublicAlumniEngagementController::class, 'storyComment']);
    Route::get('stories/{story}/share-links', [PublicAlumniEngagementController::class, 'storyShareLinks']);
    Route::post('stories/{story}/share', [PublicAlumniEngagementController::class, 'storyShare']);
    Route::get('stories/{story}', [PublicAlumniEngagementController::class, 'storyShow']);
    Route::get('mentorship/programs', [PublicAlumniEngagementController::class, 'mentorshipPrograms']);
    Route::get('mentorship/mentors', [PublicAlumniEngagementController::class, 'mentors']);
    Route::get('mentorship/mentors/{mentor}', [PublicAlumniEngagementController::class, 'mentorShow'])->whereUuid('mentor');
});

// Module 18 Phase 3: Public Certificate Verification Portal (no login required)
Route::prefix('v1/certificates/verify')->group(function () {
    Route::post('/', [PublicCertificateVerificationController::class, 'verify']);
    Route::post('report', [PublicCertificateVerificationController::class, 'report']);
    Route::get('{number}/offline', [PublicCertificateVerificationController::class, 'offlineSnapshot'])->where('number', '.*');
    Route::get('{number}', [PublicCertificateVerificationController::class, 'verifyNumber'])->where('number', '.*');
});

// Module 18 Phase 4: Public Digital Certificate Portfolio (no login required)
Route::prefix('v1/portfolio')->group(function () {
    Route::get('private/{token}', [PublicCertificatePortfolioController::class, 'privateShow']);
    Route::post('private/{token}/unlock', [PublicCertificatePortfolioController::class, 'unlock']);
    Route::get('{identifier}', [PublicCertificatePortfolioController::class, 'show'])->where('identifier', '.*');
});

// Module 18 Phase 4: Public Blockchain Certificate Verification (no login required)
Route::prefix('v1/certificates/blockchain')->group(function () {
    Route::get('verify/{number}', [PublicCertificateBlockchainController::class, 'verify'])->where('number', '.*');
});

// Module 15: Public Event Volunteer Certificate Verification (no login required)
Route::get('public/events/certificate/{code}', [PublicEventVolunteerController::class, 'verifyCertificate'])->where('code', '.*');

// Module 17: Public Student Health Emergency Page (QR scan, no login required)
Route::get('public/health/emergency/{token}', [PublicHealthEmergencyController::class, 'emergency']);

// Module 15: Public Event Registration (School Website - no login required)
Route::prefix('public/events/{tenant}')->group(function () {
    Route::get('form/{token}', [PublicEventRegistrationController::class, 'showForm']);
    Route::post('form/{token}/register', [PublicEventRegistrationController::class, 'register']);
    Route::get('form/{token}/status/{registrationNumber}', [PublicEventRegistrationController::class, 'status']);
    Route::post('form/{token}/status/{registrationNumber}/confirm-waiting', [PublicEventRegistrationController::class, 'confirmWaiting']);

    // Public ticket sales
    Route::get('tickets/{event}', [PublicEventTicketController::class, 'showEvent']);
    Route::post('tickets/{event}/purchase', [PublicEventTicketController::class, 'purchase']);
    Route::get('tickets/{event}/orders/{orderNumber}', [PublicEventTicketController::class, 'orderStatus']);
    Route::post('tickets/{event}/orders/{orderNumber}/retry-payment', [PublicEventTicketController::class, 'retryPayment']);

    // Public volunteer recruitment
    Route::get('volunteer/{token}', [PublicEventVolunteerController::class, 'showRecruitment']);
    Route::post('volunteer/{token}/apply', [PublicEventVolunteerController::class, 'apply']);

    // Public feedback form
    Route::get('feedback/{token}', [PublicEventFeedbackController::class, 'showForm']);
    Route::post('feedback/{token}', [PublicEventFeedbackController::class, 'submit']);
});

// Third-party API key gateway — X-Api-Key header দিয়ে authenticate হয়,
// প্রতিটি call api_logs এ log হয় (module scope/rate limit/IP restriction সহ),
// write request গুলো audit log এও যায় (action-level safety net)
// auth:sanctum এর বাইরে — third-party কাছে user token নেই
Route::middleware(['auth.apikey', 'audit:settings'])->prefix('external')->group(function () {
    Route::get('/ping', [ApiKeyManagementController::class, 'ping']);
    // Module 18 Phase 3: Third-party Certificate Verification API
    Route::post('/certificates/verify', [ExternalCertificateVerificationController::class, 'verify']);
    Route::get('/certificates/verify/{number}', [ExternalCertificateVerificationController::class, 'verifyNumber'])->where('number', '.*');
});





