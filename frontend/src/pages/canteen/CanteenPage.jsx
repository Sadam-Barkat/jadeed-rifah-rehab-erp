import { Fragment, useEffect, useMemo, useState } from 'react'
import { Navigate, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { useAuth } from '../../context/AuthContext'
import { homePathForUser } from '../../lib/roleHomes'
import Button from '../../components/ui/Button'
import Modal from '../../components/ui/Modal'
import ScrollSelect from '../../components/ui/ScrollSelect'
import { SkeletonCards } from '../../components/ui/Skeleton'
import StockRequestPanel from '../../components/stock/StockRequestPanel'
import { currentYearMonthPlain } from '../../components/dashboard/DateRangeFilter'
import '../pages.css'

const CATEGORIES = [
  { value: 'snacks', label: 'Snacks' },
  { value: 'drinks', label: 'Drinks' },
  { value: 'tobacco', label: 'Tobacco' },
  { value: 'meals', label: 'Meals' },
  { value: 'other', label: 'Other' },
]

const CANTEEN_UNITS = [
  { value: 'pcs', label: 'pcs' },
  { value: 'pack', label: 'pack' },
  { value: 'box', label: 'box' },
  { value: 'carton', label: 'carton' },
  { value: 'bottle', label: 'bottle' },
  { value: 'can', label: 'can' },
  { value: 'cup', label: 'cup' },
  { value: 'plate', label: 'plate' },
  { value: 'serving', label: 'serving' },
  { value: 'kg', label: 'kg' },
  { value: 'g', label: 'g' },
  { value: 'liter', label: 'liter' },
  { value: 'ml', label: 'ml' },
  { value: 'dozen', label: 'dozen' },
  { value: 'pair', label: 'pair' },
  { value: 'bundle', label: 'bundle' },
  { value: 'bag', label: 'bag' },
  { value: 'sachet', label: 'sachet' },
  { value: 'tray', label: 'tray' },
  { value: 'unit', label: 'unit' },
]

const BUYER_TYPES = [
  { value: 'patient', label: 'Patient' },
  { value: 'staff', label: 'Staff' },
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

function money(value) {
  const n = Number(value || 0)
  return `PKR ${n.toLocaleString('en-PK', { maximumFractionDigits: 0 })}`
}

function formatWhen(value) {
  if (!value) return '—'
  const date = new Date(String(value).replace(' ', 'T'))
  if (Number.isNaN(date.getTime())) return String(value)
  return date.toLocaleString('en-PK', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
  })
}

function buildStockCategories(list, categoryOptions) {
  const byCat = new Map()
  for (const item of list) {
    const key = item.category || 'other'
    if (!byCat.has(key)) byCat.set(key, [])
    byCat.get(key).push(item)
  }

  const ordered = []
  const seen = new Set()
  for (const cat of categoryOptions) {
    seen.add(cat.value)
    const items = byCat.get(cat.value) || []
    ordered.push({
      key: cat.value,
      label: cat.label,
      items,
      lowCount: items.filter((m) => m.low_stock).length,
      totalQty: items.reduce((sum, m) => sum + Number(m.stock_qty || 0), 0),
    })
  }
  for (const [key, items] of byCat.entries()) {
    if (seen.has(key)) continue
    ordered.push({
      key,
      label: items[0]?.category_label || key,
      items,
      lowCount: items.filter((m) => m.low_stock).length,
      totalQty: items.reduce((sum, m) => sum + Number(m.stock_qty || 0), 0),
    })
  }

  return ordered.filter((group) => group.items.length > 0)
}

const emptyReceive = {
  canteen_item_id: '',
  name: '',
  category: 'snacks',
  unit: 'pcs',
  quantity: '',
  unit_price: '',
  supplier: '',
  notes: '',
}

const emptyNewItem = {
  name: '',
  category: 'snacks',
  unit: 'pcs',
  stock_qty: '',
  unit_price: '',
  reorder_level: '10',
}

function cartLineStockError(line, cart) {
  if (!line.canteen_item_id) return ''
  const stock = Number(line.stock_qty || 0)
  const unit = line.unit || 'pcs'
  if (stock <= 0) return `${line.name || 'Item'} is out of stock.`
  const others = cart
    .filter((row) => row.key !== line.key && String(row.canteen_item_id) === String(line.canteen_item_id))
    .reduce((sum, row) => sum + Number(row.quantity || 0), 0)
  const available = Math.max(0, stock - others)
  const qty = Number(line.quantity || 0)
  if (qty > available) {
    return `Insufficient stock. Available: ${available} ${unit}.`
  }
  return ''
}

export default function CanteenPage() {
  const { user } = useAuth()
  const [searchParams, setSearchParams] = useSearchParams()
  const canUse = (user?.modules || []).includes('canteen')
  const requested = searchParams.get('tab') || 'sale'
  const focusPatientId = searchParams.get('patient_id') || ''
  const focusStaffUserId = searchParams.get('staff_user_id') || ''
  const allowed = ['sale', 'khata', 'levels', 'receive']
  const activeTab = allowed.includes(requested) ? requested : 'sale'

  const [loading, setLoading] = useState(true)
  const [items, setItems] = useState([])
  const [categories, setCategories] = useState(CATEGORIES)
  const [openCategory, setOpenCategory] = useState('')

  const [buyerType, setBuyerType] = useState('patient')
  const [buyerName, setBuyerName] = useState('')
  const [buyerId, setBuyerId] = useState('')
  const [buyerOptions, setBuyerOptions] = useState([])
  const [saleNotes, setSaleNotes] = useState('')
  const [cart, setCart] = useState([])
  const [savingSale, setSavingSale] = useState(false)

  const [receiveForm, setReceiveForm] = useState(emptyReceive)
  const [savingReceive, setSavingReceive] = useState(false)
  const [showNewItem, setShowNewItem] = useState(false)
  const [newItem, setNewItem] = useState(emptyNewItem)
  const [savingItem, setSavingItem] = useState(false)

  const [itemSearch, setItemSearch] = useState('')
  const [debouncedItemSearch, setDebouncedItemSearch] = useState('')

  const [khataType, setKhataType] = useState('patient')
  const [accounts, setAccounts] = useState([])
  const [accountsLoading, setAccountsLoading] = useState(false)
  const [accountSearch, setAccountSearch] = useState('')
  const [debouncedAccountSearch, setDebouncedAccountSearch] = useState('')
  const [hisab, setHisab] = useState(null)
  const [khataYear, setKhataYear] = useState('')
  const [khataMonth, setKhataMonth] = useState('')
  const [khataDate, setKhataDate] = useState('')
  const [khataPayStatus, setKhataPayStatus] = useState('')
  const [khataYears, setKhataYears] = useState([Number(CURRENT_YM.year)])

  const khataYearOptions = useMemo(() => {
    const set = new Set(khataYears.map(Number).filter(Boolean))
    set.add(Number(CURRENT_YM.year))
    return [...set].sort((a, b) => b - a)
  }, [khataYears])

  const [detailAccount, setDetailAccount] = useState(null)
  const [detailSales, setDetailSales] = useState([])
  const [detailLoading, setDetailLoading] = useState(false)
  const [paying, setPaying] = useState(false)

  const cartTotal = useMemo(
    () => cart.reduce((sum, line) => sum + Number(line.quantity || 0) * Number(line.unit_price || 0), 0),
    [cart]
  )
  const cartHasStockError = useMemo(
    () => cart.some((line) => !!cartLineStockError(line, cart)),
    [cart]
  )

  const itemOptions = useMemo(
    () => items.map((item) => ({
      value: String(item.id),
      label: `${item.name} · ${item.stock_qty} ${item.unit} · ${money(item.unit_price)}`,
      disabled: Number(item.stock_qty) <= 0,
    })),
    [items]
  )

  const filteredLevels = useMemo(() => {
    const q = debouncedItemSearch.trim().toLowerCase()
    if (!q) return items
    return items.filter((item) =>
      [item.name, item.item_code, item.category].some((v) => String(v || '').toLowerCase().includes(q))
    )
  }, [items, debouncedItemSearch])

  const stockGroups = useMemo(
    () => buildStockCategories(filteredLevels, categories),
    [filteredLevels, categories]
  )

  useEffect(() => {
    const t = setTimeout(() => setDebouncedItemSearch(itemSearch), 300)
    return () => clearTimeout(t)
  }, [itemSearch])

  useEffect(() => {
    const t = setTimeout(() => setDebouncedAccountSearch(accountSearch.trim()), 300)
    return () => clearTimeout(t)
  }, [accountSearch])

  async function loadItems() {
    const first = await api('/canteen-items?status=active&per_page=100&page=1')
    const pageCount = Number(first.meta?.last_page || 1)
    const rest = await Promise.all(
      Array.from({ length: Math.max(0, pageCount - 1) }, (_, i) =>
        api(`/canteen-items?status=active&per_page=100&page=${i + 2}`)
      )
    )
    setItems([...(first.data || []), ...rest.flatMap((p) => p.data || [])])
    if (Array.isArray(first.meta?.categories) && first.meta.categories.length) {
      setCategories(first.meta.categories)
    }
  }

  async function loadBuyers(type) {
    const res = await api(`/canteen-buyers?type=${type}`)
    setBuyerOptions(res.data || [])
  }

  function appendKhataPeriod(params) {
    if (khataDate) {
      params.set('date', khataDate)
      return
    }
    if (khataYear) params.set('year', String(khataYear))
    if (khataMonth) params.set('month', String(khataMonth))
  }

  async function loadAccounts() {
    setAccountsLoading(true)
    try {
      const q = new URLSearchParams({ buyer_type: khataType })
      if (debouncedAccountSearch) q.set('search', debouncedAccountSearch)
      if (khataPayStatus) q.set('payment_status', khataPayStatus)
      appendKhataPeriod(q)
      const sumQ = new URLSearchParams()
      appendKhataPeriod(sumQ)
      const [accRes, sumRes] = await Promise.all([
        api(`/canteen-sales/accounts?${q}`),
        api(`/canteen-sales/summary?${sumQ}`),
      ])
      setAccounts(accRes.data || [])
      setHisab(sumRes.data || null)
      if (Array.isArray(sumRes.data?.available_years) && sumRes.data.available_years.length) {
        setKhataYears(sumRes.data.available_years)
      }
    } catch (err) {
      toast.error(err.message || 'Failed to load khata')
      setAccounts([])
    } finally {
      setAccountsLoading(false)
    }
  }

  async function openAccount(account) {
    setDetailAccount(account)
    setDetailLoading(true)
    setDetailSales([])
    try {
      const q = new URLSearchParams({
        buyer_type: account.buyer_type,
        per_page: '100',
        page: '1',
      })
      appendKhataPeriod(q)
      if (account.patient_id) q.set('patient_id', String(account.patient_id))
      if (account.staff_user_id) q.set('staff_user_id', String(account.staff_user_id))
      if (!account.patient_id && !account.staff_user_id && account.buyer_name) {
        q.set('search', account.buyer_name)
      }
      const first = await api(`/canteen-sales?${q}`)
      const pageCount = Number(first.meta?.last_page || 1)
      const rest = await Promise.all(
        Array.from({ length: Math.max(0, pageCount - 1) }, (_, i) => {
          const next = new URLSearchParams(q)
          next.set('page', String(i + 2))
          return api(`/canteen-sales?${next}`)
        })
      )
      const rows = [...(first.data || []), ...rest.flatMap((p) => p.data || [])]
        .filter((sale) => {
          if (account.patient_id) return Number(sale.patient_id) === Number(account.patient_id)
          if (account.staff_user_id) return Number(sale.staff_user_id) === Number(account.staff_user_id)
          return sale.buyer_name === account.buyer_name
        })
        .sort((a, b) => {
          const aPaid = a.payment_status === 'paid' ? 1 : 0
          const bPaid = b.payment_status === 'paid' ? 1 : 0
          if (aPaid !== bPaid) return aPaid - bPaid
          return String(b.sold_at || '').localeCompare(String(a.sold_at || ''))
        })
      setDetailSales(rows)
    } catch (err) {
      toast.error(err.message || 'Failed to load details')
    } finally {
      setDetailLoading(false)
    }
  }

  useEffect(() => {
    if (!canUse) {
      setLoading(false)
      return
    }
    setLoading(true)
    loadItems()
      .catch((err) => toast.error(err.message || 'Failed to load canteen stock'))
      .finally(() => setLoading(false))
  }, [canUse])

  useEffect(() => {
    if (!canUse || activeTab !== 'sale') return
    loadBuyers(buyerType).catch(() => setBuyerOptions([]))
  }, [canUse, activeTab, buyerType])

  useEffect(() => {
    if (!canUse || loading || activeTab !== 'khata') return
    loadAccounts()
  }, [canUse, loading, activeTab, khataType, debouncedAccountSearch, khataYear, khataMonth, khataDate, khataPayStatus])

  useEffect(() => {
    if (activeTab !== 'khata') return
    if (focusStaffUserId) {
      setKhataType('staff')
      setKhataPayStatus('unpaid')
      return
    }
    if (focusPatientId) {
      setKhataType('patient')
      setKhataPayStatus('unpaid')
    }
  }, [activeTab, focusPatientId, focusStaffUserId])

  useEffect(() => {
    if (activeTab !== 'khata' || accountsLoading || !accounts.length) return
    if (focusStaffUserId) {
      const hit = accounts.find((a) => String(a.staff_user_id) === String(focusStaffUserId))
      if (hit) openAccount(hit)
      return
    }
    if (focusPatientId) {
      const hit = accounts.find((a) => String(a.patient_id) === String(focusPatientId))
      if (hit) openAccount(hit)
    }
  }, [activeTab, focusPatientId, focusStaffUserId, accounts, accountsLoading])

  if (!canUse) {
    return <Navigate to={homePathForUser(user)} replace />
  }

  function resetBuyer() {
    setBuyerId('')
    setBuyerName('')
  }

  function addCartLine() {
    setCart((prev) => [
      {
        key: `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
        canteen_item_id: '',
        quantity: '1',
        unit_price: '',
        unit: '',
        name: '',
        stock_qty: 0,
      },
      ...prev,
    ])
  }

  function updateCartLine(key, patch) {
    setCart((prev) => prev.map((line) => (line.key === key ? { ...line, ...patch } : line)))
  }

  function pickCartItem(key, itemId) {
    const item = items.find((row) => String(row.id) === String(itemId))
    if (!item) {
      updateCartLine(key, { canteen_item_id: '', name: '', unit_price: '', unit: '', stock_qty: 0 })
      return
    }
    if (Number(item.stock_qty) <= 0) {
      toast.error(`${item.name} is out of stock`)
      return
    }
    updateCartLine(key, {
      canteen_item_id: String(item.id),
      name: item.name,
      unit_price: String(item.unit_price ?? 0),
      unit: item.unit || 'pcs',
      stock_qty: Number(item.stock_qty),
      quantity: '1',
    })
  }

  function removeCartLine(key) {
    setCart((prev) => prev.filter((line) => line.key !== key))
  }

  async function handleSale(event) {
    event.preventDefault()
    if (!buyerId) {
      toast.error(buyerType === 'patient' ? 'Select a patient' : 'Select staff')
      return
    }
    if (!buyerName.trim()) {
      toast.error('Select a buyer')
      return
    }
    if (!cart.length) {
      toast.error('Add at least one item')
      return
    }
    for (const line of cart) {
      if (!line.canteen_item_id) {
        toast.error('Select an item on every line')
        return
      }
      if (!line.quantity || Number(line.quantity) <= 0) {
        toast.error('Enter quantity on every line')
        return
      }
      const stockErr = cartLineStockError(line, cart)
      if (stockErr) {
        toast.error(stockErr)
        return
      }
    }

    setSavingSale(true)
    try {
      const body = {
        buyer_type: buyerType,
        buyer_name: buyerName.trim(),
        notes: saleNotes.trim() || null,
        items: cart.map((line) => ({
          canteen_item_id: Number(line.canteen_item_id),
          quantity: Number(line.quantity),
          unit_price: Number(line.unit_price || 0),
        })),
      }
      if (buyerType === 'patient') body.patient_id = Number(buyerId)
      if (buyerType === 'staff') body.staff_user_id = Number(buyerId)

      const res = await api('/canteen-sales', { method: 'POST', body })
      toast.success(res.message || `${res.data.sale_code} saved on khata`)
      setCart([])
      setSaleNotes('')
      resetBuyer()
      await loadItems()
    } catch (err) {
      toast.error(err.message || 'Sale failed')
    } finally {
      setSavingSale(false)
    }
  }

  async function handleReceive(event) {
    event.preventDefault()
    const name = receiveForm.name.trim()
    if (!receiveForm.canteen_item_id && !name) {
      toast.error('Select or type an item name')
      return
    }
    if (!receiveForm.quantity || Number(receiveForm.quantity) <= 0) {
      toast.error('Enter quantity')
      return
    }
    setSavingReceive(true)
    try {
      if (receiveForm.canteen_item_id) {
        const body = {
          canteen_item_id: Number(receiveForm.canteen_item_id),
          quantity: Number(receiveForm.quantity),
          unit_price: receiveForm.unit_price === '' ? null : Number(receiveForm.unit_price),
          supplier: receiveForm.supplier.trim() || null,
          notes: receiveForm.notes.trim() || null,
        }
        const res = await api('/canteen-items/receive', { method: 'POST', body })
        toast.success(res.message || 'Stock received')
      } else {
        const body = {
          name,
          category: receiveForm.category || 'snacks',
          unit: receiveForm.unit.trim() || 'pcs',
          stock_qty: Number(receiveForm.quantity),
          unit_price: receiveForm.unit_price === '' ? 0 : Number(receiveForm.unit_price),
          supplier: receiveForm.supplier.trim() || null,
          notes: receiveForm.notes.trim() || null,
        }
        const res = await api('/canteen-items', { method: 'POST', body })
        toast.success(res.message || 'Item added and stock received')
      }
      setReceiveForm(emptyReceive)
      await loadItems()
    } catch (err) {
      toast.error(err.message || 'Receive failed')
    } finally {
      setSavingReceive(false)
    }
  }

  async function handleAddItem(event) {
    event.preventDefault()
    setSavingItem(true)
    try {
      const body = {
        name: newItem.name.trim(),
        category: newItem.category,
        unit: newItem.unit.trim() || 'pcs',
        stock_qty: newItem.stock_qty === '' ? 0 : Number(newItem.stock_qty),
        unit_price: newItem.unit_price === '' ? 0 : Number(newItem.unit_price),
        reorder_level: newItem.reorder_level === '' ? 10 : Number(newItem.reorder_level),
      }
      const res = await api('/canteen-items', { method: 'POST', body })
      toast.success(res.message || 'Item added')
      setShowNewItem(false)
      setNewItem(emptyNewItem)
      await loadItems()
      if (activeTab === 'receive' && res.data?.id) {
        setReceiveForm((prev) => ({
          ...prev,
          canteen_item_id: String(res.data.id),
          unit_price: String(res.data.unit_price ?? ''),
        }))
      }
    } catch (err) {
      toast.error(err.message || 'Failed to add item')
    } finally {
      setSavingItem(false)
    }
  }

  async function markSalePaid(saleId) {
    setPaying(true)
    try {
      await api(`/canteen-sales/${saleId}/pay`, { method: 'POST', body: {} })
      toast.success('Marked as paid')
      if (detailAccount) await openAccount(detailAccount)
      await loadAccounts()
    } catch (err) {
      toast.error(err.message || 'Payment failed')
    } finally {
      setPaying(false)
    }
  }

  async function markAccountPaid() {
    if (!detailAccount) return
    setPaying(true)
    try {
      const body = {
        buyer_type: detailAccount.buyer_type,
        patient_id: detailAccount.patient_id || null,
        staff_user_id: detailAccount.staff_user_id || null,
        buyer_name: detailAccount.buyer_name || null,
      }
      const res = await api('/canteen-sales/pay-account', { method: 'POST', body })
      toast.success(res.message || 'Account paid')
      await openAccount(detailAccount)
      await loadAccounts()
    } catch (err) {
      toast.error(err.message || 'Payment failed')
    } finally {
      setPaying(false)
    }
  }

  const detailPayable = detailSales
    .filter((s) => s.payment_status !== 'paid')
    .reduce((sum, s) => sum + Number(s.total_amount || 0), 0)

  return (
    <div className="page">
      <div className="page-header no-print">
        <div>
          <p className="eyebrow">Operations</p>
          <h2>Canteen</h2>
        </div>
      </div>

      {loading ? (
        <SkeletonCards count={3} />
      ) : (
        <>
          {activeTab === 'sale' ? (
            <form className="panel form-grid" onSubmit={handleSale}>
              <div className="panel-head full">
                <h3>New sale (khata)</h3>
              </div>
              <div className="ui-field">
                <label htmlFor="buyer_type">Type</label>
                <select
                  id="buyer_type"
                  className="ui-select"
                  value={buyerType}
                  onChange={(e) => {
                    setBuyerType(e.target.value)
                    resetBuyer()
                  }}
                >
                  {BUYER_TYPES.map((t) => (
                    <option key={t.value} value={t.value}>{t.label}</option>
                  ))}
                </select>
              </div>
              <div className="ui-field">
                <label htmlFor="buyer_pick">{buyerType === 'patient' ? 'Patient' : 'Staff'}</label>
                <ScrollSelect
                  id="buyer_pick"
                  searchable
                  required
                  value={buyerId}
                  placeholder={buyerType === 'patient' ? 'Select patient' : 'Select staff'}
                  options={buyerOptions.map((b) => ({ value: String(b.id), label: b.label }))}
                  onChange={(value) => {
                    const hit = buyerOptions.find((b) => String(b.id) === String(value))
                    setBuyerId(value)
                    setBuyerName(hit?.name || hit?.label || '')
                  }}
                />
              </div>
              <div className="ui-field full">
                <label htmlFor="sale_notes">Reason / notes</label>
                <input
                  id="sale_notes"
                  className="ui-input"
                  value={saleNotes}
                  onChange={(e) => setSaleNotes(e.target.value)}
                  placeholder="Optional"
                />
              </div>

              <div className="panel-head full">
                <h3>Items</h3>
                <Button type="button" variant="secondary" onClick={addCartLine}>Add line</Button>
              </div>

              {cart.length === 0 ? (
                <p className="panel-copy full">Add items for this sale.</p>
              ) : (
                cart.map((line) => {
                  const stockErr = cartLineStockError(line, cart)
                  return (
                    <div
                      key={line.key}
                      className={`full canteen-cart-line${stockErr ? ' is-stock-danger' : ''}`}
                    >
                      <div className="form-grid">
                        <div className="ui-field">
                          <label>Item</label>
                          <ScrollSelect
                            searchable
                            value={line.canteen_item_id}
                            placeholder="Select item"
                            options={itemOptions}
                            onChange={(value) => pickCartItem(line.key, value)}
                          />
                        </div>
                        <div className="ui-field">
                          <label>Qty ({line.unit || 'unit'})</label>
                          <input
                            className="ui-input"
                            type="number"
                            min="0.01"
                            step="0.01"
                            max={line.stock_qty || undefined}
                            required
                            value={line.quantity}
                            onChange={(e) => updateCartLine(line.key, { quantity: e.target.value })}
                          />
                          {stockErr ? <span className="inventory-stock-error">{stockErr}</span> : null}
                        </div>
                        <div className="ui-field">
                          <label>Price (PKR)</label>
                          <input
                            className="ui-input"
                            type="number"
                            min="0"
                            step="0.01"
                            required
                            value={line.unit_price}
                            onChange={(e) => updateCartLine(line.key, { unit_price: e.target.value })}
                          />
                        </div>
                        <div className="ui-field">
                          <label>Line total</label>
                          <input
                            className="ui-input"
                            disabled
                            value={money(Number(line.quantity || 0) * Number(line.unit_price || 0))}
                          />
                        </div>
                        <div className="form-actions full">
                          <Button type="button" variant="ghost" onClick={() => removeCartLine(line.key)}>
                            Remove
                          </Button>
                        </div>
                      </div>
                    </div>
                  )
                })
              )}

              <div className="form-actions full">
                <strong>{money(cartTotal)}</strong>
                <Button type="submit" disabled={savingSale || !cart.length || cartHasStockError}>
                  {savingSale ? 'Saving…' : 'Record sale'}
                </Button>
              </div>
            </form>
          ) : null}

          {activeTab === 'receive' ? (
            <StockRequestPanel
              department="canteen"
              catalogItems={items.map((item) => ({
                id: item.id,
                name: item.name,
                label: `${item.name} · ${item.stock_qty} ${item.unit}`,
                unit: item.unit,
                category: item.category,
                unit_price: item.unit_price,
              }))}
              categoryOptions={categories}
            />
          ) : null}

          {activeTab === 'levels' ? (
            <section className="panel print-stock-panel">
              <header className="print-dash-head">
                <p className="print-dash-org">Jadeed Rifah Rehab &amp; Care Center</p>
                <h2>Canteen stock levels</h2>
              </header>
              <div className="panel-head no-print">
                <h3>Stock levels</h3>
                <Button
                  type="button"
                  onClick={async () => {
                    try {
                      await api('/stock-requests', {
                        method: 'POST',
                        body: { department: 'canteen', seed: 'low_stock' },
                      })
                      toast.success('Low stock request draft ready')
                      setSearchParams({ tab: 'receive' }, { replace: true })
                    } catch (err) {
                      toast.error(err.message || 'Failed to create request')
                    }
                  }}
                >
                  Request low stock
                </Button>
              </div>
              <div className="list-toolbar no-print">
                <input
                  className="ui-input"
                  type="search"
                  value={itemSearch}
                  onChange={(e) => setItemSearch(e.target.value)}
                  placeholder="Search items"
                  aria-label="Search canteen items"
                />
              </div>
              {filteredLevels.length === 0 ? (
                <p className="panel-copy">No canteen items yet.</p>
              ) : (
                <div className="scroll-panel dash-scroll-panel print-table-wrap no-print">
                  <table className="data-table stock-level-table" style={{ minWidth: 0 }}>
                    <thead>
                      <tr>
                        <th style={{ width: 36 }} aria-hidden />
                        <th>Category</th>
                        <th>Items</th>
                        <th>Total qty</th>
                        <th>Status</th>
                      </tr>
                    </thead>
                    <tbody>
                      {stockGroups.map((group) => {
                        const open = openCategory === group.key
                        return (
                          <Fragment key={group.key}>
                            <tr
                              className={`stock-level-row${group.lowCount ? ' is-low' : ''}${open ? ' is-open' : ''}`}
                              onClick={() => setOpenCategory(open ? '' : group.key)}
                              style={{ cursor: 'pointer' }}
                            >
                              <td className="stock-level-toggle">{open ? '−' : '+'}</td>
                              <td>{group.label}</td>
                              <td>{group.items.length}</td>
                              <td>{group.totalQty}</td>
                              <td>
                                {group.items.some((i) => Number(i.stock_qty) <= 0) ? (
                                  <span className="badge badge-danger">Out of stock</span>
                                ) : group.lowCount > 0 ? (
                                  <span className="badge badge-warn">Low stock</span>
                                ) : group.items.length ? (
                                  <span className="badge badge-ok">OK</span>
                                ) : '—'}
                              </td>
                            </tr>
                            {open ? (
                              <tr className="stock-level-expand">
                                <td colSpan={5}>
                                  <table className="data-table stock-level-inner" style={{ minWidth: 0 }}>
                                    <thead>
                                      <tr>
                                        <th>Code</th>
                                        <th>Name</th>
                                        <th>Stock</th>
                                        <th>Reorder at</th>
                                        <th>Status</th>
                                        <th>Price</th>
                                      </tr>
                                    </thead>
                                    <tbody>
                                      {group.items.map((item) => {
                                        const out = Number(item.stock_qty) <= 0
                                        const low = !out && item.low_stock
                                        return (
                                        <tr key={item.id} className={out || low ? 'is-low-med' : undefined}>
                                          <td>{item.item_code}</td>
                                          <td>{item.name}</td>
                                          <td>
                                            <span className={`inventory-stock-level${out ? ' is-out' : low ? ' is-low' : ''}`}>
                                              {item.stock_qty} {item.unit}
                                            </span>
                                          </td>
                                          <td>{item.reorder_level ?? 10} {item.unit}</td>
                                          <td>
                                            <span className={`badge ${out ? 'badge-danger' : low ? 'badge-warn' : 'badge-ok'}`}>
                                              {item.stock_status || (out ? 'Out of stock' : low ? 'Low stock' : 'In stock')}
                                            </span>
                                          </td>
                                          <td>{money(item.unit_price)}</td>
                                        </tr>
                                        )
                                      })}
                                    </tbody>
                                  </table>
                                </td>
                              </tr>
                            ) : null}
                          </Fragment>
                        )
                      })}
                    </tbody>
                  </table>
                </div>
              )}
            </section>
          ) : null}

          {activeTab === 'khata' ? (
            <section className="panel">
              <div className="panel-head">
                <h3>Khata</h3>
              </div>
              {hisab ? (
                <div className="canteen-hisab no-print">
                  <div className="canteen-hisab-card">
                    <span>Bill due</span>
                    <strong>{money(hisab.payable_total)}</strong>
                  </div>
                  <div className="canteen-hisab-card">
                    <span>Collected</span>
                    <strong>{money(hisab.paid_total)}</strong>
                  </div>
                  <div className="canteen-hisab-card">
                    <span>Stock cost</span>
                    <strong>{money(hisab.stock_cost)}</strong>
                  </div>
                  <div className="canteen-hisab-card">
                    <span>Sales</span>
                    <strong>{money(hisab.sales_total)}</strong>
                  </div>
                  <div className="canteen-hisab-card is-profit">
                    <span>Profit</span>
                    <strong>{money(Number(hisab.sales_total || 0) - Number(hisab.stock_cost || 0))}</strong>
                  </div>
                </div>
              ) : null}
              <div className="list-toolbar no-print cook-log-toolbar canteen-khata-filter">
                <div className="ui-tabs canteen-khata-tabs" role="tablist">
                  <button
                    type="button"
                    className={`ui-tab${khataType === 'patient' ? ' is-active' : ''}`}
                    onClick={() => setKhataType('patient')}
                  >
                    Patients
                  </button>
                  <button
                    type="button"
                    className={`ui-tab${khataType === 'staff' ? ' is-active' : ''}`}
                    onClick={() => setKhataType('staff')}
                  >
                    Staff
                  </button>
                </div>
                <select
                  className="ui-select"
                  value={khataPayStatus}
                  onChange={(e) => setKhataPayStatus(e.target.value)}
                  aria-label="Payment status"
                >
                  <option value="">All payments</option>
                  <option value="unpaid">Unpaid</option>
                  <option value="paid">Paid</option>
                </select>
                <select
                  className="ui-select"
                  value={khataYear}
                  onChange={(e) => {
                    setKhataYear(e.target.value)
                    setKhataDate('')
                  }}
                  aria-label="Year"
                >
                  <option value="">Year</option>
                  {khataYearOptions.map((y) => (
                    <option key={y} value={String(y)}>{y}</option>
                  ))}
                </select>
                <select
                  className="ui-select"
                  value={khataMonth}
                  onChange={(e) => {
                    setKhataMonth(e.target.value)
                    setKhataDate('')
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
                  value={khataDate}
                  onChange={(e) => {
                    setKhataDate(e.target.value)
                    if (e.target.value) {
                      setKhataYear('')
                      setKhataMonth('')
                    }
                  }}
                  aria-label="Date"
                />
                <input
                  className="ui-input cook-log-search"
                  type="search"
                  value={accountSearch}
                  onChange={(e) => setAccountSearch(e.target.value)}
                  placeholder="Search name"
                  aria-label="Search khata"
                />
              </div>
              {accountsLoading ? (
                <SkeletonCards count={3} />
              ) : accounts.length === 0 ? (
                <p className="panel-copy">No {khataType} khata yet.</p>
              ) : (
                <div className="scroll-panel dash-scroll-panel">
                  <div className="canteen-khata-grid">
                    {accounts.map((account) => (
                      <button
                        key={account.key}
                        type="button"
                        className="canteen-khata-card"
                        onClick={() => openAccount(account)}
                      >
                        <strong>{account.buyer_name}</strong>
                        <span>{account.code || (account.buyer_type === 'patient' ? 'Patient' : 'Staff')}</span>
                        <span className="canteen-khata-meta">
                          {account.sales_count} sale{account.sales_count === 1 ? '' : 's'}
                        </span>
                        <span className={`canteen-khata-pay${account.payable_amount > 0 ? ' is-due' : ' is-paid'}`}>
                          {account.payable_amount > 0
                            ? `Payable ${money(account.payable_amount)}`
                            : 'Paid'}
                        </span>
                      </button>
                    ))}
                  </div>
                </div>
              )}
            </section>
          ) : null}
        </>
      )}

      <Modal
        open={!!detailAccount}
        title={detailAccount ? `${detailAccount.buyer_name} · khata` : 'Khata'}
        onClose={() => { if (!paying) { setDetailAccount(null); setDetailSales([]) } }}
        size="md"
        cancelLabel="Close"
        confirmLabel={paying ? 'Saving…' : `Pay all · ${money(detailPayable)}`}
        onConfirm={detailPayable > 0 ? markAccountPaid : undefined}
      >
        {detailLoading ? (
          <SkeletonCards count={2} />
        ) : detailSales.length === 0 ? (
          <p className="panel-copy">No sales found.</p>
        ) : (
          <div className="canteen-detail-list">
            {detailSales.map((sale) => (
              <div key={sale.id} className="canteen-detail-sale">
                <div className="canteen-detail-head">
                  <div>
                    <strong>{formatWhen(sale.sold_at)}</strong>
                    <small> · {sale.sale_code}</small>
                  </div>
                  <span className={`badge ${sale.payment_status === 'paid' ? 'badge-ok' : 'badge-warn'}`}>
                    {sale.payment_status === 'paid' ? 'Paid' : 'Payable'}
                  </span>
                </div>
                {(sale.items || []).map((line) => (
                  <div key={line.id} className="canteen-detail-line">
                    <span>{line.item_name} × {line.quantity}{line.unit ? ` ${line.unit}` : ''}</span>
                    <span>{money(line.line_total)}</span>
                  </div>
                ))}
                {sale.notes ? <p className="canteen-detail-notes">Reason: {sale.notes}</p> : null}
                <div className="canteen-detail-foot">
                  <strong>{money(sale.total_amount)}</strong>
                  {sale.payment_status !== 'paid' ? (
                    <Button type="button" size="sm" variant="secondary" disabled={paying} onClick={() => markSalePaid(sale.id)}>
                      Mark paid
                    </Button>
                  ) : (
                    <small>Paid {formatWhen(sale.paid_at)}</small>
                  )}
                </div>
              </div>
            ))}
          </div>
        )}
      </Modal>

      <Modal
        open={showNewItem}
        title="Add canteen item"
        onClose={() => setShowNewItem(false)}
        hideFooter
      >
        <form className="form-grid" onSubmit={handleAddItem}>
          <div className="ui-field full">
            <label htmlFor="new_can_name">Name</label>
            <input
              id="new_can_name"
              className="ui-input"
              required
              value={newItem.name}
              onChange={(e) => setNewItem((prev) => ({ ...prev, name: e.target.value }))}
            />
          </div>
          <div className="ui-field">
            <label htmlFor="new_can_cat">Category</label>
            <select
              id="new_can_cat"
              className="ui-select"
              value={newItem.category}
              onChange={(e) => setNewItem((prev) => ({ ...prev, category: e.target.value }))}
            >
              {categories.map((cat) => (
                <option key={cat.value} value={cat.value}>{cat.label}</option>
              ))}
            </select>
          </div>
          <div className="ui-field">
            <label htmlFor="new_can_unit">Unit</label>
            <ScrollSelect
              id="new_can_unit"
              searchable
              allowCreate
              createLabel="Add"
              required
              value={newItem.unit}
              placeholder="Select or add"
              options={[
                ...CANTEEN_UNITS,
                ...(!CANTEEN_UNITS.some((u) => u.value === newItem.unit) && newItem.unit
                  ? [{ value: newItem.unit, label: newItem.unit }]
                  : []),
              ]}
              onChange={(value) => setNewItem((prev) => ({ ...prev, unit: value }))}
            />
          </div>
          <div className="ui-field">
            <label htmlFor="new_can_qty">Opening qty</label>
            <input
              id="new_can_qty"
              className="ui-input"
              type="number"
              min="0"
              step="0.01"
              value={newItem.stock_qty}
              onChange={(e) => setNewItem((prev) => ({ ...prev, stock_qty: e.target.value }))}
            />
          </div>
          <div className="ui-field">
            <label htmlFor="new_can_price">Unit price (PKR)</label>
            <input
              id="new_can_price"
              className="ui-input"
              type="number"
              min="0"
              step="0.01"
              value={newItem.unit_price}
              onChange={(e) => setNewItem((prev) => ({ ...prev, unit_price: e.target.value }))}
            />
          </div>
          <div className="ui-field">
            <label htmlFor="new_can_reorder">Low stock at</label>
            <input
              id="new_can_reorder"
              className="ui-input"
              type="number"
              min="0"
              step="1"
              value={newItem.reorder_level}
              onChange={(e) => setNewItem((prev) => ({ ...prev, reorder_level: e.target.value }))}
            />
          </div>
          <div className="form-actions full">
            <Button type="button" variant="ghost" onClick={() => setShowNewItem(false)}>Cancel</Button>
            <Button type="submit" disabled={savingItem}>{savingItem ? 'Adding…' : 'Add item'}</Button>
          </div>
        </form>
      </Modal>
    </div>
  )
}
