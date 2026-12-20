<?php

function lrg_parse_account_id($value) {
  if (is_int($value)) return $value;
  if (is_float($value) && floor($value) == $value && (float)(int)$value === $value) return (int)$value;
  if (!is_string($value) && !is_numeric($value)) return null;
  $value = trim((string)$value);
  if ($value === '' || !preg_match('/^-?\d+$/', $value)) return null;
  return (int)$value;
}

function lrg_mapping_put(&$out, $key, $value, $ids) {
  $id = lrg_parse_account_id($key);
  if ($id === null) return;
  if ($ids) {
    $mapped = lrg_parse_account_id($value);
    if ($mapped === null || $mapped === $id) return;
    $out[$id] = $mapped;
    return;
  }
  if (!is_string($value) && !is_numeric($value)) return;
  $name = trim((string)$value);
  if ($name === '') return;
  $out[$id] = $name;
}

function lrg_parse_mapping_data($data, $ids) {
  if (is_string($data)) {
    $data = trim($data);
    if ($data === '') return [];
    $decoded = json_decode($data, true);
    if (!is_array($decoded)) return [];
    $data = $decoded;
  }
  if (!is_array($data)) return [];

  $out = [];
  if (array_is_list($data)) {
    foreach ($data as $row) {
      if (!is_array($row)) continue;
      $vals = array_values($row);
      if (sizeof($vals) < 2) continue;
      lrg_mapping_put($out, $vals[0], $vals[1], $ids);
    }
    return $out;
  }
  foreach ($data as $key => $value) {
    lrg_mapping_put($out, $key, $value, $ids);
  }
  return $out;
}

function lrg_parse_mapping_csv($text, $ids) {
  $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
  $fh = fopen('php://temp', 'r+');
  if ($fh === false) return [];
  fwrite($fh, $text);
  rewind($fh);

  $out = [];
  $first = true;
  while (($row = fgetcsv($fh)) !== false) {
    if ($row === [null]) continue;
    $cells = [];
    foreach ($row as $cell) {
      if ($cell === null) continue;
      $cell = trim((string)$cell);
      if ($cell !== '') $cells[] = $cell;
    }
    if (sizeof($cells) < 2) continue;
    if ($first) {
      $first = false;
      if (lrg_parse_account_id($cells[0]) === null) continue;
    }
    lrg_mapping_put($out, $cells[0], $cells[1], $ids);
  }
  fclose($fh);
  return $out;
}

function lrg_read_mapping_file($path, $ids, $label) {
  $path = trim((string)$path);
  if ($path === '') return [];

  $found = null;
  foreach ([$path, 'leagues/'.$path] as $candidate) {
    if ($path[0] === '/' && $candidate !== $path) continue;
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
    $map = lrg_parse_mapping_data($decoded, $ids);
  } else {
    $map = lrg_parse_mapping_csv($trim, $ids);
  }
  if ($map === []) echo "[ ] $label has no entries: $found\n";
  return $map;
}

function lrg_load_league_pair_map($inline, $file, $ids, $label) {
  $map = [];
  if (is_string($file) && trim($file) !== '') {
    $map = lrg_read_mapping_file($file, $ids, $label);
  }
  if (!is_array($inline) || $inline === []) return $map;
  foreach (lrg_parse_mapping_data($inline, $ids) as $id => $value) {
    $map[$id] = $value;
  }
  return $map;
}

function lrg_load_smurf_overrides($lg_settings) {
  if (!array_key_exists('smurfs_overrides', $lg_settings) && !array_key_exists('smurfs_overrides_file', $lg_settings)) {
    return [];
  }
  return lrg_load_league_pair_map(
    $lg_settings['smurfs_overrides'] ?? null,
    $lg_settings['smurfs_overrides_file'] ?? null,
    true,
    'smurfs_overrides_file'
  );
}

function lrg_load_player_name_overrides($lg_settings) {
  if (!array_key_exists('player_names_overrides', $lg_settings) && !array_key_exists('player_names_map', $lg_settings)) {
    return [];
  }
  return lrg_load_league_pair_map(
    $lg_settings['player_names_overrides'] ?? null,
    $lg_settings['player_names_map'] ?? null,
    false,
    'player_names_map'
  );
}

function lrg_remap_id($id, $smurf_map) {
  $parsed = lrg_parse_account_id($id);
  if ($parsed === null || !isset($smurf_map[$parsed])) return $id;
  return (int)$smurf_map[$parsed];
}

function lrg_remap_rows(&$rows, $field, $smurf_map) {
  if (!is_array($rows)) return;
  foreach ($rows as &$row) {
    if (!is_array($row) || !isset($row[$field]) || $row[$field] === null || $row[$field] === '') continue;
    $row[$field] = lrg_remap_id($row[$field], $smurf_map);
  }
  unset($row);
}

function lrg_remap_wards_destroyed_by(&$blob, $smurf_map) {
  if ($blob === null || $blob === '' || $blob === '[]' || $blob === []) return;

  $as_string = is_string($blob);
  $data = is_array($blob) ? $blob : null;
  if ($as_string) {
    foreach ([$blob, stripslashes($blob)] as $candidate) {
      $decoded = json_decode($candidate, true);
      if (is_array($decoded)) {
        $data = $decoded;
        break;
      }
    }
  }
  if (!is_array($data)) return;

  $changed = false;
  foreach ($data as &$ward) {
    if (!is_array($ward) || !isset($ward['destroyed_by']) || $ward['destroyed_by'] === null || $ward['destroyed_by'] === '') continue;
    $next = lrg_remap_id($ward['destroyed_by'], $smurf_map);
    if ($next === $ward['destroyed_by']) continue;
    $ward['destroyed_by'] = $next;
    $changed = true;
  }
  unset($ward);
  if (!$changed) return;
  $blob = $as_string ? addslashes(json_encode($data)) : $data;
}

function lrg_apply_match_account_overrides(
  $smurf_map,
  $name_map,
  &$t_match,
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
  $t_players,
  $name_fixed,
  $update_names,
  $updated_names
) {
  if ($smurf_map === [] && $name_map === []) return;

  if ($smurf_map !== []) {
    lrg_remap_rows($t_matchlines, 'playerid', $smurf_map);
    lrg_remap_rows($t_adv_matchlines, 'playerid', $smurf_map);
    lrg_remap_rows($t_items, 'playerid', $smurf_map);
    lrg_remap_rows($t_skill_builds, 'playerid', $smurf_map);
    lrg_remap_rows($t_starting_items, 'playerid', $smurf_map);
    lrg_remap_rows($t_wards, 'playerid', $smurf_map);
    if (is_array($t_wards)) {
      foreach ($t_wards as &$ward_row) {
        if (!is_array($ward_row) || !isset($ward_row['wards_log'])) continue;
        lrg_remap_wards_destroyed_by($ward_row['wards_log'], $smurf_map);
      }
      unset($ward_row);
    }
    lrg_remap_rows($t_runes, 'playerid', $smurf_map);
    lrg_remap_rows($t_objectives, 'killer_playerid', $smurf_map);
    lrg_remap_rows($t_chat_report, 'playerid', $smurf_map);
    lrg_remap_rows($t_fantasy_points, 'playerid', $smurf_map);
    lrg_remap_rows($t_fantasy_awards, 'playerid', $smurf_map);

    if (isset($t_match['players_c']) && is_array($t_match['players_c'])) {
      foreach ($t_match['players_c'] as &$side) {
        if (!is_array($side)) continue;
        foreach ($side as &$pid) {
          $pid = lrg_remap_id($pid, $smurf_map);
        }
      }
      unset($side, $pid);
    }

    if (is_array($t_new_players)) {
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
        if (isset($t_players[$real]) && !($update_names && !isset($updated_names[$real]))) continue;
        $direct[$real] = $name;
      }
      $t_new_players = $direct;
    }
  }

  if ($name_map === [] || !is_array($t_new_players)) return;
  foreach ($t_new_players as $id => $name) {
    $pid = lrg_parse_account_id($id);
    if ($pid === null || !isset($name_map[$pid])) continue;
    if (!empty($name_fixed[$pid])) continue;
    $t_new_players[$id] = $name_map[$pid];
  }
}
