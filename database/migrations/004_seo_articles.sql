-- Fase 3. Importar una vez después de 003_news_radar.sql. Fechas UTC.
SET NAMES utf8mb4;
CREATE TABLE seo_articles (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 business_id BIGINT UNSIGNED NOT NULL,
 approval_id BIGINT UNSIGNED NOT NULL UNIQUE,
 focus_keyword VARCHAR(190) NOT NULL,
 secondary_keywords JSON NOT NULL,
 seo_title VARCHAR(300) NOT NULL,
 meta_description VARCHAR(500) NOT NULL,
 slug VARCHAR(200) NOT NULL,
 h1_title VARCHAR(300) NOT NULL,
 html_content MEDIUMTEXT NOT NULL,
 internal_links_json JSON NOT NULL,
 image_prompts_json JSON NOT NULL,
 rankmath_score TINYINT UNSIGNED NOT NULL CHECK (rankmath_score BETWEEN 0 AND 100),
 rankmath_checklist_json JSON NOT NULL,
 wp_post_id BIGINT UNSIGNED NULL,
 status ENUM('pending_approval','queued','sending','draft','failed') NOT NULL DEFAULT 'pending_approval',
 error_message VARCHAR(500) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 INDEX (business_id,status,id),
 FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE,
 FOREIGN KEY (approval_id) REFERENCES approvals_queue(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
