-- Fase 11. Importar una sola vez después de 011_crm_bridge.sql. Semanas UTC, fin exclusivo.
SET NAMES utf8mb4;
UPDATE agents_config SET display_name='Analista de Métricas (Agente 11)'
 WHERE agent_key='analytics' AND display_name='Analítica';
CREATE TABLE analytics_snapshots (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 period_start DATE NOT NULL,
 period_end DATE NOT NULL,
 currency CHAR(3) NOT NULL,
 ga4_visits BIGINT UNSIGNED NULL,
 ads_spend DECIMAL(14,2) NULL,
 leads BIGINT UNSIGNED NULL,
 close_rate DECIMAL(7,4) NULL,
 estimated_revenue DECIMAL(14,2) NULL,
 email_sent BIGINT UNSIGNED NULL,
 email_opens BIGINT UNSIGNED NULL,
 email_clicks BIGINT UNSIGNED NULL,
 source_json JSON NOT NULL,
 notes TEXT NOT NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY(business_id,period_start),
 UNIQUE KEY(business_id,id),
 FOREIGN KEY(business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE analytics_reports (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 snapshot_id BIGINT UNSIGNED NOT NULL,
 input_hash CHAR(64) NOT NULL,
 executive_diagnosis TEXT NOT NULL,
 priority_actions JSON NOT NULL,
 input_json JSON NOT NULL,
 forwarded_json JSON NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY(business_id,snapshot_id,input_hash),
 INDEX(business_id,id),
 FOREIGN KEY(business_id,snapshot_id) REFERENCES analytics_snapshots(business_id,id) ON DELETE CASCADE,
 FOREIGN KEY(business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
