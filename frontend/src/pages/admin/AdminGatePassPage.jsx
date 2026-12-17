import GatePassPanel from '../gate/GatePassPanel'
import '../pages.css'

export default function AdminGatePassPage() {
  return (
    <div className="page-stack">
      <header className="page-header">
        <div>
          <p className="eyebrow">Admin</p>
          <h1>Gate passes</h1>
        </div>
      </header>
      <GatePassPanel mode="admin" />
    </div>
  )
}
