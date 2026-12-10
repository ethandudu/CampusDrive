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
        UPDATE settings
        SET value = '3'
        WHERE setting_key = 'db_version';
        SET current_version_number = 3;
    end if;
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
