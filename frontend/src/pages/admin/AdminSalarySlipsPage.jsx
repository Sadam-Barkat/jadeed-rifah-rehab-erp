import SalarySlipsPanel from '../billing/SalarySlipsPanel'
import '../pages.css'

export default function AdminSalarySlipsPage() {
  return (
    <div className="page-stack">
      <header className="page-header">
        <div>
          <p className="eyebrow">Admin</p>
          <h1>Salary slips</h1>
        </div>
      </header>
      <SalarySlipsPanel />
    </div>
  )
}
