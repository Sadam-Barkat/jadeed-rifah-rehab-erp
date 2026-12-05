import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { Download, FileText, Printer } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { downloadMonthlyReport, printMonthlyReport } from '../../lib/printReport'
import { useAuth } from '../../context/AuthContext'
import { homePathForUser } from '../../lib/roleHomes'
import { SkeletonCards } from '../../components/ui/Skeleton'
import '../pages.css'

const MONTH_NAMES = [
  'January',
  'February',
  'March',
  'April',
  'May',
  'June',
  'July',
  'August',
  'September',
  'October',
  'November',
  'December',
]

export default function MonthlyReportPage() {
  const { user } = useAuth()
  const [year, setYear] = useState(new Date().getFullYear())
  const [years, setYears] = useState([new Date().getFullYear()])
  const [monthNums, setMonthNums] = useState([])
  const [metaLoading, setMetaLoading] = useState(true)
  const [busyKey, setBusyKey] = useState('')

  const months = useMemo(() => {
    return [...monthNums]
      .sort((a, b) => b - a)
      .map((m) => ({
        month: m,
        label: `${MONTH_NAMES[m - 1] || m} ${year}`,
        code: `${year}-${String(m).padStart(2, '0')}`,
      }))
  }, [monthNums, year])

  const backTo = homePathForUser(user)

  async function loadMeta(selectedYear) {
    setMetaLoading(true)
    try {
      const q = new URLSearchParams()
      if (selectedYear) q.set('year', String(selectedYear))
      const res = await api(`/reports/monthly/meta?${q}`)
      const data = res.data || {}
      const nextYears = Array.isArray(data.years) && data.years.length
        ? data.years.map(Number)
        : [new Date().getFullYear()]
      setYears(nextYears)
      const nextYear = Number(data.year || selectedYear || nextYears[0])
      setYear(nextYear)
      const nextMonths = Array.isArray(data.months) ? data.months.map(Number).filter((m) => m >= 1 && m <= 12) : []
      setMonthNums(nextMonths)
    } catch (err) {
      toast.error(err.message || 'Failed to load report years')
      setYears([new Date().getFullYear()])
      setMonthNums([])
    } finally {
      setMetaLoading(false)
    }
  }

  useEffect(() => {
    loadMeta()
  }, [])

  function onYearChange(next) {
    const y = Number(next)
    setYear(y)
    loadMeta(y)
  }

  async function loadReport(item) {
    const q = new URLSearchParams({
      year: String(year),
      month: String(item.month),
    })
    const res = await api(`/reports/monthly?${q}`)
    const report = res.data
    if (!report) throw new Error('No report data')
    return report
  }

  async function handleDownload(item) {
    const key = `download:${item.code}`
    setBusyKey(key)
    try {
      const report = await loadReport(item)
      await downloadMonthlyReport(report)
      toast.success('Report downloaded')
    } catch (err) {
      toast.error(err.message || 'Download failed')
    } finally {
      setBusyKey('')
    }
  }

  async function handlePrint(item) {
    const key = `print:${item.code}`
    setBusyKey(key)
    try {
      const report = await loadReport(item)
      const ok = printMonthlyReport(report)
      if (!ok) toast.error('Allow pop-ups to print the report')
    } catch (err) {
      toast.error(err.message || 'Print failed')
    } finally {
      setBusyKey('')
    }
  }

  return (
    <div className="page">
      <div className="page-header">
        <div>
          <p className="eyebrow">{user?.role || 'Staff'}</p>
          <h2>Reports</h2>
        </div>
        <div className="page-actions">
          <Link className="ui-btn ui-btn-back ui-btn-md" to={backTo}>
            Back
          </Link>
        </div>
      </div>

      <div className="list-toolbar petty-list-toolbar">
        <select
          className="ui-select"
          value={year}
          onChange={(e) => onYearChange(e.target.value)}
          aria-label="Year"
          disabled={metaLoading}
        >
          {years.map((y) => (
            <option key={y} value={y}>
              {y}
            </option>
          ))}
        </select>
      </div>

      <div className="panel monthly-months-panel">
        <div className="panel-head">
          <h3>Months</h3>
        </div>

        {metaLoading ? (
          <SkeletonCards count={4} />
        ) : !months.length ? (
          <p className="panel-copy">No months available for this year.</p>
        ) : (
          <ul className="monthly-month-list" aria-label="Monthly reports">
            {months.map((item) => {
              const downloading = busyKey === `download:${item.code}`
              const printing = busyKey === `print:${item.code}`
              const busy = !!busyKey
              return (
                <li key={item.code} className="monthly-month-row">
                  <div className="monthly-month-main">
                    <span className="monthly-month-icon" aria-hidden>
                      <FileText size={18} />
                    </span>
                    <div className="monthly-month-text">
                      <strong>{item.label}</strong>
                      <span>{item.code}</span>
                    </div>
                  </div>
                  <div className="monthly-month-actions">
                    <button
                      type="button"
                      className="ui-btn ui-btn-secondary ui-btn-md monthly-download-btn"
                      disabled={busy}
                      onClick={() => handleDownload(item)}
                    >
                      <Download size={16} aria-hidden />
                      {downloading ? 'Saving…' : 'Download'}
                    </button>
                    <button
                      type="button"
                      className="ui-btn ui-btn-primary ui-btn-md monthly-download-btn"
                      disabled={busy}
                      onClick={() => handlePrint(item)}
                    >
                      <Printer size={16} aria-hidden />
                      {printing ? 'Opening…' : 'Print'}
                    </button>
                  </div>
                </li>
              )
            })}
          </ul>
        )}
      </div>
    </div>
  )
}
