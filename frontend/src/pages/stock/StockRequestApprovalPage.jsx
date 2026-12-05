import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { formatPkr } from '../../lib/format'
import { printStockRequestSlip } from '../../lib/printReport'
import { useAuth } from '../../context/AuthContext'
import Button from '../../components/ui/Button'
import Skeleton from '../../components/ui/Skeleton'
import '../pages.css'

export default function StockRequestApprovalPage() {
  const { id } = useParams()
  const { user } = useAuth()
  const isAdmin = user?.role_slug === 'admin' || user?.role_slug === 'owner'
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [row, setRow] = useState(null)
  const [reason, setReason] = useState('')

  async function load() {
    setLoading(true)
    try {
      const data = await api(`/stock-requests/${id}`)
      setRow(data.data)
    } catch (err) {
      toast.error(err.message || 'Failed to load request')
      setRow(null)
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    load()
  }, [id])

  async function approvePurchase() {
    setSaving(true)
    try {
      const data = await api(`/stock-requests/${id}/approve-purchase`, { method: 'POST' })
      toast.success(data.message || 'Signed & paid')
      await load()
    } catch (err) {
      toast.error(err.message || 'Approve failed')
    } finally {
      setSaving(false)
    }
  }

  async function confirmBill() {
    setSaving(true)
    try {
      const data = await api(`/stock-requests/${id}/confirm-bill`, { method: 'POST' })
      toast.success(data.message || 'Bill confirmed')
      await load()
    } catch (err) {
      toast.error(err.message || 'Confirm failed')
    } finally {
      setSaving(false)
    }
  }

  async function reject() {
    setSaving(true)
    try {
      const data = await api(`/stock-requests/${id}/reject`, {
        method: 'POST',
        body: { reason: reason || null },
      })
      toast.success(data.message || 'Rejected')
      await load()
    } catch (err) {
      toast.error(err.message || 'Reject failed')
    } finally {
      setSaving(false)
    }
  }

  if (loading) {
    return (
      <div className="page">
        <Skeleton height={28} width="240px" />
        <Skeleton height={200} className="mt-3" />
      </div>
    )
  }

  if (!row) {
    return (
      <div className="page">
        <p className="panel-copy">Stock request not found.</p>
        <Link className="ui-btn ui-btn-back ui-btn-md" to="/app/admin/inventory">Back</Link>
      </div>
    )
  }

  const pendingPurchase = row.status === 'pending_purchase'
  const pendingBill = row.status === 'pending_bill'

  return (
    <div className="page">
      <div className="page-header no-print">
        <div>
          <p className="eyebrow">Stock request</p>
          <h2>{row.request_code}</h2>
          <p className="panel-copy">
            {row.department_label} · {row.requested_by_name || '—'} · {row.status.replaceAll('_', ' ')}
          </p>
        </div>
        <div className="page-actions">
          <Button type="button" variant="secondary" onClick={() => printStockRequestSlip(row)}>
            Print slip
          </Button>
        </div>
      </div>

      <section className="panel">
        <div className="panel-head">
          <h3>Items</h3>
          <strong>{formatPkr(row.estimated_total)}</strong>
        </div>
        <div className="scroll-panel dash-scroll-panel">
          <table className="data-table" style={{ minWidth: 0 }}>
            <thead>
              <tr>
                <th>Item</th>
                <th>Category</th>
                <th>Qty</th>
                <th>Unit price</th>
                <th>Line total</th>
              </tr>
            </thead>
            <tbody>
              {(row.items || []).map((item) => (
                <tr key={item.id}>
                  <td>{item.name}</td>
                  <td>{item.category || '—'}</td>
                  <td>{item.quantity} {item.unit}</td>
                  <td>{formatPkr(item.unit_price)}</td>
                  <td>{formatPkr(item.line_total)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      {row.bill_image_url ? (
        <section className="panel">
          <div className="panel-head"><h3>Bill</h3></div>
          <p className="panel-copy">
            <a href={row.bill_image_url} target="_blank" rel="noreferrer">Open bill image</a>
          </p>
          <img
            src={row.bill_image_url}
            alt="Bill"
            style={{ maxWidth: '100%', maxHeight: 420, objectFit: 'contain', borderRadius: 8 }}
          />
        </section>
      ) : null}

      {isAdmin && (pendingPurchase || pendingBill) ? (
        <section className="panel form-grid no-print">
          <div className="panel-head full">
            <h3>{pendingPurchase ? 'Purchase approval' : 'Confirm bill'}</h3>
          </div>
          {pendingPurchase ? (
            <p className="panel-copy full">
              Print the slip, sign it, pay the staff, then mark Signed &amp; paid.
            </p>
          ) : (
            <p className="panel-copy full">
              Review the bill photo. Confirming will add stock at the locked slip prices.
            </p>
          )}
          <div className="ui-field full">
            <label htmlFor="sr_reject_reason">Reject reason</label>
            <input
              id="sr_reject_reason"
              className="ui-input"
              value={reason}
              onChange={(e) => setReason(e.target.value)}
            />
          </div>
          <div className="form-actions full">
            <Button type="button" variant="ghost" disabled={saving} onClick={reject}>
              Reject
            </Button>
            {pendingPurchase ? (
              <Button type="button" disabled={saving} onClick={approvePurchase}>
                {saving ? 'Saving…' : 'Signed & paid'}
              </Button>
            ) : (
              <Button type="button" disabled={saving} onClick={confirmBill}>
                {saving ? 'Saving…' : 'Confirm bill & add stock'}
              </Button>
            )}
          </div>
        </section>
      ) : null}

      {row.rejection_reason ? (
        <p className="panel-copy">Rejected: {row.rejection_reason}</p>
      ) : null}
    </div>
  )
}
