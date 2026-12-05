import { useEffect, useState } from 'react'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import { api } from '../../lib/api'
import {
  ageFromDob,
  formatPkCnic,
  formatPkPhone,
  isValidPkCnic,
  isValidPkPhone,
  normalizePkPhone,
  PK_PHONE_HINT,
} from '../../lib/pk'
import { useAuth } from '../../context/AuthContext'
import Button from '../../components/ui/Button'
import ImageCaptureField from '../../components/ui/ImageCaptureField'
import Modal from '../../components/ui/Modal'
import '../pages.css'

const emptyForm = {
  first_name: '',
  last_name: '',
  father_name: '',
  cnic: '',
  gender: '',
  date_of_birth: '',
  age: '',
  phone: '',
  address: '',
  city: '',
  blood_group: '',
  marital_status: '',
  referral_source: '',
  plan_days: '30',
  action_mode: 'register',
  guardian_name: '',
  guardian_relation: '',
  guardian_phone: '',
  guardian_cnic: '',
  guardian_address: '',
}

export default function RegistrationPage({ embedded = false, backTo: backToProp }) {
  const navigate = useNavigate()
  const location = useLocation()
  const { user } = useAuth()
  const isAdmin = user?.role_slug === 'admin'
  const isReception = user?.role_slug === 'receptionist'
  const [form, setForm] = useState({ ...emptyForm, action_mode: 'register' })
  const [planOptions, setPlanOptions] = useState([])
  const [cnicFront, setCnicFront] = useState(null)
  const [cnicBack, setCnicBack] = useState(null)
  const [guardianCnicFront, setGuardianCnicFront] = useState(null)
  const [guardianCnicBack, setGuardianCnicBack] = useState(null)
  const [loading, setLoading] = useState(false)
  const [duplicates, setDuplicates] = useState([])
  const [dupMatched, setDupMatched] = useState([])
  const [dupMessage, setDupMessage] = useState('')
  const [dupOpen, setDupOpen] = useState(false)

  const backTo =
    backToProp ||
    location.state?.backTo ||
    (isReception
      ? '/app/reception?tab=pending'
      : isAdmin
        ? '/app/management?tab=patients&status=registered'
        : '/app/patients')

  useEffect(() => {
    let alive = true
    async function loadPlans() {
      try {
        const res = await api('/fee-packages?status=active')
        if (!alive) return
        const rows = res.data || []
        setPlanOptions(rows)
        if (rows.length && !rows.some((p) => String(p.program_days) === String(form.plan_days))) {
          setForm((prev) => ({ ...prev, plan_days: String(rows[0].program_days) }))
        }
      } catch {
        if (alive) setPlanOptions([])
      }
    }
    loadPlans()
    return () => {
      alive = false
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  function setField(key, value) {
    setForm((prev) => ({ ...prev, [key]: value }))
  }

  function onDobChange(value) {
    setForm((prev) => ({
      ...prev,
      date_of_birth: value,
      age: ageFromDob(value),
    }))
  }

  function buildFormData(force = false) {
    const fd = new FormData()
    fd.append('first_name', form.first_name)
    if (form.last_name) fd.append('last_name', form.last_name)
    if (form.father_name) fd.append('father_name', form.father_name)
    if (form.cnic) fd.append('cnic', form.cnic)
    if (form.gender) fd.append('gender', form.gender)
    if (form.date_of_birth) fd.append('date_of_birth', form.date_of_birth)
    if (form.age) fd.append('age', String(Number(form.age)))
    const phone = normalizePkPhone(form.phone)
    if (phone) fd.append('phone', phone)
    if (form.address) fd.append('address', form.address)
    if (form.city) fd.append('city', form.city)
    if (form.blood_group) fd.append('blood_group', form.blood_group)
    if (form.marital_status) fd.append('marital_status', form.marital_status)
    if (form.referral_source) fd.append('referral_source', form.referral_source)
    fd.append('plan_days', form.plan_days)
    fd.append('action_mode', 'register')
    if (force) fd.append('force', '1')
    if (cnicFront) fd.append('cnic_front', cnicFront)
    if (cnicBack) fd.append('cnic_back', cnicBack)
    if (form.guardian_name) {
      fd.append('guardian[name]', form.guardian_name)
      if (form.guardian_relation) fd.append('guardian[relation]', form.guardian_relation)
      const gPhone = normalizePkPhone(form.guardian_phone)
      if (gPhone) fd.append('guardian[phone]', gPhone)
      if (form.guardian_cnic) fd.append('guardian[cnic]', form.guardian_cnic)
      if (form.guardian_address) fd.append('guardian[address]', form.guardian_address)
      fd.append('guardian[is_emergency]', '1')
      if (guardianCnicFront) fd.append('guardian_cnic_front', guardianCnicFront)
      if (guardianCnicBack) fd.append('guardian_cnic_back', guardianCnicBack)
    }
    return fd
  }

  async function submit() {
    if (!isValidPkCnic(form.cnic)) {
      toast.error('Enter a valid CNIC (XXXXX-XXXXXXX-X)')
      return
    }
    if (!isValidPkPhone(form.phone)) {
      toast.error(PK_PHONE_HINT)
      return
    }
    if (!form.gender) {
      toast.error('Select gender')
      return
    }
    if (!form.marital_status) {
      toast.error('Select marital status')
      return
    }
    if (!form.city.trim()) {
      toast.error('Enter city')
      return
    }
    if (!form.address.trim()) {
      toast.error('Enter address')
      return
    }
    if (form.guardian_name.trim()) {
      if (!form.guardian_relation.trim()) {
        toast.error('Enter guardian relation')
        return
      }
      if (!isValidPkCnic(form.guardian_cnic)) {
        toast.error('Enter a valid guardian CNIC')
        return
      }
      if (!isValidPkPhone(form.guardian_phone)) {
        toast.error(`Guardian phone: ${PK_PHONE_HINT}`)
        return
      }
      if (!form.guardian_address.trim()) {
        toast.error('Enter guardian address')
        return
      }
      if (!guardianCnicFront || !guardianCnicBack) {
        toast.error('Guardian CNIC front and back images are required')
        return
      }
    }
    if (!cnicFront || !cnicBack) {
      toast.error('CNIC front and back images are required')
      return
    }
    setLoading(true)
    try {
      const data = await api('/patients', {
        method: 'POST',
        body: buildFormData(false),
      })
      toast.success(data.message || `Saved ${data.data.patient_code}`)
      setDupOpen(false)
      setForm({ ...emptyForm, action_mode: 'register' })
      setCnicFront(null)
      setCnicBack(null)
      setGuardianCnicFront(null)
      setGuardianCnicBack(null)
      navigate(isReception || embedded ? '/app/reception?tab=pending' : `/app/patients/${data.data.id}`, {
        state: { backTo },
        replace: true,
      })
    } catch (err) {
      if (err.status === 409 && err.data?.duplicates) {
        setDuplicates(err.data.duplicates)
        setDupMatched(err.data.matched_fields || [])
        setDupMessage(err.data.message || 'Duplicate found. Patient already exists.')
        setDupOpen(true)
      } else {
        toast.error(err.message || 'Registration failed')
      }
    } finally {
      setLoading(false)
    }
  }

  return (
    <div className={embedded ? 'embedded-page' : 'page'}>
      {embedded ? null : (
        <div className="page-header">
          <div>
            <p className="eyebrow">Patient Care</p>
            <h2>Patient Registration</h2>
          </div>
          <div className="page-actions">
            <Link className="ui-btn ui-btn-back ui-btn-md" to={backTo}>
              Back
            </Link>
          </div>
        </div>
      )}

      <form
        className="panel form-grid"
        onSubmit={(e) => {
          e.preventDefault()
          submit()
        }}
      >
        <div className="ui-field">
          <label htmlFor="plan_days">Plan</label>
          <select
            id="plan_days"
            className="ui-select"
            required
            value={form.plan_days}
            onChange={(e) => setField('plan_days', e.target.value)}
          >
            {planOptions.length === 0 ? (
              <option value="">No plans configured</option>
            ) : (
              planOptions.map((p) => (
                <option key={p.id} value={String(p.program_days)}>
                  {p.name} ({p.program_days} days)
                </option>
              ))
            )}
          </select>
        </div>

        <div className="ui-field">
          <label htmlFor="first_name">First name</label>
          <input
            id="first_name"
            className="ui-input"
            required
            value={form.first_name}
            onChange={(e) => setField('first_name', e.target.value)}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="last_name">Last name</label>
          <input
            id="last_name"
            className="ui-input"
            value={form.last_name}
            onChange={(e) => setField('last_name', e.target.value)}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="father_name">Father name</label>
          <input
            id="father_name"
            className="ui-input"
            value={form.father_name}
            onChange={(e) => setField('father_name', e.target.value)}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="cnic">CNIC number</label>
          <input
            id="cnic"
            className="ui-input"
            inputMode="numeric"
            autoComplete="off"
            placeholder="XXXXX-XXXXXXX-X"
            maxLength={15}
            required
            value={form.cnic}
            onChange={(e) => setField('cnic', formatPkCnic(e.target.value))}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="phone">Phone</label>
          <input
            id="phone"
            className="ui-input"
            inputMode="tel"
            autoComplete="tel"
            placeholder="03… or +92…"
            maxLength={13}
            required
            value={form.phone}
            onChange={(e) => setField('phone', formatPkPhone(e.target.value))}
          />
        </div>
        <div className="cnic-pair">
          <ImageCaptureField
            id="cnic_front"
            label="CNIC front"
            value={cnicFront}
            required
            filenamePrefix="cnic-front"
            onChange={setCnicFront}
          />
          <ImageCaptureField
            id="cnic_back"
            label="CNIC back"
            value={cnicBack}
            required
            filenamePrefix="cnic-back"
            onChange={setCnicBack}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="gender">Gender</label>
          <select
            id="gender"
            className="ui-select"
            required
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
          <label htmlFor="marital_status">Marital status</label>
          <select
            id="marital_status"
            className="ui-select"
            required
            value={form.marital_status}
            onChange={(e) => setField('marital_status', e.target.value)}
          >
            <option value="">Select</option>
            <option value="single">Single</option>
            <option value="married">Married</option>
            <option value="divorced">Divorced</option>
            <option value="widowed">Widowed</option>
          </select>
        </div>
        <div className="ui-field">
          <label htmlFor="blood_group">Blood group</label>
          <select
            id="blood_group"
            className="ui-select"
            value={form.blood_group}
            onChange={(e) => setField('blood_group', e.target.value)}
          >
            <option value="">Unknown</option>
            <option value="A+">A+</option>
            <option value="A-">A-</option>
            <option value="B+">B+</option>
            <option value="B-">B-</option>
            <option value="AB+">AB+</option>
            <option value="AB-">AB-</option>
            <option value="O+">O+</option>
            <option value="O-">O-</option>
          </select>
        </div>
        <div className="ui-field">
          <label htmlFor="date_of_birth">Date of birth</label>
          <input
            id="date_of_birth"
            type="date"
            className="ui-input"
            max={new Date().toISOString().slice(0, 10)}
            value={form.date_of_birth}
            onChange={(e) => onDobChange(e.target.value)}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="age">Age</label>
          <input
            id="age"
            type="number"
            min="0"
            className="ui-input"
            value={form.age}
            readOnly={!!form.date_of_birth}
            onChange={(e) => setField('age', e.target.value)}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="city">City</label>
          <input
            id="city"
            className="ui-input"
            required
            value={form.city}
            onChange={(e) => setField('city', e.target.value)}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="referral_source">Referral source</label>
          <select
            id="referral_source"
            className="ui-select"
            value={form.referral_source}
            onChange={(e) => setField('referral_source', e.target.value)}
          >
            <option value="">Select</option>
            <option value="Self">Self</option>
            <option value="Family / Friend">Family / Friend</option>
            <option value="Doctor">Doctor</option>
            <option value="Hospital">Hospital</option>
            <option value="Clinic">Clinic</option>
            <option value="Social media">Social media</option>
            <option value="Website">Website</option>
            <option value="Advertisement">Advertisement</option>
            <option value="Previous patient">Previous patient</option>
            <option value="NGO / Welfare">NGO / Welfare</option>
            <option value="Police / Court">Police / Court</option>
            <option value="Other">Other</option>
          </select>
        </div>
        <div className="ui-field full">
          <label htmlFor="address">Address</label>
          <input
            id="address"
            className="ui-input"
            required
            value={form.address}
            onChange={(e) => setField('address', e.target.value)}
          />
        </div>

        <h3 className="form-section full">Guardian / emergency contact</h3>
        <div className="ui-field">
          <label htmlFor="guardian_name">Guardian name</label>
          <input
            id="guardian_name"
            className="ui-input"
            value={form.guardian_name}
            onChange={(e) => setField('guardian_name', e.target.value)}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="guardian_relation">Relation</label>
          <input
            id="guardian_relation"
            className="ui-input"
            value={form.guardian_relation}
            onChange={(e) => setField('guardian_relation', e.target.value)}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="guardian_cnic">Guardian CNIC</label>
          <input
            id="guardian_cnic"
            className="ui-input"
            inputMode="numeric"
            placeholder="XXXXX-XXXXXXX-X"
            maxLength={15}
            value={form.guardian_cnic}
            onChange={(e) => setField('guardian_cnic', formatPkCnic(e.target.value))}
          />
        </div>
        <div className="ui-field">
          <label htmlFor="guardian_phone">Guardian phone</label>
          <input
            id="guardian_phone"
            className="ui-input"
            inputMode="tel"
            placeholder="03… or +92…"
            maxLength={13}
            value={form.guardian_phone}
            onChange={(e) => setField('guardian_phone', formatPkPhone(e.target.value))}
          />
        </div>
        <div className="ui-field full">
          <label htmlFor="guardian_address">Guardian address</label>
          <input
            id="guardian_address"
            className="ui-input"
            value={form.guardian_address}
            onChange={(e) => setField('guardian_address', e.target.value)}
          />
        </div>
        <div className="cnic-pair">
          <ImageCaptureField
            id="guardian_cnic_front"
            label="Guardian CNIC front"
            value={guardianCnicFront}
            required={!!form.guardian_name.trim()}
            filenamePrefix="guardian-cnic-front"
            onChange={setGuardianCnicFront}
          />
          <ImageCaptureField
            id="guardian_cnic_back"
            label="Guardian CNIC back"
            value={guardianCnicBack}
            required={!!form.guardian_name.trim()}
            filenamePrefix="guardian-cnic-back"
            onChange={setGuardianCnicBack}
          />
        </div>

        <div className="form-actions full">
          <Button type="submit" disabled={loading}>
            {loading ? 'Saving...' : 'Submit request'}
          </Button>
        </div>
      </form>

      <Modal open={dupOpen} title="Duplicate found" onClose={() => setDupOpen(false)} size="sm">
        <div className="dup-alert">
          <p className="dup-alert-msg">
            {dupMatched.length
              ? `Duplicate ${dupMatched.join(' & ')} — patient already exists.`
              : dupMessage || 'Patient already exists.'}
          </p>
          {duplicates.map((d) => {
            const matched = Array.isArray(d.matched) && d.matched.length ? d.matched : dupMatched
            const bits = []
            if (matched.includes('CNIC')) bits.push(`CNIC ${d.cnic || '—'}`)
            if (matched.includes('Phone')) bits.push(`Phone ${d.phone || '—'}`)
            if (matched.includes('Email')) bits.push(`Email ${d.email || '—'}`)
            return (
              <p key={d.id} className="dup-alert-row">
                <strong>
                  {d.patient_code} · {d.full_name}
                </strong>
                {bits.length ? <span>{bits.join(' · ')}</span> : null}
              </p>
            )
          })}
        </div>
      </Modal>
    </div>
  )
}
