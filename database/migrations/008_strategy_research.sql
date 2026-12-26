-- Fase 7. Importar una vez después de 007_email_campaigns.sql. UTC.
SET NAMES utf8mb4;
CREATE TABLE market_research_reports (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 niche TEXT NOT NULL, trends JSON NOT NULL, pains JSON NOT NULL, keywords JSON NOT NULL,
 angles JSON NOT NULL, opportunities JSON NOT NULL, sources JSON NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY (business_id,id),
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE commercial_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 research_report_id BIGINT UNSIGNED NOT NULL, approval_id BIGINT UNSIGNED NOT NULL,
 month CHAR(7) NOT NULL, goals TEXT NOT NULL, hook_offer TEXT NOT NULL,
 focus_services JSON NOT NULL, key_messages JSON NOT NULL, objections JSON NOT NULL,
 weekly_priorities JSON NOT NULL, is_active_plan TINYINT(1) NOT NULL DEFAULT 0,
 version INT UNSIGNED NOT NULL DEFAULT 1, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY (business_id,id), UNIQUE KEY (approval_id), INDEX (business_id,is_active_plan,month),
 FOREIGN KEY (business_id,research_report_id) REFERENCES market_research_reports(business_id,id),
 FOREIGN KEY (approval_id) REFERENCES approvals_queue(id),
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
