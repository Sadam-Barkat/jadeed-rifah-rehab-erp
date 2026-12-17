import { useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { printGatePass } from '../../lib/printReport'
import { currentYearMonthPlain } from '../../components/dashboard/DateRangeFilter'
import Button from '../../components/ui/Button'
import ImageCaptureField from '../../components/ui/ImageCaptureField'
import Modal from '../../components/ui/Modal'
import { SkeletonCards } from '../../components/ui/Skeleton'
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

function statusBadge(status) {
  if (status === 'completed') return { className: 'badge badge-ok', label: 'Done' }
  if (status === 'issued') return { className: 'badge badge-ok', label: 'Ready' }
  if (status === 'pending') return { className: 'badge badge-warn', label: 'Pending' }
  return { className: 'badge', label: status || '—' }
}

function blank(v) {
  return v && String(v).trim() ? String(v) : '—'
}

function GatePassSlip({ pass }) {
  const typeLabel = pass.person_type === 'staff' ? 'Staff' : 'Other / Visitor'
  return (
    <div className="gate-pass-slip">
      <div className="gate-pass-slip-banner">Gate Pass (Out)</div>
      <div className="gate-pass-slip-checks">
        <span>□ Returnable</span>
        <span>□ Non-returnable</span>
        <span>□ Person exit</span>
        <span>□ Material / vehicle</span>
      </div>
      <div className="gate-pass-slip-grid">
        <div>
          <span className="gate-pass-slip-label">Gate pass no</span>
          <div className="gate-pass-slip-val">{blank(pass.pass_code)}</div>
        </div>
        <div>
          <span className="gate-pass-slip-label">Date</span>
          <div className="gate-pass-slip-val">{blank(pass.generated_at_label)}</div>
        </div>
        <div>
          <span className="gate-pass-slip-label">Name of person</span>
          <div className="gate-pass-slip-val">{blank(pass.person_name)}</div>
        </div>
        <div>
          <span className="gate-pass-slip-label">Type</span>
          <div className="gate-pass-slip-val">{typeLabel}</div>
        </div>
        <div>
          <span className="gate-pass-slip-label">Staff / attendance ID</span>
          <div className="gate-pass-slip-val">{blank(pass.attendance_code || pass.staff_code)}</div>
        </div>
        <div>
          <span className="gate-pass-slip-label">Designation / dept</span>
          <div className="gate-pass-slip-val">{blank(pass.role_name)}</div>
        </div>
        <div>
          <span className="gate-pass-slip-label">Vehicle no</span>
          <div className="gate-pass-slip-val">{blank(pass.vehicle_no)}</div>
        </div>
        <div>
          <span className="gate-pass-slip-label">Contact</span>
          <div className="gate-pass-slip-val">—</div>
        </div>
        <div className="full">
          <span className="gate-pass-slip-label">Destination / place to</span>
          <div className="gate-pass-slip-val">{blank(pass.destination)}</div>
        </div>
        <div className="full">
          <span className="gate-pass-slip-label">Purpose / reason</span>
          <div className="gate-pass-slip-val">{blank(pass.purpose)}</div>
        </div>
        <div className="full">
          <span className="gate-pass-slip-label">Items / remarks</span>
          <div className="gate-pass-slip-val">{blank(pass.notes)}</div>
        </div>
      </div>
      <div className="gate-pass-slip-signs">
        <div>
          <div className="gate-pass-slip-sign-line">Authorized by</div>
          <div className="muted">{pass.generated_by_name || ''}</div>
        </div>
        <div>
          <div className="gate-pass-slip-sign-line">Person leaving</div>
        </div>
        <div>
          <div className="gate-pass-slip-sign-line">Security / Gate</div>
        </div>
      </div>
    </div>
  )
}

/**
 * @param {{ mode?: 'gatekeeper' | 'admin' }} props
 */
export default function GatePassPanel({ mode = 'gatekeeper' }) {
  const isAdmin = mode === 'admin'
  const [searchParams, setSearchParams] = useSearchParams()
  const passIdFromUrl = Number(searchParams.get('pass_id') || 0)

  const [year, setYear] = useState(String(CURRENT.year))
  const [month, setMonth] = useState(String(CURRENT.month))
  const [date, setDate] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [rows, setRows] = useState([])
  const [years, setYears] = useState([String(CURRENT.year)])
  const [completeTarget, setCompleteTarget] = useState(null)
  const [exitPhoto, setExitPhoto] = useState(null)
  const [viewPass, setViewPass] = useState(null)
  const [photoDetail, setPhotoDetail] = useState(null)

  useEffect(() => {
    if (year === 'all' && month !== 'none') setMonth('none')
  }, [year, month])

  async function load() {
    setLoading(true)
    try {
      const q = new URLSearchParams({ per_page: '50' })
      if (year) q.set('year', year)
      if (month) q.set('month', month)
      if (date) q.set('date', date)
      if (statusFilter && statusFilter !== 'all') q.set('status', statusFilter)
      const res = await api(`/gate-passes?${q}`)
      setRows(Array.isArray(res.data) ? res.data : [])
      const y = Array.isArray(res.meta?.available_years) ? res.meta.available_years.map(String) : []
      setYears(y.length ? y : [String(CURRENT.year)])
    } catch (err) {
      toast.error(err.message || 'Failed to load gate passes')
      setRows([])
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    load()
  }, [year, month, date, statusFilter])

  useEffect(() => {
    if (!passIdFromUrl || passIdFromUrl < 1) return
    let cancelled = false
    ;(async () => {
      try {
        const res = await api(`/gate-passes/${passIdFromUrl}`)
        if (cancelled) return
        const pass = res.data
        if (!pass) return
        if (!isAdmin && pass.status === 'issued') {
          setCompleteTarget(pass)
          setExitPhoto(null)
        } else if (pass.status === 'completed' && pass.exit_photo_url) {
          setPhotoDetail(pass)
        } else if (isAdmin) {
          setViewPass(pass)
        }
        const next = new URLSearchParams(searchParams)
        next.delete('pass_id')
        setSearchParams(next, { replace: true })
      } catch (err) {
        toast.error(err.message || 'Gate pass not found')
      }
    })()
    return () => {
      cancelled = true
    }
  }, [passIdFromUrl])

  const yearOptions = useMemo(() => {
    const set = new Set([String(CURRENT.year), ...years.map(String)])
    return [...set].sort()
  }, [years])

  function resetFilters() {
    setYear(String(CURRENT.year))
    setMonth(String(CURRENT.month))
    setDate('')
    setStatusFilter('all')
  }

  function handleYearChange(next) {
    setYear(next)
    if (next === 'all') setMonth('none')
    else if (month === 'none') setMonth('all')
  }

  async function handleGenerate() {
    setBusy(true)
    try {
      const res = await api('/gate-passes', {
        method: 'POST',
        body: {
          person_type: 'other',
          person_name: '',
        },
      })
      toast.success(res.message || 'Gate pass created')
      await load()
      if (res.data) setViewPass(res.data)
    } catch (err) {
      toast.error(err.message || 'Failed to generate gate pass')
    } finally {
      setBusy(false)
    }
  }

  async function handleAdminDone(pass) {
    if (!pass?.id) return
    setBusy(true)
    try {
      const res = await api(`/gate-passes/${pass.id}/issue`, { method: 'POST' })
      toast.success(res.message || 'Marked done')
      const updated = res.data || { ...pass, status: 'issued' }
      setViewPass((prev) => (prev?.id === updated.id ? updated : prev))
      await load()
    } catch (err) {
      toast.error(err.message || 'Failed to mark done')
    } finally {
      setBusy(false)
    }
  }

  async function handleComplete(e) {
    e?.preventDefault?.()
    if (!completeTarget) return
    if (!exitPhoto) {
      toast.error('Gate pass photo is required')
      return
    }
    setBusy(true)
    try {
      const fd = new FormData()
      fd.append('photo', exitPhoto)
      const res = await api(`/gate-passes/${completeTarget.id}/complete`, {
        method: 'POST',
        body: fd,
      })
      toast.success(res.message || 'Photo saved')
      const updated = res.data
      if (updated?.id) {
        setRows((prev) => prev.map((r) => (r.id === updated.id ? updated : r)))
      }
      setCompleteTarget(null)
      setExitPhoto(null)
      await load()
    } catch (err) {
      toast.error(err.message || 'Failed to complete')
    } finally {
      setBusy(false)
    }
  }

  function doPrint(pass) {
    const ok = printGatePass(pass)
    if (!ok) toast.error('Allow popups to print')
  }

  if (viewPass) {
    const canPrint = viewPass.status === 'issued' || viewPass.status === 'completed'
    const canDone = isAdmin && viewPass.status === 'pending'
    return (
      <div className="page-stack gate-pass-panel">
        <div className="list-toolbar gate-pass-toolbar no-print">
          <div className="gate-pass-toolbar-filters gate-pass-view-actions">
            <Button type="button" size="sm" variant="secondary" disabled={busy} onClick={() => setViewPass(null)}>
              Back
            </Button>
            {canDone ? (
              <Button type="button" size="sm" disabled={busy} onClick={() => handleAdminDone(viewPass)}>
                {busy ? 'Saving…' : 'Done'}
              </Button>
            ) : null}
            {canPrint ? (
              <Button type="button" size="sm" disabled={busy} onClick={() => doPrint(viewPass)}>
                Print
              </Button>
            ) : null}
          </div>
        </div>
        <section className="panel">
          <div className="panel-head">
            <h3 style={{ margin: 0 }}>{viewPass.pass_code}</h3>
            <span className={statusBadge(viewPass.status).className}>{statusBadge(viewPass.status).label}</span>
          </div>
          <GatePassSlip pass={viewPass} />
        </section>
      </div>
    )
  }

  return (
    <div className="page-stack gate-pass-panel">
      <div className="list-toolbar gate-pass-toolbar no-print">
        <div className="gate-pass-toolbar-filters">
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
            className="ui-input gate-pass-date"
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
            <option value="pending">Pending</option>
            <option value="issued">Ready</option>
            <option value="completed">Done</option>
          </select>
          <Button type="button" size="sm" variant="secondary" disabled={busy || loading} onClick={resetFilters}>
            Reset
          </Button>
          {isAdmin ? (
            <Button type="button" size="sm" disabled={busy} onClick={handleGenerate}>
              {busy ? 'Generating…' : 'Generate gate pass'}
            </Button>
          ) : null}
        </div>
      </div>

      <section className="panel">
        <div className="panel-head">
          <h3 style={{ margin: 0 }}>{isAdmin ? 'Gate passes' : 'Gate clearance'}</h3>
        </div>

        {loading ? (
          <SkeletonCards count={4} />
        ) : rows.length === 0 ? (
          <p className="panel-copy" style={{ padding: 'var(--space-3)' }}>
            No gate passes found.
          </p>
        ) : (
          <div className="scroll-panel gate-pass-scroll">
            <div className="gate-pass-card-grid">
              {rows.map((row) => {
                if (!isAdmin && row.status === 'pending') return null

                const badge = statusBadge(row.status)
                const isPending = row.status === 'pending'
                const isIssued = row.status === 'issued'
                const isCleared = row.status === 'completed' && row.exit_photo_url

                if (isCleared) {
                  return (
                    <button
                      key={row.id}
                      type="button"
                      className="gate-pass-card gate-pass-card-photo"
                      onClick={() => setPhotoDetail(row)}
                    >
                      <img src={row.exit_photo_url} alt="" className="gate-pass-card-photo-img" />
                      <span className="gate-pass-card-photo-meta">
                        <strong>{row.pass_code}</strong>
                        <span className="muted">{row.completed_at_label || row.generated_at_label || '—'}</span>
                      </span>
                    </button>
                  )
                }

                return (
                  <article key={row.id} className="gate-pass-card">
                    <div className="gate-pass-card-head">
                      <div className="min-w-0">
                        <strong className="gate-pass-card-name">{row.pass_code}</strong>
                        <div className="muted">{row.generated_at_label || '—'}</div>
                      </div>
                      <span className={badge.className}>{badge.label}</span>
                    </div>
                    <div className="gate-pass-card-actions">
                      {isAdmin ? (
                        <>
                          <Button type="button" size="sm" variant="secondary" onClick={() => setViewPass(row)}>
                            View
                          </Button>
                          {isPending ? (
                            <Button type="button" size="sm" disabled={busy} onClick={() => handleAdminDone(row)}>
                              Done
                            </Button>
                          ) : null}
                          {isIssued ? (
                            <Button type="button" size="sm" onClick={() => doPrint(row)}>
                              Print
                            </Button>
                          ) : null}
                        </>
                      ) : isIssued ? (
                        <Button
                          type="button"
                          size="sm"
                          onClick={() => {
                            setCompleteTarget(row)
                            setExitPhoto(null)
                          }}
                        >
                          Done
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
        open={Boolean(completeTarget)}
        title="Clear gate pass"
        onClose={() => {
          if (busy) return
          setCompleteTarget(null)
          setExitPhoto(null)
        }}
        hideFooter
        size="md"
      >
        {completeTarget ? (
          <form className="form-grid" onSubmit={handleComplete}>
            <p className="panel-copy full">{completeTarget.pass_code}</p>
            <div className="full">
              <ImageCaptureField
                id="gp_exit_photo"
                label="Gate pass photo"
                value={exitPhoto}
                required
                onChange={setExitPhoto}
                filenamePrefix="gate-pass"
              />
            </div>
            <div className="form-actions full">
              <Button
                type="button"
                variant="ghost"
                disabled={busy}
                onClick={() => {
                  setCompleteTarget(null)
                  setExitPhoto(null)
                }}
              >
                Cancel
              </Button>
              <Button type="submit" disabled={busy || !exitPhoto}>
                {busy ? 'Saving…' : 'Done'}
              </Button>
            </div>
          </form>
        ) : null}
      </Modal>

      <Modal
        open={Boolean(photoDetail)}
        title="Gate pass photo"
        onClose={() => setPhotoDetail(null)}
        hideFooter
        size="md"
      >
        {photoDetail ? (
          <div className="form-grid">
            <div className="panel-head full" style={{ marginBottom: 0 }}>
              <div>
                <h3 style={{ margin: 0 }}>{photoDetail.pass_code}</h3>
                <p className="panel-copy" style={{ margin: '4px 0 0' }}>
                  {photoDetail.completed_at_label || photoDetail.generated_at_label || '—'}
                </p>
              </div>
              <span className={statusBadge(photoDetail.status).className}>
                {statusBadge(photoDetail.status).label}
              </span>
            </div>
            {photoDetail.exit_photo_url ? (
              <div className="full">
                <img src={photoDetail.exit_photo_url} alt="Gate pass" className="gate-pass-detail-photo" />
              </div>
            ) : null}
            <div className="form-actions full">
              <Button type="button" variant="ghost" onClick={() => setPhotoDetail(null)}>
                Close
              </Button>
            </div>
          </div>
        ) : null}
      </Modal>
    </div>
  )
}
