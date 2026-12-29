-- OpenCode PHP - esquema do banco (MariaDB/MySQL 5.7+)
-- O banco é criado automaticamente pela aplicação na primeira execução.

CREATE TABLE IF NOT EXISTS settings (
  k VARCHAR(64) NOT NULL PRIMARY KEY,
  v LONGTEXT NOT NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sessions (
  id CHAR(16) NOT NULL PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  workspace VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY idx_sessions_updated (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  session_id CHAR(16) NOT NULL,
  run_id CHAR(16) NULL,
  role VARCHAR(16) NOT NULL,
  content LONGTEXT NULL,
  tool_calls LONGTEXT NULL,
  tool_call_id VARCHAR(80) NULL,
  tool_name VARCHAR(80) NULL,
  meta LONGTEXT NULL,
  created_at DATETIME(3) NOT NULL,
  KEY idx_messages_session (session_id, id),
  KEY idx_messages_run (run_id),
  CONSTRAINT fk_messages_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS runs (
  id CHAR(16) NOT NULL PRIMARY KEY,
  session_id CHAR(16) NOT NULL,
  status VARCHAR(16) NOT NULL DEFAULT 'queued',
  error TEXT NULL,
  created_at DATETIME NOT NULL,
  started_at DATETIME NULL,
  finished_at DATETIME NULL,
  KEY idx_runs_session (session_id, created_at),
  CONSTRAINT fk_runs_session FOREIGN KEY (session_id) REFERENCES sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
