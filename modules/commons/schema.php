<?php 

if (!isset($schema_quiet)) {
  $schema_quiet = false;
}

$schema = [
  'runes' => false,
  'objectives' => false,
  'matches_ext' => false,
  'chat_report' => false,
  'matches_failed' => false,
  'matches_draft_donors' => false,
  'skill_builds' => false,
  'starting_items' => false,
  'matches_opener' => false, // radiant_opener, seriesid, analysis_status
  'matches_mmr' => false, // mmr (ranked matches, see league_monitor_v2)
  'matches_replay_salt' => false, // replay_salt from OpenDota when present
  'matches_seq_num' => false, // seq_num, tower/rax status, players_c, heroes_c, team_ids_c
  'matches_avg_rank' => false,
  'matches_source' => false, // 1=opendota 2=stratz 3=od cache (not lrgcache)
  'matches_synthetic' => false, // synthetic_match_id flag (VOD/screenshot recoveries)
  'matches_failed_extra' => false, // is_missing, is_synthetic, metadata
  'matchlines_player_slot' => false,
  'adv_matchlines_tormentors' => false,
  'adv_matchlines_roles' => false, // role, lane_won, networth
  'adv_matchlines_timeseries' => false, // nw_t, gold_t, xp_t, lh_t, damage_breakdown
  'players_fixname' => false, // name_fixed
  'draft_order' => false, // order
  'teams' => false,
  'items' => false,
  'itemslines' => false,
  'items_blocks' => false,
  'skill_build_attr' => false,
  'starting_consumables' => false,
  'wards' => false,
  'medians_available' => false,
  'percentile_available' => false,
  'mariadb' => false,
  'mariadb_version' => null,
  'variant_supported' => false,
  'variant' => false,
  'fantasy_mvp' => false,
  'series' => false,
  'leagues' => false,
];

if (!$schema_quiet) echo "[ ] Getting tables\n";

$sql = "SHOW FULL TABLES;";
if ($conn->multi_query($sql) === FALSE)
  die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
$query_res = $conn->store_result();
for ($row = $query_res->fetch_row(); $row != null; $row = $query_res->fetch_row()) {
  switch($row[0]) {
    case "runes":
    case "objectives":
    case "matches_ext":
    case "chat_report":
    case "matches_failed":
    case "matches_draft_donors":
      $schema[$row[0]] = true;
      break;
    case "teams_matches":
      $schema['teams'] = true;
      break;
    case "items":
      $schema['items'] = true;
      break;
    case "itemslines":
      $schema['itemslines'] = true;
      $schema['items'] = true;
      break;
    case "items_blocks":
      $schema['items_blocks'] = true;
      $schema['items'] = true;
      break;
    case "wards":
      $schema['wards'] = true;
      break;
    case "starting_items":
    case "skill_builds":
      $schema[$row[0]] = true;
      break;
    case "fantasy_mvp_points":
    case "fantasy_mvp_awards":
      $schema['fantasy_mvp'] = true;
      break;
    case "series":
      $schema['series'] = false;
      break;
    case "leagues":
      $schema['leagues'] = true;
      break;
  }
}
$query_res->free_result();

$sql = "DESCRIBE matches;";
if ($conn->multi_query($sql) === FALSE)
  die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
$query_res = $conn->store_result();
for ($row = $query_res->fetch_row(); $row != null; $row = $query_res->fetch_row()) {
  if ($row[0] == "radiant_opener") {
    $schema['matches_opener'] = true;
  }
  if ($row[0] == "seriesid") {
    $schema['series'] = true;
  }
  if ($row[0] == "mmr") {
    $schema['matches_mmr'] = true;
  }
  if ($row[0] == "replay_salt") {
    $schema['matches_replay_salt'] = true;
  }
  if ($row[0] == "seq_num") {
    $schema['matches_seq_num'] = true;
  }
  if ($row[0] == "avg_rank") {
    $schema['matches_avg_rank'] = true;
  }
  if ($row[0] == "source") {
    $schema['matches_source'] = true;
  }
  if ($row[0] == "synthetic_match_id") {
    $schema['matches_synthetic'] = true;
  }
}
$query_res->free_result();

if (!empty($schema['matches_failed'])) {
  $sql = "DESCRIBE matches_failed;";
  if ($conn->multi_query($sql) === FALSE)
    die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
  $query_res = $conn->store_result();
  for ($row = $query_res->fetch_row(); $row != null; $row = $query_res->fetch_row()) {
    if ($row[0] == "is_missing") {
      $schema['matches_failed_extra'] = true;
      break;
    }
  }
  $query_res->free_result();
}

$sql = "DESCRIBE matchlines;";
if ($conn->multi_query($sql) === FALSE)
  die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
$query_res = $conn->store_result();
for ($row = $query_res->fetch_row(); $row != null; $row = $query_res->fetch_row()) {
  if ($row[0] == "variant") {
    $schema['variant_supported'] = true;
  }
  if ($row[0] == "player_slot") {
    $schema['matchlines_player_slot'] = true;
  }
}
$query_res->free_result();

if ($schema['variant_supported']) {
  $sql = "SELECT * FROM matchlines WHERE variant is not null AND variant > 0;";
  $mres = $conn->query($sql);
  if ($mres === FALSE)
    die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
  if ($mres->num_rows > 0) {
    $schema['variant'] = true;
  }
}

$sql = "DESCRIBE adv_matchlines;";
if ($conn->multi_query($sql) === FALSE)
  die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
$query_res = $conn->store_result();
for ($row = $query_res->fetch_row(); $row != null; $row = $query_res->fetch_row()) {
  if ($row[0] == "role") {
    $schema['adv_matchlines_roles'] = true;
  }
  if ($row[0] == "nw_t" || $row[0] == "lh_t") {
    $schema['adv_matchlines_timeseries'] = true;
  }
  if ($row[0] == "tormentors_killed") {
    $schema['adv_matchlines_tormentors'] = true;
  }
}
$query_res->free_result();

$sql = "DESCRIBE players;";
if ($conn->multi_query($sql) === FALSE)
  die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
$query_res = $conn->store_result();
for ($row = $query_res->fetch_row(); $row != null; $row = $query_res->fetch_row()) {
  if ($row[0] == "name_fixed") {
    $schema['players_fixname'] = true;
    break;
  }
}
$query_res->free_result();

$sql = "DESCRIBE draft;";
if ($conn->multi_query($sql) === FALSE)
  die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
$query_res = $conn->store_result();
for ($row = $query_res->fetch_row(); $row != null; $row = $query_res->fetch_row()) {
  if ($row[0] == "order") {
    $schema['draft_order'] = true;
    break;
  }
}
$query_res->free_result();

if ($schema['skill_builds']) {
  $sql = "DESCRIBE skill_builds;";
  if ($conn->multi_query($sql) === FALSE)
    die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
  $query_res = $conn->store_result();
  for ($row = $query_res->fetch_row(); $row != null; $row = $query_res->fetch_row()) {
    if ($row[0] == "attributes") {
      $schema['skill_build_attr'] = true;
      break;
    }
  }
  $query_res->free_result();
}

if ($schema['starting_items']) {
  $sql = "DESCRIBE starting_items;";
  if ($conn->multi_query($sql) === FALSE)
    die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
  $query_res = $conn->store_result();
  for ($row = $query_res->fetch_row(); $row != null; $row = $query_res->fetch_row()) {
    if ($row[0] == "consumables") {
      $schema['starting_consumables'] = true;
      break;
    }
  }
  $query_res->free_result();
}

$server_info = $conn->server_info ?? '';
if (stripos($server_info, 'mariadb') !== false) {
  $schema['mariadb'] = true;
  if (preg_match('/^(\d+\.\d+\.\d+)/', $server_info, $version_match)) {
    $schema['mariadb_version'] = $version_match[1];
  }
}


if ($schema['mariadb']) {
  $schema['percentile_available'] = $schema['mariadb_version'] === null
    || version_compare($schema['mariadb_version'], '10.3.3', '>=');
  $schema['medians_available'] = $schema['percentile_available'];
} else {
  $sql = "SELECT * FROM mysql.func WHERE name like \"percentile_cont\";";
  $query_res = $conn->query($sql);
  if ($query_res === FALSE) die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
  $schema['percentile_available'] = (bool)($query_res->num_rows ?? 0);
  $query_res->free();

  $sql = "SELECT * FROM mysql.func WHERE name like \"median\";";
  $query_res = $conn->query($sql);
  if ($query_res === FALSE) die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");
  $schema['medians_available'] = (bool)($query_res->num_rows ?? 0);
  $query_res->free();
}
