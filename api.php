<?php
/* =====================================================================
   Home Assistant link for the Engine Room and Operations panels

   The panels never see the Home Assistant token: they ask this script,
   which asks Home Assistant on their behalf. It answers only the
   addresses config.php allows, passes on only the entities config.php
   lists, and carries out only the actions below, on those entities.

   GET                   -> the panel's readings
   GET ?forecast=1       -> the daily and hourly weather forecasts
   GET ?history=climate  -> the thermostat's last 24 hours
   GET ?history=outdoor  -> the outdoor temperature's last 24 hours
   GET ?history=humidity -> the indoor humidity's last 24 hours
   GET ?activity=1       -> the phone's steps, distance and floors climbed
                            for each of the last seven days
   GET ?schedule=1       -> when the automations next open and close each
                            blind, worked out from the automations themselves
   POST (JSON body)      -> carries out one allowed action:
     {"action": "light", "id": "light.front_door", "on": true, "brightness": 50}
       (the id can also be a switch, which takes no brightness)
     {"action": "blinds", "ids": ["cover.bedroom"], "position": 40}
       (position runs from 0, closed, to 100, open)
     {"action": "thermostat_target", "temperature": 21.5}
     {"action": "thermostat_mode", "mode": "heat"}

   Everything about the house is in config.php, beside this script; copy
   config.example.php to start one. See README.md.
   ===================================================================== */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function fail($status, $message) {
  http_response_code($status);
  echo json_encode(['error' => $message]);
  exit;
}

function asList($value) {
  return is_array($value) ? $value : ($value === null ? [] : [$value]);
}

/* ── Configuration ── */

$config = @include __DIR__ . '/config.php';
if (!is_array($config) || empty($config['url']) || empty($config['token'])) {
  fail(500, 'Cannot read config.php, or it has no url and token');
}

// Lights: a list of entity ids, any of them keyed by the name the panel
// should show in place of Home Assistant's.
$LIGHTS = [];      // entity id => name to show, or null for Home Assistant's
foreach ($config['lights'] ?? [] as $key => $value) {
  if (is_int($key)) $LIGHTS[$value] = null;
  else $LIGHTS[$key] = $value;
}
// Blinds: each panel slider by name, moving one cover or several together.
// A cover in a slider's list keyed by a name also gets a column of its own on
// the Operations panel, under that name.
$BLINDS = [];       // slider name => entity ids
$BLIND_NAMES = [];  // slider name => entity id => the name of its own column
foreach ($config['blinds'] ?? [] as $name => $covers) {
  $BLINDS[$name] = [];
  foreach (asList($covers) as $key => $value) {
    if (is_int($key)) $BLINDS[$name][] = $value;
    else {
      $BLINDS[$name][] = $key;
      $BLIND_NAMES[$name][$key] = $value;
    }
  }
}
$BLIND_IDS = $BLINDS ? array_merge(...array_values($BLINDS)) : [];
$THERMOSTAT = $config['thermostat']['entity'] ?? null;
$THERMOSTAT_MODES = $config['thermostat']['modes'] ?? ['heat', 'cool', 'off'];
$THERMOSTAT_MIN = $config['thermostat']['min'] ?? 15;
$THERMOSTAT_MAX = $config['thermostat']['max'] ?? 26;
$WEATHER = $config['weather'] ?? null;
$ELECTRICITY = $config['electricity'] ?? [];   // 'peak' and 'price'
$PICKUPS = $config['pickups'] ?? null;
$UPS = $config['ups'] ?? [];
$DISPATCHES = $config['dispatches'] ?? [];     // 'briefing' and 'news'
$PHONE = $config['phone'] ?? [];
$CACHE_DIR = $config['cache_dir'] ?? __DIR__ . '/data';
const SUN = 'sun.sun';
const UPS_NUMBERS = ['charge', 'runtime', 'load', 'voltage'];
const PHONE_ACTIVITY = ['steps', 'distance', 'floors'];
const ACTIVITY_DAYS = 7;

/* ── Who may ask ── */

// Whether an address is inside a network written as "192.168.1.0/24",
// "fd00::/8" or a single address.
function inNetwork($address, $network) {
  [$base, $bits] = array_pad(explode('/', $network, 2), 2, null);
  $a = @inet_pton($address);
  $b = @inet_pton($base);
  if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
  $bits = $bits === null ? strlen($a) * 8 : (int) $bits;
  $bytes = intdiv($bits, 8);
  if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
  $rest = $bits % 8;
  if ($rest === 0) return true;
  $mask = chr((0xff << (8 - $rest)) & 0xff);
  return (($a[$bytes] & $mask) === ($b[$bytes] & $mask));
}

function inAny($address, $networks) {
  foreach (asList($networks) as $network) if (inNetwork($address, $network)) return true;
  return false;
}

// The client's address: the connection's own, or, when the connection comes
// from a trusted reverse proxy, the address the proxy passes on in its header.
// A request carrying some other forwarding header has come through a relay the
// proxy doesn't know about, so it is refused.
function clientAddress($access) {
  $remote = $_SERVER['REMOTE_ADDR'] ?? '';
  if (!inAny($remote, $access['proxies'] ?? [])) return $remote;
  $header = $access['client_header'] ?? 'X-Real-IP';
  $key = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
  foreach (['HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED'] as $other) {
    if ($other !== $key && isset($_SERVER[$other])) return null;
  }
  $value = $_SERVER[$key] ?? '';
  // X-Forwarded-For lists every hop; the proxy adds the last.
  $hops = array_map('trim', explode(',', $value));
  return end($hops) ?: null;
}

function allowedClient($access) {
  $client = clientAddress($access);
  return $client !== null
    && inAny($client, $access['networks'] ?? [])
    && !inAny($client, $access['deny'] ?? []);
}

// A page on another site can make a browser on the home network send a POST,
// so a change must come from the panel's own page: the header it adds can't
// be sent cross-site without a preflight, and the browser says where it's from.
function fromPanelPage() {
  if (($_SERVER['HTTP_X_ENGINE_ROOM'] ?? '') !== '1') return false;
  if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin') return false;
  $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
  return $origin === null || parse_url($origin, PHP_URL_HOST) === parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
}

/* ── Home Assistant ── */

function haRequest($path, $payload = null) {
  global $config;
  $curl = curl_init(rtrim($config['url'], '/') . $path);
  $headers = ['Authorization: Bearer ' . $config['token']];
  $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5];
  if ($payload !== null) {
    $headers[] = 'Content-Type: application/json';
    $options[CURLOPT_POST] = true;
    $options[CURLOPT_POSTFIELDS] = json_encode($payload);
  }
  $options[CURLOPT_HTTPHEADER] = $headers;
  curl_setopt_array($curl, $options);
  $body = curl_exec($curl);
  if ($body === false || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
    fail(502, 'Home Assistant did not answer');
  }
  return json_decode($body, true);
}

// Fetches several paths ten at a time, as Home Assistant drops some of a
// larger crowd; a path that fails comes back as null.
function haRequests($paths) {
  global $config;
  if (count($paths) > 10) {
    $replies = [];
    foreach (array_chunk($paths, 10, true) as $chunk) $replies += haRequests($chunk);
    return $replies;
  }
  $multi = curl_multi_init();
  $curls = [];
  foreach ($paths as $key => $path) {
    $curl = curl_init(rtrim($config['url'], '/') . $path);
    curl_setopt_array($curl, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 5,
      CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $config['token']],
    ]);
    curl_multi_add_handle($multi, $curl);
    $curls[$key] = $curl;
  }
  do {
    curl_multi_exec($multi, $running);
    if ($running) curl_multi_select($multi);
  } while ($running);
  $replies = [];
  foreach ($curls as $key => $curl) {
    $ok = curl_getinfo($curl, CURLINFO_HTTP_CODE) === 200;
    $replies[$key] = $ok ? json_decode(curl_multi_getcontent($curl), true) : null;
    curl_multi_remove_handle($multi, $curl);
  }
  curl_multi_close($multi);
  return $replies;
}

/* ── Readings ── */

function readings() {
  global $LIGHTS, $BLINDS, $BLIND_NAMES, $THERMOSTAT, $THERMOSTAT_MIN, $THERMOSTAT_MAX, $WEATHER, $ELECTRICITY,
    $PICKUPS, $UPS, $DISPATCHES, $PHONE;
  $states = array_column(haRequest('/api/states'), null, 'entity_id');

  $lights = [];
  foreach ($LIGHTS as $id => $name) {
    $light = $states[$id] ?? null;
    $dimmable = !str_starts_with($id, 'switch.');
    $brightness = $light['attributes']['brightness'] ?? null;
    $on = ($light['state'] ?? null) === 'on';
    $lights[] = [
      'id'         => $id,
      'name'       => $name ?? $light['attributes']['friendly_name'] ?? $id,
      'available'  => in_array($light['state'] ?? null, ['on', 'off'], true),
      'on'         => $on,
      'dimmable'   => $dimmable,
      'brightness' => $dimmable ? ($brightness === null ? null : (int) round($brightness / 2.55)) : ($on ? 100 : null),
    ];
  }

  $blinds = [];
  foreach ($BLINDS as $name => $ids) {
    $members = [];
    foreach ($ids as $id) {
      $blind = $states[$id] ?? null;
      $members[] = [
        'id'        => $id,
        'name'      => $BLIND_NAMES[$name][$id] ?? null,   // of its own column, if it has one
        'available' => in_array($blind['state'] ?? null, ['open', 'closed', 'opening', 'closing'], true),
        'position'  => $blind['attributes']['current_position'] ?? null,
      ];
    }
    $blinds[] = ['name' => $name, 'members' => $members];
  }

  $climate = $states[$THERMOSTAT ?? ''] ?? ['state' => 'unavailable', 'attributes' => []];
  $weather = $states[$WEATHER ?? ''] ?? ['state' => 'unavailable', 'attributes' => []];
  $peak = $ELECTRICITY['peak'] ?? null;
  $price = $ELECTRICITY['price'] ?? null;

  // The sensor lists each upcoming collection as an attribute named by its
  // date, with the items as a comma-separated list.
  $pickups = [];
  foreach ($PICKUPS ? $states[$PICKUPS]['attributes'] ?? [] : [] as $date => $items) {
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && is_string($items)) {
      $pickups[] = ['date' => $date, 'items' => array_map('trim', explode(',', $items))];
    }
  }

  return [
    // Which of the optional parts config.php sets up; the panels hide the rest.
    'panels' => [
      'lights'      => (bool) $LIGHTS,
      'climate'     => (bool) $THERMOSTAT,
      'weather'     => (bool) $WEATHER,
      'blinds'      => (bool) $BLINDS,
      'electricity' => (bool) ($peak || $price || $UPS),
      'ups'         => (bool) $UPS,
      'pickups'     => (bool) $PICKUPS,
      'dispatches'  => (bool) $DISPATCHES,
      'phone'       => (bool) $PHONE,
    ],
    'lights' => $lights,
    'blinds' => $blinds,
    'climate' => [
      'mode'     => $climate['state'],
      'action'   => $climate['attributes']['hvac_action'] ?? null,
      'current'  => $climate['attributes']['current_temperature'] ?? null,
      'target'   => $climate['attributes']['temperature'] ?? null,
      'humidity' => $climate['attributes']['current_humidity'] ?? null,
      'preset'   => $climate['attributes']['preset_mode'] ?? null,
      'min'      => $THERMOSTAT_MIN,
      'max'      => $THERMOSTAT_MAX,
    ],
    'weather' => [
      'condition'   => $weather['state'],
      'temperature' => $weather['attributes']['temperature'] ?? null,
      'unit'        => $weather['attributes']['temperature_unit'] ?? '',
      'humidity'    => $weather['attributes']['humidity'] ?? null,
      'pressure'    => $weather['attributes']['pressure'] ?? null,
      'wind'        => $weather['attributes']['wind_speed'] ?? null,
      'windUnit'    => $weather['attributes']['wind_speed_unit'] ?? '',
    ],
    'electricity' => [
      'peak'  => $peak ? $states[$peak]['state'] ?? null : null,
      'price' => $price && is_numeric($states[$price]['state'] ?? null) ? (float) $states[$price]['state'] : null,
      'unit'  => $price ? $states[$price]['attributes']['unit_of_measurement'] ?? '' : '',
    ],
    'pickups' => $pickups,
    'ups' => upsReadings($states),
    'dispatches' => dispatches($states),
    'phone' => phoneReadings($states),
    'sun' => [
      'rising'  => $states[SUN]['attributes']['next_rising'] ?? null,
      'setting' => $states[SUN]['attributes']['next_setting'] ?? null,
      'height'  => $states[SUN]['attributes']['elevation'] ?? null,
      'bearing' => $states[SUN]['attributes']['azimuth'] ?? null,
    ],
  ];
}

// Each UPS sensor's state, a number where it should be one, and null when
// Home Assistant has none.
function upsReadings($states) {
  global $UPS;
  $ups = [];
  foreach (['status', 'code', 'charge', 'runtime', 'load', 'voltage', 'alarms'] as $key) {
    $state = isset($UPS[$key]) ? $states[$UPS[$key]]['state'] ?? null : null;
    if (in_array($state, [null, '', 'unknown', 'unavailable'], true)) $ups[$key] = null;
    elseif (in_array($key, UPS_NUMBERS, true)) $ups[$key] = is_numeric($state) ? (float) $state : null;
    else $ups[$key] = $state;
  }
  return $ups;
}

// The briefing and the latest news alert, each with its text and when it was
// written, or null when Home Assistant has none. Each sensor's state is when
// it was written and its "text" attribute the message; the news sensor's
// "recent" attribute, if any, lists the alerts lately told.
function dispatches($states) {
  global $DISPATCHES;
  $message = function ($id) use ($states) {
    if (!$id) return null;
    $text = trim((string) ($states[$id]['attributes']['text'] ?? ''));
    $time = $states[$id]['state'] ?? '';
    return $text === '' || strtotime($time) === false ? null : ['text' => $text, 'time' => $time];
  };
  $newsId = $DISPATCHES['news'] ?? null;
  $news = $message($newsId);
  if ($news !== null) {
    $recent = $states[$newsId]['attributes']['recent'] ?? [];
    $news['recent'] = array_values(array_filter(
      is_array($recent) ? $recent : [],
      fn($item) => is_string($item) && trim($item) !== ''
    ));
  }
  return ['briefing' => $message($DISPATCHES['briefing'] ?? null), 'news' => $news];
}

// The phone's battery, storage and today's activity, each null when Home
// Assistant has none, and when the phone last reported its battery.
function phoneReadings($states) {
  global $PHONE;
  $phone = [];
  foreach (['battery', 'charging', 'storage', 'steps', 'distance', 'floors'] as $key) {
    $state = isset($PHONE[$key]) ? $states[$PHONE[$key]]['state'] ?? null : null;
    if ($key === 'charging') $phone[$key] = in_array($state, [null, '', 'unknown', 'unavailable'], true) ? null : $state;
    else $phone[$key] = is_numeric($state) ? (float) $state : null;
  }
  $phone['updated'] = isset($PHONE['battery']) ? $states[$PHONE['battery']]['last_updated'] ?? null : null;
  return $phone;
}

function forecastOf($type) {
  global $WEATHER;
  if (!$WEATHER) return [];
  $response = haRequest('/api/services/weather/get_forecasts?return_response', [
    'entity_id' => $WEATHER,
    'type'      => $type,
  ]);
  return $response['service_response'][$WEATHER]['forecast'] ?? [];
}

function forecast() {
  $days = [];
  foreach (forecastOf('daily') as $day) {
    $days[] = [
      'date'      => $day['datetime'] ?? null,
      'condition' => $day['condition'] ?? null,
      'high'      => $day['temperature'] ?? null,
      'low'       => $day['templow'] ?? null,
      'rain'      => $day['precipitation_probability'] ?? null,
    ];
  }
  $hours = [];
  foreach (forecastOf('hourly') as $hour) {
    $hours[] = [
      'time'        => $hour['datetime'] ?? null,
      'condition'   => $hour['condition'] ?? null,
      'temperature' => $hour['temperature'] ?? null,
      'rain'        => $hour['precipitation_probability'] ?? null,
    ];
  }
  return ['days' => $days, 'hours' => $hours];
}

// An entity's attributes over the last day, one entry for each change to them.
function history($entity, $fields) {
  if (!$entity) return ['points' => []];
  $start = gmdate('Y-m-d\TH:i:s\Z', time() - 86400);
  $points = [];
  $last = null;
  foreach (haRequest("/api/history/period/$start?filter_entity_id=" . rawurlencode($entity))[0] ?? [] as $state) {
    $values = [];
    foreach ($fields as $name => $attribute) {
      $value = $state['attributes'][$attribute] ?? null;
      $values[$name] = is_numeric($value) ? (float) $value : null;
    }
    if ($values === $last) continue;
    $points[] = ['time' => $state['last_updated'] ?? $state['last_changed'] ?? null] + $values;
    $last = $values;
  }
  return ['points' => $points];
}

// The phone's steps, distance and floors for each of the last seven days,
// today last and so far. Each count climbs through the day and starts again
// at midnight, so a day's total is the most it reached; a day the phone sent
// nothing is null.
function activity() {
  global $PHONE;
  $zone = new DateTimeZone(haRequest('/api/config')['time_zone']);
  $today = new DateTimeImmutable('today', $zone);
  $first = $today->modify('-' . (ACTIVITY_DAYS - 1) . ' days');
  $days = [];
  for ($day = $first; $day <= $today; $day = $day->modify('+1 day')) {
    $days[$day->format('Y-m-d')] = ['date' => $day->format('Y-m-d')] + array_fill_keys(PHONE_ACTIVITY, null);
  }
  $keys = [];   // entity id => activity key
  foreach (PHONE_ACTIVITY as $key) if (isset($PHONE[$key])) $keys[$PHONE[$key]] = $key;
  if (!$keys) return ['days' => array_values($days)];
  // Without an end, Home Assistant gives only the first day.
  $start = rawurlencode($first->format(DATE_ATOM));
  $end = rawurlencode((new DateTimeImmutable('now', $zone))->format(DATE_ATOM));
  $replies = haRequest("/api/history/period/$start?end_time=$end&filter_entity_id="
    . implode(',', array_map('rawurlencode', array_keys($keys))) . '&minimal_response&no_attributes');
  foreach ($replies as $states) {
    // Only the first entry carries the entity's id. It is the count when the
    // week began, which belongs to the day before, so it is passed over.
    $key = $keys[$states[0]['entity_id'] ?? ''] ?? null;
    if ($key === null) continue;
    foreach (array_slice($states, 1) as $state) {
      $value = $state['state'] ?? null;
      $time = strtotime($state['last_changed'] ?? '');
      if (!is_numeric($value) || $time === false) continue;
      $date = (new DateTimeImmutable('@' . $time))->setTimezone($zone)->format('Y-m-d');
      if (isset($days[$date])) $days[$date][$key] = max($days[$date][$key] ?? 0, (float) $value);
    }
  }
  return ['days' => array_values($days)];
}

/* ── The blinds' timetable ──
   Worked out from the automations themselves, so it follows any change made
   in Home Assistant. Only time and sun triggers are understood, and time,
   sun, state, and/or/not conditions: an automation with any other kind of
   condition is left out rather than guessed at, and a state condition is
   judged by the entity's state now. */

// "08:00", "08:00:00" or "-00:15:00" as seconds, or null for anything else.
function seconds($text) {
  if (is_int($text)) return $text;
  if (!is_string($text) || !preg_match('/^(-)?(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $text, $m)) return null;
  $seconds = $m[2] * 3600 + $m[3] * 60 + (int) ($m[4] ?? 0);
  return $m[1] ? -$seconds : $seconds;
}

// Each cover an action list opens or closes, following script calls.
function coverMoves($actions, &$scripts, $depth = 0) {
  $moves = [];
  if (!is_array($actions) || $depth > 3) return $moves;
  foreach ($actions as $item) {
    if (!is_array($item) || ($item['enabled'] ?? true) === false) continue;
    $action = $item['action'] ?? $item['service'] ?? null;
    if (is_string($action) && str_starts_with($action, 'script.') && $action !== 'script.turn_on') {
      $id = substr($action, 7);
      if (!array_key_exists($id, $scripts)) {
        $scripts[$id] = haRequests(['/api/config/script/config/' . rawurlencode($id)])[0];
      }
      array_push($moves, ...coverMoves($scripts[$id]['sequence'] ?? [], $scripts, $depth + 1));
    } elseif (in_array($action, ['cover.open_cover', 'cover.close_cover', 'cover.set_cover_position'], true)) {
      $position = $item['data']['position'] ?? null;
      $direction = $action === 'cover.open_cover' || ($action === 'cover.set_cover_position' && $position > 0)
        ? 'open' : 'close';
      $ids = $item['target']['entity_id'] ?? $item['data']['entity_id'] ?? $item['entity_id'] ?? null;
      foreach (asList($ids) as $id) $moves[] = [$id, $direction];
    } else {
      // Branches: if/then/else, choose, sequence, parallel and the like.
      array_push($moves, ...coverMoves($item, $scripts, $depth));
    }
  }
  return $moves;
}

// Whether a condition holds at a moment: true, false, or null if not understood.
function holds($condition, $moment, $sun, $states) {
  if (($condition['enabled'] ?? true) === false) return true;
  switch ($condition['condition'] ?? null) {
    case 'and':
    case 'or':
    case 'not':
      $results = array_map(fn($c) => holds($c, $moment, $sun, $states), asList($condition['conditions'] ?? []));
      if (in_array(null, $results, true)) return null;
      return match ($condition['condition']) {
        'and' => !in_array(false, $results, true),
        'or'  => in_array(true, $results, true),
        'not' => !in_array(true, $results, true),
      };

    case 'time':
      if (isset($condition['weekday'])
        && !in_array(strtolower($moment->format('D')), asList($condition['weekday']), true)) return false;
      $now = seconds($moment->format('H:i:s'));
      $after = isset($condition['after']) ? seconds($condition['after']) : null;
      $before = isset($condition['before']) ? seconds($condition['before']) : null;
      if ((isset($condition['after']) && $after === null) || (isset($condition['before']) && $before === null)) return null;
      if ($after !== null && $before !== null && $before < $after) return $now >= $after || $now < $before;
      return ($after === null || $now >= $after) && ($before === null || $now < $before);

    case 'sun':
      foreach (['after', 'before'] as $side) {
        if (isset($condition[$side]) && !isset($sun[$condition[$side]])) return null;
        if (isset($condition["{$side}_offset"]) && seconds($condition["{$side}_offset"]) === null) return null;
      }
      $at = fn($event, $offset) => $sun[$event] + seconds($offset);
      $time = $moment->getTimestamp();
      $after = isset($condition['after']) ? $time > $at($condition['after'], $condition['after_offset'] ?? 0) : null;
      $before = isset($condition['before']) ? $time < $at($condition['before'], $condition['before_offset'] ?? 0) : null;
      // After sunset and before sunrise spans midnight.
      if (($condition['after'] ?? null) === 'sunset' && ($condition['before'] ?? null) === 'sunrise') return $after || $before;
      return $after !== false && $before !== false;

    case 'state':
      $wanted = array_map('strval', asList($condition['state'] ?? null));
      foreach (asList($condition['entity_id'] ?? null) as $id) {
        if (!in_array($states[$id]['state'] ?? null, $wanted, true)) return false;
      }
      return true;

    default:
      return null;
  }
}

// The automations that move covers, with the moves they make. Reading every
// automation takes Home Assistant several seconds, so the list is kept for an
// hour in the cache folder (config.php's cache_dir, which the web server must
// be able to write); a change to an automation shows within that.
function blindAutomations($states) {
  global $CACHE_DIR;
  $cache = $CACHE_DIR . '/blind-automations.json';
  if (!is_dir($CACHE_DIR)) @mkdir($CACHE_DIR, 0775, true);
  $saved = json_decode(@file_get_contents($cache) ?: 'null', true);
  if (is_array($saved) && ($saved['until'] ?? 0) > time()) return $saved['automations'];

  $paths = [];
  foreach ($states as $id => $state) {
    if (str_starts_with($id, 'automation.') && isset($state['attributes']['id'])) {
      $paths[$id] = '/api/config/automation/config/' . rawurlencode($state['attributes']['id']);
    }
  }
  $replies = haRequests($paths);
  $scripts = [];
  $automations = [];
  foreach ($replies as $id => $automation) {
    $moves = coverMoves($automation['actions'] ?? $automation['action'] ?? [], $scripts);
    if (!$moves) continue;
    $automations[$id] = [
      'alias'      => $automation['alias'] ?? '',
      'triggers'   => asList($automation['triggers'] ?? $automation['trigger'] ?? []),
      'conditions' => asList($automation['conditions'] ?? $automation['condition'] ?? []),
      'moves'      => $moves,
    ];
  }
  // Keep a list only if nothing was missed.
  if (!in_array(null, $replies, true) && !in_array(null, $scripts, true)) {
    @file_put_contents($cache, json_encode(['until' => time() + 3600, 'automations' => $automations]));
  }
  return $automations;
}

function schedule() {
  global $BLINDS, $BLIND_IDS;
  $ha = haRequest('/api/config');
  $zone = new DateTimeZone($ha['time_zone']);
  $states = array_column(haRequest('/api/states'), null, 'entity_id');

  $now = new DateTimeImmutable('now', $zone);
  $today = $now->setTime(0, 0);
  $events = []; // cover => [[time, direction, automation], ...]
  foreach (blindAutomations($states) as $id => $automation) {
    if (($states[$id]['state'] ?? null) !== 'on') continue;
    $found = [];
    for ($day = 0; $day <= 7; $day++) {
      $date = $today->modify("$day days");
      $info = date_sun_info($date->setTime(12, 0)->getTimestamp(), $ha['latitude'], $ha['longitude']);
      $sun = ['sunrise' => $info['sunrise'], 'sunset' => $info['sunset']];
      foreach ($automation['triggers'] as $trigger) {
        if (($trigger['enabled'] ?? true) === false) continue;
        $kind = $trigger['trigger'] ?? $trigger['platform'] ?? null;
        $moments = [];
        if ($kind === 'time') {
          foreach (asList($trigger['at'] ?? null) as $at) {
            $offset = seconds($at);
            if ($offset !== null) $moments[] = $date->setTime(0, 0, $offset);
          }
        } elseif ($kind === 'sun' && isset($sun[$trigger['event'] ?? ''])) {
          $offset = seconds($trigger['offset'] ?? 0);
          if ($offset !== null) $moments[] = $date->setTimestamp($sun[$trigger['event']] + $offset);
        }
        foreach ($moments as $moment) {
          $results = array_map(fn($c) => holds($c, $moment, $sun, $states), $automation['conditions']);
          if (in_array(null, $results, true)) continue 4; // not understood: leave the automation out
          if (!in_array(false, $results, true)) $found[] = $moment;
        }
      }
    }
    foreach ($found as $moment) {
      foreach ($automation['moves'] as [$cover, $direction]) {
        $events[$cover][] = [$moment, $direction, $automation['alias'] ?? ''];
      }
    }
  }

  // Closing a closed blind changes nothing, so starting from where each blind
  // is now, a close counts only once it is open, and an open once it is closed.
  $next = [];
  foreach ($events as $cover => $list) {
    usort($list, fn($a, $b) => $a[0] <=> $b[0]);
    $position = $states[$cover]['attributes']['current_position'] ?? null;
    $last = $position === 0 ? 'close' : ($position === 100 ? 'open' : null);
    foreach ($list as [$moment, $direction, $alias]) {
      if ($moment <= $now || $direction === $last) continue;
      $last = $direction;
      if (!isset($next[$cover][$direction])) {
        $next[$cover][$direction] = ['time' => $moment->format(DATE_ATOM), 'by' => $alias];
      }
    }
  }

  $blinds = [];
  foreach ($BLINDS as $name => $ids) {
    $times = ['open' => null, 'close' => null];
    foreach ($ids as $id) {
      foreach (['open', 'close'] as $direction) {
        $time = $next[$id][$direction] ?? null;
        if ($time && (!$times[$direction] || strtotime($time['time']) < strtotime($times[$direction]['time']))) {
          $times[$direction] = $time;
        }
      }
    }
    $blinds[] = ['name' => $name] + $times;
  }
  // Each panel blind on its own too, for a panel that shows them singly.
  $covers = [];
  foreach ($BLIND_IDS as $id) {
    $covers[$id] = ['open' => $next[$id]['open'] ?? null, 'close' => $next[$id]['close'] ?? null];
  }
  return ['blinds' => $blinds, 'covers' => (object) $covers];
}

/* ── Actions ── */

function carryOut($request) {
  global $LIGHTS, $BLIND_IDS, $THERMOSTAT, $THERMOSTAT_MODES, $THERMOSTAT_MIN, $THERMOSTAT_MAX;
  switch ($request['action'] ?? null) {
    case 'light':
      $id = $request['id'] ?? null;
      if (!is_string($id) || !array_key_exists($id, $LIGHTS)) fail(403, 'That light is not on the panel');
      $on = $request['on'] ?? null;
      if (!is_bool($on)) fail(400, 'Unexpected light state');
      $domain = explode('.', $id)[0];
      if (!$on) {
        haRequest("/api/services/$domain/turn_off", ['entity_id' => $id]);
        return;
      }
      $payload = ['entity_id' => $id];
      if (isset($request['brightness'])) {
        if ($domain !== 'light') fail(400, 'That switch has no brightness');
        $brightness = $request['brightness'];
        if (!is_int($brightness) || $brightness < 1 || $brightness > 100) fail(400, 'Unexpected brightness');
        $payload['brightness_pct'] = $brightness;
      }
      haRequest("/api/services/$domain/turn_on", $payload);
      return;

    case 'blinds':
      $ids = $request['ids'] ?? null;
      if (!is_array($ids) || !$ids || !array_is_list($ids)) fail(400, 'Unexpected blinds');
      foreach ($ids as $id) {
        if (!in_array($id, $BLIND_IDS, true)) fail(403, 'That blind is not on the panel');
      }
      $position = $request['position'] ?? null;
      if (!is_int($position) || $position < 0 || $position > 100) fail(400, 'Unexpected position');
      haRequest('/api/services/cover/set_cover_position', ['entity_id' => $ids, 'position' => $position]);
      return;

    case 'thermostat_target':
      if (!$THERMOSTAT) fail(403, 'There is no thermostat on the panel');
      $temperature = $request['temperature'] ?? null;
      if (!is_int($temperature) && !is_float($temperature)) fail(400, 'Unexpected temperature');
      if ($temperature < $THERMOSTAT_MIN || $temperature > $THERMOSTAT_MAX || fmod($temperature * 2, 1) !== 0.0) {
        fail(400, 'Temperature out of range');
      }
      haRequest('/api/services/climate/set_temperature', ['entity_id' => $THERMOSTAT, 'temperature' => $temperature]);
      return;

    case 'thermostat_mode':
      if (!$THERMOSTAT) fail(403, 'There is no thermostat on the panel');
      $mode = $request['mode'] ?? null;
      if (!in_array($mode, $THERMOSTAT_MODES, true)) fail(403, 'That mode is not on the panel');
      haRequest('/api/services/climate/set_hvac_mode', ['entity_id' => $THERMOSTAT, 'hvac_mode' => $mode]);
      return;
  }
  fail(403, 'That action is not on the panel');
}

/* ── The request ── */

if (!allowedClient($config['access'] ?? [])) fail(403, 'The panel answers only on the home network');

// The charts the panels can ask for: each names an entity and the attributes
// to chart from it.
$HISTORIES = [
  'climate'  => [$THERMOSTAT, ['current' => 'current_temperature', 'target' => 'temperature']],
  'outdoor'  => [$WEATHER, ['current' => 'temperature']],
  'humidity' => [$THERMOSTAT, ['current' => 'current_humidity']],
];

switch ($_SERVER['REQUEST_METHOD'] ?? 'GET') {
  case 'GET':
    $chart = $HISTORIES[$_GET['history'] ?? ''] ?? null;
    $reply = isset($_GET['forecast']) ? forecast()
      : (isset($_GET['activity']) ? activity()
      : (isset($_GET['schedule']) ? schedule()
      : ($chart ? history(...$chart) : readings())));
    echo json_encode($reply, JSON_UNESCAPED_UNICODE);
    break;

  case 'POST':
    if (!fromPanelPage()) fail(403, 'Changes must come from the panel page');
    $request = json_decode(file_get_contents('php://input'), true);
    if (!is_array($request)) fail(400, 'Unexpected request');
    carryOut($request);
    echo json_encode(['ok' => true]);
    break;

  default:
    fail(405, 'Method not allowed');
}
