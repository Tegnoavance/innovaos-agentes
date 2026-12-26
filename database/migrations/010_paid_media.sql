-- Fase 9. Importar una vez después de 009_copywriting.sql.
SET NAMES utf8mb4;
CREATE TABLE ad_campaigns_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 platform ENUM('meta','google') NOT NULL,
 title VARCHAR(190) NOT NULL,
 structure_json JSON NOT NULL,
 suggested_daily_budget DECIMAL(12,2) NOT NULL,
 status ENUM('draft','invalid') NOT NULL DEFAULT 'draft',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX(business_id,platform,id),
 FOREIGN KEY(business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE ad_audit_uploads (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 platform ENUM('meta','google') NOT NULL,
 original_name VARCHAR(190) NOT NULL,
 csv_content MEDIUMTEXT NOT NULL,
 target_cpa DECIMAL(12,2) NOT NULL,
 recommendations_json JSON NULL,
 status ENUM('queued','completed') NOT NULL DEFAULT 'queued',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX(business_id,platform,id),
 FOREIGN KEY(business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO agents_config (business_id,agent_key,display_name,system_prompt)
 SELECT id,'meta_ads','Meta Ads (Agente 7)','Propón campañas en español; toda acción externa requiere aprobación humana.' FROM businesses;
INSERT INTO agents_config (business_id,agent_key,display_name,system_prompt)
 SELECT id,'google_ads','Google Ads (Agente 8)','Propón campañas en español; toda acción externa requiere aprobación humana.' FROM businesses;
