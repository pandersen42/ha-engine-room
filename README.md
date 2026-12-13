# Engine Room: Home Assistant panels for a wall screen

Two full-screen control panels for [Home Assistant](https://www.home-assistant.io/), each a single web
page, and the small PHP script they both talk to:

- **`index.html`, the Engine Room:** a steampunk console of brass gauges, levers, and lamps.
- **`lcars.html`, Operations:** the same controls in a science-fiction starship style.

Both show and control lights, blinds, and the thermostat, and show the weather and its forecast,
charts of the last day's temperatures, sunrise and sunset, and the times the blinds will next open and
close. Optional panels show a time-of-use electricity price, a UPS, collection days, messages such as a
morning briefing, and a phone's battery and walking.

Try the Operations page with made-up readings, with no Home Assistant and no PHP: open
`lcars.html?demo` in a browser.

## Why a PHP script?

A browser page that talks to Home Assistant directly needs a token, and a token can do anything its
user can. Here the token stays on the server, in `config.php`, and `api.php` asks Home Assistant on the
panels' behalf. It:

- passes on only the entities `config.php` lists, and carries out only four kinds of action on them
  (a light on, off, or dimmed; blinds to a position; a thermostat target; a thermostat mode), each
  checked against the list and its allowed range;
- answers only the networks `config.php` allows, and can refuse addresses inside them, such as the
  web server's own, so nothing on that machine can relay requests from outside;
- works behind a reverse proxy, trusting the client address it passes on only when the request comes
  from the proxy, and refusing requests that show signs of passing through another relay;
- refuses changes that don't come from the panel's own page. The page adds a header that another site
  can't send without the browser asking first, and the browser's `Sec-Fetch-Site` and `Origin` headers
  must say the request is from the same site, so a page elsewhere can't make a browser on your network
  move your blinds.

## The blinds' timetable

Under each blind, the panels show when it will next open and close. Nothing is set up for this:
`api.php` reads your automations and scripts through Home Assistant's configuration API, follows script
calls and `if`, `choose`, and `parallel` branches to find which covers each automation opens or closes,
and then works out the next week of time and sun triggers against their conditions (time, sun, state,
and `and`, `or`, and `not`). An automation with a trigger or condition it doesn't understand is left
out rather than guessed at. A change to an automation shows within an hour, as the list of automations
is kept that long in `data/`.

The configuration API needs a token from an administrator account.

## Setting it up

You need a web server with PHP 8.1 or later and its curl extension, on your home network. A NAS's web
server will do.

1. Copy this folder to the web server.
2. Copy `config.example.php` to `config.php` and fill it in: Home Assistant's address, a long-lived
   access token (your Home Assistant profile › Security), your home network, and your entities. Leave
   out any part you don't have, even lights or blinds, and the panels hide its mode. Time always shows.
3. Let the web server write to `data/` beside `api.php`, or set `cache_dir` in `config.php`.
4. Make sure the web server doesn't show `config.php` as a file. PHP runs it rather than showing it, but
   if PHP is ever switched off, a server could send it as text. Blocking it in the server's own settings
   is safest.
5. Open `index.html` or `lcars.html` from a browser on your home network.

To show a panel inside Home Assistant itself, add a Webpage card (or a dashboard panel) with its
address.

### Page options

| Option | Page | What it does |
|---|---|---|
| `?demo` | Operations | Made-up readings, with no `api.php` needed |
| `?fit` | Operations | Lays the panel out larger to fill a screen of its own |
| `?quiet` | Operations | Turns off the console sounds |

## What `api.php` answers

| Request | Answer |
|---|---|
| `GET api.php` | All the panel's readings, and which parts are set up |
| `GET api.php?forecast=1` | The daily and hourly forecasts |
| `GET api.php?history=climate`, `outdoor`, or `humidity` | The last 24 hours of that reading |
| `GET api.php?activity=1` | The phone's last seven days of walking |
| `GET api.php?schedule=1` | When each blind will next open and close, and by which automation |
| `POST api.php` with a JSON action | Carries out one allowed action (see the top of `api.php`) |

## Licence

MIT; see LICENSE. The Operations page's style is a fan homage to a television series' computer
screens, and isn't connected with or endorsed by its owners.
