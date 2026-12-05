import { useCallback, useEffect, useMemo, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { formatPkr } from '../../lib/format'
import { printStockRequestSlip } from '../../lib/printReport'
import { currentYearMonthPlain } from '../dashboard/DateRangeFilter'
import Button from '../ui/Button'
import ScrollSelect from '../ui/ScrollSelect'
import { SkeletonCards } from '../ui/Skeleton'
import '../../pages/pages.css'

const SUB_TABS = [
  { id: 'create', label: 'Create' },
  { id: 'pending', label: 'Pending' },
  { id: 'send_bill', label: 'Send bill' },
  { id: 'done', label: 'Done' },
]

const MONTH_OPTIONS = [
  { value: '1', label: 'Jan' },
  { value: '2', label: 'Feb' },
  { value: '3', label: 'Mar' },
  { value: '4', label: 'Apr' },
  { value: '5', label: 'May' },
  { value: '6', label: 'Jun' },
  { value: '7', label: 'Jul' },
  { value: '8', label: 'Aug' },
  { value: '9', label: 'Sep' },
  { value: '10', label: 'Oct' },
  { value: '11', label: 'Nov' },
  { value: '12', label: 'Dec' },
]

const CURRENT_YM = currentYearMonthPlain()

function emptyLine(department) {
  return {
    key: `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
    medicine_id: '',
    inventory_item_id: '',
    canteen_item_id: '',
    name: '',
    category: department === 'kitchen' ? 'kitchen' : '',
    unit: department === 'pharmacy' ? 'tablet' : 'pcs',
    form: department === 'pharmacy' ? 'tablet' : '',
    strength: '',
    generic_name: '',
    quantity: '1',
    unit_price: '0',
  }
}

function lineTotal(line) {
  return Number(line.quantity || 0) * Number(line.unit_price || 0)
}

function statusLabel(status) {
  return ({
    draft: 'Draft',
    pending_purchase: 'Awaiting signed & paid',
    awaiting_bill: 'Upload bill',
    pending_bill: 'Bill pending confirm',
    completed: 'Completed',
    rejected: 'Rejected',
  })[status] || status
}

/**
 * Shared purchase-request UI for pharmacy / inventory / kitchen / canteen.
 * catalogItems: [{ id, name, label?, unit, category, unit_price|unit_cost, form?, strength?, generic_name? }]
 */
export default function StockRequestPanel({
  department,
  catalogItems = [],
  categoryOptions = [],
}) {
  const [searchParams, setSearchParams] = useSearchParams()
  const rawSub = searchParams.get('sub') || 'create'
  const subTab = SUB_TABS.some((t) => t.id === rawSub) ? rawSub : 'create'

  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [draftId, setDraftId] = useState(null)
  const [draftCode, setDraftCode] = useState('')
  const [notes, setNotes] = useState('')
  const [lines, setLines] = useState([emptyLine(department)])
  const [list, setList] = useState([])
  const [listLoading, setListLoading] = useState(false)
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [filterYear, setFilterYear] = useState(String(CURRENT_YM.year))
  const [filterMonth, setFilterMonth] = useState(String(CURRENT_YM.month))
  const [filterDate, setFilterDate] = useState('')
  const [yearOptions, setYearOptions] = useState([Number(CURRENT_YM.year)])
  const [billFile, setBillFile] = useState(null)
  const [activeBillId, setActiveBillId] = useState(null)

  const total = useMemo(() => lines.reduce((sum, line) => sum + lineTotal(line), 0), [lines])

  const catalogOptions = useMemo(
    () => catalogItems.map((item) => ({
      value: String(item.id),
      label: item.label || `${item.name}${item.unit ? ` · ${item.unit}` : ''}`,
    })),
    [catalogItems]
  )

  function setSub(id) {
    const next = new URLSearchParams(searchParams)
    next.set('tab', 'receive')
    if (id === 'create') next.delete('sub')
    else next.set('sub', id)
    setSearchParams(next, { replace: true })
  }

  const loadList = useCallback(async () => {
    setListLoading(true)
    try {
      const statusMap = {
        pending: 'pending',
        send_bill: 'send_bill',
        done: 'completed',
        create: 'draft',
      }
      const q = new URLSearchParams({
        department,
        per_page: '100',
        status: statusMap[subTab] || 'draft',
      })
      if (debouncedSearch) q.set('search', debouncedSearch)
      if (filterDate) {
        q.set('date', filterDate)
      } else {
        if (filterYear) q.set('year', String(filterYear))
        if (filterMonth) q.set('month', String(filterMonth))
      }
      const res = await api(`/stock-requests?${q}`)
      setList(res.data || [])
      if (Array.isArray(res.meta?.available_years) && res.meta.available_years.length) {
        setYearOptions(res.meta.available_years)
      }
    } catch (err) {
      toast.error(err.message || 'Failed to load requests')
      setList([])
    } finally {
      setListLoading(false)
    }
  }, [department, subTab, debouncedSearch, filterYear, filterMonth, filterDate])

  const loadDraft = useCallback(async () => {
    setLoading(true)
    try {
      const res = await api(`/stock-requests?department=${department}&status=draft&per_page=5`)
      const draft = (res.data || [])[0]
      if (draft) {
        const full = await api(`/stock-requests/${draft.id}`)
        const row = full.data
        setDraftId(row.id)
        setDraftCode(row.request_code || '')
        setNotes(row.notes || '')
        setLines(
          (row.items || []).length
            ? row.items.map((item) => ({
              key: `i-${item.id}`,
              medicine_id: item.medicine_id ? String(item.medicine_id) : '',
              inventory_item_id: item.inventory_item_id ? String(item.inventory_item_id) : '',
              canteen_item_id: item.canteen_item_id ? String(item.canteen_item_id) : '',
              name: item.name || '',
              category: item.category || '',
              unit: item.unit || 'pcs',
              form: item.form || '',
              strength: item.strength || '',
              generic_name: item.generic_name || '',
              quantity: String(item.quantity ?? 1),
              unit_price: String(item.unit_price ?? 0),
            }))
            : [emptyLine(department)]
        )
      } else {
        setDraftId(null)
        setDraftCode('')
        setNotes('')
        setLines([emptyLine(department)])
      }
    } catch (err) {
      toast.error(err.message || 'Failed to load draft')
    } finally {
      setLoading(false)
    }
  }, [department])

  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search.trim()), 350)
    return () => clearTimeout(t)
  }, [search])

  useEffect(() => {
    if (subTab === 'create') loadDraft()
    else loadList()
  }, [subTab, loadDraft, loadList])

  function updateLine(key, patch) {
    setLines((prev) => prev.map((line) => (line.key === key ? { ...line, ...patch } : line)))
  }

  function pickCatalog(key, itemId) {
    const item = catalogItems.find((row) => String(row.id) === String(itemId))
    if (!item) {
      updateLine(key, {
        medicine_id: '',
        inventory_item_id: '',
        canteen_item_id: '',
        name: '',
      })
      return
    }
    const price = item.unit_price ?? item.unit_cost ?? 0
    const patch = {
      name: item.name,
      category: item.category || (department === 'kitchen' ? 'kitchen' : ''),
      unit: item.unit || 'pcs',
      form: item.form || '',
      strength: item.strength || '',
      generic_name: item.generic_name || '',
      unit_price: String(price ?? 0),
      quantity: '1',
      medicine_id: '',
      inventory_item_id: '',
      canteen_item_id: '',
    }
    if (department === 'pharmacy') patch.medicine_id = String(item.id)
    if (department === 'inventory' || department === 'kitchen') patch.inventory_item_id = String(item.id)
    if (department === 'canteen') patch.canteen_item_id = String(item.id)
    updateLine(key, patch)
  }

  function addLine() {
    setLines((prev) => [emptyLine(department), ...prev])
  }

  function removeLine(key) {
    setLines((prev) => (prev.length <= 1 ? prev : prev.filter((line) => line.key !== key)))
  }

  function buildItemsPayload() {
    return lines
      .filter((line) => String(line.name || '').trim())
      .map((line) => ({
        medicine_id: line.medicine_id ? Number(line.medicine_id) : null,
        inventory_item_id: line.inventory_item_id ? Number(line.inventory_item_id) : null,
        canteen_item_id: line.canteen_item_id ? Number(line.canteen_item_id) : null,
        name: line.name.trim(),
        category: line.category || null,
        unit: line.unit || 'pcs',
        form: line.form || null,
        strength: line.strength || null,
        generic_name: line.generic_name || null,
        quantity: Number(line.quantity || 0),
        unit_price: Number(line.unit_price || 0),
      }))
  }

  async function ensureDraftSaved() {
    const items = buildItemsPayload()
    if (!items.length) {
      toast.error('Add at least one item')
      return null
    }
    if (items.some((item) => !(item.quantity > 0))) {
      toast.error('Enter quantity on every line')
      return null
    }
    setSaving(true)
    try {
      if (draftId) {
        const res = await api(`/stock-requests/${draftId}`, {
          method: 'PUT',
          body: { notes: notes.trim() || null, items },
        })
        return res.data
      }
      const res = await api('/stock-requests', {
        method: 'POST',
        body: { department, notes: notes.trim() || null, items },
      })
      setDraftId(res.data.id)
      setDraftCode(res.data.request_code || '')
      return res.data
    } catch (err) {
      toast.error(err.message || 'Save failed')
      return null
    } finally {
      setSaving(false)
    }
  }

  async function seedLowStock() {
    setSaving(true)
    try {
      const res = await api('/stock-requests', {
        method: 'POST',
        body: { department, seed: 'low_stock', notes: notes.trim() || null },
      })
      toast.success(res.message || 'Low stock items added')
      await loadDraft()
    } catch (err) {
      toast.error(err.message || 'Failed to seed low stock')
    } finally {
      setSaving(false)
    }
  }

  async function saveDraft() {
    const row = await ensureDraftSaved()
    if (!row) return
    toast.success('Draft saved')
    await loadDraft()
  }

  async function submitForApproval() {
    const row = await ensureDraftSaved()
    if (!row) return
    setSaving(true)
    try {
      const res = await api(`/stock-requests/${row.id}/submit`, { method: 'POST' })
      toast.success(res.message || 'Sent for admin approval')
      printStockRequestSlip(res.data)
      setSub('pending')
    } catch (err) {
      toast.error(err.message || 'Submit failed')
    } finally {
      setSaving(false)
    }
  }

  async function printCurrent() {
    const row = await ensureDraftSaved()
    if (!row) return
    const full = await api(`/stock-requests/${row.id}`)
    printStockRequestSlip(full.data)
  }

  async function uploadBill(requestId) {
    if (!billFile) {
      toast.error('Select bill image')
      return
    }
    setSaving(true)
    try {
      const body = new FormData()
      body.append('bill_image', billFile)
      const res = await api(`/stock-requests/${requestId}/upload-bill`, { method: 'POST', body })
      toast.success(res.message || 'Bill sent')
      setBillFile(null)
      setActiveBillId(null)
      await loadList()
    } catch (err) {
      toast.error(err.message || 'Upload failed')
    } finally {
      setSaving(false)
    }
  }

  if (loading && subTab === 'create') {
    return <SkeletonCards count={3} />
  }

  return (
    <div className="stock-request-panel">
      <div className="page-tabs no-print" role="tablist" aria-label="Request stock steps">
        {SUB_TABS.map((tab) => (
          <button
            key={tab.id}
            type="button"
            role="tab"
            className={`page-tab${subTab === tab.id ? ' is-active' : ''}`}
            aria-selected={subTab === tab.id}
            onClick={() => setSub(tab.id)}
          >
            {tab.label}
          </button>
        ))}
      </div>

      {subTab === 'create' ? (
        <section className="panel form-grid">
          <div className="panel-head full">
            <h3>Create request{draftCode ? ` · ${draftCode}` : ''}</h3>
            <div className="form-actions" style={{ margin: 0 }}>
              <Button type="button" variant="secondary" disabled={saving} onClick={seedLowStock}>
                {department === 'kitchen' ? 'Add low kitchen items' : 'Add low / out of stock'}
              </Button>
              <Button type="button" variant="secondary" onClick={addLine}>Add item</Button>
            </div>
          </div>

          <div className="full scroll-panel dash-scroll-panel stock-request-lines-scroll">
            {lines.map((line) => (
              <div key={line.key} className="canteen-cart-line">
                <div className="form-grid">
                  <div className="ui-field">
                    <label>Item</label>
                    <ScrollSelect
                      searchable
                      allowCreate
                      createLabel="Add"
                      value={
                        line.medicine_id
                        || line.inventory_item_id
                        || line.canteen_item_id
                        || line.name
                      }
                      placeholder="Select or type"
                      options={catalogOptions}
                      onChange={(value) => {
                        const known = catalogItems.some((row) => String(row.id) === String(value))
                        if (known) pickCatalog(line.key, value)
                        else updateLine(line.key, {
                          medicine_id: '',
                          inventory_item_id: '',
                          canteen_item_id: '',
                          name: value,
                        })
                      }}
                    />
                  </div>
                  {department !== 'kitchen' ? (
                    <div className="ui-field">
                      <label>Category</label>
                      {categoryOptions.length ? (
                        <ScrollSelect
                          searchable
                          allowCreate
                          createLabel="Add"
                          value={line.category}
                          placeholder="Category"
                          options={categoryOptions.map((c) => (
                            typeof c === 'string'
                              ? { value: c, label: c }
                              : { value: c.value, label: c.label || c.value }
                          ))}
                          onChange={(value) => updateLine(line.key, { category: value })}
                        />
                      ) : (
                        <input
                          className="ui-input"
                          value={line.category}
                          onChange={(e) => updateLine(line.key, { category: e.target.value })}
                        />
                      )}
                    </div>
                  ) : null}
                  <div className="ui-field">
                    <label>Qty ({line.unit || 'unit'})</label>
                    <input
                      className="ui-input"
                      type="number"
                      min="0.01"
                      step="0.01"
                      value={line.quantity}
                      onChange={(e) => updateLine(line.key, { quantity: e.target.value })}
                    />
                  </div>
                  <div className="ui-field">
                    <label>Unit price (PKR)</label>
                    <input
                      className="ui-input"
                      type="number"
                      min="0"
                      step="0.01"
                      value={line.unit_price}
                      onChange={(e) => updateLine(line.key, { unit_price: e.target.value })}
                    />
                  </div>
                  <div className="ui-field">
                    <label>Line total</label>
                    <input className="ui-input" disabled value={formatPkr(lineTotal(line))} />
                  </div>
                  <div className="form-actions full">
                    <Button type="button" variant="ghost" onClick={() => removeLine(line.key)}>Remove</Button>
                  </div>
                </div>
              </div>
            ))}
          </div>

          <div className="ui-field full">
            <label htmlFor={`sr_notes_${department}`}>Notes</label>
            <input
              id={`sr_notes_${department}`}
              className="ui-input"
              value={notes}
              onChange={(e) => setNotes(e.target.value)}
            />
          </div>

          <div className="form-actions full">
            <strong>{formatPkr(total)}</strong>
            <Button type="button" variant="secondary" disabled={saving} onClick={saveDraft}>
              Save draft
            </Button>
            <Button type="button" variant="secondary" disabled={saving} onClick={printCurrent}>
              Print slip
            </Button>
            <Button type="button" disabled={saving} onClick={submitForApproval}>
              {saving ? 'Sending…' : 'Send for approval'}
            </Button>
          </div>
        </section>
      ) : null}

      {subTab !== 'create' ? (
        <section className="panel">
          <div className="panel-head">
            <h3>
              {subTab === 'pending' ? 'Pending approval' : subTab === 'send_bill' ? 'Send bill' : 'Done'}
            </h3>
          </div>
          <div className="list-toolbar no-print cook-log-toolbar petty-list-toolbar">
            <select
              className="ui-select"
              value={filterYear}
              onChange={(e) => {
                setFilterYear(e.target.value)
                setFilterDate('')
              }}
              aria-label="Year"
            >
              <option value="">Year</option>
              {yearOptions.map((y) => (
                <option key={y} value={String(y)}>{y}</option>
              ))}
            </select>
            <select
              className="ui-select"
              value={filterMonth}
              onChange={(e) => {
                setFilterMonth(e.target.value)
                setFilterDate('')
              }}
              aria-label="Month"
            >
              <option value="">Month</option>
              {MONTH_OPTIONS.map((m) => (
                <option key={m.value} value={m.value}>{m.label}</option>
              ))}
            </select>
            <input
              className="ui-input"
              type="date"
              value={filterDate}
              onChange={(e) => {
                setFilterDate(e.target.value)
                if (e.target.value) {
                  setFilterYear('')
                  setFilterMonth('')
                }
              }}
              aria-label="Date"
            />
            <input
              className="ui-input cook-log-search"
              type="search"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search request / item"
              aria-label="Search stock requests"
            />
          </div>
          {listLoading ? (
            <SkeletonCards count={2} />
          ) : list.length === 0 ? (
            <p className="panel-copy">No requests here.</p>
          ) : (
            <div className="scroll-panel dash-scroll-panel stock-request-list-scroll">
              <table className="data-table" style={{ minWidth: 0 }}>
                <thead>
                  <tr>
                    <th>Code</th>
                    <th>Items</th>
                    <th>Total</th>
                    <th>Status</th>
                    <th>Date</th>
                    <th />
                  </tr>
                </thead>
                <tbody>
                  {list.map((row) => (
                    <tr key={row.id}>
                      <td>{row.request_code}</td>
                      <td>{row.items_count}</td>
                      <td>{formatPkr(row.estimated_total)}</td>
                      <td>
                        <span className={`badge ${row.status === 'completed' ? 'badge-ok' : row.status === 'rejected' ? 'badge-danger' : 'badge-warn'}`}>
                          {statusLabel(row.status)}
                        </span>
                        {row.rejection_reason ? <div><small>{row.rejection_reason}</small></div> : null}
                      </td>
                      <td>
                        {(row.bill_confirmed_at || row.submitted_at || row.created_at || '').slice(0, 10) || '—'}
                      </td>
                      <td>
                        <div className="form-actions" style={{ margin: 0, justifyContent: 'flex-end' }}>
                          <Button
                            type="button"
                            variant="ghost"
                            onClick={async () => {
                              const full = await api(`/stock-requests/${row.id}`)
                              printStockRequestSlip(full.data)
                            }}
                          >
                            Print
                          </Button>
                          {subTab === 'send_bill' && row.status === 'awaiting_bill' ? (
                            <>
                              <input
                                type="file"
                                accept="image/jpeg,image/png,image/webp,application/pdf"
                                onChange={(e) => {
                                  setActiveBillId(row.id)
                                  setBillFile(e.target.files?.[0] || null)
                                }}
                              />
                              <Button
                                type="button"
                                disabled={saving || activeBillId !== row.id || !billFile}
                                onClick={() => uploadBill(row.id)}
                              >
                                Send bill
                              </Button>
                            </>
                          ) : null}
                          {row.bill_image_url ? (
                            <a className="ui-btn ui-btn-ghost ui-btn-md" href={row.bill_image_url} target="_blank" rel="noreferrer">
                              Bill
                            </a>
                          ) : null}
                        </div>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
      ) : null}
    </div>
  )
}
