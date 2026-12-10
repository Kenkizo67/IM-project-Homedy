-- Admins may change their email address only once. Run once on an existing database.
ALTER TABLE admins ADD COLUMN email_changed TINYINT(1) NOT NULL DEFAULT 0;
