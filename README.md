# ETH Signal Server (PHP)

Built almost entirely through prompts with Claude Code — the AI wrote the code. My role: defining the strategy, the reliability and validation rules, writing the prompts and specifications, deploying and operating the server (SSH, FTP, cron) and testing in production.

A cron-driven signal server for **ETH/USDT 5-minute candles**. Every minute it pulls closed candles from the
**Binance REST API**, evaluates a rule-based RSI strategy, publishes signals and results to **Telegram**, and exposes
a protected **JSON feed** that client applications poll.

Plain PHP 7.4+ with the `curl` extension — no framework, no database. Designed to run on ordinary shared hosting.

Code comments, identifiers and Telegram messages are in Portuguese.

## Features

- Wilder RSI computed over the full candle series; signal rule = N same-colour candles + RSI beyond a threshold.
- Every signal is tracked to expiry (exit = close two candles later; a tie counts as a loss).
- Rolling hit rate of the last 300 expired signals with a **hysteresis state machine**
  (normal ⇄ cautious mode) that controls which signals are sent and the suggested position size.
- 24-hour volatility filter and configurable trading-hour ranges (ranges may cross midnight).
- Telegram: full messages in the private chat; channels/groups get only a daily summary (clients post their own images). Private commands (`/status`, `/placar`, `/relatorio`, `/pausar`, `/retomar`).
- JSON feed (`endpoint/eth-sinais.php`) protected by an `X-Api-Key` header, compared with `hash_equals`.
- Trade lock (`endpoint/eth-trava.php`): the first client to claim a signal gets it, so two machines never trade the same signal.

## Architecture

```
estrategia.php          Pure strategy core: RSI, signal detection, hit rate, state machine (no I/O)
monitor.php             Cron entry point: data fetch, signal lifecycle, Telegram, state and feed files
endpoint/eth-sinais.php Public JSON feed for clients (reads the feed file written by monitor.php)
endpoint/eth-trava.php  Trade lock: one client per signal (flock on a small JSON file, entries kept 3 days)
config.example.php      Configuration template (copy to config.php)
tests/run.php           Unit tests for estrategia.php (php tests/run.php)
```

### The cron cycle (once per minute)

1. **Single instance** — `flock(LOCK_EX | LOCK_NB)` on `data/monitor.lock`; an overlapping run exits immediately.
2. **Fetch with failover** — candles are requested from a list of Binance hosts in order; the first valid
   response wins. After N consecutive failures a single alert is sent, and another one when data comes back.
3. **Closed candles only** — the still-open candle is dropped; the run waits ~2 s after the minute so the
   exchange has closed the candle.
4. **Gap detection** — candles are indexed by open time. A signal needs three truly consecutive candles, and a
   signal whose exit candle exists while an intermediate candle is missing is marked `DESCARTADO` (discarded)
   and excluded from all statistics.
5. **Idempotency** — the last evaluated candle (`last_eval`) is persisted, so each candle is evaluated exactly
   once even if runs are skipped or delayed; signal IDs are `<candle open time>-<direction>` and are never
   emitted twice. Signals detected too late (past `max_delay_seconds`) are logged as missed instead of sent.
6. **Resolution** — open signals are resolved when their exit candle closes; the history CSV and the
   hit-rate state are updated.
7. **Atomic writes** — every state, history and feed file is written to `*.tmp` and then `rename()`d over the
   original, so readers (the feed endpoint, the next run) never see a half-written file.

The `data/` directory gets a deny-all `.htaccess` on first run; `config.php` and `data/` must live outside the
web root (only `endpoint/` is meant to be public).

## Command-line modes

```bash
php monitor.php                       # normal run (what cron calls every minute)
php monitor.php --test                # checks Telegram delivery and market-data access
php monitor.php --rebuild             # rebuilds the signal history from N days of candles
php monitor.php --dry                 # full live run: prints Telegram messages instead of sending them and
                                      # does not write state, history or feed (only the log)
php monitor.php --dry --klines=candles.json --now=1765400000
                                      # replays a saved candle file as if the clock were at --now (unix seconds);
                                      # keeps its own state in data_dir so consecutive calls form a simulation
```

`--klines` + `--now` make the whole cycle deterministic: a small driver script can replay days of candles
minute by minute and compare every message, feed entry and history row with an independent calculation.

## Validation

### Included in this repository: `tests/`

```bash
php tests/run.php        # plain PHP, no dependencies; exit code 1 if any check fails
```

Unit tests for the pure functions in `estrategia.php`, using synthetic candles and the example parameters
(no network, no files, no production settings):

- **Wilder RSI** against values worked out by hand for a short series.
- **Rolling hit rate**: 171 hits out of 300 gives exactly `57.0` and 174 gives exactly `58.0`
  (the floating-point bug below).
- **Hysteresis**: normal → cautious below the lower limit; cautious → normal at or above the upper limit;
  no change between the two.
- **RSI thresholds**: exactly at the limit vs. just above it (signal and cautious-mode extremes).
- **Missing candle**: a signal whose exit candle is missing is discarded and does not count in the hit rate;
  a gap inside the three signal candles produces no signal.
- **Result**: a tie counts as a loss.

### Done during development only (scripts not included)

- **Cross-check against an independent implementation.** The PHP strategy core was compared with
  expected values produced independently (signal count, wins/losses per day, rolling hit rate at a given
  date, state of the hysteresis machine). Any difference had to be explained signal by signal before continuing.
- **Full replay.** The real cron entry point was replayed minute by minute over ten days of candles
  (~2,800 runs via `--dry --klines --now`): every signal was emitted, resolved and recorded exactly as in the
  direct calculation, with zero differences and zero errors. The replay modes are still in `monitor.php`;
  the driver script and candle files were not kept.

### The floating-point bug

The rolling hit rate was computed as `hits / 300 * 100`. In IEEE-754 doubles
`171 / 300 * 100 = 56.99999999999999`, not `57` — so a threshold check like `>= 57` failed at the exact
boundary and the state machine stayed in the wrong state. The fix is to multiply first:
`hits * 100 / 300` gives exactly `57.0` (and `174 * 100 / 300 = 58.0`), because the integer product is exact
and the single division is correctly rounded. `tests/run.php` checks both boundary values.

## Running locally

```bash
cp config.example.php config.php     # fill in your Telegram token/chat id and an API key
php monitor.php --test               # verify Telegram + Binance access
php monitor.php --dry                # one full cycle without sending anything
```

Cron (every minute):

```
* * * * * /usr/bin/php /path/to/monitor.php >/dev/null 2>&1
```

For the feed, place `endpoint/eth-sinais.php` and `endpoint/eth-trava.php` in the same public folder, set `$base`
to the monitor directory in both and call them with the `X-Api-Key` header.
