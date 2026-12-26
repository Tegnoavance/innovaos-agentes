-- Fase 8. Importar una vez después de 008_strategy_research.sql.
SET NAMES utf8mb4;
CREATE TABLE copy_assets (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 commercial_plan_id BIGINT UNSIGNED NOT NULL,
 type ENUM('landing_page','ads_ab','video_script','whatsapp_followup') NOT NULL,
 title VARCHAR(190) NOT NULL,
 brief TEXT NOT NULL,
 offer_snapshot JSON NOT NULL,
 content JSON NOT NULL,
 export_html MEDIUMTEXT NOT NULL,
 status ENUM('draft','reviewed') NOT NULL DEFAULT 'draft',
 version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 INDEX (business_id,created_at),
 FOREIGN KEY (business_id,commercial_plan_id) REFERENCES commercial_plans(business_id,id),
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
