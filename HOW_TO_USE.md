# Jadeed Rifah Rehab ERP — How To Use

Lean build for Jadeed Rifah rehab roles (phase by phase).

## Login — test in this order (seeded)

Logout after each role, then login the next. Same passwords as seeded.

| # | Role | Email | Password | Quick check |
|---|------|-------|----------|-------------|
| 1 | Admin | `admin@jadeed.local` | `Admin@123` | Overview tabs + Management Staff/Patients + Settings/Logs |
| 2 | Receptionist | `reception@jadeed.local` | `Reception@123` | Register → Pending → Assign bed → Admitted |
| 3 | Gatekeeper | `gate@jadeed.local` | `Gate@123` | Staff Attendance + Visitors |
| 4 | Consultant Psychiatrist | `psychiatrist@jadeed.local` | `Psychiatrist@123` | Vitals · Prescribe · Rounds · Discharge |
| 5 | Medical Officer | `mo@jadeed.local` | `MO@123` | Same clinical tabs (MO focus) |
| 6 | Nurse | `nurse@jadeed.local` | `Nurse@123` | Medicine slips · Given · Vitals |
| 7 | Finance | `finance@jadeed.local` | `Finance@123` | Fees & payments · Petty · Facility bills |
| 8 | Dispenser | `dispenser@jadeed.local` | `Dispenser@123` | Prescriptions · Receive Stock · Stock Levels |
| 9 | Inventory Manager | `inventory@jadeed.local` | `Inventory@123` | Use / Receive / Levels / Discard |
| 10 | Cook | `cook@jadeed.local` | `Cook@123` | Kitchen stock + use log |
| 11 | Clinical Psychologist / Manager | `psychologist@jadeed.local` | `Psychologist@123` | Log session → Upcoming → Completed |
| 12 | Maulana / Islamic Scholar | `maulana@jadeed.local` | `Maulana@123` | Same spiritual session flow |

**No app login (attendance-only):** Security Guard · Cleaner — create under Admin → Management → Staff. Gate marks attendance by code; Cleaner stock use is logged by Inventory Manager.

Demo data: ~10 rows per major list. Extra staff: Admin → Management only (no self-signup / forgot-password).

---

## Step 1 — Login as Admin

1. Open the app → login with Admin.
2. Go to **Management → Staff**.
3. **Add staff**: name, email, **phone**, role.
4. Password is generated automatically and shown **once** in **Login credentials**.
5. Admin **Copy** or **WhatsApp** (opens chat with that phone + email/password message).
6. Staff login with that email + password.
7. If password is lost/leaked: Admin taps **Regenerate** → same one-time popup → send again.

---

## Roles

1. Admin — Overview tabs (Patients, Pharmacy, Inventory, Finance, Visitors, Staff, **Staff activity**) + Management + Settings + Logs  
   **Staff activity:** today/range cards for doctor rounds, prescriptions, meds given, vitals, psychology sessions, spiritual guidance, kitchen use, reception — tap a card for the detail list.  
   **Messages (no sidebar tab):** icon next to notifications on Admin + staff. Two-way chat (Admin ↔ staff account). Open one contact for history; multi-select to broadcast. Messenger-style **Seen**. Per-chat send limit **50** each side — delete own SMS to send more.  
2. Receptionist — top navbar: Register · Pending · Assign bed · Admitted
   (No stats home — only Admin sees dashboards. Login opens Register.)
   Admitted: View → Print / PDF on detail.
3. Gatekeeper — top navbar: Staff Attendance · Visitors (no home/stats). Staff attendance and visitor entries show for the current day / last 24 hours; after 24 hours attendance photos clear (Gate + Admin Staff gallery) and open visitors auto-checkout.
4. Consultant Psychiatrist — top navbar: Vitals · Prescribe · Rounds · **Discharge**. Lead psych care + request discharge (Admin confirms).  
5. Medical Officer — same clinical tabs for care (no discharge request); focus on daily medical rounds / general medical care.  
6. Nurse — top navbar: Medicine slips · Given · Vitals. After Dispenser fulfills, assigned nurse gets a digital slip notification; open slip → Mark as given. Dispenser also prints the paper slip. Vitals tab records nursing notes and notifies clinical doctors.  
7. Finance — top navbar (no sidebar): Fees & payments · Petty expenses · Facility bills  
   Fees & payments has inner tabs (Create Invoice / Awaiting plan / Payment pending / Cleared).  
   Admin finance: Overview · Petty · Facility bills. Plan/payment approve opens from notification → detail page.  
   All non-admin roles use the same top navbar (logo + modules + bell + profile). Admin keeps sidebar.  
8. Dispenser — Prescriptions · Receive Stock · Stock Levels. Fulfill page: category + form tabs, instant low/out-of-stock warnings (red lines + available qty). Receive Stock notifies Admin/Owner with a dedicated medicine receipt page (not a tab). Doctor prescribe also warns on low/out stock when matching stock.
9. Inventory Manager — top navbar: Use Stock · Receive Stock · Stock Levels · Discard. Use Stock is daily consumption; Receive Stock adds purchases/new items; Stock Levels shows low/out stock; Discard removes beds/furniture/equipment (occupied beds blocked).
10. Cook — kitchen stock page (no extra navbar tabs). Each use is recorded under the signed-in cook. Below the form, a kitchen use log shows all cooks’ entries with search, Year/Month/Date filters, cook filter, and print (no delete).
11. Clinical Psychologist / Manager — one page (no navbar tabs): **Log new session** → **Upcoming** (click to expand patients, **Mark done**) → **Completed** history with search/Year/Month/Date/print. Group/Family = multi-patient.
12. Maulana / Islamic Scholar — same one-page flow for spiritual guidance.

Medicines are **not** in Inventory. Receive Stock lets staff select an existing item or add a new item, then record quantity, per-unit cost, bill / receipt, and supplier. The signed-in staff member is recorded automatically and shown in Admin reports. Admin receives a notification for each stock receipt; opening it shows the receipt details and bill.
Inventory **Beds** / durable items: discard from the Discard tab (stock −1 for a selected bed). Occupied beds cannot be discarded until patient discharge.

Admin does not do day-to-day add/stock work in module forms — that stays role-wise.  
Management tab: add/update/delete staff and manage patients.  

---

## Notifications (Bell)

- Topbar **bell** shows unread count (not on sidebar tabs).
- Open panel → all notifications (old + new). **Mark all read** available.
- Time shows real datetime (e.g. 18 Nov, 02:57 pm).
- Closed envelope → mark as read only. Open envelope after read. Row click → open linked page + mark read.

## Agreed patient / fee flow (building phase by phase)

1. **Receptionist** fills patient + guardian details (CNIC front/back + plan 30/60/90) → **Submit request**.
2. **Admin** opens request (Management / bell) → **Approve** or **Reject** only (no bed assign).
3. After approve → **Receptionist** Assign bed → patient becomes **Admitted**.
4. **Finance** is notified only after full admit (bed assigned) → Create Invoice (patient preselected).
5. **Consultant Psychiatrist:** if fees unpaid → **Notify Finance** only; if fees cleared → request discharge → Admin confirms → Discharged.
6. Management patient stages: Pending · Approved · Rejected · Admitted · Discharge requests · Discharged.

**Done now:**
- Bell notifications
- Reception desk tabs (Register / Pending / Assign bed / Admitted) + card lists
- Registration always creates an approval request (no admin bed on register)
- Admin Approve / Reject on patient detail
- Reception bed assign after approve → finance notified on full admit
- Management patient stages include Approved / Rejected
- Consultant Psychiatrist **Request discharge** → Admin confirms
- Fees & payments inner tabs: Create Invoice → Awaiting plan → Payment pending → Cleared
- Invoice status badges: Due · Awaiting approval · Paid
- Payment proof → Admin Accept/Reject
- Default: **1 invoice** (30/60/90); installments only when requested
- Finance dashboard shows approved collection + pending requests

## Daily flow (current lean)

```
Receptionist registers (request)
→ Admin Approve / Reject
→ Receptionist assigns bed → Admitted
→ Finance notified (create invoice)
→ Doctor / Nurse care
→ Consultant Psychiatrist discharge request → Admin confirm
```
