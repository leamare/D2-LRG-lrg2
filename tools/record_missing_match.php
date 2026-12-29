<?php

require_once __DIR__ . '/../head.php';

if (!isset($lrg_league_tag)) {
  die("[F] Pass league tag: php tools/record_missing_match.php -l<tag> -m<matchid>\n");
}

$options = getopt('l:m:f:j:', ['list', 'synthetic', 'missing', 'not-missing']);

$conn = lrg_mysqli_connect($lrg_sql_db);
if ($conn->connect_error) {
  die("[F] Connection to SQL server failed: ".$conn->connect_error."\n");
}
$conn->set_charset('utf8mb4');

include_once __DIR__ . '/../modules/commons/schema.php';
include_once __DIR__ . '/../modules/fetcher/match_fail.php';

if (empty($schema['matches_failed'])) {
  die("[F] Table matches_failed is missing. Run: php tools/update_schema.php -l$lrg_league_tag\n");
}
if (empty($schema['matches_failed_extra'])) {
  die("[F] matches_failed is missing is_missing/is_synthetic/metadata. Run: php tools/update_schema.php -l$lrg_league_tag\n");
}

if (isset($options['list'])) {
  foreach (lrg_match_fail_list($conn) as $row) {
    echo json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
  }
  echo "OK\n";
  exit(0);
}

$records = [];

if (!empty($options['f'])) {
  $path = is_array($options['f']) ? end($options['f']) : $options['f'];
  if (!is_readable($path)) {
    die("[F] Can't read $path\n");
  }
  $payload = json_decode((string)file_get_contents($path), true);
  if (!is_array($payload)) {
    die("[F] $path is not valid JSON\n");
  }
  if (isset($payload['matchid']) || isset($payload['match_id'])) {
    $records[] = $payload;
  } else {
    foreach ($payload as $row) {
      if (is_array($row)) $records[] = $row;
    }
  }
}

if (isset($options['m'])) {
  $mids = is_array($options['m']) ? $options['m'] : [$options['m']];
  $meta = null;
  if (!empty($options['j'])) {
    $j = is_array($options['j']) ? end($options['j']) : $options['j'];
    if (is_readable($j)) {
      $meta = json_decode((string)file_get_contents($j), true);
    } else {
      $meta = json_decode((string)$j, true);
    }
    if (!is_array($meta)) {
      die("[F] Metadata must be a JSON object with players/heroes/teams\n");
    }
  }
  foreach ($mids as $mid) {
    $records[] = [
      'matchid' => $mid,
      'is_missing' => !isset($options['not-missing']),
      'is_synthetic' => isset($options['synthetic']),
      'metadata' => $meta,
    ];
  }
}

if (!$records) {
  die("[F] Pass -m<matchid> or -f<file.json>. Optional: --synthetic --list -j metadata.json\n");
}

foreach ($records as $rec) {
  $mid = $rec['matchid'] ?? $rec['match_id'] ?? null;
  if ($mid === null || !ctype_digit((string)$mid)) {
    die("[F] Invalid match id\n");
  }
  $mid = (int)$mid;
  $is_missing = array_key_exists('is_missing', $rec) ? !empty($rec['is_missing']) : !isset($options['not-missing']);
  $is_synthetic = array_key_exists('is_synthetic', $rec) ? !empty($rec['is_synthetic']) : isset($options['synthetic']);
  $metadata = $rec['metadata'] ?? $rec;
  if (!isset($rec['metadata']) && (isset($rec['players']) || isset($rec['heroes']) || isset($rec['teams']))) {
    $metadata = [
      'players' => $rec['players'] ?? [],
      'heroes' => $rec['heroes'] ?? [],
      'teams' => $rec['teams'] ?? [],
    ];
  } elseif (!isset($rec['metadata'])) {
    $metadata = null;
  }

  if (!lrg_match_fail_record($conn, $mid, $is_missing, $is_synthetic, $metadata)) {
    die("[F] Failed to record $mid: ".$conn->error."\n");
  }
  echo "[S] Recorded missing match $mid".($is_synthetic ? " (synthetic)" : "")."\n";
}

echo "OK\n";
