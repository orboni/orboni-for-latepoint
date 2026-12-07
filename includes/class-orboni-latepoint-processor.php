<?php

use LatePoint\Misc\BookedPeriod;
use LatePoint\Misc\Filter;

defined('ABSPATH') || exit;

/**
 * Crypto in LatePoint: a payment processor (`orboni`, "Crypto (Orboni)")
 * with one payment method (`crypto`, "Crypto") offered when the customer
 * pays now, as LatePoint's own Stripe, PayPal and Razorpay are.
 *
 * LatePoint saves an order only when its processor answers for the
 * payment, and Stripe pays in the browser before it does. A crypto payment
 * is final minutes later, often after the customer has left the page, so
 * crypto answers as LatePoint's own "pay later" does: nothing paid yet, no
 * error. LatePoint then saves the order unpaid, its bookings as Payment
 * Pending ({@see new_booking()}), which hold their time
 * ({@see hold_periods()}) while the customer pays on Orboni's page, where
 * the booking's confirmation sends them ({@see confirmation_box()}). The
 * page is made before LatePoint saves anything ({@see process()}), so what
 * Orboni refuses is said on the booking form, with nothing saved.
 */
class Orboni_LatePoint_Processor
{
    /** @var int the order LatePoint is saving from a crypto intent in this request: its new bookings wait as Payment Pending */
    private static $converting = 0;

    /** @var bool the booking form's own confirmation step is loading in this request (its final submit) */
    private static $fresh = false;

    /** @var list<OsBookingModel>|null the bookings crypto holds, read once a request */
    private static $holds = null;

    public static function register()
    {
        add_filter('latepoint_payment_processors', [self::class, 'processors']);
        add_filter('latepoint_get_all_payment_times', [self::class, 'all_times']);
        add_filter('latepoint_get_enabled_payment_times', [self::class, 'enabled_times'], 20);
        add_filter('latepoint_enabled_payment_methods_for_payment_time', [self::class, 'methods_for_time'], 20, 2);
        add_filter('latepoint_process_payment_for_order_intent', [self::class, 'process'], 10, 2);
        add_filter('latepoint_process_payment_for_transaction_intent', [self::class, 'process_transaction'], 10, 2);
        add_action('latepoint_step_payment__pay_content', [self::class, 'pay_step'], 10, 1);
        add_filter('latepoint_step_show_next_btn_rules', [self::class, 'next_button'], 10, 2);
        add_action('latepoint_order_intent_converted', [self::class, 'converted'], 10, 2);
        add_filter('latepoint_order_item_original_object', [self::class, 'new_booking'], 20, 2);
        add_action('latepoint_booking_created', [self::class, 'booking_created'], 5, 1);
        add_filter('latepoint_get_booked_periods', [self::class, 'hold_periods'], 10, 2);
        add_filter('latepoint_booking_statuses', [self::class, 'statuses']);
        add_action('latepoint_load_step', [self::class, 'loading_step'], 5, 2);
        add_action('latepoint_step_confirmation_head_info_after', [self::class, 'confirmation_box'], 10, 1);
        add_filter('latepoint_order_confirmation_message_title', [self::class, 'confirmation_title'], 20, 2);
        add_filter('latepoint_order_confirmation_message_content', [self::class, 'confirmation_content'], 20, 2);
        add_action('latepoint_wp_enqueue_scripts', [self::class, 'scripts']);
        add_filter('latepoint_clean_layout_js_files', [self::class, 'clean_layout_scripts']);
        add_filter('latepoint_clean_layout_css_files', [self::class, 'clean_layout_styles']);
    }

    /**
     * Among LatePoint's payment processors (Settings → Payments → Payment
     * Processors). Its labels are translated once WordPress can.
     *
     * @param  mixed  $processors
     * @return array<string, mixed>
     */
    public static function processors($processors)
    {
        $processors = is_array($processors) ? $processors : [];
        $ready = did_action('after_setup_theme') > 0;
        $processors[Orboni_LatePoint_Settings::PROCESSOR] = [
            'code' => Orboni_LatePoint_Settings::PROCESSOR,
            'name' => $ready ? __('Crypto (Orboni)', 'orboni-for-latepoint') : 'Crypto (Orboni)',
            'front_name' => $ready ? __('Crypto', 'orboni-for-latepoint') : 'Crypto',
            'image_url' => self::image_url(),
        ];

        return $processors;
    }

    /** The method as LatePoint lists it: its name, its label on the booking form, its picture. @return array<string, string> */
    private static function method()
    {
        return [
            'name' => __('Crypto', 'orboni-for-latepoint'),
            'label' => __('Crypto', 'orboni-for-latepoint'),
            'image_url' => self::image_url(),
        ];
    }

    private static function image_url()
    {
        return plugins_url('assets/crypto.svg', ORBONI_LATEPOINT_FILE);
    }

    /**
     * Crypto among every way to pay now, as LatePoint lists them (its admin's
     * payment method names). Never "pay later": the customer pays on
     * Orboni's page right after booking.
     *
     * @param  mixed  $times
     * @return mixed
     */
    public static function all_times($times)
    {
        if (is_array($times)) {
            $times[LATEPOINT_PAYMENT_TIME_NOW][Orboni_LatePoint_Settings::METHOD][Orboni_LatePoint_Settings::PROCESSOR] = self::method();
        }

        return $times;
    }

    /**
     * Crypto offered on the booking form while its toggle is on, never on
     * LatePoint's invoice payment form (crypto pays a booking, not an invoice
     * later). While it cannot take a payment (no secret key of the current
     * Environment's mode, a currency Orboni does not take) it is left out
     * when another way to pay now remains; when it is the only one, it stays,
     * and the booking is refused when it is sent, saying why: with no way to
     * pay now at all, LatePoint would book the time unpaid.
     *
     * @param  mixed  $times
     * @return mixed
     */
    public static function enabled_times($times)
    {
        if (! is_array($times) || ! Orboni_LatePoint_Settings::enabled() || self::invoice_form()) {
            return $times;
        }
        if (! Orboni_LatePoint_Settings::is_ready() && ! empty($times[LATEPOINT_PAYMENT_TIME_NOW])) {
            return $times;
        }
        $times[LATEPOINT_PAYMENT_TIME_NOW][Orboni_LatePoint_Settings::METHOD][Orboni_LatePoint_Settings::PROCESSOR] = self::method();

        return $times;
    }

    /**
     * Crypto left out of the payment methods of a booking under $1 in dollars
     * while another method remains for it. When crypto is the only one, it
     * stays, and the booking is refused when it is sent, saying why: with no
     * method at all, LatePoint would book the time unpaid.
     *
     * @param  mixed  $methods
     * @return mixed
     */
    public static function methods_for_time($methods, $time = '')
    {
        if (! is_array($methods) || $time !== LATEPOINT_PAYMENT_TIME_NOW || ! isset($methods[Orboni_LatePoint_Settings::METHOD][Orboni_LatePoint_Settings::PROCESSOR]) || ! self::cart_too_small()) {
            return $methods;
        }
        $without = $methods;
        unset($without[Orboni_LatePoint_Settings::METHOD][Orboni_LatePoint_Settings::PROCESSOR]);
        if ($without[Orboni_LatePoint_Settings::METHOD] === []) {
            unset($without[Orboni_LatePoint_Settings::METHOD]);
        }

        return $without !== [] ? $without : $methods;
    }

    /** LatePoint's invoice payment form ("Pay" on an invoice or a payment link), which pays with an intent crypto cannot wait on. */
    private static function invoice_form()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the name of the route LatePoint is answering, compared only.
        $route = isset($_POST['route_name']) && is_string($_POST['route_name']) ? sanitize_key(wp_unslash($_POST['route_name'])) : '';

        return strpos($route, 'invoices__') === 0;
    }

    /** The booking form's cart asks less than $1 in dollars now: crypto is not offered for it. */
    private static function cart_too_small()
    {
        if (! class_exists('OsStepsHelper') || ! isset(OsStepsHelper::$cart_object) || ! OsStepsHelper::$cart_object instanceof OsCartModel || Orboni_LatePoint_Settings::currency() !== 'USD') {
            return false;
        }
        $cart = OsStepsHelper::$cart_object;
        if ($cart->is_empty()) {
            return false;
        }
        $amount = Orboni_LatePoint_Settings::minor((float) $cart->amount_to_charge(), 'USD');

        return $amount > 0 && $amount < Orboni_LatePoint_Settings::MIN_CENTS;
    }

    /**
     * LatePoint asks each processor to take the payment before it saves the
     * order. Crypto is paid on Orboni's page, after: its page is made now,
     * before anything is saved, and the answer is LatePoint's own for a
     * payment not made yet (no transaction, no error), so LatePoint saves the
     * order unpaid, as it saves one paid later. What crypto cannot take
     * (a currency Orboni does not take, under $1, too many from one visitor,
     * no key, Orboni refusing the page) is an error on the intent: LatePoint
     * saves nothing, and its booking form says why.
     *
     * @param  mixed  $result
     * @param  mixed  $intent
     * @return mixed
     */
    public static function process($result, $intent)
    {
        if (! $intent instanceof OsOrderIntentModel || ! OsPaymentsHelper::should_processor_handle_payment_for_order_intent(Orboni_LatePoint_Settings::PROCESSOR, $intent)) {
            return $result;
        }
        if ($intent->get_payment_data_value('method') !== Orboni_LatePoint_Settings::METHOD) {
            return $result;
        }
        if ($intent->get_payment_data_value('time') !== LATEPOINT_PAYMENT_TIME_NOW) {
            return self::refuse($intent, 'later');
        }

        $page = Orboni_LatePoint_Checkout::page_for_intent($intent);
        if (is_wp_error($page)) {
            return self::refuse($intent, $page->get_error_code());
        }

        // Not paid yet: LatePoint saves the order without a transaction.
        return ['status' => LATEPOINT_STATUS_ERROR, 'message' => ''];
    }

    /**
     * An error LatePoint's booking form shows, the payment methods again
     * when that step is on the form; the intent stays as it was.
     *
     * @return array<string, string>
     */
    private static function refuse(OsOrderIntentModel $intent, $code)
    {
        $message = Orboni_LatePoint_Checkout::refusal($code, Orboni_LatePoint_Settings::currency());
        $intent->add_error('send_to_step', $message, 'payment__methods');

        return ['status' => LATEPOINT_STATUS_ERROR, 'message' => $message];
    }

    /**
     * LatePoint's invoice payment form chose crypto (it is not offered
     * there): refused, since LatePoint saves a payment there only once it
     * is made.
     *
     * @param  mixed  $result
     * @param  mixed  $intent
     * @return mixed
     */
    public static function process_transaction($result, $intent)
    {
        if (! $intent instanceof OsTransactionIntentModel || $intent->get_payment_data_value('processor') !== Orboni_LatePoint_Settings::PROCESSOR) {
            return $result;
        }
        $message = __('Crypto pays a booking when it is made, not an invoice later. Please choose another payment method.', 'orboni-for-latepoint');
        $intent->add_error('payment_error', $message);

        return ['status' => LATEPOINT_STATUS_ERROR, 'message' => $message];
    }

    /**
     * The booking form's payment step with crypto chosen: what happens next,
     * in LatePoint's own payment method box.
     *
     * @param  mixed  $cart
     */
    public static function pay_step($cart)
    {
        if (! $cart instanceof OsCartModel || ! OsPaymentsHelper::should_processor_handle_payment_for_cart(Orboni_LatePoint_Settings::PROCESSOR, $cart)) {
            return;
        }
        echo '<div class="lp-payment-method-content" data-payment-method="'.esc_attr(Orboni_LatePoint_Settings::METHOD).'">';
        echo '<div class="lp-payment-method-content-i orboni-latepoint-pay">';
        echo '<p>'.esc_html__('When you confirm, your booking is saved and holds its time while you pay in crypto on Orboni\'s payment page: USDT, USDC, BTC, ETH and more, sent from your own wallet. Your booking is confirmed as soon as the payment arrives.', 'orboni-for-latepoint').'</p>';
        echo '</div></div>';
    }

    /**
     * LatePoint hides "Next" on the payment step until its processor's
     * script has made the card form; crypto has none, so it shows it.
     *
     * @param  mixed  $rules
     * @return mixed
     */
    public static function next_button($rules, $step_code = '')
    {
        if (is_array($rules) && $step_code === 'payment__pay' && class_exists('OsStepsHelper') && isset(OsStepsHelper::$cart_object)
            && OsStepsHelper::$cart_object instanceof OsCartModel && OsStepsHelper::$cart_object->payment_processor === Orboni_LatePoint_Settings::PROCESSOR) {
            $rules['payment__pay'] = true;
        }

        return $rules;
    }

    /**
     * LatePoint saved the order from an intent whose page crypto made in
     * this request: the page, its mode, its currency and what it charges are
     * kept on the order, its read-backs scheduled, and its bookings, built
     * next, wait as Payment Pending.
     *
     * @param  mixed  $intent
     * @param  mixed  $order
     */
    public static function converted($intent, $order)
    {
        if (! $intent instanceof OsOrderIntentModel || ! $order instanceof OsOrderModel || empty($order->id)) {
            return;
        }
        $made = Orboni_LatePoint_Checkout::made((int) $intent->id);
        if ($made === null || $intent->get_payment_data_value('processor') !== Orboni_LatePoint_Settings::PROCESSOR) {
            return;
        }
        $order_id = (int) $order->id;
        self::$converting = $order_id;
        $known = Orboni_LatePoint_Orders::sessions($order_id);
        $first = Orboni_LatePoint_Orders::meta($order_id, Orboni_LatePoint_Orders::META_INTENT) === '';
        $sessions = array_values(array_unique(array_merge($known, array_values(array_filter((array) ($made['sessions'] ?? [$made['session']]), 'is_string')))));
        Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_INTENT, (string) (int) $intent->id);
        Orboni_LatePoint_Orders::set_list($order_id, Orboni_LatePoint_Orders::META_SESSIONS, $sessions);
        Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_SESSION, (string) $made['session']);
        Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_AMOUNT, (string) $made['priced']);
        Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_ATTEMPT, (string) (int) $made['attempt']);
        Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_EXPIRES, (string) (int) $made['expires']);
        if ($first) {
            Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_MODE, (string) $made['mode']);
            Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_CURRENCY, (string) $made['currency']);
            Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_CHARGE, (string) $intent->charge_amount);
            Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_PORTION, $intent->get_payment_data_value('portion') ?: LATEPOINT_PAYMENT_PORTION_FULL);
            Orboni_LatePoint_Orders::set_meta($order_id, Orboni_LatePoint_Orders::META_VISITOR, (string) ($made['visitor'] ?? ''));
            Orboni_LatePoint_Orders::note($order_id, sprintf(
                /* translators: 1: Orboni checkout session id, 2: the amount, with its currency */
                __('Customer sent to the Orboni payment page (session %1$s, %2$s). The order\'s bookings wait as Payment Pending and hold their time until it is paid, or until the page runs out.', 'orboni-for-latepoint'),
                (string) $made['session'],
                Orboni_LatePoint_Settings::format_minor((int) $made['amount'], (string) $made['currency'])
            ));
            Orboni_LatePoint_Orders::schedule($order_id, (int) $made['expires']);
        }
    }

    /**
     * A new booking of the order crypto is saving: it waits as Payment
     * Pending, LatePoint's own status for a booking waiting for its payment,
     * which this plugin holds the time of.
     *
     * @param  mixed  $booking
     * @param  mixed  $order_item
     * @return mixed
     */
    public static function new_booking($booking, $order_item = null)
    {
        if (self::$converting > 0 && $booking instanceof OsBookingModel && $booking->is_new_record() && $order_item instanceof OsOrderItemModel
            && (int) $order_item->order_id === self::$converting) {
            $booking->status = Orboni_LatePoint_Orders::PAYMENT_PENDING;
        }

        return $booking;
    }

    /**
     * LatePoint's own Payment Pending (`payment_pending`, which it counts
     * among the statuses that need the site's action) among its booking
     * statuses, where the free plugin leaves it out: LatePoint then saves a
     * booking with it (`update_status()` takes only a listed status), and its
     * admin's booking form keeps it instead of offering another.
     *
     * @param  mixed  $statuses
     * @return mixed
     */
    public static function statuses($statuses)
    {
        if (is_array($statuses) && ! isset($statuses[Orboni_LatePoint_Orders::PAYMENT_PENDING])) {
            $statuses[Orboni_LatePoint_Orders::PAYMENT_PENDING] = __('Payment Pending', 'orboni-for-latepoint');
        }

        return $statuses;
    }

    /**
     * A booking of the order crypto is saving, saved: marked as one this
     * plugin holds, before LatePoint's notifications for it run.
     *
     * @param  mixed  $booking
     */
    public static function booking_created($booking)
    {
        if (self::$converting <= 0 || ! $booking instanceof OsBookingModel || (string) $booking->status !== Orboni_LatePoint_Orders::PAYMENT_PENDING) {
            return;
        }
        if (Orboni_LatePoint_Orders::order_of_booking($booking) !== self::$converting) {
            return;
        }
        $marks = Orboni_LatePoint_Orders::booking_marks(self::$converting);
        $marks[(string) (int) $booking->id] = 'held';
        Orboni_LatePoint_Orders::set_list(self::$converting, Orboni_LatePoint_Orders::META_BOOKINGS, $marks);
        self::$holds = null;
    }

    /**
     * A crypto order's bookings waiting as Payment Pending block their time
     * as booked, whatever statuses the site's "Statuses that block timeslot"
     * names, while the customer pays: LatePoint's availability (the booking
     * form's times, its check before it saves an order) counts them. Not when
     * the site's own statuses count them already, and not a booking the
     * filter leaves out.
     *
     * @param  mixed  $periods
     * @param  mixed  $filter
     * @return mixed
     */
    public static function hold_periods($periods, $filter = null)
    {
        if (! is_array($periods) || ! $filter instanceof Filter) {
            return $periods;
        }
        $statuses = is_array($filter->statuses) ? $filter->statuses : [];
        if ($statuses === [] || in_array(Orboni_LatePoint_Orders::PAYMENT_PENDING, $statuses, true)) {
            return $periods;
        }
        $from = (string) $filter->date_from;
        $to = $filter->date_to ? (string) $filter->date_to : $from;
        $excluded = array_map('intval', (array) $filter->exclude_booking_ids);
        foreach (self::holds() as $booking) {
            if ($from !== '' && ((string) $booking->start_date < $from || (string) $booking->start_date > $to)) {
                continue;
            }
            if (in_array((int) $booking->id, $excluded, true) || ! self::matches($booking, $filter)) {
                continue;
            }
            $periods[] = BookedPeriod::create_from_booking_model($booking);
        }

        return $periods;
    }

    /** The resources a filter asks about: its agent, location and service, or its connections. */
    private static function matches(OsBookingModel $booking, Filter $filter)
    {
        if (! empty($filter->connections)) {
            foreach ((array) $filter->connections as $connection) {
                if ((int) ($connection->agent_id ?? 0) === (int) $booking->agent_id && (int) ($connection->service_id ?? 0) === (int) $booking->service_id
                    && (int) ($connection->location_id ?? 0) === (int) $booking->location_id) {
                    return true;
                }
            }

            return false;
        }
        foreach (['agent_id', 'location_id', 'service_id'] as $field) {
            $wanted = $filter->$field;
            if (empty($wanted)) {
                continue;
            }
            $wanted = array_map('intval', is_array($wanted) ? $wanted : [$wanted]);
            if (! in_array((int) $booking->$field, $wanted, true)) {
                return false;
            }
        }

        return true;
    }

    /** The bookings crypto holds are read again: one changed in this request. */
    public static function forget_holds()
    {
        self::$holds = null;
    }

    /**
     * The bookings crypto holds now: Payment Pending, of an order made with
     * crypto, from yesterday on (an earlier one holds no time anyone can
     * book). Read once a request (LatePoint asks for every day and resource),
     * in two queries.
     *
     * @return list<OsBookingModel>
     */
    private static function holds()
    {
        global $wpdb;

        if (self::$holds !== null) {
            return self::$holds;
        }
        self::$holds = [];
        $since = gmdate('Y-m-d', time() - DAY_IN_SECONDS);
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LatePoint's own tables, as they are now: what holds a time must not be read from a cache.
        $ids = (array) $wpdb->get_col($wpdb->prepare(
            'SELECT b.id FROM %i b JOIN %i i ON i.id = b.order_item_id JOIN %i m ON m.object_id = i.order_id AND m.meta_key = %s WHERE b.status = %s AND b.start_date >= %s',
            LATEPOINT_TABLE_BOOKINGS,
            LATEPOINT_TABLE_ORDER_ITEMS,
            LATEPOINT_TABLE_ORDER_META,
            Orboni_LatePoint_Orders::META_INTENT,
            Orboni_LatePoint_Orders::PAYMENT_PENDING,
            $since
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if ($ids === []) {
            return self::$holds;
        }
        $found = (new OsBookingModel)->where(['id' => $ids])->get_results_as_models();
        $found = $found instanceof OsBookingModel ? [$found] : (is_array($found) ? $found : []);
        foreach ($found as $booking) {
            if ($booking instanceof OsBookingModel && ! $booking->is_new_record()) {
                self::$holds[] = $booking;
            }
        }

        return self::$holds;
    }

    /**
     * LatePoint loads a step of the booking form: its confirmation, after the
     * customer confirmed (the form's own submit, answered as JSON), sends a
     * crypto customer on to Orboni's page. Reopened from a link (LatePoint's
     * intent key), LatePoint draws it into its page (`html`), and it does not.
     *
     * @param  mixed  $step_code
     * @param  mixed  $format
     */
    public static function loading_step($step_code, $format = '')
    {
        if ($step_code === 'confirmation' && $format === 'json') {
            self::$fresh = true;
        }
    }

    /**
     * Under the booking's confirmation: what happened to the crypto payment,
     * "Pay with crypto" while it can be paid; right after booking, the page
     * the customer is sent to (the plugin's script follows it).
     *
     * @param  mixed  $order
     */
    public static function confirmation_box($order)
    {
        if (! $order instanceof OsOrderModel || ! Orboni_LatePoint_Orders::ours((int) $order->id)) {
            return;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html() and esc_url() throughout.
        echo Orboni_LatePoint_Plugin::status_box((int) $order->id, self::$fresh);
    }

    /**
     * The confirmation's heading for a crypto booking not paid yet (LatePoint
     * 5.7 and later ask): it is not confirmed until the money arrives.
     *
     * @param  mixed  $title
     * @param  mixed  $order
     * @return mixed
     */
    public static function confirmation_title($title, $order = null)
    {
        if (! $order instanceof OsOrderModel || ! Orboni_LatePoint_Orders::ours((int) $order->id)) {
            return $title;
        }
        $titles = [
            'open' => __('Waiting for your payment', 'orboni-for-latepoint'),
            'expired' => __('Booking released', 'orboni-for-latepoint'),
            'moving' => __('Payment on its way', 'orboni-for-latepoint'),
            'held' => __('Payment received', 'orboni-for-latepoint'),
        ];
        $state = Orboni_LatePoint_Plugin::state((int) $order->id);
        if ($state === 'paid' || $state === 'elsewhere') {
            return $title;
        }

        return $titles[$state] ?? __('Booking not confirmed', 'orboni-for-latepoint');
    }

    /**
     * The confirmation's line under its heading, for a crypto booking not
     * paid yet: the plugin's box says what happens instead.
     *
     * @param  mixed  $content
     * @param  mixed  $order
     * @return mixed
     */
    public static function confirmation_content($content, $order = null)
    {
        if (! $order instanceof OsOrderModel || ! Orboni_LatePoint_Orders::ours((int) $order->id)) {
            return $content;
        }
        $state = Orboni_LatePoint_Plugin::state((int) $order->id);

        return $state === 'paid' || $state === 'elsewhere' ? $content : '';
    }

    /** The plugin's script and style on the site's pages, beside LatePoint's own. */
    public static function scripts()
    {
        if (! Orboni_LatePoint_Settings::enabled()) {
            return;
        }
        wp_enqueue_style('orboni-latepoint-front', plugins_url('assets/front.css', ORBONI_LATEPOINT_FILE), [], ORBONI_LATEPOINT_VERSION);
        wp_enqueue_script('orboni-latepoint-front', plugins_url('assets/front.js', ORBONI_LATEPOINT_FILE), ['jquery'], ORBONI_LATEPOINT_VERSION, true);
    }

    /**
     * @param  mixed  $files
     * @return mixed
     */
    public static function clean_layout_scripts($files)
    {
        if (is_array($files) && Orboni_LatePoint_Settings::enabled()) {
            $files[] = 'orboni-latepoint-front';
        }

        return $files;
    }

    /**
     * @param  mixed  $files
     * @return mixed
     */
    public static function clean_layout_styles($files)
    {
        if (is_array($files) && Orboni_LatePoint_Settings::enabled()) {
            $files[] = 'orboni-latepoint-front';
        }

        return $files;
    }
}
