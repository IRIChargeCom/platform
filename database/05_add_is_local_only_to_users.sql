-- Migration: Add is_local_only to users table
-- 0: Accessible from everywhere (Internet + Local)
-- 1: Accessible only from local private network (127.0.0.1, 192.168.x.x, 10.x.x.x, 172.16-31.x.x)

ALTER TABLE `users` 
ADD COLUMN `is_local_only` TINYINT(1) NOT NULL DEFAULT 0 
COMMENT '0: All networks, 1: Local network only';
