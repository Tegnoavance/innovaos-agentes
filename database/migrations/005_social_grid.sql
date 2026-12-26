-- Fase 4. Importar después de 004_seo_articles.sql.
SET NAMES utf8mb4;
CREATE TABLE social_calendars (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 month TINYINT UNSIGNED NOT NULL CHECK(month BETWEEN 1 AND 12), year SMALLINT UNSIGNED NOT NULL CHECK(year BETWEEN 2020 AND 2100),
 objective TEXT NOT NULL, organic_percent TINYINT UNSIGNED NOT NULL CHECK(organic_percent BETWEEN 0 AND 100),
 piece_count TINYINT UNSIGNED NOT NULL CHECK(piece_count BETWEEN 12 AND 30),
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY(business_id,id),
 FOREIGN KEY(business_id) REFERENCES businesses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE social_posts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, business_id BIGINT UNSIGNED NOT NULL,
 calendar_id BIGINT UNSIGNED NOT NULL, approval_id BIGINT UNSIGNED NOT NULL UNIQUE,
 post_date DATE NOT NULL, network ENUM('Facebook','Instagram','Ambos') NOT NULL,
 type ENUM('organico','pauta') NOT NULL, format ENUM('Post 4:5','Carrusel','Reel','Historia') NOT NULL,
 objective TEXT NOT NULL, hook TEXT NOT NULL, copy TEXT NOT NULL, cta TEXT NOT NULL, hashtags TEXT NOT NULL,
 freepik_query TEXT NOT NULL, visual_brief TEXT NOT NULL,
 status ENUM('pending','approved') NOT NULL DEFAULT 'pending', version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 INDEX(business_id,calendar_id,post_date),
 FOREIGN KEY(business_id,calendar_id) REFERENCES social_calendars(business_id,id) ON DELETE CASCADE,
 FOREIGN KEY(business_id) REFERENCES businesses(id) ON DELETE CASCADE,
 FOREIGN KEY(approval_id) REFERENCES approvals_queue(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
