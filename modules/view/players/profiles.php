<?php

$modules['players']['profiles'] = [];
include_once($root."/modules/commons/volatility.php");
include_once($root."/modules/view/generators/pvp_unwrap_data.php");

function rg_view_generate_players_profiles() {
  global $report, $parent, $root, $unset_module,
    $mod, $meta, $strings, $player_photo_provider,
    $links_providers, $leaguetag, $linkvars;

  if($mod == $parent."profiles") $unset_module = true;
  $parent_module = $parent."profiles-";
  $res = [];

  $pids = array_keys($report['players_summary']);
  $pnames = [];
  foreach ($pids as $id) {
    $pnames[$id] = player_name($id, false);
    $strings['en']["playerid".$id] = player_name($id, false);
  }

  uasort($pnames, function($a, $b) {
    if($a == $b) return 0;
    
    return strcasecmp($a, $b);
  });

  foreach($pnames as $pid => $name) {
    $res["playerid".$pid] = "";

    if(check_module($parent_module."playerid".$pid)) {
      $player = $pid;
    }
  }

  if (empty($player)) return "";

  $data = $report['players_summary'][$player];

  if (!is_array($data)) return "";

  if (isset($data['hero_damage_per_min_s']) && $data['gpm'] && !isset($data['damage_to_gold_per_min_s'])) {
    $data = array_insert_before($data, "gpm", [
      "damage_to_gold_per_min_s" => ($data['hero_damage_per_min_s'] ?? 0)/($data['gpm'] ?? 1),
    ]);
  }

  $res['playerid'.$player] .= "<div class=\"profile-header\">".
    "<div class=\"profile-image\"><img src=\"".str_replace("%HERO%", $player, $player_photo_provider ?? "")."\" /></div>".
    "<div class=\"profile-name\">".player_link($player)."</div>".
    "<div class=\"profile-content\">".
      "<div class=\"profile-stats\">".
        "<div class=\"profile-statline\"><label>".locale_string("matches")."</label>: ".number_format($data['matches_s'])."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("winrate")."</label>: ".number_format($data['winrate_s']*100, 2)."%</div>".
        "<div class=\"profile-statline\"><label>".locale_string("hero_pool")."</label>: ".number_format($data['hero_pool'])."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("diversity")."</label>: ".number_format($data['diversity']*100, 2)."%</div>".
        "<div class=\"profile-statline\"><label>".locale_string("duration")."</label>: ".convert_time($data['duration'])."</div>".
      "</div>".
      "<div class=\"profile-stats\">".
        "<div class=\"profile-statline\"><label>".locale_string("kda")."</label>: ".(
          isset($data['kills_s']) ? 
          number_format($data['kills_s'] ?? 0, 2)."/".
          number_format($data['deaths_s'] ?? 0, 2)."/".
          number_format($data['assists_s'] ?? 0, 2)." (".number_format($data['kda'] ?? 0, 2).")"
           : number_format($data['kda'] ?? 0, 2)
        ).
        "</div>".
        "<div class=\"profile-statline\"><label>".locale_string("gpm")."/".locale_string("xpm")."</label>: ".
          number_format($data['gpm'], 0)."/".number_format($data['xpm'], 0)."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("lh_at10")."</label>: ".number_format($data['lh_at10'] ?? 0, 1)."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("lasthits_per_min_s")."</label>: ".number_format($data['lasthits_per_min_s'] ?? 0, 1)."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("damage_to_gold_per_min")."</label>: ".number_format($data['damage_to_gold_per_min_s'] ?? 0, 3)."</div>".
      "</div>".
      "<div class=\"profile-stats\">".
        "<div class=\"profile-statline\"><label>".locale_string("heal_per_min")."</label>: ".number_format($data['heal_per_min_s'] ?? 0, 2)."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("hero_damage_per_min")."</label>: ".number_format($data['hero_damage_per_min_s'] ?? 0, 1)."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("tower_damage_per_min")."</label>: ".number_format($data['tower_damage_per_min_s'] ?? 0, 1)."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("taken_damage_per_min")."</label>: ".number_format($data['taken_damage_per_min_s'] ?? 0, 1)."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("stuns")."</label>: ".round($data['stuns'] ?? 0, 2)."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("rampages")."</label>: ".number_format($data['rampages'] ?? 0, 3)."</div>".
        "<div class=\"profile-statline\"><label>".locale_string("longest_streak")."</label>: ".number_format($data['longest_streak'] ?? 0, 2)."</div>".
      "</div>".
    "</div>".
    // "<div class=\"profile-content\">";
  "</div>";

  if (isset($report['pvp'])) {
    $winrates = [];
    if (isset($report['players_additional'])) {
      foreach($report['players_additional'] as $id => $pl) {
        $winrates[$id] = [
          'matches' => $pl['matches'],
          'winrate' => $pl['won']/max(1, $pl['matches']),
        ];
      }
    }
    $pvp = rg_generator_pvp_unwrap_data($report['pvp'], $winrates, false);
    if (isset($pvp[$player])) {
      $vol = rg_volatility_metrics($pvp[$player]);
      $res['playerid'.$player] .= "<table id=\"player-profile-pid$player-volatility\" class=\"list\"><caption>".locale_string("volatility")."</caption><thead><tr>".
        "<th>".locale_string("volatility_relative")."</th>".
        "<th>".locale_string("volatility_total")."</th>".
        "<th>".locale_string("volatility_avg_advantage")."</th>".
        "<th class=\"separator\">".locale_string("volatility_normalized_relative")."</th>".
        "<th>".locale_string("volatility_normalized_total")."</th>".
        "<th>".locale_string("volatility_normalized_avg_advantage")."</th>".
      "</tr></thead><tbody><tr>".
        "<td>".number_format($vol['relative'], 2)."%</td>".
        "<td>".number_format($vol['total'], 2)."%</td>".
        "<td>".number_format($vol['avg_advantage'], 2)."%</td>".
        "<td class=\"separator\">".number_format($vol['normalized_relative'], 2)."%</td>".
        "<td>".number_format($vol['normalized_total'], 2)."%</td>".
        "<td>".number_format($vol['normalized_avg_advantage'], 2)."%</td>".
      "</tr></tbody></table>";
    }
  }

  // played heroes
  if (isset($report['matches'])) {
    $heroes = [];
    
    foreach ($report['matches'] as $mid => $mheroes) {
      foreach ($mheroes as $hero) {
        if ($hero['player'] != $player) continue;
        if (!isset($heroes[ $hero['hero'] ])) {
          $heroes[ $hero['hero'] ] = [
            'wins' => 0,
            'matches' => 0,
            'matchlinks' => []
          ];
        }
        $heroes[ $hero['hero'] ]['matches']++;
        if ($hero['radiant'] == $report['matches_additional'][$mid]['radiant_win'])
          $heroes[ $hero['hero'] ]['wins']++;
        $heroes[ $hero['hero'] ]['matchlinks'][] = $mid;
      }
    }

    uasort($heroes, function($a, $b) {
      return $b['matches'] <=> $a['matches'];
    });

    $res['playerid'.$player] .= "<div class=\"content-cards specific-heroes-card\"><h1>".locale_string('heroes')."</h1>";
    foreach ($heroes as $hid => $data) {
      $res['playerid'.$player] .= "<a title=\"".hero_name($hid)." - ".$data['matches']." ".locale_string('matches').
      " - ".number_format(100*$data['wins']/$data['matches'], 2)."% ".locale_string('winrate').
      "\">".hero_icon($hid)."</a>";
    }
    $res['playerid'.$player] .= "</div>";

    $has_teams = isset($report['match_participants_teams']);

    // primary position per hero via hero_positions_matches overlap with player's match IDs
    $has_pos_data = isset($report['hero_positions_matches']);
    $hero_primary_pos = [];
    if ($has_pos_data) {
      foreach ($heroes as $hid => $hdata) {
        $pos_counts = [];
        for ($i=1; $i>=0; $i--) {
          for ($j=($i ? 0 : 5); $j<6 && $j>=0; ($i ? $j++ : $j--)) {
            if (empty($report['hero_positions_matches'][$i][$j][$hid])) continue;
            $overlap = count(array_intersect(
              $report['hero_positions_matches'][$i][$j][$hid],
              $hdata['matchlinks']
            ));
            if ($overlap > 0) $pos_counts["$i.$j"] = $overlap;
          }
        }
        if (!empty($pos_counts)) {
          arsort($pos_counts);
          $hero_primary_pos[$hid] = array_key_first($pos_counts);
        }
      }
    }

    $res['playerid'.$player] .= "<table id=\"player-profile-pid$player-heroes\" class=\"list sortable\"><thead><tr>".
      "<th width=\"2%\"></th>".
      "<th>".locale_string("hero")."</th>".
      "<th>".locale_string("matches")."</th>".
      "<th>".locale_string("winrate")."</th>".
      ($has_pos_data ? "<th>".locale_string("position")."</th>" : "").
      "<th>".locale_string("matchlinks")."</th>".
    "</tr></thead>";

    if ($has_pos_data) {
      generate_positions_strings();
    }

    $res['playerid'.$player] .= "<tbody>";
    foreach ($heroes as $hid => $data) {
      $modal_html = "";
      if ($has_teams) {
        $vs_teams = [];
        foreach ($data['matchlinks'] as $mid) {
          $rw = $report['matches_additional'][$mid]['radiant_win'] ?? null;
          $rad = null;
          foreach ($report['matches'][$mid] as $ml) {
            if ($ml['player'] == $player && $ml['hero'] == $hid) { $rad = $ml['radiant']; break; }
          }
          if ($rad === null) continue;
          $opp_tid = $rad
            ? ($report['match_participants_teams'][$mid]['dire'] ?? -2)
            : ($report['match_participants_teams'][$mid]['radiant'] ?? -1);
          $won = ($rw !== null) ? ($rw == $rad) : null;
          if (!isset($vs_teams[$opp_tid])) $vs_teams[$opp_tid] = ['matches' => 0, 'wins' => 0];
          $vs_teams[$opp_tid]['matches']++;
          if ($won) $vs_teams[$opp_tid]['wins']++;
        }
        if (!empty($vs_teams)) {
          uasort($vs_teams, function($a, $b) { return $b['matches'] <=> $a['matches']; });
          foreach ($vs_teams as $tid => $tdata) {
            $modal_html .= "<div class=\"match-link-modal\">".
              ($tid > 0 ? team_link($tid) : '-').
              " - ".$tdata['matches']." ".locale_string("matches").
              " - ".number_format(100*$tdata['wins']/max(1, $tdata['matches']), 2)."%".
              "</div>";
          }
          $modal_html .= "<br><hr><br>";
        }
      }
      $modal_html .= join_matches_add($data['matchlinks'], false, $player);

      $res['playerid'.$player] .= "<tr><td>".hero_portrait($hid)."</td>".
        "<td>".hero_link($hid)."</td>".
        "<td>".number_format($data['matches'])."</td>".
        "<td>".number_format(100*$data['wins']/$data['matches'], 2)."%</td>".
        ($has_pos_data ? "<td>".(isset($hero_primary_pos[$hid]) ? locale_string("position_".$hero_primary_pos[$hid]) : '-')."</td>" : "").
        "<td><a onclick=\"showModal(".
          lrg_js_string($modal_html).
          ", ".lrg_js_string(player_name($player)." - ".hero_name($hid)).");\">".
          locale_string("matches").
        "</a></td>";
    }
    
    $res['playerid'.$player] .= "</tbody></table>";

    $res['playerid'.$player] .= "<div class=\"content-text\">".
      "<a href=\"?league=$leaguetag&mod=tierlists-players-heroes-playerid$player".(empty($linkvars) ? "" : "&".$linkvars)."\">".
        locale_string('heroes_tierlist').
      "</a>".
    "</div>";
  }

  // fantasy_mvp stats
  if (isset($report['fantasy']) && isset($report['fantasy']['players_mvp'])) {
    if (is_wrapped($report['fantasy']['players_mvp'])) {
      $report['fantasy']['players_mvp'] = unwrap_data($report['fantasy']['players_mvp']);
    }
    if (isset($report['fantasy']['players_mvp'][$player])) {
      $mvp_data = $report['fantasy']['players_mvp'][$player];
      
      // MVP Awards table
      $res['playerid'.$player] .= "<table class=\"list\"><caption>".locale_string("fantasy")."</caption><thead><tr>".
        "<th>".locale_string("total_awards")."</th>".
        "<th>".locale_string("mvp_awards")."</th>".
        "<th>".locale_string("mvp_losing_awards")."</th>".
        "<th>".locale_string("core_awards")."</th>".
        "<th>".locale_string("support_awards")."</th>".
        "<th>".locale_string("lvp_awards")."</th>".
      "</tr></thead><tbody><tr>".
        "<td>".number_format($mvp_data['total_awards'] ?? 0, 1)."</td>".
        "<td>".number_format($mvp_data['mvp'] ?? 0, 1)."</td>".
        "<td>".number_format($mvp_data['mvp_losing'] ?? 0, 1)."</td>".
        "<td>".number_format($mvp_data['core'] ?? 0, 1)."</td>".
        "<td>".number_format($mvp_data['support'] ?? 0, 1)."</td>".
        "<td>".number_format($mvp_data['lvp'] ?? 0, 1)."</td>".
      "</tr></tbody></table>";
      
      // MVP Points table
      $res['playerid'.$player] .= "<table class=\"list\"><thead><tr>".
        "<th>".locale_string("total_points_fantasy")."</th>".
        "<th>".locale_string("kda_fantasy")."</th>".
        "<th>".locale_string("farm_fantasy")."</th>".
        "<th>".locale_string("combat_fantasy")."</th>".
        "<th>".locale_string("objectives_fantasy")."</th>".
      "</tr></thead><tbody><tr>".
        "<td>".number_format($mvp_data['total_points'], 2)."</td>".
        "<td>".number_format($mvp_data['kda'], 2)."</td>".
        "<td>".number_format($mvp_data['farm'], 2)."</td>".
        "<td>".number_format($mvp_data['combat'], 2)."</td>".
        "<td>".number_format($mvp_data['objectives'], 2)."</td>".
      "</tr></tbody></table>";
    }
  }

  // records
  if (isset($report['records'])) {
    $player_records = [];

    $tags = isset($report['regions_data']) ? array_keys($report['regions_data']) : [];
    array_unshift($tags, null);

    foreach ($tags as $reg) {
      if (!$reg) {
        $context_records = $report['records'];
        $context_records_ext = $report['records_ext'] ?? [];
      } else {
        $context_records = $report['regions_data'][$reg]['records'];
        $context_records_ext = $report['regions_data'][$reg]['records_ext'] ?? [];
      }

      if (is_wrapped($context_records_ext)) {
        $context_records_ext = unwrap_data($context_records_ext);
      }

      foreach ($context_records as $rectag => $record) {
        if (strpos($rectag, "_team") !== false) continue;
  
        if ($record['playerid'] == $player) {
          $record['tag'] = $rectag;
          $record['placement'] = 1;
          $record['region'] = $reg;
          $player_records[] = $record;
        }
        if (!empty($context_records_ext)) {
          foreach ($context_records_ext[$rectag] ?? [] as $i => $rec) {
            if (empty($rec)) continue;
            if ($rec['playerid'] == $player) {
              $rec['tag'] = $rectag;
              $rec['placement'] = $i+2;
              $rec['region'] = $reg;
              $player_records[] = $rec;
            }
          }
        }
      }
    }

    if (isset($report['items']) && isset($report['items']['records']) && isset($heroes)) {
      if (is_wrapped($report['items']['records'])) {
        $report['items']['records'] = unwrap_data($report['items']['records']);
      }

      foreach ($report['items']['records'] as $item => $records) {
        if (!isset($meta['items_full'][$item])) {
          continue;
        }
        foreach ($heroes as $hero => $data) {
          if (!isset($records[$hero])) continue;

          if (!in_array($records[$hero]['match'], $data['matchlinks'])) continue;
  
          $player_records[] = [
            'tag' => $meta['items_full'][$item]['name']."_time",
            'placement' => 1,
            'region' => null,
            'matchid' => $records[$hero]['match'],
            'value' => $records[$hero]['time']/60,
            'playerid' => $player,
            'item_id' => $item,
            'heroid' => $hero,
          ];
        }
      }
    }

    // region records

    if (empty($player_records)) {
      $res['playerid'.$player] .= "<div class=\"content-text\"><h1>".locale_string("records")."</h1>".locale_string("stats_no_elements")."</a></div>";
    } else {
      $res['playerid'.$player] .= "<table id=\"player-profile-pid$player-records\" class=\"list\"><caption>".locale_string("records")."</caption><thead>".
        "<tr>".
          "<th>".locale_string("record")."</th>".
          "<th>".locale_string("match")."</th>".
          "<th>".locale_string("value")."</th>".
          "<th>".locale_string("hero")."</th>".
        "</tr>".
      "</thead><tbody>";
      foreach ($player_records as $record) {
        $res['playerid'.$player] .= "<tr>".
          "<td>".
            ( isset($record['item_id']) ? item_full_link($record['item_id']) : locale_string($record['tag']) ).
            ($record['placement'] == 1 ? '' : ' #'.$record['placement']).
            ($record['region'] ? " (".locale_string("region".$record['region']).")" : '').
          "</td>".
          "<td>".($record['matchid'] ? match_link($record['matchid']) : '-')."</td>".
          "<td>".(
            strpos($record['tag'], "duration") !== FALSE || strpos($record['tag'], "_len") !== FALSE ||
            strpos($record['tag'], "_time") !== FALSE ||
            strpos($record['tag'], "shortest") !== FALSE || strpos($record['tag'], "longest") !== FALSE ?
            convert_time($record['value']) :
            ( ($record['value'] ?? 0) - floor($record['value'] ?? 0) != 0 ? number_format($record['value'], 2) : number_format($record['value'] ?? 0, 0) )
          )."</td>".
          "<td>".($record['heroid'] ? hero_full($record['heroid']) : '-')."</td>".
        "</tr>";
      }
      $res['playerid'.$player] .= "</tbody></table>";
    }
  }

  // haverages
  if (isset($report['averages_players'])) {
    $_haverages = [];

    $tags = isset($report['regions_data']) ? array_keys($report['regions_data']) : [];
    array_unshift($tags, null);

    foreach ($tags as $reg) {
      if (!$reg) {
        $context_havg = $report['averages_players'] ?? $report['haverages_players'];
      } else {
        $context_havg = $report['regions_data'][$reg]['haverages_players'] ?? $report['regions_data'][$reg]['averages_players'];
      }

      foreach ($context_havg as $tag => $pls) {
        foreach ($pls as $i => $pl) {
          if ($pl['playerid'] == $player) {
            $_haverages[] = [
              "tag" => $tag,
              "region" => $reg,
              "placement" => $i+1,
              "value" => $pl['value'],
            ];
          }
        }
      }
    }

    if (!empty($_haverages)) {
      $res['playerid'.$player] .= "<table id=\"player-profile-pid$player-haverages\" class=\"list\"><caption>".locale_string("haverages")."</caption><thead>".
        "<tr>".
          "<th>".locale_string("record")."</th>".
          "<th>".locale_string("value")."</th>".
        "</tr>".
      "</thead><tbody>";
      foreach ($_haverages as $record) {
        $res['playerid'.$player] .= "<tr>".
          "<td>".
            ( isset($record['item_id']) ? item_full_link($record['item_id']) : locale_string($record['tag']) ).
            ($record['placement'] == 1 ? '' : ' #'.$record['placement']).
            ($record['region'] ? " (".locale_string("region".$record['region']).")" : '').
          "</td>".
          "<td>".(
            strpos($record['tag'], "duration") !== FALSE || strpos($record['tag'], "_len") !== FALSE ||
            strpos($record['tag'], "_time") !== FALSE ||
            strpos($record['tag'], "shortest") !== FALSE || strpos($record['tag'], "longest") !== FALSE ?
            convert_time($record['value']) :
            ( ($record['value'] ?? 0) - floor($record['value'] ?? 0) != 0 ? number_format($record['value'], 2) : number_format($record['value'] ?? 0, 0) )
          )."</td>".
        "</tr>";
      }
      $res['playerid'.$player] .= "</tbody></table>";
    } else {
      $res['playerid'.$player] .= "<div class=\"content-text\"><h1>".locale_string("haverages")."</h1>".locale_string("stats_no_elements")."</a></div>";
    }
  }

  // drafts data
  if (isset($report['players_draft'])) {
    $draft = [];
    $players_bans_disable = true;

    if (!empty($report['draft']) && !empty($report['matches_additional'])) {
      include_once __DIR__."/../functions/players_bans_estimate.php";

      $player_pb = [];
      $player_pb[ $player ] = [
        'matches_picked' => $report['players_summary'][$player]['matches_s'],
        'winrate_picked' => $report['players_summary'][$player]['winrate_s'],
        'matches_banned' => 0,
        'winrate_banned' => 0,
        'matches_total' => $report['players_summary'][$player]['matches_s'],
      ];
      
      if (!empty($report['teams']) && !empty($report['match_participants_teams'])) {
        $players_bans_disable = false;
  
        estimate_players_draft_processor_tvt_report($player_pb);
      } else {
        $players_bans_disable = false;
  
        estimate_players_draft_processor_pvp_report($player_pb);
      }
    }

    $draft_bans = [];

    foreach ($report['players_draft'][1] as $stage => $players) {
      $draft[$stage] = null;
      foreach ($players as $pl) {
        if ($pl['playerid'] == $player) $draft[$stage] = $pl;
      }
    }
    foreach ($report['players_draft'][0] as $stage => $players) {
      $draft_bans[$stage] = null;
      foreach ($players as $pl) {
        if ($pl['playerid'] == $player) $draft_bans[$stage] = $pl;
      }
    }

    $cs = $players_bans_disable ? 2 : 4;

    $res['playerid'.$player] .= "<table id=\"player-profile-pid$player-draft\" class=\"list\"><caption>".locale_string("stage")."</caption><thead>";
    $res['playerid'.$player] .= "<tr class=\"overhead\">";
    foreach (array_keys($draft) as $stg) {
      $res['playerid'.$player] .= "<th".($stg > 1 ? " class=\"separator\"" : "")." colspan=\"$cs\">".locale_string("stage")." $stg</th>";
    }
    $res['playerid'.$player] .= "</tr>";
    $res['playerid'.$player] .= "<tr>";
    foreach (array_keys($draft) as $stg) {
      $res['playerid'.$player] .= "<th".($stg > 1 ? " class=\"separator\"" : "").">".locale_string("matches")."</th><th>".locale_string("winrate")."</th>";
      if (!$players_bans_disable) {
        $res['playerid'.$player] .= "<th>".locale_string("bans")."</th><th>".locale_string("winrate")."</th>";
      }
    }
    $res['playerid'.$player] .= "</tr></thead>";

    $res['playerid'.$player] .= "<tbody><tr>";
    foreach ($draft as $stg => $data) {
      if (!$data) $data = ['matches' => 0, 'winrate' => 0];
      if ($draft_bans[$stg] ?? null) {
        $data_bans = $draft_bans[$stg];
      } else {
        $data_bans = ['matches' => 0, 'winrate' => 0];
      }
      if ($data['matches']) {
        $res['playerid'.$player] .= "<td".($stg > 1 ? " class=\"separator\"" : "").">".$data['matches']."</td><td>".number_format($data['winrate']*100, 2)."%</td>";
      } else {
        $res['playerid'.$player] .= "<td".($stg > 1 ? " class=\"separator\"" : "").">-</td><td>-</td>";
      }
      if (!$players_bans_disable) {
        if ($data_bans['matches']) {
          $res['playerid'.$player] .= "<td>".$data_bans['matches']."</td><td>".number_format($data_bans['winrate']*100, 2)."%</td>";
        } else {
          $res['playerid'.$player] .= "<td>-</td><td>-</td>";
        }
      }
    }
    $res['playerid'.$player] .= "</tr></tbody></table>";
    if (!$players_bans_disable) {
      $res['playerid'.$player] .= "<details class=\"content-text explainer\"><summary>".locale_string("explain_summary")."</summary>".
        "<div class=\"explain-content\">".
          "<div class=\"line\">".locale_string("desc_draft_targeted_bans_estimate_explainer")."</div>".
        "</div>".
      "</details>";
    }
  }

  // positions
  if (isset($report['player_positions'])) {
    $roles = [];

    foreach ($report['player_positions'] as $isCore => $lanes) {
      foreach ($lanes as $lane => $players) {
        if (isset($players[$player])) $roles["$isCore.$lane"] = $players[$player];
      }
    }

    generate_positions_strings();

    uasort($roles, function($a, $b) {
      return $b['matches_s'] <=> $a['matches_s'];
    });

    $has_pos_matches = isset($report['player_positions_matches']);

    $res['playerid'.$player] .= "<table id=\"player-profile-pid$player-positions\" class=\"list\"><caption>".locale_string("positions")."</caption><thead><tr>".
      "<th>".locale_string("position")."</th>".
      "<th>".locale_string("matches")."</th>".
      "<th>".locale_string("winrate")."</th>".
      "<th>".locale_string("hero_pool")."</th>".
      "<th>".locale_string("kda")."</th>".
      "<th>".locale_string("gpm")."</th>".
      "<th>".locale_string("xpm")."</th>".
      ($has_pos_matches ? "<th>".locale_string("matchlinks")."</th>" : "").
    "</tr></thead>";

    $res['playerid'.$player] .= "<tbody>";
    foreach ($roles as $role => $data) {
      $pos_matchlinks_cell = "";
      if ($has_pos_matches) {
        [$ri, $rj] = explode('.', $role);
        $pos_matches = $report['player_positions_matches'][$ri][$rj][$player] ?? [];
        $pos_matchlinks_cell = "<td>".(!empty($pos_matches) ?
          "<a onclick=\"showModal(".
            lrg_js_string(join_matches_add($pos_matches, false, $player)).
            ", ".lrg_js_string(player_name($player)." - ".locale_string("position_$role")).");\">".
            locale_string("matches")."</a>"
          : '-')."</td>";
      }
      $res['playerid'.$player] .= "<tr>".
        "<td>".locale_string("position_$role")."</td>".
        "<td>".number_format($data['matches_s'], 0)."</td>".
        "<td>".number_format($data['winrate_s']*100, 2)."%</td>".
        "<td>".number_format($data['hero_pool'], 0)."</td>".
        "<td>".number_format($data['kda'] ?? 0, 2)."</td>".
        "<td>".number_format($data['gpm'], 0)."</td>".
        "<td>".number_format($data['xpm'], 0)."</td>".
        $pos_matchlinks_cell.
      "</tr>";
    }
    $res['playerid'.$player] .= "</tbody></table>";
  }

  if (!empty($report['nw_at']['p'][$player]) || !empty($report['nw_at']['pr'])) {
    include_once($root."/modules/view/functions/nw_at.php");
    $nw_rows = [];
    if (!empty($report['nw_at']['p'][$player]) && is_array($report['nw_at']['p'][$player])) {
      $nw_rows[locale_string("all")] = $report['nw_at']['p'][$player];
    }
    foreach ([1, 2, 3, 4, 5] as $nw_role) {
      $role_vals = $report['nw_at']['pr'][$nw_role][$player] ?? null;
      $pos = ROLES_IDS_SIMPLE[$nw_role] ?? '';
      if (!is_array($role_vals) || $pos === '') continue;
      $nw_rows[locale_string("position_".$pos)] = $role_vals;
    }
    $res['playerid'.$player] .= rg_nw_profile_table("player-profile-$player-nw", $nw_rows);
  }

  // team
  if (isset($report['teams'])) {
    $teams = [];
    foreach ($report['teams'] as $tid => $data) {
      if (in_array($player, $data['active_roster'] ?? [])) {
        $teams[$tid] = [
          'id' => $tid,
          'name' => $data['name'],
          'tag' => $data['tag'],
        ];
        if (isset($data['players_draft_pb'])) {
          $teams[$tid]['matches'] = $data['players_draft_pb'][ $player ]['matches_total'];
          $teams[$tid]['winrate'] = $data['players_draft_pb'][ $player ]['winrate_picked'];
        }
      }
    }

    uasort($teams, function($a, $b) {
      return $b['matches'] <=> $a['matches'];
    });

    $res['playerid'.$player] .= "<table id=\"player-profile-pid$player-teams\" class=\"list\"><caption>".locale_string("teams")."</caption><thead><tr>".
      "<th width=\"1%\"></th>".
      "<th>".locale_string("team")."</th>".
      "<th>".locale_string("matches")."</th>".
      "<th>".locale_string("winrate")."</th>".
    "</tr></thead>";

    $res['playerid'.$player] .= "<tbody>";
    foreach ($teams as $data) {
      $res['playerid'.$player] .= "<tr>".
        "<td>".team_logo($data['id'])."</td>".
        "<td>".team_link($data['id'])."</td>".
        "<td>".(isset($data['matches']) ? number_format($data['matches'], 0) : '-')."</td>".
        "<td>".(isset($data['winrate']) ? number_format($data['winrate']*100, 2) : '-')."%</td>".
      "</tr>";
    }
    $res['playerid'.$player] .= "</tbody></table>";
  }

  return $res;
}
