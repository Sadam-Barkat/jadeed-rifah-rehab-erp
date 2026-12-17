import { useEffect, useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { formatPkr } from '../../lib/format'
import { useAuth } from '../../context/AuthContext'
import Button from '../../components/ui/Button'
import { SkeletonCards } from '../../components/ui/Skeleton'
import { currentYearMonthPlain } from '../../components/dashboard/DateRangeFilter'
import '../pages.css'

const CURRENT_YM = currentYearMonthPlain()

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

const REASON_MAX = 100

const emptyForm = {
  amount: '',
  notes: '',
  payment_method: 'cash',
  draw_date: new Date().toISOString().slice(0, 10),
}

const REASON_PREVIEW = 36

function enteredByLabel(row) {
  const name = row.entered_by || '—'
  return row.entered_by_code ? `${name} · ${row.entered_by_code}` : name
}

function reasonPreview(text) {
  const s = String(text || '').trim()
  if (!s) return '—'
  if (s.length <= REASON_PREVIEW) return s
  return `${s.slice(0, REASON_PREVIEW)}...`
}

export default function OwnerDrawsPanel() {
  const { user } = useAuth()
  const isAdmin = user?.role_slug === 'admin'
  const canAdd = user?.role_slug === 'finance'
  const [form, setForm] = useState(emptyForm)
  const [rows, setRows] = useState([])
  const [years, setYears] = useState([Number(CURRENT_YM.year)])
  const [year, setYear] = useState(String(CURRENT_YM.year))
  const [month, setMonth] = useState(String(CURRENT_YM.month))
  const [dateFilter, setDateFilter] = useState('')
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [saving, setSaving] = useState(false)
  const [ready, setReady] = useState(false)
  const [tableLoading, setTableLoading] = useState(false)

  function setField(key, value) {
    setForm((prev) => ({ ...prev, [key]: value }))
  }

  function resetFilters() {
    setYear(String(CURRENT_YM.year))
    setMonth(String(CURRENT_YM.month))
    setDateFilter('')
    setSearch('')
  }

  async function load() {
    const q = new URLSearchParams({ per_page: '50' })
    if (debouncedSearch) q.set('q', debouncedSearch)
    if (dateFilter) {
      q.set('date', dateFilter)
    } else {
      if (year) q.set('year', String(year))
      if (month) q.set('month', String(month))
    }
    const res = await api(`/owner-draws?${q}`)
    setRows(res.data || [])
    setYears(res.meta?.available_years?.length ? res.meta.available_years : [Number(CURRENT_YM.year)])
  }

  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search.trim()), 350)
    return () => clearTimeout(t)
  }, [search])

  useEffect(() => {
    setTableLoading(true)
    load()
      .catch((err) => toast.error(err.message || 'Failed to load owner draws'))
      .finally(() => {
        setTableLoading(false)
        setReady(true)
      })
  }, [debouncedSearch, year, month, dateFilter])

  async function handleSubmit(e) {
    e.preventDefault()
    if (!canAdd) return
    if (!form.amount || Number(form.amount) <= 0) {
      toast.error('Amount is required')
      return
    }
    const reason = form.notes.trim()
    if (!reason) {
      toast.error('Reason is required')
      return
    }
    if (reason.length > REASON_MAX) {
      toast.error(`Reason max ${REASON_MAX} characters`)
      return
    }
    setSaving(true)
    try {
      const res = await api('/owner-draws', {
        method: 'POST',
        body: {
          amount: Number(form.amount),
          notes: reason,
          payment_method: form.payment_method || 'cash',
          draw_date: form.draw_date || null,
        },
      })
      toast.success(`${res.data.draw_code} recorded`)
      setForm(emptyForm)
      await load()
    } catch (err) {
      toast.error(err.message || 'Failed to save owner draw')
    } finally {
      setSaving(false)
    }
  }

  if (!ready && tableLoading) {
    return <SkeletonCards count={2} />
  }

  const filters = (
    <div className="list-toolbar petty-list-toolbar no-print">
      <select
        className="ui-select"
        value={year}
        disabled={Boolean(dateFilter)}
        onChange={(e) => {
          setYear(e.target.value)
          setDateFilter('')
        }}
        aria-label="Year"
      >
        <option value="">Year</option>
        {years.map((y) => (
          <option key={y} value={String(y)}>
            {y}
          </option>
        ))}
      </select>
      <select
        className="ui-select"
        value={month}
        disabled={Boolean(dateFilter) || !year}
        onChange={(e) => {
          setMonth(e.target.value)
          setDateFilter('')
        }}
        aria-label="Month"
      >
        <option value="">Month</option>
        {MONTH_OPTIONS.map((m) => (
          <option key={m.value} value={m.value}>
            {m.label}
          </option>
        ))}
      </select>
      <input
        className="ui-input"
        type="date"
        value={dateFilter}
        onChange={(e) => {
          setDateFilter(e.target.value)
          if (e.target.value) {
            setYear('')
            setMonth('')
          }
        }}
        aria-label="Date"
      />
      <input
        className="ui-input"
        type="search"
        value={search}
        onChange={(e) => setSearch(e.target.value)}
        placeholder="Search"
        aria-label="Search"
      />
      <Button type="button" size="sm" variant="secondary" onClick={resetFilters}>
        Reset
      </Button>
    </div>
  )

  return (
    <>
      {canAdd ? (
        <form className="panel form-grid no-print" onSubmit={handleSubmit}>
          <div className="panel-head full">
            <h3>Add owner draw</h3>
          </div>
          <div className="ui-field">
            <label htmlFor="od_amount">Amount (PKR)</label>
            <input
              id="od_amount"
              className="ui-input"
              type="number"
              min="0.01"
              step="0.01"
              required
              value={form.amount}
              onChange={(e) => setField('amount', e.target.value)}
            />
          </div>
          <div className="ui-field">
            <div className="owner-draw-reason-label">
              <label htmlFor="od_notes">Reason</label>
              <span className="muted owner-draw-reason-count" aria-live="polite">
                {form.notes.length}/{REASON_MAX}
              </span>
            </div>
            <input
              id="od_notes"
              className="ui-input"
              value={form.notes}
              onChange={(e) => setField('notes', e.target.value.slice(0, REASON_MAX))}
              required
              minLength={3}
              maxLength={REASON_MAX}
            />
          </div>
          <div className="ui-field">
            <label htmlFor="od_pay">Payment</label>
            <select
              id="od_pay"
              className="ui-select"
              value={form.payment_method}
              onChange={(e) => setField('payment_method', e.target.value)}
            >
              <option value="cash">Cash</option>
              <option value="bank">Bank</option>
              <option value="jazzcash">JazzCash</option>
              <option value="easypaisa">Easypaisa</option>
              <option value="other">Other</option>
            </select>
          </div>
          <div className="ui-field">
            <label htmlFor="od_date">Date</label>
            <input
              id="od_date"
              className="ui-input"
              type="date"
              value={form.draw_date}
              onChange={(e) => setField('draw_date', e.target.value)}
            />
          </div>
          <div className="form-actions full">
            <Button type="submit" disabled={saving}>
              {saving ? 'Saving…' : 'Save draw'}
            </Button>
          </div>
        </form>
      ) : null}

      <section className="panel">
        <div className="panel-head no-print">
          <h3 style={{ margin: 0 }}>{isAdmin ? 'Owner draws history' : 'Owner draws'}</h3>
          {filters}
        </div>
        {tableLoading ? (
          <SkeletonCards count={isAdmin ? 3 : 1} />
        ) : rows.length === 0 ? (
          <p className="panel-copy" style={{ padding: 'var(--space-3)' }}>
            No owner draws yet.
          </p>
        ) : isAdmin ? (
          <div className="scroll-panel owner-draw-scroll">
            <div className="owner-draw-card-grid">
              {rows.map((row) => (
                <article key={row.id} className="owner-draw-card">
                  <div className="owner-draw-card-head">
                    <div className="min-w-0">
                      <strong className="owner-draw-card-amount">{formatPkr(row.amount)}</strong>
                      <div className="muted owner-draw-card-code">{row.draw_code}</div>
                    </div>
                    <span className="badge badge-ok">{row.payment_method || 'cash'}</span>
                  </div>
                  <dl className="owner-draw-card-meta">
                    <div>
                      <dt>Date</dt>
                      <dd>{row.draw_date || '—'}</dd>
                    </div>
                    <div>
                      <dt>Added by</dt>
                      <dd>{enteredByLabel(row)}</dd>
                    </div>
                    <div className="full">
                      <dt>Reason</dt>
                      <dd className="owner-draw-reason-full">{row.notes || '—'}</dd>
                    </div>
                    {row.created_at_label ? (
                      <div className="full">
                        <dt>Recorded</dt>
                        <dd>{row.created_at_label}</dd>
                      </div>
                    ) : null}
                  </dl>
                </article>
              ))}
            </div>
          </div>
        ) : (
          <div className="scroll-panel">
            <table className="data-table">
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Amount</th>
                  <th>Payment</th>
                  <th>Reason</th>
                  <th>Added by</th>
                  <th>Date</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((row) => (
                  <tr key={row.id}>
                    <td>{row.draw_code}</td>
                    <td>{formatPkr(row.amount)}</td>
                    <td>{row.payment_method || '—'}</td>
                    <td className="owner-draw-reason-cell" title={row.notes || ''}>
                      {reasonPreview(row.notes)}
                    </td>
                    <td>{enteredByLabel(row)}</td>
                    <td>{row.draw_date}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </>
  )
}
