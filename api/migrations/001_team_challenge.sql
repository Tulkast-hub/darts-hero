-- Team Challenge foundation: MariaDB 10.11, additive migration only.
-- Run against the staging database first. All application timestamps are UTC.
CREATE TABLE IF NOT EXISTS dh_tc_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(160) NOT NULL,
 status ENUM('draft','ready','live','paused','finished','cancelled') NOT NULL DEFAULT 'draft',
 starting_score INT UNSIGNED NOT NULL DEFAULT 100001,
 turn_seconds INT UNSIGNED NOT NULL DEFAULT 300,
 protected_score INT UNSIGNED NOT NULL DEFAULT 1001,
 currency CHAR(3) NOT NULL DEFAULT 'RON',
 fundraising_goal DECIMAL(14,2) NULL,
 winner_team_id BIGINT UNSIGNED NULL,
 started_at DATETIME(6) NULL, paused_at DATETIME(6) NULL, finished_at DATETIME(6) NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
 CHECK (starting_score >= 2), CHECK (turn_seconds > 0), CHECK (protected_score >= 2),
 CHECK (fundraising_goal IS NULL OR fundraising_goal >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_teams (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 event_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(120) NOT NULL, color CHAR(7) NOT NULL DEFAULT '#2563eb', logo_url VARCHAR(500) NULL,
 remaining_score INT UNSIGNED NOT NULL,
 status ENUM('waiting','playing','final_visit','selecting','paused','finished','stopped') NOT NULL DEFAULT 'waiting',
 paused_at DATETIME(6) NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_tc_team_event (event_id,id),
 CONSTRAINT fk_tc_team_event FOREIGN KEY (event_id) REFERENCES dh_tc_events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_players (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 team_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(120) NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
 replaces_player_id BIGINT UNSIGNED NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), deactivated_at DATETIME(6) NULL,
 UNIQUE KEY uq_tc_player_team (team_id,id), KEY idx_tc_roster (team_id,is_active),
 CONSTRAINT fk_tc_player_team FOREIGN KEY (team_id) REFERENCES dh_tc_teams(id),
 CONSTRAINT fk_tc_player_replaces FOREIGN KEY (team_id,replaces_player_id) REFERENCES dh_tc_players(team_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_rotations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 team_id BIGINT UNSIGNED NOT NULL, rotation_number INT UNSIGNED NOT NULL,
 started_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), ended_at DATETIME(6) NULL,
 open_team_id BIGINT UNSIGNED AS (IF(ended_at IS NULL,team_id,NULL)) PERSISTENT,
 UNIQUE KEY uq_tc_rotation_number (team_id,rotation_number), UNIQUE KEY uq_tc_open_rotation (open_team_id),
 UNIQUE KEY uq_tc_rotation_team (team_id,id),
 CONSTRAINT fk_tc_rotation_team FOREIGN KEY (team_id) REFERENCES dh_tc_teams(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_rotation_players (
 team_id BIGINT UNSIGNED NOT NULL, rotation_id BIGINT UNSIGNED NOT NULL, player_id BIGINT UNSIGNED NOT NULL,
 status ENUM('eligible','playing','completed','removed','deferred') NOT NULL DEFAULT 'eligible',
 PRIMARY KEY (rotation_id,player_id), UNIQUE KEY uq_tc_rotation_member (team_id,rotation_id,player_id),
 CONSTRAINT fk_tc_rp_rotation FOREIGN KEY (team_id,rotation_id) REFERENCES dh_tc_rotations(team_id,id),
 CONSTRAINT fk_tc_rp_player FOREIGN KEY (team_id,player_id) REFERENCES dh_tc_players(team_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_turns (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 team_id BIGINT UNSIGNED NOT NULL, rotation_id BIGINT UNSIGNED NOT NULL, player_id BIGINT UNSIGNED NOT NULL,
 status ENUM('playing','final_visit','paused','completed','forced','removed','stopped') NOT NULL DEFAULT 'playing',
 started_at DATETIME(6) NOT NULL, deadline_at DATETIME(6) NULL,
 paused_remaining_ms INT UNSIGNED NULL, ended_at DATETIME(6) NULL,
 final_visit_used TINYINT(1) NOT NULL DEFAULT 0,
 open_team_id BIGINT UNSIGNED AS (IF(ended_at IS NULL,team_id,NULL)) PERSISTENT,
 UNIQUE KEY uq_tc_open_turn (open_team_id), UNIQUE KEY uq_tc_turn_team (team_id,id),
 UNIQUE KEY uq_tc_turn_member (rotation_id,player_id),
 CONSTRAINT fk_tc_turn_member FOREIGN KEY (team_id,rotation_id,player_id) REFERENCES dh_tc_rotation_players(team_id,rotation_id,player_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_scores (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 team_id BIGINT UNSIGNED NOT NULL, turn_id BIGINT UNSIGNED NOT NULL,
 request_id CHAR(36) NOT NULL, entered_score SMALLINT UNSIGNED NOT NULL,
 credited_score SMALLINT UNSIGNED NOT NULL, darts_used TINYINT UNSIGNED NOT NULL DEFAULT 3,
 is_bust TINYINT(1) NOT NULL DEFAULT 0, is_checkout TINYINT(1) NOT NULL DEFAULT 0,
 remaining_before INT UNSIGNED NOT NULL, remaining_after INT UNSIGNED NOT NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), voided_at DATETIME(6) NULL,
 UNIQUE KEY uq_tc_score_request (team_id,request_id), KEY idx_tc_score_turn (turn_id,id),
 CONSTRAINT fk_tc_score_turn FOREIGN KEY (team_id,turn_id) REFERENCES dh_tc_turns(team_id,id),
 CHECK (entered_score <= 180 AND credited_score <= entered_score), CHECK (darts_used BETWEEN 1 AND 3),
 CHECK (remaining_before >= remaining_after AND remaining_before - remaining_after = credited_score),
 CHECK (is_bust = 0 OR credited_score = 0), CHECK (is_checkout = 0 OR remaining_after = 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_effect_types (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 event_id BIGINT UNSIGNED NOT NULL, effect_key ENUM('boost','freeze','swap') NOT NULL,
 label VARCHAR(120) NOT NULL, code_suffix VARCHAR(40) NOT NULL,
 enabled TINYINT(1) NOT NULL DEFAULT 1, donation_price DECIMAL(14,2) NULL,
 points_value INT UNSIGNED NOT NULL DEFAULT 0, duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
 cooldown_seconds INT UNSIGNED NOT NULL DEFAULT 600,
 max_uses_per_team INT UNSIGNED NULL, max_uses_per_turn INT UNSIGNED NULL,
 UNIQUE KEY uq_tc_effect_key (event_id,effect_key), UNIQUE KEY uq_tc_effect_type_event (event_id,id),
 CONSTRAINT fk_tc_effect_type_event FOREIGN KEY (event_id) REFERENCES dh_tc_events(id),
 CHECK (donation_price IS NULL OR donation_price >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_donations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 event_id BIGINT UNSIGNED NOT NULL, team_id BIGINT UNSIGNED NULL,
 request_id CHAR(36) NOT NULL, amount DECIMAL(14,2) NOT NULL,
 donor_name VARCHAR(160) NULL, show_donor_name TINYINT(1) NOT NULL DEFAULT 0,
 reference VARCHAR(190) NULL, status ENUM('verified','voided') NOT NULL DEFAULT 'verified',
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_tc_donation_request (event_id,request_id), UNIQUE KEY uq_tc_donation_event (event_id,id),
 CONSTRAINT fk_tc_donation_event FOREIGN KEY (event_id) REFERENCES dh_tc_events(id),
 CONSTRAINT fk_tc_donation_team FOREIGN KEY (event_id,team_id) REFERENCES dh_tc_teams(event_id,id),
 CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_effects (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 event_id BIGINT UNSIGNED NOT NULL, team_id BIGINT UNSIGNED NOT NULL,
 effect_type_id BIGINT UNSIGNED NOT NULL, donation_id BIGINT UNSIGNED NOT NULL,
 turn_id BIGINT UNSIGNED NULL,
 status ENUM('queued','pending_visit','active','completed','cancelled','ineligible') NOT NULL DEFAULT 'queued',
 points_value INT UNSIGNED NOT NULL DEFAULT 0, duration_seconds INT UNSIGNED NOT NULL DEFAULT 0,
 cooldown_seconds INT UNSIGNED NOT NULL DEFAULT 600,
 queue_priority INT NOT NULL DEFAULT 0, queued_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 activated_at DATETIME(6) NULL, scheduled_end_at DATETIME(6) NULL, completed_at DATETIME(6) NULL,
 cooldown_until DATETIME(6) NULL, resolution_reason VARCHAR(255) NULL,
 UNIQUE KEY uq_tc_effect_donation (donation_id),
 KEY idx_tc_effect_queue (team_id,effect_type_id,status,queue_priority,queued_at,id),
 KEY idx_tc_effect_cooldown (team_id,effect_type_id,cooldown_until),
 KEY idx_tc_effect_due (status,scheduled_end_at),
 CONSTRAINT fk_tc_effect_team FOREIGN KEY (event_id,team_id) REFERENCES dh_tc_teams(event_id,id),
 CONSTRAINT fk_tc_effect_type FOREIGN KEY (event_id,effect_type_id) REFERENCES dh_tc_effect_types(event_id,id),
 CONSTRAINT fk_tc_effect_donation FOREIGN KEY (event_id,donation_id) REFERENCES dh_tc_donations(event_id,id),
 CONSTRAINT fk_tc_effect_turn FOREIGN KEY (team_id,turn_id) REFERENCES dh_tc_turns(team_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_access (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 event_id BIGINT UNSIGNED NOT NULL, team_id BIGINT UNSIGNED NULL, user_id INT UNSIGNED NOT NULL,
 role ENUM('admin','scorer') NOT NULL, revoked_at DATETIME(6) NULL,
 scope_team_id BIGINT UNSIGNED AS (IFNULL(team_id,0)) PERSISTENT,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_tc_access (event_id,user_id,role,scope_team_id),
 CONSTRAINT fk_tc_access_event FOREIGN KEY (event_id) REFERENCES dh_tc_events(id),
 CONSTRAINT fk_tc_access_team FOREIGN KEY (event_id,team_id) REFERENCES dh_tc_teams(event_id,id),
 CONSTRAINT fk_tc_access_user FOREIGN KEY (user_id) REFERENCES dh_users(id) ON DELETE CASCADE,
 CHECK ((role='admin' AND team_id IS NULL) OR (role='scorer' AND team_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS dh_tc_event_log (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 event_id BIGINT UNSIGNED NOT NULL, team_id BIGINT UNSIGNED NULL, actor_user_id INT UNSIGNED NULL,
 action VARCHAR(80) NOT NULL, details JSON NULL,
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 KEY idx_tc_log_event (event_id,id),
 CONSTRAINT fk_tc_log_event FOREIGN KEY (event_id) REFERENCES dh_tc_events(id),
 CONSTRAINT fk_tc_log_team FOREIGN KEY (event_id,team_id) REFERENCES dh_tc_teams(event_id,id),
 CONSTRAINT fk_tc_log_user FOREIGN KEY (actor_user_id) REFERENCES dh_users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Winner team membership is validated in the event-finalization transaction.
-- Event creation service must seed the three effect types per event in the same transaction.
