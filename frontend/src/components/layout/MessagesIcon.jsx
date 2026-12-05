import { memo, useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Mail, MessageSquare } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import './layout.css'

function relativeTime(value) {
  if (!value) return ''
  const d = new Date(value)
  if (Number.isNaN(d.getTime())) return ''
  const sec = Math.max(0, Math.floor((Date.now() - d.getTime()) / 1000))
  if (sec < 60) return 'now'
  const min = Math.floor(sec / 60)
  if (min < 60) return `${min}m`
  const hr = Math.floor(min / 60)
  if (hr < 24) return `${hr}h`
  const day = Math.floor(hr / 24)
  if (day < 7) return `${day}d`
  const week = Math.floor(day / 7)
  if (week < 5) return `${week}w`
  return d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })
}

const warmedPhotos = new Set()

function warmPhoto(url) {
  if (!url || warmedPhotos.has(url)) return
  warmedPhotos.add(url)
  const img = new Image()
  img.decoding = 'async'
  img.src = url
}

const Avatar = memo(function Avatar({ name, photoUrl, unread }) {
  const initial = String(name || '?').trim().charAt(0).toUpperCase() || '?'
  const [loaded, setLoaded] = useState(() => (photoUrl ? warmedPhotos.has(photoUrl) : false))
  const [failed, setFailed] = useState(false)

  useEffect(() => {
    setFailed(false)
    setLoaded(photoUrl ? warmedPhotos.has(photoUrl) : false)
  }, [photoUrl])

  return (
    <span className="msg-inbox-avatar" aria-hidden>
      <span className="msg-inbox-avatar-fallback">{initial}</span>
      {photoUrl && !failed ? (
        <img
          src={photoUrl}
          alt=""
          width={42}
          height={42}
          decoding="async"
          loading="eager"
          className={loaded ? 'is-loaded' : ''}
          onLoad={() => {
            warmedPhotos.add(photoUrl)
            setLoaded(true)
          }}
          onError={() => setFailed(true)}
        />
      ) : null}
      {unread > 0 ? <span className="msg-inbox-avatar-count">{unread > 99 ? '99+' : unread}</span> : null}
    </span>
  )
})

/** Inbox-style panel next to notifications (Fiverr-like list). */
export default function MessagesIcon() {
  const navigate = useNavigate()
  const rootRef = useRef(null)
  const [open, setOpen] = useState(false)
  const [loading, setLoading] = useState(false)
  const [items, setItems] = useState([])
  const [unread, setUnread] = useState(0)
  const prevUnreadRef = useRef(null)
  const itemsRef = useRef([])
  itemsRef.current = items

  async function loadCount() {
    try {
      const data = await api('/messages/unread-count')
      const next = Number(data.unread_count || 0)
      const prev = prevUnreadRef.current
      if (prev !== null && next > prev) {
        toast.message('New message', { description: 'Open inbox to reply' })
      }
      prevUnreadRef.current = next
      setUnread(next)
    } catch {
      /* ignore */
    }
  }

  async function loadInbox({ silent = false } = {}) {
    const showSpinner = !silent && itemsRef.current.length === 0
    if (showSpinner) setLoading(true)
    try {
      const listRes = await api('/messages/inbox')
      const next = Number(listRes.unread_count || 0)
      const prev = prevUnreadRef.current
      if (!silent && prev !== null && next > prev) {
        toast.message('New message', { description: 'Open inbox to reply' })
      }
      prevUnreadRef.current = next
      setUnread(next)
      const rows = Array.isArray(listRes.data) ? listRes.data : []
      rows.forEach((r) => warmPhoto(r.photo_url))
      setItems(rows)
    } catch (err) {
      if (!silent && itemsRef.current.length === 0) {
        toast.error(err.message || 'Failed to load inbox')
        setItems([])
      }
    } finally {
      if (showSpinner) setLoading(false)
    }
  }

  // Prefetch inbox so first open is instant
  useEffect(() => {
    loadInbox({ silent: true })
    const t = setInterval(() => loadInbox({ silent: true }), 30000)
    return () => clearInterval(t)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  useEffect(() => {
    if (!open) return undefined
    loadInbox({ silent: itemsRef.current.length > 0 })
    const t = setInterval(() => loadInbox({ silent: true }), 20000)
    function onDoc(e) {
      if (!rootRef.current?.contains(e.target)) setOpen(false)
    }
    document.addEventListener('mousedown', onDoc)
    return () => {
      clearInterval(t)
      document.removeEventListener('mousedown', onDoc)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open])

  function openChat(peerId) {
    setOpen(false)
    navigate(peerId ? `/app/messages?with=${peerId}` : '/app/messages')
  }

  async function markAllSeen() {
    try {
      await api('/messages/read-all', { method: 'POST' })
      setUnread(0)
      prevUnreadRef.current = 0
      setItems((prev) => prev.map((r) => ({ ...r, unread_count: 0 })))
      toast.success('All messages marked as seen')
    } catch (err) {
      toast.error(err.message || 'Failed')
    }
  }

  return (
    <div className="notif-bell messages-icon" ref={rootRef}>
      <button
        type="button"
        className="ui-icon-btn notif-bell-btn"
        aria-label="Messages"
        aria-expanded={open}
        onClick={() => setOpen((v) => !v)}
      >
        <MessageSquare size={20} />
        {unread > 0 ? <span className="notif-bell-count">{unread > 99 ? '99+' : unread}</span> : null}
      </button>

      {open ? (
        <div className="notif-panel msg-inbox-panel" role="dialog" aria-label="Inbox">
          <div className="notif-panel-head">
            <strong className="notif-panel-title">
              <Mail size={16} aria-hidden />
              Inbox
              <span className="notif-head-count">({unread})</span>
            </strong>
            <button type="button" className="notif-mark-all" onClick={markAllSeen} disabled={unread === 0}>
              Mark all seen
            </button>
          </div>

          <div className="notif-panel-list msg-inbox-list">
            {loading && items.length === 0 ? (
              <p className="notif-empty">Loading…</p>
            ) : items.length === 0 ? (
              <p className="notif-empty">No messages yet</p>
            ) : (
              items.map((row) => {
                const preview = row.last_message
                  ? `${row.last_message.is_mine ? 'Me: ' : ''}${row.last_message.body || ''}`
                  : 'No messages yet'
                return (
                  <button
                    key={row.id}
                    type="button"
                    className={`msg-inbox-row ${Number(row.unread_count) > 0 ? 'is-unread' : ''}`}
                    onClick={() => openChat(row.id)}
                  >
                    <Avatar name={row.name} photoUrl={row.photo_url} unread={Number(row.unread_count) || 0} />
                    <span className="msg-inbox-main">
                      <strong>{row.name}</strong>
                      <span>{preview}</span>
                      <em>{relativeTime(row.last_at) || row.last_message?.sent_at || ''}</em>
                    </span>
                  </button>
                )
              })
            )}
          </div>

          <div className="msg-inbox-footer">
            <button type="button" className="msg-inbox-see-all" onClick={() => openChat(null)}>
              See all in inbox
            </button>
          </div>
        </div>
      ) : null}
    </div>
  )
}
