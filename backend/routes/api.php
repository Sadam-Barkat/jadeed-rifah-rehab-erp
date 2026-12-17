<?php

use App\Http\Controllers\Api\AccountEntryController;
use App\Http\Controllers\Api\AdmissionController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\BedController;
use App\Http\Controllers\Api\CanteenItemController;
use App\Http\Controllers\Api\CanteenSaleController;
use App\Http\Controllers\Api\DischargeController;
use App\Http\Controllers\Api\DoctorController;
use App\Http\Controllers\Api\DoctorRoundController;
use App\Http\Controllers\Api\FacilityBillController;
use App\Http\Controllers\Api\FeePackageController;
use App\Http\Controllers\Api\FeePlanController;
use App\Http\Controllers\Api\PlanExtensionController;
use App\Http\Controllers\Api\InventoryItemController;
use App\Http\Controllers\Api\InventoryMovementController;
use App\Http\Controllers\Api\InventoryUsageSlipController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\KitchenMenuController;
use App\Http\Controllers\Api\MedicalRecordController;
use App\Http\Controllers\Api\MedicineController;
use App\Http\Controllers\Api\MedicineDispenseController;
use App\Http\Controllers\Api\MedicineMovementController;
use App\Http\Controllers\Api\MaulanaSessionController;
use App\Http\Controllers\Api\MedicinePrescriptionController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\NursingNoteController;
use App\Http\Controllers\Api\PatientController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\OwnerDrawController;
use App\Http\Controllers\Api\PettyExpenseController;
use App\Http\Controllers\Api\PsychologySessionController;
use App\Http\Controllers\Api\MonthlyReportController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SalarySlipController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\StaffActivityController;
use App\Http\Controllers\Api\StockRequestController;
use App\Http\Controllers\Api\DirectMessageController;
use App\Http\Controllers\Api\TreatmentPlanController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VisitorLogController;
use App\Http\Controllers\Api\GatePassController;
use App\Http\Controllers\Api\PatientCostController;
use App\Http\Controllers\Api\OpdSlipController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::put('/me/account', [AuthController::class, 'updateAccount']);
    Route::post('/me/profile', [AuthController::class, 'updateProfile']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/attendance/day', [AttendanceController::class, 'day']);
    Route::middleware('module:visitors')->group(function () {
        Route::post('/attendance/gate-check-in', [AttendanceController::class, 'gateCheckIn']);
    });

    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::get('/notifications/stock-receipts/{movement}', [NotificationController::class, 'stockReceipt']);
        Route::get('/notifications/medicine-receipts/{movement}', [NotificationController::class, 'medicineReceipt']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead']);

    Route::get('/messages/contacts', [DirectMessageController::class, 'contacts']);
    Route::get('/messages/inbox', [DirectMessageController::class, 'inbox']);
    Route::get('/messages/unread-count', [DirectMessageController::class, 'unreadCount']);
    Route::post('/messages/read-all', [DirectMessageController::class, 'readAll']);
    Route::get('/messages/with/{user}', [DirectMessageController::class, 'thread']);
    Route::get('/messages/with/{user}/mine', [DirectMessageController::class, 'myMessagesForPeer']);
    Route::delete('/messages/with/{user}/mine', [DirectMessageController::class, 'destroyMineForPeer']);
    Route::post('/messages', [DirectMessageController::class, 'store']);
    Route::delete('/messages/{directMessage}', [DirectMessageController::class, 'destroy']);

    Route::middleware('module:registration,patients,admission')->group(function () {
        Route::get('/patients/check-duplicate', [PatientController::class, 'checkDuplicate']);
        Route::get('/patients', [PatientController::class, 'index']);
        Route::post('/patients', [PatientController::class, 'store']);
        Route::get('/patients/{patient}', [PatientController::class, 'show']);
        Route::put('/patients/{patient}', [PatientController::class, 'update']);
    });

    Route::middleware(['module:patients,registration', 'admin'])->group(function () {
        Route::post('/patients/{patient}/approve', [PatientController::class, 'approve']);
        Route::post('/patients/{patient}/reject', [PatientController::class, 'reject']);
        Route::delete('/patients/{patient}', [PatientController::class, 'destroy']);
    });

    Route::middleware('module:beds,admission,patients')->group(function () {
        Route::get('/beds/available', [BedController::class, 'available']);
    });

    Route::middleware('module:beds,admission')->group(function () {
        Route::get('/beds', [BedController::class, 'index']);
        Route::patch('/beds/{bed}/status', [BedController::class, 'updateStatus']);
    });

    Route::middleware('module:admission,patients,medical-records,nursing,treatment,discharge,pharmacy,billing,visitors,doctors,psychology,spiritual')->group(function () {
        Route::get('/admissions', [AdmissionController::class, 'index']);
        Route::get('/admissions/{admission}', [AdmissionController::class, 'show']);
    });

    Route::middleware('module:psychology,patients')->group(function () {
        Route::get('/psychology-sessions', [PsychologySessionController::class, 'index']);
        Route::post('/psychology-sessions', [PsychologySessionController::class, 'store']);
        Route::post('/psychology-sessions/mark-done', [PsychologySessionController::class, 'markDone']);
        Route::get('/psychology-sessions/{psychologySession}', [PsychologySessionController::class, 'show']);
    });

    Route::middleware('module:spiritual,patients')->group(function () {
        Route::get('/maulana-sessions', [MaulanaSessionController::class, 'index']);
        Route::post('/maulana-sessions', [MaulanaSessionController::class, 'store']);
        Route::post('/maulana-sessions/mark-done', [MaulanaSessionController::class, 'markDone']);
        Route::get('/maulana-sessions/{maulanaSession}', [MaulanaSessionController::class, 'show']);
    });

    Route::middleware('module:admission,patients')->group(function () {
        Route::post('/admissions', [AdmissionController::class, 'store']);
    });

    Route::middleware('module:doctors,medical-records,patients,pharmacy')->group(function () {
        Route::get('/doctors', [DoctorController::class, 'index']);
    });

    Route::middleware('module:doctors,medical-records,patients')->group(function () {
        Route::post('/doctors', [DoctorController::class, 'store']);
        Route::get('/doctors/{doctor}', [DoctorController::class, 'show']);
        Route::put('/doctors/{doctor}', [DoctorController::class, 'update']);
        Route::get('/doctor-rounds', [DoctorRoundController::class, 'index']);
        Route::post('/doctor-rounds', [DoctorRoundController::class, 'store']);
        Route::get('/doctor-rounds/{doctorRound}', [DoctorRoundController::class, 'show']);
    });

    Route::middleware('module:treatment,discharge,patients')->group(function () {
        Route::get('/treatment-plans', [TreatmentPlanController::class, 'index']);
        Route::post('/treatment-plans', [TreatmentPlanController::class, 'store']);
        Route::get('/treatment-plans/{treatmentPlan}', [TreatmentPlanController::class, 'show']);
        Route::put('/treatment-plans/{treatmentPlan}', [TreatmentPlanController::class, 'update']);
    });

    Route::middleware('module:discharge,admission,patients,billing,admin-finance')->group(function () {
        Route::get('/discharges/clearance/{admission}', [DischargeController::class, 'clearance']);
    });

    Route::middleware('module:discharge,admission,patients')->group(function () {
        Route::get('/discharges', [DischargeController::class, 'index']);
        Route::get('/discharges/board', [DischargeController::class, 'board']);
        Route::post('/discharges/request', [DischargeController::class, 'requestDischarge']);
        Route::post('/discharges/notify-finance', [DischargeController::class, 'notifyFinance']);
        Route::post('/discharges/notify-canteen', [DischargeController::class, 'notifyCanteen']);
        Route::post('/discharges', [DischargeController::class, 'store']);
        Route::get('/discharges/{discharge}', [DischargeController::class, 'show']);
    });

    Route::middleware('module:medical-records,nursing,patients')->group(function () {
        Route::get('/medical-records', [MedicalRecordController::class, 'index']);
        Route::post('/medical-records', [MedicalRecordController::class, 'store']);
        Route::get('/medical-records/{medicalRecord}', [MedicalRecordController::class, 'show']);
        Route::put('/medical-records/{medicalRecord}', [MedicalRecordController::class, 'update']);
    });

    Route::middleware('module:nursing,medical-records,patients')->group(function () {
        Route::get('/nursing-notes', [NursingNoteController::class, 'index']);
        Route::post('/nursing-notes', [NursingNoteController::class, 'store']);
        Route::get('/nursing-notes/{nursingNote}', [NursingNoteController::class, 'show']);
    });

    // Medicines are Pharmacy-only (not Inventory). Read access for clinical roles.
    Route::middleware('module:pharmacy,nursing,patients,doctors,medical-records')->group(function () {
        Route::get('/medicines', [MedicineController::class, 'index']);
        Route::get('/medicines/expired', [MedicineController::class, 'expired']);
        Route::get('/medicine-dispenses', [MedicineDispenseController::class, 'index']);
        Route::get('/medicine-prescriptions', [MedicinePrescriptionController::class, 'index']);
        Route::get('/medicine-prescriptions/{medicinePrescription}', [MedicinePrescriptionController::class, 'show']);
    });

    Route::middleware('module:doctors,medical-records,nursing,pharmacy')->group(function () {
        Route::get('/staff/nurses', [MedicinePrescriptionController::class, 'nurses']);
    });

    Route::middleware('module:doctors,medical-records')->group(function () {
        Route::post('/medicine-prescriptions', [MedicinePrescriptionController::class, 'store']);
    });

    Route::middleware('module:pharmacy')->group(function () {
        Route::post('/medicines', [MedicineController::class, 'store']);
        Route::post('/medicines/batch', [MedicineController::class, 'storeBatch']);
        Route::put('/medicines/{medicine}', [MedicineController::class, 'update']);
        Route::get('/medicine-movements', [MedicineMovementController::class, 'index']);
        Route::post('/medicine-movements', [MedicineMovementController::class, 'store']);
        Route::post('/medicine-dispenses', [MedicineDispenseController::class, 'store']);
        Route::post('/medicine-prescriptions/{medicinePrescription}/dispense', [MedicinePrescriptionController::class, 'dispense']);
    });

    Route::middleware('module:nursing')->group(function () {
        Route::post('/medicine-prescriptions/{medicinePrescription}/administer', [MedicinePrescriptionController::class, 'administer']);
    });

    // Active fee plans for registration / admission / billing pickers
    Route::get('/fee-packages', [FeePackageController::class, 'index']);

    Route::middleware('module:billing,accounts')->group(function () {
        Route::get('/invoices/needing', [InvoiceController::class, 'needingInvoice']);
        Route::get('/invoices', [InvoiceController::class, 'index']);
        Route::post('/invoices', [InvoiceController::class, 'store']);
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
        Route::get('/fee-plans', [FeePlanController::class, 'index']);
        Route::get('/fee-plans/{feePlan}', [FeePlanController::class, 'show']);
        Route::post('/fee-plans', [FeePlanController::class, 'store']);
        Route::get('/payments', [PaymentController::class, 'index']);
        Route::post('/payments', [PaymentController::class, 'store']);
        Route::get('/plan-extensions/eligible', [PlanExtensionController::class, 'eligible']);
        Route::get('/plan-extensions', [PlanExtensionController::class, 'index']);
        Route::post('/plan-extensions', [PlanExtensionController::class, 'store']);
        Route::get('/plan-extensions/{planExtension}', [PlanExtensionController::class, 'show']);
    });

    // Payment detail (proof) — finance/admin + assigned OPD doctor (read-only for doctors).
    Route::middleware('module:billing,accounts,admin-finance,doctors')->group(function () {
        Route::get('/payments/{payment}', [PaymentController::class, 'show']);
    });

    Route::middleware('admin')->group(function () {
        Route::post('/fee-packages', [FeePackageController::class, 'store']);
        Route::put('/fee-packages/{feePackage}', [FeePackageController::class, 'update']);
        Route::post('/fee-plans/{feePlan}/approve', [FeePlanController::class, 'approve']);
        Route::post('/fee-plans/{feePlan}/reject', [FeePlanController::class, 'reject']);
        Route::post('/payments/{payment}/approve', [PaymentController::class, 'approve']);
        Route::post('/payments/{payment}/reject', [PaymentController::class, 'reject']);
        Route::get('/admin/plan-extensions', [PlanExtensionController::class, 'index']);
        Route::post('/plan-extensions/{planExtension}/approve', [PlanExtensionController::class, 'approve']);
        Route::post('/plan-extensions/{planExtension}/reject', [PlanExtensionController::class, 'reject']);
        Route::post('/stock-requests/{stockRequest}/approve-purchase', [StockRequestController::class, 'approvePurchase']);
        Route::post('/stock-requests/{stockRequest}/confirm-bill', [StockRequestController::class, 'confirmBill']);
        Route::post('/stock-requests/{stockRequest}/reject', [StockRequestController::class, 'reject']);
    });

    // Stock purchase requests (pharmacy / inventory / kitchen / canteen)
    Route::middleware('module:pharmacy,inventory,canteen,admin-pharmacy,admin-inventory,admin-finance')->group(function () {
        Route::get('/stock-requests', [StockRequestController::class, 'index']);
        Route::get('/stock-requests/{stockRequest}', [StockRequestController::class, 'show']);
    });
    Route::middleware('module:pharmacy,inventory,canteen')->group(function () {
        Route::post('/stock-requests', [StockRequestController::class, 'store']);
        Route::put('/stock-requests/{stockRequest}', [StockRequestController::class, 'update']);
        Route::post('/stock-requests/{stockRequest}/submit', [StockRequestController::class, 'submit']);
        Route::post('/stock-requests/{stockRequest}/upload-bill', [StockRequestController::class, 'uploadBill']);
    });

    Route::middleware('module:visitors,patients')->group(function () {
        Route::get('/visitor-patients', [VisitorLogController::class, 'patients']);
        Route::get('/visitor-logs', [VisitorLogController::class, 'index']);
        Route::get('/visitor-directory', [VisitorLogController::class, 'directory']);
        Route::post('/visitor-logs', [VisitorLogController::class, 'store']);
        Route::get('/visitor-logs/{visitorLog}', [VisitorLogController::class, 'show']);
        Route::put('/visitor-logs/{visitorLog}', [VisitorLogController::class, 'update']);
    });

    Route::middleware('module:visitors,admin-gate-pass')->group(function () {
        Route::get('/gate-passes', [GatePassController::class, 'index']);
        Route::get('/gate-passes/lookup-staff', [GatePassController::class, 'lookupStaff']);
        Route::post('/gate-passes', [GatePassController::class, 'store']);
        Route::get('/gate-passes/{gatePass}', [GatePassController::class, 'show']);
        Route::post('/gate-passes/{gatePass}/issue', [GatePassController::class, 'issue']);
        Route::post('/gate-passes/{gatePass}/complete', [GatePassController::class, 'complete']);
    });

    // Stock in/out is Inventory Manager only (not Admin / Doctor / Pharmacist).
    Route::middleware('module:inventory')->group(function () {
        Route::get('/inventory-items', [InventoryItemController::class, 'index']);
        Route::post('/inventory-items', [InventoryItemController::class, 'store']);
        Route::put('/inventory-items/{inventoryItem}', [InventoryItemController::class, 'update']);
        Route::get('/inventory-movements', [InventoryMovementController::class, 'index']);
        Route::post('/inventory-movements', [InventoryMovementController::class, 'store']);
        Route::get('/inventory-usage-slips', [InventoryUsageSlipController::class, 'index']);
        Route::post('/inventory-usage-slips', [InventoryUsageSlipController::class, 'store']);
        Route::get('/inventory-usage-slips/{inventoryUsageSlip}', [InventoryUsageSlipController::class, 'show']);
        Route::get('/inventory-beds', [BedController::class, 'forInventory']);
    });

    // Canteen ops (write) — canteen role only.
    Route::middleware('module:canteen')->group(function () {
        Route::post('/canteen-items', [CanteenItemController::class, 'store']);
        Route::post('/canteen-items/receive', [CanteenItemController::class, 'receive']);
        Route::post('/canteen-sales', [CanteenSaleController::class, 'store']);
        Route::post('/canteen-sales/pay-account', [CanteenSaleController::class, 'payAccount']);
        Route::post('/canteen-sales/{canteenSale}/pay', [CanteenSaleController::class, 'pay']);
        Route::get('/canteen-buyers', [CanteenSaleController::class, 'buyers']);
    });

    // Canteen read — ops + finance/admin billing overview.
    Route::middleware('module:canteen,billing,admin-finance')->group(function () {
        Route::get('/canteen-items', [CanteenItemController::class, 'index']);
        Route::get('/canteen-sales', [CanteenSaleController::class, 'index']);
        Route::get('/canteen-sales/accounts', [CanteenSaleController::class, 'accounts']);
        Route::get('/canteen-sales/summary', [CanteenSaleController::class, 'summary']);
    });

    // Petty + facility bills + owner draws: billing/finance enters; admin via billing or admin-finance.
    Route::middleware('module:billing,accounts,admin-finance')->group(function () {
        Route::get('/petty-expenses', [PettyExpenseController::class, 'index']);
        Route::post('/petty-expenses', [PettyExpenseController::class, 'store']);
        Route::get('/facility-bills', [FacilityBillController::class, 'index']);
        Route::post('/facility-bills', [FacilityBillController::class, 'store']);
        Route::get('/owner-draws', [OwnerDrawController::class, 'index']);
        Route::post('/owner-draws', [OwnerDrawController::class, 'store']);
    });

    // Salary slips — Admin only.
    Route::middleware('module:admin-salary')->group(function () {
        Route::get('/salary-slips', [SalarySlipController::class, 'index']);
        Route::post('/salary-slips/generate', [SalarySlipController::class, 'generate']);
        Route::get('/salary-slips/{salarySlip}', [SalarySlipController::class, 'show']);
        Route::put('/salary-slips/{salarySlip}', [SalarySlipController::class, 'update']);
        Route::post('/salary-slips/{salarySlip}/pay', [SalarySlipController::class, 'markPaid']);
        Route::post('/salary-slips/{salarySlip}/void', [SalarySlipController::class, 'void']);
    });

    // Void only for admin (finance staff cannot delete/void entries).
    Route::middleware('module:admin-finance')->group(function () {
        Route::post('/petty-expenses/{pettyExpense}/void', [PettyExpenseController::class, 'void']);
        Route::post('/facility-bills/{facilityBill}/void', [FacilityBillController::class, 'void']);
        Route::post('/owner-draws/{ownerDraw}/void', [OwnerDrawController::class, 'void']);
    });

    Route::middleware('module:kitchen,inventory')->group(function () {
        Route::get('/kitchen-menus', [KitchenMenuController::class, 'index']);
        Route::post('/kitchen-menus', [KitchenMenuController::class, 'store']);
        Route::put('/kitchen-menus/{kitchenMenu}', [KitchenMenuController::class, 'update']);
    });

    Route::middleware('module:accounts,billing')->group(function () {
        Route::get('/account-entries', [AccountEntryController::class, 'index']);
        Route::post('/account-entries', [AccountEntryController::class, 'store']);
        Route::post('/account-entries/{accountEntry}/void', [AccountEntryController::class, 'void']);
    });

    Route::middleware('module:users')->group(function () {
        Route::get('/roles', [UserController::class, 'roles']);
        Route::get('/users', [UserController::class, 'index']);
        Route::get('/users/{user}', [UserController::class, 'show']);
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::post('/users/{user}', [UserController::class, 'update']); // multipart profile + photo
    });

    Route::middleware(['module:users', 'admin'])->group(function () {
        Route::delete('/users/{user}', [UserController::class, 'destroy']);
        Route::get('/users/{user}/canteen-clearance', [UserController::class, 'canteenClearance']);
        Route::post('/users/{user}/notify-canteen', [UserController::class, 'notifyCanteen']);
        Route::post('/users/{user}/deactivate', [UserController::class, 'deactivate']);
        Route::post('/users/{user}/reactivate', [UserController::class, 'reactivate']);
    });

    Route::get('/reports/filter-meta', [ReportController::class, 'filterMeta']);
    Route::get('/reports/stock-alerts', [ReportController::class, 'stockAlerts']);
    Route::get('/reports/dashboard', [ReportController::class, 'dashboard']);
    Route::get('/reports/monthly/meta', [MonthlyReportController::class, 'meta']);
    Route::get('/reports/monthly', [MonthlyReportController::class, 'show']);
    Route::middleware('admin')->group(function () {
        Route::get('/reports/staff-activity', [StaffActivityController::class, 'summary']);
    });

    Route::middleware('module:admin-patient-costs')->group(function () {
        Route::get('/patient-costs', [PatientCostController::class, 'index']);
    });

    Route::middleware('module:reception,registration,admin-opd-slip,doctors,billing')->group(function () {
        Route::get('/opd-slips', [OpdSlipController::class, 'index']);
        Route::get('/opd-slips/doctors', [OpdSlipController::class, 'doctors']);
        Route::post('/opd-slips', [OpdSlipController::class, 'store']);
        Route::get('/opd-slips/{opdSlip}', [OpdSlipController::class, 'show']);
        Route::post('/opd-slips/{opdSlip}/done', [OpdSlipController::class, 'done']);
        Route::post('/opd-slips/{opdSlip}/doctor-done', [OpdSlipController::class, 'doctorDone']);
        Route::post('/opd-slips/{opdSlip}/invoice', [OpdSlipController::class, 'createInvoice']);
    });
    Route::middleware('module:reports,owner-dashboard')->group(function () {
        Route::get('/reports/overview', [ReportController::class, 'overview']);
    });

    Route::middleware('module:settings,users')->group(function () {
        Route::get('/settings/facility', [SettingController::class, 'showFacility']);
        Route::put('/settings/facility', [SettingController::class, 'updateFacility']);
    });

    Route::middleware(['module:settings,users', 'admin'])->group(function () {
        Route::get('/settings/backup/download', [BackupController::class, 'download']);
    });

    Route::middleware(['module:logs,settings,users', 'admin'])->group(function () {
        Route::get('/audit-logs', [AuditLogController::class, 'index']);
        Route::get('/audit-logs/export', [AuditLogController::class, 'export']);
    });
});
