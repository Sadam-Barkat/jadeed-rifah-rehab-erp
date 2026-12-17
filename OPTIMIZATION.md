# Optimization Tracker — Jadeed Rifah Rehab ERP

Status: `Todo` | `In Progress` | `Done` | `Later`  
Update this file whenever optimization work is applied or skipped.

## Must (do alongside development)

| # | Item | Status | Where applied | Notes |
|---|------|--------|---------------|-------|
| 2 | Lazy loading (frontend) | Done | `frontend/src/App.jsx` | Route-level lazy + Suspense |
| 3 | Skeleton / shimmer loading | Done | Dashboard + patients pages | List/detail loading states |
| 4 | Database indexing | Done | patients + clinical + ops + audit_logs | audit action/module/created_at indexes |
| 5 | Slim API responses | Done | PatientController + ReportController | overview aggregates only needed KPIs |
| 8 | Avoid N+1 queries (Laravel eager load) | Done | Patient + DoctorRound + DM contacts/inbox | Aggregated message queries; staff activity eager loads |
| 13 | Inner scroll for growing lists | Done | Visitors + Staff + Patients + Inventory + Pharmacy + Nursing + Doctor vitals + Petty + Fees + Beds + Management + Reception + Gate + GatePass + Cook + Psych/Maulana + Messages + MedicinePicker + StockRequestPanel + FeePlansAdmin + KitchenUsePosPanel + AdminPatientCosts + OpdSlip + OwnerDraws | Users/Vitals/Fees/Beds wrapped in `scroll-panel`; stock request create lines + Done/Pending lists scroll; admin fee plans/extensions; kitchen POS items grid + use-bill lines share fixed viewport height with inner scroll; gate pass card grid; patient cost cards; OPD slip cards; admin owner-draw history cards |
| 14 | Search on expandable lists | Done | Same set as #13 | Debounced search; stock requests also year/month/date filters; admin fee plans + finance extension lists; gate pass name/code search; patient costs name/code; OPD slip search; owner draws search |

## Should (light alongside, deep polish later)

| # | Item | Status | Where applied | Notes |
|---|------|--------|---------------|-------|
| 1 | Cache management | Done | ReportController + StaffActivityController | filterMeta 60s; stockAlerts 30s; dashboard sections/scopes 30s; staff-activity summary 45s (TTL only) |
| 6 | Debounce search/filters | Done | PatientsPage + searchable lists | 350ms debounce pattern |
| 7 | Image/file optimization | Done | `SecureUpload` | Max 40 MB + mime whitelist; photos resize long edge ≤1600 + quality 80 via GD; bills/PDF unchanged |
| 11 | Code splitting | Done | Vite build chunks | Login/Dashboard/Module/Patient lazy chunks |
| 12 | Default pagination page size | Done | patients API/UI + main list APIs | default 20, max 50; small catalogs (beds/packages) remain full sets |

## Later (not required now)

| # | Item | Status | Notes |
|---|------|--------|-------|
| 9 | Auth/permission efficiency | Later | Optimize when role checks get heavy |
| 10 | Background jobs / queues | Later | PDF, email, heavy exports |

## Summary

- Must remaining: 0 Todo / 0 In Progress
- Should remaining: 0 Todo / 0 In Progress (#1 and #7 Done)
- Later: 2
- Last updated: 2026-12-17 (OPD doctor/finance/salary flow wired)
