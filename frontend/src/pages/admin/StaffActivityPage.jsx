import { useCallback, useDeferredValue, useEffect, useMemo, useState } from 'react'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import DateRangeFilter, { resolveFilter } from '../../components/dashboard/DateRangeFilter'
import Modal from '../../components/ui/Modal'
import { SkeletonCards } from '../../components/ui/Skeleton'
import '../pages.css'

function todayRange() {
  const now = new Date()
  const year = String(now.getFullYear())
  const month = String(now.getMonth() + 1).padStart(2, '0')
  const day = String(now.getDate()).padStart(2, '0')
  return resolveFilter({
    mode: 'date',
    year,
    month,
    date: `${year}-${month}-${day}`,
    minYear: year,
  })
}

function DetailBody({ detail }) {
  const [query, setQuery] = useState('')
  const deferredQuery = useDeferredValue(query.trim().toLowerCase())
  const columns = detail?.columns || []
  const rows = useMemo(() => {
    const list = Array.isArray(detail?.rows) ? detail.rows : []
    if (!deferredQuery) return list
    return list.filter((row) =>
      (Array.isArray(row) ? row : []).some((cell) =>
        String(cell ?? '').toLowerCase().includes(deferredQuery)
      )
    )
  }, [detail?.rows, deferredQuery])

  useEffect(() => {
    setQuery('')
  }, [detail?.title])

  return (
    <>
      <div className="list-toolbar">
        <input
          className="ui-input"
          type="search"
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder={detail?.search_placeholder || 'Search'}
          aria-label="Search activity"
        />
      </div>
      {rows.length === 0 ? (
        <p className="panel-copy">No records for this filter.</p>
      ) : (
        <div className="scroll-panel dash-scroll-panel staff-activity-detail-scroll">
          <table className="data-table">
            <thead>
              <tr>
                {columns.map((col) => (
                  <th key={col}>{col}</th>
                ))}
              </tr>
            </thead>
            <tbody>
              {rows.map((row, idx) => (
                <tr key={`${detail?.title}-${idx}`}>
                  {(Array.isArray(row) ? row : []).map((cell, cIdx) => (
                    <td key={cIdx}>{cell ?? '—'}</td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </>
  )
}

export default function StaffActivityPage() {
  const [filter, setFilter] = useState(() => todayRange())
  const [loading, setLoading] = useState(true)
  const [data, setData] = useState(null)
  const [activeDetail, setActiveDetail] = useState(null)

  const load = useCallback(async (nextFilter = filter) => {
    setLoading(true)
    try {
      const q = new URLSearchParams({
        from: nextFilter.from,
        to: nextFilter.to,
      })
      const res = await api(`/reports/staff-activity?${q}`)
      setData(res.data || null)
    } catch (err) {
      toast.error(err.message || 'Failed to load staff activity')
      setData(null)
    } finally {
      setLoading(false)
    }
  }, [filter])

  useEffect(() => {
    load(filter)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const cards = Array.isArray(data?.cards) ? data.cards : []
  const gaps = data?.gaps || {}

  return (
    <div className="page staff-activity-page">
      <header className="dash-header">
        <div>
          <p className="eyebrow">Admin Dashboard</p>
          <h1>{data?.title || 'Staff activity'}</h1>
        </div>
        <div className="dash-header-actions no-print">
          <DateRangeFilter
            value={filter}
            onApply={(next) => {
              setFilter(next)
              load(next)
            }}
            loading={loading}
          />
        </div>
      </header>

      {gaps?.no_round_3d > 0 ? (
        <p className="staff-activity-gap no-print">
          Care gap: {gaps.no_round_3d} active admission{gaps.no_round_3d === 1 ? '' : 's'} with no doctor round in the last 3 days.
        </p>
      ) : null}

      {loading && !data ? (
        <SkeletonCards count={4} />
      ) : (
        <div className={`stat-grid ${cards.length >= 8 ? 'stat-grid-4' : 'stat-grid-4'}`}>
          {cards.map((card) => {
            const clickable = !!card.detail
            return (
              <article
                key={card.key}
                className={`stat-card tone-${card.tone || 'blue'} ${clickable ? 'stat-card-clickable' : ''} ${card.alert ? 'stat-card-alert' : ''}`}
                role={clickable ? 'button' : undefined}
                tabIndex={clickable ? 0 : undefined}
                onClick={clickable ? () => setActiveDetail(card.detail) : undefined}
                onKeyDown={
                  clickable
                    ? (e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                          e.preventDefault()
                          setActiveDetail(card.detail)
                        }
                      }
                    : undefined
                }
              >
                <p>{card.label}</p>
                <strong>{card.value ?? 0}</strong>
                <span>{card.meta || '—'}</span>
              </article>
            )
          })}
        </div>
      )}

      <Modal
        open={!!activeDetail}
        title={activeDetail?.title || 'Activity'}
        onClose={() => setActiveDetail(null)}
        size="lg"
        hideFooter
      >
        {activeDetail ? <DetailBody detail={activeDetail} /> : null}
      </Modal>
    </div>
  )
}
