<?php

defined('ABSPATH') || exit;

/**
 * The processor in LatePoint: its parts registered, and the addresses a
 * customer is sent to (back from Orboni's payment page once paid, by its
 * back link, and "Pay with crypto" for a booking still waiting). Each is the
 * page the booking form was on, with LatePoint's own intent key
 * (`latepoint_order_intent_key`), which makes LatePoint reopen the booking's
 * confirmation there; the plugin's box under it says what happened to the
 * payment ({@see status_box()}).
 */
class Orboni_LatePoint_Plugin
{
    /** The query argument of the return, back and pay addresses. */
    public const ACTION_ARG = 'orboni_latepoint';

    /** LatePoint's own: the intent whose confirmation its booking form reopens. Its random key checks the address. */
    public const INTENT_ARG = 'latepoint_order_intent_key';

    /** Orboni puts the page's id in its place in the return and back addresses. */
    public const SESSION_PLACEHOLDER = '{CHECKOUT_SESSION_ID}';

    public const SESSION_ARG = 'orboni_session';

    /** Seconds the box keeps a one-time line (the back link, a pay link refused): the confirmation is loaded right after. */
    private const SAY_SECONDS = 300;

    public static function register()
    {
        add_filter('latepoint_encrypted_settings', [Orboni_LatePoint_Admin::class, 'encrypted']);
        Orboni_LatePoint_Admin::register();
        Orboni_LatePoint_Processor::register();
        Orboni_LatePoint_Orders::register();
        Orboni_LatePoint_Webhook::register();

        add_action('template_redirect', [self::class, 'on_return'], 1);
    }

    /**
     * The page the booking form was on, without its fragment or the arguments
     * added here: LatePoint's own for the intent, or the one kept when crypto
     * made its page (LatePoint before 5.1.6 keeps none); the home page when
     * neither is there.
     */
    public static function base_url(OsOrderIntentModel $intent)
    {
        $url = (string) $intent->booking_form_page_url;
        if ($url === '') {
            $url = (string) (Orboni_LatePoint_Checkout::intent_data($intent)['page'] ?? '');
        }
        $url = (string) preg_replace('/#.*$/s', '', $url);
        if ($url === '' || wp_validate_redirect($url, '') === '') {
            $url = home_url('/');
        }

        return remove_query_arg([self::ACTION_ARG, self::INTENT_ARG, self::SESSION_ARG], $url);
    }

    /**
     * Where Orboni's payment page sends the customer (`return` once paid,
     * `cancel` by its back link), with the page's id; the order's `pay`
     * link; and, with no action, the page reopening the booking's
     * confirmation. Each argument added by add_query_arg(), which encodes
     * nothing: the placeholder's braces, which Orboni looks for, stay as
     * they are.
     */
    public static function return_url(OsOrderIntentModel $intent, $action, $session = '')
    {
        $args = [self::INTENT_ARG => (string) $intent->intent_key];
        if ($action !== '') {
            $args[self::ACTION_ARG] = $action;
        }
        if ($session !== '') {
            $args[self::SESSION_ARG] = $session;
        }

        return add_query_arg($args, self::base_url($intent));
    }

    /** The order's "Pay with crypto" link, or '' when it has no intent. */
    public static function pay_url($order_id)
    {
        $intent = Orboni_LatePoint_Orders::intent($order_id);

        return $intent ? self::return_url($intent, 'pay') : '';
    }

    /**
     * The customer back from the payment page, or paying a booking again. The
     * page they come from (the order's current one when the address does not
     * name one of its own) is read and applied first, so the order is right
     * even before the webhook comes, or without one; then they are sent on
     * to the booking's confirmation (LatePoint's intent key alone), whose box
     * says what happened: paid, on its way, held, short; still open → the
     * same payment page; ran out → "Pay with crypto". By the page's back
     * link that page, and no other, is closed while nobody may be paying it
     * (this site's, open, nothing paid, within its time, no coin chosen);
     * its bookings are then let go, as when a page runs out. Never a page
     * money is on its way to, nor one that ran out; one with a coin chosen
     * on it (the customer may have sent from an exchange) is left open, its
     * booking holding its time, and the box links back to it.
     */
    public static function on_return()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a link from Orboni's payment page or the booking's confirmation; the intent's random key checks it.
        if (! isset($_GET[self::ACTION_ARG], $_GET[self::INTENT_ARG]) || ! is_string($_GET[self::ACTION_ARG]) || ! is_string($_GET[self::INTENT_ARG])) {
            return;
        }
        $action = sanitize_key(wp_unslash($_GET[self::ACTION_ARG]));
        $key = sanitize_text_field(wp_unslash($_GET[self::INTENT_ARG]));
        $from = isset($_GET[self::SESSION_ARG]) && is_string($_GET[self::SESSION_ARG]) ? sanitize_text_field(wp_unslash($_GET[self::SESSION_ARG])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (! in_array($action, ['return', 'cancel', 'pay'], true)) {
            return;
        }

        nocache_headers();
        if (! defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page caches' own constant: this page is the customer's alone.
            define('DONOTCACHEPAGE', true);
        }
        // LatePoint's own intent keys are letters and digits only.
        $intent = $key !== '' && ctype_alnum($key) ? OsOrderIntentHelper::get_order_intent_by_intent_key($key) : null;
        $order_id = $intent && ! $intent->is_new_record() && hash_equals((string) $intent->intent_key, $key) ? Orboni_LatePoint_Orders::order_of_intent($intent) : 0;
        if ($order_id <= 0 || ! $intent) {
            wp_safe_redirect(home_url('/'));
            exit;
        }

        if ($action === 'pay') {
            self::pay($order_id, $intent);

            return;
        }

        // The page the customer left, when it is one of the order's own; otherwise its current one.
        $id = in_array($from, Orboni_LatePoint_Orders::sessions($order_id), true) ? $from : Orboni_LatePoint_Orders::meta($order_id, Orboni_LatePoint_Orders::META_SESSION);
        $secret = $id !== '' ? Orboni_LatePoint_Settings::key_for_session($id) : '';
        $session = null;
        $result = '';
        if ($secret !== '') {
            $api = new Orboni_LatePoint_Api($secret);
            [$result, $session] = Orboni_LatePoint_Orders::sync($order_id, $id);
            if ($action === 'cancel' && $result === 'applied' && Orboni_LatePoint_Orders::picking($order_id, $session)) {
                // An address was shown: the customer may have sent to it from an exchange. Left open; said once.
                if (Orboni_LatePoint_Orders::spare($order_id, $id)) {
                    Orboni_LatePoint_Orders::note($order_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The customer went back from the Orboni payment page %s after choosing a coin on it, so it was left open, and the order\'s bookings keep their time: they may have sent the payment from an exchange. A payment that arrives on it still pays the order.', 'orboni-for-latepoint'),
                        $id
                    ));
                }
            } elseif ($action === 'cancel' && $result === 'applied' && Orboni_LatePoint_Orders::untouched($order_id, $session)) {
                // Nobody may be paying it: closed, so nothing arrives on it later.
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    Orboni_LatePoint_Log::error(sprintf('Order %d: the customer went back, but session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                } else {
                    Orboni_LatePoint_Orders::closed_now($id);
                    if (! empty($closed['closed_at']) && ($closed['payment_status'] ?? '') === 'unpaid') {
                        Orboni_LatePoint_Orders::note($order_id, __('The customer left the Orboni payment page by its back link; the page was closed.', 'orboni-for-latepoint'));
                    }
                    // Paid in the meantime, it is answered as it is: the order follows that.
                    [$result, $read] = Orboni_LatePoint_Orders::sync($order_id, $id);
                    $session = is_array($read) ? $read : $closed;
                    if (! empty($closed['closed_at']) && ($session['payment_status'] ?? '') === 'unpaid') {
                        self::say_left($order_id, $result);
                    }
                }
            }
            if ($result === 'busy') {
                // The webhook is applying it: read only to tell the customer.
                $read = $api->get_session($id);
                $result = is_wp_error($read) && Orboni_LatePoint_Checkout::not_found($read) ? 'gone' : $result;
                $session = is_wp_error($read) ? null : $read;
            }
        }

        $state = self::state($order_id);
        // A page paid in full and not recorded yet (the webhook has the order, a step of it failed) is on its way when
        // it pays the order as it is now, and does not cover it when it does not: the same as once recorded.
        if (in_array($state, ['open', 'expired'], true) && is_array($session) && Orboni_LatePoint_Checkout::money_moving($session)) {
            self::say($order_id, self::arrived($order_id, $session));
        } elseif ($state === 'open' && $action === 'return' && Orboni_LatePoint_Checkout::reusable($session) && (string) $session['id'] === $id
            && Orboni_LatePoint_Orders::covered($order_id, $session)) {
            // Still open: the page they came from, never another. One asking less than is due now (the price raised since)
            // is not: the box says the booking waits, and "Pay with crypto" makes a page for what is due.
            Orboni_LatePoint_Checkout::redirect_to((string) $session['url']);
        } elseif ($state === 'open' && Orboni_LatePoint_Orders::picking($order_id, $session) && (string) $session['id'] === $id
            && Orboni_LatePoint_Orders::covered($order_id, $session)) {
            // A coin chosen on the page they left: open still, and said so, with the way back to it. Left open by this
            // back link, found so while another request holds the order, or come back to with too little time left
            // to be sent on to it. One asking less than is due now (the price raised since) is not offered: the box
            // says the booking waits, and "Pay with crypto" makes a page for what is due.
            self::say($order_id, 'left_open', self::back_to($order_id, $session));
        } elseif (in_array($state, ['open', 'expired'], true) && ! is_array($session) && $result !== 'gone' && $id !== '') {
            // Orboni could not be read: nothing is said to be paid or not.
            self::say($order_id, 'checking');
        }

        wp_safe_redirect(self::return_url($intent, ''), 303);
        exit;
    }

    /**
     * The page the customer left by its back link was closed: what they are
     * told. Released → `left`. Kept for another page a coin was chosen on
     * ({@see Orboni_LatePoint_Orders::coin_page()}) → `left_open` with the
     * way back to it while it is open and asks what is due now, `kept` once
     * it ended (a transfer sent to it may still arrive), when it asks less
     * (the price raised since: never offered as the way to pay), or when it
     * could not be read. The order not
     * read again (another request has it, a step failed) → `checking`.
     * Otherwise nothing: the order's own state says it.
     */
    private static function say_left($order_id, $result)
    {
        if (Orboni_LatePoint_Orders::released($order_id)) {
            self::say($order_id, 'left');

            return;
        }
        $holder = Orboni_LatePoint_Orders::holder($order_id);
        if (is_array($holder) && Orboni_LatePoint_Orders::picking($order_id, $holder) && Orboni_LatePoint_Orders::covered($order_id, $holder)) {
            self::say($order_id, 'left_open', self::back_to($order_id, $holder));
        } elseif ($holder !== null) {
            self::say($order_id, 'kept');
        } elseif ($result !== 'applied') {
            self::say($order_id, 'checking');
        }
    }

    /**
     * What to tell the customer of money on the order's page that has not
     * paid it (yet), as read just now: `settle` for a page paid in full that
     * does not pay the order as it is now, `held` for money held for the
     * site's review, `moving` for anything else on its way (a page that pays
     * it and is still being recorded, by another request that holds the order
     * or after a step that failed, included).
     *
     * @param  array<string, mixed>  $session
     */
    private static function arrived($order_id, array $session)
    {
        if (($session['status'] ?? '') === 'complete' && ($session['payment_status'] ?? '') === 'paid' && ! Orboni_LatePoint_Orders::covered($order_id, $session)) {
            return 'settle';
        }

        return ($session['payment_status'] ?? '') === 'held' ? 'held' : 'moving';
    }

    /**
     * The way back to a page left open for the coin chosen on it: the
     * order's "Pay with crypto" link, which opens it again, when it is the
     * order's current page; the page itself when it is an older one.
     *
     * @param  array<string, mixed>  $session
     */
    private static function back_to($order_id, array $session)
    {
        if ((string) $session['id'] !== Orboni_LatePoint_Orders::meta($order_id, Orboni_LatePoint_Orders::META_SESSION) && is_string($session['url'] ?? null)) {
            return (string) $session['url'];
        }

        return self::pay_url($order_id);
    }

    /** "Pay with crypto" on a booking still waiting: its payment page, the one open or a new one; or the confirmation saying why not. */
    private static function pay($order_id, OsOrderIntentModel $intent)
    {
        $lock = Orboni_LatePoint_Orders::lock_name($order_id);
        if (! Orboni_LatePoint_Lock::take($lock)) {
            // Another request records the order now: what its page shows is said, as once recorded; otherwise to try again.
            $current = Orboni_LatePoint_Orders::meta($order_id, Orboni_LatePoint_Orders::META_SESSION);
            $key = $current !== '' ? Orboni_LatePoint_Settings::key_for_session($current) : '';
            $read = $key !== '' ? (new Orboni_LatePoint_Api($key))->get_session($current) : null;
            $moving = is_array($read) && Orboni_LatePoint_Orders::belongs($order_id, $read) && Orboni_LatePoint_Checkout::money_moving($read);
            self::say($order_id, $moving ? self::arrived($order_id, $read) : 'checking');
        } else {
            try {
                // A new page counts toward the visitor's limit; the open one reused does not.
                $page = Orboni_LatePoint_Checkout::payment_page($order_id, true);
            } finally {
                Orboni_LatePoint_Lock::release($lock);
            }
            if (is_string($page)) {
                Orboni_LatePoint_Checkout::redirect_to($page);
            }
            // Refused for a page a coin was chosen on: the way back to that page, never another.
            $data = $page->get_error_data();
            self::say($order_id, $page->get_error_code(), is_array($data) ? (string) ($data['url'] ?? '') : '');
        }
        wp_safe_redirect(self::return_url($intent, ''), 303);
        exit;
    }

    /** A line for the box the next time it shows (the booking's confirmation, loaded next), once; with the link it offers, when not the pay link. */
    private static function say($order_id, $what, $link = '')
    {
        set_transient('orboni_latepoint_say_'.(int) $order_id, (string) $what.($link !== '' ? "\n".$link : ''), self::SAY_SECONDS);
    }

    public static function on_its_way()
    {
        return __('Your payment is on its way. Your booking keeps its time, and is confirmed by itself as soon as the network confirms the transfer; you can close this page.', 'orboni-for-latepoint');
    }

    /**
     * Where the order's crypto payment is, for the customer: `paid`,
     * `moving`, `held`, `part_paid`, `settle`, `refused_taken`,
     * `refused_past`, `refused_cancelled`, `alone` (paid in full while the
     * order did not wait for it, and waiting again since), `open` (waiting,
     * its page can be paid), `expired` (its page ran out and its bookings
     * were let go), `elsewhere` (paid another way) or `closed`.
     */
    public static function state($order_id)
    {
        if (Orboni_LatePoint_Orders::paid_by_us($order_id)) {
            return 'paid';
        }
        if (Orboni_LatePoint_Orders::refused($order_id)) {
            return Orboni_LatePoint_Checkout::refusal_code($order_id);
        }
        if (Orboni_LatePoint_Orders::unfinished($order_id) || Orboni_LatePoint_Orders::moving($order_id)) {
            return 'moving';
        }
        if (Orboni_LatePoint_Orders::held($order_id)) {
            return 'held';
        }
        if (Orboni_LatePoint_Orders::part_paid_closed($order_id)) {
            return 'part_paid';
        }
        if (Orboni_LatePoint_Orders::paid_short($order_id)) {
            return Orboni_LatePoint_Orders::paid_alone($order_id) ? 'alone' : 'settle';
        }
        if (Orboni_LatePoint_Orders::waiting($order_id)) {
            return Orboni_LatePoint_Orders::released($order_id) ? 'expired' : 'open';
        }
        $order = Orboni_LatePoint_Orders::order($order_id);
        if ($order && (string) $order->status !== LATEPOINT_ORDER_STATUS_CANCELLED && Orboni_LatePoint_Orders::due_minor($order_id) <= 0) {
            return 'elsewhere';
        }

        return 'closed';
    }

    /**
     * What happened to the order's crypto payment, under its confirmation,
     * and "Pay with crypto" while it can be paid. Right after the customer
     * booked (`$fresh`, the booking form's own submit), the page they are
     * sent to, which the plugin's script follows; reopened later, never.
     */
    public static function status_box($order_id, $fresh)
    {
        $state = self::state($order_id);
        $said = (string) get_transient('orboni_latepoint_say_'.(int) $order_id);
        if ($said !== '') {
            delete_transient('orboni_latepoint_say_'.(int) $order_id);
        }
        [$said, $link] = array_pad(explode("\n", $said, 2), 2, '');
        $texts = [
            'paid' => __('Your payment is complete, and your booking is confirmed. Thank you.', 'orboni-for-latepoint'),
            'moving' => self::on_its_way(),
            'open' => __('Your booking holds its time while you pay. Pay in crypto on Orboni\'s payment page to confirm it.', 'orboni-for-latepoint'),
            'expired' => __('The payment page closed before a payment arrived, so your booking was released and its time is free again. Pay with crypto to book the same time again while it is still free.', 'orboni-for-latepoint'),
            'elsewhere' => __('This booking was paid another way. Thank you.', 'orboni-for-latepoint'),
            'left' => __('The crypto payment was cancelled, and your booking released. Pay with crypto to book the same time again while it is still free.', 'orboni-for-latepoint'),
            'kept' => __('The payment page you left was closed. Your booking keeps its time for now: a payment sent to another payment page of it may still arrive. If none does, the booking is released.', 'orboni-for-latepoint'),
            'checking' => __('Your payment could not be checked just now. If you paid, your booking is confirmed by itself once the payment is confirmed; you can close this page.', 'orboni-for-latepoint'),
        ];
        $what = $state;
        // A line for this view only: what the customer just did, while the order's own record says nothing more.
        if ($said !== '' && in_array($state, ['open', 'expired'], true)) {
            $what = $said;
        }
        // Released, and its time since booked by someone else or started: "Pay with crypto" could not bring it back.
        if ($state === 'expired' && ! in_array($what, ['moving', 'held', 'settle', 'checking'], true)) {
            $why = Orboni_LatePoint_Checkout::why_not_again($order_id);
            $what = $why !== '' ? $why : $what;
        }
        // A page left open for its coin, on an order whose bookings were released: never "keeps its time".
        if ($what === 'left_open' && $state === 'expired') {
            $what = 'left_open_released';
        }
        $text = $texts[$what] ?? Orboni_LatePoint_Checkout::refusal($what, Orboni_LatePoint_Orders::currency($order_id));
        $payable = in_array($state, ['open', 'expired'], true) && ! in_array($what, ['moving', 'held', 'settle', 'checking', 'taken', 'past', 'cancelled'], true);
        $url = $payable ? (in_array($what, ['left_open', 'left_open_released'], true) && $link !== '' ? $link : self::pay_url($order_id)) : '';
        $go = '';
        // Sent on only right after the booking form's own submit, and only when nothing else is to be said:
        // never from a confirmation reopened after a refusal, which would send the customer round again.
        if ($payable && $fresh && $state === 'open' && $said === '') {
            $intent = Orboni_LatePoint_Orders::intent($order_id);
            $made = $intent ? Orboni_LatePoint_Checkout::made((int) $intent->id) : null;
            $go = is_array($made) && is_string($made['url'] ?? null) ? (string) $made['url'] : $url;
            $text = __('Your booking holds its time while you pay. Taking you to Orboni\'s payment page to pay in crypto…', 'orboni-for-latepoint');
        }
        $good = in_array($what, ['paid', 'moving', 'held', 'open', 'elsewhere', 'checking', 'checking_page', 'left_open', 'left_open_released', 'kept'], true);

        $html = '<div class="orboni-latepoint-status orboni-latepoint-status-'.esc_attr($what).($good ? ' is-good' : ' is-bad').'" role="status"'
            .($go !== '' ? ' data-orboni-latepoint-redirect="'.esc_url($go).'"' : '').'>';
        $html .= '<p>'.esc_html($text).'</p>';
        if ($url !== '') {
            $html .= '<p><a class="latepoint-btn latepoint-btn-primary orboni-latepoint-pay-link" href="'.esc_url($go !== '' ? $go : $url).'">'.esc_html__('Pay with crypto', 'orboni-for-latepoint').'</a></p>';
        }

        return $html.'</div>';
    }
}
