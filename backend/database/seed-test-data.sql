-- Minimal seed data for e2e tests
-- Run after schema.sql on an empty, disposable test database (CI: iti_erp_test).
-- INSERT IGNORE keeps this safe to re-run on a freshly created test database.

-- Roles
INSERT IGNORE INTO roles (code, name, status) VALUES
('PRINCIPAL', 'Principal', 'ACTIVE'),
('ADMINISTRATOR', 'Administrator', 'ACTIVE'),
('STUDENT', 'Student', 'ACTIVE');

-- CTS Trades (minimal set for testing)
INSERT IGNORE INTO cts_trades (trade_name, dgt_trade_code, trade_code, duration_months, unit_strength, trade_category,
    entry_qualification, entry_subjects, minimum_age_years, maximum_age_years,
    entry_qualification_level, entry_subject_rule, status) VALUES
('Electrician', 'DGT/1001', '1001', 24, 20, 'ENGINEERING',
 '10th class examination passed with Science and Mathematics', 'Science and Mathematics', 14, NULL,
 '10TH', 'SCIENCE_MATHEMATICS', 'ACTIVE'),
('Fitter', 'DGT/1002', '1002', 24, 20, 'ENGINEERING',
 '10th class examination passed with Science and Mathematics', 'Science and Mathematics', 14, NULL,
 '10TH', 'SCIENCE_MATHEMATICS', 'ACTIVE'),
('Data Entry Operator', 'DGT/2015', '2015', 6, 24, 'NON_ENGINEERING',
 '10th class examination passed', NULL, 14, NULL,
 '10TH', 'ANY', 'ACTIVE');

-- Shifts
INSERT IGNORE INTO shifts (shift_number, shift_name, status) VALUES
(1, 'Shift 1', 'ACTIVE'),
(2, 'Shift 2', 'ACTIVE'),
(3, 'Shift 3', 'ACTIVE'),
(6, 'Shift 6', 'ACTIVE'),
(7, 'Shift 7', 'ACTIVE'),
(8, 'Shift 8', 'ACTIVE');

-- Academic Sessions (session_year is the four-digit start year, not an arithmetic expression)
INSERT IGNORE INTO academic_sessions (session_year, session_code, latest_birth_date, verification_end_date) VALUES
(2025, '82025', '2011-09-01', NULL),
(2026, '82026', '2012-08-17', '2027-01-08');

-- Academic Intakes (REGULAR for 2025 and 2026)
-- One intake is one course-year calendar. A two-year trade's Second Year uses the next session's REGULAR
-- intake, so a REGULAR training period must end in the next May, never at the end of the two-year trade.
INSERT IGNORE INTO academic_intakes (academic_session_id, training_pattern, admission_start_date, admission_end_date,
    training_start_date, training_period_end_date, expected_aitt_period, status, source_order_reference) VALUES
((SELECT id FROM academic_sessions WHERE session_year = 2025), 'REGULAR',
 '2025-08-01', '2025-10-15', '2025-08-17', '2026-05-29', 'June/July 2026', 'COMPLETED',
 'DGT CTS Calendar 2025 Annexure-II'),
((SELECT id FROM academic_sessions WHERE session_year = 2026), 'REGULAR',
 '2026-08-01', '2026-10-15', '2026-08-17', '2027-05-29', 'June/July 2027', 'ACTIVE',
 'DGT CTS Calendar 2026 Annexure-II');

-- BATCH_I and BATCH_II for 6-month trades (2026)
INSERT IGNORE INTO academic_intakes (academic_session_id, training_pattern, admission_start_date, admission_end_date,
    training_start_date, training_period_end_date, expected_aitt_period, status, source_order_reference) VALUES
-- Test-only intake: the admission window stays open around the current date, with a
-- training period around it so the seed satisfies the closing-before-training-end rule.
-- The finished-trainee fixture separately supplies a completed course for exam and
-- certificate checks; this intake no longer pretends to be completed while still admitting.
((SELECT id FROM academic_sessions WHERE session_year = 2026), 'BATCH_I',
 DATE_SUB(CURDATE(), INTERVAL 30 DAY), DATE_ADD(CURDATE(), INTERVAL 30 DAY),
 DATE_SUB(CURDATE(), INTERVAL 90 DAY), DATE_ADD(CURDATE(), INTERVAL 90 DAY), 'After training (test)', 'ACTIVE',
 'Test seed: open admission window'),
((SELECT id FROM academic_sessions WHERE session_year = 2026), 'BATCH_II',
 '2026-07-01', '2026-09-30', '2026-10-01', '2027-03-31', 'April 2027', 'PLANNED',
 'DGT CTS Calendar 2026 Batch II');

-- The test Principal is invited with invite-principal.php, activated through
-- /api/auth/activate, and creates the first institute through the API.
