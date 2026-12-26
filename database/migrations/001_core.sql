-- InnovaOS Fase 0. Importar una sola vez sobre una base vacía. Horas UTC.
SET NAMES utf8mb4;
CREATE TABLE users (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(150) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
 failed_logins INT UNSIGNED NOT NULL DEFAULT 0, locked_until DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE businesses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_user_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(150) NOT NULL, industry VARCHAR(190) NOT NULL DEFAULT '',
 country VARCHAR(100) NOT NULL DEFAULT '', currency CHAR(3) NOT NULL DEFAULT 'USD',
 voice_tone TEXT NULL, restrictions TEXT NULL, services TEXT NULL, prices TEXT NULL,
 ideal_customer TEXT NULL, objections TEXT NULL, onboarding_step TINYINT UNSIGNED NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (owner_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE business_knowledge (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(190) NOT NULL, source_type VARCHAR(20) NOT NULL, source_url TEXT NULL,
 content MEDIUMTEXT NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX (business_id), FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE business_integrations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 integration_type VARCHAR(30) NOT NULL,
 credentials_encrypted MEDIUMTEXT NOT NULL COMMENT 'AES-256-CBC + HMAC SHA-256, IV aleatorio; nunca texto plano',
 test_status ENUM('untested','ok','error') NOT NULL DEFAULT 'untested', tested_at DATETIME NULL,
 UNIQUE KEY (business_id, integration_type), FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE agents_config (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 agent_key VARCHAR(50) NOT NULL, display_name VARCHAR(100) NOT NULL,
 is_active TINYINT(1) NOT NULL DEFAULT 0,
 provider ENUM('openai','anthropic') NOT NULL DEFAULT 'openai', model_id VARCHAR(190) NOT NULL DEFAULT '',
 system_prompt TEXT NOT NULL, max_monthly_usd DECIMAL(12,6) NOT NULL DEFAULT 10,
 UNIQUE KEY (business_id, agent_key), UNIQUE KEY (business_id, id),
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE agent_jobs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 agent_key VARCHAR(50) NOT NULL, job_type ENUM('agent','knowledge_url','knowledge_pdf','connection_test') NOT NULL DEFAULT 'agent',
 payload JSON NOT NULL, status ENUM('pending','processing','completed','failed') NOT NULL DEFAULT 'pending',
 result JSON NULL, attempts INT UNSIGNED NOT NULL DEFAULT 0,
 locked_at DATETIME NULL, finished_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX (status, id), INDEX (business_id, id),
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE approvals_queue (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 agent_key VARCHAR(50) NOT NULL, title VARCHAR(190) NOT NULL, payload JSON NOT NULL,
 status ENUM('pending','changes_requested','approved','rejected') NOT NULL DEFAULT 'pending',
 review_notes TEXT NULL, reviewed_by BIGINT UNSIGNED NULL, reviewed_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX (business_id, status), FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE,
 FOREIGN KEY (reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE token_usage_logs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 agent_config_id BIGINT UNSIGNED NOT NULL, provider VARCHAR(30) NOT NULL, model_id VARCHAR(190) NOT NULL,
 input_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0, output_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
 cost_usd DECIMAL(14,8) NOT NULL DEFAULT 0, is_estimated TINYINT(1) NOT NULL DEFAULT 1,
 status ENUM('reserved','completed','failed') NOT NULL DEFAULT 'reserved',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX (business_id, agent_config_id, created_at),
 FOREIGN KEY (business_id, agent_config_id) REFERENCES agents_config(business_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE orchestrator_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(190) NOT NULL, is_active TINYINT(1) NOT NULL DEFAULT 0,
 trigger_config JSON NOT NULL, actions_config JSON NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO users (id, name, email, password_hash) VALUES (1, 'Administrador', 'admin@innovasistems.local', '!CONFIGURAR_POR_CONSOLA');
INSERT INTO businesses (id, owner_user_id, name) VALUES (1, 1, 'Innovasistems');
INSERT INTO agents_config (business_id, agent_key, display_name, system_prompt) VALUES
 (1,'content','Contenido','Crea contenido en español respetando las restricciones del negocio.'),
 (1,'seo','SEO','Asiste con SEO respetando las restricciones del negocio.'),
 (1,'wordpress','WordPress','Prepara borradores para WordPress. Publicar exige aprobación humana.'),
 (1,'social','Redes sociales','Prepara borradores para redes sociales.'),
 (1,'design','Diseño','Asiste con diseño y recursos visuales.'),
 (1,'email','Email marketing','Prepara campañas. Enviar exige aprobación humana.'),
 (1,'whatsapp','WhatsApp','Prepara respuestas. Enviar exige aprobación humana.'),
 (1,'sales','Ventas','Asiste en ventas sin ejecutar acciones externas sin aprobación.'),
 (1,'support','Atención al cliente','Prepara respuestas de atención al cliente.'),
 (1,'analytics','Analítica','Analiza los datos autorizados del negocio.'),
 (1,'research','Investigación','Investiga con fuentes verificables.'),
 (1,'strategy','Estrategia','Propone estrategias para el negocio.'),
 (1,'orchestrator','Orquestador','Coordina agentes. Toda acción externa exige estado approved en approvals_queue.');
