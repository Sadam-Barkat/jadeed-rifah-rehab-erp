import { useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { formatPkr } from '../../lib/format'
import Button from '../../components/ui/Button'
import Modal from '../../components/ui/Modal'
import Pagination from '../../components/ui/Pagination'
import { SkeletonCards } from '../../components/ui/Skeleton'
import '../pages.css'

const TABS = [
  { id: 'plans', label: 'Fee plans' },
  { id: 'extensions', label: 'Extensions' },
]
const VALID = new Set(TABS.map((t) => t.id))
const PAGE_SIZE = 12

const emptyPlan = {
  name: '',
  program_days: '30',
  amount: '',
  description: '',
  status: 'active',
}

function paginate(list, page, size = PAGE_SIZE) {
  const total = list.length
  const lastPage = Math.max(1, Math.ceil(total / size) || 1)
  const current = Math.min(Math.max(1, page), lastPage)
  const start = (current - 1) * size
  return { rows: list.slice(start, start + size), page: current, lastPage, total }
}

export default function FeePlansAdminPage() {
  const [searchParams, setSearchParams] = useSearchParams()
  const raw = searchParams.get('tab') || 'plans'
  const tab = VALID.has(raw) ? raw : 'plans'

  function setTab(id) {
    setSearchParams(id === 'plans' ? {} : { tab: id }, { replace: true })
  }

  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [packages, setPackages] = useState([])
  const [extensions, setExtensions] = useState([])
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [page, setPage] = useState(1)
  const [planForm, setPlanForm] = useState(emptyPlan)
  const [editingId, setEditingId] = useState(null)
  const [planOpen, setPlanOpen] = useState(false)
  const [rejectOpen, setRejectOpen] = useState(null)
  const [rejectReason, setRejectReason] = useState('')

  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search.trim()), 350)
    return () => clearTimeout(t)
  }, [search])

  useEffect(() => {
    setPage(1)
    setSearch('')
    setDebouncedSearch('')
  }, [tab])

  async function load() {
    setLoading(true)
    try {
      if (tab === 'plans') {
        const res = await api('/fee-packages')
        setPackages(res.data || [])
      } else {
        const q = new URLSearchParams({ per_page: '50' })
        if (debouncedSearch) q.set('search', debouncedSearch)
        const res = await api(`/plan-extensions?${q}`)
        setExtensions(res.data || [])
      }
    } catch (err) {
      toast.error(err.message || 'Failed to load')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    load()
  }, [tab, debouncedSearch])

  const filteredPackages = useMemo(() => {
    const q = debouncedSearch.toLowerCase()
    if (!q) return packages
    return packages.filter(
      (p) =>
        String(p.name || '').toLowerCase().includes(q) ||
        String(p.program_days || '').includes(q) ||
        String(p.amount || '').includes(q)
    )
  }, [packages, debouncedSearch])

  const plansPage = useMemo(() => paginate(filteredPackages, page), [filteredPackages, page])
  const extPage = useMemo(() => paginate(extensions, page), [extensions, page])

  function openCreate() {
    setEditingId(null)
    setPlanForm(emptyPlan)
    setPlanOpen(true)
  }

  function openEdit(row) {
    setEditingId(row.id)
    setPlanForm({
      name: row.name || '',
      program_days: String(row.program_days || ''),
      amount: String(row.amount ?? ''),
      description: row.description || '',
      status: row.status || 'active',
    })
    setPlanOpen(true)
  }

  async function savePlan(e) {
    e.preventDefault()
    setSaving(true)
    try {
      const body = {
        name: planForm.name.trim(),
        program_days: Number(planForm.program_days),
        amount: Number(planForm.amount),
        description: planForm.description.trim() || null,
        status: planForm.status,
      }
      if (editingId) {
        await api(`/fee-packages/${editingId}`, { method: 'PUT', body })
        toast.success('Fee plan updated')
      } else {
        await api('/fee-packages', { method: 'POST', body })
        toast.success('Fee plan created')
      }
      setPlanOpen(false)
      await load()
    } catch (err) {
      toast.error(err.message || 'Save failed')
    } finally {
      setSaving(false)
    }
  }

  async function approveExt(row) {
    setSaving(true)
    try {
      await api(`/plan-extensions/${row.id}/approve`, { method: 'POST', body: {} })
      toast.success('Plan extended — finance notified')
      await load()
    } catch (err) {
      toast.error(err.message || 'Approve failed')
    } finally {
      setSaving(false)
    }
  }

  async function rejectExt(e) {
    e.preventDefault()
    if (!rejectOpen) return
    setSaving(true)
    try {
      await api(`/plan-extensions/${rejectOpen.id}/reject`, {
        method: 'POST',
        body: { reason: rejectReason || null },
      })
      toast.success('Extension rejected')
      setRejectOpen(null)
      setRejectReason('')
      await load()
    } catch (err) {
      toast.error(err.message || 'Reject failed')
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className="page-stack">
      <header className="page-header">
        <div>
          <p className="eyebrow">Admin</p>
          <h1>Fee plans</h1>
        </div>
        {tab === 'plans' ? (
          <Button type="button" onClick={openCreate}>
            Add plan
          </Button>
        ) : null}
      </header>

      <div className="filter-tabs no-print" role="tablist" aria-label="Fee plans">
        {TABS.map((t) => (
          <button
            key={t.id}
            type="button"
            role="tab"
            className={`filter-tab ${tab === t.id ? 'is-active' : ''}`}
            aria-selected={tab === t.id}
            onClick={() => setTab(t.id)}
          >
            {t.label}
          </button>
        ))}
      </div>

      <div className="list-toolbar no-print">
        <input
          type="search"
          className="ui-input"
          placeholder={tab === 'plans' ? 'Search plan / days' : 'Search patient / code'}
          value={search}
          onChange={(e) => {
            setSearch(e.target.value)
            setPage(1)
          }}
          aria-label="Search"
        />
      </div>

      {loading ? (
        <SkeletonCards count={4} />
      ) : tab === 'plans' ? (
        <>
          {plansPage.total === 0 ? (
            <section className="panel">
              <p className="panel-copy">No fee plans yet.</p>
            </section>
          ) : (
            <div className="scroll-panel">
              <table className="data-table fee-plans-table">
                <thead>
                  <tr>
                    <th>Name</th>
                    <th>Days</th>
                    <th>Amount</th>
                    <th>Status</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {plansPage.rows.map((row) => (
                    <tr key={row.id}>
                      <td>
                        <strong>{row.name}</strong>
                        {row.description ? <div className="muted">{row.description}</div> : null}
                      </td>
                      <td>{row.program_days}</td>
                      <td>{formatPkr(row.amount)}</td>
                      <td>
                        <span className="badge">{row.status}</span>
                      </td>
                      <td>
                        <Button type="button" variant="ghost" onClick={() => openEdit(row)}>
                          Edit
                        </Button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <Pagination page={plansPage.page} lastPage={plansPage.lastPage} onChange={setPage} />
        </>
      ) : (
        <>
          {extPage.total === 0 ? (
            <section className="panel">
              <p className="panel-copy">No extension requests.</p>
            </section>
          ) : (
            <div className="entity-card-scroll"><div className="entity-card-grid">
              {extPage.rows.map((row) => (
                <article key={row.id} className="entity-card">
                  <div className="entity-card-top">
                    <div>
                      <p className="entity-card-code">{row.extension_code}</p>
                      <h3>{row.patient?.full_name || 'Patient'}</h3>
                    </div>
                    <span className="badge">{row.status}</span>
                  </div>
                  <dl className="entity-card-meta">
                    <div>
                      <dt>Plan</dt>
                      <dd>
                        {row.from_program_days}d → {row.to_program_days}d (+{row.add_program_days})
                      </dd>
                    </div>
                    <div>
                      <dt>Package</dt>
                      <dd>
                        {row.package_name} · {formatPkr(row.amount)}
                      </dd>
                    </div>
                    <div>
                      <dt>Requested by</dt>
                      <dd>{row.requested_by_name || '—'}</dd>
                    </div>
                  </dl>
                  {row.status === 'pending' ? (
                    <div className="entity-card-actions">
                      <Button type="button" disabled={saving} onClick={() => approveExt(row)}>
                        Approve
                      </Button>
                      <Button
                        type="button"
                        variant="ghost"
                        disabled={saving}
                        onClick={() => {
                          setRejectOpen(row)
                          setRejectReason('')
                        }}
                      >
                        Reject
                      </Button>
                    </div>
                  ) : null}
                </article>
              ))}
            </div></div>
          )}
          <Pagination page={extPage.page} lastPage={extPage.lastPage} onChange={setPage} />
        </>
      )}

      <Modal
        open={planOpen}
        onClose={() => setPlanOpen(false)}
        title={editingId ? 'Edit fee plan' : 'Add fee plan'}
        hideFooter
      >
        <form className="form-grid" onSubmit={savePlan}>
          <div className="ui-field">
            <label htmlFor="fp_name">Name</label>
            <input
              id="fp_name"
              className="ui-input"
              required
              value={planForm.name}
              onChange={(e) => setPlanForm((p) => ({ ...p, name: e.target.value }))}
            />
          </div>
          <div className="ui-field">
            <label htmlFor="fp_days">Days</label>
            <input
              id="fp_days"
              className="ui-input"
              type="number"
              min="1"
              max="730"
              required
              value={planForm.program_days}
              onChange={(e) => setPlanForm((p) => ({ ...p, program_days: e.target.value }))}
            />
          </div>
          <div className="ui-field">
            <label htmlFor="fp_amount">Amount (PKR)</label>
            <input
              id="fp_amount"
              className="ui-input"
              type="number"
              min="0"
              step="0.01"
              required
              value={planForm.amount}
              onChange={(e) => setPlanForm((p) => ({ ...p, amount: e.target.value }))}
            />
          </div>
          <div className="ui-field">
            <label htmlFor="fp_status">Status</label>
            <select
              id="fp_status"
              className="ui-select"
              value={planForm.status}
              onChange={(e) => setPlanForm((p) => ({ ...p, status: e.target.value }))}
            >
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>
          <div className="ui-field full">
            <label htmlFor="fp_desc">Description</label>
            <input
              id="fp_desc"
              className="ui-input"
              value={planForm.description}
              onChange={(e) => setPlanForm((p) => ({ ...p, description: e.target.value }))}
            />
          </div>
          <div className="form-actions full">
            <Button type="button" variant="ghost" onClick={() => setPlanOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={saving}>
              {saving ? 'Saving…' : 'Save'}
            </Button>
          </div>
        </form>
      </Modal>

      <Modal open={!!rejectOpen} onClose={() => setRejectOpen(null)} title="Reject extension" hideFooter>
        <form className="form-grid" onSubmit={rejectExt}>
          <div className="ui-field full">
            <label htmlFor="px_reason">Reason</label>
            <input
              id="px_reason"
              className="ui-input"
              value={rejectReason}
              onChange={(e) => setRejectReason(e.target.value)}
            />
          </div>
          <div className="form-actions full">
            <Button type="button" variant="ghost" onClick={() => setRejectOpen(null)}>
              Cancel
            </Button>
            <Button type="submit" disabled={saving}>
              {saving ? 'Saving…' : 'Reject'}
            </Button>
          </div>
        </form>
      </Modal>
    </div>
  )
}
