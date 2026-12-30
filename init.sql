CREATE TABLE users (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    email VARCHAR(255) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin', 'student') NOT NULL DEFAULT 'student',
    language VARCHAR(5) NOT NULL DEFAULT 'fr',
    dyslexic_mode BOOLEAN NOT NULL DEFAULT FALSE,
    time_zone VARCHAR(64) NOT NULL DEFAULT 'Europe/Paris',
    activation_token VARCHAR(64) UNIQUE DEFAULT NULL, -- SHA-256 of the emailed token
    totp VARCHAR(32) DEFAULT NULL,
    last_login_at TIMESTAMP NULL DEFAULT NULL,
    inactivity_warned_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE password_reset_tokens (
    token_hash CHAR(64) PRIMARY KEY,
    user_id UUID NOT NULL,
    expires_at BIGINT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_password_reset_tokens_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE universities (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    name VARCHAR(255) NOT NULL,
    domains TEXT NOT NULL
);

CREATE TABLE promotions (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    name VARCHAR(255) NOT NULL,
    status ENUM('pending', 'active') DEFAULT 'pending',
    university_id UUID NOT NULL,
    description VARCHAR(500) DEFAULT NULL,
    visibility ENUM('hidden', 'visible') NOT NULL DEFAULT 'hidden',
    join_policy ENUM('open', 'invite', 'request') NOT NULL DEFAULT 'invite',
    join_requests_notified_at TIMESTAMP NULL DEFAULT NULL,
    empty_since TIMESTAMP NULL DEFAULT NULL,
    announcement_text TEXT DEFAULT NULL,
    announcement_enabled BOOLEAN DEFAULT FALSE,
    created_by UUID DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT promotions_university_fk FOREIGN KEY (university_id) REFERENCES universities(id) ON DELETE RESTRICT
);

CREATE TABLE promotion_members (
    promotion_id UUID NOT NULL,
    user_id UUID NOT NULL,
    role ENUM('member', 'ambassador') NOT NULL DEFAULT 'member',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (promotion_id, user_id),
    KEY (user_id),
    FOREIGN KEY (promotion_id) REFERENCES promotions(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE join_requests (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    promotion_id UUID NOT NULL,
    user_id UUID NOT NULL,
    status ENUM('pending', 'approved', 'rejected') DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    decided_at TIMESTAMP DEFAULT NULL,
    decided_by UUID DEFAULT NULL,
    UNIQUE (promotion_id, user_id),
    FOREIGN KEY (promotion_id) REFERENCES promotions(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE invitations (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    email VARCHAR(255) NOT NULL,
    promotion_id UUID NOT NULL,
    token VARCHAR(64) UNIQUE NOT NULL, -- SHA-256 of the emailed token
    is_used BOOLEAN DEFAULT FALSE,
    expires_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (promotion_id) REFERENCES promotions(id) ON DELETE CASCADE
);

CREATE TABLE folders (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    parent_id UUID DEFAULT NULL,
    promotion_id UUID NOT NULL,
    name VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (promotion_id) REFERENCES promotions(id) ON DELETE CASCADE
);

CREATE TABLE files (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    user_id UUID,
    promotion_id UUID NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    file_type VARCHAR(255) NOT NULL,
    folder_id UUID DEFAULT NULL,
    status ENUM('pending', 'approved') DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    storage_backend ENUM('local', 's3') NOT NULL DEFAULT 'local',
    processing_status ENUM('uploaded', 'scanning', 'clean', 'infected', 'failed') NOT NULL DEFAULT 'clean',
    size_bytes BIGINT UNSIGNED NULL,
    sha256 CHAR(64) NULL,
    processed_at TIMESTAMP NULL,
    CONSTRAINT fk_files_folder FOREIGN KEY (folder_id) REFERENCES folders(id) ON DELETE SET NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (promotion_id) REFERENCES promotions(id) ON DELETE CASCADE
);

CREATE TABLE logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id UUID DEFAULT NULL,
    user_email VARCHAR(255) DEFAULT NULL,
    action VARCHAR(255) NOT NULL,
    status ENUM('success', 'failure') NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    details VARCHAR(500) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE jobs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    type VARCHAR(32) NOT NULL,
    file_id UUID NULL,
    payload JSON NULL,
    status ENUM('queued', 'running', 'done', 'failed') NOT NULL DEFAULT 'queued',
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    run_after TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_until TIMESTAMP NULL,
    last_error VARCHAR(500) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_queue (status, run_after)
);

-- Attempts counted by RateLimitRepository.
CREATE TABLE rate_limits (
    limit_key CHAR(64) PRIMARY KEY,
    hits INT UNSIGNED NOT NULL,
    expires_at BIGINT NOT NULL,
    INDEX idx_rate_limits_expires_at (expires_at)
);

-- Devices that stay signed in (RememberTokenRepository).
CREATE TABLE remember_tokens (
    token_hash CHAR(64) PRIMARY KEY,
    user_id UUID NOT NULL,
    auth_fingerprint CHAR(64) NOT NULL,
    expires_at BIGINT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_remember_tokens_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Codes sent by email to confirm a sign-in (LoginCodeRepository).
CREATE TABLE login_codes (
    user_id UUID PRIMARY KEY,
    code_hash VARCHAR(255) NOT NULL,
    expires_at BIGINT NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Authentication app of an account (MfaRepository). secret is encrypted with MFA_KEY; last_step is the last code used.
CREATE TABLE user_totp (
    user_id UUID PRIMARY KEY,
    secret VARCHAR(255) NOT NULL,
    last_step BIGINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE recovery_codes (
    user_id UUID NOT NULL,
    code_hash CHAR(64) NOT NULL,
    PRIMARY KEY (user_id, code_hash),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Passkeys of an account (MfaRepository). credential is the public key and its usage counter; it holds no secret.
CREATE TABLE passkeys (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    user_id UUID NOT NULL,
    credential_hash CHAR(64) NOT NULL UNIQUE,
    credential TEXT NOT NULL,
    name VARCHAR(50) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME DEFAULT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE settings (
    setting_key VARCHAR(255) UNIQUE NOT NULL PRIMARY KEY ,
    value TEXT NOT NULL
);

INSERT INTO settings (setting_key, value)
VALUES ('db_version', '3'), ('announcement_text', 'Bienvenue sur CampusDrive !'), ('announcement_enabled', 'false');

-- No account is created here: add the first administrator with app/scripts/create-admin.php.
