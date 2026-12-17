import { useEffect, useMemo, useState } from 'react'
import { Link, useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { formatPkrExact } from '../../lib/format'
import { useAuth } from '../../context/AuthContext'
import Button from '../../components/ui/Button'
import Modal from '../../components/ui/Modal'
import { SkeletonCards } from '../../components/ui/Skeleton'
import '../pages.css'

const STAGE_TABS = [
  { value: 'patients', label: 'Patients' },
  { value: 'pending', label: 'Request pending' },
  { value: 'discharged', label: 'Discharged' },
]

function badgeClass(level) {
  if (level === 'emergency') return 'badge badge-emergency'
  if (level === 'serious') return 'badge badge-danger'
  if (level === 'watch') return 'badge badge-warn'
  if (level === 'normal') return 'badge badge-ok'
  if (level === 'pending') return 'badge badge-warn'
  if (level === 'discharged') return 'badge badge-success'
  return 'badge badge-muted'
}

function conditionLabel(level) {
  if (level === 'serious') return 'Critical'
  if (level === 'emergency') return 'Emergency'
  if (level === 'watch') return 'Watch'
  if (level === 'normal') return 'Normal'
  if (level === 'pending') return 'Request pending'
  if (level === 'discharged') return 'Discharged'
  return level || '—'
}

export default function DischargePage() {
  const location = useLocation()
  const navigate = useNavigate()
  const [searchParams, setSearchParams] = useSearchParams()
  const { user } = useAuth()
  const isAdmin = user?.role_slug === 'admin'
  const isConsultant =
    user?.role_slug === 'consultant-psychiatrist'
    || user?.role_slug === 'medical-officer'
    || user?.role_slug === 'doctor'

  const defaultStage = isAdmin ? 'pending' : 'patients'
  const requestedRaw = searchParams.get('stage') || defaultStage
  const requested = requestedRaw === 'normal' ? 'patients' : requestedRaw
  const activeStage = STAGE_TABS.some((t) => t.value === requested) ? requested : defaultStage

  const backTo = location.state?.backTo
  const presetAdmissionId = location.state?.admissionId
    ? String(location.state.admissionId)
    : ''

  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [rows, setRows] = useState([])
  const [counts, setCounts] = useState({
    patients: 0,
    pending: 0,
    discharged: 0,
  })
  const [search, setSearch] = useState('')
  const [debounced, setDebounced] = useState('')
  const [selected, setSelected] = useState(null)

  const tabs = useMemo(() => {
    if (isAdmin) {
      return STAGE_TABS.filter((t) => t.value === 'pending' || t.value === 'discharged')
    }
    return STAGE_TABS
  }, [isAdmin])

  useEffect(() => {
    const t = setTimeout(() => setDebounced(search.trim()), 350)
    return () => clearTimeout(t)
  }, [search])

  async function load() {
    setLoading(true)
    try {
      const q = new URLSearchParams({ stage: activeStage })
      if (debounced) q.set('search', debounced)
      const res = await api(`/discharges/board?${q}`)
      const list = res.data || []
      setRows(list)
      if (res.meta?.counts) {
        setCounts({
          patients: Number(res.meta.counts.patients ?? res.meta.counts.normal ?? 0),
          pending: Number(res.meta.counts.pending || 0),
          discharged: Number(res.meta.counts.discharged || 0),
        })
      }
      if (presetAdmissionId) {
        const hit = list.find((r) => String(r.admission_id) === presetAdmissionId)
        if (hit) setSelected(hit)
      }
    } catch (err) {
      toast.error(err.message || 'Failed to load discharge board')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    load()
  }, [activeStage, debounced])

  function setStage(value) {
    const next = new URLSearchParams(searchParams)
    next.set('stage', value)
    setSearchParams(next, { replace: true })
    setSelected(null)
  }

  async function openCard(row) {
    if (row.stage === 'discharged' || activeStage === 'discharged') {
      setSelected(row)
      return
    }
    try {
      const res = await api(`/discharges/clearance/${row.admission_id}`)
      setSelected({
        ...(res.data || row),
        condition: res.data?.condition || row.condition,
        condition_label: res.data?.condition_label || row.condition_label,
        stage: row.stage || activeStage,
      })
    } catch (err) {
      toast.error(err.message || 'Failed to load details')
    }
  }

  const feeCleared = Boolean(selected?.fee?.fee_cleared)
  const planCleared = Boolean(selected?.fee?.plan_cleared ?? selected?.fee?.fee_cleared)
  const canteenCleared = Boolean(selected?.fee?.canteen_cleared ?? true)
  const isPatientsTab = activeStage === 'patients'
  const isPending = activeStage === 'pending' || selected?.stage === 'pending'
  const isDischarged = activeStage === 'discharged' || selected?.stage === 'discharged'
  const canRequest = isConsultant && isPatientsTab && !isPending && !isDischarged
  const canConfirm = isAdmin && isPending

  async function notifyFinance() {
    if (!selected?.admission_id) return
    setSaving(true)
    try {
      const data = await api('/discharges/notify-finance', {
        method: 'POST',
        body: { admission_id: Number(selected.admission_id) },
      })
      toast.success(data.message || 'Finance notified')
    } catch (err) {
      toast.error(err.message || 'Could not notify Finance')
    } finally {
      setSaving(false)
    }
  }

  async function notifyCanteen() {
    if (!selected?.admission_id) return
    setSaving(true)
    try {
      const data = await api('/discharges/notify-canteen', {
        method: 'POST',
        body: { admission_id: Number(selected.admission_id) },
      })
      toast.success(data.message || 'Canteen notified')
    } catch (err) {
      toast.error(err.message || 'Could not notify Canteen')
    } finally {
      setSaving(false)
    }
  }

  async function requestDischarge() {
    if (!selected?.admission_id) return
    setSaving(true)
    try {
      await api('/discharges/request', {
        method: 'POST',
        body: { admission_id: Number(selected.admission_id) },
      })
      toast.success('Discharge requested — waiting for admin')
      setSelected(null)
      setStage('pending')
    } catch (err) {
      toast.error(err.message || 'Request failed')
    } finally {
      setSaving(false)
    }
  }

  async function confirmDischarge() {
    if (!selected?.admission_id) return
    setSaving(true)
    try {
      const data = await api('/discharges', {
        method: 'POST',
        body: { admission_id: Number(selected.admission_id) },
      })
      toast.success(`Discharge ${data.data.discharge_code} completed`)
      setSelected(null)
      if (backTo) {
        navigate(backTo, { replace: true })
      } else {
        setStage('discharged')
        await load()
      }
    } catch (err) {
      toast.error(err.message || 'Confirm failed')
    } finally {
      setSaving(false)
    }
  }

  const emptyCopy = useMemo(() => {
    const label = STAGE_TABS.find((t) => t.value === activeStage)?.label || 'this'
    return `No ${label.toLowerCase()} patients.`
  }, [activeStage])

  const detailRows = selected
    ? [
        ['Code', selected.patient?.patient_code || '—'],
        ['Phone', selected.patient?.phone || '—'],
        ['Joined', selected.admitted_at_label || '—'],
        [
          'Bed',
          [selected.room_name, selected.bed_code].filter(Boolean).join(' · ') || '—',
        ],
        ['Package', selected.package_name || '—'],
        ['Condition', conditionLabel(selected.condition || activeStage)],
        ...(selected.fee && !isDischarged
          ? [
              [
                'Plan fee',
                selected.fee.plan_cleared
                  ? 'Cleared'
                  : `Due ${formatPkrExact(selected.fee.balance ?? 0)}`,
              ],
              [
                'Canteen',
                selected.fee.canteen_cleared
                  ? 'Cleared'
                  : `Due ${formatPkrExact(selected.fee.canteen_balance ?? 0)}`,
              ],
            ]
          : []),
        ...(isDischarged
          ? [
              ['Discharged', selected.discharged_at_label || '—'],
              ['Discharge code', selected.discharge_code || '—'],
            ]
          : [
              ['Total fee', formatPkrExact(selected.fee?.total_fee)],
              ['Paid', formatPkrExact(selected.fee?.paid_amount)],
              ['Remaining', formatPkrExact(selected.fee?.balance)],
              ['Fee status', feeCleared ? 'Cleared' : 'Not cleared'],
            ]),
      ]
    : []

  return (
    <div className="page">
      <div className="page-header no-print">
        <div>
          <p className="eyebrow">Patient Care</p>
          <h2>Discharge</h2>
        </div>
        <div className="page-actions">
          {backTo ? (
            <Link className="ui-btn ui-btn-back ui-btn-md" to={backTo}>
              Back
            </Link>
          ) : null}
        </div>
      </div>

      <section className="panel no-print">
        <div className="panel-head">
          <h3>Patients</h3>
        </div>

        <div className="page-tabs" role="tablist" aria-label="Discharge stages">
          {tabs.map((tab) => (
            <button
              key={tab.value}
              type="button"
              role="tab"
              aria-selected={activeStage === tab.value}
              className={`page-tab${activeStage === tab.value ? ' is-active' : ''}`}
              onClick={() => setStage(tab.value)}
            >
              {tab.label} ({counts[tab.value] ?? 0})
            </button>
          ))}
        </div>

        <div className="list-toolbar petty-list-toolbar">
          <input
            className="ui-input"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search patient or code"
            aria-label="Search patients"
          />
        </div>

        {loading ? (
          <SkeletonCards count={4} />
        ) : rows.length === 0 ? (
          <p className="panel-copy">{emptyCopy}</p>
        ) : (
          <div className="entity-card-scroll"><div className="entity-card-grid">
            {rows.map((row) => {
              const duesOpen = activeStage !== 'discharged' && row.fee && !row.fee.fee_cleared
              return (
              <button
                key={`${row.admission_id}-${row.discharge_id || row.condition || activeStage}`}
                type="button"
                className={`entity-card fees-click-card${duesOpen ? ' is-dues-due' : ''}`}
                onClick={() => openCard(row)}
              >
                <div className="entity-card-top">
                  <div>
                    <p className="entity-card-code">
                      {row.patient?.patient_code || row.admission_code || '—'}
                    </p>
                    <h3>{row.patient?.full_name || 'Patient'}</h3>
                  </div>
                  <span className={badgeClass(row.condition || activeStage)}>
                    {conditionLabel(row.condition || activeStage)}
                  </span>
                </div>
                <dl className="entity-card-meta">
                  <div>
                    <dt>Bed</dt>
                    <dd>
                      {[row.room_name, row.bed_code].filter(Boolean).join(' · ') || '—'}
                    </dd>
                  </div>
                  {activeStage === 'discharged' ? (
                    <div>
                      <dt>Discharged</dt>
                      <dd>{row.discharged_at_label || '—'}</dd>
                    </div>
                  ) : (
                    <>
                      <div>
                        <dt>Joined</dt>
                        <dd>{row.admitted_at_label || '—'}</dd>
                      </div>
                      <div>
                        <dt>Plan</dt>
                        <dd className={row.fee?.plan_cleared === false ? 'is-dues-text' : undefined}>
                          {row.fee?.plan_cleared
                            ? 'Cleared'
                            : formatPkrExact(row.fee?.balance ?? 0)}
                        </dd>
                      </div>
                      <div>
                        <dt>Canteen</dt>
                        <dd className={row.fee?.canteen_cleared === false ? 'is-dues-text' : undefined}>
                          {row.fee?.canteen_cleared
                            ? 'Cleared'
                            : formatPkrExact(row.fee?.canteen_balance ?? 0)}
                        </dd>
                      </div>
                    </>
                  )}
                </dl>
              </button>
              )
            })}
          </div></div>
        )}
      </section>

      <Modal
        open={Boolean(selected)}
        title={selected?.patient?.full_name || 'Patient'}
        size="lg"
        hideFooter
        onClose={() => !saving && setSelected(null)}
      >
        {selected ? (
          <div className="discharge-modal-body">
            <div className="table-wrap">
              <table className="data-table discharge-detail-table">
                <tbody>
                  {detailRows.map(([label, value]) => (
                    <tr key={label}>
                      <th scope="row">{label}</th>
                      <td>{value}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {canRequest && !feeCleared ? (
              <p className="panel-copy discharge-fee-warn">{selected.fee?.block_reason}</p>
            ) : null}
            {canConfirm && !feeCleared ? (
              <p className="panel-copy discharge-fee-warn">{selected.fee?.block_reason}</p>
            ) : null}

            <div className="form-actions discharge-detail-actions">
              <Button type="button" variant="ghost" disabled={saving} onClick={() => setSelected(null)}>
                Close
              </Button>

              {canRequest && !planCleared ? (
                <Button type="button" disabled={saving} onClick={notifyFinance}>
                  {saving ? 'Sending…' : 'Notify Finance'}
                </Button>
              ) : null}

              {canRequest && !canteenCleared ? (
                <Button type="button" disabled={saving} onClick={notifyCanteen}>
                  {saving ? 'Sending…' : 'Notify Canteen'}
                </Button>
              ) : null}

              {canRequest && feeCleared ? (
                <Button type="button" disabled={saving} onClick={requestDischarge}>
                  {saving ? 'Sending…' : 'Send request to Admin'}
                </Button>
              ) : null}

              {canConfirm ? (
                <Button type="button" disabled={saving || !feeCleared} onClick={confirmDischarge}>
                  {saving ? 'Saving…' : 'Confirm discharge'}
                </Button>
              ) : null}
            </div>
          </div>
        ) : null}
      </Modal>
    </div>
  )
}
