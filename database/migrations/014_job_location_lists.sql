-- Public vacancies can advertise many counties or towns in one location field.
-- Preserve the complete location list when saving a shared vacancy for a user.
ALTER TABLE job_listings MODIFY COLUMN location VARCHAR(2000) NOT NULL DEFAULT '';
