CREATE DATABASE IF NOT EXISTS permitting_licensing
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE permitting_licensing;

CREATE TABLE IF NOT EXISTS applicants (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    applicant_name VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    phone VARCHAR(40) DEFAULT NULL,
    business_name VARCHAR(180) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    applicant_id BIGINT UNSIGNED DEFAULT NULL UNIQUE,
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'inspector', 'applicant') NOT NULL DEFAULT 'applicant',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_users_applicant FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE SET NULL,
    INDEX idx_users_role_active (role, is_active)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS permits (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    applicant_id BIGINT UNSIGNED NOT NULL,
    permit_number VARCHAR(30) NOT NULL UNIQUE,
    permit_type VARCHAR(60) NOT NULL,
    application_date DATE NOT NULL,
    status ENUM('pending', 'under_review', 'approved', 'denied') NOT NULL DEFAULT 'pending',
    expiration_date DATE DEFAULT NULL,
    description TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_permits_applicant FOREIGN KEY (applicant_id) REFERENCES applicants(id) ON DELETE RESTRICT,
    INDEX idx_permits_applicant_status (applicant_id, status),
    INDEX idx_permits_status_date (status, application_date),
    INDEX idx_permits_expiration (expiration_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS license_types (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    license_type_name VARCHAR(120) NOT NULL UNIQUE,
    description VARCHAR(500) DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS licenses (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    permit_id BIGINT UNSIGNED NOT NULL,
    license_type_id BIGINT UNSIGNED NOT NULL,
    issue_date DATE NOT NULL,
    expiration_date DATE DEFAULT NULL,
    status ENUM('active', 'expired', 'revoked') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_licenses_permit FOREIGN KEY (permit_id) REFERENCES permits(id) ON DELETE CASCADE,
    CONSTRAINT fk_licenses_type FOREIGN KEY (license_type_id) REFERENCES license_types(id) ON DELETE RESTRICT,
    INDEX idx_licenses_permit (permit_id),
    INDEX idx_licenses_type_status (license_type_id, status),
    INDEX idx_licenses_expiration (expiration_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS inspections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    permit_id BIGINT UNSIGNED NOT NULL,
    inspection_date DATE NOT NULL,
    inspector_user_id BIGINT UNSIGNED DEFAULT NULL,
    inspector_name VARCHAR(150) NOT NULL,
    result ENUM('scheduled', 'pass', 'fail') NOT NULL DEFAULT 'scheduled',
    comments TEXT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_inspections_permit FOREIGN KEY (permit_id) REFERENCES permits(id) ON DELETE CASCADE,
    CONSTRAINT fk_inspections_user FOREIGN KEY (inspector_user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_inspections_permit_date (permit_id, inspection_date),
    INDEX idx_inspections_result_date (result, inspection_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED DEFAULT NULL,
    action VARCHAR(80) NOT NULL,
    entity VARCHAR(80) NOT NULL,
    entity_id BIGINT UNSIGNED DEFAULT NULL,
    details TEXT DEFAULT NULL,
    ip_address VARCHAR(45) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_audit_entity (entity, entity_id),
    INDEX idx_audit_user_date (user_id, created_at)
) ENGINE=InnoDB;

CREATE OR REPLACE VIEW permit_overview AS
SELECT p.id, p.permit_number, p.permit_type, p.application_date, p.status,
       p.expiration_date, p.description, p.applicant_id, a.applicant_name,
       a.email AS applicant_email, a.business_name
FROM permits p
JOIN applicants a ON a.id = p.applicant_id;

INSERT IGNORE INTO license_types (license_type_name, description) VALUES
('Business operation', 'License for operating a registered business.'),
('Construction', 'License for construction and building activity.'),
('Event', 'License for a public or private event.'),
('Occupancy', 'Certificate for approved occupancy of a building.');

