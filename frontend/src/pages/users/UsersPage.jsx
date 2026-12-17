import { useEffect, useMemo, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { Copy, MessageCircle } from 'lucide-react'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import { formatPkrExact } from '../../lib/format'
import {
  digitsOnly,
  formatPkCnic,
  formatPkPhone,
  isValidPkCnic,
  isValidPkPhone,
  normalizePkPhone,
  PK_PHONE_HINT,
} from '../../lib/pk'
import { isWithinUploadLimit, uploadTooLargeMessage } from '../../lib/uploadLimits'
import Button from '../../components/ui/Button'
import Modal from '../../components/ui/Modal'
import Pagination from '../../components/ui/Pagination'
import ScrollSelect from '../../components/ui/ScrollSelect'
import { SkeletonCards } from '../../components/ui/Skeleton'
import '../pages.css'

const emptyForm = {
  name: '',
  father_name: '',
  email: '',
  phone: '',
  cnic: '',
  gender: '',
  date_of_birth: '',
  address: '',
  city: '',
  qualification: '',
  joined_on: '',
  monthly_salary: '',
  role_id: '',
  is_active: true,
}

const PER_PAGE = 12

const STATUS_TABS = [
  { id: 'active', label: 'Active' },
  { id: 'inactive', label: 'Inactive' },
]

/** Pakistan-friendly WhatsApp number → international digits without +. */
function whatsappNumber(phone) {
  let digits = digitsOnly(phone)
  if (!digits) return ''
  if (digits.startsWith('00')) digits = digits.slice(2)
  if (digits.startsWith('0') && digits.length === 11) digits = `92${digits.slice(1)}`
  if (digits.length === 10 && digits.startsWith('3')) digits = `92${digits}`
  return digits
}

function appLoginUrl() {
  if (typeof window === 'undefined') return ''
  return window.location.origin
}

function credentialsMessage(creds) {
  const loginUrl = appLoginUrl()
  if (creds.attendance_only) {
    return [
      'Attendance staff — Jadeed Rifah Rehab ERP',
      '',
      `Name: ${creds.name || '—'}`,
      `Attendance code: ${creds.attendance_code || '—'}`,
      '',
      'No app login. Show this code at the gate for daily check-in.',
    ].join('\n')
  }
  return [
    'Login credentials — Jadeed Rifah Rehab ERP',
    '',
    `Login link: ${loginUrl}`,
    `Email: ${creds.email || '—'}`,
    `Password: ${creds.temporary_password || '—'}`,
    `Attendance code: ${creds.attendance_code || '—'}`,
    '',
    'Open the login link, sign in, then use Install app / Add to Home screen if needed.',
    'Show attendance code at the gate for daily check-in.',
  ].join('\n')
}

function staffListBackTo(embedded, statusTab) {
  if (embedded) {
    return statusTab === 'inactive'
      ? '/app/management?staff_status=inactive'
      : '/app/management'
  }
  return statusTab === 'inactive' ? '/app/users?staff_status=inactive' : '/app/users'
}

export default function UsersPage({ embedded = false }) {
  const [searchParams, setSearchParams] = useSearchParams()
  const statusFromUrl = searchParams.get('staff_status') === 'inactive' ? 'inactive' : 'active'

  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [statusBusy, setStatusBusy] = useState(false)
  const [roles, setRoles] = useState([])
  const [users, setUsers] = useState([])
  const [meta, setMeta] = useState({
    current_page: 1,
    last_page: 1,
    total: 0,
    active_count: 0,
    inactive_count: 0,
    all_count: 0,
  })
  const [page, setPage] = useState(1)
  const [statusTab, setStatusTab] = useState(statusFromUrl)
  const [roleFilter, setRoleFilter] = useState('')
  const [search, setSearch] = useState('')
  const [debounced, setDebounced] = useState('')
  const [addOpen, setAddOpen] = useState(false)
  const [editUser, setEditUser] = useState(null)
  const [form, setForm] = useState(emptyForm)
  const [photoFile, setPhotoFile] = useState(null)
  const [credentials, setCredentials] = useState(null)
  const [endTarget, setEndTarget] = useState(null)
  const [endReason, setEndReason] = useState('')
  const [endCanteen, setEndCanteen] = useState(null)
  const [endCanteenLoading, setEndCanteenLoading] = useState(false)
  const [reactivateTarget, setReactivateTarget] = useState(null)

  async function openEndEmployment(user) {
    setEndReason('')
    setEndTarget(user)
    setEndCanteen(null)
    setEndCanteenLoading(true)
    try {
      const res = await api(`/users/${user.id}/canteen-clearance`)
      setEndCanteen(res.data || null)
    } catch (err) {
      toast.error(err.message || 'Failed to check canteen dues')
      setEndCanteen({ canteen_cleared: false, block_reason: err.message || 'Could not check dues' })
    } finally {
      setEndCanteenLoading(false)
    }
  }

  async function refreshEndCanteen() {
    if (!endTarget) return
    setEndCanteenLoading(true)
    try {
      const res = await api(`/users/${endTarget.id}/canteen-clearance`)
      setEndCanteen(res.data || null)
    } catch (err) {
      toast.error(err.message || 'Failed to refresh canteen dues')
    } finally {
      setEndCanteenLoading(false)
    }
  }

  async function notifyCanteenForStaff() {
    if (!endTarget) return
    setStatusBusy(true)
    try {
      const data = await api(`/users/${endTarget.id}/notify-canteen`, { method: 'POST' })
      toast.success(data.message || 'Canteen notified')
    } catch (err) {
      toast.error(err.message || 'Could not notify Canteen')
    } finally {
      setStatusBusy(false)
    }
  }

  useEffect(() => {
    setStatusTab(statusFromUrl)
  }, [statusFromUrl])

  function changeStatusTab(next) {
    setStatusTab(next)
    const params = new URLSearchParams(searchParams)
    if (next === 'inactive') params.set('staff_status', 'inactive')
    else params.delete('staff_status')
    if (embedded) params.delete('tab')
    setSearchParams(params, { replace: true })
  }

  function setField(key, value) {
    setForm((prev) => ({ ...prev, [key]: value }))
  }

  function buildStaffFormData(extra = {}) {
    const fd = new FormData()
    const textFields = [
      'name',
      'father_name',
      'email',
      'phone',
      'cnic',
      'gender',
      'date_of_birth',
      'address',
      'city',
      'qualification',
      'joined_on',
      'monthly_salary',
      'role_id',
    ]
    textFields.forEach((key) => {
      const value = form[key]
      if (key === 'monthly_salary') {
        const amount = value === '' || value == null ? '0' : String(value).trim()
        fd.append('monthly_salary', amount)
        return
      }
      if (value !== '' && value !== null && value !== undefined) {
        fd.append(key, String(value).trim ? String(value).trim() : String(value))
      }
    })
    Object.entries(extra).forEach(([key, value]) => {
      fd.append(key, value)
    })
    if (photoFile) fd.append('photo', photoFile)
    return fd
  }

  useEffect(() => {
    const t = setTimeout(() => setDebounced(search.trim()), 350)
    return () => clearTimeout(t)
  }, [search])

  useEffect(() => {
    setPage(1)
  }, [debounced, roleFilter, statusTab])

  async function load(nextPage = page) {
    setLoading(true)
    try {
      const params = new URLSearchParams({
        page: String(nextPage),
        per_page: String(PER_PAGE),
      })
      if (debounced) params.set('search', debounced)
      if (roleFilter) params.set('role', roleFilter)
      if (statusTab === 'active') params.set('is_active', '1')
      if (statusTab === 'inactive') params.set('is_active', '0')

      const [roleRes, userRes] = await Promise.all([
        api('/roles'),
        api(`/users?${params.toString()}`),
      ])
      setRoles(roleRes.data || [])
      setUsers(userRes.data || [])
      setMeta(
        userRes.meta || {
          current_page: 1,
          last_page: 1,
          total: 0,
          active_count: 0,
          inactive_count: 0,
          all_count: 0,
        },
      )
    } catch (err) {
      toast.error(err.message || 'Failed to load staff')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    load(page)
  }, [page, debounced, roleFilter, statusTab])

  const roleName = useMemo(() => {
    const map = {}
    roles.forEach((r) => {
      map[r.id] = r.name
    })
    return map
  }, [roles])

  function openAdd() {
    setForm(emptyForm)
    setPhotoFile(null)
    setAddOpen(true)
  }

  function openEdit(user) {
    setEditUser(user)
    setPhotoFile(null)
    setForm({
      name: user.name || '',
      father_name: user.father_name || '',
      email: user.email || '',
      phone: user.phone || '',
      cnic: user.cnic || '',
      gender: user.gender || '',
      date_of_birth: user.date_of_birth || '',
      address: user.address || '',
      city: user.city || '',
      qualification: user.qualification || '',
      joined_on: user.joined_at || '',
      monthly_salary:
        user.monthly_salary == null || user.monthly_salary === ''
          ? ''
          : String(Number(user.monthly_salary)),
      role_id: user.role?.id ? String(user.role.id) : '',
      is_active: Boolean(user.is_active),
    })
  }

  function tabCount(id) {
    if (id === 'inactive') return meta.inactive_count ?? 0
    return meta.active_count ?? 0
  }

  async function confirmEndEmployment() {
    if (!endTarget) return
    setStatusBusy(true)
    try {
      await api(`/users/${endTarget.id}/deactivate`, {
        method: 'POST',
        body: { reason: endReason.trim() || null },
      })
      toast.success('Staff deactivated')
      setEndTarget(null)
      setEndReason('')
      setEndCanteen(null)
      await load(page)
    } catch (err) {
      toast.error(err.message || 'Could not end employment')
      if (err?.data?.code === 'canteen_not_cleared' || /canteen/i.test(String(err.message || ''))) {
        await refreshEndCanteen()
      }
    } finally {
      setStatusBusy(false)
    }
  }

  async function confirmReactivate() {
    if (!reactivateTarget) return
    setStatusBusy(true)
    try {
      await api(`/users/${reactivateTarget.id}/reactivate`, { method: 'POST' })
      toast.success('Staff reactivated')
      setReactivateTarget(null)
      await load(page)
    } catch (err) {
      toast.error(err.message || 'Could not reactivate')
    } finally {
      setStatusBusy(false)
    }
  }

  async function handleCreate() {
    if (!form.name.trim() || !form.email.trim() || !form.phone.trim() || !form.role_id) {
      toast.error('Name, email, phone, and role are required')
      return
    }
    if (!isValidPkPhone(form.phone)) {
      toast.error(PK_PHONE_HINT)
      return
    }
    if (form.cnic.trim() && !isValidPkCnic(form.cnic)) {
      toast.error('Enter a valid CNIC (13 digits)')
      return
    }
    setSaving(true)
    try {
      const body = buildStaffFormData({ generate_password: '1' })
      const normalized = normalizePkPhone(form.phone)
      if (normalized) body.set('phone', normalized)
      const data = await api('/users', { method: 'POST', body })
      toast.success(`${data.data.name} created`)
      setAddOpen(false)
      setForm(emptyForm)
      setPhotoFile(null)
      setCredentials(data.credentials || null)
      setPage(1)
      await load(1)
    } catch (err) {
      toast.error(err.message || 'Failed to create staff')
    } finally {
      setSaving(false)
    }
  }

  async function handleUpdate() {
    if (!editUser) return
    if (!form.name.trim() || !form.email.trim() || !form.phone.trim() || !form.role_id) {
      toast.error('Name, email, phone, and role are required')
      return
    }
    if (!isValidPkPhone(form.phone)) {
      toast.error(PK_PHONE_HINT)
      return
    }
    if (form.cnic.trim() && !isValidPkCnic(form.cnic)) {
      toast.error('Enter a valid CNIC (13 digits)')
      return
    }
    setSaving(true)
    try {
      const body = buildStaffFormData()
      const normalized = normalizePkPhone(form.phone)
      if (normalized) body.set('phone', normalized)
      await api(`/users/${editUser.id}`, { method: 'POST', body })
      toast.success('Staff updated')
      setEditUser(null)
      setPhotoFile(null)
      await load(page)
    } catch (err) {
      toast.error(err.message || 'Update failed')
    } finally {
      setSaving(false)
    }
  }

  async function regeneratePassword(user) {
    try {
      const data = await api(`/users/${user.id}`, {
        method: 'PUT',
        body: { reset_password: true },
      })
      setCredentials({
        ...(data.credentials || {}),
        phone: data.credentials?.phone || user.phone || '',
        name: data.credentials?.name || user.name || '',
      })
      toast.success('New password generated')
    } catch (err) {
      toast.error(err.message || 'Regenerate failed')
    }
  }

  async function copyCreds() {
    if (!credentials) return
    try {
      await navigator.clipboard.writeText(credentialsMessage(credentials))
      toast.success('Copied')
    } catch {
      toast.error('Copy failed')
    }
  }

  function openWhatsApp() {
    if (!credentials) return
    const number = whatsappNumber(credentials.phone)
    if (!number) {
      toast.error('Add staff phone number first')
      return
    }
    const url = `https://wa.me/${number}?text=${encodeURIComponent(credentialsMessage(credentials))}`
    window.open(url, '_blank', 'noopener,noreferrer')
  }

  const staffFormFields = (
    <div className="form-grid">
      <div className="ui-field">
        <label htmlFor="staff_name">Full name</label>
        <input
          id="staff_name"
          className="ui-input"
          required
          value={form.name}
          onChange={(e) => setField('name', e.target.value)}
        />
      </div>
      <div className="ui-field">
        <label htmlFor="staff_father">Father name</label>
        <input
          id="staff_father"
          className="ui-input"
          value={form.father_name}
          onChange={(e) => setField('father_name', e.target.value)}
        />
      </div>
      <div className="ui-field">
        <label htmlFor="staff_email">Email</label>
        <input
          id="staff_email"
          type="email"
          className="ui-input"
          required
          value={form.email}
          onChange={(e) => setField('email', e.target.value)}
        />
      </div>
      <div className="ui-field">
        <label htmlFor="staff_phone">Phone</label>
        <input
          id="staff_phone"
          className="ui-input"
          required
          inputMode="tel"
          maxLength={13}
          placeholder="03… or +92…"
          value={form.phone}
          onChange={(e) => setField('phone', formatPkPhone(e.target.value))}
        />
      </div>
      <div className="ui-field">
        <label htmlFor="staff_cnic">CNIC</label>
        <input
          id="staff_cnic"
          className="ui-input"
          inputMode="numeric"
          maxLength={15}
          placeholder="xxxxx-xxxxxxx-x"
          value={form.cnic}
          onChange={(e) => setField('cnic', formatPkCnic(e.target.value))}
        />
      </div>
      <div className="ui-field">
        <label htmlFor="staff_gender">Gender</label>
        <select
          id="staff_gender"
          className="ui-select"
          value={form.gender}
          onChange={(e) => setField('gender', e.target.value)}
        >
          <option value="">Select</option>
          <option value="male">Male</option>
          <option value="female">Female</option>
          <option value="other">Other</option>
        </select>
      </div>
      <div className="ui-field">
        <label htmlFor="staff_dob">Date of birth</label>
        <input
          id="staff_dob"
          type="date"
          className="ui-input"
          value={form.date_of_birth}
          onChange={(e) => setField('date_of_birth', e.target.value)}
        />
      </div>
      <div className="ui-field">
        <label htmlFor="staff_joined">Joined on</label>
        <input
          id="staff_joined"
          type="date"
          className="ui-input"
          value={form.joined_on}
          onChange={(e) => setField('joined_on', e.target.value)}
        />
      </div>
      <div className="ui-field">
        <label htmlFor="staff_salary">Monthly salary (PKR)</label>
        <input
          id="staff_salary"
          type="number"
          min="0"
          step="1"
          className="ui-input"
          value={form.monthly_salary}
          onChange={(e) => setField('monthly_salary', e.target.value)}
          placeholder="Optional"
        />
      </div>
      <div className="ui-field">
        <label htmlFor="staff_role">Role</label>
        <select
          id="staff_role"
          className="ui-select"
          required
          value={form.role_id}
          onChange={(e) => setField('role_id', e.target.value)}
        >
          <option value="">Select</option>
          {roles.map((r) => (
            <option key={r.id} value={r.id}>
              {r.attendance_only ? `${r.name} (attendance)` : r.name}
            </option>
          ))}
        </select>
      </div>
      <div className="ui-field">
        <label htmlFor="staff_qualification">Qualification</label>
        <input
          id="staff_qualification"
          className="ui-input"
          value={form.qualification}
          onChange={(e) => setField('qualification', e.target.value)}
        />
      </div>
      <div className="ui-field">
        <label htmlFor="staff_city">City</label>
        <input
          id="staff_city"
          className="ui-input"
          value={form.city}
          onChange={(e) => setField('city', e.target.value)}
        />
      </div>
      <div className="ui-field full">
        <label htmlFor="staff_address">Address</label>
        <input
          id="staff_address"
          className="ui-input"
          value={form.address}
          onChange={(e) => setField('address', e.target.value)}
        />
      </div>
      <div className="ui-field">
        <label htmlFor="staff_photo">Photo</label>
        <input
          id="staff_photo"
          className="ui-input"
          type="file"
          accept="image/jpeg,image/png,image/webp"
          onChange={(e) => {
            const file = e.target.files?.[0] || null
            if (file && !isWithinUploadLimit(file)) {
              toast.error(uploadTooLargeMessage('Photo'))
              e.target.value = ''
              setPhotoFile(null)
              return
            }
            setPhotoFile(file)
          }}
        />
      </div>
    </div>
  )

  return (
    <div className={embedded ? 'embedded-page' : 'page'}>
      {embedded ? null : (
        <div className="page-header">
          <div>
            <p className="eyebrow">Admin</p>
            <h2>Staff & Users</h2>
          </div>
          <div className="page-actions">
            <Button type="button" onClick={openAdd}>Add staff</Button>
          </div>
        </div>
      )}

      <div className="mgmt-toolbar">
        <div className="filter-tabs" role="tablist" aria-label="Staff status">
          {STATUS_TABS.map((tab) => (
            <button
              key={tab.id}
              type="button"
              role="tab"
              aria-selected={statusTab === tab.id}
              className={`filter-tab ${statusTab === tab.id ? 'is-active' : ''}`}
              onClick={() => changeStatusTab(tab.id)}
            >
              {tab.label}
              <span className="filter-tab-count">{tabCount(tab.id)}</span>
            </button>
          ))}
        </div>
        <div className="mgmt-toolbar-actions">
          <div className="mgmt-role-filter">
            <ScrollSelect
              id="staff_role_filter"
              value={roleFilter}
              options={[
                { value: '', label: 'All roles' },
                ...roles.map((r) => ({ value: r.slug, label: r.name })),
              ]}
              onChange={(value) => setRoleFilter(value)}
              placeholder="All roles"
              searchable
              preferDown
            />
          </div>
          <input
            className="ui-input"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search staff"
            aria-label="Search staff"
          />
          {embedded ? (
            <Button type="button" onClick={openAdd}>Add staff</Button>
          ) : null}
        </div>
      </div>

      {loading ? (
        <SkeletonCards count={4} />
      ) : users.length === 0 ? (
        <p className="panel-copy">
          {statusTab === 'inactive' ? 'No inactive staff.' : 'No staff found.'}
        </p>
      ) : (
        <div className="entity-card-scroll">
          <div className="entity-card-grid" key={`staff-grid-${statusTab}-${page}-${users.length}`}>
          {users.map((u) => (
            <article key={u.id} className={`entity-card ${u.is_active ? '' : 'is-inactive'}`}>
              <div className="entity-card-top">
                <div>
                  <p className="entity-card-code">
                    {u.staff_code || '—'}
                    {u.attendance_code ? ` · PIN ${u.attendance_code}` : ''}
                  </p>
                  <h3>{u.name}</h3>
                </div>
                <span className={`badge ${u.is_active ? 'badge-success' : 'badge-muted'}`}>
                  {u.is_active ? 'Active' : 'Inactive'}
                </span>
              </div>
              <dl className="entity-card-meta">
                <div>
                  <dt>Role</dt>
                  <dd>{u.role?.name || roleName[u.role?.id] || '—'}</dd>
                </div>
                <div>
                  <dt>Experience</dt>
                  <dd>{u.experience_label || '—'}</dd>
                </div>
                <div>
                  <dt>Phone</dt>
                  <dd>{u.phone || '—'}</dd>
                </div>
                <div>
                  <dt>Salary</dt>
                  <dd>{Number(u.monthly_salary) > 0 ? formatPkrExact(u.monthly_salary) : '—'}</dd>
                </div>
                {!u.is_active && u.deactivated_at_label ? (
                  <div>
                    <dt>Deactivated</dt>
                    <dd>{u.deactivated_at_label}</dd>
                  </div>
                ) : null}
                {!u.is_active && u.deactivate_reason ? (
                  <div>
                    <dt>Reason</dt>
                    <dd>{u.deactivate_reason}</dd>
                  </div>
                ) : null}
              </dl>
              <div className="entity-card-actions">
                <Link
                  className="ui-btn ui-btn-secondary ui-btn-sm"
                  to={`/app/users/${u.id}`}
                  state={{ backTo: staffListBackTo(embedded, statusTab) }}
                >
                  Certificate
                </Link>
                <Button type="button" size="sm" variant="secondary" onClick={() => openEdit(u)}>
                  Edit
                </Button>
                {u.is_active ? (
                  <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    onClick={() => openEndEmployment(u)}
                  >
                    Deactivate
                  </Button>
                ) : (
                  <Button type="button" size="sm" onClick={() => setReactivateTarget(u)}>
                    Reactivate
                  </Button>
                )}
                {u.is_active && !u.attendance_only ? (
                  <Button type="button" size="sm" variant="ghost" onClick={() => regeneratePassword(u)}>
                    Regenerate
                  </Button>
                ) : null}
              </div>
            </article>
          ))}
          </div>
        </div>
      )}

      <Pagination
        page={meta.current_page}
        lastPage={meta.last_page}
        total={meta.total}
        perPage={PER_PAGE}
        itemLabel="staff"
        disabled={loading}
        onChange={setPage}
      />

      <Modal
        open={addOpen}
        title="Add staff"
        size="lg"
        confirmLabel={saving ? 'Creating…' : 'Create'}
        onClose={() => !saving && setAddOpen(false)}
        onConfirm={handleCreate}
      >
        {staffFormFields}
      </Modal>

      <Modal
        open={Boolean(editUser)}
        title="Edit staff"
        size="lg"
        confirmLabel={saving ? 'Saving…' : 'Save'}
        onClose={() => !saving && setEditUser(null)}
        onConfirm={handleUpdate}
      >
        {staffFormFields}
      </Modal>

      <Modal
        open={Boolean(endTarget)}
        title="Deactivate staff"
        size="sm"
        hideFooter
        onClose={() => {
          if (statusBusy) return
          setEndTarget(null)
          setEndCanteen(null)
          setEndReason('')
        }}
      >
        {endTarget ? (
          <div className="form-grid">
            <p className="panel-copy">
              Deactivate {endTarget.name}? Record and certificate stay available.
            </p>
            {endCanteenLoading ? (
              <p className="panel-copy">Checking canteen dues…</p>
            ) : endCanteen && !endCanteen.canteen_cleared ? (
              <p className="panel-copy discharge-fee-warn">
                {endCanteen.block_reason
                  || `Canteen due ${formatPkrExact(endCanteen.canteen_balance || 0)}. Clear before deactivate.`}
              </p>
            ) : null}
            <div className="ui-field">
              <label htmlFor="end_reason">Reason</label>
              <input
                id="end_reason"
                className="ui-input"
                value={endReason}
                onChange={(e) => setEndReason(e.target.value)}
                placeholder="Optional"
                maxLength={255}
              />
            </div>
            <div className="form-actions full">
              <Button
                type="button"
                variant="ghost"
                disabled={statusBusy}
                onClick={() => {
                  setEndTarget(null)
                  setEndCanteen(null)
                  setEndReason('')
                }}
              >
                Cancel
              </Button>
              {endCanteen && !endCanteen.canteen_cleared ? (
                <>
                  <Button type="button" disabled={statusBusy || endCanteenLoading} onClick={notifyCanteenForStaff}>
                    {statusBusy ? 'Sending…' : 'Notify Canteen'}
                  </Button>
                  <Button type="button" variant="secondary" disabled={statusBusy || endCanteenLoading} onClick={refreshEndCanteen}>
                    Refresh
                  </Button>
                </>
              ) : (
                <Button
                  type="button"
                  disabled={statusBusy || endCanteenLoading || (endCanteen && !endCanteen.canteen_cleared)}
                  onClick={confirmEndEmployment}
                >
                  {statusBusy ? 'Saving…' : 'Deactivate'}
                </Button>
              )}
            </div>
          </div>
        ) : null}
      </Modal>

      <Modal
        open={Boolean(reactivateTarget)}
        title="Reactivate staff"
        confirm
        size="sm"
        cancelLabel="Cancel"
        confirmLabel={statusBusy ? 'Reactivating…' : 'Reactivate'}
        onClose={() => !statusBusy && setReactivateTarget(null)}
        onConfirm={confirmReactivate}
      >
        {reactivateTarget ? (
          <p className="panel-copy">Reactivate {reactivateTarget.name}?</p>
        ) : null}
      </Modal>

      <Modal
        open={Boolean(credentials)}
        title={credentials?.attendance_only ? 'Attendance code' : 'Login credentials'}
        hideFooter
        onClose={() => setCredentials(null)}
      >
        {credentials ? (
          <div className="cred-block">
            <div className="cred-secret">
              {credentials.attendance_only ? (
                <>
                  <div>
                    <span>Name</span>
                    <strong>{credentials.name || '—'}</strong>
                  </div>
                  <div>
                    <span>Attendance code</span>
                    <strong className="cred-password">{credentials.attendance_code || '—'}</strong>
                  </div>
                </>
              ) : (
                <>
                  <div>
                    <span>Login link</span>
                    <strong>
                      <a href={appLoginUrl()} target="_blank" rel="noreferrer">
                        {appLoginUrl()}
                      </a>
                    </strong>
                  </div>
                  <div>
                    <span>Email</span>
                    <strong>{credentials.email || '—'}</strong>
                  </div>
                  <div>
                    <span>Password</span>
                    <strong className="cred-password">{credentials.temporary_password}</strong>
                  </div>
                  <div>
                    <span>Attendance code</span>
                    <strong className="cred-password">{credentials.attendance_code || '—'}</strong>
                  </div>
                </>
              )}
            </div>
            <div className="cred-actions">
              <Button type="button" variant="secondary" onClick={copyCreds}>
                <Copy size={16} />
                Copy
              </Button>
              <Button type="button" onClick={openWhatsApp}>
                <MessageCircle size={16} />
                WhatsApp
              </Button>
              <Button type="button" variant="ghost" onClick={() => setCredentials(null)}>
                Done
              </Button>
            </div>
          </div>
        ) : null}
      </Modal>
    </div>
  )
}
