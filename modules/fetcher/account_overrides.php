<?php

/**
 * Optional league-config overrides applied at match insert time.
 *
 * smurfs_overrides / smurfs_overrides_file:
 *   smurf_account_id => real_account_id
 * player_names_overrides / player_names_map:
 *   account_id => fixed nickname
 *
 * File is loaded first; the inline object overrides file entries.
 * Substitution runs immediately before match SQL so providers and the
 * lrg cache keep the original ids. Smurf ids are remapped first, then
 * fixed names are looked up by the account id that will be stored.
 */

function lrg_parse_account_id($value): ?int {
  if (is_int($value)) return $value;
  if (is_float($value)) {
    if (!is_finite($value) || floor($value) != $value) return null;
    $iv = (int)$value;
    if ((float)$iv !== $value) return null;
    return $iv;
  }
  if (is_string($value)) {
    $value = trim($value);
    if ($value === '' || !preg_match('/^-?\d+$/', $value)) return null;
    return (int)$value;
  }
  return null;
}

function lrg_mapping_file_candidates(string $path, ?string $base_dir): array {
  $path = trim($path);
  if ($path === '') return [];

  $is_abs = str_starts_with($path, '/') || (bool)preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
  if ($is_abs) return [$path];

  $out = [];
  if ($base_dir !== null && $base_dir !== '') {
    $root = rtrim($base_dir, '/');
    $out[] = $root.'/'.$path;
    $out[] = $root.'/leagues/'.$path;
  }
  $out[] = $path;
  $out[] = 'leagues/'.$path;
  return array_values(array_unique($out));
}

function lrg_mapping_put(array &$out, $key, $value, bool $value_is_account_id, string $label): void {
  $id = lrg_parse_account_id($key);
  if ($id === null) {
    $shown = is_scalar($key) ? trim((string)$key) : gettype($key);
    echo "[W] $label: skipping invalid account id \"$shown\"\n";
    return;
  }

  if ($value_is_account_id) {
    $mapped = lrg_parse_account_id($value);
    if ($mapped === null) {
      echo "[W] $label: skipping invalid target account id for $id\n";
      return;
    }
    if ($mapped === $id) return;
    $out[$id] = $mapped;
    return;
  }

  if (!is_string($value) && !is_numeric($value)) {
    echo "[W] $label: skipping invalid name for $id\n";
    return;
  }
  $name = trim((string)$value);
  if ($name === '') {
    echo "[W] $label: skipping empty name for $id\n";
    return;
  }
  $out[$id] = $name;
}

function lrg_parse_mapping_data($data, bool $value_is_account_id, string $label): array {
  if (is_string($data)) {
    $trim = trim($data);
    if ($trim === '') return [];
    if ($trim[0] === '{' || $trim[0] === '[') {
      $decoded = json_decode($trim, true);
      if (!is_array($decoded)) {
        echo "[W] $label: invalid JSON\n";
        return [];
      }
      $data = $decoded;
    } else {
      echo "[W] $label: expected a JSON object or CSV file\n";
      return [];
    }
  }

  if (!is_array($data)) {
    echo "[W] $label: expected an object map\n";
    return [];
  }

  $out = [];
  if (array_is_list($data)) {
    foreach ($data as $i => $row) {
      if (!is_array($row)) {
        echo "[W] $label: skipping invalid row $i\n";
        continue;
      }
      $vals = array_values($row);
      if (count($vals) < 2) {
        echo "[W] $label: skipping short row $i\n";
        continue;
      }
      lrg_mapping_put($out, $vals[0], $vals[1], $value_is_account_id, $label);
    }
    return $out;
  }

  foreach ($data as $key => $value) {
    lrg_mapping_put($out, $key, $value, $value_is_account_id, $label);
  }
  return $out;
}

function lrg_parse_mapping_csv(string $text, bool $value_is_account_id, string $label): array {
  $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
  $fh = fopen('php://temp', 'r+');
  if ($fh === false) {
    echo "[W] $label: could not parse CSV\n";
    return [];
  }
  fwrite($fh, $text);
  rewind($fh);

  $out = [];
  $first = true;
  $row_no = 0;
  while (($row = fgetcsv($fh)) !== false) {
    $row_no++;
    if ($row === [null]) continue;
    $cells = [];
    foreach ($row as $cell) {
      if ($cell === null) continue;
      $cell = trim((string)$cell);
      if ($cell !== '') $cells[] = $cell;
    }
    if ($cells === []) continue;
    if (count($cells) < 2) {
      echo "[W] $label: skipping short CSV row $row_no\n";
      continue;
    }
    if ($first) {
      $first = false;
      if (lrg_parse_account_id($cells[0]) === null) continue;
    }
    lrg_mapping_put($out, $cells[0], $cells[1], $value_is_account_id, $label);
  }
  fclose($fh);
  return $out;
}

function lrg_read_mapping_file(string $path, bool $value_is_account_id, string $label, ?string $base_dir): array {
  $found = null;
  foreach (lrg_mapping_file_candidates($path, $base_dir) as $candidate) {
    if (is_file($candidate)) {
      $found = $candidate;
      break;
    }
  }
  if ($found === null) {
    echo "[W] $label not found: $path\n";
    return [];
  }

  $raw = file_get_contents($found);
  if ($raw === false) {
    echo "[W] $label could not be read: $found\n";
    return [];
  }
  $trim = trim($raw);
  if ($trim === '') {
    echo "[ ] $label is empty: $found\n";
    return [];
  }

  if ($trim[0] === '{' || $trim[0] === '[') {
    $decoded = json_decode($trim, true);
    if (!is_array($decoded)) {
      echo "[W] $label is not valid JSON: $found\n";
      return [];
    }
    $map = lrg_parse_mapping_data($decoded, $value_is_account_id, $label);
  } else {
    $map = lrg_parse_mapping_csv($trim, $value_is_account_id, $label);
  }

  if ($map === []) {
    echo "[ ] $label has no entries: $found\n";
  }
  return $map;
}

function lrg_load_league_pair_map($inline, $file, bool $value_is_account_id, string $label, ?string $base_dir = null): array {
  $map = [];
  if (is_string($file) && trim($file) !== '') {
    $map = lrg_read_mapping_file(trim($file), $value_is_account_id, $label, $base_dir);
  } elseif ($file !== null && !is_string($file)) {
    echo "[W] $label: file path must be a string\n";
  }

  if ($inline === null || $inline === [] || $inline === '') return $map;
  if (!is_array($inline) && !is_string($inline)) {
    echo "[W] $label: inline map must be an object\n";
    return $map;
  }

  foreach (lrg_parse_mapping_data($inline, $value_is_account_id, $label) as $id => $value) {
    $map[$id] = $value;
  }
  return $map;
}

function lrg_load_smurf_overrides(array $lg_settings, ?string $base_dir = null): array {
  if (!array_key_exists('smurfs_overrides', $lg_settings) && !array_key_exists('smurfs_overrides_file', $lg_settings)) {
    return [];
  }
  return lrg_load_league_pair_map(
    $lg_settings['smurfs_overrides'] ?? null,
    $lg_settings['smurfs_overrides_file'] ?? null,
    true,
    'smurfs_overrides_file',
    $base_dir
  );
}

function lrg_load_player_name_overrides(array $lg_settings, ?string $base_dir = null): array {
  if (!array_key_exists('player_names_overrides', $lg_settings) && !array_key_exists('player_names_map', $lg_settings)) {
    return [];
  }
  return lrg_load_league_pair_map(
    $lg_settings['player_names_overrides'] ?? null,
    $lg_settings['player_names_map'] ?? null,
    false,
    'player_names_map',
    $base_dir
  );
}

function lrg_player_needs_nickname_update(int $pid, array $t_players, bool $update_names, array $updated_names): bool {
  if (!isset($t_players[$pid])) return true;
  return $update_names && !isset($updated_names[$pid]);
}

function lrg_remap_account_id($id, array $smurf_map): array {
  $parsed = lrg_parse_account_id($id);
  if ($parsed === null || !isset($smurf_map[$parsed])) return [$id, false];
  $real = (int)$smurf_map[$parsed];
  if ($real === $parsed) return [$id, false];
  return [$real, true];
}

function lrg_remap_row_field(array &$row, string $field, array $smurf_map): bool {
  if (!array_key_exists($field, $row) || $row[$field] === null || $row[$field] === '') return false;
  [$next, $changed] = lrg_remap_account_id($row[$field], $smurf_map);
  if (!$changed) return false;
  $row[$field] = $next;
  return true;
}

function lrg_remap_rows_field(&$rows, string $field, array $smurf_map): int {
  if (!is_array($rows)) return 0;
  $n = 0;
  foreach ($rows as &$row) {
    if (!is_array($row)) continue;
    if (lrg_remap_row_field($row, $field, $smurf_map)) $n++;
  }
  unset($row);
  return $n;
}

function lrg_remap_players_c(&$players_c, array $smurf_map): int {
  if (!is_array($players_c)) return 0;
  $n = 0;
  foreach ($players_c as &$side) {
    if (!is_array($side)) continue;
    foreach ($side as &$pid) {
      [$next, $changed] = lrg_remap_account_id($pid, $smurf_map);
      if (!$changed) continue;
      $pid = $next;
      $n++;
    }
  }
  unset($side, $pid);
  return $n;
}

function lrg_remap_wards_destroyed_by(&$blob, array $smurf_map): int {
  if ($blob === null || $blob === '' || $blob === '[]' || $blob === []) return 0;

  $as_string = is_string($blob);
  $data = null;
  if (is_array($blob)) {
    $data = $blob;
  } elseif ($as_string) {
    foreach ([$blob, stripslashes($blob)] as $candidate) {
      $decoded = json_decode($candidate, true);
      if (is_array($decoded)) {
        $data = $decoded;
        break;
      }
    }
  }
  if (!is_array($data)) return 0;

  $n = 0;
  foreach ($data as &$ward) {
    if (!is_array($ward) || !array_key_exists('destroyed_by', $ward)) continue;
    if ($ward['destroyed_by'] === null || $ward['destroyed_by'] === '') continue;
    [$next, $changed] = lrg_remap_account_id($ward['destroyed_by'], $smurf_map);
    if (!$changed) continue;
    $ward['destroyed_by'] = $next;
    $n++;
  }
  unset($ward);
  if (!$n) return 0;

  if ($as_string) {
    $blob = addslashes(json_encode($data));
  } else {
    $blob = $data;
  }
  return $n;
}

function lrg_rebase_pending_nicknames(
  array $t_new_players,
  array $smurf_map,
  array $t_players,
  bool $update_names,
  array $updated_names
): array {
  $direct = [];
  $aliased = [];
  foreach ($t_new_players as $id => $name) {
    $parsed = lrg_parse_account_id($id);
    if ($parsed === null) {
      $direct[$id] = $name;
      continue;
    }
    if (isset($smurf_map[$parsed]) && (int)$smurf_map[$parsed] !== $parsed) {
      $aliased[(int)$smurf_map[$parsed]] = $name;
    } else {
      $direct[$parsed] = $name;
    }
  }
  foreach ($aliased as $real => $name) {
    if (isset($direct[$real])) continue;
    if (!lrg_player_needs_nickname_update($real, $t_players, $update_names, $updated_names)) continue;
    $direct[$real] = $name;
  }
  return $direct;
}

function lrg_apply_fixed_nicknames(array $pending, array $name_map, array $name_fixed): array {
  $applied = 0;
  if ($name_map === []) return [$pending, $applied];
  foreach ($pending as $id => $name) {
    $pid = lrg_parse_account_id($id);
    if ($pid === null || !isset($name_map[$pid])) continue;
    // name_fixed rows stay put. -n still queues them, and the INSERT
    // keeps the stored nickname when that column is set.
    if (!empty($name_fixed[$pid])) continue;
    if ((string)$pending[$id] === (string)$name_map[$pid]) continue;
    $pending[$id] = $name_map[$pid];
    $applied++;
  }
  return [$pending, $applied];
}

function lrg_warn_smurf_collisions($rows, array $smurf_map): void {
  if ($smurf_map === [] || !is_array($rows)) return;
  $targets = [];
  foreach ($smurf_map as $real) $targets[(int)$real] = true;

  $seen = [];
  $warned = [];
  foreach ($rows as $row) {
    if (!is_array($row) || !isset($row['playerid'])) continue;
    $pid = lrg_parse_account_id($row['playerid']);
    if ($pid === null) continue;
    if (isset($seen[$pid]) && isset($targets[$pid]) && !isset($warned[$pid])) {
      echo "\n[W] Smurf remap maps more than one player in this match to account $pid\n";
      $warned[$pid] = true;
    }
    $seen[$pid] = true;
  }
}

/**
 * Remap smurf account ids, then substitute fixed nicknames on rows that
 * are about to be written. No-op when both maps are empty.
 */
function lrg_apply_match_account_overrides(
  array $smurf_map,
  array $name_map,
  array &$t_match,
  &$t_matchlines,
  &$t_adv_matchlines,
  &$t_items,
  &$t_skill_builds,
  &$t_starting_items,
  &$t_wards,
  &$t_runes,
  &$t_objectives,
  &$t_chat_report,
  &$t_fantasy_points,
  &$t_fantasy_awards,
  &$t_new_players,
  array $t_players,
  array $name_fixed,
  bool $update_names,
  array $updated_names
): void {
  if ($smurf_map === [] && $name_map === []) return;

  $remapped = 0;
  if ($smurf_map !== []) {
    $remapped += lrg_remap_rows_field($t_matchlines, 'playerid', $smurf_map);
    $remapped += lrg_remap_rows_field($t_adv_matchlines, 'playerid', $smurf_map);
    if (is_array($t_items)) {
      $remapped += lrg_remap_rows_field($t_items, 'playerid', $smurf_map);
    }
    $remapped += lrg_remap_rows_field($t_skill_builds, 'playerid', $smurf_map);
    $remapped += lrg_remap_rows_field($t_starting_items, 'playerid', $smurf_map);
    $remapped += lrg_remap_rows_field($t_wards, 'playerid', $smurf_map);
    if (is_array($t_wards)) {
      foreach ($t_wards as &$ward_row) {
        if (!is_array($ward_row) || !array_key_exists('wards_log', $ward_row)) continue;
        $remapped += lrg_remap_wards_destroyed_by($ward_row['wards_log'], $smurf_map);
      }
      unset($ward_row);
    }
    $remapped += lrg_remap_rows_field($t_runes, 'playerid', $smurf_map);
    $remapped += lrg_remap_rows_field($t_objectives, 'killer_playerid', $smurf_map);
    if (is_array($t_chat_report)) {
      $remapped += lrg_remap_rows_field($t_chat_report, 'playerid', $smurf_map);
    }
    $remapped += lrg_remap_rows_field($t_fantasy_points, 'playerid', $smurf_map);
    $remapped += lrg_remap_rows_field($t_fantasy_awards, 'playerid', $smurf_map);
    if (isset($t_match['players_c'])) {
      $remapped += lrg_remap_players_c($t_match['players_c'], $smurf_map);
    }
    if (is_array($t_new_players)) {
      $t_new_players = lrg_rebase_pending_nicknames(
        $t_new_players,
        $smurf_map,
        $t_players,
        $update_names,
        $updated_names
      );
    }
    if ($remapped) {
      echo "..Remapped $remapped smurf account id reference(s).";
      lrg_warn_smurf_collisions($t_matchlines, $smurf_map);
    }
  }

  if ($name_map !== [] && is_array($t_new_players)) {
    [$t_new_players, $applied] = lrg_apply_fixed_nicknames($t_new_players, $name_map, $name_fixed);
    if ($applied) echo "..Applied $applied fixed player name(s).";
  }
}
