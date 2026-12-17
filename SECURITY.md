# Security Tracker — Jadeed Rifah Rehab ERP

Status: `Todo` | `In Progress` | `Done` | `Later`  
Code/app security only (server hardening is separate).  
Update this file whenever a security item is implemented, partially applied, or deferred.

## Must (do alongside development)

| # | Item | Status | Where applied | Notes |
|---|------|--------|---------------|-------|
| 1 | Auth on every protected API | Done | `routes/api.php` | `/me` `/logout` require Sanctum |
| 2 | RBAC / permission check per action | Done | `module:` + `admin` middleware | Module gates per role; patient approve/reject admin; petty/facility void = admin-finance; staff-activity + audit-logs = admin; patient-costs / OPD assign = admin; OPD fee = assigned doctor; OPD invoice/pay = finance; DM/messages = any authenticated staff (own threads only) |
| 3 | Backend input validation | Done | AuthController login | Validate email/password |
| 4 | SQL injection prevention (ORM/prepared) | Done | Eloquent queries | No raw unsafe SQL |
| 5 | XSS prevention | Done | React UI (no raw HTML inject) | No `dangerouslySetInnerHTML` |
| 6 | Password hashing | Done | User model cast + seeder | bcrypt hashed; plaintext only at create/regenerate (one-time UI) |
| 7 | Secrets only in `.env` | Done | backend `.env` | DB/app secrets not in code |
| 8 | Mass assignment protection | Done | User/Role fillable | Explicit fields only |
| 9 | Upload security (type/size whitelist) | Done | `SecureUpload` | jpg/png/webp (+pdf for bills) max **40 MB**; GD resize for photos; mime+max rules on all upload endpoints |
| 10 | HTTPS + secure cookies/tokens | Later | — | Production deploy |
| 11 | Session timeout + login rate limit | Done | AuthContext + facility settings + `RoleLoginGuard` | Idle timeout calls logout (releases lock); login throttle:10,1; nurse/dispenser/cook single concurrent login |
| 12 | Careful token/sensitive storage on client | Done | sessionStorage token (per-tab) | No shared-tab role takeover; no clinical notes stored |
| 13 | Safe production errors | Done | `bootstrap/app.php` | API hides stack when `APP_DEBUG=false` |
| 14 | No hard-delete of sensitive records | Done | patients archive; ledger void; staff deactivate | Patients soft-archive; account/petty/facility void; staff End employment → inactive + `staff_inactive_periods` (row kept; certificate OK; experience excludes gaps). Staff SMS delete is intentional permanent wipe of own messages only |
| 15 | Audit log for important actions | Done | `Audit` + Settings page | login/logout, patient, admission, payment, void, archive, user deactivate/reactivate (+canteen dues gate/notify), discharge (+plan/canteen clearance notify), settings, petty create/void, self profile update, audit CSV export, fee package create/update, plan extension request/approve/reject, admin backup download |

## Should

| # | Item | Status | Where applied | Notes |
|---|------|--------|---------------|-------|
| 16 | CSRF / API token hardening | Done | Sanctum API tokens | Bearer token API |
| 17 | Clinical vs finance data isolation | Done | role module sets + route gates | Finance → billing only; clinical roles lack accounts/admin-finance; void = admin-finance |
| 18 | Export permission + export log | Done | `AuditLogController::export` + `BackupController::download` | Admin + module:logs CSV export; Admin Settings manual full backup zip (DB + uploads) streamed to client, not kept on server; `Audit::log('backup.download')` |
| 19 | Dependency vulnerability checks | Done | frontend `npm audit` | Frontend: 0 vulnerabilities (omit=dev, 2026-11-25). Re-run `npm audit` / `composer audit` periodically on deploy machine |

## Later

| # | Item | Status | Notes |
|---|------|--------|-------|
| 20 | MFA for Owner/Admin | Later | After core auth stable |
| 21 | Field-level encryption at rest (selected) | Later | Highest-sensitivity fields if needed |
| 22 | Suspicious login / anomaly alerts | Later | After monitoring basics exist |

## Summary

- Must remaining: 0 Todo / 0 In Progress (1 Later: HTTPS)
- Should remaining: 0
- Later: 3 (MFA, field encryption, anomaly alerts) + HTTPS
- Last updated: 2026-12-05 (admin manual backup download on Settings)
