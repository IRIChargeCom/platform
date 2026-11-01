-- ==========================================================
-- Pachin Queue Database (pachin) Structure & Sample Data
-- Generated: 2026-10-31 23:37:06
-- ==========================================================
USE [pachin];
GO

IF OBJECT_ID('[CentralSyncQueue]', 'U') IS NOT NULL DROP TABLE [CentralSyncQueue];
CREATE TABLE [CentralSyncQueue] (
    [Id] int NOT NULL,
    [SourceLogId] bigint NOT NULL,
    [EventType] nvarchar(100) NOT NULL,
    [Payload] nvarchar(MAX) NOT NULL,
    [Status] nvarchar(20) NOT NULL,
    [LastError] nvarchar(MAX) NULL,
    [CreatedAt] datetime NOT NULL
);
GO

