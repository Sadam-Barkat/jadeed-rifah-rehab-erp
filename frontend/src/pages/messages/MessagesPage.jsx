import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { useAuth } from '../../context/AuthContext'
import { homePathForUser } from '../../lib/roleHomes'
import Button from '../../components/ui/Button'
import Modal from '../../components/ui/Modal'
import { SkeletonCards } from '../../components/ui/Skeleton'
import '../pages.css'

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
  return d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' })
}

const warmedPeerPhotos = new Set()

function warmPeerPhoto(url) {
  if (!url || warmedPeerPhotos.has(url)) return
  warmedPeerPhotos.add(url)
  const img = new Image()
  img.decoding = 'async'
  img.src = url
}

const PeerAvatar = memo(function PeerAvatar({ name, photoUrl, unread = 0, size = 'md' }) {
  const initial = String(name || '?').trim().charAt(0).toUpperCase() || '?'
  const dim = size === 'sm' ? 32 : 42
  const [loaded, setLoaded] = useState(() => (photoUrl ? warmedPeerPhotos.has(photoUrl) : false))
  const [failed, setFailed] = useState(false)

  useEffect(() => {
    setFailed(false)
    setLoaded(photoUrl ? warmedPeerPhotos.has(photoUrl) : false)
  }, [photoUrl])

  return (
    <span className={`msg-peer-avatar size-${size}`} aria-hidden>
      <span className="msg-peer-fallback">{initial}</span>
      {photoUrl && !failed ? (
        <img
          src={photoUrl}
          alt=""
          width={dim}
          height={dim}
          decoding="async"
          loading="eager"
          className={loaded ? 'is-loaded' : ''}
          onLoad={() => {
            warmedPeerPhotos.add(photoUrl)
            setLoaded(true)
          }}
          onError={() => setFailed(true)}
        />
      ) : null}
      {unread > 0 ? <i className="msg-peer-badge">{unread > 99 ? '99+' : unread}</i> : null}
    </span>
  )
})

export default function MessagesPage() {
  const navigate = useNavigate()
  const { user } = useAuth()
  const isAdmin = user?.role_slug === 'admin'
  const [searchParams, setSearchParams] = useSearchParams()
  const withParam = Number(searchParams.get('with') || 0) || null

  const [contacts, setContacts] = useState([])
  const [loadingContacts, setLoadingContacts] = useState(true)
  const [search, setSearch] = useState('')
  const [selectedIds, setSelectedIds] = useState(() => new Set())
  const [activePeerId, setActivePeerId] = useState(withParam)
  const [thread, setThread] = useState(null)
  const [threadLoading, setThreadLoading] = useState(false)
  const [body, setBody] = useState('')
  const [sending, setSending] = useState(false)
  const [multiMode, setMultiMode] = useState(false)
  const [limitPeer, setLimitPeer] = useState(null)
  const [limitMessages, setLimitMessages] = useState([])
  const [limitLoading, setLimitLoading] = useState(false)
  const [confirmDeleteAll, setConfirmDeleteAll] = useState(false)
  const [deletingAll, setDeletingAll] = useState(false)
  const bottomRef = useRef(null)
  const activePeerIdRef = useRef(activePeerId)
  activePeerIdRef.current = activePeerId

  const loadContacts = useCallback(async (silent = false) => {
    if (!silent) setLoadingContacts(true)
    try {
      const res = await api('/messages/contacts')
      const rows = Array.isArray(res.data) ? res.data : []
      rows.forEach((r) => warmPeerPhoto(r.photo_url))
      setContacts(rows)
    } catch (err) {
      if (!silent) {
        toast.error(err.message || 'Failed to load contacts')
        setContacts([])
      }
    } finally {
      if (!silent) setLoadingContacts(false)
    }
  }, [])

  const openThread = useCallback(async (peerId, syncUrl = true) => {
    if (!peerId) return
    setMultiMode(false)
    setSelectedIds(new Set())
    setActivePeerId(peerId)
    if (syncUrl) setSearchParams({ with: String(peerId) }, { replace: true })
    setThreadLoading(true)
    try {
      const res = await api(`/messages/with/${peerId}`)
      setThread(res.data || null)
      // Clear unread badge for this peer locally (server marks seen on thread load)
      setContacts((prev) =>
        prev.map((c) => (Number(c.id) === Number(peerId) ? { ...c, unread_count: 0 } : c))
      )
    } catch (err) {
      toast.error(err.message || 'Failed to load chat')
      setThread(null)
    } finally {
      setThreadLoading(false)
    }
  }, [setSearchParams])

  useEffect(() => {
    loadContacts()
  }, [loadContacts])

  useEffect(() => {
    if (withParam) openThread(withParam, false)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [withParam])

  // Near-live: refresh open thread often; contacts less often (heavy list)
  useEffect(() => {
    if (multiMode) return undefined
    const refreshThread = () => {
      const peerId = activePeerIdRef.current
      if (!peerId) return
      api(`/messages/with/${peerId}`)
        .then((res) => {
          if (res.data && activePeerIdRef.current === peerId) setThread(res.data)
        })
        .catch(() => {})
    }
    const threadTimer = setInterval(refreshThread, 8000)
    const contactsTimer = setInterval(() => loadContacts(true), 20000)
    return () => {
      clearInterval(threadTimer)
      clearInterval(contactsTimer)
    }
  }, [multiMode, loadContacts])

  useEffect(() => {
    bottomRef.current?.scrollIntoView({ behavior: 'smooth' })
  }, [thread?.messages?.length, activePeerId])

  const filteredContacts = useMemo(() => {
    const q = search.trim().toLowerCase()
    if (!q) return contacts
    return contacts.filter((c) =>
      `${c.name || ''} ${c.role || ''} ${c.staff_code || ''}`.toLowerCase().includes(q)
    )
  }, [contacts, search])

  const selectedCount = selectedIds.size
  const showComposer = multiMode ? selectedCount > 0 : !!activePeerId
  const activePeer = contacts.find((c) => Number(c.id) === Number(activePeerId)) || thread?.peer

  function toggleSelect(id) {
    setMultiMode(true)
    setActivePeerId(null)
    setThread(null)
    setSearchParams({}, { replace: true })
    setSelectedIds((prev) => {
      const next = new Set(prev)
      if (next.has(id)) next.delete(id)
      else next.add(id)
      return next
    })
  }

  function selectAllFiltered() {
    setMultiMode(true)
    setActivePeerId(null)
    setThread(null)
    setSearchParams({}, { replace: true })
    setSelectedIds(new Set(filteredContacts.map((c) => c.id)))
  }

  function clearSelection() {
    setSelectedIds(new Set())
    setMultiMode(false)
  }

  function closeChat() {
    setActivePeerId(null)
    setThread(null)
    setMultiMode(false)
    setSelectedIds(new Set())
    setConfirmDeleteAll(false)
    setSearchParams({}, { replace: true })
  }

  async function openLimitModal(peerId) {
    setLimitLoading(true)
    setLimitPeer({ id: peerId })
    try {
      const res = await api(`/messages/with/${peerId}/mine`)
      setLimitMessages(Array.isArray(res.data?.messages) ? res.data.messages : [])
      setLimitPeer({
        id: peerId,
        name: res.data?.peer?.name,
        count: res.data?.my_sent_count,
        limit: res.data?.limit,
      })
    } catch (err) {
      toast.error(err.message || 'Failed to load your messages')
      setLimitPeer(null)
      setLimitMessages([])
    } finally {
      setLimitLoading(false)
    }
  }

  async function deleteOwnMessage(id) {
    try {
      const res = await api(`/messages/${id}`, { method: 'DELETE' })
      setLimitMessages((prev) => prev.filter((m) => m.id !== id))
      setLimitPeer((prev) =>
        prev ? { ...prev, count: res.data?.my_sent_count ?? Math.max(0, (prev.count || 0) - 1) } : prev
      )
      if (activePeerId && thread) {
        setThread((prev) =>
          prev
            ? {
                ...prev,
                my_sent_count: res.data?.my_sent_count ?? prev.my_sent_count,
                messages: (prev.messages || []).filter((m) => m.id !== id),
              }
            : prev
        )
      }
      toast.success('Message deleted')
      loadContacts(true)
    } catch (err) {
      toast.error(err.message || 'Failed to delete')
    }
  }

  async function deleteAllMySms() {
    if (!activePeerId) return
    setDeletingAll(true)
    try {
      const res = await api(`/messages/with/${activePeerId}/mine`, { method: 'DELETE' })
      setThread((prev) =>
        prev
          ? {
              ...prev,
              my_sent_count: 0,
              messages: (prev.messages || []).filter((m) => !m.is_mine),
            }
          : prev
      )
      setLimitMessages([])
      setLimitPeer((prev) => (prev ? { ...prev, count: 0 } : prev))
      setConfirmDeleteAll(false)
      toast.success(res.message || 'All your messages deleted')
      loadContacts(true)
    } catch (err) {
      toast.error(err.message || 'Failed to delete')
    } finally {
      setDeletingAll(false)
    }
  }

  async function handleSend(e) {
    e.preventDefault()
    const text = body.trim()
    if (!text) return

    const recipientIds = multiMode
      ? Array.from(selectedIds)
      : activePeerId
        ? [activePeerId]
        : []

    if (!recipientIds.length) {
      toast.error('Select a staff member')
      return
    }

    setSending(true)
    try {
      const res = await api('/messages', {
        method: 'POST',
        body: { body: text, recipient_ids: recipientIds },
      })
      setBody('')
      toast.success(recipientIds.length > 1 ? `Sent to ${recipientIds.length} staff` : 'Message sent')
      if (!multiMode && activePeerId) {
        const sent = res.data?.messages?.[0]
        setThread((prev) =>
          prev
            ? {
                ...prev,
                my_sent_count: (prev.my_sent_count || 0) + 1,
                messages: sent ? [...(prev.messages || []), sent] : prev.messages,
              }
            : prev
        )
      } else if (recipientIds.length === 1) {
        clearSelection()
        openThread(recipientIds[0])
      } else {
        clearSelection()
      }
      loadContacts()
    } catch (err) {
      const blocked = err?.data?.data?.blocked || err?.data?.blocked
      if (err?.data?.code === 'LIMIT_REACHED' && Array.isArray(blocked) && blocked[0]) {
        toast.error('Limit 50 reached — delete old messages to send more')
        openLimitModal(blocked[0].id)
      } else {
        toast.error(err.message || 'Failed to send')
      }
    } finally {
      setSending(false)
    }
  }

  return (
    <div className="page messages-page">
      <header className="page-header messages-page-header">
        <div>
          <p className="eyebrow">{isAdmin ? 'Admin' : 'Staff'}</p>
          <h1>Messages</h1>
        </div>
        {!isAdmin ? (
          <Button type="button" variant="ghost" size="sm" onClick={() => navigate(homePathForUser(user))}>
            ← Back
          </Button>
        ) : null}
      </header>

      <div className={`messages-shell ${showComposer || threadLoading ? 'is-chat-open' : ''}`}>
        <aside className="messages-sidebar panel">
          <div className="messages-sidebar-head">
            <h2>Conversations</h2>
            {isAdmin ? (
              <div className="messages-sidebar-actions">
                <Button type="button" variant="ghost" size="sm" onClick={selectAllFiltered} disabled={!filteredContacts.length}>
                  Select all
                </Button>
                {multiMode ? (
                  <Button type="button" variant="ghost" size="sm" onClick={clearSelection}>
                    Clear
                  </Button>
                ) : null}
              </div>
            ) : null}
          </div>

          <input
            className="ui-input"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search"
            aria-label="Search conversations"
          />

          {loadingContacts ? (
            <SkeletonCards count={3} />
          ) : filteredContacts.length === 0 ? (
            <p className="panel-copy">No contacts.</p>
          ) : (
            <div className="scroll-panel messages-contact-scroll">
              <ul className="messages-contact-list">
                {filteredContacts.map((c) => {
                  const active = !multiMode && Number(activePeerId) === Number(c.id)
                  const checked = selectedIds.has(c.id)
                  const preview = c.last_message
                    ? `${c.last_message.is_mine ? 'Me: ' : ''}${c.last_message.body}`
                    : 'No messages yet'
                  return (
                    <li key={c.id} className={`messages-contact ${active ? 'is-active' : ''} ${checked ? 'is-checked' : ''}`}>
                      {isAdmin ? (
                        <label className="messages-contact-check">
                          <input
                            type="checkbox"
                            checked={checked}
                            onChange={() => toggleSelect(c.id)}
                            onClick={(e) => e.stopPropagation()}
                          />
                        </label>
                      ) : null}
                      <button type="button" className="messages-contact-btn" onClick={() => openThread(c.id)}>
                        <PeerAvatar name={c.name} photoUrl={c.photo_url} unread={Number(c.unread_count) || 0} />
                        <span className="messages-contact-main">
                          <strong>{c.name}</strong>
                          <em>{preview}</em>
                          <span>{relativeTime(c.last_at) || c.role || '—'}</span>
                        </span>
                      </button>
                    </li>
                  )
                })}
              </ul>
            </div>
          )}
          {multiMode && selectedCount > 0 ? (
            <p className="messages-multi-note">{selectedCount} selected — type below to send to all</p>
          ) : null}
        </aside>

        <section className="messages-chat panel">
          {!showComposer && !threadLoading ? (
            <div className="messages-empty">
              <p>{isAdmin ? 'Open a conversation, or select multiple staff to broadcast.' : 'Open Admin to view chat.'}</p>
            </div>
          ) : (
            <>
              <header className="messages-chat-head">
                <div className="messages-chat-head-main">
                  <button type="button" className="messages-back-btn" onClick={closeChat}>
                    ← Back
                  </button>
                  {multiMode ? (
                    <div className="messages-chat-peer">
                      <div>
                        <strong>Broadcast</strong>
                        <span>{selectedCount} staff selected</span>
                      </div>
                    </div>
                  ) : (
                    <div className="messages-chat-peer">
                      <PeerAvatar name={activePeer?.name} photoUrl={activePeer?.photo_url} size="sm" />
                      <div>
                        <strong>{activePeer?.name || 'Chat'}</strong>
                        <span>
                          {activePeer?.role || '—'}
                          {thread ? ` · ${thread.my_sent_count || 0}/${thread.limit || 50} sent` : ''}
                        </span>
                      </div>
                    </div>
                  )}
                </div>
                {!multiMode && activePeerId ? (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    className="messages-delete-all-btn"
                    onClick={() => setConfirmDeleteAll(true)}
                    disabled={!thread?.my_sent_count}
                  >
                    Delete all my SMS
                  </Button>
                ) : null}
              </header>

              <div className="messages-thread scroll-panel">
                {threadLoading ? (
                  <SkeletonCards count={2} />
                ) : multiMode ? (
                  <p className="panel-copy messages-broadcast-hint">
                    Message will go to every selected staff. Open one person to see history.
                  </p>
                ) : (thread?.messages || []).length === 0 ? (
                  <p className="panel-copy">No messages yet. Start the conversation.</p>
                ) : (
                  (thread.messages || []).map((m) => (
                    <div key={m.id} className={`messages-bubble-row ${m.is_mine ? 'is-mine' : 'is-theirs'}`}>
                      {!m.is_mine ? (
                        <PeerAvatar name={activePeer?.name} photoUrl={activePeer?.photo_url} size="sm" />
                      ) : null}
                      <div className="messages-bubble">
                        <div className="messages-bubble-meta">
                          <strong>{m.is_mine ? 'Me' : activePeer?.name || 'Staff'}</strong>
                          <time>{m.sent_at}</time>
                        </div>
                        <p>{m.body}</p>
                        {m.is_mine ? (
                          <footer>
                            <span className={`messages-seen ${m.is_seen ? 'is-seen' : ''}`}>
                              {m.is_seen ? `Seen${m.seen_at ? ` · ${m.seen_at}` : ''}` : 'Sent'}
                            </span>
                            <button type="button" className="messages-del" onClick={() => deleteOwnMessage(m.id)}>
                              Delete
                            </button>
                          </footer>
                        ) : null}
                      </div>
                    </div>
                  ))
                )}
                <div ref={bottomRef} />
              </div>

              <form className="messages-composer" onSubmit={handleSend}>
                <textarea
                  className="ui-input messages-composer-input"
                  value={body}
                  onChange={(e) => setBody(e.target.value)}
                  placeholder="Type a message…"
                  rows={2}
                  maxLength={4000}
                  required
                />
                <Button type="submit" disabled={sending || !body.trim()}>
                  {sending ? 'Sending…' : 'Send'}
                </Button>
              </form>
            </>
          )}
        </section>
      </div>

      <Modal
        open={confirmDeleteAll}
        title="Delete all my SMS"
        size="sm"
        confirm
        danger
        confirmLabel={deletingAll ? 'Deleting…' : 'Delete all'}
        cancelLabel="Cancel"
        onClose={() => {
          if (!deletingAll) setConfirmDeleteAll(false)
        }}
        onConfirm={() => {
          if (!deletingAll) deleteAllMySms()
        }}
      >
        <p className="panel-copy">
          Permanently delete all messages you sent in this chat with{' '}
          <strong>{activePeer?.name || 'this person'}</strong>? This cannot be undone.
        </p>
      </Modal>

      <Modal
        open={!!limitPeer}
        title="Message limit (50)"
        onClose={() => {
          setLimitPeer(null)
          setLimitMessages([])
        }}
        size="lg"
        hideFooter
      >
        {limitLoading ? (
          <SkeletonCards count={1} />
        ) : (
          <div className="messages-limit-modal">
            <p className="panel-copy">
              {limitPeer?.name || 'This chat'}: you have <strong>{limitPeer?.count ?? '—'}</strong> /{' '}
              {limitPeer?.limit || 50} sent messages. Delete at least one to send a new message.
            </p>
            <div className="scroll-panel messages-limit-scroll">
              {limitMessages.length === 0 ? (
                <p className="panel-copy">No messages to delete.</p>
              ) : (
                <ul className="messages-limit-list">
                  {limitMessages.map((m) => (
                    <li key={m.id}>
                      <div>
                        <p>{m.body}</p>
                        <small>{m.sent_at}</small>
                      </div>
                      <Button type="button" variant="danger" size="sm" onClick={() => deleteOwnMessage(m.id)}>
                        Delete
                      </Button>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>
        )}
      </Modal>
    </div>
  )
}
