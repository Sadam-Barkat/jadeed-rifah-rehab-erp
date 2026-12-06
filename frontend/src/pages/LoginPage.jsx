import { useState } from 'react'
import { Navigate, useNavigate } from 'react-router-dom'
import { Eye, EyeOff } from 'lucide-react'
import { toast } from 'sonner'
import { useAuth } from '../context/AuthContext'
import { homePathForUser } from '../lib/roleHomes'
import Button from '../components/ui/Button'
import Modal from '../components/ui/Modal'
import './pages.css'

export default function LoginPage() {
  const { isAuthenticated, login, booting, user } = useAuth()
  const navigate = useNavigate()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [loading, setLoading] = useState(false)
  const [lockMessage, setLockMessage] = useState('')

  if (booting) return null
  if (isAuthenticated) return <Navigate to={homePathForUser(user)} replace />

  async function handleSubmit(e) {
    e.preventDefault()
    setLoading(true)
    let lastErr = null
    try {
      // Shared hosting cold-start can fail once; retry briefly
      for (let attempt = 1; attempt <= 3; attempt += 1) {
        try {
          const loggedInUser = await login({ email, password })
          toast.success(`Welcome, ${loggedInUser.name}`)
          navigate(homePathForUser(loggedInUser), { replace: true })
          return
        } catch (err) {
          lastErr = err
          const msg = String(err?.message || '')
          const transient =
            !err?.status &&
            (msg.toLowerCase().includes('failed to fetch') ||
              msg.toLowerCase().includes('network') ||
              msg.toLowerCase().includes('load failed'))
          if (!transient || attempt === 3) break
          await new Promise((r) => setTimeout(r, 400 * attempt))
        }
      }
      if (lastErr?.status === 409) {
        setLockMessage(lastErr.message || 'Another staff member is currently logged in for this role.')
      } else {
        toast.error(lastErr?.message || 'Login failed')
      }
    } finally {
      setLoading(false)
    }
  }

  return (
    <div className="login-page">
      <div className="login-panel">
        <div className="login-brand">
          <img
            className="brand-logo large"
            src="/brand/jadeed-logo.png?v=7"
            alt="Jadeed Rifah Rehab & Care Center"
          />
          <div>
            <p className="eyebrow">Jadeed Rifah Rehab & Care Center</p>
            <h1>Smart Rehab Management ERP</h1>
          </div>
        </div>

        <form className="login-form" onSubmit={handleSubmit}>
          <div className="ui-field">
            <label htmlFor="email">Email</label>
            <input
              id="email"
              type="email"
              className="ui-input"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              autoComplete="username"
              required
            />
          </div>

          <div className="ui-field">
            <label htmlFor="password">Password</label>
            <div className="password-field">
              <input
                id="password"
                type={showPassword ? 'text' : 'password'}
                className="ui-input"
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                autoComplete="current-password"
                required
              />
              <button
                type="button"
                className="password-toggle"
                onClick={() => setShowPassword((v) => !v)}
                aria-label={showPassword ? 'Hide password' : 'Show password'}
              >
                {showPassword ? <EyeOff size={18} /> : <Eye size={18} />}
              </button>
            </div>
          </div>

          <Button type="submit" size="lg" className="login-submit" disabled={loading}>
            {loading ? 'Signing in...' : 'Sign in'}
          </Button>
        </form>
      </div>

      <Modal
        open={Boolean(lockMessage)}
        title="Already signed in"
        onClose={() => setLockMessage('')}
        cancelLabel="OK"
        size="sm"
      >
        <p>{lockMessage}</p>
      </Modal>
    </div>
  )
}
