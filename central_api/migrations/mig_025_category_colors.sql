-- Migration: mig_025_category_colors.sql
-- Category-Scoped Colors (colors with no rows here remain Global across all categories)

CREATE TABLE IF NOT EXISTS category_colors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NOT NULL,
    color_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_category_color (category_id, color_id),
    INDEX idx_cc_color_id (color_id),
    CONSTRAINT fk_category_colors_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE,
    CONSTRAINT fk_category_colors_color FOREIGN KEY (color_id) REFERENCES colors(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
