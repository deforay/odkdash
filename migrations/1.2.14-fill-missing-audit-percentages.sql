-- 1.2.14 — Fill in the percentage of audits that have points but no percentage.
--
-- An older V6 form names the field AUDIT_SCORE_PERCANTAGE. Until May 2023 the
-- import read only the other spelling, so it stored those audits without a
-- percentage. The dashboards read an empty percentage as 0, so the audits
-- counted as level 0 and lowered the average.
--
-- The checklist defines the percentage as points scored divided by points
-- expected, times 100. The import uses the same formula when a form sends no
-- percentage.
--
-- An audit without points stays empty. The patterns accept plain numbers
-- only, with or without spaces around them, so other text cannot stop the
-- update in strict mode. AuditScore::stored() uses the same
-- pattern. The NOT REGEXP line refuses a line break at the end, which $ allows.
--
-- Safe to re-run: only rows with no percentage change. V3 spells its column
-- AUDIT_SCORE_PERCANTAGE.

UPDATE `spi_form_v_6`
   SET `AUDIT_SCORE_PERCENTAGE` = 100 * TRIM(`FINAL_AUDIT_SCORE`) / TRIM(`MAX_AUDIT_SCORE`)
 WHERE TRIM(COALESCE(`AUDIT_SCORE_PERCENTAGE`, '')) = ''
   AND TRIM(`FINAL_AUDIT_SCORE`) REGEXP '^([0-9]{1,9}[.]?[0-9]{0,20}|[.][0-9]{1,20})$'
   AND TRIM(`MAX_AUDIT_SCORE`) REGEXP '^([0-9]{1,9}[.]?[0-9]{0,20}|[.][0-9]{1,20})$'
   AND CONCAT(TRIM(`FINAL_AUDIT_SCORE`), TRIM(`MAX_AUDIT_SCORE`)) NOT REGEXP '[^0-9.]'
   AND TRIM(`MAX_AUDIT_SCORE`) REGEXP '[1-9]';

UPDATE `spi_form_v_3`
   SET `AUDIT_SCORE_PERCANTAGE` = 100 * TRIM(`FINAL_AUDIT_SCORE`) / TRIM(`MAX_AUDIT_SCORE`)
 WHERE TRIM(COALESCE(`AUDIT_SCORE_PERCANTAGE`, '')) = ''
   AND TRIM(`FINAL_AUDIT_SCORE`) REGEXP '^([0-9]{1,9}[.]?[0-9]{0,20}|[.][0-9]{1,20})$'
   AND TRIM(`MAX_AUDIT_SCORE`) REGEXP '^([0-9]{1,9}[.]?[0-9]{0,20}|[.][0-9]{1,20})$'
   AND CONCAT(TRIM(`FINAL_AUDIT_SCORE`), TRIM(`MAX_AUDIT_SCORE`)) NOT REGEXP '[^0-9.]'
   AND TRIM(`MAX_AUDIT_SCORE`) REGEXP '[1-9]';

-- Sheet rows uploaded but not yet added as audits.
UPDATE `spi_form_v_3_temp`
   SET `AUDIT_SCORE_PERCANTAGE` = 100 * TRIM(`FINAL_AUDIT_SCORE`) / TRIM(`MAX_AUDIT_SCORE`)
 WHERE TRIM(COALESCE(`AUDIT_SCORE_PERCANTAGE`, '')) = ''
   AND TRIM(`FINAL_AUDIT_SCORE`) REGEXP '^([0-9]{1,9}[.]?[0-9]{0,20}|[.][0-9]{1,20})$'
   AND TRIM(`MAX_AUDIT_SCORE`) REGEXP '^([0-9]{1,9}[.]?[0-9]{0,20}|[.][0-9]{1,20})$'
   AND CONCAT(TRIM(`FINAL_AUDIT_SCORE`), TRIM(`MAX_AUDIT_SCORE`)) NOT REGEXP '[^0-9.]'
   AND TRIM(`MAX_AUDIT_SCORE`) REGEXP '[1-9]';
