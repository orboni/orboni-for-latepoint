<?php

defined('ABSPATH') || exit;

/**
 * The processor's settings, kept where LatePoint keeps every processor's: in
 * its own settings table, saved by its own screen (LatePoint → Settings →
 * Payments, the "Crypto (Orboni)" processor) with its nonce. The keys and
 * signing secrets are among LatePoint's encrypted settings
 * (`latepoint_encrypted_settings`), as its own PayPal secret is.
 *
 * A live key and a test key, as LatePoint's own Stripe has a live and a
 * development connection: its payments "Environment" (Live, Development)
 * decides which one a new order is made with, the order keeps that mode, and
 * a session's own id decides which key reads it back. Each mode has its own
 * webhook endpoint in Orboni, so its own signing secret.
 */
class Orboni_LatePoint_Settings
{
    /** The processor's code in LatePoint: an order's and a transaction's `processor`. */
    public const PROCESSOR = 'orboni';

    /** The payment method's code: a cart's and a transaction's `payment_method`. */
    public const METHOD = 'crypto';

    public const SECRET_KEY = [
        'live' => '/^sk_live_[A-Za-z0-9]+$/',
        'test' => '/^sk_test_[A-Za-z0-9]+$/',
    ];

    public const WEBHOOK_SECRET = '/^whsec_[A-Za-z0-9]+$/';

    /** The keys and secrets, each a LatePoint setting of its own. */
    public const SECRETS = ['orboni_live_secret_key', 'orboni_live_webhook_secret', 'orboni_test_secret_key', 'orboni_test_webhook_secret'];

    /** The currency the processor asks prices in: LatePoint keeps only a currency symbol. */
    public const CURRENCY = 'orboni_currency';

    public const DEBUG = 'orboni_debug';

    /** LatePoint's own switch for the processor (Settings → Payments, its toggle). */
    public const ENABLED = 'enable_payment_processor_orboni';

    /**
     * The currencies Orboni takes a price in, and the decimals of each one's
     * smallest unit (ISO 4217): Orboni turns a price into dollars at the
     * rate of the day, the ECB's or the market's.
     */
    public const CURRENCIES = [
        'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CHF' => 2, 'PLN' => 2, 'CZK' => 2,
        'HUF' => 2, 'RON' => 2, 'DKK' => 2, 'SEK' => 2, 'NOK' => 2, 'ISK' => 0,
        'TRY' => 2, 'JPY' => 0, 'KRW' => 0, 'CNY' => 2, 'HKD' => 2, 'SGD' => 2,
        'INR' => 2, 'IDR' => 2, 'MYR' => 2, 'PHP' => 2, 'THB' => 2, 'ILS' => 2,
        'AUD' => 2, 'NZD' => 2, 'CAD' => 2, 'MXN' => 2, 'BRL' => 2, 'ZAR' => 2,
        'UAH' => 2, 'ARS' => 2, 'CLP' => 0, 'AED' => 2, 'SAR' => 2, 'TWD' => 2,
        'VND' => 0,
    ];

    /** Orboni's least payment is worth $1: checked here for a payment in dollars, by Orboni in any other currency. */
    public const MIN_CENTS = 100;

    /** What the settings screen is given in place of a saved key or secret: they never go back to the browser. */
    public const MASK = 'ORBONI_SAVED_KEY';

    /** One of the processor's settings as saved (decrypted by LatePoint), as a string on one line. */
    public static function saved($name)
    {
        $value = OsSettingsHelper::get_settings_value($name, '');

        return is_scalar($value) ? trim((string) $value, " \t\n\r\0\x0B") : '';
    }

    /** "test" while LatePoint's payments Environment is Development, "live" otherwise. */
    public static function mode()
    {
        return OsSettingsHelper::get_payments_environment() === LATEPOINT_PAYMENTS_ENV_DEV ? 'test' : 'live';
    }

    /** The secret key of a mode, the current one by default; '' while it is missing or not one. */
    public static function secret_key($mode = null)
    {
        $mode = $mode === 'test' || $mode === 'live' ? $mode : self::mode();
        $key = self::saved('orboni_'.$mode.'_secret_key');

        return preg_match(self::SECRET_KEY[$mode], $key) === 1 ? $key : '';
    }

    /** The key that can read a session: a cs_test_ session needs the test key, a cs_live_ one the live key. */
    public static function key_for_session($session_id)
    {
        return self::secret_key(strpos((string) $session_id, 'cs_test_') === 0 ? 'test' : 'live');
    }

    /** The signing secret of a mode; '' while it is missing or not one. */
    public static function webhook_secret($mode)
    {
        $secret = self::saved('orboni_'.$mode.'_webhook_secret');

        return preg_match(self::WEBHOOK_SECRET, $secret) === 1 ? $secret : '';
    }

    /** @return list<string> the signing secrets saved, live first */
    public static function webhook_secrets()
    {
        return array_values(array_filter([self::webhook_secret('live'), self::webhook_secret('test')]));
    }

    /** The "Debug Log" toggle. */
    public static function debug()
    {
        return self::saved(self::DEBUG) === 'on';
    }

    /** The currency prices are asked in: the processor's own setting, USD until it is chosen. */
    public static function currency()
    {
        $currency = strtoupper(self::saved(self::CURRENCY));

        return $currency !== '' ? $currency : 'USD';
    }

    /** Switched on under Payment Processors. */
    public static function enabled()
    {
        return OsPaymentsHelper::is_payment_processor_enabled(self::PROCESSOR);
    }

    /** A well-formed key for the current mode, and a currency Orboni takes: crypto can be offered. */
    public static function is_ready()
    {
        return self::secret_key() !== '' && self::supports_currency(self::currency());
    }

    public static function supports_currency($currency)
    {
        return isset(self::CURRENCIES[strtoupper((string) $currency)]);
    }

    public static function decimals($currency)
    {
        return self::CURRENCIES[strtoupper((string) $currency)] ?? 2;
    }

    /**
     * An amount (a decimal, as LatePoint keeps one: "45.0000") in the
     * currency's smallest unit, as Orboni takes it: 4500 for 45.00 EUR, 1500
     * for 1500 JPY.
     */
    public static function minor($amount, $currency)
    {
        return (int) round(((float) $amount) * (10 ** self::decimals($currency)));
    }

    /** An amount in the smallest unit back as LatePoint keeps one: "45.0000". */
    public static function decimal($minor, $currency)
    {
        return number_format(((int) $minor) / (10 ** self::decimals($currency)), 4, '.', '');
    }

    /** "12.50 EUR" for 1250 euro cents, "1500 JPY" for 1500 yen. */
    public static function format_minor($amount, $currency)
    {
        $decimals = self::decimals($currency);

        return number_format(((int) $amount) / (10 ** $decimals), $decimals, '.', '').' '.strtoupper((string) $currency);
    }

    /**
     * This site among others on the same Orboni project: in the idempotency
     * key and the session's metadata, so two sites' order 42 never meet.
     * The address as saved, not as filtered (a translation plugin gives
     * each language its own home address).
     */
    public static function site_key()
    {
        return substr(hash('sha256', untrailingslashit((string) get_option('home'))), 0, 12);
    }

    /** LatePoint → Settings → Payments. */
    public static function settings_url()
    {
        return admin_url('admin.php?page=latepoint&route_name=settings__payments');
    }

    /** The Orboni dashboard, for a link in the admin. */
    public static function dashboard_url()
    {
        return untrailingslashit((string) apply_filters('orboni_latepoint_api_url', 'https://orboni.com')).'/dashboard';
    }
}
