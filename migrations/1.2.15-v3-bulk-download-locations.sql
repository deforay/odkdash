-- 1.2.15 — Store the provinces and districts of a V3 bulk download request.
--
-- The audit list filters by district, but the request had no column for it,
-- so the download ignored the filter. The provinces went into level_name,
-- joined with commas, which splits a name that contains a comma.
--
-- Each new column holds a JSON list, such as ["9","3"]. The columns are text
-- because a user can choose every district at once. An older request keeps
-- its provinces in level_name.
--
-- Safe to re-run: bin/migrate skips an ADD COLUMN whose column exists.

ALTER TABLE `r_spi_form_v_3_download` ADD COLUMN `province` text DEFAULT NULL;
ALTER TABLE `r_spi_form_v_3_download` ADD COLUMN `district` text DEFAULT NULL;
