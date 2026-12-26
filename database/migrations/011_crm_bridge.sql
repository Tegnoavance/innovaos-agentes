-- Fase 10. Importar una sola vez después de 010_paid_media.sql. Fechas UTC.
SET NAMES utf8mb4;
-- Conserva activación, proveedor, modelo, instrucciones y nombres personalizados.
UPDATE agents_config SET display_name='Inteligencia Comercial / CRM Dual (Agente 10)'
 WHERE agent_key='sales' AND display_name='Ventas';
CREATE TABLE crm_records (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 crm_source ENUM('whatsapp_crm','business_crm') NOT NULL,
 external_id VARCHAR(190) COLLATE utf8mb4_bin NOT NULL,
 contact_name VARCHAR(190) NOT NULL DEFAULT '',
 email VARCHAR(190) NOT NULL DEFAULT '',
 phone VARCHAR(80) NOT NULL DEFAULT '',
 stage VARCHAR(190) NOT NULL DEFAULT '',
 opportunity_status ENUM('open','won','lost') NOT NULL DEFAULT 'open',
 amount DECIMAL(14,2) NOT NULL DEFAULT 0,
 currency VARCHAR(10) NOT NULL DEFAULT '',
 conversation MEDIUMTEXT NOT NULL,
 loss_reason TEXT NOT NULL,
 last_activity_at DATETIME NOT NULL,
 source_updated_at DATETIME NOT NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY(business_id,crm_source,external_id),
 UNIQUE KEY(business_id,id),
 INDEX(business_id,last_activity_at),
 INDEX(business_id,opportunity_status,last_activity_at),
 FOREIGN KEY(business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE crm_insights (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 week_start DATE NOT NULL,
 week_end DATE NOT NULL,
 top_objections JSON NOT NULL,
 real_faqs JSON NOT NULL,
 followup_suggestions JSON NOT NULL,
 source_snapshot JSON NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY(business_id,week_start),
 FOREIGN KEY(business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
