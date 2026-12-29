ALTER TABLE matches_failed
  ADD `is_missing` tinyint(1) NOT NULL DEFAULT 0,
  ADD `is_synthetic` tinyint(1) NOT NULL DEFAULT 0,
  ADD `metadata` json DEFAULT NULL;
