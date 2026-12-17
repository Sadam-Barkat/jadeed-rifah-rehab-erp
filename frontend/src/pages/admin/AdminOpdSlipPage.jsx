import OpdSlipPanel from '../reception/OpdSlipPanel'
import '../pages.css'

export default function AdminOpdSlipPage() {
  return (
    <div className="page-stack">
      <header className="page-header">
        <div>
          <p className="eyebrow">Admin</p>
          <h1>OPD slips</h1>
        </div>
      </header>
      <OpdSlipPanel mode="admin" />
    </div>
  )
}
