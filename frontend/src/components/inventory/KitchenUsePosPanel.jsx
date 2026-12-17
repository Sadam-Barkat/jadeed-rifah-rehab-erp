import { useCallback, useEffect, useMemo, useState } from 'react'
import { Minus, Plus, Printer, Trash2 } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { printKitchenUsageSlip, printReportTable } from '../../lib/printReport'
import DateRangeFilter, { defaultRange } from '../dashboard/DateRangeFilter'
import Button from '../ui/Button'
import { SkeletonCards } from '../ui/Skeleton'
import '../../pages/pages.css'

const CATEGORY_TABS = [
  { value: '', label: 'All' },
  { value: 'kitchen', label: 'Kitchen' },
  { value: 'gas', label: 'Gas' },
  { value: 'petrol', label: 'Petrol' },
  { value: 'lakri', label: 'Lakri' },
]

function qtyStep(unit) {
  return /^(pc|pcs|piece|pieces|unit|units|count)$/i.test(String(unit || '').trim()) ? 1 : 0.5
}

function formatQty(value) {
  const n = Number(value || 0)
  if (!Number.isFinite(n)) return '0'
  return String(parseFloat(n.toFixed(2)))
}

function roundQty(value, step) {
  const n = Number(value)
  const s = Number(step) || 0.5
  if (!Number.isFinite(n)) return s
  return parseFloat((Math.round(n / s) * s).toFixed(2))
}

function lineQty(row) {
  const raw = row.qtyText != null ? row.qtyText : row.quantity
  if (raw === '' || raw == null) return null
  const n = Number(raw)
  return Number.isFinite(n) ? n : null
}

function isOverStock(row) {
  const n = lineQty(row)
  if (n == null) return false
  return n > Number(row.stock_qty || 0)
}

function hasInvalidQty(row) {
  const n = lineQty(row)
  return n == null || n <= 0
}

export default function KitchenUsePosPanel({ items = [], onSaved }) {
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [category, setCategory] = useState('')
  const [cart, setCart] = useState([])
  const [notes, setNotes] = useState('')
  const [saving, setSaving] = useState(false)

  const [historyLoading, setHistoryLoading] = useState(false)
  const [history, setHistory] = useState([])
  const [cooks, setCooks] = useState([])
  const [historySearch, setHistorySearch] = useState('')
  const [debouncedHistorySearch, setDebouncedHistorySearch] = useState('')
  const [historyFilter, setHistoryFilter] = useState(() => defaultRange())

  useEffect(() => {
    const t = setTimeout(() => setDebouncedSearch(search.trim().toLowerCase()), 250)
    return () => clearTimeout(t)
  }, [search])

  useEffect(() => {
    const t = setTimeout(() => setDebouncedHistorySearch(historySearch.trim()), 350)
    return () => clearTimeout(t)
  }, [historySearch])

  const loadHistory = useCallback(async () => {
    setHistoryLoading(true)
    try {
      const params = new URLSearchParams({ per_page: '50' })
      if (historyFilter?.from) params.set('from', historyFilter.from)
      if (historyFilter?.to) params.set('to', historyFilter.to)
      if (historyFilter?.created_by) params.set('created_by', String(historyFilter.created_by))
      if (debouncedHistorySearch) params.set('search', debouncedHistorySearch)
      const res = await api(`/inventory-usage-slips?${params}`)
      setHistory(res.data || [])
      if (Array.isArray(res.meta?.cooks)) setCooks(res.meta.cooks)
    } catch (err) {
      toast.error(err.message || 'Failed to load use bills')
    } finally {
      setHistoryLoading(false)
    }
  }, [historyFilter?.from, historyFilter?.to, historyFilter?.created_by, historyFilter?.mode, debouncedHistorySearch])

  useEffect(() => {
    loadHistory()
  }, [loadHistory])

  const catalog = useMemo(() => {
    return (items || []).filter((item) => {
      if (category && item.category !== category) return false
      if (!debouncedSearch) return true
      return [item.name, item.item_code, item.category]
        .some((v) => String(v || '').toLowerCase().includes(debouncedSearch))
    })
  }, [items, category, debouncedSearch])

  function addToCart(item) {
    const stock = Number(item.stock_qty || 0)
    if (stock <= 0) {
      toast.error(`${item.name} is out of stock`)
      return
    }
    const defaultQty = Math.min(1, stock)
    setCart((prev) => {
      const existing = prev.find((row) => row.id === item.id)
      if (existing) {
        const current = lineQty(existing) ?? Number(existing.quantity) ?? 0
        const nextQty = roundQty(current + 1, qtyStep(item.unit))
        if (nextQty > stock) {
          toast.error(`Only ${stock} ${item.unit} available`)
          return prev
        }
        return prev.map((row) => (
          row.id === item.id
            ? { ...row, quantity: nextQty, qtyText: formatQty(nextQty) }
            : row
        ))
      }
      return [...prev, {
        id: item.id,
        name: item.name,
        item_code: item.item_code,
        category: item.category,
        category_label: item.category_label,
        unit: item.unit,
        stock_qty: stock,
        quantity: defaultQty,
        qtyText: formatQty(defaultQty),
      }]
    })
  }

  function setQtyText(id, text) {
    setCart((prev) => prev.map((row) => {
      if (row.id !== id) return row
      return { ...row, qtyText: text }
    }))
  }

  function commitQty(id) {
    setCart((prev) => prev.map((row) => {
      if (row.id !== id) return row
      const step = qtyStep(row.unit)
      const raw = String(row.qtyText ?? '').trim()
      let next = Number(raw)
      if (raw === '' || !Number.isFinite(next) || next < step) next = step
      else next = roundQty(next, step)
      next = parseFloat(next.toFixed(2))
      return { ...row, quantity: next, qtyText: formatQty(next) }
    }))
  }

  function bumpQty(id, dir) {
    const row = cart.find((r) => r.id === id)
    if (!row) return
    const step = qtyStep(row.unit)
    const current = lineQty(row) ?? Number(row.quantity) ?? step
    const next = roundQty(current + (dir * step), step)
    const safe = next < step ? step : parseFloat(next.toFixed(2))
    setCart((prev) => prev.map((r) => (
      r.id === id ? { ...r, quantity: safe, qtyText: formatQty(safe) } : r
    )))
  }

  function removeLine(id) {
    setCart((prev) => prev.filter((row) => row.id !== id))
  }

  async function openInvoice(slip) {
    if (!slip?.id) {
      printKitchenUsageSlip(slip)
      return
    }
    try {
      const res = await api(`/inventory-usage-slips/${slip.id}`)
      printKitchenUsageSlip(res.data || slip)
    } catch {
      printKitchenUsageSlip(slip)
    }
  }

  async function saveBill() {
    if (!cart.length) {
      toast.error('Add at least one item')
      return
    }
    if (cart.some((row) => hasInvalidQty(row) || isOverStock(row))) {
      toast.error('Fix quantities before saving')
      return
    }
    setSaving(true)
    try {
      const res = await api('/inventory-usage-slips', {
        method: 'POST',
        body: {
          notes: notes.trim() || null,
          items: cart.map((row) => ({
            inventory_item_id: row.id,
            quantity: lineQty(row) ?? Number(row.quantity),
          })),
        },
      })
      toast.success(res.message || 'Use bill saved')
      setCart([])
      setNotes('')
      await loadHistory()
      onSaved?.(res.data)
      if (res.data) printKitchenUsageSlip(res.data)
    } catch (err) {
      toast.error(err.message || 'Failed to save use bill')
    } finally {
      setSaving(false)
    }
  }

  function printHistoryList() {
    printReportTable({
      title: 'Kitchen use bill history',
      columns: ['Bill', 'When', 'Items', 'Cook', 'Notes'],
      rows: history.map((slip) => [
        slip.slip_code || '—',
        slip.used_at_label || '—',
        String(slip.item_count ?? 0),
        slip.recorded_by || '—',
        slip.notes || '—',
      ]),
    })
  }

  return (
    <div className="kitchen-pos">
      <div className="kitchen-pos-main">
        <div className="kitchen-pos-toolbar">
          <input
            className="ui-input"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search item"
            aria-label="Search kitchen items"
          />
          <div className="kitchen-pos-cats" role="tablist" aria-label="Category">
            {CATEGORY_TABS.map((tab) => (
              <button
                key={tab.value || 'all'}
                type="button"
                className={`filter-tab ${category === tab.value ? 'is-active' : ''}`}
                onClick={() => setCategory(tab.value)}
              >
                {tab.label}
              </button>
            ))}
          </div>
        </div>

        <div className="kitchen-pos-grid-scroll">
          {catalog.length === 0 ? (
            <p className="panel-copy">No items found.</p>
          ) : (
            <div className="kitchen-pos-grid">
              {catalog.map((item) => {
                const stock = Number(item.stock_qty || 0)
                const low = stock > 0 && stock <= Number(item.reorder_level || 10)
                return (
                  <button
                    key={item.id}
                    type="button"
                    className={`kitchen-pos-card ${stock <= 0 ? 'is-empty' : ''}`}
                    onClick={() => addToCart(item)}
                    disabled={stock <= 0}
                  >
                    <span className="kitchen-pos-card-cat">{item.category_label || item.category}</span>
                    <strong>{item.name}</strong>
                    <span className={`kitchen-pos-card-stock ${stock <= 0 ? 'is-out' : low ? 'is-low' : ''}`}>
                      {stock <= 0 ? 'Out of stock' : `${formatQty(stock)} ${item.unit}`}
                    </span>
                  </button>
                )
              })}
            </div>
          )}
        </div>
      </div>

      <aside className="kitchen-pos-bill">
        <div className="panel-head">
          <h3>Use bill</h3>
        </div>
        {cart.length === 0 ? (
          <p className="panel-copy">Tap items to add.</p>
        ) : (
          <div className="kitchen-pos-bill-lines">
            {cart.map((row) => {
              const over = isOverStock(row)
              const qtyValue = row.qtyText != null ? row.qtyText : formatQty(row.quantity)
              return (
                <div key={row.id} className={`kitchen-pos-bill-line ${over ? 'is-over-stock' : ''}`}>
                  <div className="kitchen-pos-bill-meta">
                    <strong>{row.name}</strong>
                    <small>{row.category_label || row.category} · avail {formatQty(row.stock_qty)} {row.unit}</small>
                  </div>
                  <div className="kitchen-pos-qty">
                    <button type="button" className="kitchen-pos-qty-btn" onClick={() => bumpQty(row.id, -1)} aria-label="Decrease">
                      <Minus size={14} />
                    </button>
                    <input
                      className={`ui-input kitchen-pos-qty-input ${over ? 'is-invalid' : ''}`}
                      type="text"
                      inputMode="decimal"
                      value={qtyValue}
                      onChange={(e) => setQtyText(row.id, e.target.value)}
                      onBlur={() => commitQty(row.id)}
                      aria-label={`Quantity in ${row.unit || 'units'}`}
                    />
                    <span className="kitchen-pos-qty-unit">{row.unit || '—'}</span>
                    <button type="button" className="kitchen-pos-qty-btn" onClick={() => bumpQty(row.id, 1)} aria-label="Increase">
                      <Plus size={14} />
                    </button>
                    <button type="button" className="kitchen-pos-qty-btn is-danger" onClick={() => removeLine(row.id)} aria-label="Remove">
                      <Trash2 size={14} />
                    </button>
                  </div>
                  {over ? <span className="inventory-stock-error">Out of stock</span> : null}
                </div>
              )
            })}
          </div>
        )}

        <div className="ui-field">
          <label htmlFor="kitchen_use_notes">Notes</label>
          <input
            id="kitchen_use_notes"
            className="ui-input"
            value={notes}
            onChange={(e) => setNotes(e.target.value)}
          />
        </div>

        <div className="form-actions">
          <Button type="button" variant="ghost" disabled={!cart.length || saving} onClick={() => setCart([])}>
            Clear
          </Button>
          <Button
            type="button"
            disabled={!cart.length || saving || cart.some((row) => hasInvalidQty(row) || isOverStock(row))}
            onClick={saveBill}
          >
            {saving ? 'Saving…' : 'Save & print'}
          </Button>
        </div>
      </aside>

      <section className="kitchen-pos-history panel print-stock-panel">
        <header className="print-dash-head">
          <p className="print-dash-org">Jadeed Rifah Rehab &amp; Care Center</p>
          <h3>Kitchen use bill history</h3>
        </header>
        <div className="panel-head no-print">
          <h3>Use bill history</h3>
        </div>
        <div className="list-toolbar no-print kitchen-log-toolbar">
          <input
            className="ui-input kitchen-log-search"
            type="search"
            value={historySearch}
            onChange={(e) => setHistorySearch(e.target.value)}
            placeholder="Search bill, item, or cook"
            aria-label="Search use bills"
          />
          <div className="kitchen-log-filter-row">
            <DateRangeFilter
              value={historyFilter}
              onApply={setHistoryFilter}
              loading={historyLoading}
              showStaff
              staffOptions={cooks}
              staffLabel="Cook"
            />
            <div className="date-filter-field date-filter-action-field kitchen-log-print-field">
              <span>&nbsp;</span>
              <Button
                type="button"
                variant="secondary"
                size="sm"
                className="kitchen-log-print-btn"
                onClick={printHistoryList}
                disabled={historyLoading || history.length === 0}
              >
                <Printer size={14} />
                Print
              </Button>
            </div>
          </div>
        </div>

        {historyLoading ? (
          <SkeletonCards count={2} />
        ) : history.length === 0 ? (
          <p className="panel-copy">No use bills for this filter.</p>
        ) : (
          <div className="scroll-panel dash-scroll-panel kitchen-pos-history-scroll print-table-wrap">
            <table className="data-table">
              <thead>
                <tr>
                  <th>Bill</th>
                  <th>When</th>
                  <th>Items</th>
                  <th>Cook</th>
                  <th>Notes</th>
                  <th className="no-print"></th>
                </tr>
              </thead>
              <tbody>
                {history.map((slip) => (
                  <tr
                    key={slip.id}
                    className="kitchen-pos-history-row"
                    onClick={() => openInvoice(slip)}
                    onKeyDown={(e) => {
                      if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault()
                        openInvoice(slip)
                      }
                    }}
                    tabIndex={0}
                    role="button"
                    aria-label={`Open invoice ${slip.slip_code}`}
                  >
                    <td>{slip.slip_code}</td>
                    <td>{slip.used_at_label || '—'}</td>
                    <td>
                      {slip.item_count}
                      {Array.isArray(slip.items) && slip.items.length ? (
                        <>
                          <br />
                          <small>{slip.items.map((i) => i.name).filter(Boolean).slice(0, 3).join(', ')}{slip.items.length > 3 ? '…' : ''}</small>
                        </>
                      ) : null}
                    </td>
                    <td>{slip.recorded_by || '—'}</td>
                    <td>{slip.notes || '—'}</td>
                    <td className="no-print" onClick={(e) => e.stopPropagation()}>
                      <Button type="button" size="sm" variant="secondary" onClick={() => openInvoice(slip)}>
                        <Printer size={14} />
                        Print
                      </Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </div>
  )
}
