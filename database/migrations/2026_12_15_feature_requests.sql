-- Feature requests from admins (admin area + AI Connector "suggest_feature").
-- Applied on prod via /admin/run-migration.php (Migration 060) — keep in sync.
-- Adds one table and two permissions for the admin role. Changes no member data
-- and sends no emails.

CREATE TABLE IF NOT EXISTS feature_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  requester_name VARCHAR(200) NOT NULL,
  requester_email VARCHAR(255) NOT NULL,
  title VARCHAR(200) NOT NULL,
  details TEXT NOT NULL,
  source VARCHAR(20) NOT NULL DEFAULT 'admin',
  status VARCHAR(20) NOT NULL DEFAULT 'new',
  response TEXT NULL,
  notified_at DATETIME NULL,
  status_changed_by INT NULL,
  status_changed_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  INDEX idx_feature_requests_status (status, created_at),
  INDEX idx_feature_requests_user (user_id, created_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO role_permissions (role_id, permission_key, allowed, created_at, updated_at)
SELECT id, 'admin.feature_requests.submit', 1, NOW(), NOW() FROM roles WHERE name = 'admin'
ON DUPLICATE KEY UPDATE allowed = 1, updated_at = NOW();

INSERT INTO role_permissions (role_id, permission_key, allowed, created_at, updated_at)
SELECT id, 'admin.feature_requests.manage', 1, NOW(), NOW() FROM roles WHERE name = 'admin'
ON DUPLICATE KEY UPDATE allowed = 1, updated_at = NOW();
