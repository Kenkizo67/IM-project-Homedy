-- Password changes wait here until the user confirms them from the emailed link.
CREATE TABLE IF NOT EXISTS password_changes (
  change_id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL UNIQUE,
  new_hash VARCHAR(255) NOT NULL,          -- the new password, already hashed
  token_hash CHAR(64) NOT NULL UNIQUE,     -- sha256 of the secret in the email link
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);