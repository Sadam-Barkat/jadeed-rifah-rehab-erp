function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
}

function buildPrintStyles() {
  return `
    /* Zero @page margin so browser header/footer URL strip has no reserved band */
    @page {
      size: A4 portrait;
      margin: 0;
    }
    * { box-sizing: border-box; }
    html, body {
      margin: 0;
      padding: 0;
      background: #fff;
      color: #12263f;
      font-family: "DM Sans", system-ui, sans-serif;
      -webkit-print-color-adjust: exact;
      print-color-adjust: exact;
    }
    .sheet {
      width: 100%;
      max-width: 186mm;
      margin: 0 auto;
      padding: 12mm;
    }
    .head {
      display: flex;
      align-items: center;
      gap: 12px;
      padding-bottom: 8px;
      border-bottom: 1.5px solid #12263f;
      margin-bottom: 10px;
    }
    .head img {
      width: 42px;
      height: 42px;
      object-fit: contain;
      flex-shrink: 0;
    }
    .head-text { min-width: 0; flex: 1; }
    .org {
      margin: 0;
      font-size: 10px;
      font-weight: 700;
      letter-spacing: 0.04em;
      text-transform: uppercase;
      color: #12263f;
    }
    .tagline {
      margin: 2px 0 0;
      font-size: 9px;
      color: #5b6b7c;
    }
    .title {
      margin: 0 0 4px;
      font-size: 14px;
      font-weight: 700;
      color: #12263f;
      line-height: 1.25;
    }
    .meta {
      margin: 0 0 10px;
      font-size: 9px;
      color: #5b6b7c;
    }
    table {
      width: 100%;
      border-collapse: collapse;
      table-layout: auto;
      font-size: 9.5px;
      line-height: 1.35;
    }
    th, td {
      border: 1px solid #c5ced8;
      padding: 5px 6px;
      text-align: left;
      vertical-align: top;
      word-break: break-word;
    }
    th {
      background: #f4f6f9;
      font-weight: 700;
      color: #12263f;
    }
    .foot {
      margin-top: 10px;
      padding-top: 6px;
      border-top: 1px solid #d9e1ec;
      font-size: 8px;
      color: #5b6b7c;
      display: flex;
      justify-content: space-between;
      gap: 8px;
    }
    .foot span { white-space: nowrap; }
  `
}

/**
 * Opens a real print window (about:blank) so Chrome does not stamp the app route
 * (e.g. /app/admin/visitors) into the print header/footer.
 */
export function printHtmlDocument(html) {
  const win = window.open('', '_blank', 'width=1024,height=768')
  if (!win) {
    // Popup blocked — browser must allow popups for printer dialog.
    return false
  }

  win.document.open()
  win.document.write(html)
  win.document.close()

  const finish = () => {
    try {
      win.close()
    } catch {
      /* ignore */
    }
  }

  const runPrint = () => {
    try {
      win.focus()
      const onAfter = () => {
        win.removeEventListener('afterprint', onAfter)
        finish()
      }
      win.addEventListener('afterprint', onAfter)
      win.print()
      // Keep window open while user picks a real printer — do not close early
      setTimeout(finish, 120000)
    } catch {
      finish()
    }
  }

  const logo = win.document.querySelector('img')
  if (logo && !logo.complete) {
    logo.onload = () => setTimeout(runPrint, 60)
    logo.onerror = () => setTimeout(runPrint, 60)
    setTimeout(runPrint, 1200)
  } else {
    setTimeout(runPrint, 120)
  }

  return true
}

/**
 * Shared A4 table print — matches dashboard/pharmacy letterhead style.
 */
export function printStockRequestSlip(request) {
  const logoUrl = `${window.location.origin}/brand/jadeed-logo.png?v=7`
  const code = escapeHtml(request?.request_code || 'Request')
  const dept = escapeHtml(request?.department_label || request?.department || '')
  const by = escapeHtml(request?.requested_by_name || '')
  const total = Number(request?.estimated_total || 0).toLocaleString('en-PK', { maximumFractionDigits: 0 })
  const items = Array.isArray(request?.items) ? request.items : []
  const rows = items.map((item, index) => [
    String(index + 1),
    item.name || '—',
    item.category || '—',
    `${item.quantity ?? ''} ${item.unit || ''}`.trim(),
    Number(item.unit_price || 0).toLocaleString('en-PK', { maximumFractionDigits: 2 }),
    Number(item.line_total || 0).toLocaleString('en-PK', { maximumFractionDigits: 0 }),
  ])
  const head = ['#', 'Item', 'Category', 'Qty', 'Unit price', 'Line total']
    .map((col) => `<th>${escapeHtml(col)}</th>`)
    .join('')
  const body = rows
    .map((row) => `<tr>${row.map((cell) => `<td>${escapeHtml(cell)}</td>`).join('')}</tr>`)
    .join('')

  const html = `<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>${code}</title>
  <style>
    ${buildPrintStyles()}
    .sign-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 24px;
      margin-top: 28px;
    }
    .sign-box {
      border-top: 1px solid #12263f;
      padding-top: 8px;
      min-height: 56px;
      font-size: 10px;
    }
    .totals {
      margin-top: 12px;
      text-align: right;
      font-size: 12px;
      font-weight: 700;
    }
  </style>
</head>
<body>
  <div class="sheet">
    <header class="head">
      <img src="${logoUrl}" alt="" />
      <div class="head-text">
        <p class="org">Jadeed Rifah Rehab &amp; Care Center</p>
        <p class="tagline">Stock purchase request</p>
      </div>
    </header>
    <h1 class="title">${code}</h1>
    <p class="meta">${dept} · Requested by ${by || '—'} · Print for admin signature</p>
    <table>
      <thead><tr>${head}</tr></thead>
      <tbody>${body || '<tr><td colspan="6">No items</td></tr>'}</tbody>
    </table>
    <p class="totals">Estimated total: PKR ${escapeHtml(total)}</p>
    <div class="sign-grid">
      <div class="sign-box">Prepared by / Staff signature</div>
      <div class="sign-box">Admin signed &amp; paid · Signature / stamp</div>
    </div>
  </div>
</body>
</html>`

  return printHtmlDocument(html)
}

export function printReportTable({ title, columns = [], rows = [] }) {
  const logoUrl = `${window.location.origin}/brand/jadeed-logo.png?v=7`
  const safeTitle = escapeHtml(title || 'Report')
  const head = columns.map((col) => `<th>${escapeHtml(col)}</th>`).join('')
  const body = rows
    .map((row) => `<tr>${row.map((cell) => `<td>${escapeHtml(cell)}</td>`).join('')}</tr>`)
    .join('')
  const colSpan = Math.max(columns.length, 1)
  const count = rows.length

  const html = `<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>Jadeed Rifah Rehab &amp; Care Center</title>
  <style>${buildPrintStyles()}</style>
</head>
<body>
  <div class="sheet">
    <header class="head">
      <img src="${logoUrl}" alt="" />
      <div class="head-text">
        <p class="org">Jadeed Rifah Rehab &amp; Care Center</p>
        <p class="tagline">Smart Rehab Management ERP</p>
      </div>
    </header>
    <h1 class="title">${safeTitle}</h1>
    <p class="meta">${count} row(s)</p>
    <table>
      <thead><tr>${head}</tr></thead>
      <tbody>${body || `<tr><td colspan="${colSpan}">No rows</td></tr>`}</tbody>
    </table>
    <footer class="foot">
      <span>For official use only</span>
      <span>Jadeed Rifah Rehab ERP</span>
    </footer>
  </div>
</body>
</html>`

  printHtmlDocument(html)
}

/**
 * Print a dashboard / stock sheet without using window.print() on the app route.
 */
export function printPageSheet({ title, rangeLabel = '', bodyHtml = '' }) {
  const logoUrl = `${window.location.origin}/brand/jadeed-logo.png?v=7`
  const safeTitle = escapeHtml(title || 'Report')
  const safeRange = escapeHtml(rangeLabel || '')
  const html = `<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>Jadeed Rifah Rehab &amp; Care Center</title>
  <style>
    ${buildPrintStyles()}
    .stat-grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 8px;
      margin-bottom: 12px;
    }
    .stat-card {
      border: 1px solid #d9e1ec;
      border-radius: 8px;
      padding: 8px 10px;
      background: #fff;
    }
    .stat-card p { margin: 0; font-size: 9px; color: #5b6b7c; }
    .stat-card strong { display: block; margin: 4px 0 2px; font-size: 14px; color: #12263f; }
    .stat-card span, .stat-card em { font-size: 8px; color: #5b6b7c; }
    .panel { margin-top: 10px; }
    .panel-head { display: flex; justify-content: space-between; gap: 8px; margin-bottom: 6px; }
    .panel-head h3 { margin: 0; font-size: 12px; }
    .panel-meta, .panel-copy { font-size: 9px; color: #5b6b7c; }
    .present-gallery-grid {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 8px;
    }
    .present-gallery-card {
      border: 1px solid #d9e1ec;
      border-radius: 8px;
      padding: 6px;
      font-size: 8px;
    }
    .present-gallery-photo,
    .present-gallery-photo-wrap img {
      width: 100%;
      height: 72px;
      object-fit: cover;
      border-radius: 4px;
    }
    .present-gallery-photo.is-empty {
      display: flex;
      align-items: center;
      justify-content: center;
      background: #f4f6f9;
      color: #5b6b7c;
    }
    .present-gallery-body { display: flex; flex-direction: column; gap: 2px; margin-top: 4px; }
    .chart-grid, .role-home-links, .no-print { display: none !important; }
  </style>
</head>
<body>
  <div class="sheet">
    <header class="head">
      <img src="${logoUrl}" alt="" />
      <div class="head-text">
        <p class="org">Jadeed Rifah Rehab &amp; Care Center</p>
        <p class="tagline">Smart Rehab Management ERP</p>
      </div>
    </header>
    <h1 class="title">${safeTitle}</h1>
    ${safeRange ? `<p class="meta">${safeRange}</p>` : ''}
    ${bodyHtml}
  </div>
</body>
</html>`

  printHtmlDocument(html)
}

/**
 * Standard fee / installment invoice for patient or guardian (A4 printer).
 * One sheet lists all installments (or a single line when only one invoice).
 */
export function printFeeInvoice({
  facilityName = 'Jadeed Rifah Rehab & Care Center',
  patient = {},
  packageName = '',
  invoices = [],
  notes = '',
} = {}) {
  const logoUrl = `${window.location.origin}/brand/jadeed-logo.png?v=7`
  const org = escapeHtml(facilityName || 'Jadeed Rifah Rehab & Care Center')
  const issued = new Date().toLocaleString('en-PK', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
  })
  const lines = (Array.isArray(invoices) ? invoices : []).map((inv, idx) => {
    const no = inv.installment_no || idx + 1
    const total = Number(inv.total_amount ?? inv.amount ?? 0)
    const paid = Number(inv.paid_amount || 0)
    const balance = Number(inv.balance ?? Math.max(0, total - paid))
    const status =
      inv.collection_status_label ||
      (balance <= 0 || inv.status === 'paid' ? 'Paid' : 'Due')
    return {
      label: invoices.length > 1 ? `Installment ${no}` : 'Fee',
      code: inv.invoice_code || '—',
      due: inv.due_date || '—',
      total,
      paid,
      balance,
      status,
    }
  })

  const sumTotal = lines.reduce((s, r) => s + r.total, 0)
  const sumPaid = lines.reduce((s, r) => s + r.paid, 0)
  const sumBalance = lines.reduce((s, r) => s + r.balance, 0)
  const money = (n) =>
    `PKR ${Number(n || 0).toLocaleString('en-PK', {
      minimumFractionDigits: 0,
      maximumFractionDigits: 2,
    })}`

  const bodyRows = lines
    .map(
      (r) => `<tr>
      <td>${escapeHtml(r.label)}</td>
      <td>${escapeHtml(r.code)}</td>
      <td>${escapeHtml(r.due)}</td>
      <td>${escapeHtml(money(r.total))}</td>
      <td>${escapeHtml(money(r.paid))}</td>
      <td>${escapeHtml(money(r.balance))}</td>
      <td>${escapeHtml(r.status)}</td>
    </tr>`,
    )
    .join('')

  const html = `<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>${org} — Invoice</title>
  <style>
    ${buildPrintStyles()}
    .invoice-box {
      border: 1px solid #c5ced8;
      border-radius: 8px;
      padding: 10px 12px;
      margin-bottom: 12px;
      font-size: 10px;
    }
    .invoice-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 6px 16px;
    }
    .invoice-grid div span {
      display: block;
      font-size: 8px;
      color: #5b6b7c;
      text-transform: uppercase;
      letter-spacing: 0.03em;
    }
    .invoice-grid div strong {
      font-size: 11px;
      color: #12263f;
    }
    .totals {
      margin-top: 10px;
      width: 100%;
      max-width: 280px;
      margin-left: auto;
      font-size: 10px;
    }
    .totals td { border: none; padding: 3px 0; }
    .totals tr:last-child td {
      font-weight: 700;
      font-size: 12px;
      padding-top: 6px;
      border-top: 1px solid #c5ced8;
    }
    .note {
      margin-top: 12px;
      font-size: 9px;
      color: #5b6b7c;
    }
  </style>
</head>
<body>
  <div class="sheet">
    <header class="head">
      <img src="${logoUrl}" alt="" />
      <div class="head-text">
        <p class="org">${org}</p>
        <p class="tagline">Fee invoice</p>
      </div>
    </header>
    <h1 class="title">Payment invoice</h1>
    <p class="meta">Issued ${escapeHtml(issued)}</p>

    <div class="invoice-box">
      <div class="invoice-grid">
        <div>
          <span>Patient</span>
          <strong>${escapeHtml(patient.full_name || '—')}</strong>
        </div>
        <div>
          <span>Patient code</span>
          <strong>${escapeHtml(patient.patient_code || '—')}</strong>
        </div>
        <div>
          <span>Package</span>
          <strong>${escapeHtml(packageName || '—')}</strong>
        </div>
        <div>
          <span>Phone</span>
          <strong>${escapeHtml(patient.phone || '—')}</strong>
        </div>
      </div>
    </div>

    <table>
      <thead>
        <tr>
          <th>Item</th>
          <th>Invoice</th>
          <th>Due date</th>
          <th>Amount</th>
          <th>Paid</th>
          <th>Balance</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        ${bodyRows || '<tr><td colspan="7">No invoice lines</td></tr>'}
      </tbody>
    </table>

    <table class="totals">
      <tr><td>Total</td><td style="text-align:right">${escapeHtml(money(sumTotal))}</td></tr>
      <tr><td>Paid</td><td style="text-align:right">${escapeHtml(money(sumPaid))}</td></tr>
      <tr><td>Amount due</td><td style="text-align:right">${escapeHtml(money(sumBalance))}</td></tr>
    </table>

    ${
      notes
        ? `<p class="note">${escapeHtml(notes)}</p>`
        : '<p class="note">Please keep this invoice for payment at the facility.</p>'
    }

    <footer class="foot">
      <span>${org}</span>
      <span>Official fee invoice</span>
    </footer>
  </div>
</body>
</html>`

  return printHtmlDocument(html)
}

function monthlyReportFileName(report = {}, ext = 'pdf') {
  const y = report.year || new Date().getFullYear()
  const m = String(report.month || new Date().getMonth() + 1).padStart(2, '0')
  return `Jadeed-Rifah-Monthly-Report-${y}-${m}.${ext}`
}

/** Build standalone HTML for monthly report (print or download). */
export function buildMonthlyReportHtml(report = {}, logoUrl = '') {
  const resolvedLogo =
    logoUrl || `${typeof window !== 'undefined' ? window.location.origin : ''}/brand/jadeed-logo.png?v=7`
  const title = escapeHtml(report.title || 'Monthly Report')
  const period = escapeHtml(report.period_label || '')
  const role = escapeHtml(report.role_label || '')
  const generatedBy = escapeHtml(report.generated_by || '')
  const generatedAt = report.generated_at
    ? escapeHtml(
        new Date(String(report.generated_at).replace(' ', 'T')).toLocaleString('en-PK', {
          day: 'numeric',
          month: 'short',
          year: 'numeric',
          hour: 'numeric',
          minute: '2-digit',
        })
      )
    : ''

  const blocks = Array.isArray(report.blocks) ? report.blocks : []
  const summary = Array.isArray(report.summary) ? report.summary : []
  const sections = Array.isArray(report.sections) ? report.sections : []

  const blocksHtml = blocks
    .map((block) => {
      const kpis = Array.isArray(block.kpis) ? block.kpis : []
      const lines = Array.isArray(block.lines) ? block.lines : []
      const kpiHtml = kpis.length
        ? `<table class="kpi-table"><tr>${kpis
            .map(
              (k) => `<td class="kpi-cell">
            <p>${escapeHtml(k.label || '')}</p>
            <strong>${escapeHtml(k.value ?? '—')}</strong>
          </td>`
            )
            .join('')}</tr></table>`
        : ''
      const linesHtml = lines.length
        ? `<table class="meta-table">
            <tbody>${lines
              .map(
                (line) => `<tr>
              <td>${escapeHtml(line.label || '')}</td>
              <td class="meta-value">${escapeHtml(line.value ?? '—')}</td>
            </tr>`
              )
              .join('')}</tbody>
          </table>`
        : ''
      return `<section class="block">
        <h2>${escapeHtml(block.title || 'SECTION')}</h2>
        ${kpiHtml}
        ${linesHtml}
      </section>`
    })
    .join('')

  const summaryHtml =
    !blocksHtml && summary.length
      ? `<table class="meta-table"><tbody>${summary
          .map(
            (item) => `<tr>
        <td>${escapeHtml(item.label || '')}</td>
        <td class="meta-value">${escapeHtml(item.value ?? '—')}</td>
      </tr>`
          )
          .join('')}</tbody></table>`
      : ''

  const sectionsHtml = sections
    .map((section) => {
      const cols = Array.isArray(section.columns) ? section.columns : []
      const rows = Array.isArray(section.rows) ? section.rows : []
      const head = cols.map((c) => `<th>${escapeHtml(c)}</th>`).join('')
      const body = rows.length
        ? rows
            .map(
              (row) =>
                `<tr>${(Array.isArray(row) ? row : [])
                  .map((cell) => `<td>${escapeHtml(cell)}</td>`)
                  .join('')}</tr>`
            )
            .join('')
        : `<tr><td colspan="${Math.max(cols.length, 1)}">No records this month</td></tr>`
      return `<section class="block detail-block">
      <h2>${escapeHtml(section.title || 'Detail')}</h2>
      <table>
        <thead><tr>${head}</tr></thead>
        <tbody>${body}</tbody>
      </table>
    </section>`
    })
    .join('')

  return `<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>${title} — ${period}</title>
  <style>
    ${buildPrintStyles()}
    .period-banner {
      margin: 0 0 12px;
      padding: 8px 10px;
      background: #f4f6f9;
      border: 1px solid #d0d8e4;
      border-radius: 6px;
    }
    .period-banner h1 {
      margin: 0 0 2px;
      font-size: 16px;
      font-weight: 700;
      color: #12263f;
    }
    .period-banner p {
      margin: 0;
      font-size: 9px;
      color: #5b6b7c;
    }
    .kpi-table {
      width: 100%;
      border-collapse: collapse;
      table-layout: fixed;
      margin: 0 0 8px;
    }
    .kpi-table td.kpi-cell {
      border: 1px solid #c5ced8;
      padding: 8px 10px;
      vertical-align: top;
      background: #fff;
      width: 33.33%;
    }
    .kpi-cell p {
      margin: 0;
      font-size: 8px;
      font-weight: 700;
      letter-spacing: 0.04em;
      text-transform: uppercase;
      color: #5b6b7c;
    }
    .kpi-cell strong {
      display: block;
      margin-top: 4px;
      font-size: 13px;
      color: #12263f;
      word-break: break-word;
    }
    .meta-table {
      width: 100%;
      border-collapse: collapse;
      table-layout: fixed;
      margin: 0 0 4px;
      font-size: 9.5px;
    }
    .meta-table td {
      border: 1px solid #c5ced8;
      padding: 5px 6px;
      vertical-align: top;
      color: #12263f;
    }
    .meta-table td:first-child {
      width: 58%;
      color: #5b6b7c;
    }
    .meta-table td.meta-value {
      width: 42%;
      text-align: right;
      font-weight: 600;
      color: #12263f;
    }
    .block {
      margin-top: 12px;
      padding-top: 4px;
      page-break-inside: avoid;
    }
    .block h2 {
      margin: 0 0 8px;
      font-size: 11px;
      font-weight: 800;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      color: #12263f;
      border-bottom: 1.5px solid #12263f;
      padding-bottom: 4px;
    }
    .detail-block { page-break-before: auto; }
    .sign-row {
      width: 100%;
      border-collapse: collapse;
      margin-top: 28px;
      page-break-inside: avoid;
    }
    .sign-row td {
      width: 50%;
      border: none;
      border-top: 1px solid #12263f;
      padding-top: 6px;
      padding-right: 16px;
      font-size: 9px;
      color: #5b6b7c;
      vertical-align: top;
    }
    .sign-row td:last-child { padding-right: 0; padding-left: 16px; }
    .sign-row strong { display: block; color: #12263f; font-size: 10px; margin-bottom: 2px; }
  </style>
</head>
<body>
  <div class="sheet">
    <header class="head">
      <img src="${resolvedLogo}" alt="" />
      <div class="head-text">
        <p class="org">Jadeed Rifah Rehab &amp; Care Center</p>
        <p class="tagline">Smart Rehab Management ERP</p>
      </div>
    </header>
    <div class="period-banner">
      <h1>${title}</h1>
      <p>
        ${period}
        ${role ? ` · ${role}` : ''}
        ${generatedBy ? ` · Prepared by ${generatedBy}` : ''}
        ${generatedAt ? ` · Generated ${generatedAt}` : ''}
      </p>
    </div>
    ${blocksHtml || summaryHtml}
    ${sectionsHtml}
    <table class="sign-row">
      <tr>
        <td>
          <strong>Prepared by</strong>
          Signature / stamp
        </td>
        <td>
          <strong>Verified by</strong>
          Signature / stamp
        </td>
      </tr>
    </table>
    <footer class="foot">
      <span>Official monthly report · For facility records</span>
      <span>Jadeed Rifah Rehab ERP</span>
    </footer>
  </div>
</body>
</html>`
}

async function resolveLogoDataUrl() {
  const fallback = `${window.location.origin}/brand/jadeed-logo.png?v=7`
  try {
    const res = await fetch(fallback)
    if (!res.ok) return fallback
    const blob = await res.blob()
    return await new Promise((resolve) => {
      const reader = new FileReader()
      reader.onload = () => resolve(String(reader.result || fallback))
      reader.onerror = () => resolve(fallback)
      reader.readAsDataURL(blob)
    })
  } catch {
    return fallback
  }
}

/** Open printer dialog for the monthly report. */
export function printMonthlyReport(report = {}) {
  const html = buildMonthlyReportHtml(report)
  return printHtmlDocument(html)
}

/** Direct PDF download via jsPDF (no html2canvas — avoids blank files). */
export async function downloadMonthlyReport(report = {}) {
  const [{ jsPDF }, autoTableMod] = await Promise.all([
    import('jspdf'),
    import('jspdf-autotable'),
  ])
  const autoTable = autoTableMod.default || autoTableMod

  const doc = new jsPDF({ unit: 'mm', format: 'a4', orientation: 'portrait' })
  const pageW = doc.internal.pageSize.getWidth()
  const marginX = 12
  const contentW = pageW - marginX * 2
  let y = 12

  const ensureSpace = (need = 20) => {
    const pageH = doc.internal.pageSize.getHeight()
    if (y + need > pageH - 14) {
      doc.addPage()
      y = 12
    }
  }

  // Letterhead
  try {
    const logo = await resolveLogoDataUrl()
    if (logo && logo.startsWith('data:')) {
      doc.addImage(logo, 'PNG', marginX, y, 12, 12)
    }
  } catch {
    /* logo optional */
  }
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(11)
  doc.setTextColor(18, 38, 63)
  doc.text('Jadeed Rifah Rehab & Care Center', marginX + 16, y + 5)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(8)
  doc.setTextColor(91, 107, 124)
  doc.text('Smart Rehab Management ERP', marginX + 16, y + 10)
  y += 16
  doc.setDrawColor(18, 38, 63)
  doc.setLineWidth(0.4)
  doc.line(marginX, y, pageW - marginX, y)
  y += 6

  // Title banner
  doc.setFillColor(244, 246, 249)
  doc.setDrawColor(208, 216, 228)
  doc.rect(marginX, y, contentW, 14, 'FD')
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(12)
  doc.setTextColor(18, 38, 63)
  doc.text(String(report.title || 'Monthly Report'), marginX + 3, y + 5.5)
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(8)
  doc.setTextColor(91, 107, 124)
  const metaBits = [
    report.period_label,
    report.role_label,
    report.generated_by ? `Prepared by ${report.generated_by}` : '',
  ]
    .filter(Boolean)
    .join(' · ')
  doc.text(metaBits, marginX + 3, y + 11)
  y += 18

  const blocks = Array.isArray(report.blocks) ? report.blocks : []
  const summary = Array.isArray(report.summary) ? report.summary : []
  const sections = Array.isArray(report.sections) ? report.sections : []

  const drawSectionTitle = (title) => {
    ensureSpace(12)
    doc.setFont('helvetica', 'bold')
    doc.setFontSize(10)
    doc.setTextColor(18, 38, 63)
    doc.text(String(title || 'SECTION').toUpperCase(), marginX, y)
    y += 2
    doc.setDrawColor(18, 38, 63)
    doc.setLineWidth(0.35)
    doc.line(marginX, y, pageW - marginX, y)
    y += 4
  }

  const drawKpis = (kpis) => {
    if (!kpis?.length) return
    ensureSpace(22)
    const cols = Math.min(kpis.length, 3)
    const gap = 2
    const cellW = (contentW - gap * (cols - 1)) / cols
    kpis.slice(0, 3).forEach((k, i) => {
      const x = marginX + i * (cellW + gap)
      doc.setDrawColor(197, 206, 216)
      doc.setFillColor(255, 255, 255)
      doc.rect(x, y, cellW, 16, 'FD')
      doc.setFont('helvetica', 'bold')
      doc.setFontSize(7)
      doc.setTextColor(91, 107, 124)
      doc.text(String(k.label || '').toUpperCase(), x + 2.5, y + 5)
      doc.setFont('helvetica', 'bold')
      doc.setFontSize(11)
      doc.setTextColor(18, 38, 63)
      const val = doc.splitTextToSize(String(k.value ?? '—'), cellW - 5)
      doc.text(val, x + 2.5, y + 11)
    })
    y += 19
  }

  const drawMetaTable = (lines) => {
    if (!lines?.length) return
    ensureSpace(16)
    autoTable(doc, {
      startY: y,
      margin: { left: marginX, right: marginX },
      theme: 'grid',
      styles: {
        fontSize: 8,
        cellPadding: 2.2,
        textColor: [18, 38, 63],
        lineColor: [197, 206, 216],
        lineWidth: 0.2,
      },
      body: lines.map((line) => [String(line.label || ''), String(line.value ?? '—')]),
      columnStyles: {
        0: { cellWidth: contentW * 0.58, textColor: [91, 107, 124] },
        1: { cellWidth: contentW * 0.42, halign: 'right', fontStyle: 'bold' },
      },
    })
    y = (doc.lastAutoTable?.finalY || y) + 6
  }

  if (blocks.length) {
    blocks.forEach((block) => {
      drawSectionTitle(block.title)
      drawKpis(block.kpis)
      drawMetaTable(block.lines)
    })
  } else if (summary.length) {
    drawSectionTitle(report.role_label || 'Summary')
    drawMetaTable(summary)
  }

  sections.forEach((section) => {
    drawSectionTitle(section.title || 'Detail')
    const cols = Array.isArray(section.columns) ? section.columns : []
    const rows = Array.isArray(section.rows) ? section.rows : []
    ensureSpace(20)
    autoTable(doc, {
      startY: y,
      margin: { left: marginX, right: marginX },
      theme: 'grid',
      head: [cols],
      body: rows.length
        ? rows.map((row) => (Array.isArray(row) ? row.map((c) => String(c ?? '')) : []))
        : [['No records this month']],
      styles: {
        fontSize: 7.5,
        cellPadding: 2,
        textColor: [18, 38, 63],
        lineColor: [197, 206, 216],
        lineWidth: 0.2,
        overflow: 'linebreak',
      },
      headStyles: {
        fillColor: [244, 246, 249],
        textColor: [18, 38, 63],
        fontStyle: 'bold',
      },
    })
    y = (doc.lastAutoTable?.finalY || y) + 8
  })

  // Signatures
  ensureSpace(28)
  y += 6
  const half = contentW / 2 - 4
  doc.setDrawColor(18, 38, 63)
  doc.line(marginX, y, marginX + half, y)
  doc.line(marginX + half + 8, y, pageW - marginX, y)
  y += 5
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(8)
  doc.setTextColor(18, 38, 63)
  doc.text('Prepared by', marginX, y)
  doc.text('Verified by', marginX + half + 8, y)
  y += 4
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(7)
  doc.setTextColor(91, 107, 124)
  doc.text('Signature / stamp', marginX, y)
  doc.text('Signature / stamp', marginX + half + 8, y)

  doc.save(monthlyReportFileName(report, 'pdf'))
  return true
}

export function printSalarySlip(slip = {}) {
  const logoUrl = `${window.location.origin}/brand/jadeed-logo.png?v=7`
  const org = 'Jadeed Rifah Rehab & Care Center'
  const money = (n) =>
    `PKR ${Number(n || 0).toLocaleString('en-PK', {
      minimumFractionDigits: 0,
      maximumFractionDigits: 2,
    })}`
  const status = slip.status === 'paid' ? 'Paid' : slip.status === 'void' ? 'Void' : 'Pending payment'
  const present = Number(slip.attendance?.present_count || 0)
  const html = `<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>${escapeHtml(org)} - Salary slip</title>
  <style>${buildPrintStyles()}
    .slip-box { border: 1px solid #c5ced8; border-radius: 8px; padding: 10px 12px; margin-bottom: 12px; font-size: 10px; }
    .slip-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 16px; }
    .slip-grid div span { display: block; font-size: 8px; color: #5b6b7c; text-transform: uppercase; letter-spacing: 0.03em; }
    .net { font-size: 13px; font-weight: 700; margin-top: 8px; }
  </style>
</head>
<body>
  <div class="sheet">
    <div class="head">
      <img src="${logoUrl}" alt="" />
      <div class="head-text">
        <p class="org">${escapeHtml(org)}</p>
        <p class="tagline">Salary slip</p>
      </div>
    </div>
    <h1 class="title">${escapeHtml(slip.slip_code || 'Salary slip')}</h1>
    <p class="meta">${escapeHtml(slip.period_label || '')} - ${escapeHtml(status)}</p>
    <div class="slip-box">
      <div class="slip-grid">
        <div><span>Staff</span>${escapeHtml(slip.staff?.name || '-')}</div>
        <div><span>Code</span>${escapeHtml(slip.staff?.staff_code || '-')}</div>
        <div><span>Role</span>${escapeHtml(slip.staff?.role_name || '-')}</div>
        <div><span>Gate present days</span>${escapeHtml(String(present))}</div>
      </div>
    </div>
    <table>
      <thead><tr><th>Description</th><th>Amount</th></tr></thead>
      <tbody>
        <tr><td>Basic salary</td><td>${escapeHtml(money(slip.basic_salary))}</td></tr>
        <tr><td>Bonus / extra</td><td>${escapeHtml(money(slip.allowances))}</td></tr>
        <tr><td>Deductions</td><td>${escapeHtml(money(slip.deductions))}</td></tr>
        <tr><td><strong>Net salary</strong></td><td><strong>${escapeHtml(money(slip.net_salary))}</strong></td></tr>
      </tbody>
    </table>
    <p class="net">Net payable: ${escapeHtml(money(slip.net_salary))}</p>
    <div class="foot">
      <span>Prepared by: ${escapeHtml(slip.created_by_name || 'Admin')}</span>
      <span>${slip.paid_at_label ? `Paid: ${escapeHtml(slip.paid_at_label)}` : 'Awaiting payment'}</span>
    </div>
  </div>
</body>
</html>`
  return printHtmlDocument(html)
}
