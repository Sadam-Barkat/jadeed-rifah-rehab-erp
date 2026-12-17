export const ROLES = [
  'Admin',
  'Receptionist',
  'Gatekeeper',
  'Consultant Psychiatrist',
  'Medical Officer',
  'Nurse',
  'Finance',
  'Dispenser',
  'Inventory Manager',
  'Cook',
  'Canteen',
  'Clinical Psychologist',
  'Maulana',
  'Security Guard',
  'Cleaner',
]

/** Staff types with attendance only (no app login). */
export const ATTENDANCE_ONLY_ROLE_SLUGS = ['security-guard', 'cleaner']

export function isAttendanceOnlyRole(slug) {
  return ATTENDANCE_ONLY_ROLE_SLUGS.includes(String(slug || ''))
}

/**
 * Admin sidebar only — overview tabs + management (not operational CRUD).
 * Order = daily workflow: patients → money → stock → gate → people → system.
 */
export const ADMIN_NAV = [
  { id: 'owner-dashboard', name: 'Overview', path: '/app/owner-dashboard' },
  { id: 'admin-patients', name: 'Patients & Beds', path: '/app/admin/patients-beds' },
  { id: 'admin-patient-costs', name: 'Patient costs', path: '/app/admin/patient-costs' },
  { id: 'admin-opd-slip', name: 'OPD slips', path: '/app/admin/opd-slip' },
  { id: 'admin-finance', name: 'Billing & Finance', path: '/app/admin/finance' },
  { id: 'admin-fee-plans', name: 'Fee plans', path: '/app/admin/fee-plans' },
  { id: 'admin-salary', name: 'Salary slips', path: '/app/admin/salary-slips' },
  { id: 'admin-pharmacy', name: 'Dispenser', path: '/app/admin/pharmacy' },
  { id: 'admin-inventory', name: 'Inventory', path: '/app/admin/inventory' },
  { id: 'admin-visitors', name: 'Visitors', path: '/app/admin/visitors' },
  { id: 'admin-gate-pass', name: 'Gate passes', path: '/app/admin/gate-pass' },
  { id: 'admin-staff', name: 'Staff', path: '/app/admin/staff' },
  { id: 'admin-staff-activity', name: 'Staff activity', path: '/app/admin/staff-activity' },
  { id: 'monthly-report', name: 'Monthly report', path: '/app/monthly-report' },
  { id: 'users', name: 'Management', path: '/app/management' },
  { id: 'settings', name: 'Settings', path: '/app/settings' },
  { id: 'logs', name: 'Logs', path: '/app/logs' },
]

/** Staff / role operational modules (shown by role permissions). */
export const MODULES = [
  { id: 'reception', name: 'Reception desk', path: '/app/reception', group: 'Patient Care' },
  { id: 'registration', name: 'Patient Registration', path: '/app/registration', group: 'Patient Care' },
  { id: 'admission', name: 'Patient Admission', path: '/app/admission', group: 'Patient Care' },
  { id: 'patients', name: 'Patients', path: '/app/patients', group: 'Patient Care' },
  { id: 'beds', name: 'Beds', path: '/app/beds', group: 'Patient Care' },
  { id: 'medical-records', name: 'Medical Records', path: '/app/medical-records', group: 'Patient Care' },
  { id: 'doctors', name: 'Doctor Rounds', path: '/app/doctors', group: 'Patient Care' },
  { id: 'nursing', name: 'Nursing', path: '/app/nursing', group: 'Patient Care' },
  { id: 'psychology', name: 'Psychology', path: '/app/psychology', group: 'Patient Care' },
  { id: 'spiritual', name: 'Spiritual guidance', path: '/app/maulana', group: 'Patient Care' },
  { id: 'treatment', name: 'Treatment', path: '/app/treatment', group: 'Patient Care' },
  { id: 'discharge', name: 'Discharge', path: '/app/discharge', group: 'Patient Care' },
  { id: 'pharmacy', name: 'Pharmacy', path: '/app/pharmacy', group: 'Clinical' },
  { id: 'billing', name: 'Billing & Finance', path: '/app/billing', group: 'Finance' },
  { id: 'accounts', name: 'Accounts', path: '/app/accounts', group: 'Finance' },
  { id: 'reports', name: 'Reports', path: '/app/reports', group: 'Finance' },
  { id: 'inventory', name: 'Inventory', path: '/app/inventory', group: 'Operations' },
  { id: 'canteen', name: 'Canteen', path: '/app/canteen', group: 'Operations' },
  { id: 'visitors', name: 'Gate Visitors', path: '/app/visitors', group: 'Operations' },
]

export const MODULE_GROUPS = [
  'Patient Care',
  'Clinical',
  'Finance',
  'Operations',
]
