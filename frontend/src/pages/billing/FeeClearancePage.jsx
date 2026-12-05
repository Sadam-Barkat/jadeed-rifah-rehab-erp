import { useEffect, useState } from 'react'
import { Link, useLocation, useParams } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { formatPkrExact } from '../../lib/format'
import Button from '../../components/ui/Button'
import Skeleton from '../../components/ui/Skeleton'
import '../pages.css'

export default function FeeClearancePage() {
  const { admissionId } = useParams()
  const location = useLocation()
  const backTo = location.state?.backTo || '/app/billing?tab=fees'

  const [loading, setLoading] = useState(true)
  const [row, setRow] = useState(null)

  useEffect(() => {
    let cancelled = false
    async function load() {
      setLoading(true)
      try {
        const data = await api(`/discharges/clearance/${admissionId}`)
        if (!cancelled) setRow(data.data || null)
      } catch (err) {
        if (!cancelled) {
          setRow(null)
          toast.error(err.message || 'Failed to load fee details')
        }
      } finally {
        if (!cancelled) setLoading(false)
      }
    }
    load()
    return () => {
      cancelled = true
    }
  }, [admissionId])

  if (loading) {
    return (
      <div className="page">
        <Skeleton height={28} width="220px" />
        <Skeleton height={180} className="mt-3" />
      </div>
    )
  }

  if (!row) {
    return (
      <div className="page">
        <p className="panel-copy">Fee details not found.</p>
        <Link className="ui-btn ui-btn-back ui-btn-md" to={backTo}>
          Back
        </Link>
      </div>
    )
  }

  const fee = row.fee
  const cleared = Boolean(fee?.fee_cleared)
  const patientId = row.patient?.id
  const hasInvoice = Number(fee?.invoice_count || 0) > 0
  const openFeesTo = patientId
    ? hasInvoice
      ? `/app/billing?tab=fees&fees=pending&patient_id=${patientId}&pay=1`
      : `/app/billing?tab=fees&fees=create&patient_id=${patientId}`
    : null

  return (
    <div className="page">
      <div className="page-header">
        <div>
          <p className="eyebrow">Finance</p>
          <h2>Clear fee for discharge</h2>
        </div>
        <div className="page-actions">
          <Link className="ui-btn ui-btn-back ui-btn-md" to={backTo}>
            Back
          </Link>
        </div>
      </div>

      <section className="panel discharge-detail-card">
        <div className="panel-head">
          <h3>{row.patient?.full_name || 'Patient'}</h3>
          <span className={`badge ${cleared ? 'badge-success' : 'badge-warn'}`}>
            {cleared ? 'Fee cleared' : 'Fee pending'}
          </span>
        </div>

        <div className="table-wrap">
          <table className="data-table discharge-detail-table">
            <tbody>
              <tr>
                <th scope="row">Code</th>
                <td>{row.patient?.patient_code || '—'}</td>
              </tr>
              <tr>
                <th scope="row">Phone</th>
                <td>{row.patient?.phone || '—'}</td>
              </tr>
              <tr>
                <th scope="row">Joined</th>
                <td>{row.admitted_at_label || '—'}</td>
              </tr>
              <tr>
                <th scope="row">Bed</th>
                <td>{[row.room_name, row.bed_code].filter(Boolean).join(' · ') || '—'}</td>
              </tr>
              <tr>
                <th scope="row">Package</th>
                <td>{row.package_name || '—'}</td>
              </tr>
              <tr>
                <th scope="row">Total fee</th>
                <td>{formatPkrExact(fee?.total_fee)}</td>
              </tr>
              <tr>
                <th scope="row">Paid</th>
                <td>{formatPkrExact(fee?.paid_amount)}</td>
              </tr>
              <tr>
                <th scope="row">Remaining</th>
                <td>{formatPkrExact(fee?.balance)}</td>
              </tr>
              <tr>
                <th scope="row">Status</th>
                <td>{cleared ? 'Cleared' : fee?.block_reason || 'Not cleared'}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div className="form-actions discharge-detail-actions">
          {openFeesTo ? (
            <Link
              className="ui-btn ui-btn-primary ui-btn-md"
              to={openFeesTo}
              state={{ backTo: `/app/fee-clearance/${admissionId}` }}
            >
              Open fees
            </Link>
          ) : (
            <Button type="button" disabled>
              Open fees
            </Button>
          )}
        </div>
      </section>
    </div>
  )
}
