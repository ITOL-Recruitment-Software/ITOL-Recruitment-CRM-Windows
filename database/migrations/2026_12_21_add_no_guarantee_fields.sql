-- No-guarantee student tracking (ITOL-Recruitment-CRM issue #11).
-- Review, then run once on the CRM database (staging first):
--   mysql -u <user> -p <database> < database/migrations/2026_12_21_add_no_guarantee_fields.sql
--
-- Adds the columns below to `contacts` ONLY if they are missing. The live
-- database already has them (issue #11, comment of 18 Nov 2026), so there it
-- changes nothing. Safe to run more than once; works on MySQL and MariaDB.
-- No existing column or row is changed. All new columns allow NULL, which
-- is what guaranteed students and older records get.
--
--   Exams_Passed_Date       DATE         date the student passed the final exam
--   Payment_Missed          TINYINT(1)   1 = missed a payment
--   Faild_Exam              TINYINT(1)   1 = failed an exam (spelling matches the live column)
--   Guarantee_Other_Reason  VARCHAR(50)  any other reason
--
-- The enrolment date is the existing `enrolled_date` column. The time taken
-- to complete the course is calculated by the CRM and not stored, so the
-- existing Course_Completed_Time column, if present, is left unused.
--
-- Rollback (deletes the recorded details):
--   ALTER TABLE contacts DROP COLUMN Exams_Passed_Date, DROP COLUMN Payment_Missed,
--     DROP COLUMN Faild_Exam, DROP COLUMN Guarantee_Other_Reason;

SET @db := DATABASE();

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'Exams_Passed_Date') = 0,
    'ALTER TABLE contacts ADD COLUMN Exams_Passed_Date DATE NULL DEFAULT NULL',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'Payment_Missed') = 0,
    'ALTER TABLE contacts ADD COLUMN Payment_Missed TINYINT(1) NULL DEFAULT NULL',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'Faild_Exam') = 0,
    'ALTER TABLE contacts ADD COLUMN Faild_Exam TINYINT(1) NULL DEFAULT NULL',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'Guarantee_Other_Reason') = 0,
    'ALTER TABLE contacts ADD COLUMN Guarantee_Other_Reason VARCHAR(50) NULL DEFAULT NULL',
    'DO 0');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
