ALTER TABLE workers
  ADD COLUMN rejection_reason VARCHAR(500) NULL,
  ADD COLUMN rejected_at DATETIME NULL;
