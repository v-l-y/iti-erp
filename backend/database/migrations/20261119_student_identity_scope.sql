-- Non-destructive upgrade for existing installations using the earlier global student unique indexes.
-- Take a verified database backup first. MySQL ALTER TABLE statements implicitly commit.
-- Contact fields are not identities: different trainees and institutes may share them.
-- Government/academic identity values remain unique per institute; never merge student rows automatically.
-- Apply only once after checking SHOW INDEX FROM students; fresh installations use schema.sql.
ALTER TABLE students
  DROP INDEX uq_student_mobile,
  ADD INDEX idx_student_mobile (institute_id, mobile_number),
  DROP INDEX uq_student_email,
  ADD INDEX idx_student_email (institute_id, email),
  DROP INDEX uq_student_uid,
  ADD UNIQUE INDEX uq_student_uid (institute_id, uid_number),
  DROP INDEX uq_student_apaar,
  ADD UNIQUE INDEX uq_student_apaar (institute_id, apaar_id);
