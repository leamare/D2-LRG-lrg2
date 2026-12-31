<?php

function lrg_match_fail_limit(): int {
  global $lg_settings;
  $n = (int)($lg_settings['fail_retries'] ?? $lg_settings['fetch']['fail_retries'] ?? 15);
  return max(0, $n);
}

function lrg_match_fail_has_extra(): bool {
  global $schema;
  return !empty($schema['matches_failed_extra']);
}

/** @return array{players: list<mixed>, heroes: list<mixed>, teams: list<mixed>} */
function lrg_match_fail_normalize_metadata($metadata): array {
  if (is_string($metadata) && $metadata !== '') {
    $decoded = json_decode($metadata, true);
    $metadata = is_array($decoded) ? $decoded : [];
  }
  if (!is_array($metadata)) $metadata = [];
  return [
    'players' => array_values(is_array($metadata['players'] ?? null) ? $metadata['players'] : []),
    'heroes' => array_values(is_array($metadata['heroes'] ?? null) ? $metadata['heroes'] : []),
    'teams' => array_values(is_array($metadata['teams'] ?? null) ? $metadata['teams'] : []),
  ];
}

function lrg_match_fail_touch(mysqli $conn, int $matchid, string $kind, bool $is_donor = false): void {
  global $schema;
  if (empty($schema['matches_failed'])) return;

  $miss = $kind === 'missing' ? 1 : 0;
  $unp = $kind === 'unparsed' ? 1 : 0;
  $now = time();
  $donor = $is_donor ? 1 : 0;
  if (lrg_match_fail_has_extra()) {
    $sql = "INSERT INTO matches_failed (matchid, retries_missing, retries_unparsed, last_attempt, is_draft_donor, is_missing)
      VALUES ($matchid, $miss, $unp, $now, $donor, $miss)
      ON DUPLICATE KEY UPDATE
        retries_missing = retries_missing + $miss,
        retries_unparsed = retries_unparsed + $unp,
        last_attempt = $now,
        is_draft_donor = IF($donor = 1, 1, is_draft_donor),
        is_missing = IF($miss = 1, 1, is_missing)";
  } else {
    $sql = "INSERT INTO matches_failed (matchid, retries_missing, retries_unparsed, last_attempt, is_draft_donor)
      VALUES ($matchid, $miss, $unp, $now, $donor)
      ON DUPLICATE KEY UPDATE
        retries_missing = retries_missing + $miss,
        retries_unparsed = retries_unparsed + $unp,
        last_attempt = $now,
        is_draft_donor = IF($donor = 1, 1, is_draft_donor)";
  }
  $conn->query($sql);
}

/**
 * Record a match that happened but cannot be fully restored.
 *
 * @param array<string, mixed>|null $metadata
 */
function lrg_match_fail_record(
  mysqli $conn,
  int $matchid,
  bool $is_missing = true,
  bool $is_synthetic = false,
  $metadata = null
): bool {
  global $schema;
  if (empty($schema['matches_failed'])) return false;

  $now = time();
  $miss = $is_missing ? 1 : 0;
  $syn = $is_synthetic ? 1 : 0;

  if (!lrg_match_fail_has_extra()) {
    $sql = "INSERT INTO matches_failed (matchid, retries_missing, retries_unparsed, last_attempt, is_draft_donor)
      VALUES ($matchid, 0, 0, $now, 0)
      ON DUPLICATE KEY UPDATE last_attempt = $now";
    return (bool)$conn->query($sql);
  }

  $meta_sql = 'NULL';
  if ($metadata !== null) {
    $norm = lrg_match_fail_normalize_metadata($metadata);
    $json = json_encode($norm, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json !== false) {
      $meta_sql = "'" . $conn->real_escape_string($json) . "'";
    }
  }

  $sql = "INSERT INTO matches_failed
      (matchid, retries_missing, retries_unparsed, last_attempt, is_draft_donor, is_missing, is_synthetic, metadata)
    VALUES ($matchid, 0, 0, $now, 0, $miss, $syn, $meta_sql)
    ON DUPLICATE KEY UPDATE
      last_attempt = $now,
      is_missing = $miss,
      is_synthetic = $syn,
      metadata = IF($meta_sql IS NULL, metadata, $meta_sql)";
  return (bool)$conn->query($sql);
}

/** @return list<array<string, mixed>> */
function lrg_match_fail_list(mysqli $conn): array {
  global $schema;
  if (empty($schema['matches_failed'])) return [];

  $cols = "matchid, retries_missing, retries_unparsed, last_attempt, is_draft_donor";
  if (lrg_match_fail_has_extra()) {
    $cols .= ", is_missing, is_synthetic, metadata";
  }
  $r = $conn->query("SELECT $cols FROM matches_failed ORDER BY matchid ASC");
  if (!$r) return [];

  $out = [];
  while ($row = $r->fetch_assoc()) {
    $item = [
      'matchid' => (int)$row['matchid'],
      'retries_missing' => (int)$row['retries_missing'],
      'retries_unparsed' => (int)$row['retries_unparsed'],
      'last_attempt' => (int)$row['last_attempt'],
      'is_draft_donor' => (int)$row['is_draft_donor'],
      'is_missing' => (int)($row['is_missing'] ?? 0),
      'is_synthetic' => (int)($row['is_synthetic'] ?? 0),
      'metadata' => lrg_match_fail_normalize_metadata($row['metadata'] ?? null),
    ];
    $out[] = $item;
  }
  return $out;
}

function lrg_match_fail_counts(mysqli $conn, int $matchid): array {
  global $schema;
  if (empty($schema['matches_failed'])) {
    return ['retries_missing' => 0, 'retries_unparsed' => 0];
  }
  $r = $conn->query("SELECT retries_missing, retries_unparsed FROM matches_failed WHERE matchid = $matchid LIMIT 1");
  if (!$r || !$r->num_rows) {
    return ['retries_missing' => 0, 'retries_unparsed' => 0];
  }
  $row = $r->fetch_assoc();
  return [
    'retries_missing' => (int)$row['retries_missing'],
    'retries_unparsed' => (int)$row['retries_unparsed'],
  ];
}

function lrg_match_fail_exceeded(mysqli $conn, int $matchid): bool {
  $lim = lrg_match_fail_limit();
  $c = lrg_match_fail_counts($conn, $matchid);
  return $c['retries_missing'] >= $lim;
}

function lrg_match_fail_drop_recorded(mysqli $conn, ?int $matchid = null): void {
  global $schema;
  if (empty($schema['matches_failed'])) return;
  if ($matchid) {
    $conn->query("DELETE FROM matches_failed WHERE matchid = ".(int)$matchid);
    return;
  }
  $conn->query("DELETE mf FROM matches_failed mf INNER JOIN matches m ON m.matchid = mf.matchid");
}

/** @return bool false = retry later, true = give up (skip) */
function lrg_fetch_retry_or_give_up(string $kind): bool {
  global $conn, $match, $schema;
  if ($kind === 'unparsed') return false;
  if (empty($schema['matches_failed'])) return false;
  $mid = (int)$match;
  lrg_match_fail_touch($conn, $mid, $kind);
  if (lrg_match_fail_exceeded($conn, $mid)) {
    echo("..Retries exceeded, giving up.\n");
    return true;
  }
  return false;
}

/** @return true|null true = give up, null = record as failed */
function lrg_fetch_fail_missing() {
  global $conn, $match, $schema;
  if (empty($schema['matches_failed'])) return null;
  $mid = (int)$match;
  lrg_match_fail_touch($conn, $mid, 'missing');
  if (lrg_match_fail_exceeded($conn, $mid)) {
    echo("..Retries exceeded, giving up.\n");
    return true;
  }
  return null;
}
