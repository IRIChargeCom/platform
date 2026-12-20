-- =====================================================================
-- Migration 024: Product Naming Phase 2 (SEO Full Name + Berelian <=50)
-- Non-destructive schema additions with safe NULL/default values.
-- Legacy categories (1=دمپایی و صندل, 2=کفش, 6=چکمه و بوت) and all
-- existing product_variants rows remain completely untouched.
-- =====================================================================

-- 1. Categories: SEO title prefix & short 1-word Berelian prefix
ALTER TABLE `categories`
    ADD COLUMN IF NOT EXISTS `title_prefix` VARCHAR(100) NULL DEFAULT NULL AFTER `name`,
    ADD COLUMN IF NOT EXISTS `short_prefix` VARCHAR(30) NULL DEFAULT NULL AFTER `title_prefix`;

-- 2. Brands: Short name for Berelian & toggle for showing brand in SEO title
ALTER TABLE `brands`
    ADD COLUMN IF NOT EXISTS `short_name` VARCHAR(40) NULL DEFAULT NULL AFTER `name`,
    ADD COLUMN IF NOT EXISTS `show_in_title` TINYINT(1) NOT NULL DEFAULT 1 AFTER `short_name`;

-- 3. Product Variants: Dedicated <=50-char accounting name for Berelian sync
-- Existing rows stay NULL so the sync pipeline falls back to full_name.
ALTER TABLE `product_variants`
    ADD COLUMN IF NOT EXISTS `accounting_name` VARCHAR(50) NULL DEFAULT NULL AFTER `full_name`;

-- 4. Safe initial metadata ONLY for non-legacy categories & generic brand IR
-- (Legacy categories 1, 2, 6 intentionally stay NULL.)
UPDATE `categories`
SET `title_prefix` = 'کیف', `short_prefix` = 'کیف'
WHERE `id` = 7 AND `title_prefix` IS NULL AND `short_prefix` IS NULL;

UPDATE `categories`
SET `title_prefix` = 'کوله‌پشتی', `short_prefix` = 'کوله'
WHERE `id` = 16 AND `title_prefix` IS NULL AND `short_prefix` IS NULL;

UPDATE `categories`
SET `title_prefix` = 'عروسک', `short_prefix` = 'عروسک'
WHERE `id` = 21 AND `title_prefix` IS NULL AND `short_prefix` IS NULL;

UPDATE `brands`
SET `show_in_title` = 0
WHERE UPPER(`code`) = 'IR' AND `show_in_title` = 1;

UPDATE `brands`
SET `short_name` = 'آریا'
WHERE `id` = 59 AND `short_name` IS NULL;
