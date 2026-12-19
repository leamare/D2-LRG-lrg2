<?php

/**
 * Targeted checks for league smurf / fixed-name override loading and apply.
 * Run from the repo root: php dev_assets/account_overrides_test.php
 */

require_once __DIR__ . '/../modules/fetcher/account_overrides.php';

$failures = 0;

function check(bool $ok, string $name, $detail = null): void {
  global $failures;
  if ($ok) {
    echo "ok  $name\n";
    return;
  }
  $failures++;
  echo "FAIL $name";
  if ($detail !== null) {
    echo ' ' . json_encode($detail, JSON_UNESCAPED_UNICODE);
  }
  echo "\n";
}

function capture(callable $fn): array {
  ob_start();
  $value = $fn();
  $out = ob_get_clean();
  return [$value, $out];
}

$tmp = sys_get_temp_dir() . '/lrg-overrides-' . getmypid();
@mkdir($tmp . '/leagues', 0777, true);

file_put_contents($tmp . '/smurfs.json', json_encode([
  '111' => 222,
  '333' => '444',
  ' 555 ' => 666,
]));
file_put_contents($tmp . '/smurfs.csv', "smurf_account_id,real_account_id\n 111 , 999 \n777,888\n");
file_put_contents($tmp . '/smurfs-no-header.csv', "111,222\n333,444\n");
file_put_contents($tmp . '/names.json', json_encode(['222' => ' FromFile ', '10' => 'Ten']));
file_put_contents($tmp . '/names.csv', "account_id,fixed_name\n222,File Name\n10,\"Doe, John\"\n");
file_put_contents($tmp . '/names-no-header.csv', "10,Plain\n");
file_put_contents($tmp . '/empty.json', '');
file_put_contents($tmp . '/empty-obj.json', "{}\n");
file_put_contents($tmp . '/bad.json', '{not json');
file_put_contents($tmp . '/leagues/side.csv', "5,6\n");

[$map, $out] = capture(fn() => lrg_load_smurf_overrides([
  'smurfs_overrides_file' => 'smurfs.json',
  'smurfs_overrides' => ['111' => 1000, '333' => 444, 'bad' => 1, '9' => 'nope'],
], $tmp));
check($map === [111 => 1000, 333 => 444, 555 => 666], 'json file then inline override', $map);
check(str_contains($out, 'skipping invalid account id "bad"'), 'invalid inline key logged', $out);
check(str_contains($out, 'skipping invalid target account id for 9'), 'invalid inline value logged', $out);
check(!isset($map[333]) || $map[333] === 444, 'identity file value dropped when inline repeats it', $map);

[$map, $out] = capture(fn() => lrg_load_smurf_overrides([
  'smurfs_overrides_file' => 'smurfs.csv',
  'smurfs_overrides' => ['111' => 222],
], $tmp));
check($map === [111 => 222, 777 => 888], 'csv header trimmed, inline wins', $map);
check($out === '', 'valid csv is quiet', $out);

[$map] = capture(fn() => lrg_load_smurf_overrides([
  'smurfs_overrides_file' => 'smurfs-no-header.csv',
], $tmp));
check($map === [111 => 222, 333 => 444], 'csv without header', $map);

[$map] = capture(fn() => lrg_load_smurf_overrides([
  'smurfs_overrides_file' => 'side.csv',
], $tmp));
check($map === [5 => 6], 'filename resolved under leagues/', $map);

[$map, $out] = capture(fn() => lrg_load_smurf_overrides([
  'smurfs_overrides_file' => 'missing.csv',
  'smurfs_overrides' => ['4' => 5],
], $tmp));
check($map === [4 => 5], 'missing file still applies inline', $map);
check(str_contains($out, '[W] smurfs_overrides_file not found: missing.csv'), 'missing file logged', $out);

[$map, $out] = capture(fn() => lrg_load_smurf_overrides([
  'smurfs_overrides_file' => 'empty.json',
], $tmp));
check($map === [], 'empty file yields no map', $map);
check(str_contains($out, 'is empty'), 'empty file logged', $out);

[$map, $out] = capture(fn() => lrg_load_smurf_overrides([
  'smurfs_overrides_file' => 'empty-obj.json',
], $tmp));
check($map === [], 'empty json object yields no map', $map);
check(str_contains($out, 'has no entries'), 'empty object logged', $out);

[$map, $out] = capture(fn() => lrg_load_smurf_overrides([
  'smurfs_overrides_file' => 'bad.json',
], $tmp));
check($map === [], 'invalid json yields no map', $map);
check(str_contains($out, 'not valid JSON'), 'invalid json logged', $out);

check(lrg_load_smurf_overrides(['league_id' => 1], $tmp) === [], 'absent smurf keys stay empty');

[$names] = capture(fn() => lrg_load_player_name_overrides([
  'player_names_map' => 'names.json',
  'player_names_overrides' => ['222' => 'Inline', '10' => 'Ten'],
], $tmp));
check($names === [222 => 'Inline', 10 => 'Ten'], 'name file trimmed then inline override', $names);

[$names] = capture(fn() => lrg_load_player_name_overrides([
  'player_names_map' => 'names.csv',
], $tmp));
check($names[222] === 'File Name' && $names[10] === 'Doe, John', 'name csv header and quoted comma', $names);

[$names] = capture(fn() => lrg_load_player_name_overrides([
  'player_names_map' => 'names-no-header.csv',
], $tmp));
check($names === [10 => 'Plain'], 'name csv without header', $names);

check(lrg_load_player_name_overrides([], $tmp) === [], 'absent name keys stay empty');

function blank_bag(): array {
  return [
    't_match' => ['players_c' => [[111, 50], [70]]],
    't_matchlines' => [
      ['playerid' => 111, 'heroid' => 1],
      ['playerid' => '50', 'heroid' => 2],
    ],
    't_adv_matchlines' => [['playerid' => 111, 'heroid' => 1]],
    't_items' => [['playerid' => 111, 'item_id' => 1]],
    't_skill_builds' => [['playerid' => 111]],
    't_starting_items' => [['playerid' => 111]],
    't_wards' => [[
      'playerid' => 111,
      'wards_log' => addslashes(json_encode([
        ['destroyed_by' => 111, 'time' => 10],
        ['destroyed_by' => 50, 'time' => 20],
        ['destroyed_by' => null, 'time' => 30],
      ])),
    ]],
    't_runes' => [['playerid' => 111]],
    't_objectives' => [['killer_playerid' => 111], ['killer_playerid' => null]],
    't_chat_report' => [['playerid' => 111, 'chat_count' => 1]],
    't_fantasy_points' => [['playerid' => 111]],
    't_fantasy_awards' => [['playerid' => 111]],
    't_new_players' => [111 => 'SmurfNick', 50 => 'Known'],
  ];
}

function apply_bag(array $bag, array $smurf, array $names, array $players = [], array $fixed = [], bool $update = false, array $updated = []): array {
  $items = $bag['t_items'];
  $chat = $bag['t_chat_report'];
  lrg_apply_match_account_overrides(
    $smurf,
    $names,
    $bag['t_match'],
    $bag['t_matchlines'],
    $bag['t_adv_matchlines'],
    $items,
    $bag['t_skill_builds'],
    $bag['t_starting_items'],
    $bag['t_wards'],
    $bag['t_runes'],
    $bag['t_objectives'],
    $chat,
    $bag['t_fantasy_points'],
    $bag['t_fantasy_awards'],
    $bag['t_new_players'],
    $players,
    $fixed,
    $update,
    $updated
  );
  $bag['t_items'] = $items;
  $bag['t_chat_report'] = $chat;
  return $bag;
}

$before = blank_bag();
$after = apply_bag($before, [], []);
check($after === $before, 'empty maps leave the insert payload unchanged');

[$after, $out] = capture(fn() => apply_bag(blank_bag(), [111 => 222], []));
check($after['t_matchlines'][0]['playerid'] === 222, 'matchlines smurf remapped', $after['t_matchlines']);
check($after['t_matchlines'][1]['playerid'] === '50', 'unmapped matchline id unchanged');
check($after['t_adv_matchlines'][0]['playerid'] === 222, 'adv_matchlines remapped');
check($after['t_items'][0]['playerid'] === 222, 'items remapped');
check($after['t_skill_builds'][0]['playerid'] === 222, 'skill builds remapped');
check($after['t_starting_items'][0]['playerid'] === 222, 'starting items remapped');
check($after['t_wards'][0]['playerid'] === 222, 'wards playerid remapped');
$wards = json_decode(stripslashes($after['t_wards'][0]['wards_log']), true);
check($wards[0]['destroyed_by'] === 222 && $wards[1]['destroyed_by'] === 50 && $wards[2]['destroyed_by'] === null, 'ward destroyed_by remapped', $wards);
check($after['t_runes'][0]['playerid'] === 222, 'runes remapped');
check($after['t_objectives'][0]['killer_playerid'] === 222 && $after['t_objectives'][1]['killer_playerid'] === null, 'objective killer remapped');
check($after['t_chat_report'][0]['playerid'] === 222, 'chat report remapped');
check($after['t_fantasy_points'][0]['playerid'] === 222 && $after['t_fantasy_awards'][0]['playerid'] === 222, 'fantasy ids remapped');
check($after['t_match']['players_c'] === [[222, 50], [70]], 'players_c remapped', $after['t_match']['players_c']);
check(isset($after['t_new_players'][222]) && $after['t_new_players'][222] === 'SmurfNick', 'new real account keeps pending nickname', $after['t_new_players']);
check(!isset($after['t_new_players'][111]), 'smurf id dropped from pending nicknames');
check($after['t_new_players'][50] === 'Known', 'unrelated pending nickname kept');
check(str_contains($out, 'Remapped '), 'remap is logged', $out);

$bag = blank_bag();
$bag['t_new_players'] = [111 => 'SmurfNick'];
$after = apply_bag($bag, [111 => 222], [222 => 'Fixed'], [222 => 'Already']);
check($after['t_matchlines'][0]['playerid'] === 222, 'stored id is the real account');
check($after['t_new_players'] === [], 'existing real account is not renamed without -n', $after['t_new_players']);

$bag = blank_bag();
$bag['t_new_players'] = [111 => 'SmurfNick'];
$after = apply_bag($bag, [111 => 222], [111 => 'Smurf Name', 222 => 'Real Name']);
check($after['t_new_players'] === [222 => 'Real Name'], 'fixed name uses remapped account id', $after['t_new_players']);

$bag = blank_bag();
$bag['t_matchlines'] = [['playerid' => 222]];
$bag['t_new_players'] = [222 => 'Api Name'];
$after = apply_bag($bag, [], [222 => 'Fixed'], [222 => 'Old'], [222 => 1], true);
check($after['t_new_players'][222] === 'Api Name', 'name_fixed skips substitution even with -n', $after['t_new_players']);

$bag = blank_bag();
$bag['t_matchlines'] = [['playerid' => 222]];
$bag['t_new_players'] = [222 => 'Api Name'];
$after = apply_bag($bag, [], [222 => 'Fixed'], [222 => 'Old'], [], true);
check($after['t_new_players'][222] === 'Fixed', '-n applies fixed name when it is not name_fixed');

$bag = blank_bag();
$bag['t_matchlines'] = [['playerid' => 222]];
$bag['t_new_players'] = [];
$after = apply_bag($bag, [], [222 => 'Fixed'], [222 => 'Old']);
check($after['t_new_players'] === [], 'stored nickname that does not need an update is skipped');

$bag = blank_bag();
$bag['t_new_players'] = [222 => 'Api Name'];
$after = apply_bag($bag, [], [222 => 'Fixed'], [222 => 'Old'], [], true, [222 => 'Api Name']);
check($after['t_new_players'] === [222 => 'Fixed'], 'direct pending row still takes the fixed name');

$bag = blank_bag();
$bag['t_matchlines'] = [
  ['playerid' => 111],
  ['playerid' => 222],
];
$bag['t_new_players'] = [];
[$after, $out] = capture(fn() => apply_bag($bag, [111 => 222], []));
check($after['t_matchlines'][0]['playerid'] === 222 && $after['t_matchlines'][1]['playerid'] === 222, 'both rows share the real id');
check(str_contains($out, 'more than one player'), 'collapsed roster is logged', $out);

$bag = blank_bag();
$bag['t_new_players'] = [111 => 'SmurfNick', 222 => 'RealNick'];
$after = apply_bag($bag, [111 => 222], []);
check($after['t_new_players'][222] === 'RealNick', 'pending nickname already queued for the real id wins', $after['t_new_players']);

if ($failures) {
  echo "\n$failures failed\n";
  exit(1);
}
echo "\nall passed\n";
exit(0);
