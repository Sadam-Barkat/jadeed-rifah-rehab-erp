import { lazy, Suspense } from 'react'
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom'
import { Toaster } from 'sonner'
import { AuthProvider } from './context/AuthContext'
import AppLayout from './components/layout/AppLayout'
import HomeRedirect from './components/HomeRedirect'
import Skeleton from './components/ui/Skeleton'
import MessagesPage from './pages/messages/MessagesPage'

const LoginPage = lazy(() => import('./pages/LoginPage'))
const OwnerDashboard = lazy(() => import('./pages/OwnerDashboard'))
const RoleHomePage = lazy(() => import('./pages/homes/RoleHomePage'))
const RegistrationPage = lazy(() => import('./pages/patients/RegistrationPage'))
const ReceptionDeskPage = lazy(() => import('./pages/reception/ReceptionDeskPage'))
const PatientsPage = lazy(() => import('./pages/patients/PatientsPage'))
const PatientDetailPage = lazy(() => import('./pages/patients/PatientDetailPage'))
const BedsPage = lazy(() => import('./pages/beds/BedsPage'))
const AdmissionPage = lazy(() => import('./pages/admission/AdmissionPage'))
const TreatmentPage = lazy(() => import('./pages/treatment/TreatmentPage'))
const DischargePage = lazy(() => import('./pages/discharge/DischargePage'))
const MedicalRecordsPage = lazy(() => import('./pages/medical/MedicalRecordsPage'))
const DoctorsPage = lazy(() => import('./pages/doctors/DoctorsPage'))
const NursingPage = lazy(() => import('./pages/nursing/NursingPage'))
const MedicineSlipPage = lazy(() => import('./pages/nursing/MedicineSlipPage'))
const PsychologyPage = lazy(() => import('./pages/psychology/PsychologyPage'))
const MaulanaPage = lazy(() => import('./pages/maulana/MaulanaPage'))
const PharmacyPage = lazy(() => import('./pages/pharmacy/PharmacyPage'))
const PharmacyFulfillPage = lazy(() => import('./pages/pharmacy/PharmacyFulfillPage'))
const MedicineReceiptPage = lazy(() => import('./pages/pharmacy/MedicineReceiptPage'))
const BillingPage = lazy(() => import('./pages/billing/BillingPage'))
const FeeClearancePage = lazy(() => import('./pages/billing/FeeClearancePage'))
const PaymentApprovalPage = lazy(() => import('./pages/billing/PaymentApprovalPage'))
const FeePlanApprovalPage = lazy(() => import('./pages/billing/FeePlanApprovalPage'))
const VisitorsPage = lazy(() => import('./pages/visitors/VisitorsPage'))
const InventoryPage = lazy(() => import('./pages/inventory/InventoryPage'))
const InventoryReceiptPage = lazy(() => import('./pages/inventory/InventoryReceiptPage'))
const StockRequestApprovalPage = lazy(() => import('./pages/stock/StockRequestApprovalPage'))
const CanteenPage = lazy(() => import('./pages/canteen/CanteenPage'))
const AccountsPage = lazy(() => import('./pages/accounts/AccountsPage'))
const UsersPage = lazy(() => import('./pages/users/UsersPage'))
const StaffDetailPage = lazy(() => import('./pages/users/StaffDetailPage'))
const ManagementPage = lazy(() => import('./pages/management/ManagementPage'))
const AdminSectionPage = lazy(() => import('./pages/admin/AdminSectionPage'))
const FeePlansAdminPage = lazy(() => import('./pages/admin/FeePlansAdminPage'))
const AdminSalarySlipsPage = lazy(() => import('./pages/admin/AdminSalarySlipsPage'))
const AdminGatePassPage = lazy(() => import('./pages/admin/AdminGatePassPage'))
const AdminPatientCostsPage = lazy(() => import('./pages/admin/AdminPatientCostsPage'))
const AdminOpdSlipPage = lazy(() => import('./pages/admin/AdminOpdSlipPage'))
const StaffActivityPage = lazy(() => import('./pages/admin/StaffActivityPage'))
const ReportsPage = lazy(() => import('./pages/reports/ReportsPage'))
const MonthlyReportPage = lazy(() => import('./pages/reports/MonthlyReportPage'))
const SettingsPage = lazy(() => import('./pages/settings/SettingsPage'))
const LogsPage = lazy(() => import('./pages/logs/LogsPage'))

function RouteFallback() {
  return (
    <div className="page" style={{ padding: 24 }}>
      <Skeleton height={28} width="240px" />
      <Skeleton height={160} className="mt-3" />
        </div>
  )
}

export default function App() {
  return (
    <AuthProvider>
      <BrowserRouter>
        <Suspense fallback={<RouteFallback />}>
          <Routes>
            <Route path="/login" element={<LoginPage />} />
            <Route path="/app" element={<AppLayout />}>
              <Route index element={<HomeRedirect />} />
              <Route path="home/receptionist" element={<Navigate to="/app/reception" replace />} />
              <Route
                path="home/gatekeeper"
                element={<Navigate to="/app/visitors?tab=attendance" replace />}
              />
              <Route path="home/doctor" element={<RoleHomePage roleKey="doctor" />} />
              <Route path="home/nurse" element={<RoleHomePage roleKey="nurse" />} />
              <Route path="home/finance" element={<Navigate to="/app/billing" replace />} />
              <Route path="home/dispenser" element={<RoleHomePage roleKey="dispenser" />} />
              <Route path="home/pharmacist" element={<RoleHomePage roleKey="dispenser" />} />
              <Route path="home/inventory" element={<Navigate to="/app/inventory?tab=use" replace />} />
              <Route path="owner-dashboard" element={<OwnerDashboard />} />
              <Route path="admin/patients-beds" element={<AdminSectionPage section="patients" fallbackTitle="Patients & beds overview" />} />
              <Route path="admin/pharmacy" element={<AdminSectionPage section="pharmacy" fallbackTitle="Dispenser overview" />} />
              <Route path="admin/inventory" element={<AdminSectionPage section="inventory" fallbackTitle="Inventory overview" />} />
              <Route path="admin/finance" element={<AdminSectionPage section="finance" fallbackTitle="Billing & finance overview" />} />
              <Route path="admin/fee-plans" element={<FeePlansAdminPage />} />
              <Route path="admin/salary-slips" element={<AdminSalarySlipsPage />} />
              <Route path="admin/visitors" element={<AdminSectionPage section="visitors" fallbackTitle="Visitors overview" />} />
              <Route path="admin/gate-pass" element={<AdminGatePassPage />} />
              <Route path="admin/patient-costs" element={<AdminPatientCostsPage />} />
              <Route path="admin/opd-slip" element={<AdminOpdSlipPage />} />
              <Route path="admin/staff" element={<AdminSectionPage section="staff" fallbackTitle="Staff overview" />} />
              <Route path="admin/staff-activity" element={<StaffActivityPage />} />
              <Route path="messages" element={<MessagesPage />} />
              <Route path="reports" element={<ReportsPage />} />
              <Route path="monthly-report" element={<MonthlyReportPage />} />
              <Route path="settings" element={<SettingsPage />} />
              <Route path="logs" element={<LogsPage />} />
              <Route path="reception" element={<ReceptionDeskPage />} />
              <Route path="registration" element={<RegistrationPage />} />
              <Route path="patients" element={<PatientsPage />} />
              <Route path="patients/:id" element={<PatientDetailPage />} />
              <Route path="beds" element={<BedsPage />} />
              <Route path="admission" element={<AdmissionPage />} />
              <Route path="treatment" element={<TreatmentPage />} />
              <Route path="discharge" element={<DischargePage />} />
              <Route path="medical-records" element={<MedicalRecordsPage />} />
              <Route path="doctors" element={<DoctorsPage />} />
              <Route path="nursing" element={<NursingPage />} />
              <Route path="medicine-slips/:id" element={<MedicineSlipPage />} />
              <Route path="psychology" element={<PsychologyPage />} />
              <Route path="maulana" element={<MaulanaPage />} />
              <Route path="pharmacy" element={<PharmacyPage />} />
              <Route path="pharmacy/fulfill/:id" element={<PharmacyFulfillPage />} />
              <Route path="medicine-receipts/:id" element={<MedicineReceiptPage />} />
              <Route path="billing" element={<BillingPage />} />
              <Route path="fee-clearance/:admissionId" element={<FeeClearancePage />} />
              <Route path="payments/:id" element={<PaymentApprovalPage />} />
              <Route path="fee-plans/:id" element={<FeePlanApprovalPage />} />
              <Route path="visitors" element={<VisitorsPage />} />
              <Route path="inventory" element={<InventoryPage />} />
              <Route path="inventory-receipts/:id" element={<InventoryReceiptPage />} />
              <Route path="stock-requests/:id" element={<StockRequestApprovalPage />} />
              <Route path="canteen" element={<CanteenPage />} />
              <Route path="kitchen" element={<Navigate to="/app/inventory?tab=use" replace />} />
              <Route path="accounts" element={<AccountsPage />} />
              <Route path="users" element={<UsersPage />} />
              <Route path="users/:id" element={<StaffDetailPage />} />
              <Route path="management" element={<ManagementPage />} />
            </Route>
            <Route path="*" element={<Navigate to="/login" replace />} />
          </Routes>
        </Suspense>
        <Toaster richColors position="top-right" closeButton />
      </BrowserRouter>
    </AuthProvider>
  )
}
