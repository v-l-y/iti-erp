import assert from 'node:assert/strict'
import { academicSessionLabel } from '../src/lib/academic-session.js'

for (const [row, expected] of [
  [{ dgt_session: 2026, duration_months: 12, training_pattern: 'REGULAR' }, '2026–2027'],
  [{ dgt_session: 2026, duration_months: 24, training_pattern: 'REGULAR' }, '2026–2028'],
  [{ dgt_session: 2026, duration_months: 6, training_pattern: 'BATCH_I' }, '2026 Batch-I'],
  [{ dgt_session: 2026, duration_months: 6, training_pattern: 'BATCH_II' }, '2026 Batch-II'],
  [{ dgt_session: 2026, training_pattern: 'REGULAR' }, '2026'],
  [null, ''],
]) assert.equal(academicSessionLabel(row), expected)
console.log('Academic Session display: 6/6 checks passed')
