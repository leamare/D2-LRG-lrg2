<?php 

/**
 * God bless your soul, the brave one.
 * Even I would rather not look inside of what's hidden here.
 */

include_once __DIR__.'/comebacks.php';
include_once __DIR__.'/account_overrides.php';
include_once __DIR__.'/skillPriority.php';
include_once __DIR__.'/fetch_valve_api.php';
include_once __DIR__.'/fetch_league_info.php';
include_once __DIR__.'/match_ext.php';
include_once __DIR__.'/match_fail.php';
include_once __DIR__.'/draft_donate.php';
include_once __DIR__.'/bot_match_detector.php';
include_once __DIR__.'/../../modules/commons/fantasy_mvp.php';
include_once __DIR__.'/../../modules/commons/neutral_tiers.php';

function conn_restart() {
  global $conn, $lrg_sql_host, $lrg_sql_user, $lrg_sql_pass, $lrg_sql_db;
  $conn->close();
  $conn = lrg_mysqli_connect($lrg_sql_db);
  $conn->set_charset('utf8mb4');
}

function fetch($match) {
  global $opendota, $conn, $rnum, $matches, $failed_matches, $scheduled, $scheduled_stratz, $t_teams, $t_players, $t_leagues, $use_stratz, $require_stratz,
  $request_unparsed, $meta, $stratz_timeout_retries, $force_adding, $cache_dir, $lg_settings, $lrg_use_cache, $first_scheduled,
  $use_full_stratz, $scheduled_wait_period, $steamapikey, $force_await, $players_list, $rank_limit, $stratztoken, $ignore_stratz,
  $update_unparsed, $request_unparsed_players, $stratz_graphql, $api_cooldown_seconds, $update_names, $updated_names, $rewrite_existing,
  $ignore_abandons, $lastversion, $schema, $min_duration_seconds, $min_score_side, $fallback_valveapi, $meta_spells_tags_flip,
  $addition_mode, $present_tables, $missing_tables, $cache_was_incomplete, $repair_mode,
  $lrg_smurf_overrides, $lrg_player_name_overrides, $t_players_name_fixed;

  $t_match = [];
  $fetch_source = null; // 1=opendota 2=stratz 3=od .json cache; lrgcache keeps its own
  $t_matchlines = [];
  $t_adv_matchlines = [];
  $t_draft = [];
  $t_items = null;
  $t_new_players = [];
  $t_starting_items = [];
  $t_skill_builds = [];
  $t_wards = [];
  $t_runes = [];
  $t_objectives = [];
  $t_chat_report = null;
  $t_matches_ext = null;
  $matchdata_od = null;
  $od_chat = null;
  $bad_replay = false;

  $players_update = false;
  $match_skip = false;
  $present_tables = [];
  $missing_tables = [];
  $cache_was_incomplete = false;
  $needs_od_supplement = false;
  $_items_tbl = ($lg_settings['main']['itemslines'] ?? false) ? 'itemslines' : 'items';

  if ($lg_settings['main']['teams']) {
    $t_team_matches = [];
  }

  $conn->ping();
  // if (!$conn->query('SELECT 1')) {
  //   conn_restart();
  // }

  if (empty($match) || $match[0] == "#" || $match[0] == "[" || strlen($match) < 2) return true;

  $match_rules = processRules($match);

  if (function_exists('lrg_fetcher_alloc_match_seq')) {
    $match_seq = lrg_fetcher_alloc_match_seq();
  } else {
    $match_seq = $rnum;
    $rnum++;
  }
  $log_ts = function_exists('lrg_fetcher_match_log_timestamp') ? lrg_fetcher_match_log_timestamp() : date('Y-m-d H:i:s');
  echo("[ $match_seq\t] [ $log_ts ] Match $match: ");

  if (!empty($lg_settings['match_limit_after'])) {
    if ($match < $lg_settings['match_limit_after']) {
      echo("..Match outside the match id range, skipping...\n");
      return true;
    }
  }
  if (!empty($lg_settings['match_limit_before'])) {
    if ($match > $lg_settings['match_limit_before']) {
      echo("..Match outside the match id range, skipping...\n");
      return true;
    }
  }

  if (($schema['matches_failed'] ?? false) && lrg_match_fail_exceeded($conn, (int)$match)) {
    echo("Retries exceeded, skipping\n");
    return true;
  }

  $query = $conn->query("SELECT matchid FROM matches WHERE matchid = ".$match.";");

  if (isset($query->num_rows) && $query->num_rows) {
    if ($update_unparsed) {
      $query = $conn->query("SELECT matchid FROM adv_matchlines WHERE matchid = ".$match.";");
      $match_parsed = isset($query->num_rows) && $query->num_rows;
      if ($lg_settings['main']['items'] && $match_parsed) {
        $query = $conn->query("SELECT matchid FROM items WHERE matchid = ".$match.";");
        $match_parsed = isset($query->num_rows) && $query->num_rows;
      }
    }
    if ($request_unparsed_players) {
      $query = $conn->query("SELECT matchid FROM matchlines WHERE matchid = ".$match." and playerid < 0;");
      $match_parsed = $match_parsed && !(isset($query->num_rows) && $query->num_rows);
      $players_update = true;
      if (!$match_parsed) {
        echo("Players data is incomplete, updating...");
      }
    }

    if ($addition_mode) {
      $q = $conn->query("SELECT matchid FROM adv_matchlines WHERE matchid=$match LIMIT 1");
      if ($q && $q->num_rows) $present_tables[] = 'adv_matchlines';
      else $missing_tables[] = 'adv_matchlines';

      if ($lg_settings['main']['items'] ?? false) {
        $q = $conn->query("SELECT matchid FROM $_items_tbl WHERE matchid=$match LIMIT 1");
        if ($q && $q->num_rows) $present_tables[] = $_items_tbl;
        else $missing_tables[] = $_items_tbl;
      }
      if ($schema['skill_builds'] ?? false) {
        $q = $conn->query("SELECT matchid FROM skill_builds WHERE matchid=$match LIMIT 1");
        if ($q && $q->num_rows) $present_tables[] = 'skill_builds';
        else $missing_tables[] = 'skill_builds';
      }
      if ($schema['starting_items'] ?? false) {
        $q = $conn->query("SELECT matchid FROM starting_items WHERE matchid=$match LIMIT 1");
        if ($q && $q->num_rows) $present_tables[] = 'starting_items';
        else $missing_tables[] = 'starting_items';
      }
      if ($schema['wards'] ?? false) {
        $q = $conn->query("SELECT matchid FROM wards WHERE matchid=$match LIMIT 1");
        if ($q && $q->num_rows) $present_tables[] = 'wards';
        else $missing_tables[] = 'wards';
      }
      if (($lg_settings['main']['fantasy'] ?? false) && ($schema['fantasy_mvp'] ?? false)) {
        $q = $conn->query("SELECT matchid FROM fantasy_mvp_points WHERE matchid=$match LIMIT 1");
        if ($q && $q->num_rows) $present_tables[] = 'fantasy_mvp_points';
        else $missing_tables[] = 'fantasy_mvp_points';
      }

      [$_ext_present, $_ext_missing] = lrg_fetch_check_ext_tables($conn, (int)$match, $schema, !empty($repair_mode));
      $present_tables = array_merge($present_tables, $_ext_present);
      $missing_tables = array_merge($missing_tables, $_ext_missing);

      if (empty($missing_tables)) {
        echo("All tables populated, skipping\n");
        return true;
      }
      echo("Missing: ".implode(', ', $missing_tables)."..Adding.");
    } elseif (!$rewrite_existing && (!$update_unparsed || $match_parsed)) {
      echo("Already in database, skipping\n");
      return true;
    } else {
      echo("Match exists, rewriting...");
    }

    $match_exists = true;
  } else {
    $match_exists = false;
  }

  // Snapshot known ranked identity before a rewrite wipe
  $prior_match_meta = null;
  if ($match_exists && !$addition_mode) {
    $prior_match_meta = ['mmr' => null, 'replay_salt' => null, 'by_hero' => []];
    if (!empty($schema['matches_mmr']) || !empty($schema['matches_replay_salt'])) {
      $cols = [];
      if (!empty($schema['matches_mmr'])) $cols[] = 'mmr';
      if (!empty($schema['matches_replay_salt'])) $cols[] = 'replay_salt';
      $pq = $conn->query("SELECT ".implode(', ', $cols)." FROM matches WHERE matchid = ".$match." LIMIT 1");
      if ($pq && ($prow = $pq->fetch_assoc())) {
        if (!empty($schema['matches_mmr']) && $prow['mmr'] !== null && $prow['mmr'] !== '') {
          $prior_match_meta['mmr'] = (int)$prow['mmr'];
        }
        if (!empty($schema['matches_replay_salt']) && isset($prow['replay_salt'])
            && $prow['replay_salt'] !== null && $prow['replay_salt'] !== '') {
          $prior_match_meta['replay_salt'] = (int)$prow['replay_salt'];
        }
      }
    }
    $pq = $conn->query("SELECT heroid, playerid FROM matchlines WHERE matchid = ".$match);
    if ($pq) {
      while ($prow = $pq->fetch_assoc()) {
        $hid = (int)$prow['heroid'];
        $pid = (int)$prow['playerid'];
        if ($hid > 0 && $pid > 0) {
          $prior_match_meta['by_hero'][$hid] = $pid;
        }
      }
    }
    if ($prior_match_meta['mmr'] === null && $prior_match_meta['replay_salt'] === null
        && empty($prior_match_meta['by_hero'])) {
      $prior_match_meta = null;
    }
  }

  $data = [
    'query' => "query MatchPlayers {
      match(id: $match) { 
        parsedDateTime, players { steamAccount { id, isAnonymous, name, seasonRank, proSteamAccount { name } } },
        pickBans {
          heroId,
          bannedHeroId,
          order,
          playerIndex,
          isPick,
          isRadiant,
          wasBannedSuccessfully
        }
      } 
    }",
  ];
  $data['query'] = str_replace("  ", "", $data['query']);
  $data['query'] = str_replace("\n", " ", $data['query']);
  if (!empty($stratztoken)) $data['key'] = $stratztoken;
  
  $stratz_request = "https://api.stratz.com/graphql?".http_build_query($data);

  if($lrg_use_cache && file_exists("$cache_dir/".$match.".lrgcache.json")  && filesize("$cache_dir/".$match.".lrgcache.json") && (!$players_update || !empty($match_rules))) {
    echo("Reusing LRG cache.");
    $json = file_get_contents("$cache_dir/".$match.".lrgcache.json");
    $matchdata = json_decode($json, true);
    $matchdata['iscache'] = true;

    $t_match = $matchdata['matches'];
    $t_matchlines = $matchdata['matchlines'];
    $t_draft = $matchdata['draft'];
    $t_adv_matchlines = $matchdata['adv_matchlines'];
    $t_items = $matchdata['items'] ?? [];
    $t_starting_items = $matchdata['starting_items'] ?? [];
    $t_skill_builds = $matchdata['skill_builds'] ?? [];
    $t_wards = $matchdata['wards'] ?? [];
    $t_runes = $matchdata['runes'] ?? [];
    $t_objectives = $matchdata['objectives'] ?? [];
    $t_chat_report = lrg_chat_report_rows($matchdata['chat_report'] ?? null) ?: null;
    $t_matches_ext = $matchdata['matches_ext'] ?? null;
    $t_match['synthetic_match_id'] = !empty($matchdata['synthetic_match_id']) ? 1 : 0;

    if ($addition_mode && !empty($missing_tables)) {
      $od_cache_keys = [
        'adv_matchlines' => 'adv_matchlines',
        'items'          => 'items',
        'itemslines'     => 'items',
        'skill_builds'   => 'skill_builds',
        'starting_items' => 'starting_items',
        'wards'          => 'wards',
        'runes'          => 'runes',
        'objectives'     => 'objectives',
        'chat_report'    => 'chat_report',
        'matches_ext'    => 'matches_ext',
      ];
      foreach ($missing_tables as $_mt) {
        $ck = $od_cache_keys[$_mt] ?? null;
        if ($ck === null) continue;
        $empty_ck = empty($matchdata[$ck]);
        if ($_mt === 'chat_report' && !lrg_chat_report_rows($matchdata[$ck] ?? null)) $empty_ck = true;
        if ($empty_ck) {
          $needs_od_supplement = true;
          $cache_was_incomplete = true;
        }
      }
      unset($_mt, $ck);
    }

    $player_tags = [];

    if (empty($t_adv_matchlines)) {
      $bad_replay = true;
      echo "..WARNING: bad replay.";
    }

    if($matchdata['matches']['duration'] < $min_duration_seconds) {
      return lrg_fetch_skip_short(
        "..Duration is less than ".($min_duration_seconds/60)." minutes, skipping...\n",
        $match,
        $matchdata ?? [],
        $t_draft ?? [],
        $t_matchlines ?? []
      );
    }

    $bot = lrg_detect_bot_match($matchdata);
    if ($bot['bot']) {
      echo("..Bot match detected (".$bot['reason']."), skipping.\n");
      if (function_exists('lrg_fetcher_bot_increment')) lrg_fetcher_bot_increment();
      return true;
    }

    foreach($matchdata['players'] as $p) {
      if(!isset($t_players[$p['playerID']]) || ($update_names && !isset($updated_names[$p['playerID']])) ) {
        $t_new_players[$p['playerID']] = $p['nickname'];
      }
    }
    if (isset($t_team_matches) && isset($matchdata['teams'])) {
      $t_team_matches = $matchdata['teams_matches'];
      foreach($matchdata['teams'] as $t) {
        if (!isset($t_teams[$t['teamid']])) {
          $t_teams[ $t['teamid'] ] = array(
            "name" => $t['name'],
            "tag" => $t['tag'],
            "added" => false
          );
        }
      }
    }

    if (($schema['leagues'] ?? false) && isset($matchdata['leagues']) && !empty($matchdata['leagues'])) {
      foreach ($matchdata['leagues'] as $l) {
        $tid = isset($l['ticket_id']) ? (int)$l['ticket_id'] : 0;
        if ($tid <= 0) {
          continue;
        }
        if (!isset($t_leagues[$tid])) {
          $t_leagues[$tid] = [
            'name' => $l['name'] ?? null,
            'url' => $l['url'] ?? null,
            'description' => $l['description'] ?? null,
            'added' => false,
          ];
        } else {
          if (empty($t_leagues[$tid]['name']) && !empty($l['name'])) {
            $t_leagues[$tid]['name'] = $l['name'];
          }
          if (empty($t_leagues[$tid]['url']) && isset($l['url']) && $l['url'] !== null && $l['url'] !== '') {
            $t_leagues[$tid]['url'] = $l['url'];
          }
          if (empty($t_leagues[$tid]['description']) && isset($l['description']) && $l['description'] !== null && $l['description'] !== '') {
            $t_leagues[$tid]['description'] = $l['description'];
          }
        }
      }
    }

    if($matchdata['matches']['duration'] < $min_duration_seconds) {
      return lrg_fetch_skip_short(
        "..Duration is less than ".($min_duration_seconds/60)." minutes, skipping...\n",
        $match,
        $matchdata ?? [],
        $t_draft ?? [],
        $t_matchlines ?? []
      );
    }

    $abuse_bot = lrg_detect_bot_match($matchdata);
    if ($abuse_bot['bot']) {
      echo("..Bot match detected (".$abuse_bot['reason']."), skipping.\n");
      if (function_exists('lrg_fetcher_bot_increment')) lrg_fetcher_bot_increment();
      return true;
    }

    if (!isset($matchdata['payload'])) {
      $matchdata['payload'] = [
        'score_radiant' => 0,
        'score_dire' => 0,
      ];

      foreach ($matchdata['matchlines'] as $pl) {
        $matchdata['payload'][ $pl['isRadiant'] ? 'score_radiant' : 'score_dire' ] += $pl['kills'];
      }
    }
    if($matchdata['payload']['score_radiant'] < $min_score_side && $matchdata['payload']['score_dire'] < $min_score_side) {
      return lrg_fetch_skip_short(
        "..Low score, skipping.\n",
        $match,
        $matchdata ?? [],
        $t_draft ?? [],
        $t_matchlines ?? []
      );
    }
    // if ($matchdata['payload']['leavers'] && !$ignore_abandons) {
    //   echo("..Abandon detected, skipping.\n");
    //   return true;
    // }

    if (!empty($lg_settings['cluster_allowlist'])) {
      if (!in_array($matchdata['matches']['cluster'] ?? 0, $lg_settings['cluster_allowlist'])) {
        echo("..Cluster ".($matchdata['matches']['cluster'] ?? 0)." is not in allowlist, skipping...\n");
        return true;
      }
    }
    if (!empty($lg_settings['cluster_denylist'])) {
      if (in_array($matchdata['matches']['cluster'] ?? 0, $lg_settings['cluster_denylist'])) {
        echo("..Cluster ".($matchdata['matches']['cluster'] ?? 0)." is in denylist, skipping...\n");
        return true;
      }
    }

    if (!empty($lg_settings['version_allowlist'])) {
      if (!in_array($matchdata['matches']['version'] ?? 0, $lg_settings['version_allowlist'])) {
        echo("..Version ".($matchdata['matches']['version'] ?? 0)." is not in allowlist, skipping...\n");
        return true;
      }
    }
    if (!empty($lg_settings['version_denylist'])) {
      if (in_array($matchdata['matches']['version'] ?? 0, $lg_settings['version_denylist'])) {
        echo("..Version ".($matchdata['matches']['version'] ?? 0)." is in denylist, skipping...\n");
        return true;
      }
    }

    if (!empty($lg_settings['time_limit_after'])) {
      if ($matchdata['matches']['start_date'] < $lg_settings['time_limit_after']) {
        echo("..Match outside the time range, skipping...\n");
        return true;
      }
    }
    if (!empty($lg_settings['time_limit_before'])) {
      if ($matchdata['matches']['start_date'] > $lg_settings['time_limit_before']) {
        echo("..Match outside the time range, skipping...\n");
        return true;
      }
    }
    if (!empty($lg_settings['game_mode_allowlist'])) {
      if (!in_array($matchdata['matches']['modeID'], $lg_settings['game_mode_allowlist'])) {
        echo("..Game mode ".($matchdata['matches']['modeID'] ?? 0)." is not in allowlist, skipping...\n");
        return true;
      }
    }
  } elseif($lrg_use_cache && file_exists("$cache_dir/".$match.".json") && !$players_update) {
    echo("Reusing cache.");
    $json = file_get_contents("$cache_dir/".$match.".json");
    $matchdata_od = json_decode($json, true);
    $matchdata = $matchdata_od;
    $fetch_source = 3;
    if (empty($od_chat) && !empty($matchdata['chat'])) $od_chat = $matchdata['chat'];
    if (empty($t_chat_report) && !empty($matchdata['chat'])) {
      $t_chat_report = lrg_extract_chat_report((int)$match, $matchdata, $t_matchlines ?? []);
    }
    
  // } else if($lrg_use_cache && file_exists("$cache_dir/".$match.".json") && file_exists("$cache_dir/unparsed_".$match.".json") && $force_adding) {
  //   echo("Reusing unparsed cache.");
  //   $json = file_get_contents("$cache_dir/unparsed_".$match.".json");
  //   $matchdata = json_decode($json, true);
  //   $bad_replay = true;
  }
  
  if(empty($matchdata) && $stratz_graphql) {
    echo("Requesting STRATZ GraphQL.");

    try {
      $matchdata = get_stratz_response($match);
      $matchdata['isstratz'] = true;
      $fetch_source = 2;
      if (empty($matchdata) || empty($matchdata['matches'])) {
        throw new Exception("Unknown Stratz error, likely a failed request and/or 503");
      }
    } catch (Exception $e) {
      echo "[E] STRATZ ERROR: ".$e->getMessage()."\n";
      $matchdata = [];
    }

    global $stratz_graphql_group, $stratz_graphql_group_counter;
    if ($stratz_graphql_group) $stratz_graphql_group_counter--;

    $stratz_request = null;
    if (!empty($matchdata)) {
      if($matchdata['matches']['duration'] < $min_duration_seconds) {
        return lrg_fetch_skip_short(
          "..Duration is less than ".($min_duration_seconds/60)." minutes, skipping...\n",
          $match,
          $matchdata ?? [],
          $t_draft ?? [],
          $t_matchlines ?? []
        );
      }
      
      $bot = lrg_detect_bot_match($matchdata);
      if ($bot['bot']) {
        echo("..Bot match detected (".$bot['reason']."), skipping.\n");
        if (function_exists('lrg_fetcher_bot_increment')) lrg_fetcher_bot_increment();
        return true;
      }
    
      if($matchdata['payload']['score_radiant'] < $min_score_side && $matchdata['payload']['score_dire'] < $min_score_side) {
        return lrg_fetch_skip_short(
          "..Low score, skipping.\n",
          $match,
          $matchdata ?? [],
          $t_draft ?? [],
          $t_matchlines ?? []
        );
      }
      if ($matchdata['payload']['leavers'] && !$ignore_abandons) {
        echo("..Abandon detected, skipping.\n");
        return true;
      }

      if (!empty($lg_settings['cluster_allowlist'])) {
        if (!in_array($matchdata['matches']['cluster'] ?? 0, $lg_settings['cluster_allowlist'])) {
          echo("..Cluster ".($matchdata['matches']['cluster'] ?? 0)." is not in allowlist, skipping...\n");
          return true;
        }
      }
      if (!empty($lg_settings['cluster_denylist'])) {
        if (in_array($matchdata['matches']['cluster'] ?? 0, $lg_settings['cluster_denylist'])) {
          echo("..Cluster ".($matchdata['matches']['cluster'] ?? 0)." is in denylist, skipping...\n");
          return true;
        }
      }

      if (!empty($lg_settings['version_allowlist'])) {
        if (!in_array($matchdata['matches']['version'] ?? 0, $lg_settings['version_allowlist'])) {
          echo("..Version ".($matchdata['matches']['version'] ?? 0)." is not in allowlist, skipping...\n");
          return true;
        }
      }
      if (!empty($lg_settings['version_denylist'])) {
        if (in_array($matchdata['matches']['version'] ?? 0, $lg_settings['version_denylist'])) {
          echo("..Version ".($matchdata['matches']['version'] ?? 0)." is in denylist, skipping...\n");
          return true;
        }
      }

      if (!empty($lg_settings['time_limit_after'])) {
        if ($matchdata['matches']['start_date'] < $lg_settings['time_limit_after']) {
          echo("..Match outside the time range, skipping...\n");
          return true;
        }
      }
      if (!empty($lg_settings['time_limit_before'])) {
        if ($matchdata['matches']['start_date'] > $lg_settings['time_limit_before']) {
          echo("..Match outside the time range, skipping...\n");
          return true;
        }
      }
      if (!empty($lg_settings['game_mode_allowlist'])) {
        if (!in_array($matchdata['matches']['game_mode'], $lg_settings['game_mode_allowlist'])) {
          echo("..Game mode ".($matchdata['matches']['game_mode'] ?? 0)." is not in allowlist, skipping...\n");
          return true;
        }
      }

      if (empty($matchdata['adv_matchlines'])) {
        echo "..Incomplete stratz data, requesting OD...";
        $bad_replay = true;

        // 14*24*3600 = two weeks
        $already_scheduled = in_array($match, $scheduled)
          || (isset($GLOBALS['lrg_fetcher_scheduled_path']) && lrg_fetcher_scheduled_has($match));

        if($request_unparsed && !$already_scheduled && !empty($match) && (time() - $matchdata['matches']['start_date'] < 1209600)) {
          shell_exec("php tools/replay_request_stratz.php -m$match");
          echo "..Requested and scheduled $match\n";
          $first_scheduled[$match] = time();
          $scheduled_stratz[] = $match;
          if (isset($GLOBALS['lrg_fetcher_scheduled_path'])) lrg_fetcher_scheduled_add($match);
        }

        //unset($matchdata);
      }

      if (!empty($matchdata)) { //  && !$bad_replay
        $t_match = $matchdata['matches'];
        $t_match['source'] = 2;
        $t_matchlines = $matchdata['matchlines'];
        $t_draft = $matchdata['draft'];
        $t_adv_matchlines = $matchdata['adv_matchlines'];
        $t_items = $matchdata['items'];
        $t_starting_items = $matchdata['starting_items'];
        $t_skill_builds = $matchdata['skill_builds'];
        $t_wards = $matchdata['wards'];
        $t_runes = $matchdata['runes'] ?? [];
        $t_objectives = $matchdata['objectives'] ?? [];
        $t_chat_report = lrg_chat_report_rows($matchdata['chat_report'] ?? null) ?: null;
        $t_matches_ext = $matchdata['matches_ext'] ?? null;

        foreach($matchdata['players'] as $p) {
          if(!isset($t_players[$p['playerID']]) || ($update_names && !isset($updated_names[$p['playerID']]) )) {
            $t_new_players[$p['playerID']] = $p['nickname'];
          }
        }
        if (isset($t_team_matches) && isset($matchdata['teams'])) {
          $t_team_matches = $matchdata['teams_matches'];
          foreach($matchdata['teams'] as $t) {
            if (!isset($t_teams[$t['teamid']])) {
              $t_teams[ $t['teamid'] ] = array(
                "name" => $t['name'],
                "tag" => $t['tag'],
                "added" => false
              );
            }
          }
        }
      } else {
        $match_players = $matchdata['players'];
        foreach($matchdata['players'] as $p) {
          if(!isset($t_players[$p['playerID']])) {
            $t_new_players[$p['playerID']] = $p['nickname'];
          }
        }
        unset($matchdata);
      }
    } else {
      if(!in_array($match, $scheduled) && !empty($matchdata)) {
        //`php tools/replay_request_stratz.php -m$match`;
        echo "..Rescheduled $match STRATZ\n";
        $requested_before = isset($first_scheduled[$match]);
        $first_scheduled[$match] = time();
        $scheduled_stratz[] = $match;
        $scheduled[] = $match;
        if ($requested_before) return lrg_fetch_retry_or_give_up('unparsed');
      }
    }
  }
  
  if (empty($matchdata) || $needs_od_supplement || ( empty($matchdata['items']) && !$bad_replay && !$force_adding ) || ( $bad_replay && !$force_adding )) {
    echo("Requesting.");
    if (empty($matchdata_od)) $fetch_source = 1;

    if (!$ignore_stratz && !$stratz_graphql && (!empty($players_list) || !empty($rank_limit))) {
      $json = false;
      do {
        $json = file_get_contents($stratz_request);
      } while (!$json);
      $stratz = empty($json) ? [] : json_decode($json, true);

      $players = $stratz['players'];
      foreach ($players as $pl) {
        if (!empty($players_list) && !in_array($pl['steamAccount']['id'], $players_list)) {
          echo "Player(s) are not in allow list, skipping.\n";
          return true;
        }
        if (!empty($lg_settings['players_denylist']) && in_array($pl['steamAccount']['id'], $lg_settings['players_denylist'])) {
          echo "Player(s) are in deny list, skipping.\n";
          return true;
        }
        if (!empty($rank_limit) && isset($pl['steamAccount']['seasonRank']) && $pl['steamAccount']['seasonRank'] < $rank_limit) {
          echo "Rank lower than required, skipping.\n";
          return true;
        }
      }
    }

    $matchdata_stratz = $matchdata ?? null;
    $matchdata = empty($matchdata_od) ? $opendota->match($match) : $matchdata_od;
    
    if ($needs_od_supplement) $cache_was_incomplete = true;
    echo("..OK.");

    if (is_array($matchdata) && !empty($matchdata['chat'])) $od_chat = $matchdata['chat'];
    if (empty($t_chat_report) && is_array($matchdata) && !empty($matchdata['chat'])) {
      $t_chat_report = lrg_extract_chat_report((int)$match, $matchdata, $t_matchlines ?? []);
    }
    
    if (empty($matchdata) || empty($matchdata['duration']) || empty($matchdata['players'])) {
      if (empty($matchdata_stratz) && ($fallback_valveapi ?? true)) {
        // fallback to Valve API
        echo("..Trying Steam API.");
        $matchdata_stratz = fetch_valve_api($match);

        if (!empty($matchdata_stratz)) {
          $bad_replay = true;
          $t_match = $matchdata_stratz['matches'];
          $t_team_matches = $matchdata_stratz['teams_matches'];
          $t_matchlines = $matchdata_stratz['matchlines'];
          $t_draft = $matchdata_stratz['draft'];
          foreach($matchdata_stratz['players'] as $p) {
            if(!isset($t_players[$p['playerID']]) || ($update_names && !isset($updated_names[$p['playerID']]) )) {
              $t_new_players[$p['playerID']] = $p['nickname'];
            }
          }
        }
        $stratz_request = "";
      }
      if (empty($matchdata_stratz)) {
        echo("..MISSING: Unable to read JSON skipping.\n");
        //if (!isset($matchdata['duration'])) var_dump($matchdata);

        $already_scheduled = in_array($match, $scheduled)
          || (isset($GLOBALS['lrg_fetcher_scheduled_path']) && lrg_fetcher_scheduled_has($match));

        if($request_unparsed && !$already_scheduled) {
          $req = $opendota->request_match($match);
          $jobId = $req['job']['jobId'] ?? null;
          echo "[\t] Requested and scheduled $match" . ($jobId ? " (jobId $jobId)" : "") . "\n";
          $first_scheduled[$match] = time();
          $scheduled[] = $match;
          if (isset($GLOBALS['lrg_fetcher_scheduled_path'])) lrg_fetcher_scheduled_add($match);
          return lrg_fetch_retry_or_give_up('unparsed');
        } else {
          return lrg_fetch_fail_missing();
        }
      } else {
        $matchdata = $matchdata_stratz;
      }
    } else {
      if($matchdata['duration'] < $min_duration_seconds) {
          return lrg_fetch_skip_short("..Duration is less than ".($min_duration_seconds/60)." minutes, skipping...\n", $match, $matchdata ?? [], $t_draft ?? [], $t_matchlines ?? []);
      }
      if (empty($lg_settings['allow_botmatches']) && isset($matchdata['human_players']) && $matchdata['human_players'] < 10) {
        echo("..Bot match, skipping.\n");
        return true;
      }
      if (!$matchdata['radiant_score']) {
        $matchdata['radiant_score'] = 0;
        $n = round(sizeof($matchdata['players'])/2);
        for ($i=0; $i<$n; $i++) $matchdata['radiant_score'] += $matchdata['players'][$i]['kills'];
      }
      if (!$matchdata['dire_score']) {
        $matchdata['dire_score'] = 0;
        $n = sizeof($matchdata['players']);
        for ($i=5; $i<$n; $i++) $matchdata['dire_score'] += $matchdata['players'][$i]['kills'];
      }
      if($matchdata['radiant_score'] < $min_score_side && $matchdata['dire_score'] < $min_score_side) {
          return lrg_fetch_skip_short("..Low score, skipping.\n", $match, $matchdata ?? [], $t_draft ?? [], $t_matchlines ?? []);
      }

      $abandon = false;
      for($i=0; $i<10; $i++) {
          if($matchdata['players'][$i]['abandons'] ?? 0) {
              $abandon = true;
              break;
          }
      }

      if(!$ignore_abandons && $abandon) {
          echo("..Abandon detected, skipping.\n");
          return true;
      }

      if (!isset($matchdata['players'][0]['hero_damage']) && empty($t_matchlines)) {
        if ($ignore_abandons) {
          echo("..Warning: no damage stats!\n");
        } else {
          echo("..Damage stats missing, skipping match.\n");
          return lrg_fetch_fail_missing();
        }
      }

      if (!empty($lg_settings['cluster_allowlist'])) {
        if (!in_array($matchdata['cluster'] ?? 0, $lg_settings['cluster_allowlist'])) {
          echo("..Cluster ".($matchdata['cluster'] ?? 0)." is not in allowlist, skipping...\n");
          return true;
        }
      }
      if (!empty($lg_settings['cluster_denylist'])) {
        if (in_array($matchdata['cluster'] ?? 0, $lg_settings['cluster_denylist'])) {
          echo("..Cluster ".($matchdata['cluster'] ?? 0)." is in denylist, skipping...\n");
          return true;
        }
      }

      if (!empty($lg_settings['game_mode_allowlist'])) {
        if (!in_array($matchdata['game_mode'], $lg_settings['game_mode_allowlist'])) {
          echo("..Game mode ".($matchdata['game_mode'] ?? 0)." is not in allowlist, skipping...\n");
          return true;
        }
      }

      $t_version = lrg_resolve_patchid($matchdata, $meta);
      if (!empty($lg_settings['version_allowlist'])) {
        if (!in_array($t_version, $lg_settings['version_allowlist'])) {
          echo("..Version ".($t_version)." is not in allowlist, skipping...\n");
          return true;
        }
      }
      if (!empty($lg_settings['version_denylist'])) {
        if (in_array($t_version, $lg_settings['version_denylist'])) {
          echo("..Version ".($t_version)." is in denylist, skipping...\n");
          return true;
        }
      }

      if (!empty($lg_settings['time_limit_after'])) {
        if ($matchdata['start_time'] < $lg_settings['time_limit_after']) {
          echo("..Match outside the time range, skipping...\n");
          return true;
        }
      }
      if (!empty($lg_settings['time_limit_before'])) {
        if ($matchdata['start_time'] > $lg_settings['time_limit_before']) {
          echo("..Match outside the time range, skipping...\n");
          return true;
        }
      }

      if (empty($matchdata['players'][0]['lh_t'])) {
        $already_scheduled = in_array($match, $scheduled)
          || (isset($GLOBALS['lrg_fetcher_scheduled_path']) && lrg_fetcher_scheduled_has($match));
        if($request_unparsed && !$already_scheduled) {
          $req = $opendota->request_match($match);
          $jobId = $req['job']['jobId'] ?? null;
          echo "..Unparsed. Requested and scheduled $match" . ($jobId ? " (jobId $jobId)" : "") . "\n";
          $first_scheduled[$match] = time();
          $scheduled[] = $match;
          if (isset($GLOBALS['lrg_fetcher_scheduled_path'])) {
            lrg_fetcher_scheduled_add($match);
          }
          return lrg_fetch_retry_or_give_up('unparsed');
        }

        if(!$force_adding) {
          echo("..ERROR: Replay isn't parsed.\n");
          return lrg_fetch_fail_missing();
        } else {
          echo("..WARNING: Replay isn't parsed.");
          $bad_replay = true;
        }
      }
    }
  }

  if (!empty($players_list)) {
    $players = $matchdata[0]['players'];
    foreach ($players as $pl) {
      if (!in_array($pl['account_id'], $players_list)) {
        return true;
      }
    }
  }

  if (!empty($stratz_request) && ( (!file_exists("$cache_dir/".$match.".lrgcache.json") && !file_exists("$cache_dir/".$match.".json")) 
        || ( $bad_replay && !$force_adding && !(($matchdata['iscache'] ?? false) || ($matchdata['isstratz'] ?? false) ) )
        || $players_update) ) {

    if(!isset($matchdata['lobby_type']) || $players_update || ($matchdata['lobby_type'] != 1 && $matchdata['lobby_type'] != 2 && $use_stratz && !$ignore_stratz)) {
      echo("..Requesting STRATZ.");

      if (empty($stratz)) {
        $json = @file_get_contents($stratz_request, false, stream_context_create([
          'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
          ]
        ]));

        $stratz = empty($json) ? [] : json_decode($json, true)['data']['match'];
      }

      if (!empty($stratz['players'])) {
        for($i=0, $j=0, $sz=sizeof($matchdata['players']); $i<$sz; $i++) {
          if(!isset($matchdata['players'][$i]['hero_id']) || !$matchdata['players'][$i]['hero_id'] || $j>9) {
            unset($matchdata['players'][$i]);
            continue;
          }
          if(!isset($matchdata['players'][$i]['account_id']) || !$matchdata['players'][$i]['account_id']) {
            $matchdata['players'][$i]['account_id'] = $stratz['players'][$j]['steamAccount']['id'];

            // TODO:
            if (!isset($t_players[ $matchdata['players'][$i]['account_id'] ])) {
              //$tmp = $opendota->player($matchdata['players'][$i]['account_id']);

              $matchdata['players'][$i]["name"] = !empty($stratz['players'][$j]['steamAccount']['proSteamAccount']) ? 
                $stratz['players'][$j]['steamAccount']['name'] : $stratz['players'][$j]['steamAccount']['name'] ?? null;
              $matchdata['players'][$i]["personaname"] = $stratz['players'][$j]['steamAccount']['name'] ?? null;
            } else {
              $matchdata['players'][$i]["name"] = $t_players[ $matchdata['players'][$i]['account_id'] ];
            }
          }
          $j++;
        }
      }

      if(empty($stratz['parsedDateTime'])) {
        unset($stratz);

        if($request_unparsed && !in_array($match, $scheduled_stratz)) {
          // @file_get_contents($request);
          `php tools/replay_request_stratz.php -m$match`;
          echo "..Requested and scheduled $match\n";
          $first_scheduled[$match] = time();
          $scheduled_stratz[] = $match;
          return lrg_fetch_retry_or_give_up('unparsed');
        }
      }

      // this block of code is outdated and is supposed to work only in emergency situations
      // I'll still change it to use graphql though
      $full_request = false;
      if (empty($matchdata['picks_bans']) && !in_array($match, $failed_matches)) {
        $stratz_retries = $stratz_timeout_retries+1;
        
        while ((empty($stratz['stats']['pickBans']) || empty($stratz['stats']['pickBans']) || empty($stratz)) && $use_full_stratz) {
          $stratz_retries--;
          echo "..STRATZ ERROR";
          sleep(5);
          echo ", retrying.";

          if (empty($stratz['stats']['pickBans'])) {
              // $request = "https://api.stratz.com/api/v1/match/$match".(!empty($stratztoken) ? "?key=$stratztoken" : "");
              $full_request = true;
          }

          $json = @file_get_contents($stratz_request, false, stream_context_create([
            'ssl' => [
              'verify_peer' => false,
              'verify_peer_name' => false,
            ]
          ]));
          $stratz = json_decode($json, true);

          if($full_request && empty($stratz) || !$stratz_retries) {
              echo("..ERROR: Missing STRATZ analysis, skipping.\n");

              if($request_unparsed && !in_array($match, $scheduled_stratz)) {
                @file_get_contents($stratz_request, false, stream_context_create([
                  'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                  ]
                ]));
                `php tools/replay_request_stratz.php -m$match`;
                echo "[\t] Requested and scheduled $match\n";
                $first_scheduled[$match] = time();
                $scheduled_stratz[] = $match;
                unset($stratz);
                break;
              } else if ($require_stratz) {
                echo("..ERROR: Missing STRATZ analysis, skipping.\n");
                $failed_matches[sizeof($failed_matches)] = $match;
                break;
              }
          } else {
            if ($full_request) $stratz = [ $stratz['data']['match'] ];
          }
        }

        if(empty($stratz) && $require_stratz) {
          echo "..Problems when requesting Stratz.\n";
          return lrg_fetch_fail_missing();
        }

        if(!empty($stratz['stats']['pickBans'])) {
          $matchdata['picks_bans_stratz'] = $stratz['stats']['pickBans'];
        } 
      }
      
      $matchdata['players'] = array_values($matchdata['players']);
      
      if (!empty($matchdata['picks_bans_stratz'])) {
        echo("..Stratz data merged.");
        unset($stratz);
      } else {
        echo("..Missing full stratz analysis, merged players.");
      }
    }

    // FIXME: GetMatchDetails doesn't work anymore
    // if($lg_settings['main']['teams'] && (!isset($matchdata['radiant_team']['team_id']) || !isset($matchdata['dire_team']['team_id'])) ) {
    //     $json = @file_get_contents("https://api.steampowered.com/IDOTA2Match_570/GetMatchDetails/V001/?match_id=$match&key=$steamapikey");
    //     $tmp = json_decode($json, true);
    //     unset($json);
    //     if(!isset($matchdata['radiant_team']['team_id'])) {
    //       if(isset($tmp['result']['radiant_team_id'])) {
    //         if(isset($t_teams[$tmp['result']['radiant_team_id']]) ) {
    //           $matchdata['radiant_team']['team_id'] = $tmp['result']['radiant_team_id'];
    //           $matchdata['radiant_team']['name'] = $t_teams[$tmp['result']['radiant_team_id']]['name'];
    //           $matchdata['radiant_team']['tag'] = $t_teams[$tmp['result']['radiant_team_id']]['tag'];
    //         } else {
    //           $matchdata['radiant_team']['team_id'] = $tmp['result']['radiant_team_id'];
    //           $matchdata['radiant_team']['name'] = $tmp['result']['radiant_name'];

    //           $json = @file_get_contents('https://api.steampowered.com/IDOTA2Match_570/GetTeamInfoByTeamID/v001/?key='.$steamapikey.'&teams_requested=1&start_at_team_id='.$matchdata['radiant_team']['team_id']);
    //           $team = json_decode($json, true);

    //           if( !isset($team['result']['teams'][0]['tag']) || $team['result']['teams'][0]['tag'] == null )
    //               $matchdata['radiant_team']['tag'] = generate_tag($tmp['result']['radiant_name']);
    //           else
    //               $matchdata['radiant_team']['tag'] = $team['result']['teams'][0]['tag'];
    //         }
    //       }
    //     }
    //     if(!isset($matchdata['dire_team']['team_id'])) {
    //       if(isset($tmp['result']['dire_team_id'])) {
    //         if(isset($t_teams[$tmp['result']['dire_team_id']]) ) {
    //           $matchdata['dire_team']['team_id'] = $tmp['result']['dire_team_id'];
    //           $matchdata['dire_team']['name'] = $t_teams[$tmp['result']['dire_team_id']]['name'];
    //           $matchdata['dire_team']['tag'] = $t_teams[$tmp['result']['dire_team_id']]['tag'];
    //         } else {
    //           $matchdata['dire_team']['team_id'] = $tmp['result']['dire_team_id'];
    //           $matchdata['dire_team']['name'] = $tmp['result']['dire_name'];

    //           $json = @file_get_contents('https://api.steampowered.com/IDOTA2Match_570/GetTeamInfoByTeamID/v001/?key='.$steamapikey.'&teams_requested=1&start_at_team_id='.$matchdata['dire_team']['team_id']);
    //           $team = json_decode($json, true);

    //           if( !isset($team['result']['teams'][0]['tag']) || $team['result']['teams'][0]['tag'] == null )
    //               $matchdata['dire_team']['tag'] = generate_tag($tmp['result']['dire_name']);
    //           else
    //               $matchdata['dire_team']['tag'] = $team['result']['teams'][0]['tag'];
    //         }
    //       }
    //     }
    // }

    if (empty($od_chat) && !empty($matchdata['chat'])) $od_chat = $matchdata['chat'];
    if (empty($t_chat_report) && !empty($od_chat)) {
      $t_chat_report = lrg_extract_chat_report((int)$match, [
        'chat' => $od_chat,
        'players' => $matchdata['players'] ?? (is_array($matchdata_od) ? ($matchdata_od['players'] ?? []) : []),
      ], $t_matchlines ?? []);
    }
    unset($matchdata['chat']);
    unset($matchdata['cosmetics']);

    // $json = json_encode($matchdata);
    // if(!empty($cache_dir) && $lrg_use_cache) {
    //   $f = fopen("$cache_dir/".($bad_replay ? "unparsed_" : "").$match.".json", "w");
    //   fwrite($f, $json);
    //   fclose($f);

    //   echo("..Saved to cache.");
    // }
  }

  // unset($json);

  if (empty($t_match)) {
    for($i=0; $i<2; $i++, $teamid = null) {
      $tag = $i ? 'radiant_team' : 'dire_team';
      $teamid = $matchdata[$tag.'_id'] ?? null;
    
      if (!empty($teamid) && !empty($match_rules['team']) && isset($match_rules['team'][ $teamid ]))
        $teamid = (int)$match_rules['team'][ $teamid ];
    
      if (isset($match_rules['side'][ $tag ]) || isset($match_rules['side'][ $i ? 'radiant' : 'dire' ]) || isset($match_rules['side'][ $i ]))
        $teamid = (int) ($match_rules['side'][ $tag ] ?? $match_rules['side'][ $i ? 'radiant' : 'dire' ] ?? $match_rules['side'][ $i ] ?? $teamid);
    
      if(empty($teamid)) continue;

      $json = @file_get_contents('https://api.steampowered.com/IDOTA2Match_570/GetTeamInfoByTeamID/v001/?key='.$steamapikey.'&teams_requested=1&start_at_team_id='.$teamid);
      $team = json_decode($json, true);

      $matchdata[$tag.'_id'] = $teamid;
      $matchdata[$tag] = [
        'team_id' => $teamid,
        'name' => $team['result']['teams'][0]['name'] ?? "Team $teamid",
        'tag' => $team['result']['teams'][0]['tag'] ?? generate_tag($team['result']['teams'][0]['name'] ?? "Team $teamid"),
      ];
    }
  } else {
    if (!empty($t_team_matches))
      foreach ($t_team_matches as $i => $tm) {
        $tag = $tm['is_radiant'] ? 'radiant_team' : 'dire_team';
        $short_tag = $tm['is_radiant'] ? 'radiant' : 'dire';
        
        if (!empty($match_rules['team']) && isset($match_rules['team'][ $tm['teamid'] ])) {
          $t_team_matches[$i]['teamid'] = (int)$match_rules['team'][ $tm['teamid'] ];
        }
      
        if (!empty($match_rules['side']) && (isset($match_rules['side'][ $tag ]) || isset($match_rules['side'][ $tm['is_radiant'] ? 'radiant' : 'dire' ]) || isset($match_rules['side'][ $tm['is_radiant'] ])))
          $t_team_matches[$i]['teamid'] = (int) ($match_rules['side'][ $tag ] ?? $match_rules['side'][ $tm['is_radiant'] ? 'radiant' : 'dire' ] ?? $match_rules['side'][ $tm['is_radiant'] ] ?? $tm['teamid']);

        if (!isset($t_teams[ $tm['teamid'] ])) {
          $team_name = isset($matchdata[$tag]) ? $matchdata[$tag]['name'] : $matchdata[$short_tag.'_name'];

          if (empty($team_name)) {
            $json = @file_get_contents('https://api.steampowered.com/IDOTA2Match_570/GetTeamInfoByTeamID/v001/?key='.$steamapikey.'&teams_requested=1&start_at_team_id='.$tm['teamid']);
            $team = json_decode($json, true);

            $team_name = $team['result']['teams'][0]['name'] ?? "Team {$tm['teamid']}";
            $team_tag = $team['result']['teams'][0]['tag'] ?? "";
          } else {
            $team_tag = isset($matchdata[$tag]) ? $matchdata[$tag]['tag'] : $matchdata[$short_tag.'_tag'];
          }

          if (empty($team_tag) || strlen($team_tag) > 8 || strlen($team_tag) < 3) {
            $team_tag = generate_tag($team_name);
          }

          $t_teams[ $tm['teamid'] ] = [
            'name' => $team_name,
            'tag' => $team_tag,
            'added' => false
          ];
        }
      }
    else $t_team_matches = [];
  }

  // Gate on matchid, not empty($t_match) — a stray early key (e.g. the old
  // mmr-before-populate bug) must not skip filling the rest of the row.
  if (empty($t_match['matchid'])) {
    $t_match['matchid'] = $match;
    if (empty($matchdata['start_time'])) return true;
    $t_match['version'] = lrg_resolve_patchid($matchdata, $meta);
    $t_match['radiantWin'] = $matchdata['radiant_win'];
    $t_match['duration'] = $matchdata['duration'];
    $t_match['modeID'] = $matchdata['game_mode'];
    $t_match['leagueID'] = $matchdata['leagueid'];
    $t_match['seriesid'] = $matchdata['series_id'] ?? null;
    $t_match['cluster']  = $matchdata['cluster'] ?? null;
    $t_match['seq_num']  = $matchdata['match_seq_num'] ?? $matchdata['sequenceNum'] ?? null;
    if ($fetch_source) $t_match['source'] = $fetch_source;
    $t_match['start_date'] = $matchdata['start_time'];
    $t_match['analysis_status'] = $bad_replay ? 0 : 1;
    $t_match['radiant_opener'] = null; // wait until draft is populated to find out who has the first stage

    // if (isset($matchdata['stomp']))
    //     $t_match['stomp'] = $matchdata['stomp'];
    // else $t_match['stomp'] = $bad_replay ? 0 : $matchdata['loss'];
    // if (isset($matchdata['comeback']))
    //     $t_match['comeback'] = $matchdata['comeback'];
    // else $t_match['comeback'] = $bad_replay ? 0 : $matchdata['throw'];

    if (!$bad_replay && (!empty($matchdata['radiant_gold_adv']) || !empty($matchdata['radiant_nw_adv']))) {
      add_networths($matchdata);
      [ $t_match['stomp'], $t_match['comeback'] ] = find_comebacks($matchdata['radiant_nw_adv'] ?? $matchdata['radiant_gold_adv'], $matchdata['radiant_win']);
    } else {
      $t_match['stomp'] = 0;
      $t_match['comeback'] = 0;
    }

    if (($schema['leagues'] ?? false) && !empty($t_match['leagueID']) && $t_match['leagueID'] > 0) {
      if (!isset($t_leagues[$t_match['leagueID']])) {
        echo "..Fetching league info for {$t_match['leagueID']}..";
        $league_info = fetch_league_info($t_match['leagueID']);
        
        if ($league_info) {
          $t_leagues[$t_match['leagueID']] = [
            "name" => $league_info['name'],
            "url" => $league_info['url'],
            "description" => $league_info['description'],
            "added" => false
          ];
          echo "OK..";
        } else {
          echo "League info not available..";
        }
      }
    }

    if ($lg_settings['main']['teams'] && (isset($matchdata['radiant_team']) || isset($matchdata['dire_team']))) {
      for($i=0; $i<2; $i++) {
        $tag = !$i ? 'dire_team' : 'radiant_team';
        if(!isset($matchdata[$tag])) continue;

        $t_team_matches[] = array(
          "matchid" => $match,
          "teamid"  => $matchdata[$tag]['team_id'],
          "is_radiant" => $i,
        );
        if (!isset($t_teams[$matchdata[$tag]['team_id']])) {
          $t_teams[$matchdata[$tag]['team_id']] = array(
            "name" => $matchdata[$tag]['name'],
            "tag" => $matchdata[$tag]['tag'],
            "added" => false
          );
        }
      }
    }
  }

  // Ranked (lm2) / ::mmr:0:N rule — apply after $t_match is fully populated
  // (OpenDota path above) or loaded from cache/Stratz, so empty($t_match)
  // gating is never tripped by this alone.
  if (isset($match_rules['mmr'][0])) {
    $t_match['mmr'] = (int)$match_rules['mmr'][0];
  } elseif ($prior_match_meta !== null && $prior_match_meta['mmr'] !== null && !isset($t_match['mmr'])) {
    // Re-record without a fresh ::mmr rule — keep the previous match mmr.
    $t_match['mmr'] = (int)$prior_match_meta['mmr'];
    echo("..Cloned mmr ".$t_match['mmr']." from prior record.");
  }

  // replay_salt from OpenDota (or Stratz camelCase) when present; else clone on rewrite.
  if (isset($matchdata['replay_salt']) && $matchdata['replay_salt'] !== '' && $matchdata['replay_salt'] !== null) {
    $t_match['replay_salt'] = (int)$matchdata['replay_salt'];
  } elseif (isset($matchdata['replaySalt']) && $matchdata['replaySalt'] !== '' && $matchdata['replaySalt'] !== null) {
    $t_match['replay_salt'] = (int)$matchdata['replaySalt'];
  } elseif (!isset($t_match['replay_salt']) && $prior_match_meta !== null
      && ($prior_match_meta['replay_salt'] ?? null) !== null) {
    $t_match['replay_salt'] = (int)$prior_match_meta['replay_salt'];
    echo("..Cloned replay_salt ".$t_match['replay_salt']." from prior record.");
  }

  // Cache / Stratz preloaded rows: same playerid clone as the OpenDota path
  // below (by heroid when the fresh row is still anonymous).
  if (!empty($prior_match_meta['by_hero']) && !empty($t_matchlines)) {
    $cloned_pids = 0;
    foreach ($t_matchlines as &$ml) {
      $hid = (int)($ml['heroid'] ?? 0);
      $cur = (int)($ml['playerid'] ?? 0);
      if ($hid > 0 && $cur <= 0 && isset($prior_match_meta['by_hero'][$hid])) {
        $ml['playerid'] = $prior_match_meta['by_hero'][$hid];
        $cloned_pids++;
      }
    }
    unset($ml);
    if (!empty($t_adv_matchlines)) {
      foreach ($t_adv_matchlines as &$aml) {
        $hid = (int)($aml['heroid'] ?? 0);
        $cur = (int)($aml['playerid'] ?? 0);
        if ($hid > 0 && $cur <= 0 && isset($prior_match_meta['by_hero'][$hid])) {
          $aml['playerid'] = $prior_match_meta['by_hero'][$hid];
        }
      }
      unset($aml);
    }
    if ($cloned_pids) {
      echo("..Cloned $cloned_pids playerid(s) from prior record.");
    }
  }

  // teams / players allow/deny lists block 

  if ($lg_settings['main']['teams']) {
    if (!empty($lg_settings['teams_allowlist'])) {
      if (empty($t_team_matches)) {
        echo("..No teams to allow, skipping...\n");
        return true;
      }
      foreach ($t_team_matches as $tm) {
        if (!in_array($tm['teamid'], $lg_settings['teams_allowlist'])) {
          echo("..Team ".$tm['teamid']." is not in allowlist, skipping...\n");
          return true;
        }
      }
    }
    if (!empty($lg_settings['teams_denylist'])) {
      if (!empty($t_team_matches)) {
        echo("..No teams to deny, skipping...\n");
        return true;
      }
      foreach ($t_team_matches as $tm) {
        if (in_array($tm['teamid'], $lg_settings['teams_denylist'])) {
          echo("..Team ".$tm['teamid']." is in denylist, skipping...\n");
          return true;
        }
      }
    } 
  }
  
  if (empty($t_matchlines)) {
    if (!$bad_replay) {
      $teams_players = [[],[]];
      $team_roles = [[],[]];
      $laning_raw = [];
      foreach ($matchdata['players'] as $player) {
        if (!$player['hero_id']) continue;
        if (!isset($player['lane_role']) || !$player['lane_role'] || $player['lane_role'] > 4) $player['lane_role'] = 4;
        $team = $player['isRadiant'] ? 1 : 0;
        $lm = $matchdata['game_mode'] == 23 ? 5 : 10;
        $player['lh_at10'] = count($player['lh_t']) > $lm ? $player['lh_t'][$lm] : $player['lh_t'][count($player['lh_t'])-1];
        if (empty($player['lane_efficiency'])) {
          $player['lane_efficiency'] = $player['lh_at10']/$lm;
        }
        $p = [
          'hid' => $player['hero_id'],
          'gpm' => $player['gold_per_min'],
          'xpm' => $player['xp_per_min'],
          'roaming' => $player['is_roaming'] ?? false,
          'lane' => $player['lane_role'],
          'eff' => $player['lane_efficiency'],
          'lh_at10' => $player['lh_at10'],
        ];
        $teams_players[$team][] = $p;
      }
      
      foreach($teams_players as $i => $tm) {
        // Roles processing by lane buckets
        $lanes = [];
        foreach ($tm as $p) {
          if (!isset($lanes[$p['lane']])) $lanes[$p['lane']] = [];
          $lanes[$p['lane']][] = $p;
        }
        ksort($lanes);
        $laning_raw[$i] = $lanes;

        $assigned_roles = [];
        $unassigned = [];
        
        // cores are processed directly; roaming players are never preferred for a core slot
        foreach ([1, 2, 3] as $lane) {
          if (isset($lanes[$lane]) && !empty($lanes[$lane])) {
            $lane_non_roaming = array_values(array_filter($lanes[$lane], fn($p) => !$p['roaming']));
            $lane_roaming     = array_values(array_filter($lanes[$lane], fn($p) =>  $p['roaming']));

            if (!empty($lane_non_roaming)) {
              usort($lane_non_roaming, function($a, $b) {
                if (abs($b['eff']-$a['eff']) > 0.05) return $b['eff'] <=> $a['eff'];
                return $b['lh_at10'] <=> $a['lh_at10'];
              });
              $core_player = array_shift($lane_non_roaming);
              $assigned_roles[$lane] = $core_player;
              $unassigned = array_merge($unassigned, $lane_non_roaming, $lane_roaming);
            } else {
              // Lane occupied only by roaming players – leave slot empty, dump them to unassigned
              $unassigned = array_merge($unassigned, $lane_roaming);
            }
          }
        }
        
        if (isset($lanes[4])) {
          $unassigned = array_merge($unassigned, $lanes[4]);
        }
        
        // Sort unassigned by farm - lower farm => more likely support
        usort($unassigned, function($a, $b) {
          if ($a['gpm'] != $b['gpm']) return $a['gpm'] <=> $b['gpm'];
          return $a['eff'] <=> $b['eff'];
        });
        
        $supports = [];
        $roaming_supports = [];
        
        foreach ($unassigned as $p) {
          if ($p['roaming']) {
            $roaming_supports[] = $p;
          } else {
            $supports[] = $p;
          }
        }
        
        if (count($unassigned) == 2) {
          if (count($roaming_supports) == 2) {
            usort($roaming_supports, function($a, $b) {
              if ($a['lane'] == 1 && $b['lane'] != 1) return 1;
              if ($b['lane'] == 1 && $a['lane'] != 1) return -1;
              return $a['gpm'] <=> $b['gpm'];
            });
            $assigned_roles[5] = array_shift($roaming_supports);
            $assigned_roles[4] = array_shift($roaming_supports);
          } else if (count($roaming_supports) == 1 && count($supports) == 1) {
            $roamer = $roaming_supports[0];
            $laner = $supports[0];
            
            if ($laner['lane'] == 1) {
              $assigned_roles[5] = $laner;
              $assigned_roles[4] = $roamer;
            } else {
              $assigned_roles[4] = $laner;
              $assigned_roles[5] = $roamer;
            }
          } else {
            usort($unassigned, function($a, $b) {
              $a_safe = ($a['lane'] == 1) ? 0 : 1;
              $b_safe = ($b['lane'] == 1) ? 0 : 1;
              if ($a_safe != $b_safe) return $a_safe <=> $b_safe;
              return $a['gpm'] <=> $b['gpm'];
            });
            $assigned_roles[5] = array_shift($unassigned);
            $assigned_roles[4] = array_shift($unassigned);
          }
        } else {
          // Fill missing core roles first (if any); non-roaming players preferred
          for ($role = 1; $role <= 3; $role++) {
            if (!isset($assigned_roles[$role]) && !empty($unassigned)) {
              usort($unassigned, function($a, $b) {
                if ($a['roaming'] !== $b['roaming']) return $a['roaming'] <=> $b['roaming'];
                return $b['gpm'] <=> $a['gpm'];
              });
              $assigned_roles[$role] = array_shift($unassigned);

              usort($unassigned, function($a, $b) {
                return $a['gpm'] <=> $b['gpm'];
              });
            }
          }
          
          if (!empty($unassigned)) {
            $assigned_roles[5] = array_shift($unassigned);
          }
          if (!empty($unassigned)) {
            $assigned_roles[4] = array_shift($unassigned);
          }
          
          $role_slot = 1;
          while (!empty($unassigned)) {
            if (!isset($assigned_roles[$role_slot])) {
              $assigned_roles[$role_slot] = array_shift($unassigned);
            }
            $role_slot++;
          }
        }

        $team_roles[$i] = [];
        foreach ($assigned_roles as $role => $p) {
          $team_roles[$i][$p['hid']] = $role;
        }
      }

      $tie_factor = 0.075;
      $laning = [];

      foreach([1,2,3] as $lane) {
        $opp_lane = 4-$lane;

        $lane_self = [];
        foreach ($laning_raw[1][$lane] ?? [] as $p) {
          $lane_self[$p['hid']] = $p;
        }
        $max_eff_self = array_reduce($lane_self, function($carry, $item) {
          return max($carry, $item['eff'] ?? 0);
        }, 0);

        $lane_opp = [];
        foreach ($laning_raw[0][$opp_lane] ?? [] as $p) {
          $lane_opp[$p['hid']] = $p;
        }
        $max_eff_opp = array_reduce($lane_opp, function($carry, $item) {
          return max($carry, $item['eff'] ?? 0);
        }, 0);

        $diff = $max_eff_self - $max_eff_opp;
        $lane_state = abs($diff) > $tie_factor ? ( $diff < 0 ? 0 : 2 ) : 1;

        foreach($lane_self as $hid => $v) {
          $laning[$hid] = $lane_state;
        }
        $lane_state = 2-$lane_state;
        foreach($lane_opp as $hid => $v) {
          $laning[$hid] = $lane_state;
        }
      }
      foreach ($team_roles as $i => $roles) {
        foreach ($roles as $hid => $role) {
          if (isset($laning[$hid])) continue;
          
          $opp = array_flip($team_roles[1-$i])[$role] ?? null;
          if ($opp !== null && isset($laning[$opp])) {
            $laning[$hid] = 2-$laning[$opp];
          } else {
            $self_eff = 0;
            foreach ($laning_raw[$i] ?? [] as $plist) {
              foreach ($plist as $p) {
                if ($p['hid'] == $hid && $p['eff'] > $self_eff) $self_eff = $p['eff'];
              }
            }
            $opp_eff = 0;
            foreach ($laning_raw[1-$i] ?? [] as $plist) {
              foreach ($plist as $p) {
                if ($opp !== null && $p['hid'] == $opp && $p['eff'] > $opp_eff) $opp_eff = $p['eff'];
              }
            }
            $diff = $self_eff - $opp_eff;
            $laning[$hid] = abs($diff) > $tie_factor ? ( $diff < 0 ? 0 : 2 ) : 1;
            if ($opp !== null) $laning[$opp] = 2-$laning[$hid];
          }
        }
      }
    }

    $i = sizeof($t_matchlines);
    for ($j=0, $sz=10; $j<$sz; $j++) {
        # for wrong numbers of players in opendota response
        if (!isset($matchdata['players'][$j])) {
          break;
        }

        $t_matchlines[$i]['matchid'] = $match;

        if (!isset($matchdata['players'][$j]['hero_id'])) {
          $sz++;
          continue;
        }

        if (isset($match_players)) {
          $matchdata['players'][$j]['account_id'] = $match_players[$i]['playerID'];
          $matchdata['players'][$j]["name"] = $match_players[$i]['nickname'];
        }
        
        # support for botmatches
        if (isset($matchdata['players'][$j]['account_id']) && $matchdata['players'][$j]['account_id'])
          $t_matchlines[$i]['playerid'] = $matchdata['players'][$j]['account_id'];
        else {
          if (isset($matchdata['radiant_team'])) {
            if($matchdata['players'][$j]['isRadiant'])
                $matchdata['players'][$j]['account_id'] = $matchdata['radiant_team']['team_id'];
            else
                $matchdata['players'][$j]['account_id'] = isset($matchdata['dire_team']) ? $matchdata['dire_team']['team_id'] : 1;
          } else $matchdata['players'][$j]['account_id'] = 1;

          $matchdata['players'][$j]['account_id'] *= (-1)*$matchdata['players'][$j]['hero_id'];
          $t_matchlines[$i]['playerid'] = $matchdata['players'][$j]['account_id'];
        }

        $pid = (int)$matchdata['players'][$j]['account_id'];
        if(!isset($t_players[$pid]) || ($update_names && !isset($updated_names[$pid]))) {
          if ($pid < 0) {
            $t_new_players[$pid] = $meta['heroes'][$matchdata['players'][$j]['hero_id']]['name']." Player";
          } else {
            if (isset($matchdata['players'][$j]["name"]) && $matchdata['players'][$j]["name"] != null) {
              $t_new_players[$pid] = $matchdata['players'][$j]["name"];
            } else if (isset($matchdata['players'][$j]["personaname"])) {
              $t_new_players[$pid] = $matchdata['players'][$j]["personaname"];
            } else
              $t_new_players[$pid] = "Player ".$pid;
          }

        }

        // using fetcher rules
        if (isset($match_rules['player'][ $t_matchlines[$i]['playerid'] ])) {
          $t_matchlines[$i]['playerid'] = (int)$match_rules['player'][ $t_matchlines[$i]['playerid'] ];
          $player_info = $opendota->player($t_matchlines[$i]['playerid']);
          $t_new_players[ $t_matchlines[$i]['playerid'] ] = $player_info['profile']['name'] ?? $player_info['profile']['personaname'] ?? "Player ".$t_matchlines[$i]['playerid'];
        }

        if (isset($match_rules['pslot'][$i])) {
          $t_matchlines[$i]['playerid'] = (int)$match_rules['pslot'][$i];
          $player_info = $opendota->player($t_matchlines[$i]['playerid']);
          $t_new_players[ $t_matchlines[$i]['playerid'] ] = $player_info['profile']['name'] ?? $player_info['profile']['personaname'] ?? "Player ".$t_matchlines[$i]['playerid'];
        }

        // ranked matches (league_monitor_v2): inject known player_id by hero,
        // since there is no existing playerid/slot to key off of like above
        if (isset($match_rules['hero'][ $matchdata['players'][$j]['hero_id'] ])) {
          $t_matchlines[$i]['playerid'] = (int)$match_rules['hero'][ $matchdata['players'][$j]['hero_id'] ];
          $player_info = $opendota->player($t_matchlines[$i]['playerid']);
          $t_new_players[ $t_matchlines[$i]['playerid'] ] = $player_info['profile']['name'] ?? $player_info['profile']['personaname'] ?? "Player ".$t_matchlines[$i]['playerid'];
        }

        // Re-record: if still anonymous and a prior DB row had a real
        // playerid for this hero, keep it (rules above still win when set).
        $hid_for_clone = (int)$matchdata['players'][$j]['hero_id'];
        if (!empty($prior_match_meta['by_hero'][$hid_for_clone])
            && (int)($t_matchlines[$i]['playerid'] ?? 0) <= 0) {
          $t_matchlines[$i]['playerid'] = (int)$prior_match_meta['by_hero'][$hid_for_clone];
          $matchdata['players'][$j]['account_id'] = $t_matchlines[$i]['playerid'];
          $pid = $t_matchlines[$i]['playerid'];
          if (!isset($t_players[$pid]) && !isset($t_new_players[$pid])) {
            $player_info = $opendota->player($pid);
            $t_new_players[$pid] = $player_info['profile']['name'] ?? $player_info['profile']['personaname'] ?? "Player ".$pid;
          }
        }

        $player_tags[ "npc_dota_hero_".($meta['heroes'][$matchdata['players'][$j]['hero_id']]['tag'] ?? "none") ] = $t_matchlines[$i]['playerid'];

        $t_matchlines[$i]['heroid'] = $matchdata['players'][$j]['hero_id'];
        $t_matchlines[$i]['variant'] = $matchdata['players'][$j]['hero_variant'] ?? $matchdata['players'][$j]['variant'] ?? null;
        $t_matchlines[$i]['isRadiant'] = $matchdata['players'][$j]['isRadiant'];
        $t_matchlines[$i]['player_slot'] = lrg_player_slot_from_row($matchdata['players'][$j], (int)$j);
        $t_matchlines[$i]['level'] = $matchdata['players'][$j]['level'];
        $t_matchlines[$i]['kills'] = $matchdata['players'][$j]['kills'];
        $t_matchlines[$i]['deaths'] = $matchdata['players'][$j]['deaths'];
        $t_matchlines[$i]['assists'] = $matchdata['players'][$j]['assists'];
        $t_matchlines[$i]['networth'] = $matchdata['players'][$j]['net_worth'] ?? $matchdata['players'][$j]['total_gold'];
        $t_matchlines[$i]['gpm'] = $matchdata['players'][$j]['gold_per_min'];
        $t_matchlines[$i]['xpm'] = $matchdata['players'][$j]['xp_per_min'];
        $t_matchlines[$i]['heal'] = $matchdata['players'][$j]['hero_healing'] ?? 0;
        $t_matchlines[$i]['heroDamage'] = $matchdata['players'][$j]['hero_damage'] ?? 0;
        $t_matchlines[$i]['towerDamage'] = $matchdata['players'][$j]['tower_damage'] ?? 0;
        $t_matchlines[$i]['lastHits'] = $matchdata['players'][$j]['last_hits'];
        $t_matchlines[$i]['denies'] = $matchdata['players'][$j]['denies'];
        $t_matchlines[$i]['seasonRank'] = $matchdata['players'][$j]['rank_tier'] ?? null;

        $t_adv_matchlines[$i]['matchid'] = $match;
        // Use the (possibly remapped/cloned) matchlines playerid, not the
        // raw OpenDota account_id — remaps must stay consistent across tables.
        $t_adv_matchlines[$i]['playerid'] = $t_matchlines[$i]['playerid'];
        $t_adv_matchlines[$i]['heroid'] = $matchdata['players'][$j]['hero_id'];

        if (!$bad_replay) {
          if (empty($matchdata['players'][$j]['lh_t'])) $matchdata['players'][$j]['lh_t'] = [0];

          $lm = $matchdata['game_mode'] == 23 ? 5 : 10;
          $t_adv_matchlines[$i]['lh_at10'] = $matchdata['players'][$j]['lh_t'][$lm] ?? end($matchdata['players'][$j]['lh_t']);
          if (!isset($matchdata['players'][$j]['lane_role']) || $matchdata['players'][$j]['lane_role'] == 5 || !$matchdata['players'][$j]['lane_role'])
              $matchdata['players'][$j]['lane_role'] = 4; # we don't care about different jungles
          //if ($matchdata['players'][$j]['is_roaming'])
          //    $matchdata['players'][$j]['lane_role'] = 5;
          $t_adv_matchlines[$i]['lane'] = $matchdata['players'][$j]['lane_role'];
        }

        # trying to decide, is it a core
        $support_indicators = 0;
        //if ($matchdata['players'][$j]['lane_role'] == 4) $support_indicators+=2;
        if (!$bad_replay) {
          if ($matchdata['players'][$j]['lh_t'][5] <= 6) $support_indicators++;
          if ($matchdata['players'][$j]['lh_t'][3] <= 2) $support_indicators++;

          if ($matchdata['players'][$j]['obs_placed'] > 0) $support_indicators++;
          if ($matchdata['players'][$j]['obs_placed'] > 3) $support_indicators++;
          if ($matchdata['players'][$j]['obs_placed'] > 8) $support_indicators++;
          if ($matchdata['players'][$j]['obs_placed'] > 12) $support_indicators++;
          if ($matchdata['players'][$j]['sen_placed'] > 6) $support_indicators++;

          if (empty($matchdata['players'][$j]['lane_efficiency'])) {
            $matchdata['players'][$j]['lane_efficiency'] = $t_adv_matchlines[$i]['lh_at10']/($matchdata['game_mode'] == 23 ? 21 : 42);
          }

          if ($matchdata['players'][$j]['lane_efficiency'] < 0.55 && $matchdata['players'][$j]['win']) $support_indicators++;
          if ($matchdata['players'][$j]['lane_efficiency'] < 0.50) $support_indicators++;
          if ($matchdata['players'][$j]['lane_efficiency'] < 0.35) $support_indicators++;
          
          if ($matchdata['players'][$j]['lane_role'] == 4) $support_indicators+=2;
          if (!empty($matchdata['players'][$j]['is_roaming'])) {
            if ($matchdata['players'][$j]['lane_efficiency'] < 0.40) {
              $support_indicators+=4;
            } else {
              $support_indicators+=2;
            }
          }
        }

        if ($matchdata['players'][$j]['gold_per_min'] < 420 && $matchdata['players'][$j]['win']) $support_indicators++;
        if ($matchdata['players'][$j]['gold_per_min'] < 355) $support_indicators++;
        if ($matchdata['players'][$j]['gold_per_min'] < 290) $support_indicators++;

        if ($matchdata['players'][$j]['hero_damage']*60/$matchdata['duration'] < 375 && $matchdata['players'][$j]['win']) $support_indicators++;
        if ($matchdata['players'][$j]['hero_damage']*60/$matchdata['duration'] < 275 && !$matchdata['players'][$j]['win']) $support_indicators++;

        if ($matchdata['players'][$j]['last_hits']*60/$matchdata['duration'] < 2.5) $support_indicators++;

        # TODO compare to teammates on the same lane/role
        // if (!$bad_replay && $support_indicators > 4) $t_adv_matchlines[$i]['isCore'] = 0;
        // else if ($bad_replay && $support_indicators > 2) $t_adv_matchlines[$i]['isCore'] = 0;
        // else $t_adv_matchlines[$i]['isCore'] = 1;

        if (!$bad_replay) {
          $t_adv_matchlines[$i]['role'] = $team_roles[ $matchdata['players'][$j]['isRadiant'] ? 1 : 0 ][ $matchdata['players'][$j]['hero_id'] ] ?? null;
        }

        if (!$bad_replay && $t_adv_matchlines[$i]['role'] > 3) $t_adv_matchlines[$i]['isCore'] = 0;
        else if ($bad_replay && $support_indicators > 2) $t_adv_matchlines[$i]['isCore'] = 0;
        else $t_adv_matchlines[$i]['isCore'] = 1;

        if (!$bad_replay) {
          if ($t_adv_matchlines[$i]['isCore'] && !empty($matchdata['players'][$j]['is_roaming'])) {
          } else if (!$t_adv_matchlines[$i]['isCore'] && !empty($matchdata['players'][$j]['is_roaming'])) {
            if ($matchdata['players'][$j]['lane_role'] == 4 || $matchdata['players'][$j]['lane_role'] > 3) {
              $t_adv_matchlines[$i]['lane'] = 4;
            }
          }
        } else {
          # We can't determine hero's lane, so we're going to set it as the most popular value for that hero
          # if it's core. Supports are going to be roaming.
          if ($t_adv_matchlines[$i]['isCore']) {
            #$t_adv_matchlines[$i]['heroid']
            $sql = "SELECT a.lane, COUNT(DISTINCT matchid) mc FROM".
                    "(select * from `adv_matchlines` WHERE heroid=".$t_adv_matchlines[$i]['heroid']." limit 35) a ".
                    "GROUP BY a.lane ORDER BY mc DESC";

            if ($conn->multi_query($sql) !== TRUE) die("[F] Unexpected problems when requesting database.\n".$conn->error."\n");

            $query_res = $conn->store_result();

            $row = $query_res->fetch_row();
            if (!empty($row)) {
              $t_adv_matchlines[$i]['lane'] = $row[0];
              if($row[0] == 5 || $row[0] == 4)
                $t_adv_matchlines[$i]['isCore'] = 0;
            } else {
              $t_adv_matchlines[$i]['lane'] = 0;
              $t_adv_matchlines[$i]['isCore'] = 0;
            }

            $query_res->free_result();
            # It's not ideal, but it works for now.
          } else {
            $t_adv_matchlines[$i]['lane'] = 4;
          }
        }

        if (!$bad_replay) {
          // $t_adv_matchlines[$i]['role'] = $team_roles[ $matchdata['players'][$j]['isRadiant'] ? 1 : 0 ][ $matchdata['players'][$j]['hero_id'] ];
          $t_adv_matchlines[$i]['lane_won'] = $laning[ $matchdata['players'][$j]['hero_id'] ];
          $t_adv_matchlines[$i]['efficiency_at10'] = $matchdata['players'][$j]['lane_efficiency'];
          $t_adv_matchlines[$i]['wards'] = $matchdata['players'][$j]['obs_placed'];
          $t_adv_matchlines[$i]['sentries'] = $matchdata['players'][$j]['sen_placed'];
          $t_adv_matchlines[$i]['couriers_killed'] = $matchdata['players'][$j]['courier_kills'];
          $t_adv_matchlines[$i]['roshans_killed'] = $matchdata['players'][$j]['roshan_kills'];
          $torm = 0;
          foreach (($matchdata['players'][$j]['killed'] ?? []) as $kname => $kcnt) {
            if (stripos((string)$kname, 'miniboss') !== false) $torm += (int)$kcnt;
          }
          $t_adv_matchlines[$i]['tormentors_killed'] = $torm;
          $t_adv_matchlines[$i]['wards_destroyed'] = $matchdata['players'][$j]['observer_kills'];
          if (count($matchdata['players'][$j]['multi_kills']) == 0) $t_adv_matchlines[$i]['multi_kill'] = 0;
          else {
              $tmp = array_keys($matchdata['players'][$j]['multi_kills']);
              $t_adv_matchlines[$i]['multi_kill'] = end($tmp);
              unset($tmp);
          }
          if (count($matchdata['players'][$j]['kill_streaks']) == 0) $t_adv_matchlines[$i]['streak'] = 0;
          else {
              $tmp = array_keys($matchdata['players'][$j]['kill_streaks']);
              $t_adv_matchlines[$i]['streak'] = end($tmp);
              unset($tmp);
          }
          $t_adv_matchlines[$i]['stacks'] = $matchdata['players'][$j]['camps_stacked'];
          $t_adv_matchlines[$i]['time_dead'] = $matchdata['players'][$j]['life_state_dead'] ?? 0;
          $t_adv_matchlines[$i]['buybacks'] = $matchdata['players'][$j]['buyback_count'];
          $t_adv_matchlines[$i]['pings'] = isset($matchdata['players'][$j]['pings']) ? $matchdata['players'][$j]['pings'] : 0;
          $t_adv_matchlines[$i]['stuns'] = $matchdata['players'][$j]['stuns'];
          $t_adv_matchlines[$i]['teamfight_part'] = $matchdata['players'][$j]['teamfight_participation'];
          if (!$t_adv_matchlines[$i]['teamfight_part']) {
            $team_score = 0; $n = $i < 5 ? 5 : 10;
            for ($k=0; $k < $n; $k++) $team_score += ($matchdata['players'][$k] ?? [])['kills'] ?? 0;
            if ($team_score) {
              $t_adv_matchlines[$i]['teamfight_part'] = $matchdata['players'][$j]['kills']/$team_score;
            } else {
              $t_adv_matchlines[$i]['teamfight_part'] = 0;
            }
          }
          $t_adv_matchlines[$i]['damage_taken'] = 0;
          foreach(($matchdata['players'][$j]['damage_inflictor_received'] ?? []) as $key => $instance) {
            $t_adv_matchlines[$i]['damage_taken'] += $instance;
          }
          $t_adv_matchlines[$i]['gold_t'] = lrg_timeseries_json($matchdata['players'][$j]['gold_t'] ?? null);
          $t_adv_matchlines[$i]['xp_t'] = lrg_timeseries_json($matchdata['players'][$j]['xp_t'] ?? null);
          $t_adv_matchlines[$i]['nw_t'] = lrg_timeseries_json($matchdata['players'][$j]['nw_t'] ?? $matchdata['players'][$j]['gold_t'] ?? null);
          $t_adv_matchlines[$i]['lh_t'] = lrg_timeseries_json($matchdata['players'][$j]['lh_t'] ?? null);
          $t_adv_matchlines[$i]['damage_breakdown'] = lrg_extract_damage_breakdown($matchdata['players'][$j]);
        }
        $i++;
    }
  }

  $ranks = [];
  foreach ($t_matchlines as $ml) {
    $r = $ml['seasonRank'] ?? null;
    if ($r === null || $r === '' || (int)$r === 0) continue;
    $ranks[] = (int)$r;
  }
  
  if ($ranks) {
    $avg = array_sum($ranks) / count($ranks);
    $best = $ranks[0];
    $best_d = abs($best - $avg);
    foreach ($ranks as $r) {
      $d = abs($r - $avg);
      if ($d < $best_d) {
        $best = $r;
        $best_d = $d;
      }
    }
    $t_match['avg_rank'] = $best;
  }

  $game_mode_now = (int)($t_match['modeID'] ?? $matchdata['game_mode'] ?? $matchdata['matches']['modeID'] ?? 0);
  if ($game_mode_now === 1 && !empty($schema['matches_draft_donors']) && !empty($t_matchlines)
      && !lrg_draft_has_real_order($t_draft ?? [])) {
    $donor = lrg_draft_find_donor_for_lineup($conn, lrg_draft_lineup_from_matchlines($t_matchlines), (int)$match);
    if ($donor) {
      $lineup = lrg_draft_lineup_from_matchlines($t_matchlines);
      $aligned = lrg_draft_align_picks_to_lineup($donor['draft'], $lineup);
      $t_draft = [];
      foreach ($aligned as $i => $d) {
        $d['matchid'] = $match;
        $d['order'] = $d['order'] ?? $i;
        $t_draft[] = $d;
      }
      if (!empty($donor['modeID'])) {
        $t_match['modeID'] = (int)$donor['modeID'];
        $matchdata['game_mode'] = (int)$donor['modeID'];
      }
      if (($t_match['radiant_opener'] ?? null) === null && !empty($t_draft)) {
        $t_match['radiant_opener'] = $t_draft[0]['is_radiant'];
      }
      lrg_draft_mark_donated($conn, (int)$donor['matchid'], (int)$match);
      echo("..Received draft from donor ".$donor['matchid'].".");
    }
  }

  if (empty($t_draft)) {
    $i = 0;

    # OpenDota doesn't have information about draft for Ranked All Pick
    # Game Mode IDs:
    # 2  = Captain's Mode
    # 9  = Reverse Captain's Mode
    # 16 = Captain's Draft
    # 18 = Ability Draft (no draft phase — fallback in final else)
    #
    # versions:
    # <= 20 = before 7.07
    # > 20 = after 7.07
    # TODO Draft information from Stratz for ranked all pick (22)

    if (empty($matchdata['game_mode'])) {
      $matchdata['game_mode'] = $matchdata['mode'] ?? $matchdata['matches']['modeID'] ?? ($t_match['modeID'] ?? 1);
    }
    $game_mode = (int)$matchdata['game_mode'];

    $draft_source = !empty($matchdata['picks_bans']) ? $matchdata['picks_bans'] : ($matchdata['draft_timings'] ?? []);

    if (($game_mode == 2 || $game_mode == 8) && !empty($draft_source)) {
        $drafts = $draft_source;
        $stage = 0;
        $last_stage_pick = null;
        uasort($draft_source, function($a, $b) {
          if ($a == $b) {
            $pick_a = $a['is_pick'] ?? $a['pick'];
            $pick_b = $b['is_pick'] ?? $b['pick'];
            if (!$pick_a && $pick_b) return -1;
            else if ($pick_a && !$pick_b) return 1;
            return 0;
          }
          return ($a['order'] < $b['order']) ? -1 : 1;
        });

        foreach ($drafts as $draft_instance) {
            if (!isset($draft_instance['hero_id']) || !$draft_instance['hero_id'])
              continue;
            
            $pick = $draft_instance['is_pick'] ?? $draft_instance['pick'];

            if (isset($draft_instance['team'])) {
              $team = $draft_instance['team'];
            } else if (isset($draft_instance['player_slot'])) {
              $team = $draft_instance['player_slot'] >= 5;
            } else {
              $team = $draft_instance['active_team']-2;
            }

            // if it's the first draft stage or  a switch from bans to picks was made
            if ($last_stage_pick !== $pick && !$pick) {
              $stage++;
            }

            $draft_stage = $stage;
            
            $last_stage_pick = $pick;

            $t_draft[$i]['matchid'] = $match;
            $t_draft[$i]['is_radiant'] = $team ? 0 : 1;
            $t_draft[$i]['is_pick'] = $pick;
            $t_draft[$i]['hero_id'] = $draft_instance['hero_id'];
            $t_draft[$i]['stage'] = $draft_stage;
            $t_draft[$i]['order'] = $i;

            $i++;
        }

        if ($t_match['radiant_opener'] === null) {
          $t_match['radiant_opener'] = $t_draft[0]['is_radiant'];
        }
    } else if ($game_mode == 16) {
        $drafts = $draft_source;
        foreach ($drafts as $draft_instance) {
            if (!isset($draft_instance['hero_id']) || !$draft_instance['hero_id'])
              continue;

            if (isset($draft_instance['team'])) {
              $team = $draft_instance['team'];
            } else if (isset($draft_instance['player_slot'])) {
              $team = $draft_instance['player_slot'] >= 5;
            } else {
              $team = $draft_instance['active_team']-2;
            }

            $pick = $draft_instance['is_pick'] ?? $draft_instance['pick'];
        
            $t_draft[$i]['matchid'] = $match;
            $t_draft[$i]['is_radiant'] = $team ? 0 : 1;
            $t_draft[$i]['is_pick'] = $pick;
            $t_draft[$i]['hero_id'] = $draft_instance['hero_id'];

            if (!isset($t_match['radiant_opener']) && $pick) {
              $t_match['radiant_opener'] = (int)$t_draft[$i]['is_radiant'];
            }

            if ($pick) {
                if ($draft_instance['order'] < 10) $t_draft[$i]['stage'] = 1;
                else if ($draft_instance['order'] < 14) $t_draft[$i]['stage'] = 2;
                else $t_draft[$i]['stage'] = 3;
            } else {
                $t_draft[$i]['stage'] = 1;
            }
            $t_draft[$i]['order'] = $i;
            $i++;
        }

        if ($t_match['radiant_opener'] === null) {
          $t_match['radiant_opener'] = $t_draft[0]['is_radiant'];
        }
    } else if (!empty($matchdata['picks_bans_stratz']) && ($game_mode == 22 || $game_mode == 3)) {
      foreach ($matchdata['picks_bans_stratz'] as $draft_instance) {
        // I'm skipping opendota picks_bans information since it lacks information on
        // who nominated hero to ban and is missing pick order info
        // altho I guess I should reconsider adding it later
        if (!isset($draft_instance['isRadiant'])) continue;
        if (!$draft_instance['isPick']) {
          if(!$draft_instance['wasBannedSuccessfully']) continue;
          $t_draft[$i]['matchid'] = $match;
          $t_draft[$i]['is_radiant'] = $draft_instance['isRadiant'];
          $t_draft[$i]['is_pick'] = 0;
          $t_draft[$i]['hero_id'] = $draft_instance['bannedHeroId'];
          $t_draft[$i]['stage'] = 1;
        } else {
          $t_draft[$i]['matchid'] = $match;
          $t_draft[$i]['is_radiant'] = $draft_instance['isRadiant'];
          $t_draft[$i]['is_pick'] = 1;
          $t_draft[$i]['hero_id'] = $draft_instance['heroId'];
          if ($draft_instance['order'] < 4) $t_draft[$i]['stage'] = 1;
          else if ($draft_instance['order'] < 8) $t_draft[$i]['stage'] = 2;
          else $t_draft[$i]['stage'] = 3;
        }
        $t_draft[$i]['order'] = $i;
        $i++;
      }
    } else if ($game_mode == 22 || $game_mode == 3) {
      $active_heroes = [];
      foreach ($t_matchlines as $ml) {
        if ($ml['matchid'] == $match) {
          $active_heroes[] = $ml['heroid'];
        }
      }

      foreach ($matchdata['picks_bans'] as $draft_instance) {
        $is_radiant = $draft_instance['team'] == 0 ? 1 : 0;
        $is_pick = $draft_instance['is_pick'] ?? $draft_instance['pick'];
        $hero_id = $draft_instance['hero_id'] ?? $draft_instance['heroId'];
        $order = $is_pick ? $draft_instance['order'] : 0;

        // assigning ban stage to pick collisions
        // thought about skipping them, but where's the fun in that?
        // is_pick = 0 and order > 0 => pick collision
        if ($is_pick && !in_array($hero_id, $active_heroes)) {
          $is_pick = 0;
        }

        $stage = $order < 4 ? 1 : ($order < 8 ? 2 : 3);
        
        $t_draft[$i]['matchid'] = $match;
        $t_draft[$i]['is_radiant'] = $is_radiant;
        $t_draft[$i]['is_pick'] = $is_pick;
        $t_draft[$i]['hero_id'] = $hero_id;
        $t_draft[$i]['stage'] = $stage;
        $t_draft[$i]['order'] = $order;
        $i++;
      }
    } else if (!empty($draft_source)) {
      $drafts = $draft_source;
      $stage = 0;
      $last_stage_pick = null;
      
      foreach ($drafts as $draft_instance) {
        if (!isset($draft_instance['hero_id']) || !$draft_instance['hero_id']) {
          continue;
        }

        $pick = $draft_instance['is_pick'] ?? $draft_instance['pick'];

        if (isset($draft_instance['team'])) {
          $team = $draft_instance['team'];
        } else if (isset($draft_instance['player_slot'])) {
          $team = $draft_instance['player_slot'] >= 5;
        } else {
          $team = $draft_instance['active_team'] - 2;
        }

        if ($last_stage_pick !== $pick && !$pick) {
          $stage++;
        }

        $last_stage_pick = $pick;

        $t_draft[$i]['matchid'] = $match;
        $t_draft[$i]['is_radiant'] = $team ? 0 : 1;
        $t_draft[$i]['is_pick'] = $pick;
        $t_draft[$i]['hero_id'] = $draft_instance['hero_id'];
        $t_draft[$i]['stage'] = $stage;
        $t_draft[$i]['order'] = $i;
        $i++;
      }

      if ($t_match['radiant_opener'] === null && !empty($t_draft)) {
        $t_match['radiant_opener'] = $t_draft[0]['is_radiant'];
      }
    } else {
      foreach ($t_matchlines as $ml) {
        if (($ml['matchid'] ?? null) != $match || empty($ml['heroid'])) {
          continue;
        }
        $t_draft[$i]['matchid'] = $match;
        $t_draft[$i]['is_radiant'] = !empty($ml['isRadiant']) ? 1 : 0;
        $t_draft[$i]['is_pick'] = 1;
        $t_draft[$i]['hero_id'] = (int)$ml['heroid'];
        $t_draft[$i]['stage'] = 1;
        $t_draft[$i]['order'] = 0;
        $i++;
      }
      if ($t_match['radiant_opener'] === null && !empty($t_draft)) {
        $t_match['radiant_opener'] = $t_draft[0]['is_radiant'];
      }
    }
  }

  if (empty($t_items)) {
    $t_items = [];
    $meta['items'];
    $meta['item_categories'];

    if (!$bad_replay && !isset($matchdata['items'])) {
      $i = 0;
      for ($j=0, $sz=10; $j<$sz; $j++) {
        if (!isset($matchdata['players'][$j])) {
          break;
        }
        if (!isset($matchdata['players'][$j]['hero_id'])) {
          $sz++;
          continue;
        }
        $travel_boots_state = 0;
        $plog = [];

        foreach ($matchdata['players'][$j]['purchase_log'] as $e) {
          if ($matchdata['duration'] - $e['time'] < 60 || empty($e['time'])) continue;

          $r = [
            'matchid' => $match,
            'playerid' => $matchdata['players'][$j]['account_id'] ?? $t_matchlines[$i]['playerid'],
            'hero_id' => $matchdata['players'][$j]['hero_id'] ?? $t_matchlines[$i]['heroid']
          ];

          $item_id = 0;
          foreach ($meta['items'] as $id => $item_tag) {
            if ($item_tag == $e['key']) {
              $item_id = $id;
              break;
            }
          }
          if (!$item_id) continue;

          // boots of travel workaround
          if ($item_id == 47 && $travel_boots_state == 0) { $item_id = 48; $travel_boots_state++; }
          if ($item_id == 48 && $travel_boots_state == 0) continue;
          if ($item_id == 219 && $travel_boots_state == 1) { $item_id = 220; $travel_boots_state++; }
          if ($item_id == 220 && $travel_boots_state == 1) continue;

          $category = null;

          foreach($meta['item_categories'] as $category_name => $items) {
            if (in_array($item_id, $items)) {
              $category = $category_name;
              break;
            }
          }

          $plog[$item_id] = $e['time'];

          // should I disable consumables?
          if (in_array($category, ['support', 'consumables', 'parts', 'recipes', 'event']) ) { //&& $e['time'] > 0) {
            continue;
          }

          $r['item_id'] = $item_id;
          $r['category_id'] = array_search($category, array_keys($meta['item_categories']));
          $r['time'] = $e['time'];

          $t_items[] = $r;
        }

        $last_neutral_item = null;
        $last_neutral_enchantment = null;
        foreach (($matchdata['players'][$j]['neutral_item_history'] ?? []) as $i => $e) {
          $new_items = [];
          $enchantments = [];

          if (!empty($e['item_neutral']) && $e['item_neutral'] != $last_neutral_item) {
            $last_neutral_item = $e['item_neutral'];

            $new_items[] = $e['item_neutral'];
          }

          // if ($e['item_neutral_enhancement'] != $last_neutral_enchantment) {
          //   $last_neutral_enchantment = $e['item_neutral_enhancement'];

          //   $new_items[] = $e['item_neutral_enhancement'];
          // }



          foreach($new_items as $item) {
            $item_id = 0;
            foreach ($meta['items'] as $id => $item_tag) {
              if ($item_tag == $item) {
                $item_id = $id;
                break;
              }
            }
            if (!$item_id) continue;
            
            foreach($meta['item_categories'] as $category_name => $items) {
              if (in_array($item_id, $items)) {
                $category = $category_name;
                break;
              }
            }

            $t_items[] = [
              'matchid' => $match,
              'playerid' => $matchdata['players'][$j]['account_id'] ?? $t_matchlines[$i]['playerid'],
              'hero_id' => $matchdata['players'][$j]['hero_id'] ?? $t_matchlines[$i]['heroid'],
              'item_id' => $item_id,
              'time' => $e['time'],
              'category_id' => array_search($category, array_keys($meta['item_categories'])),
            ];
          }

          $item_id = 0;
          if (!empty($e['item_neutral_enhancement'])) {
            foreach ($meta['items'] as $id => $item_tag) {
              if ($item_tag == $e['item_neutral_enhancement']) {
                $item_id = $id;
                break;
              }
            }
          }
          if (!$item_id) continue;

          $t_items[] = [
            'matchid' => $match,
            'playerid' => $matchdata['players'][$j]['account_id'] ?? $t_matchlines[$i]['playerid'],
            'hero_id' => $matchdata['players'][$j]['hero_id'] ?? $t_matchlines[$i]['heroid'],
            'item_id' => $item_id,
            'time' => $e['time'],
            // enhancement tier is deduced from craft time, not history index:
            // one enhancement may belong to several tiers, and players may skip crafts
            'category_id' => array_search('enhancement_tier_'.neutral_item_tier($e['time'], $t_match['version'] ?? 0), array_keys($meta['item_categories'])),
          ];
        }

        // missing items workaround
        for ($k=0; $k<6; $k++) {
          if (!empty($matchdata['players'][$j]['item_'.$k]) && !isset($plog[ $matchdata['players'][$j]['item_'.$k] ])) {
            $iid = $matchdata['players'][$j]['item_'.$k];

            if ($iid == 725) $iid = 609;
            if ($iid == 727) $iid = 271;

            $cost = $meta['items_full'][ $iid ]['cost'];
            if (!$cost || in_array($iid, $meta['item_categories']['droppable'])) continue;

            foreach($meta['item_categories'] as $category_name => $items) {
              if (in_array($iid, $items)) {
                $category = $category_name;
                break;
              }
            }
  
            if (in_array($category, ['support', 'consumables', 'parts', 'recipes', 'event']) ) {
              continue;
            }

            asort($plog);

            $nw_last = 0;
            $time_last = 0;
            $tm = 0;
            foreach ($plog as $iid_p => $time) {
              $min_closest = $time < 0 ? 0 : ceil( $time/60 );
              $nw_new = $matchdata['players'][$j]['gold_t'][ $min_closest ] ?? end($matchdata['players'][$j]['gold_t']);
              $diff = ($nw_new - $nw_last)*0.75;

              $cost_self = $meta['items_full'][ $iid_p ]['cost'];

              if ($diff >= $cost_self+$cost) {
                $tm = round(60*($time_last + ($min_closest-$time_last)*($cost/$diff)));
                break;
              }

              $time_last = $min_closest;
              $nw_last = $nw_new;
            }
            
            if (!$tm) $tm = $matchdata['duration'];

            $t_items[] = [
              'matchid' => $match,
              'playerid' => $matchdata['players'][$j]['account_id'] ?? $t_matchlines[$i]['playerid'],
              'hero_id' => $matchdata['players'][$j]['hero_id'] ?? $t_matchlines[$i]['heroid'],
              'item_id' => $iid,
              'time' => $tm,
              'category_id' => array_search($category, array_keys($meta['item_categories'])),
            ];
          }
        }

        $i++;
      }
    }
  }

  if (empty($t_runes) && !$bad_replay && !empty($matchdata['players'])) {
    $t_runes = lrg_extract_runes((int)$match, $matchdata);
  }
  if (empty($t_objectives) && !$bad_replay && (!empty($matchdata['objectives']) || !empty($matchdata['players'][0]['runes_log']))) {
    $t_objectives = lrg_extract_objectives((int)$match, $matchdata);
  }
  if (empty($t_chat_report)) {
    $chat_src = is_array($matchdata) ? $matchdata : [];
    if (empty($chat_src['chat']) && !empty($od_chat)) $chat_src['chat'] = $od_chat;
    if (empty($chat_src['chat']) && is_array($matchdata_od) && !empty($matchdata_od['chat'])) {
      $chat_src['chat'] = $matchdata_od['chat'];
    }
    if (empty($chat_src['players']) && is_array($matchdata_od) && !empty($matchdata_od['players'])) {
      $chat_src['players'] = $matchdata_od['players'];
    }
    $t_chat_report = lrg_extract_chat_report((int)$match, $chat_src, $t_matchlines ?? []);
  }
  if (!empty($t_adv_matchlines)) {
    $od_players = [];
    foreach ([$matchdata['players'] ?? null, is_array($matchdata_od) ? ($matchdata_od['players'] ?? null) : null] as $plist) {
      if (!is_array($plist)) continue;
      foreach ($plist as $pl) {
        if (!is_array($pl)) continue;
        if (empty($pl['damage_inflictor']) && empty($pl['damage_inflictor_received']) && empty($pl['damage_breakdown'])) continue;
        $od_players[] = $pl;
      }
    }
    if ($od_players) {
      foreach ($t_adv_matchlines as &$aml) {
        if (!empty($aml['damage_breakdown'])) continue;
        foreach ($od_players as $pl) {
          $pid = $pl['account_id'] ?? $pl['playerid'] ?? $pl['playerID'] ?? null;
          $hid = $pl['hero_id'] ?? $pl['heroid'] ?? null;
          if (($pid !== null && (int)$pid === (int)($aml['playerid'] ?? 0))
              || ($hid !== null && (int)$hid === (int)($aml['heroid'] ?? 0))) {
            $bd = lrg_extract_damage_breakdown($pl);
            if ($bd) $aml['damage_breakdown'] = $bd;
            break;
          }
        }
      }
      unset($aml);
    }
  }
  if ((empty($t_matches_ext) || (empty($t_matches_ext['nw_t']) && empty($t_matches_ext['gold_t']))) && is_array($matchdata ?? null)) {
    if (!empty($matchdata['matches_ext']) && is_array($matchdata['matches_ext'])) {
      $t_matches_ext = $matchdata['matches_ext'];
      $t_matches_ext['matchid'] = (int)$match;
    } else {
      $t_matches_ext = lrg_extract_matches_ext((int)$match, $matchdata);
    }
  }
  if (empty($t_starting_items) && !$bad_replay && !isset($matchdata['adv_matchlines'])) {
    $t_starting_items = [];
    
    $items_flip = array_flip($meta['items']);
    foreach ($matchdata['players'] as $player) {
      if (empty($player['purchase_log'])) continue;

      $sti = [];
      foreach ($player['purchase_log'] as $item) {
        if ($item['time'] > 0) {
          break;
        }
        if (!isset($items_flip[$item['key']])) {
          continue;
        }
        $sti[] = $items_flip[$item['key']];
      }

      $consumables = [
        'all' => [],
        '5m' => [],
        '10m' => [],
      ];

      foreach ($player['purchase_log'] as $item) {
        // FIXME:
        if ($item['key'] == "helm_of_the_dominator_2") {
          $item['key'] = "helm_of_the_overlord";
        }
        if (!isset($items_flip[$item['key']])) {
          continue;
        }
        $iid = $items_flip[$item['key']];
        if (!in_array($iid, $meta['item_categories']['consumables'])) {
          continue;
        }
        
        if (!isset($consumables['all'][ $iid ])) {
          $consumables['all'][ $iid ] = 0;
        }
        $consumables['all'][ $iid ]++;

        if ($item['time'] < 600) {
          if (!isset($consumables['10m'][ $iid ])) {
            $consumables['10m'][ $iid ] = 0;
          }
          $consumables['10m'][ $iid ]++;
        }

        if ($item['time'] < 300) {
          if (!isset($consumables['5m'][ $iid ])) {
            $consumables['5m'][ $iid ] = 0;
          }
          $consumables['5m'][ $iid ]++;
        }
      }

      sort($sti);
      $t_starting_items[] = [
        'matchid' => $match,
        'playerid' => $player['account_id'],
        'hero_id' => $player['hero_id'],
        'starting_items' => addslashes(\json_encode($sti)),
        'consumables' => addslashes(\json_encode($consumables)),
      ];
    }
  }
  if (empty($t_skill_builds) && !$bad_replay && !isset($matchdata['adv_matchlines'])) {
    // ability_upgrades_arr
    $t_skill_builds = [];
    foreach ($matchdata['players'] as $player) {
      if (empty($player['ability_upgrades_arr'])) {
        if (empty($player['ability_level_times'])) {
          continue;
        }
        
        $player['ability_upgrades_arr'] = [];
        foreach ($player['ability_level_times'] as $time => $ability_tag_orig) {
          if (isset($meta['spells_linked'][$ability_tag_orig])) {
            $ability_tag = $meta['spells_linked'][$ability_tag_orig];
          } else {
            $ability_tag = $ability_tag_orig;
          }
          if ($t_match['modeID'] != 18 && $player['hero_id'] == 86) {
            foreach ($matchdata['players'] as $pl) {
              if (in_array($ability_tag, $pl['ability_level_times']) || in_array($ability_tag_orig, $pl['ability_level_times'])) {
                continue 2;
              }
            }
          }
          $ability = $meta_spells_tags_flip[$ability_tag] ?? null;
          if (!$ability) {
            $ability = max(array_keys($meta['spells_tags'])) + 100;
            $meta['spells_tags'][$ability] = $ability_tag;
            $meta_spells_tags_flip[$ability_tag] = $ability;
          }
          $player['ability_upgrades_arr'][] = $ability;
        }
      }
      $sti = skillPriority($player['ability_upgrades_arr'], $player['hero_id'], $player['hero_id'] == 74);
      $t_skill_builds[] = [
        'matchid' => $match,
        'playerid' => $player['account_id'],
        'hero_id' => $player['hero_id'],
        'skill_build' => addslashes(\json_encode($player['ability_upgrades_arr'])),
        'first_point_at' => addslashes(\json_encode($sti['firstPointAt'])),
        'maxed_at' => addslashes(\json_encode($sti['maxedAt'])),
        'priority' => addslashes(\json_encode($sti['priority'])),
        'talents' => addslashes(\json_encode($sti['talents'])),
        'attributes' => addslashes(\json_encode($sti['attributes'])),
        'ultimate' => $sti['ultimate'],
      ];
    }
  }
  if (empty($t_wards) && !$bad_replay && !isset($matchdata['adv_matchlines'])) {
    // adv matchlines as a marker of cache
    $wards_destruction_log = [];
    $wards_log = [];
    $sentries_log = [];
    foreach ($matchdata['players'] as $pl) {
      $wards_log[$pl['account_id']] = [];
      $sentries_log[$pl['account_id']] = [];
      foreach($pl['obs_log'] as $ward) {
        if (empty($ward['ehandle'])) continue;
        $wards_log[$pl['account_id']][ $ward['ehandle'] ] = [
          'x_c' => $ward['x'] ?? $ward['key'][0],
          'y_c' => $ward['y'] ?? $ward['key'][1],
          'time' => +$ward['time'],
          'alive' => 360,
          'destroyed_at' => null,
          'destroyed_by' => null,
        ];
      }
      foreach($pl['obs_left_log'] ?? [] as $ward) {
        $start_time = $wards_log[$pl['account_id']][ $ward['ehandle'] ]['time'] ?? ($ward['time'] - 360);
        $wards_log[$pl['account_id']][ $ward['ehandle'] ]['alive'] = $ward['time'] - $start_time;
        $wards_log[$pl['account_id']][ $ward['ehandle'] ]['destroyed_at'] = $ward['time'];
        $wards_log[$pl['account_id']][ $ward['ehandle'] ]['destroyed_by'] = $player_tags[ $ward['attackername'] ?? "null" ] ?? null;

        if ($wards_log[$pl['account_id']][ $ward['ehandle'] ]['destroyed_by']) {
          if (!isset($wards_destruction_log[ $ward['attackername'] ])) $wards_destruction_log[ $ward['attackername'] ] = [];

          $wards_destruction_log[ $ward['attackername'] ][] = [
            'x_c' => $ward['x'] ?? $ward['key'][0],
            'y_c' => $ward['y'] ?? $ward['key'][1],
            'time' => $ward['time'],
          ];
        }
      }

      foreach($pl['sen_log'] as $ward) {
        $sentries_log[$pl['account_id']][ $ward['ehandle'] ?? "null" ] = [
          'x_c' => $ward['x'] ?? $ward['key'][0],
          'y_c' => $ward['y'] ?? $ward['key'][1],
          'time' => $ward['time'],
        ];
      }
    }
    
    foreach ($matchdata['players'] as $pl) {
      $t_wards[] = [
        'matchid' => $match,
        'playerid' => $pl['account_id'],
        'heroid' => $pl['hero_id'],
        'wards_log' => addslashes(\json_encode(array_values($wards_log[ $pl['account_id'] ] ?? []))),
        'sentries_log' => addslashes(\json_encode(array_values($sentries_log[ $pl['account_id'] ] ?? []))),
        'destroyed_log' => addslashes(\json_encode(array_values($wards_destruction_log[ $pl['account_id'] ] ?? []))),
      ];
    }
    $r['wards'] = $t_wards;
  }

  $n = array_search($match, $scheduled);
  if ($n !== FALSE) {
    unset($scheduled[$n]);
  }
  $n = array_search($match, $scheduled_stratz);
  if ($n !== FALSE) {
    unset($scheduled_stratz[$n]);
  }
  
  if (isset($first_scheduled[$match])) {
    unset($first_scheduled[$match]);
  }


  // Rank filters (player_min_rank, player_avg_rank, player_unknown_rank_allowed)
  if (!empty($t_matchlines)) {
    $filter_min_rank     = $lg_settings['player_min_rank']             ?? null;
    $filter_avg_rank     = $lg_settings['player_avg_rank']             ?? null;
    $filter_max_unknown  = $lg_settings['player_unknown_rank_allowed'] ?? null;

    if ($filter_min_rank !== null || $filter_avg_rank !== null || $filter_max_unknown !== null) {
      $ranks         = [];
      $unknown_count = 0;
      foreach ($t_matchlines as $ml) {
        $r = isset($ml['seasonRank']) && $ml['seasonRank'] !== null && $ml['seasonRank'] !== '' ? (int)$ml['seasonRank'] : null;
        if ($r === null || $r === 0) {
          $unknown_count++;
        } else {
          $ranks[] = $r;
        }
      }

      $max_unknown = $filter_max_unknown !== null ? (int)$filter_max_unknown : PHP_INT_MAX;
      if ($unknown_count > $max_unknown) {
        echo("..Too many players with unknown rank ($unknown_count unknown, max $max_unknown), skipping...\n");
        return true;
      }

      if (!empty($ranks)) {
        if ($filter_min_rank !== null) {
          foreach ($ranks as $r) {
            if ($r < (int)$filter_min_rank) {
              echo("..Player rank $r below minimum $filter_min_rank, skipping...\n");
              return true;
            }
          }
        }
        if ($filter_avg_rank !== null) {
          $computed_avg = array_sum($ranks) / count($ranks);
          if ($computed_avg < (float)$filter_avg_rank) {
            $disp = round($computed_avg, 2);
            echo("..Average rank $disp below required $filter_avg_rank, skipping...\n");
            return true;
          }
        }
      }
    }
  }

  if (!isset($t_match['source']) && $fetch_source) {
    $t_match['source'] = $fetch_source;
  }

  if (!isset($t_match['synthetic_match_id'])) {
    $t_match['synthetic_match_id'] = 0;
  }

  echo "..Recording.";

  foreach ($t_matchlines as $i => &$ml) {
    if (!isset($ml['player_slot']) || $ml['player_slot'] === null || $ml['player_slot'] === '') {
      $ml['player_slot'] = lrg_player_slot_from_row($ml, (int)$i);
    }
  }
  unset($ml);

  $sides = lrg_participants_map($t_matchlines, $t_team_matches ?? []);
  $t_match['players_c'] = $sides['players_c'];
  $t_match['heroes_c'] = $sides['heroes_c'];
  $t_match['team_ids_c'] = $sides['team_ids_c'];

  if (($t_match['tower_status_radiant'] ?? null) === null && ($t_match['tower_status_dire'] ?? null) === null) {
    $status = is_array($matchdata ?? null) ? lrg_buildings_state_from_status($matchdata) : null;
    if ($status === null && is_array($matchdata ?? null) && is_array($matchdata['matches'] ?? null)) {
      $status = lrg_buildings_state_from_status($matchdata['matches']);
    }
    if ($status === null && !empty($t_objectives)) {
      $status = lrg_buildings_state_from_objectives($t_objectives);
    }
    if ($status !== null) {
      foreach ($status as $k => $v) $t_match[$k] = $v;
    }
  }

  if ($match_exists && !$addition_mode) {
    $del = [];
    if ($schema['matches_ext'] ?? false) $del[] = "DELETE FROM matches_ext WHERE matchid = $match";
    if ($schema['objectives'] ?? false) $del[] = "DELETE FROM objectives WHERE matchid = $match";
    if ($schema['runes'] ?? false) $del[] = "DELETE FROM runes WHERE matchid = $match";
    if ($schema['chat_report'] ?? false) $del[] = "DELETE FROM chat_report WHERE matchid = $match";
    if ($schema['skill_builds'] ?? false) $del[] = "DELETE FROM skill_builds WHERE matchid = $match";
    if ($schema['starting_items'] ?? false) $del[] = "DELETE FROM starting_items WHERE matchid = $match";
    if ($schema['wards'] ?? false) $del[] = "DELETE FROM wards WHERE matchid = $match";
    $del[] = "DELETE FROM matchlines WHERE matchid = $match";
    $del[] = "DELETE FROM adv_matchlines WHERE matchid = $match";
    $del[] = "DELETE FROM draft WHERE matchid = $match";
    if ($lg_settings['main']['items'] ?? false) {
      $del[] = "DELETE FROM ".((($lg_settings['main']['itemslines'] ?? false) && ($schema['itemslines'] ?? false)) ? 'itemslines' : 'items')." WHERE matchid = $match";
    }
    if ($lg_settings['main']['teams'] ?? false) $del[] = "DELETE FROM teams_matches WHERE matchid = $match";
    if ($lg_settings['main']['fantasy'] ?? false) {
      $del[] = "DELETE FROM fantasy_mvp_points WHERE matchid = $match";
      $del[] = "DELETE FROM fantasy_mvp_awards WHERE matchid = $match";
    }
    $del[] = "DELETE FROM matches WHERE matchid = $match";
    $sql = implode(';', $del) . ';';

    if ($conn->multi_query($sql) === TRUE);
    else echo("[F] Unexpected problems when quering database.\n".$conn->error."\n");

    do {
        $conn->store_result();
    } while($conn->next_result());
  }

  if (!$bad_replay && !empty($t_adv_matchlines)) {
    [ $t_fantasy_points, $t_fantasy_awards ] = generate_fantasy_mvp($t_match, $t_matchlines, $t_adv_matchlines);
  } else {
    $t_fantasy_points = [];
    $t_fantasy_awards = [];
  }

  // TODO:
  if(!empty($cache_dir) && !empty($matchdata) && $lrg_use_cache && !$bad_replay &&
     (!file_exists("$cache_dir/".$match.".lrgcache.json") || $cache_was_incomplete)) {
    //$f = fopen("$cache_dir/".($bad_replay ? "unparsed_" : "").$match.".json", "w");
    //fwrite($f, $json);
    //fclose($f);

    $matchdata = [
      'matches' => $t_match,
      'matchlines' => $t_matchlines,
      'draft' => $t_draft,
      'adv_matchlines' => $t_adv_matchlines,
      'items' => $t_items ?? [],
      'skill_builds' => $t_skill_builds,
      'starting_items' => $t_starting_items,
      'wards' => $t_wards,
      'runes' => $t_runes,
      'objectives' => $t_objectives,
      'chat_report' => $t_chat_report,
      'matches_ext' => $t_matches_ext,
      'fantasy_mvp_points' => $t_fantasy_points,
      'fantasy_mvp_awards' => $t_fantasy_awards,
      'synthetic_match_id' => !empty($t_match['synthetic_match_id']),
    ];

    if (function_exists('lrg_detect_bot_match')) {
      $bot = lrg_detect_bot_match($matchdata);
      if ($bot['bot']) {
        $matchdata['is_bot_match'] = true;
        $matchdata['is_bot_match_reason'] = $bot['reason'];
      }
    }

    $matchdata['players'] = [];
    foreach ($t_matchlines as $ml) {
      $matchdata['players'][] = [
        'playerID' => $ml['playerid'],
        'nickname' => $t_players[ $ml['playerid'] ] ?? $t_new_players[ $ml['playerid'] ],
      ];
    }

    if (!empty($t_team_matches)) {
      $matchdata['teams_matches'] = $t_team_matches;
      $matchdata['teams'] = [];

      foreach ($t_team_matches as $t) {
        $matchdata['teams'][] = [
          'teamid' => $t['teamid'],
          'name' => $t_teams[ $t['teamid'] ]['name'],
          'tag' => $t_teams[ $t['teamid'] ]['tag'],
        ];
      }
    }

    if (($schema['leagues'] ?? false) && !empty($t_match['leagueID']) && $t_match['leagueID'] > 0) {
      $lid = (int)$t_match['leagueID'];
      $league = $t_leagues[$lid] ?? null;
      $matchdata['leagues'] = [
        [
          'ticket_id' => $lid,
          'name' => $league['name'] ?? null,
          'url' => $league['url'] ?? null,
          'description' => $league['description'] ?? null,
        ],
      ];
    }

    $json = json_encode($matchdata);
    if (!empty($json)) {
      file_put_contents("$cache_dir/".$match.".lrgcache.json", $json);
      echo("..Saved LRG cache.");
    }
  }

  return require __DIR__ . '/record_match.php';
}
