-- Migration: mig_027_product_custom_specs.sql
-- Phase 3B: Parent-level custom_specs JSON and multi-select gender/age_group support

ALTER TABLE products
    ADD COLUMN custom_specs LONGTEXT NULL AFTER description;

ALTER TABLE product_variants
    MODIFY COLUMN gender VARCHAR(150) NULL,
    MODIFY COLUMN age_group VARCHAR(150) NULL;
