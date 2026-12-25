// The Excel files of new and old admissions: a template with one row per free seat, and the reading of the filled file.
// Only the few parts of the .xlsx format this file needs; fflate packs and opens it.
// `format` is written in the heading, for example "Email (small letters) *", and `note` is shown on the screen.
// The columns of a new admission are in newAdmissionFile.js.
const OLD_COLUMNS = [
  { key: 'full_name', header: 'Student Name', format: 'CAPITAL LETTERS', width: 36, required: true, note: 'English letters, up to 99.' },
  { key: 'father_guardian_name', header: 'Father Name', format: 'CAPITAL LETTERS', width: 36, required: true, note: 'English letters, up to 99.' },
  { key: 'mobile_number', header: 'Mobile 1', format: '10 digits', width: 22, required: true, note: '10 digits beginning with 6 to 9, without +91.' },
  { key: 'alternate_mobile', header: 'Mobile 2', format: '10 digits', width: 22, required: true, note: '10 digits beginning with 6 to 9, not the same as Mobile 1.' },
  { key: 'email', header: 'Email', format: 'small letters', width: 30, required: true, note: 'For example ravi@gmail.com.' },
  { key: 'batch_code', header: 'Batch', format: 'already filled', width: 26, required: true, note: 'Already filled in by the template. Do not change it.' },
  { key: 'admitted_on', header: 'Admission Date', format: 'DD/MM/YYYY', width: 32, required: true, note: 'The day this trainee was admitted, for example 05/08/2025.' },
  { key: 'prn', header: 'PRN', format: 'CAPITAL LETTERS', width: 26, required: true, note: 'Letters and digits only, up to 30.' },
  { key: 'state_registration_number', header: 'SRN', format: 'CAPITAL LETTERS', width: 26, required: true, note: 'State registration number. Letters and digits only, up to 30.' },
]
// Filled in the template already, so a row with nothing else is an unused seat. The file does not show the batch code,
// which staff cannot read (owner decision, 25 December 2026): these four name one batch, and its code is looked up.
const FILLED = 'Already filled in by the template. Do not change it.'
export const BATCH_COLUMNS = [
  { key: 'trade', header: 'Trade', format: 'already filled', width: 30, required: true, note: FILLED, fill: batch => batch.trade_name },
  { key: 'unit', header: 'Unit', format: 'already filled', width: 22, required: true, note: FILLED, fill: batch => `Unit ${batch.unit_number}` },
  { key: 'shift', header: 'Shift', format: 'already filled', width: 22, required: true, note: FILLED, fill: batch => batch.shift_name },
  { key: 'session_code', header: 'Session Code', format: 'already filled', width: 30, required: true, note: FILLED, fill: batch => batch.dgt_session_code },
]
/** In the file the place of the batch code is taken by the four columns that name the batch. */
export const OLD_ADMISSION_COLUMNS = OLD_COLUMNS.flatMap(column => column.key === 'batch_code' ? BATCH_COLUMNS : [column])
export const tradeText = batch => `${batch.trade_name} · Unit ${batch.unit_number} · ${batch.shift_name}`

const plain = value => String(value ?? '').trim().replace(/\s+/g, ' ').toUpperCase()
/** The one batch a row names; undefined when there is none, or more than one. */
export function batchOf(row, batches) {
  const found = batches.filter(batch => BATCH_COLUMNS.every(column => plain(column.fill(batch)) === plain(row[column.key])))
  return found.length === 1 ? found[0] : undefined
}
/** Its code, or else the words of the row, which the server answers with "was not found". */
function batchCode(row, batches) {
  return batchOf(row, batches)?.batch_code || BATCH_COLUMNS.map(column => plain(row[column.key]) || `(${column.header} blank)`).join(', ')
}
const MAX_BYTES = 5 * 1024 * 1024

const escapeXml = value => String(value).replace(/[&<>"]/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[ch])
const letter = index => (index > 25 ? letter(Math.floor(index / 26) - 1) : '') + String.fromCharCode(65 + index % 26)

const heading = column => `${column.header}${column.format ? ` (${column.format})` : ''}${column.required ? ' *' : ''}`

const headingName = text => text.replace(/\*\s*$/, '').trim().replace(/\s+/g, ' ').toLowerCase()

/** @param {object[]} seats the batch of each row of the template */
export async function admissionTemplate(columns, seats, sheetName) {
  const { zipSync, strToU8 } = await import('fflate')
  // Style 1 is Text, so Excel keeps a long PRN and a leading zero as typed; style 2 is the same for the headings, in bold.
  const row = (values, number, style) => `<row r="${number}">${values.map((value, index) => value
    ? `<c r="${letter(index)}${number}" s="${style}" t="inlineStr"><is><t>${escapeXml(value)}</t></is></c>`
    : `<c r="${letter(index)}${number}" s="${style}"/>`).join('')}</row>`
  const rows = [
    row(columns.map(heading), 1, 2),
    ...seats.map((seat, index) => row(columns.map(column => column.fill ? column.fill(seat) : ''), index + 2, 1)),
  ].join('')
  // Excel shows a blank required cell in red as soon as anything else of that trainee is typed.
  const last = seats.length + 1
  const range = index => `${letter(index)}2:${letter(index)}${last}`
  const blocks = [] // the columns filled by hand, as runs around the filled ones
  columns.forEach((column, index) => {
    if (column.fill) return
    const block = blocks.at(-1)
    if (block && block[1] === index - 1) block[1] = index
    else blocks.push([index, index])
  })
  const typed = blocks.map(([from, to]) => `COUNTIF($${letter(from)}2:$${letter(to)}2,"?*")+COUNT($${letter(from)}2:$${letter(to)}2)`).join('+')
  const required = columns.map((column, index) => column.required ? range(index) : '').filter(Boolean).join(' ')
  const blankCell = escapeXml(`AND(LEN(TRIM(A2))=0,${typed}>0)`)
  const lists = columns.map((column, index) => column.choices?.length
    ? `<dataValidation type="list" allowBlank="1" showErrorMessage="1" sqref="${range(index)}"><formula1>${escapeXml(`"${column.choices.join(',')}"`)}</formula1></dataValidation>` : '').filter(Boolean)
  const main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'
  const relations = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'
  const packageRelations = 'http://schemas.openxmlformats.org/package/2006/relationships'
  const type = 'application/vnd.openxmlformats-officedocument.spreadsheetml'
  const head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
  const parts = {
    '[Content_Types].xml': `<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="${type}.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="${type}.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="${type}.styles+xml"/></Types>`,
    '_rels/.rels': `<Relationships xmlns="${packageRelations}"><Relationship Id="rId1" Type="${relations}/officeDocument" Target="xl/workbook.xml"/></Relationships>`,
    'xl/workbook.xml': `<workbook xmlns="${main}" xmlns:r="${relations}"><sheets><sheet name="${escapeXml(sheetName)}" sheetId="1" r:id="rId1"/></sheets></workbook>`,
    'xl/_rels/workbook.xml.rels': `<Relationships xmlns="${packageRelations}"><Relationship Id="rId1" Type="${relations}/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="${relations}/styles" Target="styles.xml"/></Relationships>`,
    'xl/styles.xml': `<styleSheet xmlns="${main}"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="3"><xf xfId="0"/><xf numFmtId="49" xfId="0" applyNumberFormat="1"/><xf numFmtId="49" fontId="1" xfId="0" applyNumberFormat="1" applyFont="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles><dxfs count="1"><dxf><fill><patternFill patternType="solid"><fgColor rgb="FFFFC7CE"/><bgColor rgb="FFFFC7CE"/></patternFill></fill></dxf></dxfs></styleSheet>`,
    'xl/worksheets/sheet1.xml': `<worksheet xmlns="${main}"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>${columns.map((column, index) => `<col min="${index + 1}" max="${index + 1}" width="${column.width || Math.max(18, heading(column).length + 4)}" style="1" customWidth="1"/>`).join('')}</cols><sheetData>${rows}</sheetData><conditionalFormatting sqref="${required}"><cfRule type="expression" dxfId="0" priority="1"><formula>${blankCell}</formula></cfRule></conditionalFormatting>${lists.length ? `<dataValidations count="${lists.length}">${lists.join('')}</dataValidations>` : ''}</worksheet>`,
  }
  const files = Object.fromEntries(Object.entries(parts).map(([name, xml]) => [name, strToU8(head + xml)]))
  return new Blob([zipSync(files)], { type: `${type}.sheet` })
}

const NOT_EXCEL = 'This is not an Excel (.xlsx) file. Fill the downloaded template and upload that file.'
const elements = (node, name) => [...node.getElementsByTagNameNS('*', name)]

function columnIndex(reference) {
  return [...reference.replace(/\d+$/, '')].reduce((index, ch) => index * 26 + ch.charCodeAt(0) - 64, 0) - 1
}

// A number typed into a cell that is not Text. Excel keeps 15 digits, so a longer number has already lost its last
// ones: it is passed on as 1.2E+17, which the server refuses with its row, instead of saving a wrong number.
function numberText(raw, isDate) {
  const value = Number(raw)
  if (!Number.isFinite(value)) return raw
  if (isDate) {
    const day = new Date(Math.round((value - 25569) * 86400000))
    return value > 0 && !Number.isNaN(day.getTime()) ? day.toISOString().slice(0, 10) : raw
  }
  return Math.abs(value) > 999999999999999 ? value.toExponential() : String(value)
}

/** The filled rows of the first sheet, each with its Excel row number. Rows of unused seats are left out. */
export async function readAdmissionFile(file, expected, batches) {
  if (file.size > MAX_BYTES) throw new Error('The file is larger than 5 MB. Upload only the filled template.')
  const { unzipSync, strFromU8 } = await import('fflate')
  let parts
  try {
    parts = unzipSync(new Uint8Array(await file.arrayBuffer()), {
      filter: part => /^xl\/(workbook\.xml|_rels\/workbook\.xml\.rels|sharedStrings\.xml|worksheets\/[^/]+\.xml)$/.test(part.name) && part.originalSize < 50 * 1024 * 1024,
    })
  } catch {
    throw new Error(NOT_EXCEL)
  }
  const xml = name => parts[name] && new DOMParser().parseFromString(strFromU8(parts[name]), 'application/xml')
  const workbook = xml('xl/workbook.xml')
  const links = xml('xl/_rels/workbook.xml.rels')
  const first = workbook && elements(workbook, 'sheet')[0]
  const link = first && links && elements(links, 'Relationship').find(item => item.getAttribute('Id') === (first.getAttribute('r:id')
    || first.getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id')))
  const target = link?.getAttribute('Target') || ''
  const sheet = target && xml(target.startsWith('/') ? target.slice(1) : `xl/${target}`)
  if (!sheet) throw new Error(NOT_EXCEL)

  const textOf = node => elements(node, 't').filter(part => part.parentNode.localName !== 'rPh').map(part => part.textContent).join('')
  const strings = xml('xl/sharedStrings.xml')
  const shared = strings ? elements(strings, 'si').map(textOf) : []
  const cellText = (cell, isDate) => {
    const type = cell.getAttribute('t')
    if (type === 'inlineStr') return textOf(cell).trim()
    const raw = elements(cell, 'v')[0]?.textContent ?? ''
    if (type === 's') return (shared[Number(raw)] ?? '').trim()
    return type && type !== 'n' ? raw.trim() : raw && numberText(raw, isDate)
  }

  let columns = null
  const rows = []
  elements(sheet, 'row').forEach((row, position) => {
    const cells = elements(row, 'c').map((cell, index) => [cell.getAttribute('r') ? columnIndex(cell.getAttribute('r')) : index, cell])
    if (!columns) {
      const headers = cells.map(([index, cell]) => [index, headingName(cellText(cell))])
      const found = new Map(headers.map(([index, header]) => [index, expected.find(column => [column.header, heading(column)].some(name => headingName(name) === header))]).filter(([, column]) => column))
      if (!found.size) return
      const missing = expected.filter(column => column.required && ![...found.values()].includes(column)).map(column => column.header)
      if (missing.length) throw new Error(`Column missing in the file: ${missing.join(', ')}. Use the downloaded template without changing its headings.`)
      columns = found
      return
    }
    const values = Object.fromEntries(cells.filter(([index]) => columns.has(index)).map(([index, cell]) => [columns.get(index).key, cellText(cell, columns.get(index).format === 'DD/MM/YYYY')]))
    if (expected.some(column => !column.fill && values[column.key])) {
      rows.push({ row: Number(row.getAttribute('r')) || position + 1, ...values, batch_code: batchCode(values, batches) })
    }
  })
  if (!columns) throw new Error('The headings were not found in the first sheet. Use the downloaded template.')
  if (!rows.length) throw new Error('No trainee is filled in the file.')
  return rows
}
