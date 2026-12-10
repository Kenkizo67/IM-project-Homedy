-- Superadmin: the first admin account becomes the Superadmin and can create more admins.
ALTER TABLE admins ADD COLUMN is_super TINYINT(1) NOT NULL DEFAULT 0;
UPDATE admins SET is_super = 1 WHERE admin_id = (SELECT admin_id FROM (SELECT MIN(admin_id) AS admin_id FROM admins) AS first_admin);
