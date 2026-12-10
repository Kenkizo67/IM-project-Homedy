-- Profile pictures. Run once on an existing database.
ALTER TABLE users ADD COLUMN photo CHAR(32) NULL;
