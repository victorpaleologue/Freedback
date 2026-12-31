-- Freedback PHP+MySQL server schema.
--
-- `annotations` holds one row per live (non-erased) annotation, keyed by its
-- content address. `tombstones` holds erasure records (ADR 0021) — content-
-- free: just the dedup_id, when it was erased, and the signed delete
-- document that authorized it. A dedup_id that has ever been tombstoned is
-- never re-inserted into `annotations` (enforced in application code, not
-- by a foreign key, since the two tables are intentionally disjoint).
--
-- The binary collation matters: MySQL's default one would treat the targets
-- https://example.com/A and https://example.com/a as the same page.

CREATE TABLE IF NOT EXISTS annotations (
    dedup_id    CHAR(64)      NOT NULL PRIMARY KEY,
    target      VARCHAR(2048) NOT NULL,
    issuer      VARCHAR(512)  NOT NULL,
    iat         BIGINT        NOT NULL DEFAULT 0,
    body        LONGTEXT      NOT NULL,
    inserted_at BIGINT        NOT NULL,
    INDEX idx_annotations_target (target(255), iat, dedup_id),
    INDEX idx_annotations_issuer_target (issuer(255), target(255), iat, dedup_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS tombstones (
    dedup_id   CHAR(64) NOT NULL PRIMARY KEY,
    deleted_at BIGINT   NOT NULL,
    proof      LONGTEXT NOT NULL,
    INDEX idx_tombstones_deleted_at (deleted_at, dedup_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
