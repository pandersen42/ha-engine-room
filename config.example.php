<?php
/* Copy this file to config.php, beside api.php, and fill it in for your house.
   config.php holds your Home Assistant token, so keep it out of git (the
   .gitignore does) and out of any folder the web server shows as files.

   Every entity below is an example: use your own ids, from Home Assistant's
   Settings › Devices & services › Entities. Leave out any of the optional
   parts and the panels hide it. */

return [
  // Home Assistant's address as the web server sees it. An IP address is
  // safest: a NAS or container often can't resolve homeassistant.local.
  'url' => 'http://192.168.1.10:8123',

  // A long-lived access token: your Home Assistant profile › Security ›
  // Long-lived access tokens. It can do anything you can, which is why the
  // panels never see it and api.php passes on only what's listed here.
  'token' => 'paste-the-token-here',

  // Who may use the panels.
  'access' => [
    // Networks (or single addresses) allowed to use the panels.
    'networks' => ['192.168.1.0/24'],
    // Addresses inside those networks that may not: the web server itself,
    // for one, so nothing running on it can relay requests from outside.
    'deny' => [],
    // If a reverse proxy (nginx, say) passes requests to PHP, its address as
    // PHP sees it, and the header it puts the client's address in. Leave
    // proxies empty if PHP sees the browsers directly.
    'proxies' => [],
    'client_header' => 'X-Real-IP',
  ],

  // Lights and switches on the panel, in order. Key one by a name to show it
  // under that name in place of Home Assistant's. Switches have no dimmer.
  'lights' => [
    'light.living_room',
    'light.front_door',
    'switch.kitchen_light',
    'light.dining_table' => 'Dining Table',
  ],

  // Blinds: one slider each, by the name to show, moving one cover or
  // several together. Key a cover in a list by a name to give it a column of
  // its own as well, beside its group's, on the Operations panel; columns
  // follow the order listed here. The timetable under each comes from the
  // automations that open and close them.
  'blinds' => [
    'Living Room' => [
      'cover.living_room_left'  => 'Living Room Left',
      'cover.living_room_right' => 'Living Room Right',
    ],
    'Bedroom'     => 'cover.bedroom',
    'Kitchen'     => ['cover.kitchen_left', 'cover.kitchen_right'],
  ],

  // The thermostat, the modes the panel may set (heat, cool and off are the
  // panel's buttons), and the range of targets it may set.
  'thermostat' => [
    'entity' => 'climate.thermostat',
    'modes'  => ['heat', 'cool', 'off'],
    'min'    => 15,
    'max'    => 26,
  ],

  // A weather entity with daily and hourly forecasts.
  'weather' => 'weather.home',

  // ── Optional ──

  // Time-of-use electricity: an entity whose state is "on", "mid" or "off"
  // (the peak period now), and one whose state is the price now, with its
  // unit as unit_of_measurement (such as ¢/kWh).
  // 'electricity' => [
  //   'peak'  => 'input_text.electricity_peak',
  //   'price' => 'input_number.electricity_price',
  // ],

  // A UPS, through the Network UPS Tools or APC UPS Daemon integration.
  // Read only. Leave out any you don't have.
  // 'ups' => [
  //   'status'  => 'sensor.ups_status',          // in words, such as "Online"
  //   'code'    => 'sensor.ups_status_data',     // flags, such as "OL CHRG"
  //   'charge'  => 'sensor.ups_battery_charge',  // %
  //   'runtime' => 'sensor.ups_battery_runtime', // seconds
  //   'load'    => 'sensor.ups_load',            // %
  //   'voltage' => 'sensor.ups_input_voltage',
  //   'alarms'  => 'sensor.ups_alarms',
  // ],

  // Collection days: a sensor with one attribute per upcoming date
  // ("2027-01-05": "Garbage, Recycling"). Garbage, Recycling, GreenBin,
  // YardWaste and ChristmasTree get pictures; other items are shown by name.
  // 'pickups' => 'sensor.waste_collection',

  // Messages to show: sensors whose state is when the message was written
  // and whose "text" attribute is the message, such as a morning briefing an
  // automation writes. The news sensor may also have a "recent" attribute,
  // a list of earlier alerts.
  // 'dispatches' => [
  //   'briefing' => 'sensor.daily_briefing',
  //   'news'     => 'sensor.news_headline',
  // ],

  // A phone, through the Home Assistant companion app. Read only. Steps,
  // distance (in metres) and floors are today's counts, which the phone
  // starts again at midnight; the panels chart the last seven days.
  // 'phone' => [
  //   'battery'  => 'sensor.my_phone_battery_level',
  //   'charging' => 'sensor.my_phone_battery_state',
  //   'storage'  => 'sensor.my_phone_storage',
  //   'steps'    => 'sensor.my_phone_steps',
  //   'distance' => 'sensor.my_phone_distance',
  //   'floors'   => 'sensor.my_phone_floors_ascended',
  // ],

  // Where api.php keeps the blind automations it has read, for an hour. The
  // web server must be able to write here.
  // 'cache_dir' => __DIR__ . '/data',
];
