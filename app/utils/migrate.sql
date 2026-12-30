CREATE TABLE IF NOT EXISTS settings (
    setting_key VARCHAR(255) NOT NULL PRIMARY KEY,
    value TEXT NOT NULL
);

DROP PROCEDURE IF EXISTS campusdrive_migrate;

DELIMITER //

CREATE PROCEDURE campusdrive_migrate()
BEGIN
    DECLARE current_version TEXT DEFAULT NULL;
    DECLARE current_version_number DECIMAL(10, 2);
    DECLARE default_university_id UUID DEFAULT NULL;

    SELECT value
    INTO current_version
    FROM settings
    WHERE setting_key = 'db_version'
    LIMIT 1;

    IF current_version IS NULL THEN
        INSERT INTO settings (setting_key, value)
        VALUES ('db_version', '0');
        SET current_version_number = 0;
    ELSEIF current_version NOT REGEXP '^[0-9]+([.][0-9]+)?$' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Invalid db_version value; expected a numeric version.';
    ELSE
        SET current_version_number = CAST(current_version AS DECIMAL(10, 2));
    END IF;

    IF current_version_number > 3 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Database version is newer than this migration script.';
    END IF;

    IF current_version_number < 1.0 THEN
        ALTER TABLE users
            ADD COLUMN IF NOT EXISTS activation_token VARCHAR(255) DEFAULT NULL AFTER password,
            ADD COLUMN IF NOT EXISTS totp VARCHAR(32) DEFAULT NULL AFTER activation_token;
        ALTER TABLE promotions
            ADD COLUMN IF NOT EXISTS announcement_text TEXT DEFAULT NULL,
            ADD COLUMN IF NOT EXISTS announcement_enabled BOOLEAN DEFAULT FALSE;
        INSERT IGNORE INTO settings(setting_key, value)
        VALUES ('announcement_text', 'Bienvenue sur CampusDrive !'), ('announcement_enabled', 'false');
        UPDATE settings
        SET value = '1.0'
        WHERE setting_key = 'db_version';
        SET current_version_number = 1.0;
    END IF;

    IF current_version_number < 1.1 THEN
        ALTER TABLE logs
            MODIFY COLUMN user_id UUID DEFAULT NULL,
            ADD COLUMN IF NOT EXISTS user_email VARCHAR(255) DEFAULT NULL AFTER user_id,
            ADD COLUMN IF NOT EXISTS action VARCHAR(255) NOT NULL AFTER user_email,
            ADD COLUMN IF NOT EXISTS status ENUM('success', 'failure') NOT NULL AFTER action,
            ADD COLUMN IF NOT EXISTS ip_address VARCHAR(45) NOT NULL AFTER status;
        ALTER TABLE users
            MODIFY COLUMN role ENUM('admin', 'delegate', 'ambassador', 'student') NOT NULL DEFAULT 'student';
        UPDATE users
        SET role = 'ambassador'
        WHERE role = 'delegate';
        ALTER TABLE users
            MODIFY COLUMN role ENUM('admin', 'ambassador', 'student') NOT NULL DEFAULT 'student';
        UPDATE settings
        SET value = '1.1'
        WHERE setting_key = 'db_version';
        SET current_version_number = 1.1;
    END IF;

    IF current_version_number < 2 THEN
        -- Keep log lines when a user is deleted: replace ON DELETE CASCADE with SET NULL.
        SET @logs_fk = (
            SELECT CONSTRAINT_NAME
            FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE()
              AND TABLE_NAME = 'logs'
              AND REFERENCED_TABLE_NAME = 'users'
            LIMIT 1
        );
        IF @logs_fk IS NOT NULL THEN
            SET @drop_fk = CONCAT('ALTER TABLE logs DROP FOREIGN KEY `', @logs_fk, '`');
            PREPARE drop_fk_stmt FROM @drop_fk;
            EXECUTE drop_fk_stmt;
            DEALLOCATE PREPARE drop_fk_stmt;
        END IF;
        ALTER TABLE logs
            ADD CONSTRAINT logs_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL;
        ALTER TABLE files
            MODIFY COLUMN file_type VARCHAR(255) NOT NULL;
        UPDATE settings
        SET value = '2'
        WHERE setting_key = 'db_version';
        SET current_version_number = 2;
    END IF;

    IF current_version_number < 3 THEN
        ALTER TABLE files
            ADD COLUMN IF NOT EXISTS storage_backend   ENUM('local','s3') NOT NULL DEFAULT 'local',
            ADD COLUMN IF NOT EXISTS processing_status ENUM('uploaded','scanning','clean','infected','failed') NOT NULL DEFAULT 'clean',
            ADD COLUMN IF NOT EXISTS size_bytes        BIGINT UNSIGNED NULL,
            ADD COLUMN IF NOT EXISTS sha256            CHAR(64) NULL,
            ADD COLUMN IF NOT EXISTS processed_at      TIMESTAMP NULL;
        CREATE TABLE IF NOT EXISTS jobs (
            id           BIGINT AUTO_INCREMENT PRIMARY KEY,
            type         VARCHAR(32) NOT NULL,
            file_id      UUID NULL,
            payload      JSON NULL,
            status       ENUM('queued','running','done','failed') NOT NULL DEFAULT 'queued',
            attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
            run_after    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            locked_until TIMESTAMP NULL,
            last_error   VARCHAR(500) NULL,
            created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_queue (status, run_after)
        );

        CREATE TABLE IF NOT EXISTS universities (
            id      UUID PRIMARY KEY DEFAULT (UUID()),
            name    VARCHAR(255) NOT NULL,
            domains TEXT NOT NULL
        );
        ALTER TABLE promotions
            ADD COLUMN IF NOT EXISTS university_id UUID DEFAULT NULL AFTER status,
            ADD COLUMN IF NOT EXISTS description   VARCHAR(500) DEFAULT NULL AFTER university_id,
            ADD COLUMN IF NOT EXISTS visibility    ENUM('hidden', 'visible') NOT NULL DEFAULT 'hidden' AFTER description,
            ADD COLUMN IF NOT EXISTS join_policy   ENUM('open', 'invite', 'request') NOT NULL DEFAULT 'invite' AFTER visibility,
            -- When the ambassadors were last emailed about a join request (at most once an hour).
            ADD COLUMN IF NOT EXISTS join_requests_notified_at TIMESTAMP NULL DEFAULT NULL AFTER join_policy,
            -- When the worker first saw the promotion without members (deleted after 30 days).
            ADD COLUMN IF NOT EXISTS empty_since TIMESTAMP NULL DEFAULT NULL AFTER join_requests_notified_at;

        -- Every promotion needs a university: attach the existing ones to a placeholder.
        -- Its name and domains must be filled in after the migration.
        IF EXISTS (SELECT 1 FROM promotions WHERE university_id IS NULL) THEN
            SET default_university_id = (SELECT id FROM universities WHERE name = 'Default university' LIMIT 1);
            IF default_university_id IS NULL THEN
                SET default_university_id = UUID();
                INSERT INTO universities (id, name, domains)
                VALUES (default_university_id, 'Default university', '');
            END IF;
            UPDATE promotions
            SET university_id = default_university_id
            WHERE university_id IS NULL;
        END IF;
        ALTER TABLE promotions
            MODIFY COLUMN university_id UUID NOT NULL;
        -- RESTRICT: deleting a university must never delete its promotions and their files. A key created
        -- with another rule (by an earlier draft of this block) is replaced.
        SET @drop_fk = (
            SELECT CONCAT('ALTER TABLE promotions DROP FOREIGN KEY `', CONSTRAINT_NAME, '`')
            FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE()
              AND TABLE_NAME = 'promotions'
              AND REFERENCED_TABLE_NAME = 'universities'
              AND DELETE_RULE <> 'RESTRICT'
            LIMIT 1
        );
        IF @drop_fk IS NOT NULL THEN
            PREPARE drop_fk_stmt FROM @drop_fk;
            EXECUTE drop_fk_stmt;
            DEALLOCATE PREPARE drop_fk_stmt;
        END IF;
        IF NOT EXISTS (
            SELECT 1
            FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE()
              AND TABLE_NAME = 'promotions'
              AND REFERENCED_TABLE_NAME = 'universities'
        ) THEN
            ALTER TABLE promotions
                ADD CONSTRAINT promotions_university_fk FOREIGN KEY (university_id) REFERENCES universities(id) ON DELETE RESTRICT;
        END IF;

        CREATE TABLE IF NOT EXISTS promotion_members (
            promotion_id UUID NOT NULL,
            user_id      UUID NOT NULL,
            role         ENUM('member', 'ambassador') NOT NULL DEFAULT 'member',
            created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (promotion_id, user_id),
            KEY (user_id),
            FOREIGN KEY (promotion_id) REFERENCES promotions(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        );
        CREATE TABLE IF NOT EXISTS join_requests (
            id           UUID PRIMARY KEY DEFAULT (UUID()),
            promotion_id UUID NOT NULL,
            user_id      UUID NOT NULL,
            status       ENUM('pending', 'approved', 'rejected') DEFAULT 'pending',
            created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            decided_at   TIMESTAMP NULL DEFAULT NULL,
            decided_by   UUID DEFAULT NULL,
            UNIQUE (promotion_id, user_id),
            FOREIGN KEY (promotion_id) REFERENCES promotions(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        );

        -- The ambassador role moves from users to promotion_members: copy it before removing it. On a run
        -- interrupted after users.promotion_id was dropped (below), the memberships are already copied.
        IF EXISTS (
            SELECT 1
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'users'
              AND COLUMN_NAME = 'promotion_id'
        ) THEN
            INSERT IGNORE INTO promotion_members (promotion_id, user_id, role)
            SELECT promotion_id, id, IF(role = 'ambassador', 'ambassador', 'member')
            FROM users
            WHERE promotion_id IS NOT NULL;
        END IF;
        -- A promotion left without an ambassador gets its creator as ambassador, if the account still exists.
        -- This also covers a student who requested a promotion from the settings page: the admin approval
        -- did not change their role, so they were copied above as a mere member.
        INSERT INTO promotion_members (promotion_id, user_id, role)
        SELECT p.id, p.created_by, 'ambassador'
        FROM promotions p
        JOIN users u ON u.id = p.created_by
        WHERE NOT EXISTS (
            SELECT 1
            FROM promotion_members m
            WHERE m.promotion_id = p.id
              AND m.role = 'ambassador'
        )
        ON DUPLICATE KEY UPDATE role = 'ambassador';
        UPDATE users
        SET role = 'student'
        WHERE role = 'ambassador';
        ALTER TABLE users
            MODIFY COLUMN role ENUM('admin', 'student') NOT NULL DEFAULT 'student';
        -- promotion_members now holds every membership (copied above): users.promotion_id goes, with its
        -- foreign key (named fk_users_promotion by init.sql, but looked up in case it was created unnamed).
        IF EXISTS (
            SELECT 1
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'users'
              AND COLUMN_NAME = 'promotion_id'
        ) THEN
            SET @drop_fk = (
                SELECT CONCAT('ALTER TABLE users DROP FOREIGN KEY `', k.CONSTRAINT_NAME, '`')
                FROM information_schema.KEY_COLUMN_USAGE k
                WHERE k.TABLE_SCHEMA = DATABASE()
                  AND k.TABLE_NAME = 'users'
                  AND k.COLUMN_NAME = 'promotion_id'
                  AND k.REFERENCED_TABLE_NAME = 'promotions'
                LIMIT 1
            );
            IF @drop_fk IS NOT NULL THEN
                PREPARE drop_fk_stmt FROM @drop_fk;
                EXECUTE drop_fk_stmt;
                DEALLOCATE PREPARE drop_fk_stmt;
            END IF;
            ALTER TABLE users
                DROP COLUMN promotion_id;
        END IF;

        -- Last successful sign-in: an account inactive for 12 months is deleted. The accounts that exist
        -- before this version count their 12 months from the migration.
        ALTER TABLE users
            ADD COLUMN IF NOT EXISTS last_login_at TIMESTAMP NULL DEFAULT NULL AFTER totp,
            -- When the account was told it will be deleted for inactivity (cleared by a sign-in).
            ADD COLUMN IF NOT EXISTS inactivity_warned_at TIMESTAMP NULL DEFAULT NULL AFTER last_login_at;
        UPDATE users
        SET last_login_at = CURRENT_TIMESTAMP
        WHERE last_login_at IS NULL;

        -- The site in the OpenDyslexic font.
        ALTER TABLE users
            ADD COLUMN IF NOT EXISTS dyslexic_mode BOOLEAN NOT NULL DEFAULT FALSE AFTER language;

        -- The time zone the dates are shown in; they are stored in UTC.
        ALTER TABLE users
            ADD COLUMN IF NOT EXISTS time_zone VARCHAR(64) NOT NULL DEFAULT 'Europe/Paris' AFTER dyslexic_mode;

        -- What an action concerned, beyond the account that performed it (membership changes).
        ALTER TABLE logs
            ADD COLUMN IF NOT EXISTS details VARCHAR(500) DEFAULT NULL AFTER ip_address;

        -- Invitations expire. Those sent before this version had no end date: they expire now.
        ALTER TABLE invitations
            ADD COLUMN IF NOT EXISTS expires_at TIMESTAMP NULL DEFAULT NULL AFTER is_used;
        UPDATE invitations
        SET expires_at = CURRENT_TIMESTAMP
        WHERE expires_at IS NULL;
        ALTER TABLE invitations
            MODIFY expires_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP;

        -- Activation and invitation tokens are stored hashed; the activation links already sent keep working.
        -- A hash looks like a token: the version is written in the same transaction, so that a run interrupted
        -- before it, then started again, hashes nothing twice. Keep this last.
        START TRANSACTION;
        UPDATE users
        SET activation_token = SHA2(activation_token, 256)
        WHERE activation_token IS NOT NULL;
        UPDATE invitations
        SET token = SHA2(token, 256);
        UPDATE settings
        SET value = '3'
        WHERE setting_key = 'db_version';
        COMMIT;
        SET current_version_number = 3;
    END IF;
END//

DELIMITER ;

CALL campusdrive_migrate();
DROP PROCEDURE campusdrive_migrate;

CREATE TABLE IF NOT EXISTS password_reset_tokens (
    token_hash CHAR(64) PRIMARY KEY,
    user_id UUID NOT NULL,
    expires_at BIGINT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_password_reset_tokens_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Attempts counted by RateLimitRepository.
CREATE TABLE IF NOT EXISTS rate_limits (
    limit_key CHAR(64) PRIMARY KEY,
    hits INT UNSIGNED NOT NULL,
    expires_at BIGINT NOT NULL,
    INDEX idx_rate_limits_expires_at (expires_at)
);

-- Devices that stay signed in (RememberTokenRepository).
CREATE TABLE IF NOT EXISTS remember_tokens (
    token_hash CHAR(64) PRIMARY KEY,
    user_id UUID NOT NULL,
    auth_fingerprint CHAR(64) NOT NULL,
    expires_at BIGINT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_remember_tokens_user_id (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Codes sent by email to confirm a sign-in (LoginCodeRepository).
CREATE TABLE IF NOT EXISTS login_codes (
    user_id UUID PRIMARY KEY,
    code_hash VARCHAR(255) NOT NULL,
    expires_at BIGINT NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Authentication app of an account (MfaRepository). secret is encrypted with MFA_KEY; last_step is the last code used.
CREATE TABLE IF NOT EXISTS user_totp (
    user_id UUID PRIMARY KEY,
    secret VARCHAR(255) NOT NULL,
    last_step BIGINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS recovery_codes (
    user_id UUID NOT NULL,
    code_hash CHAR(64) NOT NULL,
    PRIMARY KEY (user_id, code_hash),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Passkeys of an account (MfaRepository). credential is the public key and its usage counter; it holds no secret.
CREATE TABLE IF NOT EXISTS passkeys (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    user_id UUID NOT NULL,
    credential_hash CHAR(64) NOT NULL UNIQUE,
    credential TEXT NOT NULL,
    name VARCHAR(50) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_used_at DATETIME DEFAULT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
