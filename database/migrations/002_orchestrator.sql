-- Fase 1. Importar una sola vez después de 001_core.sql. Horas UTC.
SET NAMES utf8mb4;
CREATE TABLE orchestrator_logs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 event VARCHAR(100) NOT NULL,
 source_agent VARCHAR(50) NOT NULL,
 triggered_agents JSON NOT NULL,
 payload JSON NOT NULL,
 status ENUM('queued','partial','skipped') NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX (business_id, id),
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
