import { useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Bell, Mail, MailOpen } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { useAuth } from '../../context/AuthContext'
import { isClinicalDoctor } from '../../lib/clinicalDoctors'
import './layout.css'

/** Absolute Pakistan-friendly datetime, e.g. "18 Nov, 02:57 pm" */
function timeLabel(value) {
  if (!value) return ''
  const raw = String(value).trim()
  const d = new Date(raw.includes('T') ? raw : raw.replace(' ', 'T'))
  if (Number.isNaN(d.getTime())) return raw
  const day = d.toLocaleString('en-GB', { day: '2-digit', month: 'short' })
  const time = d
    .toLocaleString('en-US', { hour: '2-digit', minute: '2-digit', hour12: true })
    .toLowerCase()
  return `${day}, ${time}`
}

function SenderAvatar({ sender }) {
  const name = sender?.name || 'System'
  const initial = sender?.initial || name.charAt(0).toUpperCase() || 'S'
  if (sender?.photo_url) {
    return <img src={sender.photo_url} alt="" className="notif-avatar-img" />
  }
  return <span className="notif-avatar-fallback">{initial}</span>
}

export default function NotificationBell() {
  const navigate = useNavigate()
  const { user } = useAuth()
  const rootRef = useRef(null)
  const [open, setOpen] = useState(false)
  const [loading, setLoading] = useState(false)
  const [items, setItems] = useState([])
  const [unread, setUnread] = useState(0)

  async function loadCount() {
    try {
      const data = await api('/notifications/unread-count')
      setUnread(Number(data.unread_count || 0))
    } catch {
      /* ignore poll errors */
    }
  }

  async function loadList() {
    setLoading(true)
    try {
      const data = await api('/notifications?per_page=40')
      setItems(data.data || [])
      setUnread(Number(data.meta?.unread_count || 0))
    } catch (err) {
      toast.error(err.message || 'Failed to load notifications')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    loadCount()
    const t = setInterval(loadCount, 8000)
    return () => clearInterval(t)
  }, [])

  useEffect(() => {
    if (!open) return undefined
    loadList()
    function onDoc(e) {
      if (!rootRef.current?.contains(e.target)) setOpen(false)
    }
    document.addEventListener('mousedown', onDoc)
    return () => document.removeEventListener('mousedown', onDoc)
  }, [open])

  function applyReadLocal(id, updated) {
    setItems((prev) =>
      prev.map((n) => (n.id === id ? { ...n, ...(updated || {}), is_read: true } : n))
    )
    setUnread((c) => Math.max(0, c - 1))
  }

  async function markRead(id) {
    const data = await api(`/notifications/${id}/read`, { method: 'POST' })
    return data.data
  }

  /** Closed envelope → mark as read only (open envelope, clear count, no navigate). */
  async function markOneRead(e, item) {
    e.stopPropagation()
    if (item.is_read) return
    try {
      const updated = await markRead(item.id)
      applyReadLocal(item.id, updated)
    } catch (err) {
      toast.error(err.message || 'Failed')
    }
  }

  async function markAll() {
    try {
      await api('/notifications/read-all', { method: 'POST' })
      setItems((prev) => prev.map((n) => ({ ...n, is_read: true })))
      setUnread(0)
    } catch (err) {
      toast.error(err.message || 'Failed')
    }
  }

  function resolveLink(item) {
    const feePlanId = Number(item?.meta?.fee_plan_id || 0)
    if (feePlanId > 0) return `/app/fee-plans/${feePlanId}`
    const planExtensionId = Number(item?.meta?.plan_extension_id || 0)
    const type = String(item?.type || '')
    if (planExtensionId > 0 || type.startsWith('plan_extension.')) {
      if (type === 'plan_extension.pending' || String(item?.link || '').includes('/admin/fee-plans')) {
        return '/app/admin/fee-plans?tab=extensions'
      }
      const patientId = Number(item?.meta?.patient_id || 0)
      if (patientId > 0) {
        return `/app/billing?tab=fees&fees=create&patient_id=${patientId}`
      }
      return String(item?.link || '/app/billing?tab=fees&fees=extend')
    }
    const opdSlipId = Number(item?.meta?.opd_slip_id || 0)
    const opdLink = String(item?.link || '')
    const title = String(item?.title || '')
    const isOpdNotif =
      opdSlipId > 0 ||
      type.startsWith('opd_slip.') ||
      opdLink.includes('opd-slip') ||
      opdLink.includes('tab=opd') ||
      /opd/i.test(title)
    const paymentId = Number(item?.meta?.payment_id || 0)
    if (isOpdNotif) {
      const role = String(user?.role_slug || '')
      const q = opdSlipId > 0 ? `slip_id=${opdSlipId}` : ''
      // Paid OPD → payment detail page (proof + amount), same as admin.
      if (type === 'opd_slip.paid' && paymentId > 0) {
        return `/app/payments/${paymentId}`
      }
      if (isClinicalDoctor(user) || isClinicalDoctor(role)) {
        return q ? `/app/doctors?tab=opd-slip&${q}` : '/app/doctors?tab=opd-slip'
      }
      if (role === 'finance') return q ? `/app/billing?tab=opd&${q}` : '/app/billing?tab=opd'
      if (
        opdLink.startsWith('/app/') &&
        !opdLink.includes('/admin/opd-slip') &&
        !opdLink.includes('/payments/')
      ) {
        return opdLink
      }
      return q ? `/app/admin/opd-slip?${q}` : '/app/admin/opd-slip'
    }
    if (paymentId > 0) return `/app/payments/${paymentId}`
    const stockRequestId = Number(item?.meta?.stock_request_id || 0)
    if (stockRequestId > 0) return `/app/stock-requests/${stockRequestId}`
    const gatePassId = Number(item?.meta?.gate_pass_id || 0)
    const gateLink = String(item?.link || '')
    if (gatePassId > 0 || type === 'gate_pass.pending' || type === 'gate_pass.completed' || gateLink.includes('gate-pass')) {
      if (gateLink.includes('/admin/gate-pass')) {
        return gatePassId > 0 ? `/app/admin/gate-pass?pass_id=${gatePassId}` : gateLink
      }
      if (gatePassId > 0) return `/app/visitors?tab=gate-pass&pass_id=${gatePassId}`
      return gateLink || '/app/visitors?tab=gate-pass'
    }
    const patientId = Number(item?.meta?.patient_id || 0)
    const admissionId = Number(item?.meta?.admission_id || 0)
    const link = String(item?.link || '').trim()

    if (
      type === 'discharge.fee_clearance' ||
      link.includes('/fee-clearance/')
    ) {
      if (admissionId > 0) return `/app/fee-clearance/${admissionId}`
      if (link.includes('/fee-clearance/')) return link
    }

    if (
      type === 'discharge.canteen_clearance'
      || type === 'staff.canteen_clearance'
      || link.includes('/canteen')
    ) {
      const staffUserId = Number(item?.meta?.staff_user_id || 0)
      if (staffUserId > 0) return `/app/canteen?tab=khata&staff_user_id=${staffUserId}`
      if (patientId > 0) return `/app/canteen?tab=khata&patient_id=${patientId}`
      return link.includes('/canteen') ? link : '/app/canteen?tab=khata'
    }

    // Discharge request (Admin) → patient detail under Management “Discharge requests”
    if (type === 'discharge.requested') {
      if (patientId > 0) return `/app/patients/${patientId}`
      return '/app/management?tab=patients&status=discharge_requested'
    }
    // Legacy /app/discharge links (not fee-clearance)
    if (/\/discharge(\?|$)/.test(link) && !link.includes('fee-clearance')) {
      if (patientId > 0) return `/app/patients/${patientId}`
      return '/app/management?tab=patients&status=discharge_requested'
    }

    if (link.includes('/reception')) return link
    if (link.includes('/fee-plans/')) return link
    if (link.includes('/payments/')) return link
    if (link.includes('/medicine-slips/')) return link
    if (link.includes('/medicine-receipts/')) return link
    if (link.includes('/inventory-receipts/')) return link
    if (link.includes('/pharmacy')) return link
    if (link.includes('/doctors')) return link

    if (patientId > 0) {
      if (link.includes('billing') || link.includes('fees=create')) {
        return `/app/billing?tab=fees&fees=create&patient_id=${patientId}`
      }
      // Admit/registration only — path segment /admission, not substring of "discharge"
      if (
        !link ||
        link.includes('management') ||
        /\/admission(\/|\?|$)/.test(link) ||
        link.includes('/patients/')
      ) {
        return `/app/patients/${patientId}`
      }
    }
    if (link === '/app/billing' || link.endsWith('/billing')) {
      return patientId > 0
        ? `/app/billing?tab=fees&fees=create&patient_id=${patientId}`
        : '/app/billing?tab=fees&fees=create'
    }
    return link || null
  }

  /** Row click: open the related page for this notification. */
  async function openItem(item) {
    const link = resolveLink(item)
    if (!link) {
      toast.error('No page linked to this notification')
      return
    }
    setOpen(false)
    const isFeeClearance = String(link).includes('/fee-clearance/')
    const isDischargeRequest =
      item?.type === 'discharge.requested' ||
      String(item?.meta?.management_status || '') === 'discharge_requested' ||
      (String(link).includes('/patients/') && item?.type?.startsWith?.('discharge'))
    navigate(link, {
      replace: false,
      state: isFeeClearance
        ? { backTo: '/app/billing?tab=fees' }
        : isDischargeRequest
          ? { backTo: '/app/management?tab=patients&status=discharge_requested' }
          : undefined,
    })
    if (item.is_read) return
    try {
      const updated = await markRead(item.id)
      applyReadLocal(item.id, updated)
    } catch {
      /* page already opened */
    }
  }

  return (
    <div className="notif-bell" ref={rootRef}>
      <button
        type="button"
        className="ui-icon-btn notif-bell-btn"
        aria-label="Notifications"
        aria-expanded={open}
        onClick={() => setOpen((v) => !v)}
      >
        <Bell size={18} />
        {unread > 0 ? (
          <span className="notif-bell-count">{unread > 99 ? '99+' : unread}</span>
        ) : null}
      </button>

      {open ? (
        <div className="notif-panel" role="dialog" aria-label="Notifications">
          <div className="notif-panel-head">
            <strong className="notif-panel-title">
              <Mail size={16} strokeWidth={2.1} aria-hidden="true" />
              Notifications
              {unread > 0 ? <span className="notif-head-count">({unread})</span> : null}
            </strong>
            <button type="button" className="notif-mark-all" onClick={markAll} disabled={unread === 0}>
              Mark all as read
            </button>
          </div>
          <div className="notif-panel-list">
            {loading ? (
              <p className="notif-empty">Loading…</p>
            ) : items.length === 0 ? (
              <p className="notif-empty">No notifications yet</p>
            ) : (
              items.map((item) => (
                <div
                  key={item.id}
                  className={`notif-item ${item.is_read ? 'is-read' : 'is-unread'}`}
                  role="button"
                  tabIndex={0}
                  onClick={() => openItem(item)}
                  onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                      e.preventDefault()
                      openItem(item)
                    }
                  }}
                >
                  <div className="notif-avatar" aria-hidden="true">
                    <SenderAvatar sender={item.sender} />
                    {!item.is_read ? <span className="notif-avatar-dot" /> : null}
                  </div>
                  <div className="notif-item-main">
                    <span className="notif-item-title">{item.title}</span>
                    {item.body ? <span className="notif-item-body">{item.body}</span> : null}
                    <span className="notif-item-from">
                      <span className="notif-dept">
                        {item.department || item.sender?.department || 'System'}
                      </span>
                      {item.sender?.name ? ` · ${item.sender.name}` : ''}
                    </span>
                    <span className="notif-item-time">{timeLabel(item.created_at)}</span>
                  </div>
                  <button
                    type="button"
                    className={`notif-mark-one ${item.is_read ? 'is-open' : 'is-closed'}`}
                    title={item.is_read ? 'Opened' : 'Mark as read'}
                    aria-label={item.is_read ? 'Opened' : 'Mark as read'}
                    onClick={(e) => markOneRead(e, item)}
                  >
                    {item.is_read ? (
                      <MailOpen size={18} strokeWidth={2} aria-hidden="true" />
                    ) : (
                      <Mail size={18} strokeWidth={2} aria-hidden="true" />
                    )}
                  </button>
                </div>
              ))
            )}
          </div>
        </div>
      ) : null}
    </div>
  )
}
