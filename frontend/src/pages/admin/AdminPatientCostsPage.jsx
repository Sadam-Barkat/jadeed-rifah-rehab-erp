import { useEffect, useMemo, useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { formatPkrExact } from '../../lib/format'
import { currentYearMonthPlain } from '../../components/dashboard/DateRangeFilter'
import Button from '../../components/ui/Button'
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

export default function AdminPatientCostsPage() {
  const [year, setYear] = useState(String(CURRENT.year))
  const [month, setMonth] = useState(String(CURRENT.month))
  const [date, setDate] = useState('')
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [loading, setLoading] = useState(true)
  const [years, setYears] = useState([String(CURRENT.year)])
  const [rows, setRows] = useState([])
  const [detail, setDetail] = useState(null)

  useEffect(() => {
    if (year === 'all' && month !== 'none') setMonth('none')
  }, [year, month])

  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search.trim().toLowerCase()), 350)
    return () => clearTimeout(t)
  }, [search])

  async function load() {
    setLoading(true)
    try {
      const q = new URLSearchParams()
      if (year) q.set('year', year)
      if (month) q.set('month', month)
      if (date) q.set('date', date)
      const res = await api(`/patient-costs?${q}`)
      const data = res.data || {}
      setRows(Array.isArray(data.patients) ? data.patients : [])
      const y = Array.isArray(res.meta?.available_years) ? res.meta.available_years.map(String) : []
      setYears(y.length ? y : [String(CURRENT.year)])
    } catch (err) {
      toast.error(err.message || 'Failed to load patient costs')
      setRows([])
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    load()
  }, [year, month, date])

  const yearOptions = useMemo(() => {
    const set = new Set([String(CURRENT.year), ...years.map(String)])
    return [...set].sort()
  }, [years])

  const filtered = useMemo(() => {
    if (!debouncedSearch) return rows
    return rows.filter((r) => {
      const hay = `${r.full_name || ''} ${r.patient_code || ''}`.toLowerCase()
      return hay.includes(debouncedSearch)
    })
  }, [rows, debouncedSearch])

  function resetFilters() {
    setYear(String(CURRENT.year))
    setMonth(String(CURRENT.month))
    setDate('')
    setSearch('')
  }

  function handleYearChange(next) {
    setYear(next)
    if (next === 'all') setMonth('none')
    else if (month === 'none') setMonth('all')
  }

  return (
    <div className="page-stack">
      <header className="page-header">
        <div>
          <p className="eyebrow">Admin</p>
          <h1>Patient costs</h1>
        </div>
      </header>

      <div className="list-toolbar patient-cost-toolbar no-print">
        <div className="patient-cost-toolbar-filters">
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
          <input
            type="search"
            className="ui-input patient-cost-search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search patient"
            aria-label="Search patient"
          />
          <Button type="button" size="sm" variant="secondary" disabled={loading} onClick={resetFilters}>
            Reset
          </Button>
        </div>
      </div>

      <section className="panel">
        <div className="panel-head">
          <h3 style={{ margin: 0 }}>Active patients</h3>
        </div>

        {loading ? (
          <SkeletonCards count={6} />
        ) : filtered.length === 0 ? (
          <p className="panel-copy" style={{ padding: 'var(--space-3)' }}>
            No active patients found.
          </p>
        ) : (
          <div className="scroll-panel patient-cost-scroll">
            <div className="patient-cost-card-grid">
              {filtered.map((row) => (
                <button
                  key={row.id}
                  type="button"
                  className="patient-cost-card"
                  onClick={() => setDetail(row)}
                >
                  <div className="patient-cost-card-head">
                    <strong className="patient-cost-card-name">{row.full_name || '—'}</strong>
                    <span className="patient-cost-card-code">{row.patient_code || ''}</span>
                  </div>
                  <div className="patient-cost-card-meta">
                    <span className="patient-cost-pill patient-cost-pill-med">
                      Med {formatPkrExact(row.medicine_cost)}
                    </span>
                    <span className="patient-cost-pill patient-cost-pill-cook">
                      Cook {formatPkrExact(row.cook_cost)}
                    </span>
                  </div>
                  <div className="patient-cost-card-total">{formatPkrExact(row.total_cost)}</div>
                </button>
              ))}
            </div>
          </div>
        )}
      </section>

      <Modal open={Boolean(detail)} title="Cost breakdown" onClose={() => setDetail(null)} hideFooter size="md">
        {detail ? (
          <div className="form-grid">
            <div className="panel-head full" style={{ marginBottom: 0 }}>
              <div>
                <h3 style={{ margin: 0 }}>{detail.full_name}</h3>
                <p className="panel-copy" style={{ margin: '4px 0 0' }}>
                  {detail.patient_code || '—'}
                </p>
              </div>
            </div>
            <div className="full patient-cost-breakdown">
              <div className="patient-cost-breakdown-row is-med">
                <span>Medicine</span>
                <strong>{formatPkrExact(detail.medicine_cost)}</strong>
              </div>
              <div className="patient-cost-breakdown-row is-cook">
                <span>Cook</span>
                <strong>{formatPkrExact(detail.cook_cost)}</strong>
              </div>
              <div className="patient-cost-breakdown-row is-total">
                <span>Total</span>
                <strong>{formatPkrExact(detail.total_cost)}</strong>
              </div>
            </div>
            <div className="form-actions full">
              <Button type="button" variant="ghost" onClick={() => setDetail(null)}>
                Close
              </Button>
            </div>
          </div>
        ) : null}
      </Modal>
    </div>
  )
}
