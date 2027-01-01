-- NoxPoll tables for MariaDB (STORAGE-001, ARC-01 to ARC-10). Import once into an empty database.
-- Times (NP-218) are prepared only: starts_at/ends_at are minutes after midnight, NULL means "no set time",
-- and time_zone is set only for polls that ask about times.

CREATE TABLE polls (
  id CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  title TEXT NOT NULL,
  description TEXT NOT NULL,
  location VARCHAR(255) NOT NULL DEFAULT '',
  allow_maybe TINYINT(1) NOT NULL DEFAULT 1,
  allow_online TINYINT(1) NOT NULL DEFAULT 0,
  prefer_onsite TINYINT(1) NOT NULL DEFAULT 0,
  time_zone VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  owner_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  closed TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NULL COMMENT 'UTC',
  closed_at DATETIME NULL COMMENT 'UTC',
  retention_policy VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  withdrawn INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY retention (retention_policy, closed, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE poll_options (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  poll_id CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  position SMALLINT UNSIGNED NOT NULL,
  day DATE NOT NULL,
  starts_at SMALLINT UNSIGNED NULL,
  ends_at SMALLINT UNSIGNED NULL,
  online_only TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY poll_position (poll_id, position),
  CONSTRAINT option_poll FOREIGN KEY (poll_id) REFERENCES polls (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE voters (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  poll_id CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(255) NOT NULL,
  comment VARCHAR(255) NOT NULL DEFAULT '',
  proof_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  code_salt VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  updated_at DATETIME NULL COMMENT 'UTC',
  PRIMARY KEY (id),
  UNIQUE KEY poll_proof (poll_id, proof_hash),
  CONSTRAINT voter_poll FOREIGN KEY (poll_id) REFERENCES polls (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE answers (
  voter_id BIGINT UNSIGNED NOT NULL,
  option_id BIGINT UNSIGNED NOT NULL,
  choice ENUM('yes','maybe','no') CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  online TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (voter_id, option_id),
  KEY answer_option (option_id),
  CONSTRAINT answer_voter FOREIGN KEY (voter_id) REFERENCES voters (id) ON DELETE CASCADE,
  CONSTRAINT answer_option FOREIGN KEY (option_id) REFERENCES poll_options (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- cleanup_date: UTC day of the last retention run. poll_limit: locked while a poll is created, so the limit holds.
CREATE TABLE app_state (
  name VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  value VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO app_state (name, value) VALUES ('cleanup_date', ''), ('poll_limit', '');
