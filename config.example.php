<?php
/**
 * Example configuration. Copy to config.php and fill in your own values.
 * config.php is git-ignored and must never be committed or be reachable from the web.
 * All strategy numbers below are generic placeholders, not tuned values.
 */
return [
    // ---------- Telegram ----------
    'telegram_token'         => 'YOUR_TELEGRAM_TOKEN',     // from @BotFather
    'telegram_chat_id'       => 'YOUR_TELEGRAM_CHAT_ID',   // private chat: commands and technical alerts
    'telegram_broadcast_ids' => [],                        // channel/group IDs that receive signals and results

    // ---------- JSON feed (endpoint/eth-sinais.php) ----------
    'api_key' => 'YOUR_API_KEY',                           // sent by clients in the X-Api-Key header
    // Extra keys for other people: they get a reduced feed (no strategy details). Delete a line to revoke.
    'api_keys_clientes' => [
        // 'client1' => 'THEIR_API_KEY',
    ],

    // ---------- Market data ----------
    'symbol'   => 'ETHUSDT',
    'timezone' => 'America/Sao_Paulo',
    'binance_hosts' => [                                   // tried in order (failover)
        'https://api.binance.com',
        'https://api1.binance.com',
        'https://data-api.binance.vision',
    ],

    // ---------- Strategies ----------
    'strategies' => [
        'principal' => [
            'enabled' => true,
            'label'   => 'Main (3 candles + RSI)',
            'rsi_period' => 14, 'rsi_high' => 70, 'rsi_low' => 30,
            'expiry_min' => 10,
        ],
        'rsi_cruzamento' => [
            'enabled' => false,
            'label'   => 'Optional: RSI crossing',
            'rsi_period' => 14, 'rsi_high' => 70, 'rsi_low' => 30,
            'expiry_min' => 10,
        ],
        'rsi_bollinger' => [
            'enabled' => false,
            'label'   => 'Optional: RSI + Bollinger',
            'rsi_period' => 14, 'rsi_high' => 70, 'rsi_low' => 30,
            'bb_period' => 20, 'bb_mult' => 2.0,
            'expiry_min' => 10,
        ],
    ],
    'max_delay_seconds' => 60,      // a signal is only valid up to N seconds after the candle closes
    'notify_missed'     => true,    // warn when a signal was missed because the cron ran late

    // ---------- Risk rule (hit rate of the last 300 expired signals, with hysteresis) ----------
    'regra_pausa' => [
        'pausa_abaixo'    => 50,    // normal → cautious mode below this hit rate (%)
        'volta_acima'     => 52,    // cautious → normal at or above this hit rate (%)
        'entrada_alta_se' => 55,    // hit rate at or above this → higher position size...
        'entrada_alta'    => 2,
        'entrada_baixa'   => 1,     // ...otherwise the lower one (% of balance)
    ],
    // Cautious mode: only extreme-RSI signals are sent, with a smaller position size.
    'modo_cauteloso' => ['rsi_alto' => 85, 'rsi_baixo' => 15, 'entrada' => 0.5],
    'historico_dias' => 30,         // days of candles used to build the signal history on first run

    // ---------- Virtual balance (paper tracking only) ----------
    'initial_balance' => 1000.0,
    'stake_percent'   => 1.0,
    'payout_percent'  => 85.0,

    // ---------- Daily limits (0 = off) ----------
    'day_stop_loss_percent'   => 0,
    'day_take_profit_percent' => 0,
    'max_consecutive_losses'  => 0,
    'pause_minutes'           => 30,

    // ---------- Reports ----------
    'score_every'       => 10,       // scoreboard every N resolved signals
    'daily_report_time' => '23:55',
    'target_hit_rate'   => 50.0,
    'backtest_hit_rate' => 50.0,

    // ---------- Filters ----------
    'trading_hours'          => [['09:00', '18:00']],   // by candle close time; null = 24h; ranges may cross midnight
    'max_change_24h_percent' => 10,                     // skip signals when |24h change| >= this (0 = off)

    // ---------- Alerts ----------
    'pre_alert'             => true,  // "possible signal next candle" heads-up
    'pre_alert_body_factor' => 1.0,
    'session_end_warn_min'  => 10,    // warning before each trading range ends (0 = off)

    // ---------- Runtime ----------
    'data_dir'        => __DIR__ . '/data',  // state, history and log (keep outside the web root)
    'cron_secret'     => 'YOUR_CRON_SECRET', // required only when the monitor is triggered by URL (?key=...)
    'binance_alert_after_failures' => 3,
];
