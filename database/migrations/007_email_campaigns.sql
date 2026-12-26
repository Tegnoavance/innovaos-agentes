-- Fase 6. Importar una vez después de 006_media_assets.sql. Fechas UTC.
SET NAMES utf8mb4;
CREATE TABLE email_campaigns (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 approval_id BIGINT UNSIGNED NOT NULL UNIQUE,
 type ENUM('newsletter','promo','secuencia') NOT NULL,
 origin ENUM('blog','news','offer') NOT NULL,
 source_id BIGINT UNSIGNED NULL,
 source_json JSON NOT NULL,
 subjects_json JSON NOT NULL,
 chosen_subject VARCHAR(300) NOT NULL,
 preheader VARCHAR(500) NOT NULL,
 html_body MEDIUMTEXT NOT NULL,
 utm_params JSON NOT NULL,
 media_asset_id BIGINT UNSIGNED NULL,
 image_hash CHAR(64) NULL,
 recipients_json JSON NULL,
 transport_hash CHAR(64) NULL,
 next_recipient INT UNSIGNED NOT NULL DEFAULT 0,
 sent_count INT UNSIGNED NOT NULL DEFAULT 0,
 version INT UNSIGNED NOT NULL DEFAULT 1,
 status ENUM('pending_approval','queued','sending','sent','failed') NOT NULL DEFAULT 'pending_approval',
 error_message VARCHAR(500) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 INDEX (business_id,status,id),
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE,
 FOREIGN KEY (approval_id) REFERENCES approvals_queue(id),
 FOREIGN KEY (media_asset_id) REFERENCES media_assets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE email_subscribers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 email VARCHAR(190) NOT NULL,
 name VARCHAR(190) NOT NULL DEFAULT '',
 status ENUM('active','unsubscribed') NOT NULL DEFAULT 'active',
 consent_note VARCHAR(500) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY (business_id,email),
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
