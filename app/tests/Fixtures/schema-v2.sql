-- Schema of a version 2 database (init.sql on main before the S3 work), used by MigrationTest
-- to check that utils/migrate.sql upgrades it. Do not update it with later changes.

CREATE TABLE users (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    email VARCHAR(255) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin', 'ambassador', 'student') NOT NULL DEFAULT 'student',
    language VARCHAR(5) NOT NULL DEFAULT 'fr',
    promotion_id UUID DEFAULT NULL,
    activation_token VARCHAR(64) UNIQUE DEFAULT NULL,
    totp VARCHAR(32) DEFAULT NULL,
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

CREATE TABLE promotions (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    name VARCHAR(255) NOT NULL,
    status ENUM('pending', 'active') DEFAULT 'pending',
    announcement_text TEXT DEFAULT NULL,
    announcement_enabled BOOLEAN DEFAULT FALSE,
    created_by UUID DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

ALTER TABLE users
    ADD CONSTRAINT fk_users_promotion
    FOREIGN KEY (promotion_id) REFERENCES promotions(id) ON DELETE SET NULL;

CREATE TABLE invitations (
    id UUID PRIMARY KEY DEFAULT (UUID()),
    email VARCHAR(255) NOT NULL,
    promotion_id UUID NOT NULL,
    token VARCHAR(64) UNIQUE NOT NULL,
    is_used BOOLEAN DEFAULT FALSE,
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
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE settings (
    setting_key VARCHAR(255) UNIQUE NOT NULL PRIMARY KEY ,
    value TEXT NOT NULL
);

INSERT INTO settings (setting_key, value)
VALUES ('db_version', '2'), ('announcement_text', 'Bienvenue sur CampusDrive !'), ('announcement_enabled', 'false');

INSERT INTO users (email, password, role)
VALUES ('admin@campusdrive.fr', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'admin');