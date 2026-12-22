-- Migration: mig_026_category_form_schema.sql
-- Phase 3A: Metadata-driven Category Form Builder schema (inheritable JSON)

ALTER TABLE categories
    ADD COLUMN form_schema LONGTEXT NULL AFTER shipping_matrix;
