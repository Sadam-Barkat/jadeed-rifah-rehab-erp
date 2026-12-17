import { useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { formatPkr } from '../../lib/format'
import { printSalarySlip } from '../../lib/printReport'
import Button from '../../components/ui/Button'
import Modal from '../../components/ui/Modal'
import { SkeletonCards } from '../../components/ui/Skeleton'
import { currentYearMonthPlain } from '../../components/dashboard/DateRangeFilter'

const CURRENT = currentYearMonthPlain()

const MONTH_OPTIONS = [
  { value: '1', label: 'January' },
  { value: '2', label: 'February' },
  { value: '3', label: 'March' },
  { value: '4', label: 'April' },
  { value: '5', label: 'May' },
  { value: '6', label: 'June' },
  { value: '7', label: 'July' },
  { value: '8', label: 'August' },
  { value: '9', label: 'September' },
  { value: '10', label: 'October' },
  { value: '11', label: 'November' },
  { value: '12', label: 'December' },
]

const emptyEdit = { basic: '', bonus: '', opd: '', deductions: '', notes: '' }

export default function SalarySlipsPanel() {
  const [searchParams, setSearchParams] = useSearchParams()

  const initialYear = String(searchParams.get('year') || CURRENT.year)
  const initialMonth =
    initialYear === 'all' ? 'none' : String(searchParams.get('month') || CURRENT.month)

  const [year, setYear] = useState(initialYear)
  const [month, setMonth] = useState(initialMonth)
  const [staffSearch, setStaffSearch] = useState('')
  const [debouncedStaff, setDebouncedStaff] = useState('')
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [viewLoading, setViewLoading] = useState(false)
  const [counts, setCounts] = useState({ pending: 0, paid: 0 })
  const [canGenerateAll, setCanGenerateAll] = useState(true)
  const [staffList, setStaffList] = useState([])
  const [availableYears, setAvailableYears] = useState([String(CURRENT.year)])
  const [busyStaffId, setBusyStaffId] = useState('')
  const [viewRow, setViewRow] = useState(null)
  const [editForm, setEditForm] = useState(emptyEdit)

  const periodLocked = year === 'all' || month === 'all' || month === 'none'
  const canEdit = Boolean(viewRow && viewRow.status === 'pending')

  const previewNet = useMemo(() => {
    if (!viewRow) return 0
    if (!canEdit) return Number(viewRow.net_salary || 0)
    const basic = Number(editForm.basic || 0)
    const bonus = Number(editForm.bonus || 0)
    const opd = Number(editForm.opd || 0)
    const ded = Number(editForm.deductions || 0)
    return Math.max(0, Math.round((basic + bonus + opd - ded) * 100) / 100)
  }, [viewRow, canEdit, editForm.basic, editForm.bonus, editForm.opd, editForm.deductions])

  useEffect(() => {
    const t = setTimeout(() => setDebouncedStaff(staffSearch.trim().toLowerCase()), 350)
    return () => clearTimeout(t)
  }, [staffSearch])

  useEffect(() => {
    const next = new URLSearchParams()
    next.set('year', year)
    next.set('month', month)
    setSearchParams(next, { replace: true })
  }, [year, month])

  useEffect(() => {
    if (year === 'all' && month !== 'none') setMonth('none')
  }, [year, month])

  async function load() {
    setLoading(true)
    try {
      const q = new URLSearchParams({ year, month, per_page: '100' })
      const res = await api(`/salary-slips?${q}`)
      setCounts(res.meta?.counts || { pending: 0, paid: 0 })
      setCanGenerateAll(Boolean(res.meta?.can_generate_all))
      const list = Array.isArray(res.meta?.staff_list) ? res.meta.staff_list : []
      const concretePeriod = year !== 'all' && month !== 'all' && month !== 'none'
      if (!concretePeriod) {
        setStaffList(list)
      } else {
        const slips = Array.isArray(res.data) ? res.data : []
        const slipByStaffId = new Map()
        slips.forEach((slip) => {
          const sid = Number(slip?.staff?.id)
          if (Number.isFinite(sid) && sid > 0) slipByStaffId.set(sid, slip)
        })
        setStaffList(
          list.map((s) => {
            const slip = slipByStaffId.get(Number(s.id))
            if (!slip) return s
            return {
              ...s,
              has_slip: true,
              slip_id: slip.id,
              slip_status: slip.status || s.slip_status,
              paid_at: slip.paid_at || s.paid_at || null,
              basic_salary: slip.basic_salary,
              allowances: slip.allowances,
              opd_earnings: slip.opd_earnings,
              deductions: slip.deductions,
              net_salary: slip.net_salary,
            }
          })
        )
      }
      const years = Array.isArray(res.meta?.available_years) ? res.meta.available_years.map(String) : []
      setAvailableYears(years.length ? years : [String(CURRENT.year)])
    } catch (err) {
      toast.error(err.message || 'Failed to load salary slips')
      setCanGenerateAll(false)
      setStaffList([])
      setAvailableYears([String(CURRENT.year)])
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    load()
  }, [year, month])

  const filteredStaff = useMemo(() => {
    if (!debouncedStaff) return staffList
    return staffList.filter((s) => {
      const hay = `${s.name || ''} ${s.staff_code || ''} ${s.role_name || ''}`.toLowerCase()
      return hay.includes(debouncedStaff)
    })
  }, [staffList, debouncedStaff])

  const yearOptions = useMemo(() => {
    const set = new Set([String(CURRENT.year), ...availableYears.map(String)])
    return [...set].sort()
  }, [availableYears])

  useEffect(() => {
    if (year === 'all') return
    if (yearOptions.length && !yearOptions.includes(String(year))) {
      setYear(String(CURRENT.year))
    }
  }, [yearOptions, year])

  function handleYearChange(nextYear) {
    setYear(nextYear)
    if (nextYear === 'all') setMonth('none')
    else if (month === 'none') setMonth('all')
  }

  function handleMonthChange(nextMonth) {
    if (year === 'all') return
    setMonth(nextMonth)
  }

  function resetFilters() {
    setYear(String(CURRENT.year))
    setMonth(String(CURRENT.month))
    setStaffSearch('')
  }

  function fillEdit(row) {
    setEditForm({
      basic: String(row.basic_salary ?? 0),
      bonus: String(row.allowances ?? 0),
      opd: String(row.opd_earnings ?? 0),
      deductions: String(row.deductions ?? 0),
      notes: row.notes || '',
    })
  }

  async function openView(row) {
    const seed = { ...row, attendance: null }
    setViewRow(seed)
    fillEdit(seed)
    setViewLoading(true)
    try {
      const res = await api(`/salary-slips/${row.id}`)
      const full = { ...(res.data || row), attendance: null }
      setViewRow(full)
      fillEdit(full)
      const attRes = await api(`/salary-slips/${row.id}?attendance=1`)
      const attendance = attRes.data?.attendance || null
      setViewRow((prev) => (prev && Number(prev.id) === Number(row.id) ? { ...prev, attendance } : prev))
    } catch (err) {
      toast.error(err.message || 'Failed to load slip details')
    } finally {
      setViewLoading(false)
    }
  }

  function closeView() {
    if (busy) return
    setViewRow(null)
  }

  async function persistEdits() {
    if (!viewRow || viewRow.status !== 'pending') return viewRow
    const res = await api(`/salary-slips/${viewRow.id}`, {
      method: 'PUT',
      body: {
        basic_salary: Number(editForm.basic || 0),
        allowances: Number(editForm.bonus || 0),
        opd_earnings: Number(editForm.opd || 0),
        deductions: Number(editForm.deductions || 0),
        notes: editForm.notes || null,
      },
    })
    const next = res.data || viewRow
    setViewRow(next)
    fillEdit(next)
    return next
  }

  async function saveEdit() {
    if (!viewRow) return
    setBusy(true)
    try {
      await persistEdits()
      toast.success('Updated')
      await load()
    } catch (err) {
      toast.error(err.message || 'Failed to update')
    } finally {
      setBusy(false)
    }
  }

  async function markPaid() {
    if (!viewRow) return
    setBusy(true)
    try {
      // Save bonus/basic first so Done + print keep the extra amount
      await persistEdits()
      const res = await api(`/salary-slips/${viewRow.id}/pay`, {
        method: 'POST',
        body: { payment_method: 'cash' },
      })
      toast.success(res.message || 'Marked paid')
      setViewRow(res.data || null)
      await load()
    } catch (err) {
      toast.error(err.message || 'Failed to mark paid')
    } finally {
      setBusy(false)
    }
  }

  async function handlePrint() {
    if (!viewRow) return
    setBusy(true)
    try {
      let slip = viewRow
      if (viewRow.status === 'pending') {
        slip = await persistEdits()
        await load()
      }
      const ok = printSalarySlip({
        ...slip,
        basic_salary: Number(slip.basic_salary || 0),
        allowances: Number(slip.allowances || 0),
        opd_earnings: Number(slip.opd_earnings || 0),
        deductions: Number(slip.deductions || 0),
        net_salary: Number(slip.net_salary || 0),
      })
      if (!ok) toast.error('Allow popups to print')
    } catch (err) {
      toast.error(err.message || 'Failed to print')
    } finally {
      setBusy(false)
    }
  }

  async function handleGenerate() {
    if (!canGenerateAll || periodLocked) return
    setBusy(true)
    try {
      const res = await api('/salary-slips/generate', {
        method: 'POST',
        body: { year: Number(year), month: Number(month) },
      })
      toast.success(res.message || 'Slips generated')
      await load()
    } catch (err) {
      toast.error(err.message || 'Failed to generate')
    } finally {
      setBusy(false)
    }
  }

  async function handleGenerateOne(staffId) {
    if (!staffId || periodLocked) return
    setBusyStaffId(String(staffId))
    setBusy(true)
    try {
      const res = await api('/salary-slips/generate', {
        method: 'POST',
        body: {
          year: Number(year),
          month: Number(month),
          user_id: Number(staffId),
        },
      })
      toast.success(res.message || 'Staff slip created')
      await load()
    } catch (err) {
      toast.error(err.message || 'Failed to create slip')
    } finally {
      setBusy(false)
      setBusyStaffId('')
    }
  }

  const attendance = viewRow?.attendance
  const attDays = Array.isArray(attendance?.days) ? attendance.days : []

  return (
    <div className="page-stack">
      <div className="list-toolbar salary-slip-toolbar no-print">
        <div className="salary-slip-toolbar-left">
          <select
            className="ui-select"
            value={month}
            onChange={(e) => handleMonthChange(e.target.value)}
            aria-label="Month"
            disabled={year === 'all'}
          >
            {year === 'all' ? (
              <option value="none">None</option>
            ) : (
              <>
                <option value="all">All</option>
                {MONTH_OPTIONS.map((m) => (
                  <option key={m.value} value={m.value}>
                    {m.label}
                  </option>
                ))}
              </>
            )}
          </select>
          <select
            className="ui-select"
            value={year}
            onChange={(e) => handleYearChange(e.target.value)}
            aria-label="Year"
          >
            <option value="all">All</option>
            {yearOptions.map((y) => (
              <option key={y} value={y}>
                {y}
              </option>
            ))}
          </select>
          <Button type="button" size="sm" variant="secondary" disabled={busy || loading} onClick={resetFilters}>
            Reset
          </Button>
          <Button
            type="button"
            size="sm"
            disabled={busy || loading || periodLocked || !canGenerateAll}
            onClick={handleGenerate}
            title={
              periodLocked
                ? 'Select a specific month and year to generate'
                : !canGenerateAll
                  ? 'All active staff already have slips this month'
                  : undefined
            }
          >
            {busy && !busyStaffId ? 'Working…' : 'Generate all'}
          </Button>
        </div>
        <div className="salary-slip-toolbar-counts" aria-label="Salary slip counts">
          <span className="salary-count-chip is-unpaid">
            Unpaid <strong>{counts.pending}</strong>
          </span>
          <span className="salary-count-chip is-paid">
            Paid <strong>{counts.paid}</strong>
          </span>
        </div>
      </div>

      <section className="panel salary-individual-panel">
        <div className="panel-head salary-staff-head">
          <h3>Staff</h3>
          <input
            type="search"
            className="ui-input"
            placeholder="Search staff"
            value={staffSearch}
            onChange={(e) => setStaffSearch(e.target.value)}
            aria-label="Search staff"
          />
        </div>
        {loading ? (
          <SkeletonCards count={4} />
        ) : (
          <div className="salary-slip-list salary-individual-list">
            {filteredStaff.length === 0 ? (
              <p className="panel-copy" style={{ padding: 'var(--space-3)' }}>
                {staffList.length === 0 ? 'No active staff.' : 'No staff match.'}
              </p>
            ) : (
              <>
                <div className="salary-row salary-row-head salary-row-staff" aria-hidden="true">
                  <span>Staff</span>
                  <span>Salary</span>
                  <span>Given this month</span>
                  <span>Status</span>
                  <span>Action</span>
                </div>
                {filteredStaff.map((s) => {
                  const hasSlip = Boolean(s.has_slip && s.slip_id)
                  const rawStatus = String(s.slip_status || '').toLowerCase().trim()
                  const status = !hasSlip
                    ? ''
                    : rawStatus === 'paid' || s.paid_at
                      ? 'paid'
                      : rawStatus === 'pending' || rawStatus === ''
                        ? 'pending'
                        : rawStatus
                  const salary = Number(s.monthly_salary || 0)
                  const basic = Number(hasSlip ? s.basic_salary : salary)
                  const bonus = Number(hasSlip ? s.allowances || 0 : 0)
                  const opdEarn = Number(hasSlip ? s.opd_earnings || 0 : 0)
                  const ded = Number(hasSlip ? s.deductions || 0 : 0)
                  const net = Number(hasSlip ? s.net_salary : 0)
                  const hasAdjust = hasSlip && (bonus > 0 || opdEarn > 0 || ded > 0)
                  const statusBadge =
                    status === 'paid'
                      ? { className: 'badge badge-ok', label: 'Paid' }
                      : status === 'pending'
                        ? { className: 'badge badge-warn', label: 'Unpaid' }
                        : { className: 'badge', label: 'No slip' }

                  return (
                    <div key={s.id} className="salary-row salary-row-staff">
                      <div className="salary-row-main">
                        <strong>{s.name || 'Staff'}</strong>
                        <div className="muted">
                          {[s.staff_code, s.role_name].filter(Boolean).join(' · ')}
                        </div>
                      </div>
                      <div className="salary-row-amount salary-row-salary">{formatPkr(salary)}</div>
                      <div className="salary-row-amount salary-row-given">
                        {status === 'paid' ? (
                          <>
                            <strong>{formatPkr(net)}</strong>
                            {hasAdjust ? (
                              <div className="muted salary-row-amount-meta">
                                {[
                                  bonus > 0 ? `Bonus ${formatPkr(bonus)}` : '',
                                  opdEarn > 0 ? `OPD ${formatPkr(opdEarn)}` : '',
                                  ded > 0 ? `Ded ${formatPkr(ded)}` : '',
                                ]
                                  .filter(Boolean)
                                  .join(' · ')}
                              </div>
                            ) : null}
                          </>
                        ) : (
                          formatPkr(0)
                        )}
                      </div>
                      <div className="salary-row-status">
                        <span className={statusBadge.className}>{statusBadge.label}</span>
                      </div>
                      <div className="salary-row-action">
                        {hasSlip ? (
                          <Button
                            type="button"
                            size="sm"
                            onClick={() =>
                              openView({
                                id: s.slip_id,
                                staff: {
                                  name: s.name,
                                  staff_code: s.staff_code,
                                  role_name: s.role_name,
                                },
                                status,
                                paid_at: s.paid_at || null,
                                basic_salary: basic,
                                allowances: bonus,
                                opd_earnings: opdEarn,
                                deductions: ded,
                                net_salary: net,
                              })
                            }
                          >
                            View
                          </Button>
                        ) : (
                          <Button
                            type="button"
                            size="sm"
                            disabled={busy || periodLocked}
                            title={periodLocked ? 'Select a specific month and year to generate' : undefined}
                            onClick={() => handleGenerateOne(s.id)}
                          >
                            {busyStaffId === String(s.id) ? 'Working…' : 'Generate slip'}
                          </Button>
                        )}
                      </div>
                    </div>
                  )
                })}
              </>
            )}
          </div>
        )}
      </section>

      <Modal open={Boolean(viewRow)} title="Salary slip" size="md" hideFooter onClose={closeView}>
        {viewRow ? (
          <div className="form-grid">
            <div className="panel-head full" style={{ marginBottom: 0 }}>
              <div>
                <h3 style={{ margin: 0 }}>{viewRow.staff?.name || 'Staff'}</h3>
                <p className="panel-copy" style={{ margin: '4px 0 0' }}>
                  {viewRow.slip_code}
                  {viewRow.staff?.role_name ? ` · ${viewRow.staff.role_name}` : ''}
                  {viewRow.period_label ? ` · ${viewRow.period_label}` : ''}
                </p>
              </div>
              <span
                className={`badge ${
                  viewRow.status === 'paid' || viewRow.paid_at ? 'badge-ok' : 'badge-warn'
                }`}
              >
                {viewRow.status === 'paid' || viewRow.paid_at ? 'Paid' : 'Unpaid'}
              </span>
            </div>

            {canEdit ? (
              <>
                <div className="ui-field">
                  <label htmlFor="sal_basic">Basic (PKR)</label>
                  <input
                    id="sal_basic"
                    className="ui-input"
                    type="number"
                    min="0"
                    step="1"
                    value={editForm.basic}
                    onChange={(e) => setEditForm((p) => ({ ...p, basic: e.target.value }))}
                  />
                </div>
                <div className="ui-field">
                  <label htmlFor="sal_bonus">Bonus / extra (PKR)</label>
                  <input
                    id="sal_bonus"
                    className="ui-input"
                    type="number"
                    min="0"
                    step="1"
                    value={editForm.bonus}
                    onChange={(e) => setEditForm((p) => ({ ...p, bonus: e.target.value }))}
                  />
                </div>
                <div className="ui-field">
                  <label htmlFor="sal_opd">OPD earnings (PKR)</label>
                  <input
                    id="sal_opd"
                    className="ui-input"
                    type="number"
                    min="0"
                    step="1"
                    value={editForm.opd}
                    onChange={(e) => setEditForm((p) => ({ ...p, opd: e.target.value }))}
                  />
                </div>
                <div className="ui-field">
                  <label htmlFor="sal_ded">Deductions (PKR)</label>
                  <input
                    id="sal_ded"
                    className="ui-input"
                    type="number"
                    min="0"
                    step="1"
                    value={editForm.deductions}
                    onChange={(e) => setEditForm((p) => ({ ...p, deductions: e.target.value }))}
                  />
                </div>
                <div className="ui-field">
                  <label htmlFor="sal_notes">Notes</label>
                  <input
                    id="sal_notes"
                    className="ui-input"
                    value={editForm.notes}
                    onChange={(e) => setEditForm((p) => ({ ...p, notes: e.target.value }))}
                  />
                </div>
                <p className="panel-copy full">
                  Net: <strong>{formatPkr(previewNet)}</strong>
                </p>
              </>
            ) : (
              <div className="table-wrap full">
                <table className="data-table discharge-detail-table">
                  <tbody>
                    <tr>
                      <th scope="row">Basic</th>
                      <td>{formatPkr(viewRow.basic_salary)}</td>
                    </tr>
                    <tr>
                      <th scope="row">Bonus / extra</th>
                      <td>{formatPkr(viewRow.allowances)}</td>
                    </tr>
                    <tr>
                      <th scope="row">OPD earnings</th>
                      <td>{formatPkr(viewRow.opd_earnings)}</td>
                    </tr>
                    <tr>
                      <th scope="row">Deductions</th>
                      <td>{formatPkr(viewRow.deductions)}</td>
                    </tr>
                    <tr>
                      <th scope="row">Net</th>
                      <td>{formatPkr(viewRow.net_salary)}</td>
                    </tr>
                    {viewRow.paid_at_label ? (
                      <tr>
                        <th scope="row">Paid</th>
                        <td>{viewRow.paid_at_label}</td>
                      </tr>
                    ) : null}
                    {viewRow.notes ? (
                      <tr>
                        <th scope="row">Notes</th>
                        <td>{viewRow.notes}</td>
                      </tr>
                    ) : null}
                  </tbody>
                </table>
              </div>
            )}

            <div className="full salary-att-block">
              <p className="panel-copy" style={{ marginBottom: 'var(--space-2)' }}>
                Gate attendance (info only)
                {attendance
                  ? ` · Present ${attendance.present_count} · Absent ${attendance.absent_count}`
                  : ''}
              </p>
              {viewLoading ? (
                <p className="panel-copy">Loading attendance…</p>
              ) : attDays.length === 0 ? (
                <p className="panel-copy">No attendance data.</p>
              ) : (
                <div className="salary-att-scroll">
                  <table className="data-table" style={{ minWidth: 0 }}>
                    <thead>
                      <tr>
                        <th>Day</th>
                        <th>Status</th>
                        <th>Check-in</th>
                      </tr>
                    </thead>
                    <tbody>
                      {attDays.map((d) => (
                        <tr key={d.date}>
                          <td>
                            {d.label} <span className="muted">{d.weekday}</span>
                          </td>
                          <td>
                            <span
                              className={`badge ${
                                d.status === 'present'
                                  ? 'badge-success'
                                  : d.status === 'absent'
                                    ? 'badge-warn'
                                    : ''
                              }`}
                            >
                              {d.status_label}
                            </span>
                          </td>
                          <td>{d.check_in_label || '—'}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>

            <div className="form-actions full">
              <Button type="button" variant="ghost" disabled={busy} onClick={closeView}>
                Close
              </Button>
              {canEdit ? (
                <Button type="button" variant="secondary" disabled={busy} onClick={saveEdit}>
                  {busy ? 'Saving…' : 'Save'}
                </Button>
              ) : null}
              <Button type="button" variant="secondary" disabled={busy} onClick={handlePrint}>
                Print
              </Button>
              {canEdit ? (
                <Button type="button" disabled={busy} onClick={markPaid}>
                  {busy ? 'Saving…' : 'Done'}
                </Button>
              ) : null}
            </div>
          </div>
        ) : null}
      </Modal>
    </div>
  )
}
