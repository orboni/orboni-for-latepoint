<?php

defined('ABSPATH') || exit;

/**
 * An order's page at Orboni. LatePoint's booking form chooses the payment
 * method and turns the customer's cart into an order intent; when the
 * customer confirms, LatePoint asks each processor to take the payment
 * before it saves the order. Crypto's answer ({@see Orboni_LatePoint_Processor::process()})
 * refuses there what it cannot take, before anything is saved, and
 * otherwise opens the page with {@see page_for_intent()} and lets LatePoint
 * save the order unpaid, as it saves one paid later. The order's "Pay with
 * crypto" link comes to {@see payment_page()}; the order then follows what is
 * paid ({@see Orboni_LatePoint_Orders}).
 */
class Orboni_LatePoint_Checkout
{
    /**
     * Time a payment page must still have to be reused when the customer
     * opens it again: less, and they get a new one. A page Orboni still calls
     * open may be past its time (held open while a network cannot be read).
     */
    public const REUSE_MIN_SECONDS = 300;

    /**
     * The routes that make pages, limited by visitor
     * (`orboni_latepoint_limits`): `visitor`, the tries to make a payment page
     * (a crypto booking sent, a new page from the pay link) a visitor may make
     * in `window` seconds, made or refused; `open`, the crypto bookings of a
     * visitor that may hold their time at once while their page is open.
     */
    public const LIMITS = ['visitor' => 20, 'window' => 600, 'open' => 3];

    /** The intent's `other_data` key that keeps its page until LatePoint has saved its order. */
    public const INTENT_DATA = 'orboni';

    /**
     * @var array<int, array<string, mixed>> the page made or reused for an intent in this request
     *                                       (its id, url, amount, expiry): kept on the order once LatePoint has saved it
     */
    private static $made = [];

    /**
     * The page for an intent LatePoint is turning into an order: the one
     * made for it earlier (a conversion that did not finish) when it is open
     * for the same amount and details, or a new one. Kept on the intent until
     * LatePoint has saved the order ({@see made()}).
     *
     * @return string|WP_Error the page's address; or why not, as a code of {@see refusal()}
     */
    public static function page_for_intent(OsOrderIntentModel $intent)
    {
        $currency = Orboni_LatePoint_Settings::currency();
        if (! Orboni_LatePoint_Settings::supports_currency($currency)) {
            return self::refused('currency', $currency);
        }
        $mode = Orboni_LatePoint_Settings::mode();
        $key = Orboni_LatePoint_Settings::secret_key($mode);
        if ($key === '' || ! Orboni_LatePoint_Settings::enabled()) {
            return self::refused('unavailable');
        }
        $amount = Orboni_LatePoint_Settings::minor((float) $intent->charge_amount, $currency);
        if ($amount <= 0) {
            return self::refused('closed');
        }
        if ($currency === 'USD' && $amount < Orboni_LatePoint_Settings::MIN_CENTS) {
            return self::refused('minimum_usd');
        }

        $kept = self::intent_data($intent);
        if ((string) $intent->booking_form_page_url === '' && ($kept['page'] ?? '') === '') {
            // LatePoint before 5.1.6 keeps no page for the intent: the one the booking form posts from.
            $page = (string) preg_replace('/#.*$/s', '', (string) wp_get_raw_referer());
            if ($page !== '' && wp_validate_redirect($page, '') !== '') {
                $kept['page'] = $page;
                self::keep_intent_data($intent, $kept);
            }
        }
        $body = self::session_body($intent, $amount, $currency);
        $priced = self::priced($amount, $currency, $body);
        $existing = (string) ($kept['session'] ?? '');
        $previous = null;
        if ($existing !== '') {
            // The page an earlier try made for this intent (a conversion that did not finish), as it is now.
            $previous_key = Orboni_LatePoint_Settings::key_for_session($existing);
            $previous = $previous_key !== '' ? (new Orboni_LatePoint_Api($previous_key))->get_session($existing) : null;
            if (is_wp_error($previous) && ! self::not_found($previous)) {
                Orboni_LatePoint_Log::error(sprintf('Intent %d: could not read session %s, so no new one is made: %s', (int) $intent->id, $existing, $previous->get_error_message()));

                return self::refused('unavailable');
            }
            // Open with more than five minutes left, or with a coin chosen on it (the customer may be paying it), whatever time it has left.
            if (($kept['priced'] ?? '') === $priced && ($kept['mode'] ?? '') === $mode && (self::reusable($previous) || self::picked($previous))
                && (string) ($previous['client_reference_id'] ?? '') === (string) (int) $intent->id) {
                self::$made[(int) $intent->id] = $kept + ['url' => (string) $previous['url'], 'new' => false];
                Orboni_LatePoint_Log::info(sprintf('Intent %d: session %s reused.', (int) $intent->id, $existing));

                return (string) $previous['url'];
            }
        }

        // Each try to make a page counts, made or refused by Orboni; and a visitor holds only so many times at once.
        if (! self::allowed()) {
            return self::refused('busy');
        }
        if (self::open_holds() >= self::limits()['open']) {
            return self::refused('holding');
        }
        $attempt = (int) ($kept['attempt'] ?? 0) + 1;
        $api = new Orboni_LatePoint_Api($key);
        $token = (string) $intent->intent_key;
        $session = $api->create_session($body, self::idempotency_key((int) $intent->id, $token, $amount, $currency, $attempt));
        // A lost try was sent with other details: Orboni refuses the key for them, and a new one is taken.
        if (is_wp_error($session) && self::error_type($session) === 'idempotency_error' && (int) (($session->get_error_data())['status'] ?? 0) === 400) {
            $attempt++;
            $session = $api->create_session($body, self::idempotency_key((int) $intent->id, $token, $amount, $currency, $attempt));
        }
        $refusal = self::session_refusal($session, 'Intent '.(int) $intent->id);
        if ($refusal !== null) {
            return $refusal;
        }

        $sessions = array_values(array_filter((array) ($kept['sessions'] ?? []), 'is_string'));
        $sessions[] = (string) $session['id'];
        $data = [
            'page' => (string) ($kept['page'] ?? ''),
            'session' => (string) $session['id'],
            'sessions' => array_values(array_unique($sessions)),
            'priced' => $priced,
            'attempt' => $attempt,
            'expires' => (int) ($session['expires_at'] ?? 0) ?: time() + HOUR_IN_SECONDS,
            'mode' => $mode,
            'currency' => $currency,
            'amount' => $amount,
            'visitor' => self::visitor(),
            'locale' => (string) $body['locale'],
        ];
        // Saved before the customer sees the page: a page the intent does not know would be nobody's.
        self::keep_intent_data($intent, $data);
        // The page the earlier try made, which nobody may be paying (nothing paid, within its time, no coin chosen), is
        // closed: only the new one waits.
        if (is_array($previous) && ($previous['status'] ?? '') === 'open' && ($previous['payment_status'] ?? '') === 'unpaid'
            && (int) ($previous['expires_at'] ?? 0) > time() && array_key_exists('payment', $previous) && $previous['payment'] === null
            && (string) ($previous['client_reference_id'] ?? '') === (string) (int) $intent->id
            && (string) (((array) ($previous['metadata'] ?? []))['latepoint_site'] ?? '') === Orboni_LatePoint_Settings::site_key()) {
            $closed = (new Orboni_LatePoint_Api(Orboni_LatePoint_Settings::key_for_session($existing), true))->expire_session($existing);
            if (is_wp_error($closed)) {
                Orboni_LatePoint_Log::error(sprintf('Intent %d: session %s, replaced, could not be closed: %s', (int) $intent->id, $existing, $closed->get_error_message()));
            }
        }
        self::$made[(int) $intent->id] = $data + ['url' => (string) $session['url'], 'new' => true];
        Orboni_LatePoint_Log::info(sprintf('Intent %d: session %s for %s.', (int) $intent->id, $session['id'], Orboni_LatePoint_Settings::format_minor($amount, $currency)));

        return (string) $session['url'];
    }

    /** @return array<string, mixed> the page kept on an intent before its order was saved */
    public static function intent_data(OsOrderIntentModel $intent)
    {
        $other = json_decode((string) $intent->other_data, true);
        $data = is_array($other) && is_string($other[self::INTENT_DATA] ?? null) ? json_decode($other[self::INTENT_DATA], true) : null;

        return is_array($data) ? $data : [];
    }

    /**
     * What crypto keeps on an intent, in its own `other_data` (JSON), beside
     * what LatePoint keeps there.
     *
     * @param  array<string, mixed>  $data
     */
    private static function keep_intent_data(OsOrderIntentModel $intent, array $data)
    {
        $other = json_decode((string) $intent->other_data, true);
        $other = is_array($other) ? $other : [];
        $other[self::INTENT_DATA] = (string) wp_json_encode($data);
        $intent->update_attributes(['other_data' => (string) wp_json_encode($other)]);
    }

    /** @return array<string, mixed>|null the page made or reused for the intent in this request */
    public static function made($intent_id)
    {
        return self::$made[(int) $intent_id] ?? null;
    }

    /**
     * The order's page, from its "Pay with crypto" link: the open one for its
     * amount and customer, or a new one. An order this plugin cancelled when
     * its page ran out gets its bookings back first, as Payment Pending, while
     * their time is still free.
     *
     * @return string|WP_Error the page's address; or why not, as a code of {@see refusal()}: `paid` when the order is paid already
     */
    public static function payment_page($order_id, $limited = false)
    {
        $order_id = (int) $order_id;
        if (! Orboni_LatePoint_Orders::ours($order_id)) {
            return self::refused('unavailable');
        }
        if (Orboni_LatePoint_Orders::paid_by_us($order_id)) {
            return self::refused('paid');
        }
        if (Orboni_LatePoint_Orders::refused($order_id)) {
            return self::refused(self::refusal_code($order_id));
        }
        // What the order's record says of every page (an older one may have money on it):
        // never a new page while money for it is on its way, held, closed part paid or short.
        if (Orboni_LatePoint_Orders::unfinished($order_id) || Orboni_LatePoint_Orders::moving($order_id)) {
            return self::refused('moving');
        }
        if (Orboni_LatePoint_Orders::held($order_id)) {
            return self::refused('held');
        }
        if (Orboni_LatePoint_Orders::part_paid_closed($order_id)) {
            return self::refused('part_paid');
        }
        if (Orboni_LatePoint_Orders::paid_short($order_id)) {
            return self::refused(Orboni_LatePoint_Orders::paid_alone($order_id) ? 'alone' : 'settle');
        }
        if (! Orboni_LatePoint_Orders::waiting($order_id)) {
            return self::refused('closed');
        }

        $currency = Orboni_LatePoint_Orders::currency($order_id);
        if (! Orboni_LatePoint_Settings::supports_currency($currency)) {
            return self::refused('currency', $currency);
        }
        // The order's own mode: a live order never gets a test page when the Environment is
        // switched to Development later, nor a test order a live one.
        $mode = Orboni_LatePoint_Orders::mode($order_id);
        $key = Orboni_LatePoint_Settings::secret_key($mode);
        $intent = Orboni_LatePoint_Orders::intent($order_id);
        if ($key === '' || ! $intent) {
            return self::refused('unavailable');
        }
        $amount = Orboni_LatePoint_Orders::due_minor($order_id);
        if ($amount <= 0) {
            return self::refused('closed');
        }
        if ($currency === 'USD' && $amount < Orboni_LatePoint_Settings::MIN_CENTS) {
            return self::refused('minimum_usd');
        }
        // Its bookings were let go when its page ran out: only while their time is still free.
        $released = Orboni_LatePoint_Orders::released($order_id);
        if ($released) {
            $why = self::revivable($order_id);
            if ($why !== '') {
                return self::refused($why);
            }
            if (self::open_holds() >= self::limits()['open']) {
                return self::refused('holding');
            }
        }

        // Opened again while money for the order is on its way, or paid meanwhile on the page
        // open before: the order follows that, never a second page. A page that cannot be read
        // now may be one of those: none is made then.
        $existing = Orboni_LatePoint_Orders::meta($order_id, Orboni_LatePoint_Orders::META_SESSION);
        $session = null;
        if ($existing !== '' && ! Orboni_LatePoint_Orders::keyless_gone($order_id, $existing)) {
            $existing_key = Orboni_LatePoint_Settings::key_for_session($existing);
            $session = $existing_key !== '' ? (new Orboni_LatePoint_Api($existing_key))->get_session($existing) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
        }
        if (is_wp_error($session) && ! self::not_found($session)) {
            Orboni_LatePoint_Log::error(sprintf('Order %d: could not read session %s, so no new one is made: %s', $order_id, $existing, $session->get_error_message()));

            return self::refused('unavailable');
        }
        if (is_array($session) && self::part_paid_closed($session)) {
            return self::refused('part_paid');
        }
        if (is_array($session) && self::money_moving($session)) {
            Orboni_LatePoint_Orders::sync($order_id, $existing);
            if (Orboni_LatePoint_Orders::paid_by_us($order_id)) {
                return self::refused('paid');
            }
            if (Orboni_LatePoint_Orders::refused($order_id)) {
                return self::refused(self::refusal_code($order_id));
            }
            // Short only once the order's own record says so: paid in full and not recorded yet
            // (the webhook has the order, or a step of it failed) is money on its way.
            if (Orboni_LatePoint_Orders::paid_short($order_id)) {
                return self::refused(Orboni_LatePoint_Orders::paid_alone($order_id) ? 'alone' : 'settle');
            }

            return self::refused(($session['payment_status'] ?? '') === 'held' ? 'held' : 'moving');
        }

        $page = self::session_url($order_id, $intent, new Orboni_LatePoint_Api($key), $amount, $currency, $session, $mode, $limited);
        if (is_string($page) && $released) {
            // Its bookings back as Payment Pending, holding their time while the new page is paid.
            $why = Orboni_LatePoint_Orders::give($order_id, true);
            if ($why !== '') {
                Orboni_LatePoint_Orders::close_pages($order_id, true, __('The order\'s bookings could not be given back', 'orboni-for-latepoint'));

                return self::refused($why);
            }
            Orboni_LatePoint_Orders::note($order_id, __('The customer chose "Pay with crypto" again after the payment page ran out: the order\'s bookings, their time still free, wait as Payment Pending again.', 'orboni-for-latepoint'));
        }

        return $page;
    }

    /** Orboni's payment page, a host of its own, allowed for one redirect. */
    public static function allow_host($url)
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', static function ($hosts) use ($host) {
            $hosts[] = $host;

            return $hosts;
        });
    }

    /** To Orboni's payment page (its host allowed for this one redirect). */
    public static function redirect_to($url)
    {
        self::allow_host($url);
        wp_safe_redirect($url, 303);
        exit;
    }

    /** For the booking's confirmation: why "Pay with crypto" cannot bring the released order's bookings back now, or ''. */
    public static function why_not_again($order_id)
    {
        return Orboni_LatePoint_Orders::released($order_id) ? self::revivable($order_id) : '';
    }

    /** Why an order this plugin released (its page ran out, or its money left the chain) cannot get its bookings back now ("taken", "past"), or ''. */
    private static function revivable($order_id)
    {
        $marks = Orboni_LatePoint_Orders::booking_marks($order_id);
        $any = false;
        foreach (Orboni_LatePoint_Orders::bookings($order_id) as $booking) {
            if (! in_array(Orboni_LatePoint_Orders::mark_of($marks, $booking), ['released', 'reversed'], true) || (string) $booking->status !== Orboni_LatePoint_Orders::CANCELLED) {
                continue;
            }
            $any = true;
            $why = Orboni_LatePoint_Orders::unavailable($booking);
            if ($why !== '') {
                return $why;
            }
        }

        // Nothing of the order's to bring back (an event's registration, a bundle): booked again from the form.
        return $any ? '' : 'taken';
    }

    /** The code of {@see refusal()} for an order paid whose bookings could not be given. */
    public static function refusal_code($order_id)
    {
        $why = Orboni_LatePoint_Orders::meta($order_id, Orboni_LatePoint_Orders::META_REFUSED);

        return in_array($why, ['taken', 'past', 'cancelled'], true) ? 'refused_'.$why : 'refused_taken';
    }

    /**
     * Money arrived, or is on its way, on this session: a payment the order
     * follows. Part of the amount on a page that closed is not one.
     *
     * @param  array<string, mixed>  $session
     */
    public static function money_moving(array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');

        return in_array($payment, ['paid', 'processing', 'held'], true)
            || ($payment === 'partially_paid' && ($session['status'] ?? '') !== 'expired');
    }

    /**
     * The page closed with part of the amount paid.
     *
     * @param  array<string, mixed>  $session
     */
    public static function part_paid_closed(array $session)
    {
        return ($session['status'] ?? '') === 'expired' && ($session['payment_status'] ?? '') === 'partially_paid';
    }

    /** Orboni has no such session (another key's, a site moved): nothing can be paid on it. */
    public static function not_found(WP_Error $error)
    {
        $data = $error->get_error_data();

        return $error->get_error_code() === 'orboni_bad_session_id' || (is_array($data) && (int) ($data['status'] ?? 0) === 404);
    }

    /**
     * Open with nothing paid and a coin chosen on it, with its page: the
     * customer may be paying it, so it is opened again however little time
     * it has left, never replaced by a second page beside it.
     *
     * @param  mixed  $session
     */
    private static function picked($session)
    {
        return is_array($session) && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']) && is_string($session['url'] ?? null);
    }

    /**
     * A session the customer can still pay on: open, with its page, and more
     * than REUSE_MIN_SECONDS before it runs out.
     *
     * @param  mixed  $session
     */
    public static function reusable($session)
    {
        return is_array($session)
            && ($session['status'] ?? '') === 'open'
            && is_string($session['url'] ?? null)
            && (int) ($session['expires_at'] ?? 0) > time() + self::REUSE_MIN_SECONDS;
    }

    /**
     * The payment page for the order: the open session for its amount and
     * customer, or a new one. A new one made because the amount or the
     * customer's details changed closes the page open before it with nothing
     * paid on it, so only the right one waits.
     *
     * @param  array<string, mixed>|WP_Error|null  $current  the order's current session, already read
     * @return string|WP_Error the page's address, or what to tell the customer
     */
    private static function session_url($order_id, OsOrderIntentModel $intent, Orboni_LatePoint_Api $api, $amount, $currency, $current, $mode, $limited)
    {
        $body = self::session_body($intent, $amount, $currency);
        $priced = self::priced($amount, $currency, $body);

        $same = Orboni_LatePoint_Orders::meta($order_id, Orboni_LatePoint_Orders::META_AMOUNT) === $priced
            && is_array($current) && strpos((string) ($current['id'] ?? ''), $mode === 'test' ? 'cs_test_' : 'cs_live_') === 0;
        // A coin chosen on it, for the same amount and details: the customer may be paying it. Opened again whatever
        // time it has left: a second page beside it would take a payment of its own.
        if ($same && self::picked($current) && Orboni_LatePoint_Orders::picking($order_id, $current)) {
            Orboni_LatePoint_Log::info(sprintf('Order %d: session %s, with a coin chosen on it, opened again.', $order_id, $current['id']));

            return $current['url'];
        }
        // A coin chosen on an older page still open, which asks what is due now: the customer may be paying it there. No
        // page is made, and none reused, beside it: refused, with the way back to that page. One asking less (the price
        // raised since) would not pay the booking: a page for what is due is made, and that one left open.
        $older = Orboni_LatePoint_Orders::picking_page($order_id);
        if (is_string($older)) {
            // One that may be so could not be read just now: nothing made beside it, the customer asked to try again.
            return self::refused('checking_page');
        }
        if (is_array($older) && Orboni_LatePoint_Orders::covered($order_id, $older)) {
            Orboni_LatePoint_Log::info(sprintf('Order %d: a coin is chosen on session %s, still open, so no other page is opened.', $order_id, $older['id']));

            return self::refused_to('left_open', (string) $older['url']);
        }
        // Opened again for the same amount and customer: the session still open is reused,
        // unless it has run out or is about to (REUSE_MIN_SECONDS).
        if ($same && self::reusable($current) && Orboni_LatePoint_Orders::belongs($order_id, $current)) {
            Orboni_LatePoint_Log::info(sprintf('Order %d: session %s reused.', $order_id, $current['id']));

            return $current['url'];
        }
        // A coin chosen on it while it asks another amount, at least what is due now, or of other details: the customer
        // may be paying it all the same. No second page beside it: refused, with the way back to it. One asking less, or
        // of the other mode, would not pay the booking: replaced as below, and left open.
        if (self::picked($current) && Orboni_LatePoint_Orders::picking($order_id, $current) && Orboni_LatePoint_Orders::covered($order_id, $current)) {
            Orboni_LatePoint_Log::info(sprintf('Order %d: a coin is chosen on session %s, which asks another amount or other details now, so no other page is opened.', $order_id, $current['id']));

            return self::refused_to('left_open', (string) $current['url']);
        }

        // The page open now asks another amount, or of other details, is of the other mode, or runs out
        // in under REUSE_MIN_SECONDS: replaced, and closed once the new one is made, while nothing is paid on it.
        $changed = is_array($current);

        // A try to make a new page from the pay link counts toward the visitor's limit; a page reused does not.
        if ($limited && ! self::allowed()) {
            return self::refused('busy');
        }

        // The key is kept while a try fails, so a session Orboni made for a try
        // whose answer was lost is the one the next try gets.
        $attempt = (int) Orboni_LatePoint_Orders::meta($order_id, Orboni_LatePoint_Orders::META_ATTEMPT) + 1;
        $token = (string) $intent->intent_key;
        $session = $api->create_session($body, self::idempotency_key((int) $intent->id, $token, $amount, $currency, $attempt));
        if (is_wp_error($session) && self::error_type($session) === 'idempotency_error' && (int) (($session->get_error_data())['status'] ?? 0) === 400) {
            $attempt++;
            $session = $api->create_session($body, self::idempotency_key((int) $intent->id, $token, $amount, $currency, $attempt));
        }
        $refusal = self::session_refusal($session, 'Order '.$order_id);
        if ($refusal !== null) {
            if (is_wp_error($session)) {
                Orboni_LatePoint_Orders::note($order_id, sprintf(
                    /* translators: %s: Orboni's error, e.g. "authentication_error: Invalid API key." */
                    __('Orboni did not open a payment page: %s', 'orboni-for-latepoint'),
                    self::error_type($session).': '.$session->get_error_message()
                ));
            }

            return $refusal;
        }

        $known = Orboni_LatePoint_Orders::sessions($order_id);
        $known[] = $session['id'];
        $expires = (int) ($session['expires_at'] ?? 0) ?: time() + HOUR_IN_SECONDS;

        // Saved before the customer sees the page: money on a page the order does not
        // know would be nobody's. The same page comes back on the next try.
        Orboni_LatePoint_Orders::set_list($order_id, Orboni_LatePoint_Orders::META_SESSIONS, array_values(array_unique($known)));
        if (! in_array($session['id'], Orboni_LatePoint_Orders::sessions($order_id), true)) {
            Orboni_LatePoint_Log::error(sprintf('Order %d: session %s was not saved with the order.', $order_id, $session['id']));

            return self::refused('unavailable');
        }
        Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_SESSION, $session['id']);
        Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_AMOUNT, $priced);
        Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_ATTEMPT, (string) $attempt);
        Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_EXPIRES, (string) $expires);
        Orboni_LatePoint_Orders::note($order_id, sprintf(
            $limited
                /* translators: 1: Orboni checkout session id, 2: the amount, with its currency */
                ? __('Customer sent to the Orboni payment page (session %1$s, %2$s).', 'orboni-for-latepoint')
                /* translators: 1: Orboni checkout session id, 2: the amount, with its currency */
                : __('A new Orboni payment page was made for the order (session %1$s, %2$s).', 'orboni-for-latepoint'),
            $session['id'],
            Orboni_LatePoint_Settings::format_minor($amount, $currency)
        ));
        Orboni_LatePoint_Orders::schedule($order_id, $expires);
        if ($changed) {
            self::close_replaced($order_id, $current);
        }
        if ($limited) {
            // The customer's own: a page an admin's change makes does not count as theirs.
            Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_VISITOR, self::visitor());
        }

        Orboni_LatePoint_Log::info(sprintf('Order %d: session %s for %s.', $order_id, $session['id'], Orboni_LatePoint_Settings::format_minor($amount, $currency)));

        return $session['url'];
    }

    /**
     * What to tell the customer when Orboni made no page, logged; null when
     * it made one.
     *
     * @param  array<string, mixed>|WP_Error  $session
     * @return WP_Error|null
     */
    private static function session_refusal($session, $what)
    {
        if (is_wp_error($session)) {
            $type = self::error_type($session);
            Orboni_LatePoint_Log::error(sprintf('%s: Orboni refused a session (%s): %s', $what, $type, $session->get_error_message()));
            // Under the minimum of every network it could be paid on.
            if ($type === 'amount_too_small') {
                return self::refused('minimum');
            }
            // Outside Orboni's own limits, at either end.
            $param = is_array($session->get_error_data()) ? (string) (($session->get_error_data())['param'] ?? '') : '';
            if ($type === 'invalid_request_error' && $param === 'amount') {
                return self::refused('amount');
            }

            return self::refused('unavailable');
        }
        if (! is_string($session['id'] ?? null) || ! is_string($session['url'] ?? null)) {
            Orboni_LatePoint_Log::error(sprintf('%s: Orboni answered without a session id or url.', $what));

            return self::refused('unavailable');
        }

        return null;
    }

    /**
     * The page a new one replaced because the order's amount or its
     * customer's details changed, closed while nobody may be paying it
     * (this site's, open, nothing paid, within its time, no coin chosen):
     * the customer pays the new amount, from the corrected details, on the
     * new one only. One with a coin chosen is left open: a payment that
     * arrives on it is said ("paid as well", or not covering what is due).
     *
     * @param  mixed  $previous  the page current before, as read
     */
    private static function close_replaced($order_id, $previous)
    {
        if (! Orboni_LatePoint_Orders::untouched($order_id, $previous)) {
            return;
        }
        $previous_key = Orboni_LatePoint_Settings::key_for_session((string) $previous['id']);
        $closed = $previous_key !== '' ? (new Orboni_LatePoint_Api($previous_key, true))->expire_session((string) $previous['id']) : new WP_Error('orboni_no_key', 'No key.');
        if (is_wp_error($closed)) {
            Orboni_LatePoint_Log::error(sprintf('Order %d: session %s, replaced, could not be closed: %s', $order_id, $previous['id'], $closed->get_error_message()));

            return;
        }
        if (! empty($closed['closed_at'])) {
            Orboni_LatePoint_Orders::closed_now((string) $previous['id']);
            Orboni_LatePoint_Orders::note($order_id, sprintf(
                /* translators: %s: Orboni checkout session id */
                __('The payment page %s, with nothing paid on it, was closed: a new page was made in its place (the amount due or the customer\'s details changed, or it was about to run out).', 'orboni-for-latepoint'),
                (string) $previous['id']
            ));
        }
    }

    /** "<amount><currency> <a hash of the session's body>": a page is reused only for the same. @param  array<string, mixed>  $body */
    private static function priced($amount, $currency, array $body)
    {
        return $amount.strtolower($currency).' '.substr(hash('sha256', (string) wp_json_encode($body)), 0, 12);
    }

    /**
     * The session for an intent's order: what it books, for whom, and where
     * the customer comes back to. Made from the intent alone, before and after
     * LatePoint saves its order, so the same booking asks the same page.
     *
     * @return array<string, mixed>
     */
    public static function session_body(OsOrderIntentModel $intent, $amount, $currency)
    {
        $customer = $intent->customer_id ? new OsCustomerModel((int) $intent->customer_id) : null;
        $email = $customer && ! $customer->is_new_record() ? trim((string) $customer->email, " \t\n\r\0\x0B") : '';
        $user = $customer && ! $customer->is_new_record() && (int) $customer->wordpress_user_id > 0 ? get_userdata((int) $customer->wordpress_user_id) : false;
        // The language the page was first made in, kept with the intent: a page an admin's change makes
        // later (LatePoint's routes run in the admin, in the admin's own language) is in the customer's.
        $kept = self::intent_data($intent);
        $locale = is_string($kept['locale'] ?? null) && $kept['locale'] !== '' ? $kept['locale']
            : ($user instanceof WP_User ? get_user_locale($user) : get_locale());
        $items = self::items($intent);
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);

        $body = [
            'amount' => $amount,
            'currency' => strtolower($currency),
            'description' => self::fit($items !== '' ? $items : __('Booking', 'orboni-for-latepoint'), 250),
            'details' => self::fit($items !== '' ? sprintf(
                /* translators: 1: what was booked, e.g. "Deep Tissue Massage, December 9, 2026, 10:00", 2: site name */
                __('%1$s, booked at %2$s', 'orboni-for-latepoint'),
                $items,
                $site
            ) : sprintf(
                /* translators: %s: site name */
                __('A booking at %s', 'orboni-for-latepoint'),
                $site
            ), 500),
            'client_reference_id' => (string) (int) $intent->id,
            'customer_email' => is_email($email) ? $email : null,
            'locale' => str_replace('_', '-', (string) $locale),
            // Orboni puts the page's own id in place of the placeholder: the customer comes back to the page they left.
            'success_url' => Orboni_LatePoint_Plugin::return_url($intent, 'return', Orboni_LatePoint_Plugin::SESSION_PLACEHOLDER),
            'cancel_url' => Orboni_LatePoint_Plugin::return_url($intent, 'cancel', Orboni_LatePoint_Plugin::SESSION_PLACEHOLDER),
            'metadata' => array_filter([
                'latepoint_order_intent' => (string) (int) $intent->id,
                'latepoint_customer' => $customer && ! $customer->is_new_record() ? (string) (int) $customer->id : '',
                'latepoint_site' => Orboni_LatePoint_Settings::site_key(),
            ], 'strlen'),
        ];

        return array_filter($body, static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /**
     * What the intent books: "Deep Tissue Massage, December 9, 2026, 10:00"
     * for one booking, the names of several. LatePoint's own names
     * (`latepoint_cart_item_get_item_display_name` gives an event's or a
     * bundle's).
     */
    private static function items($intent)
    {
        $data = json_decode((string) $intent->cart_items_data, true);
        $names = [];
        $when = '';
        foreach (is_array($data) ? $data : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $cart_item = new OsCartItemModel;
            $cart_item->variant = (string) ($item['variant'] ?? '');
            $cart_item->item_data = (string) wp_json_encode($item['item_data'] ?? []);
            $name = trim(wp_strip_all_tags(html_entity_decode((string) $cart_item->get_item_display_name(), ENT_QUOTES, 'UTF-8')), " \t\n\r\0\x0B");
            if ($name !== '') {
                $names[] = $name;
            }
            if ($cart_item->variant === LATEPOINT_ITEM_VARIANT_BOOKING && is_array($item['item_data'] ?? null)) {
                $booking = OsBookingHelper::build_booking_model_from_item_data($item['item_data']);
                $when = trim(implode(', ', array_filter([$booking->get_nice_start_date(false), $booking->get_nice_start_time()])), ', ');
            }
        }
        if ($names === []) {
            return '';
        }

        return count($names) === 1 && $when !== '' ? $names[0].', '.$when : implode(', ', $names);
    }

    /**
     * At most `$max` characters, cut at a word with an ellipsis. Only the
     * multibyte functions WordPress provides without mbstring
     * (`mb_strlen()`, `mb_substr()`); the space looked for is one byte.
     */
    private static function fit($text, $max)
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t\n\r\0\x0B");
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = strrpos($cut, ' ');
        if ($space !== false && mb_strlen(substr($cut, 0, $space)) > $max / 2) {
            $cut = substr($cut, 0, $space);
        }

        return rtrim($cut, ' ,.;:').'…';
    }

    /**
     * The site, the intent, the amount and the try. A hash of the intent's
     * own random key is in it too: a site restored from a backup numbers its
     * intents again, and Orboni keeps a key a day.
     */
    private static function idempotency_key($intent_id, $token, $amount, $currency, $attempt)
    {
        $instance = substr(hash('sha256', (string) $token), 0, 8);

        return sprintf('lp-%s-%d-%s-%d%s-%d', Orboni_LatePoint_Settings::site_key(), (int) $intent_id, $instance, $amount, strtolower($currency), $attempt);
    }

    private static function error_type(WP_Error $error)
    {
        $data = $error->get_error_data();

        return is_array($data) ? (string) ($data['type'] ?? '') : '';
    }

    private static function refused($code, $currency = '')
    {
        return new WP_Error($code, self::refusal($code, $currency));
    }

    /** A refusal with the way it offers instead: the page a coin was chosen on. */
    private static function refused_to($code, $url)
    {
        return new WP_Error($code, self::refusal($code), ['url' => (string) $url]);
    }

    /**
     * The limits, filterable (`orboni_latepoint_limits`): `visitor`, the
     * tries to make a page a visitor may send in `window` seconds; `open`,
     * their crypto bookings holding their time at once.
     *
     * @return array{visitor: int, window: int, open: int}
     */
    public static function limits()
    {
        $limits = apply_filters('orboni_latepoint_limits', self::LIMITS);
        $limits = is_array($limits) ? $limits : [];
        $out = [];
        foreach (self::LIMITS as $name => $default) {
            $out[$name] = max(1, (int) ($limits[$name] ?? $default));
        }

        return $out;
    }

    /**
     * This visitor, as a one-way hash of their address: their address as
     * the server sees it, or as `orboni_latepoint_visitor_address` gives it
     * (a site behind a proxy reads its forwarded header there).
     */
    public static function visitor()
    {
        $address = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $address = (string) apply_filters('orboni_latepoint_visitor_address', $address);
        // An IPv6 visitor is their /64: one connection is given a whole one.
        $packed = $address !== '' && strpos($address, ':') !== false ? @inet_pton($address) : false;
        if (is_string($packed) && strlen($packed) === 16) {
            $address = bin2hex(substr($packed, 0, 8)).'::/64';
        }

        return $address === '' ? '' : substr(hash_hmac('sha256', $address, wp_salt('nonce')), 0, 32);
    }

    /**
     * The visitor's crypto bookings holding their time now: orders of theirs
     * whose newest page is still open and that have a booking waiting as
     * Payment Pending.
     */
    public static function open_holds()
    {
        global $wpdb;

        $visitor = self::visitor();
        if ($visitor === '') {
            return 0;
        }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LatePoint's own tables, as they are now.
        $count = $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(DISTINCT v.object_id) FROM %i v JOIN %i e ON e.object_id = v.object_id AND e.meta_key = %s JOIN %i i ON i.order_id = v.object_id JOIN %i b ON b.order_item_id = i.id AND b.status = %s WHERE v.meta_key = %s AND v.meta_value = %s AND CAST(e.meta_value AS UNSIGNED) > %d',
            LATEPOINT_TABLE_ORDER_META,
            LATEPOINT_TABLE_ORDER_META,
            Orboni_LatePoint_Orders::META_EXPIRES,
            LATEPOINT_TABLE_ORDER_ITEMS,
            LATEPOINT_TABLE_BOOKINGS,
            Orboni_LatePoint_Orders::PAYMENT_PENDING,
            Orboni_LatePoint_Orders::META_VISITOR,
            $visitor,
            time()
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return (int) $count;
    }

    /**
     * One more try to make a page for this visitor, counted: whether it is
     * within the limit.
     */
    public static function allowed()
    {
        $visitor = self::visitor();
        if ($visitor === '') {
            return true;
        }
        $limits = self::limits();
        if (wp_using_ext_object_cache()) {
            // A persistent object cache counts atomically: one counter for the visitor and the window.
            $key = $visitor.'_'.(int) floor(time() / $limits['window']);
            wp_cache_add($key, 0, 'orboni_latepoint_limit', $limits['window']);
            $total = wp_cache_incr($key, 1, 'orboni_latepoint_limit');

            return $total === false || (int) $total <= $limits['visitor'];
        }
        // Without one, a transient: two requests of the same instant may be counted as one.
        $name = 'orboni_latepoint_limit_'.$visitor;
        $seen = get_transient($name);
        $total = is_array($seen) ? (int) ($seen[0] ?? 0) : 0;
        $start = is_array($seen) ? (int) ($seen[1] ?? 0) : 0;
        if ($start <= time() - $limits['window']) {
            $total = 0;
            $start = time();
        }
        $total++;
        set_transient($name, [$total, $start], max(1, $start + $limits['window'] - time()));

        return $total <= $limits['visitor'];
    }

    /**
     * What the customer is told when crypto cannot take the payment: on the
     * booking form, and on the booking's confirmation after its "Pay with
     * crypto" link.
     *
     * @param  string  $currency  the processor's currency, for `currency`
     */
    public static function refusal($code, $currency = '')
    {
        switch ($code) {
            case 'paid':
                return __('This booking is paid. Thank you.', 'orboni-for-latepoint');

            case 'moving':
                return Orboni_LatePoint_Plugin::on_its_way();

            case 'held':
                return __('Your payment arrived, and waits for us to check it before your booking is confirmed. There is no need to pay again; please contact us if you have a question about it.', 'orboni-for-latepoint');

            case 'part_paid':
                return __('Part of your payment arrived before the payment page closed. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-latepoint');

            case 'settle':
                return __('Your payment arrived, but it does not cover what is due on this booking now. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-latepoint');

            case 'alone':
                return __('Your crypto payment arrived when this booking was no longer waiting for it, so it was not applied. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-latepoint');

            case 'refused_taken':
                return __('Your payment went through, but the time you chose is no longer available. Do not pay again: contact us for a refund or another time.', 'orboni-for-latepoint');

            case 'refused_past':
                return __('Your payment went through after the time you chose had started. Do not pay again: contact us for a refund or another time.', 'orboni-for-latepoint');

            case 'refused_cancelled':
                return __('Your payment went through, but this booking was cancelled in the meantime. Do not pay again: contact us about it.', 'orboni-for-latepoint');

            case 'taken':
                return __('The time you chose is no longer available, so this booking cannot be paid now. Please book again.', 'orboni-for-latepoint');

            case 'past':
                return __('The time you chose has already started, so this booking cannot be paid now. Please book again.', 'orboni-for-latepoint');

            case 'checking_page':
                return __('A payment page of this booking could not be checked just now, so no other was opened. Please try again in a few minutes.', 'orboni-for-latepoint');

            case 'left_open':
                return __('A coin was chosen on a payment page of this booking, so that page is left open: pay there, so you do not pay twice. Your booking keeps its time for now.', 'orboni-for-latepoint');

            case 'left_open_released':
                return __('A coin was chosen on a payment page of this booking, so that page is left open: pay there, so you do not pay twice. Your booking was released, and its time is free again: a payment there books it again while it is still free.', 'orboni-for-latepoint');

            case 'closed':
                return __('This booking is no longer waiting for a crypto payment.', 'orboni-for-latepoint');

            case 'currency':
                return sprintf(
                    /* translators: %s: the currency code, e.g. NGN */
                    __('Crypto payments are not taken in %s.', 'orboni-for-latepoint'),
                    strtoupper((string) $currency)
                );

            case 'minimum_usd':
                return __('This amount is below the minimum for a crypto payment ($1).', 'orboni-for-latepoint');

            case 'minimum':
                return __('This amount is below the minimum for a crypto payment.', 'orboni-for-latepoint');

            case 'amount':
                return __('This amount is too small or too large for a crypto payment.', 'orboni-for-latepoint');

            case 'busy':
                return __('Too many crypto payments from your connection just now. Please wait a few minutes and try again.', 'orboni-for-latepoint');

            case 'holding':
                return __('You already have crypto bookings waiting for payment. Please pay one of them, or wait until its payment page runs out, before booking another with crypto.', 'orboni-for-latepoint');

            case 'later':
                return __('Crypto is paid when you book: choose to pay now to pay with crypto.', 'orboni-for-latepoint');
        }

        return __('Crypto payments are not available right now. Please try again in a minute, or choose another payment method.', 'orboni-for-latepoint');
    }
}
