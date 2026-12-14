-- AI Connector (MCP): OAuth tables + the mcp_connector role.
-- Applied on prod via /admin/run-migration.php (Migration 059) — keep in sync.
-- Changes no member data. The connector stays off until a webmaster turns it
-- on under Admin → Security → AI Connector (settings_global mcp.enabled).

CREATE TABLE IF NOT EXISTS mcp_oauth_clients (
  id INT AUTO_INCREMENT PRIMARY KEY,
  client_id VARCHAR(64) NOT NULL,
  client_name VARCHAR(200) NOT NULL,
  redirect_uris TEXT NOT NULL,
  created_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  UNIQUE KEY uniq_mcp_client_id (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mcp_oauth_codes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  code_hash CHAR(64) NOT NULL,
  client_id VARCHAR(64) NOT NULL,
  user_id INT NOT NULL,
  redirect_uri VARCHAR(500) NOT NULL,
  code_challenge VARCHAR(128) NOT NULL,
  scopes VARCHAR(200) NOT NULL,
  resource VARCHAR(255) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uniq_mcp_code_hash (code_hash),
  INDEX idx_mcp_codes_expires (expires_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One row per issued access/refresh pair. A refresh creates a new row in the
-- same family (= one connection) and stamps replaced_at on the old one, so a
-- replayed old refresh token is detectable and revokes the whole family.
CREATE TABLE IF NOT EXISTS mcp_oauth_tokens (
  id INT AUTO_INCREMENT PRIMARY KEY,
  family_id CHAR(32) NOT NULL,
  user_id INT NOT NULL,
  client_id VARCHAR(64) NOT NULL,
  scopes VARCHAR(200) NOT NULL,
  resource VARCHAR(255) NOT NULL,
  access_hash CHAR(64) NOT NULL,
  access_expires_at DATETIME NOT NULL,
  refresh_hash CHAR(64) NOT NULL,
  refresh_expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  last_used_at DATETIME NULL,
  last_ip VARCHAR(45) NULL,
  replaced_at DATETIME NULL,
  revoked_at DATETIME NULL,
  revoked_reason VARCHAR(100) NULL,
  UNIQUE KEY uniq_mcp_access_hash (access_hash),
  UNIQUE KEY uniq_mcp_refresh_hash (refresh_hash),
  INDEX idx_mcp_tokens_family (family_id),
  INDEX idx_mcp_tokens_user (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO roles (name, slug, description, is_system, is_active, created_at, updated_at)
SELECT 'mcp_connector', 'mcp_connector', 'AI Connector (MCP): lets this person sign an AI client (e.g. Claude) in to read and edit site data and read logs. Every call is logged.', 0, 1, NOW(), NOW()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM roles WHERE name = 'mcp_connector');

INSERT INTO role_permissions (role_id, permission_key, allowed, created_at, updated_at)
SELECT r.id, p.k, 1, NOW(), NOW()
FROM roles r
JOIN (SELECT 'admin.mcp.connect' AS k UNION ALL SELECT 'admin.mcp.logs' UNION ALL SELECT 'admin.mcp.write') p
WHERE r.name = 'mcp_connector'
ON DUPLICATE KEY UPDATE allowed = 1, updated_at = NOW();

INSERT INTO role_permissions (role_id, permission_key, allowed, created_at, updated_at)
SELECT id, 'admin.mcp.manage', 1, NOW(), NOW() FROM roles WHERE name = 'admin'
ON DUPLICATE KEY UPDATE allowed = 1, updated_at = NOW();
