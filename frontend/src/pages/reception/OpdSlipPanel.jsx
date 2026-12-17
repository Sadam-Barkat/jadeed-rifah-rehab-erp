import { useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { formatPkrExact } from '../../lib/format'
import { printFeeInvoice, printOpdSlip } from '../../lib/printReport'
import {
  formatPkCnic,
  formatPkPhone,
  isValidPkCnic,
  isValidPkPhone,
  normalizePkPhone,
  PK_PHONE_HINT,
} from '../../lib/pk'
import { currentYearMonthPlain } from '../../components/dashboard/DateRangeFilter'
import Button from '../../components/ui/Button'
import Modal from '../../components/ui/Modal'
import { SkeletonCards } from '../../components/ui/Skeleton'
import { isWithinUploadLimit, uploadTooLargeMessage } from '../../lib/uploadLimits'
import '../pages.css'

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

const emptyForm = () => ({
  patient_name: '',
  father_name: '',
  cnic: '',
  phone: '',
  notes: '',
})

function statusBadge(status) {
  if (status === 'paid') return { className: 'badge badge-ok', label: 'Paid', tone: 'paid' }
  if (status === 'invoiced') return { className: 'badge badge-ok', label: 'Invoiced', tone: 'invoiced' }
  if (status === 'fee_set') return { className: 'badge badge-ok', label: 'Fee set', tone: 'fee' }
  if (status === 'assigned') return { className: 'badge badge-ok', label: 'Assigned', tone: 'assigned' }
  if (status === 'pending') return { className: 'badge badge-warn', label: 'Pending', tone: 'pending' }
  return { className: 'badge', label: status || '—', tone: 'default' }
}

/**
 * @param {{ mode?: 'reception' | 'admin' | 'doctor' | 'finance' }} props
 */
export default function OpdSlipPanel({ mode = 'reception' }) {
  const isAdmin = mode === 'admin'
  const isDoctor = mode === 'doctor'
  const isFinance = mode === 'finance'
  const isListMode = isAdmin || isDoctor || isFinance
  const [searchParams, setSearchParams] = useSearchParams()
  const slipIdFromUrl = Number(searchParams.get('slip_id') || 0)

  const [year, setYear] = useState(String(CURRENT.year))
  const [month, setMonth] = useState(String(CURRENT.month))
  const [date, setDate] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [loading, setLoading] = useState(isListMode)
  const [busy, setBusy] = useState(false)
  const [rows, setRows] = useState([])
  const [years, setYears] = useState([String(CURRENT.year)])
  const [form, setForm] = useState(emptyForm)
  const [lastSlip, setLastSlip] = useState(null)
  const [assignTarget, setAssignTarget] = useState(null)
  const [doctors, setDoctors] = useState([])
  const [doctorId, setDoctorId] = useState('')
  const [feeTarget, setFeeTarget] = useState(null)
  const [feeAmount, setFeeAmount] = useState('')
  const [payTarget, setPayTarget] = useState(null)
  const [proof, setProof] = useState(null)
  const [focusSlipId, setFocusSlipId] = useState(0)

  useEffect(() => {
    if (year === 'all' && month !== 'none') setMonth('none')
  }, [year, month])

  useEffect(() => {
    if (!isListMode) return
    const t = setTimeout(() => setDebouncedSearch(search.trim()), 350)
    return () => clearTimeout(t)
  }, [search, isListMode])

  async function load() {
    if (!isListMode) return
    setLoading(true)
    try {
      const q = new URLSearchParams({ per_page: '50' })
      if (year) q.set('year', year)
      if (month) q.set('month', month)
      if (date) q.set('date', date)
      if (statusFilter && statusFilter !== 'all') q.set('status', statusFilter)
      if (debouncedSearch) q.set('search', debouncedSearch)
      if (isDoctor) q.set('mine', '1')
      const res = await api(`/opd-slips?${q}`)
      setRows(Array.isArray(res.data) ? res.data : [])
      const y = Array.isArray(res.meta?.available_years) ? res.meta.available_years.map(String) : []
      setYears(y.length ? y : [String(CURRENT.year)])
    } catch (err) {
      toast.error(err.message || 'Failed to load OPD slips')
      setRows([])
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    if (!isListMode) return
    load()
  }, [isListMode, year, month, date, statusFilter, debouncedSearch])

  useEffect(() => {
    if (!isListMode || !slipIdFromUrl || slipIdFromUrl < 1) return
    let cancelled = false
    ;(async () => {
      try {
        const res = await api(`/opd-slips/${slipIdFromUrl}`)
        if (cancelled || !res.data) return
        const slip = res.data
        // Keep full list — do not filter/search by slip code (hides other slips).
        setSearch('')
        setStatusFilter('all')
        setFocusSlipId(Number(slip.id) || slipIdFromUrl)
        if (isAdmin && slip.status === 'pending') await openAssign(slip)
        if (isDoctor && slip.status === 'assigned') openFee(slip)
        if (isFinance && slip.status === 'invoiced' && slip.invoice_id) {
          openPay(slip)
        }
        const next = new URLSearchParams(searchParams)
        next.delete('slip_id')
        setSearchParams(next, { replace: true })
      } catch (err) {
        toast.error(err.message || 'OPD slip not found')
      }
    })()
    return () => {
      cancelled = true
    }
  }, [slipIdFromUrl])

  useEffect(() => {
    if (!focusSlipId || loading) return
    const el = document.getElementById(`opd-slip-${focusSlipId}`)
    if (el) {
      el.scrollIntoView({ behavior: 'smooth', block: 'nearest' })
    }
    const t = setTimeout(() => setFocusSlipId(0), 4000)
    return () => clearTimeout(t)
  }, [focusSlipId, loading, rows])

  const yearOptions = useMemo(() => {
    const set = new Set([String(CURRENT.year), ...years.map(String)])
    return [...set].sort()
  }, [years])

  function resetFilters() {
    setYear(String(CURRENT.year))
    setMonth(String(CURRENT.month))
    setDate('')
    setStatusFilter('all')
    setSearch('')
  }

  function handleYearChange(next) {
    setYear(next)
    if (next === 'all') setMonth('none')
    else if (month === 'none') setMonth('all')
  }

  function doPrint(slip) {
    const ok = printOpdSlip(slip)
    if (!ok) toast.error('Allow popups to print')
  }

  function doPrintInvoice(slip) {
    const inv = slip?.invoice
    if (!inv?.invoice_code && !slip?.invoice_id) {
      toast.error('Invoice not ready')
      return
    }
    const ok = printFeeInvoice({
      facilityName: 'Jadeed Rifah Rehab & Care Center',
      patient: {
        full_name: slip.patient_name || inv?.guest_name || '—',
        patient_code: slip.slip_code || '—',
        patient_code_label: 'OPD slip',
        phone: slip.phone || inv?.guest_phone || '—',
      },
      packageName: inv?.package_name || 'OPD consultation',
      invoices: [
        {
          invoice_code: inv?.invoice_code || '—',
          installment_no: inv?.installment_no || 1,
          total_amount: inv?.total_amount ?? slip.fee_amount ?? 0,
          paid_amount: inv?.paid_amount ?? 0,
          balance: inv?.balance ?? slip.fee_amount ?? 0,
          due_date: inv?.due_date || '—',
          status: inv?.status || slip.status,
          item_label: 'OPD consultation',
        },
      ],
      notes: inv?.notes || `OPD · ${slip.slip_code || ''} · Dr ${slip.doctor_name || ''}`.trim(),
    })
    if (!ok) toast.error('Allow popups to print the invoice')
  }

  async function handleCreate(e) {
    e?.preventDefault?.()
    if (!form.patient_name.trim()) {
      toast.error('Patient name is required')
      return
    }
    const cnicRaw = form.cnic.trim()
    if (cnicRaw && !isValidPkCnic(cnicRaw)) {
      toast.error('Enter a valid CNIC (XXXXX-XXXXXXX-X)')
      return
    }
    const phoneRaw = form.phone.trim()
    if (phoneRaw && !isValidPkPhone(phoneRaw)) {
      toast.error(PK_PHONE_HINT)
      return
    }
    setBusy(true)
    try {
      const res = await api('/opd-slips', {
        method: 'POST',
        body: {
          patient_name: form.patient_name.trim(),
          father_name: form.father_name.trim() || null,
          cnic: cnicRaw ? formatPkCnic(cnicRaw) : null,
          phone: phoneRaw ? normalizePkPhone(phoneRaw) : null,
          notes: form.notes.trim() || null,
        },
      })
      toast.success(res.message || 'OPD slip created')
      setForm(emptyForm())
      setLastSlip(res.data || null)
    } catch (err) {
      toast.error(err.message || 'Failed to create OPD slip')
    } finally {
      setBusy(false)
    }
  }

  async function openAssign(slip) {
    setAssignTarget(slip)
    setDoctorId(slip.doctor_user_id ? String(slip.doctor_user_id) : '')
    if (doctors.length === 0) {
      try {
        const res = await api('/opd-slips/doctors')
        setDoctors(Array.isArray(res.data) ? res.data : [])
      } catch (err) {
        toast.error(err.message || 'Failed to load doctors')
      }
    }
  }

  function openFee(slip) {
    setFeeTarget(slip)
    setFeeAmount(slip.fee_amount ? String(slip.fee_amount) : '')
  }

  function openPay(slip) {
    setPayTarget(slip)
    setProof(null)
  }

  async function handleAssign(e) {
    e?.preventDefault?.()
    if (!assignTarget || !doctorId) {
      toast.error('Select a doctor')
      return
    }
    setBusy(true)
    try {
      const res = await api(`/opd-slips/${assignTarget.id}/done`, {
        method: 'POST',
        body: { doctor_user_id: Number(doctorId) },
      })
      toast.success(res.message || 'Doctor assigned')
      setAssignTarget(null)
      setDoctorId('')
      await load()
    } catch (err) {
      toast.error(err.message || 'Failed to assign')
    } finally {
      setBusy(false)
    }
  }

  async function handleDoctorFee(e) {
    e?.preventDefault?.()
    if (!feeTarget) return
    const amount = Number(feeAmount)
    if (!(amount > 0)) {
      toast.error('Enter consultation fee')
      return
    }
    setBusy(true)
    try {
      const res = await api(`/opd-slips/${feeTarget.id}/doctor-done`, {
        method: 'POST',
        body: { fee_amount: amount },
      })
      toast.success(res.message || 'Fee set')
      setFeeTarget(null)
      setFeeAmount('')
      await load()
    } catch (err) {
      toast.error(err.message || 'Failed to set fee')
    } finally {
      setBusy(false)
    }
  }

  async function handleCreateInvoice(slip) {
    setBusy(true)
    try {
      const res = await api(`/opd-slips/${slip.id}/invoice`, { method: 'POST' })
      toast.success(res.message || 'Invoice created')
      const updated = res.data?.opd_slip
        ? {
            ...res.data.opd_slip,
            invoice: res.data.opd_slip.invoice || res.data.invoice || null,
          }
        : {
            ...slip,
            status: 'invoiced',
            invoice_id: res.data?.invoice?.id,
            invoice: res.data?.invoice || null,
          }
      await load()
      doPrintInvoice(updated)
    } catch (err) {
      toast.error(err.message || 'Failed to create invoice')
    } finally {
      setBusy(false)
    }
  }

  async function handlePay(e) {
    e?.preventDefault?.()
    if (!payTarget?.invoice_id) {
      toast.error('Invoice missing')
      return
    }
    if (!proof) {
      toast.error('Payment proof is required')
      return
    }
    if (!isWithinUploadLimit(proof)) {
      toast.error(uploadTooLargeMessage())
      return
    }
    setBusy(true)
    try {
      const fd = new FormData()
      fd.append('invoice_id', String(payTarget.invoice_id))
      fd.append('method', 'cash')
      fd.append('proof_image', proof)
      const res = await api('/payments', { method: 'POST', body: fd })
      toast.success(res.message || 'Payment recorded')
      setPayTarget(null)
      setProof(null)
      await load()
    } catch (err) {
      toast.error(err.message || 'Payment failed')
    } finally {
      setBusy(false)
    }
  }

  if (!isListMode) {
    return (
      <div className="page-stack opd-slip-panel">
        <header className="page-header no-print">
          <div>
            <p className="eyebrow">Reception</p>
            <h1>OPD slip</h1>
          </div>
        </header>

        <form className="panel form-grid" onSubmit={handleCreate}>
          <label className="full">
            Patient name
            <input
              className="ui-input"
              value={form.patient_name}
              onChange={(e) => setForm((f) => ({ ...f, patient_name: e.target.value }))}
              required
            />
          </label>
          <label>
            Father name
            <input
              className="ui-input"
              value={form.father_name}
              onChange={(e) => setForm((f) => ({ ...f, father_name: e.target.value }))}
            />
          </label>
          <label>
            Phone
            <input
              className="ui-input"
              inputMode="tel"
              autoComplete="tel"
              placeholder="03… or +92…"
              maxLength={13}
              value={form.phone}
              onChange={(e) => setForm((f) => ({ ...f, phone: formatPkPhone(e.target.value) }))}
            />
          </label>
          <label className="full">
            CNIC / ID
            <input
              className="ui-input"
              inputMode="numeric"
              placeholder="XXXXX-XXXXXXX-X"
              maxLength={15}
              value={form.cnic}
              onChange={(e) => setForm((f) => ({ ...f, cnic: formatPkCnic(e.target.value) }))}
            />
          </label>
          <label className="full">
            Notes
            <input
              className="ui-input"
              value={form.notes}
              onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))}
            />
          </label>
          <div className="form-actions full">
            <Button type="submit" disabled={busy}>
              {busy ? 'Saving…' : 'Submit'}
            </Button>
            {lastSlip ? (
              <Button type="button" variant="secondary" disabled={busy} onClick={() => doPrint(lastSlip)}>
                Print
              </Button>
            ) : null}
          </div>
          {lastSlip ? (
            <p className="panel-copy full muted" style={{ margin: 0 }}>
              {lastSlip.slip_code} · {lastSlip.patient_name}
            </p>
          ) : null}
        </form>
      </div>
    )
  }

  const listEyebrow = isDoctor ? 'Doctor' : isFinance ? 'Finance' : 'Admin'
  const listTitle = 'OPD slips'

  return (
    <div className={`page-stack opd-slip-panel opd-slip-panel--${mode}`}>
      {(isDoctor || isFinance) && (
        <header className="page-header no-print">
          <div>
            <p className="eyebrow">{listEyebrow}</p>
            <h1>{listTitle}</h1>
          </div>
        </header>
      )}

      <div className="list-toolbar opd-slip-toolbar no-print">
        <div className="opd-slip-toolbar-filters">
          <select
            className="ui-select"
            value={month}
            disabled={year === 'all' || Boolean(date)}
            onChange={(e) => setMonth(e.target.value)}
            aria-label="Month"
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
            disabled={Boolean(date)}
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
          <input
            type="date"
            className="ui-input"
            value={date}
            onChange={(e) => setDate(e.target.value)}
            aria-label="Date"
          />
          <select
            className="ui-select"
            value={statusFilter}
            onChange={(e) => setStatusFilter(e.target.value)}
            aria-label="Status"
          >
            <option value="all">All</option>
            {isAdmin ? <option value="pending">Pending</option> : null}
            {!isFinance ? <option value="assigned">Assigned</option> : null}
            <option value="fee_set">Fee set</option>
            <option value="invoiced">Invoiced</option>
            <option value="paid">Paid</option>
          </select>
          <input
            type="search"
            className="ui-input opd-slip-search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search"
            aria-label="Search"
          />
          <Button type="button" size="sm" variant="secondary" disabled={busy || loading} onClick={resetFilters}>
            Reset
          </Button>
        </div>
      </div>

      <section className="panel">
        <div className="panel-head">
          <h3 style={{ margin: 0 }}>OPD slips</h3>
        </div>

        {loading ? (
          <SkeletonCards count={4} />
        ) : rows.length === 0 ? (
          <p className="panel-copy" style={{ padding: 'var(--space-3)' }}>
            No OPD slips found.
          </p>
        ) : (
          <div className="scroll-panel opd-slip-scroll">
            <div className="opd-slip-card-grid">
              {rows.map((row) => {
                const badge = statusBadge(row.status)
                return (
                  <article
                    key={row.id}
                    id={`opd-slip-${row.id}`}
                    className={`opd-slip-card opd-slip-card--${badge.tone}${
                      Number(focusSlipId) === Number(row.id) ? ' is-focus' : ''
                    }`}
                  >
                    <div className="opd-slip-card-head">
                      <div className="opd-slip-card-title min-w-0">
                        <strong className="opd-slip-card-name">{row.patient_name}</strong>
                        <span className="opd-slip-card-code">{row.slip_code}</span>
                      </div>
                      <span className={badge.className}>{badge.label}</span>
                    </div>
                    <dl className="opd-slip-card-meta">
                      <div>
                        <dt>When</dt>
                        <dd>{row.created_at_label || '—'}</dd>
                      </div>
                      {row.doctor_name ? (
                        <div>
                          <dt>Doctor</dt>
                          <dd>{row.doctor_name}</dd>
                        </div>
                      ) : null}
                      {row.fee_amount != null ? (
                        <div>
                          <dt>Fee</dt>
                          <dd>{formatPkrExact(row.fee_amount)}</dd>
                        </div>
                      ) : null}
                      {row.invoice?.invoice_code ? (
                        <div>
                          <dt>Invoice</dt>
                          <dd>{row.invoice.invoice_code}</dd>
                        </div>
                      ) : null}
                    </dl>
                    <div className="opd-slip-card-actions">
                      {isFinance && (row.status === 'invoiced' || row.status === 'paid') ? (
                        <Button
                          type="button"
                          size="sm"
                          variant="secondary"
                          onClick={() => doPrintInvoice(row)}
                        >
                          Print invoice
                        </Button>
                      ) : (
                        <Button type="button" size="sm" variant="secondary" onClick={() => doPrint(row)}>
                          Print
                        </Button>
                      )}
                      {isAdmin && row.status === 'pending' ? (
                        <Button type="button" size="sm" disabled={busy} onClick={() => openAssign(row)}>
                          Done
                        </Button>
                      ) : null}
                      {isDoctor && row.status === 'assigned' ? (
                        <Button type="button" size="sm" disabled={busy} onClick={() => openFee(row)}>
                          Done
                        </Button>
                      ) : null}
                      {isFinance && row.status === 'fee_set' ? (
                        <Button type="button" size="sm" disabled={busy} onClick={() => handleCreateInvoice(row)}>
                          Create invoice
                        </Button>
                      ) : null}
                      {isFinance && row.status === 'invoiced' ? (
                        <Button type="button" size="sm" disabled={busy} onClick={() => openPay(row)}>
                          Take payment
                        </Button>
                      ) : null}
                    </div>
                  </article>
                )
              })}
            </div>
          </div>
        )}
      </section>

      <Modal
        open={Boolean(assignTarget)}
        title="Assign doctor"
        onClose={() => {
          if (busy) return
          setAssignTarget(null)
          setDoctorId('')
        }}
        hideFooter
        size="md"
      >
        {assignTarget ? (
          <form className="form-grid" onSubmit={handleAssign}>
            <p className="panel-copy full">
              {assignTarget.slip_code} · {assignTarget.patient_name}
            </p>
            <label className="full">
              Doctor
              <select
                className="ui-select"
                value={doctorId}
                onChange={(e) => setDoctorId(e.target.value)}
                required
              >
                <option value="">Select doctor</option>
                {doctors.map((d) => (
                  <option key={d.id} value={d.id}>
                    {d.name}
                    {d.role_name ? ` (${d.role_name})` : ''}
                  </option>
                ))}
              </select>
            </label>
            <div className="form-actions full">
              <Button type="button" variant="ghost" disabled={busy} onClick={() => setAssignTarget(null)}>
                Cancel
              </Button>
              <Button type="submit" disabled={busy || !doctorId}>
                {busy ? 'Saving…' : 'Done'}
              </Button>
            </div>
          </form>
        ) : null}
      </Modal>

      <Modal
        open={Boolean(feeTarget)}
        title="Set OPD fee"
        onClose={() => {
          if (busy) return
          setFeeTarget(null)
          setFeeAmount('')
        }}
        hideFooter
        size="md"
      >
        {feeTarget ? (
          <form className="form-grid" onSubmit={handleDoctorFee}>
            <p className="panel-copy full">
              {feeTarget.slip_code} · {feeTarget.patient_name}
            </p>
            <label className="full">
              Consultation fee (PKR)
              <input
                className="ui-input"
                type="number"
                min="1"
                step="1"
                value={feeAmount}
                onChange={(e) => setFeeAmount(e.target.value)}
                required
              />
            </label>
            <div className="form-actions full">
              <Button type="button" variant="ghost" disabled={busy} onClick={() => setFeeTarget(null)}>
                Cancel
              </Button>
              <Button type="submit" disabled={busy}>
                {busy ? 'Saving…' : 'Done'}
              </Button>
            </div>
          </form>
        ) : null}
      </Modal>

      <Modal
        open={Boolean(payTarget)}
        title="OPD payment"
        onClose={() => {
          if (busy) return
          setPayTarget(null)
          setProof(null)
        }}
        hideFooter
        size="md"
      >
        {payTarget ? (
          <form className="form-grid" onSubmit={handlePay}>
            <p className="panel-copy full">
              {payTarget.slip_code} · {payTarget.patient_name} · {formatPkrExact(payTarget.fee_amount)}
            </p>
            <label className="full">
              Payment proof
              <input
                className="ui-input"
                type="file"
                accept="image/jpeg,image/png,image/webp"
                onChange={(e) => setProof(e.target.files?.[0] || null)}
                required
              />
            </label>
            <div className="form-actions full">
              <Button type="button" variant="ghost" disabled={busy} onClick={() => setPayTarget(null)}>
                Cancel
              </Button>
              <Button type="submit" disabled={busy || !proof}>
                {busy ? 'Saving…' : 'Done'}
              </Button>
            </div>
          </form>
        ) : null}
      </Modal>
    </div>
  )
}
