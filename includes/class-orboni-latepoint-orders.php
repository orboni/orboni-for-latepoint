<?php

use LatePoint\Misc\BookingRequest;

defined('ABSPATH') || exit;

/**
 * An Orboni checkout session, read back, onto its LatePoint order. The one
 * place an order changes: the webhook, the customer's return, the page's
 * back link and the scheduled check all come here with the session as Orboni
 * shows it now, so the order follows whatever arrives first, twice or out of
 * order.
 *
 * A crypto order is made by LatePoint's own booking form before it is paid,
 * as LatePoint makes one paid later: its bookings wait as Payment Pending
 * and hold their time ({@see Orboni_LatePoint_Processor::hold_periods()}).
 *
 * - complete + paid → a LatePoint transaction (the page as its token), the
 *   order's invoice paid, its payment status Fully Paid (Partially Paid for a
 *   deposit), and its bookings given LatePoint's default status for their
 *   service (Approved, unless the site approves by hand); LatePoint's own
 *   notifications run on those changes, once;
 * - on its way (processing), short of the amount (partially_paid) or held
 *   for the site's review (held) → a note; the bookings keep their time;
 * - expired with nothing paid and no money on any page → the bookings
 *   cancelled, so their time is free, and the order cancelled;
 * - paid late, up to a day after the page ended: the money is recorded, and
 *   the bookings come back while their time is still free and ahead;
 *   otherwise they stay cancelled, and the site's admin is emailed;
 * - money that paid it left the chain → the transaction Failed, the payment
 *   status counted again, and bookings that have not started cancelled; one
 *   that started is left, and the admin emailed. Paid in full again → given
 *   back. Nothing else takes a paid order back;
 * - cancelled or deleted in the admin, or paid another way → its pages that
 *   can still be paid, late payments included, are closed at Orboni; never
 *   one money is on its way to, which a note names instead.
 *
 * An order is marked in steps, and LatePoint's work for a paid order can stop
 * half way (another plugin ending the request in an email). {@see META_STEP}
 * keeps how far the order got and which page paid it, and
 * {@see META_ACTIONS} whether that work began, so a later call does what is
 * left without doing anything twice.
 *
 * The notes are the order's own, shown in its "Crypto payment" box (LatePoint
 * → Orders → the order); the customer hears only LatePoint's own
 * notifications. Money that needs the admins' hand also gets one email to the
 * site's admin address ({@see alert()}).
 */
class Orboni_LatePoint_Orders
{
    /** The LatePoint order intent the order was made from: every page of the order is made for it. */
    public const META_INTENT = '_orboni_intent';

    /** The session the order is paid on now. */
    public const META_SESSION = '_orboni_session_id';

    /** Every session made for the order, as JSON: a customer may still pay an older one. */
    public const META_SESSIONS = '_orboni_session_ids';

    /** What the current session asks and of whom: "<amount><currency> <a hash of the session's body>". */
    public const META_AMOUNT = '_orboni_amount';

    public const META_ATTEMPT = '_orboni_attempt';

    public const META_EXPIRES = '_orboni_expires_at';

    /** What was last applied, by page, as JSON: "status:payment_status". The same state twice adds no second note. */
    public const META_STATE = '_orboni_state';

    /**
     * How far its payment got, and the page that paid it, in one value:
     * "paying cs_…", "paid cs_…", "refused cs_…", "reversing cs_…" or
     * "reversed cs_…".
     */
    public const META_STEP = '_orboni_step';

    /**
     * When the order reached its step: one round of it (paid, taken back,
     * paid again) told from the next, though the step reads the same.
     */
    public const META_STEP_AT = '_orboni_step_at';

    /** The webhook events already taken, as JSON, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = '_orboni_events';

    /** "began" once LatePoint's work for the payment started (its transaction saved), "ended" once all of it returned. */
    public const META_ACTIONS = '_orboni_actions';

    /** Sessions already said, in a note, to carry another site's marker (JSON). */
    public const META_FOREIGN = '_orboni_foreign';

    /** Sessions already said, in a note, to be passed over: their mode's key is gone and they can no longer be paid (JSON). */
    public const META_KEYLESS = '_orboni_keyless';

    /** What the payment page took: coin, amount, network (JSON). */
    public const META_PAID = '_orboni_payment';

    /** The reasons the site's admin was emailed about (JSON). */
    public const META_ALERTED = '_orboni_alerted';

    /** "live" or "test": LatePoint's payments Environment when the customer booked. */
    public const META_MODE = '_orboni_mode';

    /** The currency the order's pages ask in: the processor's when the customer booked. */
    public const META_CURRENCY = '_orboni_currency';

    /** What the booking form charged now (a decimal: the deposit, or the full price), and which portion. */
    public const META_CHARGE = '_orboni_charge';

    public const META_PORTION = '_orboni_portion';

    /** The order's notes, oldest first (JSON: [time, text] each). */
    public const META_NOTES = '_orboni_notes';

    /** The LatePoint transaction a page that paid the order made, and the invoice it paid. */
    public const META_TRANSACTION = '_orboni_transaction';

    public const META_INVOICE = '_orboni_invoice';

    /**
     * What this plugin did to each of the order's bookings, by booking (JSON):
     * "held", "granted:<status>", "released", "reversed", "kept". Only those it
     * set are changed again, and only while they still have the status it set.
     */
    public const META_BOOKINGS = '_orboni_bookings';

    /** "expired" or "reversed" while this plugin, not an admin, cancelled the order. */
    public const META_CLOSED = '_orboni_closed';

    /** The visitor who made the order's newest page (a hash of their address): their open crypto bookings are counted. */
    public const META_VISITOR = '_orboni_visitor';

    /** Why a payment that arrived gave no booking: "taken", "past", "cancelled". */
    public const META_REFUSED = '_orboni_refused';

    /** The page paid in full again after its money left the chain, while that is being recorded: LatePoint's "transaction created" is not run for it twice. */
    public const META_AGAIN = '_orboni_again';

    /**
     * A paid order's other pages, still to be closed: kept ("<time> <token>
     * <pages not read or closed> <pages> <round>", {@see keep_close()}) while
     * a webhook's request, or one that could not have the order's lock,
     * leaves the close to {@see CLOSE_HOOK} or the order's next read-back.
     */
    public const META_CLOSE = '_orboni_close';

    /** The pages read open past their time, with the end kept for each (JSON): when it really ran out ({@see keep_end()}). */
    public const META_ENDS = '_orboni_ends';

    /** The pages paid in full while the order did not wait for them ({@see left_alone()}), as JSON: never "short". */
    public const META_ALONE = '_orboni_alone';

    /** The pages the back link left open for the coin chosen on them, said once each (JSON). */
    public const META_SPARED = '_orboni_spared';

    /**
     * The pages the customer's own cancel left open for the coin chosen on
     * them, each with its end (JSON, page => time): closed an hour after it
     * ({@see close_spared()}).
     */
    public const META_CANCEL_SPARED = '_orboni_cancel_spared';

    /** Seconds after its end that a page with a coin chosen may still get a transfer sent from an exchange. */
    private const COIN_SECONDS = 3600;

    /** The WP-Cron event that closes what a webhook's request kept: its answer never waits on Orboni. */
    public const CLOSE_HOOK = 'orboni_latepoint_close_kept';

    /** Seconds after a webhook's request kept its close before the event runs: that request holds the order's lock until it ends. */
    private const CLOSE_DELAY = 60;

    /** What the order's screen posts as the order's step when it was opened ({@see Orboni_LatePoint_Admin::order_box()}). */
    public const SHOWN_FIELD = 'orboni_latepoint_shown';

    public const EVENTS_KEPT = 30;

    public const NOTES_KEPT = 100;

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    private const PAYING = 'paying';

    private const PAID = 'paid';

    private const REFUSED_STEP = 'refused';

    private const REVERSING = 'reversing';

    private const REVERSED_STEP = 'reversed';

    /** The scheduled read-back (WP-Cron). */
    public const CHECK_HOOK = 'orboni_latepoint_check_order';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still take a payment on it. */
    private const LATE_HOURS = 25;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * An order on its way or held for review is read back, further apart the
     * longer ago its page ended (at most this many minutes), for as long as
     * Orboni watches a transfer on its way (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /** The order's newest pages read by a check: a customer may have paid an older one. */
    private const PAGES_READ = 10;

    /** LatePoint's booking statuses this plugin sets. */
    public const PAYMENT_PENDING = 'payment_pending';

    public const CANCELLED = 'cancelled';

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /** @var array<string, true> pages closed in this request: a status change that follows does not read them again */
    private static $closed = [];

    /** @var bool while this plugin changes an order or a booking itself: its own change closes no page */
    private static $changing = false;

    /** @var array<int, array{why: string, record: array<string, mixed>}> orders whose pages are closed once the request ends */
    private static $later = [];

    /** @var array<int, string> orders another hand recorded a payment for in this request, by the processor's name */
    private static $paid_elsewhere = [];

    /** @var array<int, bool> orders whose total an admin changed in this request */
    private static $repriced = [];

    /** @var bool this request is Orboni's webhook: a paid order's other pages are closed apart from it */
    private static $answering = false;

    /** @var array<int, true> paid orders whose other pages are closed once this request's answer is sent */
    private static $paid_closes = [];

    /** @var array<int, array<string, mixed>|string> by order, the page that kept its bookings from being released in this request ({@see coin_page()}) */
    private static $holder = [];

    /** @var array<string, int> ends known in this request beyond the order's meta: pages found run out after they were read open past their time ({@see ran_out_now()}), and a deleted order's ends kept ({@see close_pages()}) */
    private static $ran_out = [];

    /** @var bool */
    private static $hooked = false;

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        add_action(self::CLOSE_HOOK, [self::class, 'close_queued']);
        // A booking cancelled: its order's pages close once none of its bookings waits.
        add_action('latepoint_booking_updated', [self::class, 'booking_updated'], 10, 2);
        // An order cancelled on its screen.
        add_action('latepoint_order_updated', [self::class, 'order_updated'], 10, 2);
        // A booking deleted (the bookings list, or its order deleted), before its row goes.
        add_action('latepoint_booking_will_be_deleted', [self::class, 'booking_deleting'], 10, 1);
        // A booking removed from its order on the order's screen (before 5.7, LatePoint deletes its bookings without a word).
        add_action('latepoint_order_item_will_be_deleted', [self::class, 'item_deleting'], 10, 1);
        // An order deleted (LatePoint 5.7.9 or later says so), before its meta goes.
        add_action('latepoint_order_will_be_deleted', [self::class, 'order_deleting'], 10, 1);
        // Paid another way: an admin's transaction, another processor.
        add_action('latepoint_transaction_created', [self::class, 'transaction_created'], 20, 1);
    }

    /** The order as it is in the database now, or null. @return OsOrderModel|null */
    public static function order($order_id)
    {
        $order_id = (int) $order_id;
        if ($order_id <= 0) {
            return null;
        }
        $order = new OsOrderModel($order_id);

        return ! $order->is_new_record() && (int) $order->id === $order_id ? $order : null;
    }

    /** An order this processor made a page for, as it is now, or null. @return OsOrderModel|null */
    public static function ours($order_id)
    {
        $order = self::order($order_id);

        return $order && self::meta($order_id, self::META_INTENT) !== '' ? $order : null;
    }

    /** The order's intent: the return and pay addresses carry its key. @return OsOrderIntentModel|null */
    public static function intent($order_id)
    {
        $intent_id = (int) self::meta($order_id, self::META_INTENT);
        if ($intent_id <= 0) {
            return null;
        }
        $intent = new OsOrderIntentModel($intent_id);

        return ! $intent->is_new_record() && (int) $intent->order_id === (int) $order_id ? $intent : null;
    }

    /** The order an intent was converted into, made with crypto, or 0. */
    public static function order_of_intent(OsOrderIntentModel $intent)
    {
        $order_id = (int) $intent->order_id;

        return $order_id > 0 && (int) self::meta($order_id, self::META_INTENT) === (int) $intent->id ? $order_id : 0;
    }

    /** @return string the meta's value, or '' */
    public static function meta($order_id, $key)
    {
        if ((int) $order_id <= 0) {
            return '';
        }
        $value = (new OsOrderMetaModel)->get_by_key($key, (int) $order_id, '');

        return is_scalar($value) ? (string) $value : '';
    }

    /** LatePoint drops a meta saved empty: '' removes it. */
    public static function set_meta($order_id, $key, $value)
    {
        (new OsOrderMetaModel)->save_by_key($key, (string) $value, (int) $order_id);
    }

    /** @return array<mixed> a meta kept as JSON */
    public static function json_meta($order_id, $key)
    {
        $value = json_decode(self::meta($order_id, $key), true);

        return is_array($value) ? $value : [];
    }

    /** @param  array<mixed>  $value */
    public static function set_list($order_id, $key, array $value)
    {
        self::set_meta($order_id, $key, $value === [] ? '' : (string) wp_json_encode($value));
    }

    /** @return list<string> */
    public static function sessions($order_id)
    {
        return array_values(array_filter(self::json_meta($order_id, self::META_SESSIONS), 'is_string'));
    }

    /** The mode the order was made in (LatePoint's payments Environment then): its pages are made and read with that mode's key. */
    public static function mode($order_id)
    {
        $saved = self::meta($order_id, self::META_MODE);

        return $saved === 'test' || $saved === 'live' ? $saved : Orboni_LatePoint_Settings::mode();
    }

    /** The currency the order's pages ask in: the one it was made in. */
    public static function currency($order_id)
    {
        $saved = strtoupper(self::meta($order_id, self::META_CURRENCY));

        return $saved !== '' ? $saved : Orboni_LatePoint_Settings::currency();
    }

    /** The order's bookings, as they are now. @return list<OsBookingModel> */
    public static function bookings($order_id)
    {
        $items = (new OsOrderItemModel)->select('id')->where(['order_id' => (int) $order_id])->get_results();
        $ids = array_values(array_filter(array_map(static function ($item) {
            return (int) ($item->id ?? 0);
        }, is_array($items) ? $items : [])));
        if ($ids === []) {
            return [];
        }
        $bookings = (new OsBookingModel)->where(['order_item_id' => $ids])->get_results_as_models();
        if ($bookings instanceof OsBookingModel) {
            $bookings = [$bookings];
        }

        return array_values(array_filter(is_array($bookings) ? $bookings : [], static function ($booking) {
            return $booking instanceof OsBookingModel && ! $booking->is_new_record();
        }));
    }

    /** @return array<string, string> what this plugin did to each booking, by booking id */
    public static function booking_marks($order_id)
    {
        $marks = [];
        foreach (self::json_meta($order_id, self::META_BOOKINGS) as $id => $mark) {
            if (is_string($mark)) {
                $marks[(string) $id] = $mark;
            }
        }

        return $marks;
    }

    /** @param  array<string, string>  $marks */
    private static function set_booking_marks($order_id, array $marks)
    {
        self::set_list($order_id, self::META_BOOKINGS, $marks);
    }

    /**
     * What this plugin did to a booking, as its status now says. A change is
     * marked before it is made ("to:<new>|<old>"), since LatePoint's
     * notifications run inside it and another plugin may end the request
     * there: the booking's status then tells whether it was made.
     */
    public static function mark_of(array $marks, OsBookingModel $booking)
    {
        $mark = (string) ($marks[(string) (int) $booking->id] ?? '');
        if (strpos($mark, 'to:') !== 0) {
            return $mark;
        }
        [$new, $old] = array_pad(explode('|', substr($mark, 3), 2), 2, '');

        return (string) $booking->status === self::mark_status($new) ? $new : $old;
    }

    /** The status a booking has while it carries the mark. */
    private static function mark_status($mark)
    {
        if ($mark === 'held') {
            return self::PAYMENT_PENDING;
        }
        if (strpos($mark, 'granted:') === 0) {
            return substr($mark, 8);
        }

        return in_array($mark, ['released', 'reversed'], true) ? self::CANCELLED : '';
    }

    /**
     * A booking moved to `$status` and marked `$mark`: the mark saved first
     * as a change under way, the status changed (LatePoint's notifications
     * run then), the mark saved as done.
     *
     * @param  array<string, string>  $marks  the order's marks, kept up to date
     */
    private static function move($order_id, array &$marks, OsBookingModel $booking, $mark, $status)
    {
        $id = (string) (int) $booking->id;
        $was = self::mark_of($marks, $booking);
        $marks[$id] = 'to:'.$mark.'|'.$was;
        self::set_booking_marks($order_id, $marks);
        self::set_status($booking, $status);
        $marks[$id] = (string) $booking->status === $status ? $mark : $was;
        self::set_booking_marks($order_id, $marks);
    }

    /**
     * What the order's crypto page is to be paid for now, as a decimal: the
     * whole balance for an order paid in full (its total, less what other
     * ways paid), the deposit for one paid by deposit, less what other ways
     * paid, at most that balance. What others paid is counted as LatePoint
     * counts an order's payments: every transaction of it.
     */
    public static function due($order_id)
    {
        $order = self::order($order_id);
        if (! $order) {
            return 0.0;
        }
        $ours = (int) self::meta($order_id, self::META_TRANSACTION);
        $others = 0.0;
        foreach (self::transactions($order_id) as $transaction) {
            if ((int) $transaction->id !== $ours) {
                $others += (float) $transaction->amount;
            }
        }
        $balance = max(0.0, (float) $order->total - $others);
        $charge = (float) self::meta($order_id, self::META_CHARGE);
        $full = self::meta($order_id, self::META_PORTION) === LATEPOINT_PAYMENT_PORTION_FULL || $charge <= 0;

        return round($full ? $balance : max(0.0, min($charge - $others, $balance)), 4);
    }

    /** What is left to pay on the whole order, as a decimal: its total, less what other ways paid. */
    public static function balance($order_id)
    {
        $order = self::order($order_id);
        if (! $order) {
            return 0.0;
        }
        $ours = (int) self::meta($order_id, self::META_TRANSACTION);
        $others = 0.0;
        foreach (self::transactions($order_id) as $transaction) {
            if ((int) $transaction->id !== $ours) {
                $others += (float) $transaction->amount;
            }
        }

        return round(max(0.0, (float) $order->total - $others), 4);
    }

    /** What is due, in the order currency's smallest unit. */
    public static function due_minor($order_id)
    {
        return Orboni_LatePoint_Settings::minor(self::due($order_id), self::currency($order_id));
    }

    /** The order's transactions, as they are now. @return list<OsTransactionModel> */
    public static function transactions($order_id)
    {
        $found = (new OsTransactionModel)->where(['order_id' => (int) $order_id])->get_results_as_models();
        if ($found instanceof OsTransactionModel) {
            $found = [$found];
        }

        return array_values(array_filter(is_array($found) ? $found : [], static function ($transaction) {
            return $transaction instanceof OsTransactionModel;
        }));
    }

    /**
     * Waiting for its crypto money: no page paid it, the order is open (or
     * cancelled by this plugin when its page ran out), and something is due.
     */
    public static function waiting($order_id)
    {
        $order = self::order($order_id);
        if (! $order || in_array(self::step($order_id)[0], [self::PAYING, self::PAID, self::REFUSED_STEP], true)) {
            return false;
        }
        if (self::cancelled_by_others($order_id, $order)) {
            return false;
        }

        return self::due_minor($order_id) > 0;
    }

    /**
     * Cancelled by someone else, not by this plugin: the order (an admin), or
     * every one of its bookings (an admin, the customer's cabinet). No page
     * paid it.
     *
     * @param  OsOrderModel|null  $order  the order, when already read
     */
    public static function cancelled_by_others($order_id, $order = null)
    {
        $order = $order instanceof OsOrderModel ? $order : self::order($order_id);
        if (! $order || in_array(self::step($order_id)[0], [self::PAYING, self::PAID, self::REFUSED_STEP], true)) {
            return false;
        }
        if ((string) $order->status === LATEPOINT_ORDER_STATUS_CANCELLED && self::meta($order_id, self::META_CLOSED) === '') {
            return true;
        }
        // Every booking cancelled by someone else (an admin, the customer's cabinet): given up on as the order itself.
        $bookings = self::bookings($order_id);
        if ($bookings === []) {
            return false;
        }
        $marks = self::booking_marks($order_id);
        foreach ($bookings as $booking) {
            if ((string) $booking->status !== self::CANCELLED || in_array(self::mark_of($marks, $booking), ['released', 'reversed'], true)) {
                return false;
            }
        }

        return true;
    }

    /** This plugin cancelled the order (its page ran out unpaid, or its money left the chain), and nobody opened it since. */
    public static function released($order_id)
    {
        $order = self::order($order_id);

        return $order && (string) $order->status === LATEPOINT_ORDER_STATUS_CANCELLED && self::meta($order_id, self::META_CLOSED) !== '';
    }

    /**
     * A note on the order, which its "Crypto payment" box shows its admins.
     * Without an order (deleted), the debug log has it.
     */
    public static function note($order_id, $message)
    {
        $text = sanitize_textarea_field($message);
        if (! self::order($order_id)) {
            Orboni_LatePoint_Log::error(sprintf('Order %d: %s', (int) $order_id, $text));

            return;
        }
        $notes = self::json_meta($order_id, self::META_NOTES);
        $notes[] = [time(), $text];
        self::set_list($order_id, self::META_NOTES, array_slice($notes, -self::NOTES_KEPT));
    }

    /** @return list<array{0: int, 1: string}> */
    public static function notes($order_id)
    {
        $notes = [];
        foreach (self::json_meta($order_id, self::META_NOTES) as $note) {
            if (is_array($note) && isset($note[0], $note[1])) {
                $notes[] = [(int) $note[0], (string) $note[1]];
            }
        }

        return $notes;
    }

    /** The order's confirmation code, as LatePoint shows it ("Order #ABC1234"), or its number. */
    public static function code($order_id)
    {
        $order = self::order($order_id);
        $code = $order ? (string) $order->confirmation_code : '';

        return $code !== '' ? $code : (string) (int) $order_id;
    }

    /**
     * One email to the site's admin about an order, once for each reason:
     * money that needs them (held for review, closed part paid, short of
     * what is due now, arrived for an order not waiting for it, paid twice,
     * a time taken meanwhile, a booking that started before its money left
     * the chain, still not complete after the watch). Plain text, a link to
     * LatePoint's orders. The reason is marked before the email goes, so an
     * email the site's mailer refuses is logged as such and not sent again.
     *
     * @return bool whether it was sent now (false when it was sent before, or the mailer refused it)
     */
    public static function alert($order_id, $reason, $text)
    {
        $alerted = array_values(array_filter(self::json_meta($order_id, self::META_ALERTED), 'is_string'));
        if (in_array($reason, $alerted, true)) {
            return false;
        }
        $alerted[] = $reason;
        if (self::order($order_id)) {
            // Every reason kept, none dropped (one dropped would email again): a few each of the order's pages.
            self::set_list($order_id, self::META_ALERTED, $alerted);
        }
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $summary = json_decode(self::meta($order_id, self::META_PAID), true);
        $paid = is_array($summary) && isset($summary['amount'], $summary['coin'])
            ? sprintf('%s %s (%s)', $summary['amount'], $summary['coin'], (string) ($summary['received'] ?? ''))
            : '';
        $body = $text."\n\n"
            .($paid !== '' ? sprintf(
                /* translators: %s: what was paid, e.g. "25.00 USDT (25.00 USD)" */
                __('Paid: %s', 'orboni-for-latepoint'),
                $paid
            )."\n" : '')
            .sprintf(
                /* translators: 1: the order's confirmation code, 2: LatePoint's orders screen */
                __('The order: #%1$s, under %2$s', 'orboni-for-latepoint'),
                self::code($order_id),
                admin_url('admin.php?page=latepoint&route_name=orders__index')
            )."\n";
        try {
            $sent = wp_mail((string) get_option('admin_email'), sprintf(
                /* translators: 1: site name, 2: the order's confirmation code */
                __('[%1$s] A crypto payment needs your attention: order #%2$s', 'orboni-for-latepoint'),
                $site,
                self::code($order_id)
            ), $body);
        } catch (Throwable $e) {
            // Another plugin's mailer: the note says it all the same.
            Orboni_LatePoint_Log::error(sprintf('Order %d: the email to the site\'s admin failed (%s): %s', $order_id, $reason, $e->getMessage()));

            return false;
        }
        if (! $sent) {
            // The site's mailer refused it: logged, and not tried again (the order's note says it all the same).
            Orboni_LatePoint_Log::error(sprintf('Order %d: the email to the site\'s admin could not be sent (%s).', $order_id, $reason));

            return false;
        }
        Orboni_LatePoint_Log::error(sprintf('Order %d: the site\'s admin was emailed (%s).', $order_id, $reason));

        return true;
    }

    /** True the first time only, for a note written once an order (kept among the reasons, emailing nobody). */
    private static function once($order_id, $key)
    {
        if (self::alerted($order_id, $key) || ! self::order($order_id)) {
            return false;
        }
        $alerted = array_values(array_filter(self::json_meta($order_id, self::META_ALERTED), 'is_string'));
        $alerted[] = (string) $key;
        self::set_list($order_id, self::META_ALERTED, $alerted);

        return true;
    }

    /** The order's round, for an email said once a round ({@see META_STEP_AT}). */
    private static function round($order_id)
    {
        return self::meta($order_id, self::META_STEP_AT);
    }

    /**
     * The session is this order's (its id among the order's pages, its intent
     * as its reference) but names another site: this site's address changed
     * (http to https, a www) after the page was made. It is left alone, and a
     * note says why, once a page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function foreign($order_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        if ($id === '' || ! in_array($id, self::sessions($order_id), true) || (string) ($session['client_reference_id'] ?? '') !== self::meta($order_id, self::META_INTENT)) {
            return;
        }
        $said = array_values(array_filter(self::json_meta($order_id, self::META_FOREIGN), 'is_string'));
        if (in_array($id, $said, true)) {
            return;
        }
        $said[] = $id;
        self::set_list($order_id, self::META_FOREIGN, $said);
        self::note($order_id, sprintf(
            /* translators: %s: Orboni checkout session id */
            __('Orboni\'s payment page %s was made for this order, but under another address of this site (the site\'s address changed since, from http to https or to or from www, say). It is left alone here; check it in the Orboni dashboard and record the payment by hand if it was paid.', 'orboni-for-latepoint'),
            $id
        ));
    }

    /**
     * A booking changed by someone else: cancelled (an admin, the customer's
     * own cabinet), its order's pages that can still be paid are closed once
     * none of its bookings waits, at the end of the request.
     *
     * @param  mixed  $booking
     * @param  mixed  $old
     */
    public static function booking_updated($booking, $old = null)
    {
        if (self::$changing || ! $booking instanceof OsBookingModel || ! $old instanceof OsBookingModel) {
            return;
        }
        if ((string) $booking->status !== (string) $old->status) {
            self::set_back($booking, $old);
        }
        if ((string) $old->status === self::CANCELLED && (string) $booking->status !== self::CANCELLED) {
            self::taken_up(self::order_of_booking($booking));
        }
        if ((string) $booking->status !== self::CANCELLED || (string) $old->status === self::CANCELLED) {
            return;
        }
        $order_id = self::order_of_booking($booking);
        if ($order_id > 0 && self::ours($order_id) && ! in_array(self::step($order_id)[0], [self::PAYING, self::PAID, self::REFUSED_STEP], true)) {
            self::later($order_id, __('Its booking was cancelled', 'orboni-for-latepoint'));
        }
    }

    /**
     * A booking that crypto paid, and that this plugin gave its status,
     * changed by someone else: a note. LatePoint's order screen saves every
     * booking's status from its form, so a screen opened before the payment
     * was recorded and saved after it puts back the status the booking had
     * then (Payment Pending, say): told from a change made on purpose by the
     * order's step that screen was opened with ({@see SHOWN_FIELD}), and
     * emailed to the site's admin. A change from anywhere else (the bookings
     * list, another plugin) gets a plain note.
     */
    private static function set_back(OsBookingModel $booking, OsBookingModel $old)
    {
        try {
            $order_id = self::order_of_booking($booking);
            if ($order_id <= 0 || ! self::ours($order_id)) {
                return;
            }
            [$step, $paid_by] = self::step($order_id);
            $mark = self::mark_of(self::booking_marks($order_id), $old);
            if ($step !== self::PAID || strpos($mark, 'granted:') !== 0 || (string) $old->status !== substr($mark, 8)) {
                return;
            }
            $now = (string) OsBookingHelper::get_nice_status_name((string) $booking->status);
            $was = (string) OsBookingHelper::get_nice_status_name((string) $old->status);
            $shown = self::shown($order_id);
            if ($shown !== null && $shown !== self::step_mark($order_id)) {
                $text = sprintf(
                    /* translators: 1: the booking's code, 2: Orboni checkout session id, 3: the booking's new status, e.g. "Payment Pending", 4: the status crypto gave it, e.g. "Approved" */
                    __('Booking %1$s was paid with crypto (Orboni payment page %2$s), and has just been set to %3$s by its order\'s screen, which was opened before the payment was recorded and saved after it: it saved the status the booking had then. If that was not meant, set it back to %4$s.', 'orboni-for-latepoint'),
                    (string) $booking->booking_code,
                    $paid_by,
                    $now,
                    $was
                );
                self::note($order_id, $text);
                // Once a booking, status and round: a stale save after the booking was paid again is emailed too.
                self::alert($order_id, 'set_back:'.(int) $booking->id.':'.(string) $booking->status.':'.self::round($order_id), $text);
            } elseif ($shown !== null) {
                self::note($order_id, sprintf(
                    /* translators: 1: the booking's code, 2: Orboni checkout session id, 3: the booking's new status, e.g. "Pending Approval" */
                    __('Booking %1$s, paid with crypto (Orboni payment page %2$s), was set to %3$s on its order\'s screen.', 'orboni-for-latepoint'),
                    (string) $booking->booking_code,
                    $paid_by,
                    $now
                ));
            } else {
                self::note($order_id, sprintf(
                    /* translators: 1: the booking's code, 2: Orboni checkout session id, 3: the booking's new status, e.g. "Pending Approval" */
                    __('Booking %1$s, paid with crypto (Orboni payment page %2$s), was set to %3$s, not on its order\'s screen (the bookings list, or another plugin).', 'orboni-for-latepoint'),
                    (string) $booking->booking_code,
                    $paid_by,
                    $now
                ));
            }
        } catch (Throwable $e) {
            // A listener of LatePoint's: the change itself goes on.
            Orboni_LatePoint_Log::error(sprintf('Booking %d: set to %s after it was paid, but that could not be noted: %s', (int) $booking->id, (string) $booking->status, $e->getMessage()));
        }
    }

    /**
     * The order's step and when it was reached ("<step>|<when>"): a round
     * of it told from the next, though the step reads the same (paid, taken
     * back, paid again on the same page).
     */
    public static function step_mark($order_id)
    {
        return self::meta($order_id, self::META_STEP).'|'.self::meta($order_id, self::META_STEP_AT);
    }

    /** What the order's screen carries ({@see SHOWN_FIELD}): "<order>|<step>|<when>", the step "-" before there is one. */
    public static function shown_value($order_id)
    {
        $step = self::meta($order_id, self::META_STEP);

        return (int) $order_id.'|'.($step !== '' ? $step : '-').'|'.self::meta($order_id, self::META_STEP_AT);
    }

    /**
     * The order's step its screen showed when it was opened, and when it was
     * reached ({@see step_mark()}), as LatePoint's own save of that screen
     * posts it (its form serialized as `params`); null outside that save,
     * from a screen that did not carry it, or from another order's.
     *
     * @return string|null
     */
    private static function shown($order_id)
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- read inside LatePoint's own save of the order's screen, which checked its nonce first.
        $route = isset($_POST['route_name']) && is_string($_POST['route_name']) ? sanitize_key(wp_unslash($_POST['route_name'])) : '';
        if (! wp_doing_ajax() || $route !== 'orders__update' || ! isset($_POST['params']) || ! is_string($_POST['params'])) {
            return null;
        }
        $params = [];
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- LatePoint's form, URL-encoded as its script sends it: parsed here, and the one field read is sanitized below.
        wp_parse_str(wp_unslash($_POST['params']), $params);
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        if (! isset($params[self::SHOWN_FIELD]) || ! is_string($params[self::SHOWN_FIELD])) {
            return null;
        }
        $parts = explode('|', sanitize_text_field($params[self::SHOWN_FIELD]), 3);
        if (count($parts) !== 3 || (int) $parts[0] !== (int) $order_id) {
            return null;
        }

        return ($parts[1] === '-' ? '' : $parts[1]).'|'.$parts[2];
    }

    /**
     * An order cancelled by someone else (its screen in the admin): its pages
     * that can still be paid are closed at the end of the request.
     *
     * @param  mixed  $order
     * @param  mixed  $old
     */
    public static function order_updated($order, $old = null)
    {
        if (self::$changing || ! $order instanceof OsOrderModel || ! $old instanceof OsOrderModel) {
            return;
        }
        if (abs((float) $order->total - (float) $old->total) > 0.00001 && self::ours((int) $order->id)) {
            // Its price changed: once the request ends, a page asking more than is due now is replaced.
            if (self::$later === [] && self::$paid_elsewhere === [] && self::$repriced === []) {
                add_action('shutdown', [self::class, 'close_later'], 1);
            }
            self::$repriced[(int) $order->id] = true;
        }
        if ((string) $old->status === LATEPOINT_ORDER_STATUS_CANCELLED && (string) $order->status !== LATEPOINT_ORDER_STATUS_CANCELLED) {
            self::taken_up((int) $order->id);
        }
        if ((string) $order->status !== LATEPOINT_ORDER_STATUS_CANCELLED || (string) $old->status === LATEPOINT_ORDER_STATUS_CANCELLED) {
            return;
        }
        if (self::ours((int) $order->id)) {
            // The admin's, not this plugin's: nothing it closed is opened again by a late payment.
            self::set_meta((int) $order->id, self::META_CLOSED, '');
            self::later((int) $order->id, __('The order was cancelled', 'orboni-for-latepoint'));
        }
    }

    /**
     * A booking or the order out of Cancelled (booked again by hand): once the
     * order no longer counts as cancelled, the pages its customer's cancel
     * left open for their coin are no longer that cancel's to close
     * ({@see close_spared()}).
     */
    private static function taken_up($order_id)
    {
        try {
            if ($order_id > 0 && self::meta($order_id, self::META_CANCEL_SPARED) !== '' && ! self::cancelled_by_others($order_id)) {
                self::set_meta($order_id, self::META_CANCEL_SPARED, '');
            }
        } catch (Throwable $e) {
            // A listener of LatePoint's: the change itself goes on, and close_spared() asks again.
            Orboni_LatePoint_Log::error(sprintf('Order %d: the pages its cancel left open could not be let go: %s', (int) $order_id, $e->getMessage()));
        }
    }

    /**
     * A cancel the site made itself: by someone who may change LatePoint's
     * bookings (an administrator, an agent or a role LatePoint lets edit
     * them), on a request of their own, never WP-Cron's work. The customer's
     * own cancel (their cabinet, the link in their email) is not.
     */
    private static function by_store()
    {
        if (wp_doing_cron()) {
            return false;
        }
        if (current_user_can('manage_options')) {
            return true;
        }
        try {
            return class_exists('OsRolesHelper') && OsRolesHelper::can_user('booking__edit');
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * A booking about to be deleted (its order deleted, or the booking alone):
     * what its order's pages are is kept now, before LatePoint deletes the
     * order's meta with it, and they are closed at the end of the request
     * unless the order still has a booking that is not cancelled.
     *
     * @param  mixed  $booking_id
     */
    public static function booking_deleting($booking_id)
    {
        $booking = new OsBookingModel((int) $booking_id);
        if ($booking->is_new_record()) {
            return;
        }
        $order_id = self::order_of_booking($booking);
        if ($order_id > 0 && self::ours($order_id)) {
            self::later($order_id, __('Its booking was deleted', 'orboni-for-latepoint'), [(int) $booking_id]);
        }
    }

    /**
     * An order item about to be removed from its order (the order's screen):
     * its bookings go with it. LatePoint before 5.7 deletes them without its
     * `latepoint_booking_will_be_deleted`, so they are counted here.
     *
     * @param  mixed  $item_id
     */
    public static function item_deleting($item_id)
    {
        $item = new OsOrderItemModel((int) $item_id);
        if ($item->is_new_record() || ! self::ours((int) $item->order_id)) {
            return;
        }
        $found = (new OsBookingModel)->where(['order_item_id' => (int) $item_id])->get_results_as_models();
        $found = $found instanceof OsBookingModel ? [$found] : (is_array($found) ? $found : []);
        $ids = [];
        foreach ($found as $booking) {
            if ($booking instanceof OsBookingModel) {
                $ids[] = (int) $booking->id;
            }
        }
        self::later((int) $item->order_id, __('Its booking was removed from the order', 'orboni-for-latepoint'), $ids);
    }

    /**
     * An order about to be deleted: its pages that can still be paid are
     * closed at the end of the request, from what is kept of them now.
     *
     * @param  mixed  $order_id
     */
    public static function order_deleting($order_id)
    {
        if (self::ours((int) $order_id)) {
            self::later((int) $order_id, __('The order was deleted', 'orboni-for-latepoint'), [], true);
        }
    }

    /**
     * A transaction recorded by someone else for one of crypto's orders (an
     * admin in the order's screen, another processor): once nothing is due
     * from crypto any more, its pages that can still be paid are closed, and
     * its bookings still waiting as Payment Pending are given the status a
     * paid booking gets, as LatePoint gives them for its own processors.
     *
     * @param  mixed  $transaction
     */
    public static function transaction_created($transaction)
    {
        if (self::$changing || ! $transaction instanceof OsTransactionModel || (string) $transaction->processor === Orboni_LatePoint_Settings::PROCESSOR) {
            return;
        }
        $order_id = (int) $transaction->order_id;
        if (! self::ours($order_id)) {
            return;
        }
        // Once the request ends: LatePoint's order screen saves a transaction before it saves the order's
        // bookings again from the form, which would put back the statuses they had.
        if (self::$later === [] && self::$paid_elsewhere === [] && self::$repriced === []) {
            add_action('shutdown', [self::class, 'close_later'], 1);
        }
        self::$paid_elsewhere[$order_id] = (string) $transaction->processor;
    }

    /**
     * Less is due now than the order's open page asks (an admin lowered its
     * price, or recorded part of it another way): a page for what is due is
     * made in its place, and the one asking more is closed, so the customer
     * never pays over without a word. Only a page nobody is paying yet: open,
     * unpaid, not past its end, no coin picked (a transfer sent to a page
     * Orboni has not seen yet would be held for review once it is closed);
     * otherwise it is left, and a payment of more than is left to pay is
     * recorded with a note and an email to send the difference back. Under
     * the order's lock; when the customer's own request has it, looked at
     * again on the order's next read.
     */
    private static function refit($order_id)
    {
        if (! self::ours($order_id) || ! self::waiting($order_id) || self::released($order_id)) {
            return;
        }
        $asked = (int) self::meta($order_id, self::META_AMOUNT);
        $due = self::due_minor($order_id);
        if ($due <= 0 || $asked <= $due) {
            return;
        }
        $lock = self::lock_name($order_id);
        if (! Orboni_LatePoint_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        try {
            $current = self::meta($order_id, self::META_SESSION);
            $key = $current !== '' ? Orboni_LatePoint_Settings::key_for_session($current) : '';
            $session = $key !== '' ? (new Orboni_LatePoint_Api($key))->get_session($current) : null;
            if (! is_array($session) || ($session['status'] ?? '') !== 'open' || ($session['payment_status'] ?? '') !== 'unpaid'
                || (int) ($session['expires_at'] ?? 0) <= time() || ! empty($session['payment'])) {
                return;
            }
            $currency = self::currency($order_id);
            // A coin chosen on another of its pages still open: the customer may be paying there, so no page is made
            // beside it (one that could not be read may be so: looked at again by the next read). Said once a page.
            $coin = self::picking_page($order_id);
            if ($coin !== null) {
                if (is_array($coin) && self::once($order_id, 'refit_coin:'.(string) $coin['id'])) {
                    self::note($order_id, sprintf(
                        /* translators: 1: the amount due now, 2: the amount the open page asks, each with its currency, 3: Orboni checkout session id */
                        __('%1$s is due on this order now, less than the %2$s its payment page asks, but a coin was chosen on its Orboni payment page %3$s, still open, so no page for %1$s was made: the customer may be paying that one. If they pay more than is due, the difference is noted and you are emailed to send it back.', 'orboni-for-latepoint'),
                        Orboni_LatePoint_Settings::format_minor($due, $currency),
                        Orboni_LatePoint_Settings::format_minor($asked, $currency),
                        (string) $coin['id']
                    ));
                }

                return;
            }
            $page = Orboni_LatePoint_Checkout::payment_page($order_id);
            if (is_string($page)) {
                self::note($order_id, sprintf(
                    /* translators: 1: the amount due now, 2: the amount the old page asked, each with its currency */
                    __('%1$s is due on this order now, less than the %2$s its payment page asked (its price was lowered, or part of it was paid another way): a page for %1$s was made in its place, and the old one closed. "Pay with crypto" on the booking\'s confirmation opens it.', 'orboni-for-latepoint'),
                    Orboni_LatePoint_Settings::format_minor($due, $currency),
                    Orboni_LatePoint_Settings::format_minor($asked, $currency)
                ));
            } elseif (is_wp_error($page) && in_array($page->get_error_code(), ['unavailable', 'busy', 'currency', 'minimum', 'minimum_usd', 'amount', 'later'], true)) {
                self::note($order_id, sprintf(
                    /* translators: 1: the amount due now, 2: the amount the open page asks, each with its currency, 3: why, e.g. "unavailable" */
                    __('%1$s is due on this order now, less than the %2$s its payment page asks, but no page for %1$s could be made just now (%3$s: Orboni not reached or refusing it, no key of the order\'s mode saved, or the amount below what Orboni takes). The page asking %2$s stays open: if the customer pays it, the difference is noted and you are emailed to send it back.', 'orboni-for-latepoint'),
                    Orboni_LatePoint_Settings::format_minor($due, $currency),
                    Orboni_LatePoint_Settings::format_minor($asked, $currency),
                    $page->get_error_code()
                ));
            }
        } finally {
            Orboni_LatePoint_Lock::release($lock);
        }
    }

    /**
     * A transaction recorded by someone else in this request: once nothing
     * is due from crypto any more, the bookings this plugin holds get the
     * status a paid booking gets, and the order's pages are closed.
     */
    private static function paid_elsewhere($order_id, $processor)
    {
        if (! self::ours($order_id) || in_array(self::step($order_id)[0], [self::PAYING, self::PAID, self::REFUSED_STEP], true)) {
            return;
        }
        if (self::due_minor($order_id) > 0) {
            // Part of it: the page is to ask what is left.
            self::refit($order_id);

            return;
        }
        $order = self::order($order_id);
        if ($order && (string) $order->status !== LATEPOINT_ORDER_STATUS_CANCELLED) {
            $marks = self::booking_marks($order_id);
            foreach (self::bookings($order_id) as $booking) {
                if (self::mark_of($marks, $booking) === 'held' && (string) $booking->status === self::PAYMENT_PENDING) {
                    $status = self::default_status($booking);
                    self::move($order_id, $marks, $booking, 'granted:'.$status, $status);
                }
            }
        }
        self::note($order_id, sprintf(
            /* translators: %s: the processor that paid, e.g. "Stripe" or "other" */
            __('The order was paid another way (%s), so nothing is due from crypto: its bookings waiting for payment were given the status a paid booking gets.', 'orboni-for-latepoint'),
            OsPaymentsHelper::get_nice_payment_processor_name($processor)
        ));
        // Its pages nobody may be paying closed, as when crypto pays it: one with a coin chosen is left, and money on it said.
        self::close_paid($order_id);
    }

    /** The order a booking belongs to, through its order item, or 0. */
    public static function order_of_booking(OsBookingModel $booking)
    {
        if ((int) $booking->order_item_id <= 0) {
            return 0;
        }
        $item = new OsOrderItemModel((int) $booking->order_item_id);

        return $item->is_new_record() ? 0 : (int) $item->order_id;
    }

    /**
     * An order's pages closed once the request ends, outside LatePoint's own
     * work (an order saved with its bookings, a delete). What its pages are is
     * kept now: a deleted order's meta is gone by then.
     *
     * @param  list<int>  $deleting  bookings about to be deleted: not counted as the order's that still wait
     * @param  bool  $gone  the order itself is being deleted
     */
    private static function later($order_id, $why, array $deleting = [], $gone = false)
    {
        if ($order_id <= 0) {
            return;
        }
        if (self::$later === [] && self::$paid_elsewhere === [] && self::$repriced === []) {
            add_action('shutdown', [self::class, 'close_later'], 1);
        }
        $record = self::$later[$order_id]['record'] ?? self::record($order_id);
        foreach ($deleting as $id) {
            $record['deleting'][] = (int) $id;
        }
        $record['gone'] = ! empty($record['gone']) || $gone;
        // The customer's own cancel spares a page with a coin chosen on it; the site's own, or a delete, never.
        $spare = ! $record['gone'] && $deleting === [] && ! self::by_store() && (self::$later[$order_id]['spare'] ?? true);
        self::$later[$order_id] = ['why' => $why, 'record' => $record, 'spare' => $spare];
    }

    /** What closing an order's pages needs, kept while its meta is there. @return array<string, mixed> */
    private static function record($order_id)
    {
        return [
            'sessions' => self::sessions($order_id),
            'states' => self::states($order_id),
            'expires' => (int) self::meta($order_id, self::META_EXPIRES),
            // The ends kept for pages read open past their time ({@see keep_end()}): a deleted order's meta is gone by then.
            'ends' => self::json_meta($order_id, self::META_ENDS),
            'intent' => self::meta($order_id, self::META_INTENT),
            'deleting' => [],
            'gone' => false,
        ];
    }

    /** The orders paid another way in this request, and the pages of those given up on, done now it ends. */
    public static function close_later()
    {
        $paid = self::$paid_elsewhere;
        self::$paid_elsewhere = [];
        foreach ($paid as $order_id => $processor) {
            try {
                self::paid_elsewhere((int) $order_id, $processor);
            } catch (Throwable $e) {
                Orboni_LatePoint_Log::error(sprintf('Order %d, paid another way: %s', (int) $order_id, $e->getMessage()));
            }
        }
        $repriced = self::$repriced;
        self::$repriced = [];
        foreach (array_keys($repriced) as $order_id) {
            if (! isset($paid[$order_id])) {
                try {
                    self::refit((int) $order_id);
                } catch (Throwable $e) {
                    Orboni_LatePoint_Log::error(sprintf('Order %d, its price changed: %s', (int) $order_id, $e->getMessage()));
                }
            }
        }
        $todo = self::$later;
        self::$later = [];
        foreach ($todo as $order_id => $what) {
            $record = $what['record'];
            $order = self::order($order_id);
            if ($order && empty($record['gone']) && ! self::given_up($order_id, (array) $record['deleting'])) {
                // A booking of the order still waits for its money: still the customer's to pay.
                continue;
            }
            self::close_pages($order_id, $order !== null, (string) $what['why'], $order ? null : $record, $order !== null && ! empty($what['spare']));
            if (! $order) {
                wp_clear_scheduled_hook(self::CHECK_HOOK, [(int) $order_id]);
            }
        }
    }

    /**
     * The order no longer to be paid with crypto: cancelled by someone else,
     * none of its bookings left but cancelled ones, or nothing due from
     * crypto (paid another way).
     *
     * @param  list<int>  $deleting  bookings about to be deleted
     */
    private static function given_up($order_id, array $deleting = [])
    {
        $order = self::order($order_id);
        if (! $order || ((string) $order->status === LATEPOINT_ORDER_STATUS_CANCELLED && self::meta($order_id, self::META_CLOSED) === '')) {
            return true;
        }
        if (self::due_minor($order_id) <= 0) {
            return true;
        }
        $bookings = self::bookings($order_id);
        foreach ($bookings as $booking) {
            if (! in_array((int) $booking->id, $deleting, true) && (string) $booking->status !== self::CANCELLED) {
                return false;
            }
        }

        // None left but cancelled or deleted ones; an order that never had a booking (a bundle) waits on.
        return $bookings !== [] || $deleting !== [];
    }

    /** This request is Orboni's webhook: a paid order's other pages are closed apart from it ({@see close_paid()}). */
    public static function answering()
    {
        self::$answering = true;
    }

    /**
     * A paid order's other pages that nobody may be paying ({@see untouched()}),
     * closed apart from the request that paid it, under the order's lock:
     * paid with crypto (all but the page that paid it, its bookings given or
     * their time taken), another way, or by hand. Never a page with money on
     * its way, a coin chosen on it, or past its time: a payment that still
     * arrives on one of those is said ("paid as well", or "nothing is due on
     * it from crypto"), with an email.
     *
     * A webhook's request asks Orboni nothing more (Orboni waits five seconds
     * for its answer, and counts the ones it does not get): the close is kept
     * on the order ({@see META_CLOSE}) and done by a WP-Cron event of its own
     * a minute later ({@see CLOSE_HOOK}), or by the order's next read-back.
     * Any other request closes them once its answer is sent ({@see close_at_end()}).
     */
    private static function close_paid($order_id)
    {
        $order_id = (int) $order_id;
        if ($order_id <= 0 || self::closable($order_id) === []) {
            return;
        }
        if (self::$answering) {
            if (self::keep_close($order_id)) {
                self::queue_close($order_id);
            }

            return;
        }
        if (! self::$hooked) {
            self::$hooked = true;
            // After WordPress has sent what the request printed (at 1).
            add_action('shutdown', [self::class, 'close_at_end'], 1000);
        }
        self::$paid_closes[$order_id] = true;
    }

    /**
     * The order's pages that may still be open: its newest, but for the one
     * that paid it, the ones closed in this request, and those last read
     * back paid or run out (final at Orboni).
     *
     * @return list<string>
     */
    private static function closable($order_id)
    {
        $paid_by = self::step($order_id)[1];
        $states = self::states($order_id);
        $pages = [];
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            $was = explode(':', (string) ($states[$id] ?? ''))[0];
            if ($id !== $paid_by && ! isset(self::$closed[$id]) && $was !== 'complete' && $was !== 'expired') {
                $pages[] = $id;
            }
        }

        return $pages;
    }

    /**
     * The request ends, its answer sent (where PHP's server lets the
     * connection go before the script ends): the paid orders' other pages,
     * each order under its lock. When another request holds one, the close
     * is kept on the order and queued ({@see queue_close()}).
     */
    public static function close_at_end()
    {
        $todo = array_keys(self::$paid_closes);
        self::$paid_closes = [];
        if ($todo === []) {
            return;
        }
        self::let_go();
        foreach ($todo as $order_id) {
            $lock = self::lock_name($order_id);
            if (! Orboni_LatePoint_Lock::take($lock)) {
                if (self::keep_close($order_id)) {
                    self::queue_close($order_id);
                    Orboni_LatePoint_Log::info(sprintf('Order %d: busy, so its other pages are closed a minute on.', $order_id));
                }

                continue;
            }
            $failed = [];
            $kept = false;
            try {
                // A close kept before (by a webhook, or a request that found the order busy): the pages its try could not
                // read or close are not noted again, and it is taken off, by its own value, once nothing is left.
                $before = self::meta($order_id, self::META_CLOSE);
                $failed = self::close_what($order_id, self::failed_before($before));
                if ($failed === [] && $before !== '' && self::meta($order_id, self::META_CLOSE) === $before) {
                    self::set_meta($order_id, self::META_CLOSE, '');
                }
            } catch (Throwable $e) {
                Orboni_LatePoint_Log::error(sprintf('Order %d: its other pages were not closed: %s', $order_id, $e->getMessage()));
                $failed = ['*'];
            }
            try {
                // A page Orboni could not be asked about, or would not close: kept for the order's next read-back,
                // under the lock still held.
                $kept = $failed !== [] && self::keep_close($order_id, $failed);
            } catch (Throwable $e) {
                Orboni_LatePoint_Log::error(sprintf('Order %d: its other pages to close could not be kept: %s', $order_id, $e->getMessage()));
            } finally {
                Orboni_LatePoint_Lock::release($lock);
            }
            if ($kept) {
                self::check_again($order_id);
            }
        }
    }

    /**
     * The answer sent and the connection let go before anything is asked of
     * Orboni, where PHP's server can (WooCommerce's way, in its
     * `close_http_connection()`): the session written, the request kept
     * running after the browser leaves, then the server told the answer is
     * complete, or what is printed pushed out.
     */
    private static function let_go()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            flush();
        }
    }

    /**
     * The close kept on the order, so the queued event or a read-back does
     * it; read back, and a refusal logged. Kept as "<when first kept> <token>
     * <pages a try could not read or close> <pages> <round>": the pages it is
     * for are those the order had when it was paid (its round,
     * {@see META_STEP_AT}), so a page made later is never closed by it; paid
     * again since (in full again after its money left the chain), the pages
     * of now are added. Those an earlier try could not read or close keep
     * their notes from being written again.
     *
     * @param  list<string>  $failed
     * @param  list<string>|null  $pages
     * @return bool whether it was kept
     */
    private static function keep_close($order_id, array $failed = [], $pages = null)
    {
        $before = self::meta($order_id, self::META_CLOSE);
        $round = self::round($order_id);
        // One kept by 1.0.2 names no pages: all of the order's are its, as it closed them.
        $legacy = $before !== '' && self::legacy_close($before);
        // The same payment as the close kept before (no step reached since): its pages, and when it was first kept.
        $same = $before !== '' && ! $legacy && self::kept_round($before) === $round;
        if ($failed === []) {
            // A newer close keeps the pages an earlier try could not read or close, so their notes are not written again.
            $failed = self::failed_before($before);
        }
        if ($pages === null) {
            $pages = array_values(array_unique(array_merge($before !== '' ? self::kept_pages($before) : [], $same ? [] : self::closable($order_id))));
        }
        $first = $same || $legacy ? (int) explode(' ', $before)[0] : 0;
        $value = ($first > 0 ? $first : time()).' '.wp_generate_password(12, false).' '.($failed !== [] ? implode(',', $failed) : '-')
            .' '.($pages !== [] ? implode(',', $pages) : '-').' '.($round !== '' ? $round : '-');
        try {
            self::set_meta($order_id, self::META_CLOSE, $value);
            $kept = self::meta($order_id, self::META_CLOSE) === $value;
        } catch (Throwable $e) {
            $kept = false;
        }
        if (! $kept) {
            Orboni_LatePoint_Log::error(sprintf('Order %d: its other pages to close could not be kept, so they are left open until they run out.', $order_id));
        }

        return $kept;
    }

    /**
     * The event that closes what was kept, a minute on, once the request
     * that kept it has let the order's lock go. One still to run is enough:
     * WP-Cron takes an event off its list before it runs it, so one running
     * now (which may have read the order before this close was kept) does
     * not count. Refused, the order's next read-back does it.
     */
    private static function queue_close($order_id)
    {
        $order_id = (int) $order_id;
        $refused = '';
        try {
            if (wp_next_scheduled(self::CLOSE_HOOK, [$order_id]) === false) {
                $queued = wp_schedule_single_event(time() + self::CLOSE_DELAY, self::CLOSE_HOOK, [$order_id], true);
                if ($queued !== true) {
                    $refused = is_wp_error($queued) ? $queued->get_error_message() : 'WP-Cron did not take it';
                }
            }
        } catch (Throwable $e) {
            $refused = $e->getMessage();
        }
        if ($refused !== '') {
            Orboni_LatePoint_Log::error(sprintf('Order %d: the close of its other pages could not be queued, so the next read-back does it: %s', $order_id, $refused));
            self::check_again($order_id);
        }
    }

    /** WP-Cron's: the close a webhook's request (or a busy one) kept. */
    public static function close_queued($order_id)
    {
        try {
            self::close_kept((int) $order_id);
        } catch (Throwable $e) {
            Orboni_LatePoint_Log::error(sprintf('Order %d: the close of its other pages failed: %s', (int) $order_id, $e->getMessage()));
        }
    }

    /**
     * The close kept on the order, done now under its lock; the mark taken
     * off once done, unless another request kept a new one meanwhile. When
     * another request holds the order, or a page could not be read or closed
     * (Orboni not reached), the mark stays, with those pages, and the order's
     * next read-back tries again.
     */
    private static function close_kept($order_id)
    {
        if (self::meta($order_id, self::META_CLOSE) === '') {
            return;
        }
        $lock = self::lock_name($order_id);
        if (! Orboni_LatePoint_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        $failed = false;
        try {
            $kept = self::meta($order_id, self::META_CLOSE);
            // One kept by 1.0.2 ("<time> <token> <failed>", no pages, no round) runs as 1.0.2 ran it: every page that
            // nobody may be paying, while the order is paid.
            $legacy = $kept !== '' && self::legacy_close($kept);
            if ($kept !== '' && ! $legacy && self::kept_round($kept) !== self::round($order_id)) {
                // The order reached another step since (its money left the chain, say) and kept no close of its own:
                // this one was for a payment that no longer stands.
                self::set_meta($order_id, self::META_CLOSE, '');
                Orboni_LatePoint_Log::info(sprintf('Order %d: its pages kept to close were left open: the payment they were kept for no longer stands.', $order_id));
            } elseif ($kept !== '') {
                // Only the pages it was kept for, while the order is still paid, as they are now.
                $left = self::close_what($order_id, self::failed_before($kept), $legacy ? null : self::kept_pages($kept));
                if (self::meta($order_id, self::META_CLOSE) === $kept) {
                    if ($left === []) {
                        self::set_meta($order_id, self::META_CLOSE, '');
                    } else {
                        self::keep_close($order_id, $left);
                        $failed = true;
                    }
                }
            }
        } catch (Throwable $e) {
            $failed = true;
            Orboni_LatePoint_Log::error(sprintf('Order %d: its other pages kept to close were not closed, so they stay kept: %s', $order_id, $e->getMessage()));
        } finally {
            Orboni_LatePoint_Lock::release($lock);
        }
        if ($failed) {
            self::check_again($order_id);
        }
    }

    /** The pages an earlier try of a kept close could not read or close ({@see keep_close()}). @return list<string> */
    private static function failed_before($kept)
    {
        $parts = explode(' ', (string) $kept);

        return isset($parts[2]) && $parts[2] !== '' && $parts[2] !== '-' ? explode(',', $parts[2]) : [];
    }

    /** The pages a kept close is for, as they were when it was kept ({@see keep_close()}). @return list<string> */
    private static function kept_pages($kept)
    {
        $parts = explode(' ', (string) $kept);

        return isset($parts[3]) && $parts[3] !== '' && $parts[3] !== '-' ? explode(',', $parts[3]) : [];
    }

    /** A close kept by 1.0.2: "<time> <token> <failed>", with no pages and no round. */
    private static function legacy_close($kept)
    {
        return count(explode(' ', (string) $kept)) < 5;
    }

    /** The order's round ({@see META_STEP_AT}) when a close was kept ({@see keep_close()}): '' when there was none. */
    private static function kept_round($kept)
    {
        $parts = explode(' ', (string) $kept);

        return isset($parts[4]) && $parts[4] !== '-' ? $parts[4] : '';
    }

    /**
     * Each of a paid order's pages that nobody may be paying, as Orboni shows
     * it now, closed: all but the one that paid it. An order that waits for
     * crypto again (its money left the chain) closes nothing: its pages are
     * the customer's to pay. Asked once each, with a short wait. A page that
     * could not be read or closed gets a note, once (`$said`: those an earlier
     * try noted), and is named in the answer, so a later read-back tries it
     * again; one whose mode's key is no longer saved is not.
     *
     * @param  list<string>  $said
     * @param  list<string>|null  $only  a kept close's pages: those alone
     * @return list<string> the pages to try again
     */
    private static function close_what($order_id, array $said = [], $only = null)
    {
        $failed = [];
        if (! self::ours($order_id) || self::waiting($order_id) || self::unfinished($order_id)) {
            return $failed;
        }
        foreach (self::closable($order_id) as $id) {
            if (is_array($only) && ! in_array($id, $only, true)) {
                continue;
            }
            $key = Orboni_LatePoint_Settings::key_for_session($id);
            $api = new Orboni_LatePoint_Api($key, true);
            $session = $key !== '' ? $api->get_session($id) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
            if (is_wp_error($session)) {
                if ($key !== '' && ! Orboni_LatePoint_Checkout::not_found($session)) {
                    $failed[] = $id;
                }
                // Once a page: one whose key is gone is never tried again, and its note would come with every close.
                if (! Orboni_LatePoint_Checkout::not_found($session) && ! in_array($id, $said, true) && ($key !== '' || self::once($order_id, 'keyless_close:'.$id))) {
                    Orboni_LatePoint_Log::error(sprintf('Order %d: session %s could not be read to close it: %s', $order_id, $id, $session->get_error_message()));
                    self::note($order_id, sprintf(
                        $key !== ''
                            /* translators: %s: Orboni checkout session id */
                            ? __('This order is paid, but its Orboni payment page %s could not be read, so it was not closed yet: the order\'s next check tries again. Check it in the Orboni dashboard if it stays so.', 'orboni-for-latepoint')
                            /* translators: %s: Orboni checkout session id */
                            : __('This order is paid, but its Orboni payment page %s could not be read, so it was not closed. Check it in the Orboni dashboard, and close it there unless a payment is on its way on it.', 'orboni-for-latepoint'),
                        $id
                    ));
                }

                continue;
            }
            if (! self::untouched($order_id, $session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_LatePoint_Checkout::not_found($closed)) {
                    $failed[] = $id;
                    Orboni_LatePoint_Log::error(sprintf('Order %d: session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                    if (! in_array($id, $said, true)) {
                        self::note($order_id, sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This order is paid, but its Orboni payment page %s could not be closed yet: the order\'s next check tries again. Close it in the Orboni dashboard if it stays so, unless a payment is on its way on it.', 'orboni-for-latepoint'),
                            $id
                        ));
                    }
                }

                continue;
            }
            // Orboni answers a page it would not close as it is: only closed_at says it was.
            if (! empty($closed['closed_at'])) {
                self::$closed[$id] = true;
                Orboni_LatePoint_Log::info(sprintf('Order %d: paid, so session %s was closed.', $order_id, $id));
                self::note($order_id, sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('This order is paid, so its Orboni payment page %s, where nothing was paid and no coin was chosen, was closed: it can no longer be paid as well.', 'orboni-for-latepoint'),
                    $id
                ));
            }
        }

        return $failed;
    }

    /**
     * One of the order's sessions read back and applied, with the order to
     * itself: the webhook, the customer's return and a check can land in the
     * same second, and a session read before the lock could be older than
     * what another request has applied. A step that fails is logged, and a
     * later call goes on from it; the event is taken only after them all.
     *
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such order) or
     *                                                        `gone` (Orboni has no such session); or, to be tried again, `busy`,
     *                                                        `unavailable` (Orboni did not answer, or no key reads it) or
     *                                                        `failed`. Then the session, when it was read.
     */
    public static function sync($order_id, $session_id, $event = '', $event_id = '')
    {
        $order_id = (int) $order_id;
        $lock = self::lock_name($order_id);
        if (! Orboni_LatePoint_Lock::take($lock)) {
            self::check_again($order_id);

            return ['busy', null];
        }

        $session = null;
        try {
            if (! self::ours($order_id)) {
                return ['none', null];
            }

            $taken = self::json_meta($order_id, self::META_EVENTS);
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $key = Orboni_LatePoint_Settings::key_for_session($session_id);
            if ($key === '') {
                Orboni_LatePoint_Log::error(sprintf('Order %d: no secret key of the mode of session %s is saved, so it cannot be read.', $order_id, $session_id));

                return ['unavailable', null];
            }
            $read = (new Orboni_LatePoint_Api($key))->get_session($session_id);
            if (is_wp_error($read) && Orboni_LatePoint_Checkout::not_found($read)) {
                // Another key's, a site moved: nothing can be paid on it, and nothing reads it again for that.
                Orboni_LatePoint_Log::info(sprintf('Order %d: Orboni has no session %s.', $order_id, $session_id));

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_LatePoint_Log::error(sprintf('Order %d: could not read session %s: %s', $order_id, $session_id, $read->get_error_message()));
                self::check_again($order_id);

                return ['unavailable', null];
            }
            $session = $read;
            $was = (string) (self::states($order_id)[(string) $session_id] ?? '');

            // Its end first: what apply() judges (a coin page's hour, a release) counts from when it really ran out.
            self::keep_end($order_id, $session, $was);
            self::apply($order_id, $session, $event);
            if (self::state($session) === 'expired:unpaid' && strpos($was, 'open:') === 0 && self::belongs($order_id, $session)
                && (self::states($order_id)[(string) $session_id] ?? '') === $was) {
                // Run out, and apply() kept no state for it (another page of a paid order, nothing on it): kept here, so
                // the next read does not take it for run out now again ({@see ran_out_now()}).
                self::set_state($order_id, $session);
            }
            self::keep_watching($order_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                self::set_list($order_id, self::META_EVENTS, array_slice($taken, -self::EVENTS_KEPT));
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_LatePoint_Log::error(sprintf('Order %d, session %s: %s Tried again later.', $order_id, $session_id, $e->getMessage()));
            self::check_again($order_id);

            return ['failed', $session];
        } finally {
            Orboni_LatePoint_Lock::release($lock);
        }
    }

    /**
     * While a page of the order reads open past its time (Orboni holds a page
     * open while a network cannot be read), its end kept here
     * ({@see META_ENDS}) is at least now, and never moved back, and it is
     * read again CHECK_AGAIN minutes on, as long as it reads so; a page kept
     * so and last read open that now reads run out ran out no sooner than
     * this read (erring later). Every end judged for a page counts from that
     * ({@see end_of()}): the hour a page with a coin chosen waits, whether
     * Orboni may still complete a payment on it, the 14-day watch. For the
     * current page the end the order keeps ({@see META_EXPIRES}) moves the
     * same way, never behind Orboni's own: the release of a page that cannot
     * be read a day after it ended, and a late payment's day, count from when
     * it really ends, and once it reads run out, the read-backs of a page's
     * end (a late payment) are set from it, whatever webhook comes.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $was  the page's state as last applied, before this read
     */
    private static function keep_end($order_id, array $session, $was = '')
    {
        $id = (string) ($session['id'] ?? '');
        $status = (string) ($session['status'] ?? '');
        if (! in_array($status, ['open', 'expired'], true) || ! self::belongs($order_id, $session)) {
            return;
        }
        $ends = self::json_meta($order_id, self::META_ENDS);
        $past = (int) ($session['expires_at'] ?? 0) <= time();
        if (($status === 'open' && $past) || self::ran_out_now($order_id, $session, $was)) {
            if ((int) ($ends[$id] ?? 0) < time()) {
                $ends[$id] = time();
                self::set_list($order_id, self::META_ENDS, $ends);
            }
        }
        if ($status === 'open' && $past) {
            // Open past its time: read again soon, whether or not another read-back was set.
            self::add_check($order_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
        }
        if ($id !== self::meta($order_id, self::META_SESSION)) {
            return;
        }
        $kept = (int) self::meta($order_id, self::META_EXPIRES);
        $end = max((int) ($session['expires_at'] ?? 0), (int) ($ends[$id] ?? 0));
        if ($kept < $end) {
            $kept = $end;
            self::set_meta($order_id, self::META_EXPIRES, (string) $kept);
        }
        if ($status === 'open') {
            return;
        }
        // Run out after it was read open past its time: the read-backs after a page's end, from the end kept
        // (those already set, or past, are left as they are).
        if ($kept > (int) ($session['expires_at'] ?? 0) + MINUTE_IN_SECONDS) {
            foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
                $at = $kept + $minutes * MINUTE_IN_SECONDS;
                if ($at > time()) {
                    wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $order_id]);
                }
            }
        }
    }

    /**
     * When the page ended: Orboni's end, moved to the end kept here for it
     * when that is later (it was read open past its time, {@see keep_end()},
     * whichever page is current); for the order's current page also the end
     * the order keeps, once that is past. One kept still ahead is the page's
     * end as made, and Orboni's earlier end then stands (it was closed before
     * its time).
     *
     * @param  array<string, mixed>  $session
     */
    public static function end_of($order_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        $ends = (int) ($session['expires_at'] ?? 0);
        if ($id === '' || (int) $order_id <= 0) {
            return $ends;
        }
        $ends = max($ends, (int) (self::json_meta($order_id, self::META_ENDS)[$id] ?? 0));
        // Found run out in this request after it was read open past its time: no sooner than then.
        $ends = max($ends, (int) (self::$ran_out[$id] ?? 0));
        if ($id === self::meta($order_id, self::META_SESSION)) {
            $kept = (int) self::meta($order_id, self::META_EXPIRES);
            if ($kept <= time()) {
                $ends = max($ends, $kept);
            }
        }

        return $ends;
    }

    /**
     * A page kept so ({@see keep_end()}: read open past its time) and last
     * read open, that reads run out now: it ran out no sooner than this read.
     * True, and every end judged for it in this request counts from now
     * ({@see end_of()}), whether or not the end kept is written.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $was  the page's state as last applied, before this read
     * @param  array<string, int>|null  $ends  the ends kept, when not the order's meta (a deleted order's record)
     */
    private static function ran_out_now($order_id, array $session, $was, $ends = null)
    {
        $id = (string) ($session['id'] ?? '');
        $ends = is_array($ends) ? $ends : self::json_meta($order_id, self::META_ENDS);
        if ($id === '' || ($session['status'] ?? '') !== 'expired' || strpos((string) $was, 'open:') !== 0 || ! isset($ends[$id])) {
            return false;
        }
        self::$ran_out[$id] = time();

        return true;
    }

    /**
     * A page another than the one being applied, read just now under the
     * order's lock ({@see coin_page()}): its end kept as a read-back keeps it
     * ({@see keep_end()}), and, run out with nothing paid after it was last
     * read open with nothing paid (or never read), that state kept, so a
     * later read does not take it for run out now again. Nothing else changes
     * on that: its note and the release are the ones being done.
     *
     * @param  array<string, mixed>  $page
     * @param  string  $was  its state as last applied
     */
    private static function seen($order_id, array $page, $was)
    {
        self::keep_end($order_id, $page, $was);
        if (self::state($page) === 'expired:unpaid' && ($was === '' || $was === 'open:unpaid')) {
            self::set_state($order_id, $page);
        }
    }

    /** The name of an order's lock. */
    public static function lock_name($order_id)
    {
        return 'orboni_latepoint_lock_'.(int) $order_id;
    }

    /**
     * Read-backs for a new session: the order is right even when no webhook
     * is set up and the customer never comes back, and a payment that
     * arrives up to a day after the page expired is still found.
     */
    public static function schedule($order_id, $expires_at)
    {
        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        self::schedule_at((int) $order_id, $times);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($order_id, array $times)
    {
        wp_clear_scheduled_hook(self::CHECK_HOOK, [$order_id]);
        foreach (array_unique($times) as $time) {
            wp_schedule_single_event($time, self::CHECK_HOOK, [$order_id]);
        }
    }

    /** A read-back at `$at`, unless one comes sooner. */
    private static function add_check($order_id, $at)
    {
        $next = wp_next_scheduled(self::CHECK_HOOK, [(int) $order_id]);
        if ($next === false || $next > $at) {
            wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $order_id]);
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from 15 minutes. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the order's newest page ended, for three days.
     * While money is on its way as last read back ({@see watched()}), for as
     * long as {@see keep_watching()} would read it.
     */
    private static function check_again($order_id)
    {
        $close = self::meta($order_id, self::META_CLOSE);
        if ($close !== '') {
            // A close kept and not done yet: tried again for 14 days from when it was first kept, whatever the page's age.
            $since = max(0, time() - (int) explode(' ', $close)[0]);
            if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
                self::add_check($order_id, time() + self::back_off($since, DAY_IN_SECONDS));
            }
        }
        $past = time() - (int) self::meta($order_id, self::META_EXPIRES);
        if ($past < self::WATCH_DAYS * DAY_IN_SECONDS && self::watched($order_id)) {
            self::add_check($order_id, time() + self::back_off($past, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($past, DAY_IN_SECONDS));
        }
    }

    /** One of the order's pages, as last read back, has money on its way, held, or part paid while open, whether or not the order waits for it. */
    private static function watched($order_id)
    {
        foreach (self::states($order_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && $status === 'open')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money on its way, held for review, or part paid on a page still open:
     * read back again, further apart the longer ago its page ended, for 14
     * days, so it is recorded once final (or accepted in the Orboni
     * dashboard) even when no webhook comes; on an order that no longer waits
     * for it (cancelled, paid another way or by another page), so its note
     * and its email come once it lands or leaves the chain. When the 14 days
     * are over and it is still not complete, the site's admin is emailed
     * once a page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function keep_watching($order_id, array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');
        $on_its_way = in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && ($session['status'] ?? '') === 'open');
        if (! $on_its_way || ! self::belongs($order_id, $session)) {
            return;
        }

        // From when it really ran out: a page Orboni held open past its time counts from its end kept here.
        $since = time() - self::end_of($order_id, $session);
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));

            return;
        }

        // The last read of the watch: nothing reads it again by itself. Said once a page, the email sent or not.
        $reason = 'watch:'.(string) $session['id'];
        if (self::alerted($order_id, $reason)) {
            return;
        }
        $waits = self::waiting($order_id);
        self::alert($order_id, $reason, sprintf(
            $waits
                /* translators: 1: the order's confirmation code, 2: Orboni session id, 3: what Orboni shows, e.g. "processing" or "held" */
                ? __('A crypto payment (order #%1$s) has not been completed after 14 days: its Orboni payment page %2$s still shows it %3$s. The order\'s bookings still hold their time. Check it in the Orboni dashboard: accept it there, or settle it with the customer.', 'orboni-for-latepoint')
                /* translators: 1: the order's confirmation code, 2: Orboni session id, 3: what Orboni shows, e.g. "processing" or "held" */
                : __('A crypto payment on Orboni payment page %2$s of order #%1$s, which no longer waits for it, has not been completed after 14 days: the page still shows it %3$s. Check it in the Orboni dashboard, and send the money back to the customer if it arrives.', 'orboni-for-latepoint'),
            self::code($order_id),
            (string) $session['id'],
            $payment
        ));
        self::note($order_id, sprintf(
            /* translators: %s: Orboni session id */
            __('Its payment on Orboni page %s was still not complete 14 days after the page ended, and is no longer checked by itself. Accept it in the Orboni dashboard, or settle it with the customer.', 'orboni-for-latepoint'),
            (string) $session['id']
        ));
    }

    /** Whether the site's admin was emailed (or the email tried) for this reason already. */
    private static function alerted($order_id, $reason)
    {
        return in_array($reason, array_values(array_filter(self::json_meta($order_id, self::META_ALERTED), 'is_string')), true);
    }

    /**
     * A scheduled read-back: the order's newest pages, the oldest of them
     * first, then what waits on them (a release, a page asking more than is
     * due, a paid order's other pages to close). One that fails with an error
     * is set again for later.
     */
    public static function check($order_id)
    {
        $order_id = (int) $order_id;
        try {
            if (! self::ours($order_id)) {
                wp_clear_scheduled_hook(self::CHECK_HOOK, [$order_id]);

                return;
            }

            self::read_back($order_id);
            self::release_stale($order_id);
            self::release_held($order_id);
            self::refit($order_id);
            self::close_kept($order_id);
            self::close_spared($order_id);
        } catch (Throwable $e) {
            Orboni_LatePoint_Log::error(sprintf('Order %d: the read-back failed: %s Tried again later.', $order_id, $e->getMessage()));
            try {
                self::check_again($order_id);
            } catch (Throwable $again) {
                // The database itself failing, say: nothing is set, and the cron callback ends quietly.
                Orboni_LatePoint_Log::error(sprintf('Order %d: the next read-back could not be set either: %s', $order_id, $again->getMessage()));
            }
        }
    }

    /**
     * The order's current page could not be read back (its mode's key
     * removed or replaced by another project's, Orboni not reached) and ended
     * over LATE_HOURS ago, with no money recorded on any of its pages: its
     * bookings are released as if the page had run out unpaid, so they do not
     * hold their time for good. A payment found on it later is still recorded,
     * and brings them back while their time is free.
     */
    private static function release_stale($order_id)
    {
        if (self::late($order_id) || ! self::waiting($order_id) || self::released($order_id)) {
            return;
        }
        $state = (string) (self::states($order_id)[self::meta($order_id, self::META_SESSION)] ?? '');
        if (strpos($state, 'expired:') === 0 || strpos($state, 'complete:') === 0) {
            // Read as it is: what it says was applied.
            return;
        }
        $lock = self::lock_name($order_id);
        if (! Orboni_LatePoint_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        try {
            // Under the lock: the pages it reads, and what it changes, are the order's alone meanwhile.
            self::release($order_id, __('The order\'s Orboni payment page could not be read for over a day after it ended (its key removed or replaced, or Orboni not reached), and no payment was recorded on it: the order\'s bookings were cancelled, so their time is free again, and the order was cancelled. A payment found on it later is still recorded, and brings them back while their time is free.', 'orboni-for-latepoint'));
        } finally {
            Orboni_LatePoint_Lock::release($lock);
        }
    }

    /**
     * The order's current page ran out unpaid, as already read, and the
     * plugin still holds its bookings (or the order, with none, is still
     * open, {@see holding()}): they were kept for a page a coin was chosen
     * on, one that could not be read, or left to this by Orboni's webhook,
     * which reads no other page ({@see coin_page()}). Looked
     * at again, under the order's lock, so they are released once that page
     * no longer may be paid.
     */
    private static function release_held($order_id)
    {
        $current = self::meta($order_id, self::META_SESSION);
        if ($current === '' || (self::states($order_id)[$current] ?? '') !== 'expired:unpaid' || ! self::waiting($order_id) || self::released($order_id) || ! self::holding($order_id)) {
            return;
        }
        $lock = self::lock_name($order_id);
        if (! Orboni_LatePoint_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        try {
            if ((self::states($order_id)[$current] ?? '') === 'expired:unpaid' && self::waiting($order_id)) {
                self::release($order_id);
            }
        } finally {
            Orboni_LatePoint_Lock::release($lock);
        }
    }

    /**
     * The order's newest pages read back and applied now, the oldest of them
     * first.
     *
     * @return bool false when one of them could not be (Orboni did not
     *              answer, another request has the order, a step failed)
     */
    public static function read_back($order_id)
    {
        $read = true;
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            if (self::keyless_gone($order_id, $id)) {
                continue;
            }
            [$result] = self::sync($order_id, $id);
            $read = $read && in_array($result, ['applied', 'duplicate', 'gone'], true);
        }

        return $read;
    }

    /**
     * A page whose mode's key is no longer saved (the site went live and its
     * test key was removed), and whose late window is over: it can no longer
     * be paid, so it is passed over as a page Orboni has no record of. A
     * note says so, once a page.
     */
    public static function keyless_gone($order_id, $session_id)
    {
        if (Orboni_LatePoint_Settings::key_for_session($session_id) !== '' || self::late($order_id)) {
            return false;
        }
        $said = array_values(array_filter(self::json_meta($order_id, self::META_KEYLESS), 'is_string'));
        if (! in_array((string) $session_id, $said, true)) {
            $said[] = (string) $session_id;
            self::set_list($order_id, self::META_KEYLESS, $said);
            self::note($order_id, sprintf(
                /* translators: 1: Orboni checkout session id, 2: "live" or "test" */
                __('Orboni\'s payment page %1$s is a %2$s page, and no %2$s secret key is saved any more. It ended over a day ago, so it can no longer be paid: it is passed over. Check it in the Orboni dashboard if you think it was paid.', 'orboni-for-latepoint'),
                (string) $session_id,
                strpos((string) $session_id, 'cs_test_') === 0 ? 'test' : 'live'
            ));
        }

        return true;
    }

    /**
     * How far the order's payment got, and the page that paid it; two empty
     * strings while none has.
     *
     * @return array{0: string, 1: string}
     */
    public static function step($order_id)
    {
        $parts = explode(' ', self::meta($order_id, self::META_STEP), 2);
        if (count($parts) !== 2 || ! in_array($parts[0], [self::PAYING, self::PAID, self::REFUSED_STEP, self::REVERSING, self::REVERSED_STEP], true)) {
            return ['', ''];
        }

        return $parts;
    }

    /** Paid or taken back, with a step not done yet. */
    public static function unfinished($order_id)
    {
        return in_array(self::step($order_id)[0], [self::PAYING, self::REVERSING], true);
    }

    /** A page of this order paid it, and its bookings were given, as this processor recorded. */
    public static function paid_by_us($order_id)
    {
        return self::step($order_id)[0] === self::PAID;
    }

    /** A page paid the order, but its bookings could not be given (their time was taken, or passed, or they were cancelled). */
    public static function refused($order_id)
    {
        return self::step($order_id)[0] === self::REFUSED_STEP;
    }

    /** @return array<string, string> by page */
    public static function states($order_id)
    {
        $states = [];
        foreach (self::json_meta($order_id, self::META_STATE) as $id => $state) {
            if (is_string($state)) {
                $states[(string) $id] = $state;
            }
        }

        return $states;
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /**
     * The order's pages as last read, with `$session` as it reads now: what
     * a step taken inside apply() judges by, before that page's new state is
     * kept (a transfer that vanished takes a page from processing, held or
     * part paid back to unpaid).
     *
     * @param  array<string, mixed>|null  $session
     * @return array<string, string>
     */
    private static function states_now($order_id, $session = null)
    {
        $states = self::states($order_id);
        if (is_array($session) && isset($session['id'])) {
            $states[(string) $session['id']] = self::state($session);
        }

        return $states;
    }

    /**
     * Money on one of these pages that is not this plugin's to let go: on its
     * way, held for review, part paid (open or closed), or paid.
     *
     * @param  array<string, string>  $states
     */
    private static function money_waits(array $states)
    {
        foreach ($states as $state) {
            $payment = (string) (explode(':', (string) $state, 2)[1] ?? '');
            if (in_array($payment, ['processing', 'held', 'paid', 'partially_paid'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $session */
    private static function set_state($order_id, array $session)
    {
        $states = self::states($order_id);
        $states[(string) $session['id']] = self::state($session);
        self::set_list($order_id, self::META_STATE, $states);
    }

    /**
     * Money arrived, or is on its way, on one of the order's pages: a payment
     * that completes by itself once it is final. Part of the amount on a page
     * that closed does not: the site settles it.
     */
    public static function on_its_way($order_id)
    {
        foreach (self::states($order_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held', 'paid'], true) || ($payment === 'partially_paid' && $status !== 'expired')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money on its way to one of the order's pages, as last read back: on the
     * chain, or part of it on a page still open. Not held for review, nor
     * closed part paid: those wait for the site, not for the chain.
     */
    public static function moving($order_id)
    {
        foreach (self::states($order_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if ($payment === 'processing' || ($payment === 'partially_paid' && $status === 'open')) {
                return true;
            }
        }

        return false;
    }

    /** Money held for the site's review on one of the order's pages, as last read back. */
    public static function held($order_id)
    {
        foreach (self::states($order_id) as $state) {
            if (substr((string) $state, -5) === ':held') {
                return true;
            }
        }

        return false;
    }

    /**
     * One of the order's pages was paid in full, and the order still waits:
     * what arrived did not cover what is due now. Not on its way.
     */
    public static function paid_short($order_id)
    {
        return in_array('complete:paid', self::states($order_id), true) && ! self::unfinished($order_id) && self::waiting($order_id);
    }

    /**
     * Every page of the order recorded paid in full was paid while the order
     * did not wait for crypto (cancelled, or paid another way, then waiting
     * again): not short of anything, but not applied ({@see left_alone()}).
     */
    public static function paid_alone($order_id)
    {
        $alone = array_values(array_filter(self::json_meta($order_id, self::META_ALONE), 'is_string'));
        $paid = array_keys(array_filter(self::states($order_id), static function ($state) {
            return $state === 'complete:paid';
        }));

        return $paid !== [] && array_diff(array_map('strval', $paid), $alone) === [];
    }

    /** One of the order's pages closed with part of the amount paid: the customer is to settle it with the site. */
    public static function part_paid_closed($order_id)
    {
        return in_array('expired:partially_paid', self::states($order_id), true);
    }

    /**
     * The order's newest page ended less than LATE_HOURS ago, or has not
     * ended: Orboni may still take a payment on it.
     */
    public static function late($order_id)
    {
        return (int) self::meta($order_id, self::META_EXPIRES) > time() - self::LATE_HOURS * HOUR_IN_SECONDS;
    }

    /** A page closed in this request (the customer's back link): a status change that follows does not read it again. */
    public static function closed_now($session_id)
    {
        self::$closed[(string) $session_id] = true;
    }

    /**
     * An order no longer to be paid with crypto: its pages that can still be
     * paid are closed at Orboni — the open ones, and those that ran out less
     * than a day ago, on which Orboni would still complete a late payment.
     * Money that still arrives on a closed page is held for the site's review
     * in the Orboni dashboard, never completed; a page paid meanwhile stays
     * paid, and the webhook or a check says so on the order.
     *
     * Never a page money is on its way to: closed, a payment sent in time
     * would be held too. So that page is left as it is, and a note names it.
     * Nor one that cannot be read just now: a note asks to look at it, and
     * nothing tries again. Only this site's pages ({@see belongs()}). Each
     * page is asked once, with a short wait: once Orboni is not reached, no
     * other page of that request is asked, and each page left unread gets its
     * note.
     *
     * @param  bool  $notes  whether the order is to be told (no: the debug log)
     * @param  string  $why  what happened, at the start of the notes: "The order was cancelled"
     *                       The customer's own cancel (`$spare`) leaves a page with a coin chosen on
     *                       it open, open or ended less than an hour ago: they may have sent the
     *                       payment from an exchange. It is kept with its end, and closed an hour
     *                       after that end by a read-back ({@see close_spared()}); a payment that
     *                       arrives on it meanwhile is said, with an email, the booking left
     *                       cancelled ({@see left_alone()}).
     * @param  array<string, mixed>|null  $record  what was kept of a deleted order's pages
     * @param  bool  $spare  the customer's own cancel, not the site's
     */
    public static function close_pages($order_id, $notes, $why, $record = null, $spare = false)
    {
        $order_id = (int) $order_id;
        $record = is_array($record) ? $record : self::record($order_id);
        $sessions = array_values(array_filter((array) ($record['sessions'] ?? []), 'is_string'));
        if ($sessions === []) {
            return;
        }
        $spared = [];

        $say = static function ($message) use ($order_id, $notes) {
            if ($notes) {
                self::note($order_id, $message);
            } else {
                Orboni_LatePoint_Log::error(sprintf('Order %d: %s', $order_id, $message));
            }
        };
        $states = (array) ($record['states'] ?? []);
        $ends = (array) ($record['ends'] ?? []);
        $ended = (int) ($record['expires'] ?? 0) <= time() - self::LATE_HOURS * HOUR_IN_SECONDS;
        foreach (array_slice($sessions, -self::PAGES_READ) as $id) {
            $state = (string) ($states[$id] ?? '');
            if (isset(self::$closed[$id]) || strpos($state, 'complete:') === 0 || ($ended && strpos($state, 'expired:') === 0)) {
                continue;
            }
            $key = Orboni_LatePoint_Settings::key_for_session($id);
            if ($key === '' && $ended) {
                continue;
            }
            $api = new Orboni_LatePoint_Api($key, true);
            $session = $key !== '' ? $api->get_session($id) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
            if (is_wp_error($session)) {
                // Orboni has no such page: nothing to close.
                if (! Orboni_LatePoint_Checkout::not_found($session)) {
                    Orboni_LatePoint_Log::error(sprintf('Order %d: session %s could not be read to close it: %s', $order_id, $id, $session->get_error_message()));
                    $say(sprintf(
                        /* translators: 1: what happened, e.g. "The order was cancelled", 2: Orboni checkout session id */
                        __('%1$s, but its Orboni payment page %2$s could not be checked, so it was not closed. Check it in the Orboni dashboard, and close it there if it can still be paid.', 'orboni-for-latepoint'),
                        $why,
                        $id
                    ));
                }

                continue;
            }
            if (! self::belongs_to($record, $session)) {
                Orboni_LatePoint_Log::error(sprintf('Order %d: session %s is not this site\'s; not closed.', $order_id, $id));
                if ($notes) {
                    self::foreign($order_id, $session);
                }

                continue;
            }
            if (self::money_on_its_way($session)) {
                $say(sprintf(
                    /* translators: 1: what happened, e.g. "The order was cancelled", 2: Orboni checkout session id */
                    __('%1$s, but money for it is on its way to, or has arrived on, its Orboni payment page %2$s, which was left as it is, so that payment is not held for review. Check it in the Orboni dashboard.', 'orboni-for-latepoint'),
                    $why,
                    $id
                ));

                continue;
            }
            // Its end kept, as the order kept it (a deleted order's meta is gone): what follows counts from it. Run out after it
            // was read open past its time: no sooner than now (nothing written without the order's lock).
            if (isset($ends[$id])) {
                self::$ran_out[$id] = max((int) (self::$ran_out[$id] ?? 0), (int) $ends[$id]);
            }
            self::ran_out_now($order_id, $session, $state, $ends);
            if (! self::payable($order_id, $session)) {
                continue;
            }
            if ($spare && self::coin_waits($order_id, $session)) {
                Orboni_LatePoint_Log::info(sprintf('Order %d: %s, but a coin is chosen on session %s; it is closed an hour after its end.', $order_id, $why, $id));
                $spared[$id] = max(self::spare_end($session), self::end_of($order_id, $session));
                if (! array_key_exists($id, self::json_meta($order_id, self::META_CANCEL_SPARED))) {
                    $say(sprintf(
                        /* translators: 1: what happened, e.g. "Its booking was cancelled", 2: Orboni checkout session id */
                        __('%1$s by the customer, but a coin was chosen on its Orboni payment page %2$s, so the page was left open for now: they may have sent the payment from an exchange. An hour after the page\'s end it is closed, unless money is on its way on it. A payment that arrives on it meanwhile is noted here and emailed to you; the booking stays cancelled.', 'orboni-for-latepoint'),
                        $why,
                        $id
                    ));
                }

                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_LatePoint_Checkout::not_found($closed)) {
                    Orboni_LatePoint_Log::error(sprintf('Order %d: session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                    $say(sprintf(
                        /* translators: 1: what happened, e.g. "The order was cancelled", 2: Orboni checkout session id */
                        __('%1$s, but its Orboni payment page %2$s could not be closed. Close it in the Orboni dashboard, so it cannot be paid.', 'orboni-for-latepoint'),
                        $why,
                        $id
                    ));
                }

                continue;
            }
            // Orboni leaves a page it cannot close as it is: said only once it is closed.
            if (($closed['status'] ?? '') === 'expired' && ! empty($closed['closed_at'])) {
                self::$closed[$id] = true;
                $say(sprintf(
                    /* translators: 1: what happened, e.g. "The order was cancelled", 2: Orboni checkout session id */
                    __('%1$s: its Orboni payment page %2$s is closed, so it can no longer be paid. A payment that still arrives on it is held for your review in the Orboni dashboard.', 'orboni-for-latepoint'),
                    $why,
                    $id
                ));
            }
        }
        if ($spared !== []) {
            try {
                // Kept with their end, beside those kept before (read fresh): a read-back looks at each once it should have
                // run out, and closes it an hour after.
                // A page kept before with a later end keeps it: a second cancel never brings its close sooner.
                $all = self::json_meta($order_id, self::META_CANCEL_SPARED);
                foreach ($spared as $id => $ends) {
                    $all[$id] = max((int) $ends, (int) ($all[$id] ?? 0));
                }
                self::set_list($order_id, self::META_CANCEL_SPARED, $all);
                self::add_check($order_id, min(array_map([self::class, 'spare_look'], $all)));
            } catch (Throwable $e) {
                Orboni_LatePoint_Log::error(sprintf('Order %d: the pages left open for their coin could not be kept to close later: %s', $order_id, $e->getMessage()));
            }
        }
    }

    /**
     * The pages the customer's own cancel left open for the coin chosen on
     * them ({@see close_pages()}), each with its end. A read-back that finds
     * one past that end reads it, under the order's lock, while the order is
     * still cancelled by someone else ({@see cancelled_by_others()}). Still
     * open, held by Orboni past its time (a network it cannot read), it is
     * looked at again a quarter of an hour later, its end kept as that look
     * ({@see spare_end()}). Run out, it waits until an hour after the later
     * of that end and Orboni's, then it is closed while it is this order's,
     * nothing is paid or on its way on it, and Orboni could still complete a
     * payment on it ({@see payable()}). One Orboni could not be read about,
     * or would not close, is tried again a quarter of an hour later. Past
     * LATE_HOURS after its end it is let go: Orboni completes nothing on it
     * any more.
     */
    private static function close_spared($order_id)
    {
        if (self::meta($order_id, self::META_CANCEL_SPARED) === '') {
            return;
        }
        $lock = self::lock_name($order_id);
        if (! Orboni_LatePoint_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        $retry = false;
        try {
            $spared = self::json_meta($order_id, self::META_CANCEL_SPARED);
            $left = [];
            $cancelled = self::cancelled_by_others($order_id);
            foreach ($spared as $id => $ends) {
                $id = (string) $id;
                $ends = (int) $ends;
                if (! $cancelled || $ends < time() - self::LATE_HOURS * HOUR_IN_SECONDS) {
                    continue;
                }
                if ($ends > time()) {
                    // Not run out yet, as far as anyone knows: nothing to look at.
                    $left[$id] = $ends;

                    continue;
                }
                $key = Orboni_LatePoint_Settings::key_for_session($id);
                $api = new Orboni_LatePoint_Api($key, true);
                $session = $key !== '' ? $api->get_session($id) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
                if (is_wp_error($session)) {
                    if (! Orboni_LatePoint_Checkout::not_found($session)) {
                        Orboni_LatePoint_Log::error(sprintf('Order %d: session %s, left open for its coin, could not be read to close it: %s', $order_id, $id, $session->get_error_message()));
                        $left[$id] = $ends;
                        $retry = true;
                    }

                    continue;
                }
                if (! self::belongs($order_id, $session)) {
                    continue;
                }
                if (($session['status'] ?? '') === 'open') {
                    $left[$id] = max($ends, self::spare_end($session));

                    continue;
                }
                // The later of its end as kept (it was seen open until then) and Orboni's, or the one kept here when Orboni held
                // it open past its time ({@see end_of()}).
                $ends = max($ends, self::end_of($order_id, $session));
                if ($ends + self::COIN_SECONDS > time()) {
                    $left[$id] = $ends;

                    continue;
                }
                if ((string) ($session['payment_status'] ?? '') !== 'unpaid' || ! self::payable($order_id, $session)) {
                    continue;
                }
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    if (! Orboni_LatePoint_Checkout::not_found($closed)) {
                        Orboni_LatePoint_Log::error(sprintf('Order %d: session %s, left open for its coin, could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                        $left[$id] = $ends;
                        $retry = true;
                    }

                    continue;
                }
                // Orboni answers a page it would not close as it is: only closed_at says it was.
                if (! empty($closed['closed_at'])) {
                    self::$closed[$id] = true;
                    Orboni_LatePoint_Log::info(sprintf('Order %d: session %s, left open for its coin, closed an hour after its end.', $order_id, $id));
                    self::note($order_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('Its Orboni payment page %s, left open for the coin chosen on it when the customer cancelled, is closed now, an hour after its end: a payment that still arrives on it is held for your review in the Orboni dashboard.', 'orboni-for-latepoint'),
                        $id
                    ));
                }
            }
            // Read again before it is written: a page a cancel kept meanwhile, without the lock ({@see close_pages()}), stays,
            // with the later of its two ends; one let go meanwhile (the order taken up again) is not kept again.
            $now = self::json_meta($order_id, self::META_CANCEL_SPARED);
            $merged = array_diff_key($now, $spared);
            foreach (array_intersect_key($left, $now) as $id => $ends) {
                $merged[$id] = max((int) $ends, (int) $now[$id]);
            }
            $left = $merged;
            if ($left !== $now) {
                self::set_list($order_id, self::META_CANCEL_SPARED, $left);
            }
            if ($left !== []) {
                $next = min(array_map([self::class, 'spare_look'], $left));
                // Never sooner than CHECK_AGAIN minutes after a read or close that failed, nor in a loop.
                self::add_check($order_id, max($next, time() + ($retry ? self::CHECK_AGAIN * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS)));
            }
        } catch (Throwable $e) {
            Orboni_LatePoint_Log::error(sprintf('Order %d: the pages left open for their coin were not closed: %s', $order_id, $e->getMessage()));
            self::check_again($order_id);
        } finally {
            Orboni_LatePoint_Lock::release($lock);
        }
    }

    /**
     * A page with a coin chosen, left open by a cancel: when it ends, as kept.
     * Orboni's end while it is open before it; one Orboni still shows open
     * past its time (a network it cannot read) is open at least until it is
     * looked at again, CHECK_AGAIN minutes on, so the hour after it counts
     * from no sooner than it ran out.
     *
     * @param  array<string, mixed>  $session
     */
    private static function spare_end(array $session)
    {
        $ends = (int) ($session['expires_at'] ?? 0);

        return ($session['status'] ?? '') === 'open' && $ends <= time() ? time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS : $ends;
    }

    /** When a page a cancel left open is to be looked at: at its end while that is ahead, an hour after it once it is past. */
    private static function spare_look($ends)
    {
        return (int) $ends > time() ? (int) $ends : (int) $ends + self::COIN_SECONDS;
    }

    /**
     * A page with a coin chosen on it, open or ended less than an hour ago
     * (COIN_SECONDS): an address was shown, and a transfer sent from an
     * exchange may not be seen yet. Its end is the latest known: Orboni's, the
     * one kept here when Orboni held it open past its time ({@see end_of()}),
     * or the one a cancel kept it with ({@see META_CANCEL_SPARED}).
     *
     * @param  array<string, mixed>  $session
     */
    private static function coin_waits($order_id, array $session)
    {
        $ends = max(self::end_of($order_id, $session), (int) (self::json_meta($order_id, self::META_CANCEL_SPARED)[(string) ($session['id'] ?? '')] ?? 0));

        return ! empty($session['payment'])
            && (($session['status'] ?? '') === 'open' || $ends > time() - self::COIN_SECONDS);
    }

    /**
     * A page Orboni may still complete a payment on: open, or ran out less
     * than LATE_HOURS ago (from its end as {@see end_of()} knows it) and not
     * closed since; not one held for the site's review, which Orboni does
     * not close.
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable($order_id, array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return empty($session['needs_review']) && ($status === 'open'
            || ($status === 'expired' && empty($session['closed_at']) && self::end_of($order_id, $session) > time() - self::LATE_HOURS * HOUR_IN_SECONDS));
    }

    /**
     * Money on its way on the page, at any age (processing), part of it on a
     * page still open, or all of it there and not recorded yet: a page that
     * is never closed.
     *
     * @param  array<string, mixed>  $session
     */
    public static function money_on_its_way(array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open') || ($status === 'complete' && $payment === 'paid');
    }

    /**
     * This order's session: made for it by this site. The webhook checks the
     * same before reading anything back, and a session read back is checked
     * again here.
     *
     * @param  array<string, mixed>  $session
     */
    public static function belongs($order_id, array $session)
    {
        return self::belongs_to(['sessions' => self::sessions($order_id), 'intent' => self::meta($order_id, self::META_INTENT)], $session);
    }

    /**
     * @param  array<string, mixed>  $record  the order's pages and its intent
     * @param  array<string, mixed>  $session
     */
    private static function belongs_to(array $record, array $session)
    {
        $id = (string) ($session['id'] ?? '');

        return $id !== ''
            && in_array($id, (array) ($record['sessions'] ?? []), true)
            && (string) ($session['client_reference_id'] ?? '') === (string) ($record['intent'] ?? '')
            && (string) (((array) ($session['metadata'] ?? []))['latepoint_site'] ?? '') === Orboni_LatePoint_Settings::site_key();
    }

    /**
     * A page of this order that nobody may be paying, as Orboni shows it
     * now: open, nothing paid, within its time, and no coin chosen on it. A
     * coin chosen means an address was shown, and the customer may have sent
     * to it from an exchange; Orboni's page chooses the coin by itself when
     * it offers only one.
     *
     * @param  mixed  $session
     */
    public static function untouched($order_id, $session)
    {
        return is_array($session) && self::belongs($order_id, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && (int) ($session['expires_at'] ?? 0) > time()
            && array_key_exists('payment', $session) && $session['payment'] === null;
    }

    /**
     * A page of this order, open with nothing paid, with a coin chosen on it:
     * the customer may be paying it.
     *
     * @param  mixed  $session
     */
    public static function picking($order_id, $session)
    {
        return is_array($session) && self::belongs($order_id, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']);
    }

    /**
     * Another page of the order than its current one, open with a coin chosen
     * on it as read now ({@see picking()}): the customer may be paying it, so
     * no new page is made, and none reused, beside it. Only those last read
     * open with nothing paid, or not read yet, are asked about, quickly. One
     * of them that cannot be read now (Orboni not answering) may be such a
     * page: while a payment could still come on the order's pages
     * ({@see late()}, as {@see coin_page()} counts one), its id, so nothing
     * is made beside it now; one whose key is gone is passed over.
     *
     * @return array<string, mixed>|string|null the page as read; the id of one that could not be read; or null
     */
    public static function picking_page($order_id)
    {
        $current = self::meta($order_id, self::META_SESSION);
        $states = self::states($order_id);
        foreach (array_reverse(array_slice(self::sessions($order_id), -self::PAGES_READ)) as $id) {
            $state = (string) ($states[$id] ?? '');
            if ($id === $current || ($state !== '' && $state !== 'open:unpaid')) {
                continue;
            }
            $key = Orboni_LatePoint_Settings::key_for_session($id);
            $session = $key !== '' ? (new Orboni_LatePoint_Api($key, true))->get_session($id) : null;
            if (is_wp_error($session) && ! Orboni_LatePoint_Checkout::not_found($session) && self::late($order_id)) {
                Orboni_LatePoint_Log::error(sprintf('Order %d: session %s could not be read to see whether a coin is chosen on it: %s', $order_id, $id, $session->get_error_message()));

                return (string) $id;
            }
            if (is_array($session) && self::picking($order_id, $session) && is_string($session['url'] ?? null)) {
                return $session;
            }
        }

        return null;
    }

    /**
     * The back link left this page open for the coin chosen on it: true the
     * first time, so its note is written once however often the customer
     * comes back by it.
     */
    public static function spare($order_id, $session_id)
    {
        $spared = array_values(array_filter(self::json_meta($order_id, self::META_SPARED), 'is_string'));
        if (in_array((string) $session_id, $spared, true)) {
            return false;
        }
        $spared[] = (string) $session_id;
        self::set_list($order_id, self::META_SPARED, array_slice($spared, -self::PAGES_READ));

        return true;
    }

    /**
     * Whether the page, paid in full, pays the order as it is now (what is
     * due, in its currency and mode): read only, nothing noted. What the
     * customer is told while another request records it.
     *
     * @param  array<string, mixed>  $session
     */
    public static function covered($order_id, array $session)
    {
        $due = self::due_minor($order_id);

        return ! empty($session['livemode']) === (self::mode($order_id) === 'live')
            && strtoupper((string) ($session['currency'] ?? '')) === self::currency($order_id)
            && $due > 0 && (int) ($session['amount_total'] ?? 0) >= $due;
    }

    /**
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private static function apply($order_id, array $session, $event = '')
    {
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($order_id, $session)) {
            Orboni_LatePoint_Log::error(sprintf('Order %d: session %s is not this order\'s; left alone.', $order_id, $id));
            self::foreign($order_id, $session);

            return;
        }

        $payment = (string) ($session['payment_status'] ?? '');
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';

        [$step, $paid_by] = self::step($order_id);
        if ($paid_by !== '') {
            self::follow($order_id, $session, $event, $step, $paid_by);

            return;
        }

        if ((self::states($order_id)[$id] ?? '') === $state) {
            return;
        }

        if (! self::waiting($order_id)) {
            // Cancelled in the admin or paid another way meanwhile: not changed by itself. Money that arrives anyway is said,
            // and so is money seen there before that is gone.
            if ($paid_here || in_array($payment, ['processing', 'partially_paid', 'held'], true)) {
                self::left_alone($order_id, $session);
            } else {
                self::vanished($order_id, $session, __('This order no longer waits for it: nothing is to be sent back for it.', 'orboni-for-latepoint'));
            }
        } elseif ($paid_here) {
            if (! self::complete($order_id, $session)) {
                return;
            }
        } else {
            // Before the state is kept: a request that stops inside it (a booking released, LatePoint's
            // notifications) is done again by the next read.
            self::note_unpaid($order_id, $session);
        }

        self::set_state($order_id, $session);
    }

    /**
     * Money arrived for an order that is not waiting for it: one note, and
     * one email to the site's admin.
     *
     * @param  array<string, mixed>  $session
     */
    private static function left_alone($order_id, array $session)
    {
        $order = self::order($order_id);
        // The order cancelled, or each of its bookings (the customer's own cancel, say), by someone else.
        $cancelled = $order && ((string) $order->status === LATEPOINT_ORDER_STATUS_CANCELLED || self::cancelled_by_others($order_id, $order));
        $payment = (string) ($session['payment_status'] ?? '');
        if ($payment === 'processing') {
            // On its way only: said, and emailed once it lands (or if it leaves the chain).
            self::note($order_id, sprintf(
                $cancelled
                    /* translators: %s: Orboni session id */
                    ? __('A payment is on its way to Orboni session %s for this order, which was cancelled. It is not counted for it: once it is final, a note here says so.', 'orboni-for-latepoint')
                    /* translators: %s: Orboni session id */
                    : __('A payment is on its way to Orboni session %s for this order, which nothing is due on from crypto any more. It is not counted for it: once it is final, a note here says so.', 'orboni-for-latepoint'),
                (string) $session['id']
            ));

            return;
        }
        if ($cancelled) {
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this order, which was cancelled before it was recorded. It was left cancelled: send the money back from your wallet, or open the order again and record the payment by hand.', 'orboni-for-latepoint'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            );
        } else {
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this order, which nothing is due on from crypto any more (it was paid another way). Check whether the customer also paid another way before sending anything back.', 'orboni-for-latepoint'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            );
        }
        if (self::state($session) === 'complete:paid') {
            self::alone($order_id, (string) $session['id']);
        }
        self::note($order_id, $text);
        Orboni_LatePoint_Log::error(sprintf('Order %d: paid on session %s while not waiting for it.', $order_id, $session['id']));
        // Once a page and kind: held, part of it, or all of it.
        self::alert($order_id, 'alone:'.(string) $session['id'].':'.$payment, $text);
    }

    /**
     * A page paid in full while the order did not wait for it (cancelled,
     * paid another way, or paid by another page), recorded as it is: should
     * the order wait again (taken up from Cancelled, the other payment
     * deleted, the page that paid it taken back), the customer is told it was
     * not applied, never that it did not cover the order ({@see paid_alone()}).
     */
    private static function alone($order_id, $session_id)
    {
        $alone = array_values(array_filter(self::json_meta($order_id, self::META_ALONE), 'is_string'));
        if (! in_array((string) $session_id, $alone, true)) {
            $alone[] = (string) $session_id;
            self::set_list($order_id, self::META_ALONE, $alone);
        }
    }

    /**
     * Money a page had (on its way, held, part paid, paid) that Orboni now
     * shows unpaid: it left the chain, or never confirmed. Judged by the page
     * as just read; its state as last applied says what money was on it. A
     * note, and one email to the site's admin.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $then  what it means for the order
     * @return bool whether it was so
     */
    private static function vanished($order_id, array $session, $then)
    {
        $id = (string) $session['id'];
        $was = (string) (explode(':', (string) (self::states($order_id)[$id] ?? ''), 2)[1] ?? '');
        if ((string) ($session['payment_status'] ?? '') !== 'unpaid' || ! in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            return false;
        }
        $text = sprintf(
            /* translators: %s: Orboni checkout session id */
            __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-latepoint'),
            $id
        ).' '.$then;
        self::note($order_id, $text);
        Orboni_LatePoint_Log::error(sprintf('Order %d: the money on session %s (%s) is gone.', $order_id, $id, $was));
        self::alert($order_id, 'vanished:'.$id.':'.$was, $text);

        return true;
    }

    /**
     * The note for a session that has not paid the order; an email to the
     * site's admin when money arrived that waits for them; the order's
     * bookings released when its current page ran out with nothing on any
     * page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function note_unpaid($order_id, array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        switch ($payment) {
            case 'processing':
                self::note($order_id, __('A payment is on the chain and waiting for confirmations. Its bookings keep their time; the order is paid by itself once the payment is final.', 'orboni-for-latepoint'));

                return;

            case 'partially_paid':
                if ($status === 'expired') {
                    $text = sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Its bookings keep their time until you settle it with the customer (send it back, or ask for the difference and record the payment by hand); Orboni will not complete this payment.', 'orboni-for-latepoint'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    );
                    self::note($order_id, $text);
                    self::alert($order_id, 'part_paid:'.(string) $session['id'], $text);

                    return;
                }
                self::note($order_id, sprintf(
                    /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                    __('Partly paid so far: %1$s of %2$s. The payment page asks the customer for the rest.', 'orboni-for-latepoint'),
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                ));

                return;

            case 'held':
                $text = sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). Its bookings keep their time. Accept it there and this order is paid.', 'orboni-for-latepoint'),
                    (string) ($session['review_reason'] ?? '—')
                );
                self::note($order_id, $text);
                self::alert($order_id, 'held:'.(string) $session['id'], $text);

                return;
        }

        // Money seen on it before that is gone: said, before the release that may follow.
        self::vanished($order_id, $session, __('Nothing from it is counted for this order.', 'orboni-for-latepoint'));

        // The current page ran out unpaid; or an older page whose money held the release back
        // has none now, while the current one ran out unpaid before.
        $current = self::meta($order_id, self::META_SESSION);
        if ($status === 'expired' && $payment === 'unpaid'
            && ($current === (string) $session['id'] || (self::states_now($order_id, $session)[$current] ?? '') === 'expired:unpaid')) {
            self::release($order_id, '', $session);
        }
    }

    /**
     * The order's current page ran out with nothing paid, and no money is on
     * any of its pages: its bookings waiting as Payment Pending are
     * cancelled, so their time is free for others, and the order is
     * cancelled once none of its bookings is left. A late payment on the page
     * brings them back while their time is still free ({@see give()}); so
     * does the customer's "Pay with crypto".
     */
    private static function release($order_id, $why = '', $session = null)
    {
        if (self::unfinished($order_id) || self::released($order_id) || self::money_waits(self::states_now($order_id, $session))) {
            return;
        }
        // A page a coin was chosen on that may still be paid, or money no webhook brought yet on an older page: held.
        if (self::coin_page($order_id, $session) !== '') {
            return;
        }
        $marks = self::booking_marks($order_id);
        $freed = 0;
        foreach (self::bookings($order_id) as $booking) {
            if (self::mark_of($marks, $booking) === 'held' && (string) $booking->status === self::PAYMENT_PENDING) {
                self::move($order_id, $marks, $booking, 'released', self::CANCELLED);
                $freed++;
            }
        }
        $closed = self::close_order($order_id, 'expired');
        if ($freed > 0 || $closed) {
            self::note($order_id, $why !== '' ? $why : __('The Orboni payment page expired with nothing paid: the order\'s bookings were cancelled, so their time is free again, and the order was cancelled. A payment that still arrives on the page within a day brings them back while their time is still free; so does "Pay with crypto" on the booking\'s confirmation.', 'orboni-for-latepoint'));
        } else {
            self::note($order_id, __('The Orboni payment page expired with nothing paid. The order\'s bookings were left as they are: they no longer wait as Payment Pending.', 'orboni-for-latepoint'));
        }
    }

    /**
     * A page of the order that keeps its bookings holding their time though
     * its current page has run out unpaid: its id, or ''. Its pages as read
     * now, the newest ten (`$session` as just read, the others read again,
     * those last read open or run out with nothing paid, each read's end kept
     * as a read-back keeps it, {@see seen()}); only while the release would
     * let something go ({@see holding()}), so nothing is asked of Orboni
     * otherwise. Orboni's webhook waits for its answer, so in its request no
     * other page is read: when one would be, the release is left to a
     * read-back a minute on ({@see release_held()}), `later`.
     *
     * - Money on one (on its way, held, part paid, paid: its webhook not
     *   taken, or none set up) → that read applied now, as a read-back
     *   applies it, so the order follows it (paid, or holding its time while
     *   the money moves).
     * - A coin chosen on one that may still be paid, open or ended less than
     *   an hour ago ({@see coin_waits()}) → read again once that hour is
     *   over, a note saying so, once a page.
     * - One last read open that cannot be read now (Orboni not answering,
     *   its key refused) → it counts only while a payment could still arrive
     *   in time ({@see late()}), read again meanwhile, a note once a page: a
     *   page that cannot be read never holds a booking for good, and
     *   {@see release_stale()} releases it in the end.
     *
     * @param  array<string, mixed>|null  $session  the page being applied, as read just now
     */
    private static function coin_page($order_id, $session = null)
    {
        if (! self::holding($order_id)) {
            return '';
        }
        $read = is_array($session) ? (string) ($session['id'] ?? '') : '';
        $states = self::states($order_id);
        $later = false;
        foreach (array_reverse(array_slice(self::sessions($order_id), -self::PAGES_READ)) as $id) {
            $id = (string) $id;
            $state = (string) ($states[$id] ?? '');
            if ($id === $read) {
                $page = $session;
            } else {
                if (isset(self::$closed[$id]) || ($state !== '' && $state !== 'open:unpaid' && $state !== 'expired:unpaid')) {
                    continue;
                }
                if (self::$answering) {
                    // Orboni's webhook waits for the answer: no other page is read in it. The page it brought still counts.
                    $later = true;

                    continue;
                }
                $key = Orboni_LatePoint_Settings::key_for_session($id);
                $page = $key !== '' ? (new Orboni_LatePoint_Api($key, true))->get_session($id) : new WP_Error('orboni_no_key', 'No secret key of the page\'s mode is saved.');
                if (is_wp_error($page) && Orboni_LatePoint_Checkout::not_found($page)) {
                    continue;
                }
                if (is_wp_error($page)) {
                    if (($state !== '' && $state !== 'open:unpaid') || ! self::late($order_id)) {
                        continue;
                    }
                    Orboni_LatePoint_Log::error(sprintf('Order %d: session %s could not be read to see whether it is being paid: %s', $order_id, $id, $page->get_error_message()));
                    self::add_check($order_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
                    if (self::once($order_id, 'unread:'.$id)) {
                        self::note($order_id, sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('The order\'s bookings keep their time for now: its Orboni payment page %s, still open when last read, could not be read, and a payment sent to it may still pay the order. It is read again; the bookings are released once its newest page ended over a day ago and nothing was paid.', 'orboni-for-latepoint'),
                            $id
                        ));
                    }
                    self::$holder[$order_id] = $id;

                    return $id;
                }
                if (! is_array($page) || ! self::belongs($order_id, $page)) {
                    continue;
                }
                // Its end as a read-back keeps it: run out after it was read open past its time, no sooner than now.
                self::seen($order_id, $page, $state);
                $payment = (string) ($page['payment_status'] ?? '');
                if (in_array($payment, ['processing', 'partially_paid', 'held'], true) || self::state($page) === 'complete:paid') {
                    // Money on it that no webhook brought yet: applied now, so the order follows it.
                    self::apply($order_id, $page);
                    self::keep_watching($order_id, $page);

                    return $id;
                }
                if ($payment !== 'unpaid') {
                    continue;
                }
            }
            if (! is_array($page) || ! self::coin_waits($order_id, $page) || ! self::payable($order_id, $page)) {
                continue;
            }
            // Read again once its hour is over (a page still open past its time, a quarter of an hour on).
            self::add_check($order_id, max(time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS, self::end_of($order_id, $page) + self::COIN_SECONDS + MINUTE_IN_SECONDS));
            if (self::once($order_id, 'coin_held:'.$id)) {
                self::note($order_id, sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('The order\'s bookings keep their time: a coin was chosen on its Orboni payment page %s, and a payment sent to it (from an exchange, say) may still arrive and would pay the order. They are released if nothing arrives within an hour of that page\'s end.', 'orboni-for-latepoint'),
                    $id
                ));
            }
            self::$holder[$order_id] = $page;

            return $id;
        }
        if ($later) {
            // Left to a read-back a minute on ({@see release_held()}), which reads them.
            self::add_check($order_id, time() + MINUTE_IN_SECONDS);

            return 'later';
        }

        return '';
    }

    /**
     * What a release would let go: a booking the plugin holds, or an order
     * with no booking at all (an event's registration, a bundle), still open,
     * which the release would cancel.
     */
    private static function holding($order_id)
    {
        if (self::holds($order_id)) {
            return true;
        }
        $order = self::order($order_id);

        return $order && (string) $order->status !== LATEPOINT_ORDER_STATUS_CANCELLED && self::bookings($order_id) === [];
    }

    /** The plugin holds a booking of the order: waiting as Payment Pending, as it set it. */
    private static function holds($order_id)
    {
        $marks = self::booking_marks($order_id);
        foreach (self::bookings($order_id) as $booking) {
            if (self::mark_of($marks, $booking) === 'held' && (string) $booking->status === self::PAYMENT_PENDING) {
                return true;
            }
        }

        return false;
    }

    /**
     * The page that kept the order's bookings from being released in this
     * request ({@see coin_page()}): as read (a coin chosen on it), its id
     * (it could not be read), or null.
     *
     * @return array<string, mixed>|string|null
     */
    public static function holder($order_id)
    {
        return self::$holder[(int) $order_id] ?? null;
    }

    /**
     * The order cancelled by this plugin (`$why`: "expired", "reversed") once
     * none of its bookings is left but cancelled ones (or it has none).
     *
     * @return bool whether it was cancelled now
     */
    private static function close_order($order_id, $why)
    {
        $order = self::order($order_id);
        if (! $order || (string) $order->status === LATEPOINT_ORDER_STATUS_CANCELLED) {
            return false;
        }
        foreach (self::bookings($order_id) as $booking) {
            if ((string) $booking->status !== self::CANCELLED) {
                return false;
            }
        }
        self::set_meta($order_id, self::META_CLOSED, $why);
        self::set_order($order, ['status' => LATEPOINT_ORDER_STATUS_CANCELLED]);

        return true;
    }

    /**
     * Paid in full: the page that paid it saved first, then the money
     * recorded and the bookings given.
     *
     * @param  array<string, mixed>  $session
     * @return bool false when the state is kept already
     *
     * @throws RuntimeException when a step was not done
     */
    private static function complete($order_id, array $session)
    {
        if (! self::covers($order_id, $session)) {
            return true;
        }
        self::reach($order_id, self::PAYING, (string) $session['id']);
        self::note($order_id, self::paid_note($session));
        self::grant($order_id, $session);

        return false;
    }

    /**
     * Whether the page asked the order's whole due amount, in its currency and
     * the order's own mode. Not when more is due now (the order's price raised
     * by an admin), nor for a page of the other mode. Said once in a note, and
     * in one email to the site's admin, when it does not.
     *
     * @param  array<string, mixed>  $session
     */
    private static function covers($order_id, array $session)
    {
        $mode = self::mode($order_id);
        $new = (self::states($order_id)[(string) $session['id']] ?? '') !== self::state($session);
        if (! empty($session['livemode']) !== ($mode === 'live')) {
            if ($new) {
                $text = sprintf(
                    /* translators: 1: Orboni session id, 2: the page's mode, "live" or "test", 3: the order's mode */
                    __('Orboni completed a payment on page %1$s, a %2$s page, but this order was made in %3$s mode. It was not recorded: check it.', 'orboni-for-latepoint'),
                    (string) $session['id'],
                    empty($session['livemode']) ? 'test' : 'live',
                    $mode
                );
                self::note($order_id, $text);
                self::alert($order_id, 'mode:'.(string) $session['id'], $text);
                Orboni_LatePoint_Log::error(sprintf('Order %d: session %s is of the other mode than the order (%s).', $order_id, (string) $session['id'], $mode));
            }

            return false;
        }
        $currency = self::currency($order_id);
        $asked = (int) ($session['amount_total'] ?? 0);
        $asked_in = strtoupper((string) ($session['currency'] ?? ''));
        $due = self::due_minor($order_id);
        if ($asked_in === $currency && $asked >= $due && $due > 0) {
            // Over what is left to pay on the whole order, not a deposit's part of it.
            $left = Orboni_LatePoint_Settings::minor(self::balance($order_id), $currency);
            if ($asked > $left && $new) {
                $text = sprintf(
                    /* translators: 1: the amount the page asked, 2: what was left to pay, 3: the difference, each with its currency */
                    __('Orboni completed a payment of %1$s, but only %2$s was left to pay on this order when it arrived (its price was lowered, or part of it was paid another way). It was recorded, and the order is paid: send the %3$s paid over back to the customer from your wallet.', 'orboni-for-latepoint'),
                    Orboni_LatePoint_Settings::format_minor($asked, $asked_in),
                    Orboni_LatePoint_Settings::format_minor($left, $currency),
                    Orboni_LatePoint_Settings::format_minor($asked - $left, $currency)
                );
                self::note($order_id, $text);
                self::alert($order_id, 'over:'.(string) $session['id'], $text);
            }

            return true;
        }

        if ($new) {
            $text = sprintf(
                /* translators: 1: the amount the session asked, with its currency, 2: the amount due, with its currency */
                __('Orboni completed a payment of %1$s, but %2$s is due on this order now. It was not recorded, and its bookings keep their time: check it, and settle the difference with the customer or record the payment by hand.', 'orboni-for-latepoint'),
                Orboni_LatePoint_Settings::format_minor($asked, $asked_in),
                Orboni_LatePoint_Settings::format_minor($due, $currency)
            );
            self::note($order_id, $text);
            self::alert($order_id, 'short:'.(string) $session['id'], $text);
            Orboni_LatePoint_Log::error(sprintf('Order %d: session %s paid %d %s, %d %s is due.', $order_id, (string) $session['id'], $asked, $asked_in, $due, $currency));
        }

        return false;
    }

    /**
     * What is left of a paid order: the page that paid it as a LatePoint
     * transaction, the order's invoice and payment status, then its bookings
     * given their time, or, when that time is gone, left cancelled with the
     * money recorded.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function grant($order_id, array $session)
    {
        $id = (string) $session['id'];
        self::set_meta($order_id, self::META_PAID, (string) wp_json_encode(self::payment_summary($session)));
        // An earlier request began LatePoint's work for this payment and stopped before it ended.
        $stopped = self::record_money($order_id, $session, self::meta($order_id, self::META_ACTIONS) === 'began');
        $refusal = self::give($order_id, false);
        if ($stopped) {
            self::note($order_id, __('An earlier request stopped while LatePoint recorded this payment (another plugin ended it). Nothing was done twice: check that the order\'s notifications went out.', 'orboni-for-latepoint'));
            Orboni_LatePoint_Log::error(sprintf('Order %d: recorded in a request that stopped inside LatePoint\'s actions; finished now.', $order_id));
            self::alert($order_id, 'stopped:'.self::round($order_id), sprintf(
                /* translators: %s: the order's confirmation code */
                __('Order #%s was being recorded as paid in a request that stopped half way. It is finished now; check that its notifications went out.', 'orboni-for-latepoint'),
                self::code($order_id)
            ));
        }
        self::set_meta($order_id, self::META_ACTIONS, 'ended');

        if ($refusal !== '') {
            self::set_meta($order_id, self::META_REFUSED, $refusal);
            self::refusal_note($order_id, $session, $refusal);
            self::settle($order_id, self::REFUSED_STEP, $session);
            self::set_meta($order_id, self::META_AGAIN, '');
            Orboni_LatePoint_Log::error(sprintf('Order %d: paid by session %s, its bookings not given (%s).', $order_id, $id, $refusal));
            // Paid all the same: its other pages are not to be paid as well.
            self::close_paid($order_id);

            return;
        }
        self::set_meta($order_id, self::META_REFUSED, '');
        self::settle($order_id, self::PAID, $session);
        self::set_meta($order_id, self::META_AGAIN, '');
        Orboni_LatePoint_Log::info(sprintf('Order %d: paid by session %s.', $order_id, $id));
        // Its other pages that nobody may be paying closed, so it cannot be paid twice.
        self::close_paid($order_id);
    }

    /**
     * The money recorded as LatePoint records a payment: a transaction of
     * this processor (the page as its token, the amount it asked), the
     * order's open invoice for that amount paid, and the order's payment
     * status. LatePoint's `latepoint_transaction_created` runs once, when the
     * transaction is made; the rest only when they change. `$began`: an
     * earlier request began LatePoint's work for this payment; when it saved
     * the transaction, it stopped before that work ended, and nothing of it
     * is run again.
     *
     * @param  array<string, mixed>  $session
     * @return bool whether an earlier request saved the transaction and stopped
     *
     * @throws RuntimeException
     */
    private static function record_money($order_id, array $session, $began)
    {
        $stopped = false;
        $order = self::order($order_id);
        if (! $order) {
            throw new RuntimeException('The order is gone.');
        }
        $id = (string) $session['id'];
        $transaction = self::our_transaction($order_id);
        if ($transaction && (string) $transaction->token !== $id) {
            // Another page's, taken back before: this page records its own.
            $transaction = null;
        }
        if (! $transaction) {
            $found = (new OsTransactionModel)->where(['order_id' => (int) $order_id, 'token' => $id])->set_limit(1)->get_results_as_models();
            $transaction = $found instanceof OsTransactionModel ? $found : null;
        }
        $currency = self::currency($order_id);
        if (! $transaction) {
            self::set_meta($order_id, self::META_ACTIONS, 'began');
            if (self::meta($order_id, self::META_ACTIONS) !== 'began') {
                throw new RuntimeException('The mark that the payment is being recorded was not saved.');
            }
            $transaction = new OsTransactionModel;
            $transaction->token = $id;
            $transaction->order_id = (int) $order_id;
            $transaction->customer_id = (int) $order->customer_id;
            $transaction->processor = Orboni_LatePoint_Settings::PROCESSOR;
            $transaction->payment_method = Orboni_LatePoint_Settings::METHOD;
            $transaction->payment_portion = self::meta($order_id, self::META_PORTION) ?: LATEPOINT_PAYMENT_PORTION_FULL;
            $transaction->amount = Orboni_LatePoint_Settings::decimal((int) ($session['amount_total'] ?? 0), $currency);
            $transaction->kind = LATEPOINT_TRANSACTION_KIND_CAPTURE;
            $transaction->status = LATEPOINT_TRANSACTION_STATUS_SUCCEEDED;
            $transaction->notes = self::paid_note($session);
            $invoice = OsInvoicesHelper::get_matching_invoice_for_transaction($transaction);
            if (! $invoice->is_new_record()) {
                $transaction->invoice_id = $invoice->id;
            }
            if (! $transaction->save()) {
                throw new RuntimeException('LatePoint did not save the transaction: '.esc_html(implode(', ', $transaction->get_error_messages())));
            }
            self::set_meta($order_id, self::META_TRANSACTION, (string) (int) $transaction->id);
            if (! $invoice->is_new_record()) {
                self::set_meta($order_id, self::META_INVOICE, (string) (int) $invoice->id);
            }
            if (self::meta($order_id, self::META_AGAIN) !== $id) {
                self::$changing = true;
                try {
                    /** LatePoint's own action for a new transaction: its processes ("Transaction Created" notifications), once for this money. */
                    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LatePoint's own hook, fired as its own processors fire it.
                    do_action('latepoint_transaction_created', $transaction);
                } finally {
                    self::$changing = false;
                }
            }
        } else {
            $stopped = $began;
        }
        if (self::meta($order_id, self::META_TRANSACTION) !== (string) (int) $transaction->id) {
            self::set_meta($order_id, self::META_TRANSACTION, (string) (int) $transaction->id);
        }

        $invoice_id = (int) self::meta($order_id, self::META_INVOICE);
        if ($invoice_id > 0) {
            $invoice = new OsInvoiceModel($invoice_id);
            if (! $invoice->is_new_record() && (string) $invoice->status !== LATEPOINT_INVOICE_STATUS_PAID) {
                self::$changing = true;
                try {
                    $invoice->change_status(LATEPOINT_INVOICE_STATUS_PAID);
                } finally {
                    self::$changing = false;
                }
            }
        }
        self::payment_status($order_id);
        self::draft_invoices($order_id);

        return $stopped;
    }

    /** The transaction a page of this order recorded, or null. @return OsTransactionModel|null */
    public static function our_transaction($order_id)
    {
        $id = (int) self::meta($order_id, self::META_TRANSACTION);
        if ($id <= 0) {
            return null;
        }
        $transaction = new OsTransactionModel($id);

        return ! $transaction->is_new_record() && (int) $transaction->order_id === (int) $order_id ? $transaction : null;
    }

    /**
     * The order's payment status from what its transactions paid, as
     * LatePoint counts them (`get_total_amount_paid_from_transactions()`):
     * Not Paid, Partially Paid or Fully Paid, with LatePoint's
     * `latepoint_order_updated` when it changes.
     */
    private static function payment_status($order_id)
    {
        $order = self::order($order_id);
        if (! $order || (float) $order->total <= 0) {
            return;
        }
        $paid = (float) $order->get_total_amount_paid_from_transactions();
        $status = $paid <= 0 ? LATEPOINT_ORDER_PAYMENT_STATUS_NOT_PAID
            : ($paid + 0.00001 < (float) $order->total ? LATEPOINT_ORDER_PAYMENT_STATUS_PARTIALLY_PAID : LATEPOINT_ORDER_PAYMENT_STATUS_FULLY_PAID);
        if ((string) $order->payment_status !== $status) {
            self::set_order($order, ['payment_status' => $status]);
        }
    }

    /**
     * The order's draft invoices (the rest after a deposit) told what was
     * paid, as LatePoint's own conversion tells them when a payment comes
     * with the order (`totals.payments`).
     */
    private static function draft_invoices($order_id)
    {
        $order = self::order($order_id);
        if (! $order) {
            return;
        }
        $drafts = (new OsInvoiceModel)->where(['status' => LATEPOINT_INVOICE_STATUS_DRAFT, 'order_id' => (int) $order_id])->get_results_as_models();
        $drafts = $drafts instanceof OsInvoiceModel ? [$drafts] : (is_array($drafts) ? $drafts : []);
        foreach ($drafts as $invoice) {
            $data = json_decode((string) $invoice->data, true);
            if (! is_array($data)) {
                continue;
            }
            $data['totals']['payments'] = $order->get_total_amount_paid_from_transactions(true);
            $invoice->update_attributes(['data' => (string) wp_json_encode($data)]);
        }
    }

    /**
     * The order changed as LatePoint's own screens change one, its
     * `latepoint_order_updated` after (its processes, its activity log, its
     * event registrations follow); this plugin's own change closes no page.
     *
     * @param  array<string, string>  $changes
     */
    private static function set_order(OsOrderModel $order, array $changes)
    {
        $old = clone $order;
        self::$changing = true;
        try {
            if ($order->update_attributes($changes)) {
                // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LatePoint's own hook, fired as its own screens fire it.
                do_action('latepoint_order_updated', $order, $old);
            }
        } finally {
            self::$changing = false;
        }
    }

    /**
     * A booking's status changed through LatePoint's own
     * `OsBookingModel::update_status()`, which fires `latepoint_booking_updated`
     * once (its notifications for a status change, its activity log); this
     * plugin's own change closes no page.
     */
    private static function set_status(OsBookingModel $booking, $status)
    {
        self::$changing = true;
        try {
            $booking->update_status($status);
        } finally {
            self::$changing = false;
            Orboni_LatePoint_Processor::forget_holds();
        }
    }

    /** The status LatePoint gives a new booking of the booking's service: Approved, unless the site approves by hand. */
    public static function default_status(OsBookingModel $booking)
    {
        $status = (string) $booking->get_default_booking_status();

        return $status !== '' && $status !== self::PAYMENT_PENDING ? $status : LATEPOINT_BOOKING_STATUS_APPROVED;
    }

    /**
     * The order's bookings given their time, once its money is recorded:
     * those waiting as Payment Pending get the status a new booking of their
     * service gets; those this plugin cancelled (the page ran out, or the
     * money left the chain) come back, and the order is opened again, while
     * every one of them starts later and its time is still free. With
     * `$hold` (the customer's "Pay with crypto" on a released order) they
     * come back as Payment Pending, to hold their time while they are paid.
     * Everything is decided before anything changes. A booking someone else
     * cancelled while the money was on its way is left so, with a note and
     * one email.
     *
     * @return string '' when given; or why not: "taken", "past", or "cancelled" (an order without bookings this plugin cancelled)
     */
    public static function give($order_id, $hold)
    {
        $marks = self::booking_marks($order_id);
        $pending = [];
        $back = [];
        $cancelled = [];
        foreach (self::bookings($order_id) as $booking) {
            $mark = self::mark_of($marks, $booking);
            $status = (string) $booking->status;
            if ($mark === 'held' && $status === self::PAYMENT_PENDING) {
                $pending[] = $booking;
            } elseif (in_array($mark, ['released', 'reversed'], true) && $status === self::CANCELLED) {
                $back[] = $booking;
            } elseif ($mark === 'held' && $status === self::CANCELLED) {
                // Cancelled by an admin or the customer before the money came.
                $cancelled[] = (string) $booking->booking_code;
            }
        }

        if ($back === [] && $pending === [] && self::released($order_id)) {
            // Cancelled by this plugin with no booking to bring back (an event's registration, a bundle): LatePoint
            // counts their places itself, so the order is not opened again.
            return $hold ? 'taken' : 'cancelled';
        }
        $why = '';
        foreach ($back as $booking) {
            $why = $why !== '' ? $why : self::unavailable($booking);
        }
        if ($why !== '' && $hold) {
            return $why;
        }
        if ($why === '') {
            $pending = array_merge($pending, $back);
        }

        foreach ($pending as $booking) {
            $status = $hold ? self::PAYMENT_PENDING : self::default_status($booking);
            self::move($order_id, $marks, $booking, $hold ? 'held' : 'granted:'.$status, $status);
        }
        if ($back !== [] && $why === '') {
            $order = self::order($order_id);
            self::set_meta($order_id, self::META_CLOSED, '');
            if ($order && (string) $order->status === LATEPOINT_ORDER_STATUS_CANCELLED) {
                self::set_order($order, ['status' => LATEPOINT_ORDER_STATUS_OPEN]);
            }
            if (! $hold) {
                self::note($order_id, __('The order\'s bookings, cancelled when the payment page ran out or its money left the chain, were given back: their time was still free.', 'orboni-for-latepoint'));
            }
        }
        if (! $hold && $cancelled !== []) {
            $text = sprintf(
                /* translators: %s: the bookings' codes, e.g. "AB12CD3" */
                __('The payment arrived, but booking %s of this order had been cancelled in the meantime; it was left cancelled, and the order\'s other bookings were given their status. Send back what was paid for it, or restore it by hand.', 'orboni-for-latepoint'),
                implode(', ', $cancelled)
            );
            self::note($order_id, $text);
            self::alert($order_id, 'cancelled_booking:'.self::round($order_id), $text);
        }

        return $why;
    }

    /**
     * Why a booking this plugin cancelled cannot come back: its time has
     * started ("past"), or LatePoint no longer offers it ("taken": booked by
     * someone else, the agent away, the service off, or another customer's
     * checkout taking it this moment); '' while it is free.
     */
    public static function unavailable(OsBookingModel $booking)
    {
        $start = self::moment($booking);
        if ($start === false || $start <= time()) {
            return 'past';
        }
        $request = BookingRequest::create_from_booking_model($booking);
        if (! OsBookingHelper::is_booking_request_available($request, ['exclude_booking_ids' => [(int) $booking->id]])) {
            return 'taken';
        }

        return self::in_checkout($booking) ? 'taken' : '';
    }

    /**
     * When a booking starts (or ends), as a timestamp: its UTC time, or, when
     * LatePoint saved none (before 5.7 it saves none for a booking at
     * midnight, whose start time is 0), its own date and minutes in
     * LatePoint's time zone; false when it has neither.
     *
     * @return int|false
     */
    public static function moment(OsBookingModel $booking, $end = false)
    {
        $utc = (string) ($end ? $booking->end_datetime_utc : $booking->start_datetime_utc);
        if ($utc !== '' && strpos($utc, '0000-00-00') !== 0) {
            $at = strtotime($utc.' UTC');
            if ($at !== false) {
                return $at;
            }
        }
        $date = (string) ($end ? $booking->end_date : $booking->start_date);
        $minutes = $end ? $booking->end_time : $booking->start_time;
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || ! is_numeric($minutes)) {
            return false;
        }
        try {
            $day = new DateTime($date.' 00:00:00', OsTimeHelper::get_wp_timezone());
        } catch (Exception $e) {
            return false;
        }
        $day->setTime(intdiv((int) $minutes, 60), (int) $minutes % 60);

        return $day->getTimestamp();
    }

    /**
     * Another customer's checkout is saving a booking at the same time this
     * moment: LatePoint checks a time is free before it asks the processor,
     * and saves the booking after, so an intent it is converting (Processing,
     * changed in the last five minutes) counts as taking its time.
     */
    private static function in_checkout(OsBookingModel $booking)
    {
        $since = OsTimeHelper::now_datetime_object()->modify('-5 minutes')->format(LATEPOINT_DATETIME_DB_FORMAT);
        $intents = (new OsOrderIntentModel)->where(['status' => LATEPOINT_ORDER_INTENT_STATUS_PROCESSING, 'updated_at >' => $since])->get_results_as_models();
        $intents = $intents instanceof OsOrderIntentModel ? [$intents] : (is_array($intents) ? $intents : []);
        $start = self::moment($booking);
        $end = self::moment($booking, true);
        if ($start === false || $end === false) {
            return false;
        }
        foreach ($intents as $intent) {
            $items = json_decode((string) $intent->cart_items_data, true);
            foreach (is_array($items) ? $items : [] as $item) {
                if (! is_array($item) || ($item['variant'] ?? '') !== LATEPOINT_ITEM_VARIANT_BOOKING || ! is_array($item['item_data'] ?? null)) {
                    continue;
                }
                $other = OsBookingHelper::build_booking_model_from_item_data($item['item_data'] + ['id' => '']);
                $other_start = self::moment($other);
                $other_end = self::moment($other, true);
                $same_agent = (string) $other->agent_id === (string) $booking->agent_id || (string) $other->agent_id === LATEPOINT_ANY_AGENT;
                $same_place = (string) $other->location_id === (string) $booking->location_id || (string) $other->location_id === LATEPOINT_ANY_LOCATION;
                if ($same_agent && $same_place && $other_start !== false && $other_end !== false && $other_start < $end && $start < $other_end) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Paid, but the bookings were not given: a note, and one email to the
     * site's admin to settle it with the customer.
     *
     * @param  array<string, mixed>  $session
     */
    private static function refusal_note($order_id, array $session, $why)
    {
        $texts = [
            'taken' => __('The payment arrived after the payment page ran out, and the order\'s bookings had been cancelled meanwhile: their time is no longer free (booked by someone else, or no longer offered). The money was recorded on the order, and the bookings were left cancelled. Send the money back from your wallet, or book the customer another time by hand.', 'orboni-for-latepoint'),
            'past' => __('The payment arrived after the payment page ran out, and the order\'s bookings had been cancelled meanwhile: their time has already started. The money was recorded on the order, and the bookings were left cancelled. Send the money back from your wallet, or book the customer another time by hand.', 'orboni-for-latepoint'),
            'cancelled' => __('The payment arrived for a booking that was cancelled in the meantime. The money was recorded on the order, and the booking was left cancelled. Send the money back from your wallet, or restore the booking by hand.', 'orboni-for-latepoint'),
        ];
        $text = ($texts[$why] ?? $texts['taken']).' '.sprintf(
            /* translators: %s: the amount received, with its currency */
            __('Received: %s.', 'orboni-for-latepoint'),
            self::money($session, 'amount_received')
        );
        self::note($order_id, $text);
        self::alert($order_id, 'refused:'.self::round($order_id), $text);
    }

    /**
     * What is left of taking a paid order back: its transaction Failed, its
     * invoice open again, the payment status counted again, and the bookings
     * it gave cancelled while they have not started; one that has started is
     * left, said in a note and one email.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when it is still not done
     */
    private static function take_back($order_id, array $session)
    {
        $transaction = self::our_transaction($order_id);
        if ($transaction && (string) $transaction->token === (string) $session['id']) {
            // As LatePoint itself takes money off an order (its order screen's transaction Delete): its paid total,
            // balance, payments row and invoices count every transaction an order has, whatever its status.
            $text = sprintf(
                /* translators: 1: the transaction's receipt number, 2: its amount, with the site's currency symbol, 3: Orboni session id */
                __('Its transaction (receipt %1$s, %2$s, Orboni session %3$s) was deleted, as LatePoint deletes a transaction whose money is gone, so the order\'s payments and balance no longer count it.', 'orboni-for-latepoint'),
                (string) $transaction->receipt_number,
                OsMoneyHelper::format_price($transaction->amount, true, false),
                (string) $transaction->token
            );
            self::$changing = true;
            try {
                $deleted = $transaction->delete();
            } finally {
                self::$changing = false;
            }
            if (! $deleted) {
                throw new RuntimeException('The transaction whose money left the chain was not deleted.');
            }
            self::set_meta($order_id, self::META_TRANSACTION, '');
            self::note($order_id, $text);
        }
        $invoice_id = (int) self::meta($order_id, self::META_INVOICE);
        if ($invoice_id > 0) {
            $invoice = new OsInvoiceModel($invoice_id);
            if (! $invoice->is_new_record() && (string) $invoice->status === LATEPOINT_INVOICE_STATUS_PAID) {
                self::$changing = true;
                try {
                    $invoice->change_status(LATEPOINT_INVOICE_STATUS_OPEN);
                } finally {
                    self::$changing = false;
                }
            }
        }
        self::payment_status($order_id);
        self::draft_invoices($order_id);

        // Another payment still counts for the order (a transaction of another way, or another of its
        // pages paid as well): its bookings are not this reversal's alone to cancel. The site settles it.
        $order = self::order($order_id);
        $others = $order ? (float) $order->get_total_amount_paid_from_transactions() : 0.0;
        $also = [];
        foreach (self::states_now($order_id, $session) as $id => $state) {
            if ($state === 'complete:paid' && (string) $id !== (string) $session['id']) {
                $also[] = (string) $id;
            }
        }
        $covered = $others > 0 || $also !== [];

        $marks = self::booking_marks($order_id);
        $started = [];
        $cancelled = [];
        foreach (self::bookings($order_id) as $booking) {
            $mark = self::mark_of($marks, $booking);
            if (strpos($mark, 'granted:') !== 0 || (string) $booking->status !== substr($mark, 8)) {
                continue;
            }
            $start = self::moment($booking);
            if (! $covered && $start !== false && $start > time()) {
                self::move($order_id, $marks, $booking, 'reversed', self::CANCELLED);
                $cancelled[] = (string) $booking->booking_code;
            } else {
                $marks[(string) (int) $booking->id] = 'kept';
                self::set_booking_marks($order_id, $marks);
                if (! $covered) {
                    $started[] = (string) $booking->booking_code;
                }
            }
        }
        if ($covered) {
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: what other payments count for the order, e.g. "20.00 USD paid another way" */
                __('The money of payment page %1$s left the chain, but the order has another payment (%2$s), so its bookings were left as they are and the order open. Settle the difference with the customer.', 'orboni-for-latepoint'),
                (string) $session['id'],
                implode('; ', array_filter([
                    $others > 0 ? sprintf(
                        /* translators: %s: an amount with the site's currency symbol */
                        __('%s paid another way', 'orboni-for-latepoint'),
                        OsMoneyHelper::format_price($others, true, false)
                    ) : '',
                    $also !== [] ? sprintf(
                        /* translators: %s: Orboni session ids */
                        __('page %s paid as well', 'orboni-for-latepoint'),
                        implode(', ', $also)
                    ) : '',
                ]))
            );
            self::note($order_id, $text);
            self::alert($order_id, 'reversed_kept:'.(string) $session['id'].':'.self::round($order_id), $text);
        } else {
            self::close_order($order_id, 'reversed');
        }
        // Once a page and round: money that leaves the chain again after the page paid again is emailed too.
        $id = (string) $session['id'];
        $round = $id.':'.self::round($order_id);
        if ($cancelled !== []) {
            $text = sprintf(
                /* translators: 1: the order's confirmation code, 2: the bookings' codes, e.g. "AB12CD3" */
                __('The money that paid order #%1$s left the chain (a reorganisation or a double spend): its booking %2$s, not started yet, was cancelled, so its time is free again. A payment that arrives again brings it back while its time is free; otherwise tell the customer.', 'orboni-for-latepoint'),
                self::code($order_id),
                implode(', ', $cancelled)
            );
            self::note($order_id, $text);
            self::alert($order_id, 'reversed_cancelled:'.$round, $text);
        }
        if ($started !== []) {
            $text = sprintf(
                /* translators: %s: the bookings' codes, e.g. "AB12CD3" */
                __('The money that paid this order left the chain, but its booking %s had already started, so it was left as it is. Settle it with the customer.', 'orboni-for-latepoint'),
                implode(', ', $started)
            );
            self::note($order_id, $text);
            self::alert($order_id, 'started:'.$round, $text);
        }
        if (! $covered && $cancelled === [] && $started === []) {
            // No booking of its own to say (cancelled, given another status, or none): the reversal is emailed all the same.
            self::alert($order_id, 'reversed:'.$round, sprintf(
                /* translators: 1: the order's confirmation code, 2: Orboni session id, 3: the amount still counted as received, with its currency */
                __('The money that paid order #%1$s on Orboni payment page %2$s left the chain (a reorganisation or a double spend); %3$s still counts as received. Its transaction was deleted; none of its bookings had the status the payment gave them any more, so none was changed. Settle it with the customer.', 'orboni-for-latepoint'),
                self::code($order_id),
                $id,
                self::money($session, 'amount_received')
            ));
        }

        self::settle($order_id, self::REVERSED_STEP, $session);
    }

    /**
     * The order's step saved; when it changes, when it was reached too
     * ({@see META_STEP_AT}).
     *
     * @throws RuntimeException when it was not saved
     */
    private static function reach($order_id, $step, $session_id)
    {
        $value = $step.' '.$session_id;
        if (self::meta($order_id, self::META_STEP) !== $value) {
            self::set_meta($order_id, self::META_STEP_AT, (string) microtime(true));
        }
        self::set_meta($order_id, self::META_STEP, $value);
        if (self::meta($order_id, self::META_STEP) !== $value) {
            throw new RuntimeException('The order\'s step was not saved.');
        }
    }

    /**
     * Paid, or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     */
    private static function settle($order_id, $step, array $session)
    {
        self::reach($order_id, $step, (string) $session['id']);
        self::set_state($order_id, $session);
        self::schedule_at((int) $order_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
    }

    /**
     * An order a page paid: the rest of a step that failed, its money gone
     * or back, and money on another page.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $step  how far the order got
     * @param  string  $paid_by  the page that paid it
     *
     * @throws RuntimeException when a step was not done
     */
    private static function follow($order_id, array $session, $event, $step, $paid_by)
    {
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $new = (self::states($order_id)[$id] ?? '') !== $state;

        if ($paid_by === $id) {
            $left = ! $paid_here && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');
            $grant = $paid_here && in_array($step, [self::PAYING, self::REVERSING, self::REVERSED_STEP], true);
            $take_back = ! $paid_here && ($step === self::REVERSING || ($left && in_array($step, [self::PAYING, self::PAID, self::REFUSED_STEP], true)));

            if ($grant && $step === self::REVERSED_STEP && ! self::waiting($order_id)) {
                // Paid another way, or cancelled by an admin, since its money left the chain: left so, said once.
                if ($new) {
                    self::left_alone($order_id, $session);
                    self::set_state($order_id, $session);
                }
            } elseif ($grant && ! self::covers($order_id, $session)) {
                // Paid again, or a step left to do, on an order that costs more now: left to the site.
                self::set_state($order_id, $session);
            } elseif ($grant) {
                if ($step !== self::PAYING) {
                    // Its transaction was deleted when the money left: made again, without LatePoint's notifications.
                    self::set_meta($order_id, self::META_AGAIN, $id);
                    self::note($order_id, sprintf(
                        /* translators: %s: Orboni session id */
                        __('Orboni shows session %s paid in full again: the payment is recorded again (LatePoint\'s notifications for a new payment are not sent again), and the order\'s bookings given back while their time is still free.', 'orboni-for-latepoint'),
                        $id
                    ));
                    self::reach($order_id, self::PAYING, $id);
                }
                self::grant($order_id, $session);
            } elseif ($take_back) {
                if ($step !== self::REVERSING) {
                    self::note($order_id, sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. Its transaction is deleted, and its bookings that have not started are cancelled unless another payment of the order covers part of it, until the Orboni dashboard shows it paid again. The notifications sent when it was paid are not undone.', 'orboni-for-latepoint'),
                        self::money($session, 'amount_received')
                    ));
                    Orboni_LatePoint_Log::error(sprintf('Order %d: reversed on session %s.', $order_id, $id));
                    self::reach($order_id, self::REVERSING, $id);
                }
                self::take_back($order_id, $session);
            }

            if ($event === self::EXTRA) {
                $text = sprintf(
                    /* translators: %s: the amount received in all, with its currency */
                    __('More money arrived after this order was paid: %s received in all. Orboni does not complete a payment twice; send the difference back from your wallet if the customer asks.', 'orboni-for-latepoint'),
                    self::money($session, 'amount_received')
                );
                self::note($order_id, $text);
                self::alert($order_id, 'extra:'.$id.':'.self::money($session, 'amount_received'), $text);
            }

            return;
        }

        if ($paid_here && $new) {
            if ($step === self::REVERSING) {
                throw new RuntimeException('Its first payment, which left the chain, is still being taken back.');
            }
            if ($step === self::REVERSED_STEP && self::waiting($order_id)) {
                // The money that paid it first is gone: this pays it now.
                if (self::complete($order_id, $session)) {
                    self::set_state($order_id, $session);
                }

                return;
            }
            if ($step === self::REVERSED_STEP) {
                // Its first payment is gone, and it was cancelled or paid another way since: not "paid as well".
                self::left_alone($order_id, $session);
                self::set_state($order_id, $session);

                return;
            }

            // Another of the order's sessions paid too.
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('This order was already paid, and another payment page (%1$s) was paid as well: %2$s. Send it back to the customer from your wallet.', 'orboni-for-latepoint'),
                $id,
                self::money($session, 'amount_received')
            );
            self::note($order_id, $text);
            self::alert($order_id, 'twice:'.$id, $text);
            // Not applied: should the page that paid it be taken back, the customer is told so, never "does not cover".
            self::alone($order_id, $id);
            self::set_state($order_id, $session);
            Orboni_LatePoint_Log::error(sprintf('Order %d: paid twice, again by session %s.', $order_id, $id));
        } elseif ($new && $step === self::REVERSED_STEP && self::waiting($order_id)) {
            // Taken back, and waiting for its money again: its other pages count as a waiting order's (money on its way,
            // held or part paid said, money gone said, the bookings released when its current page runs out unpaid).
            self::note_unpaid($order_id, $session);
            self::set_state($order_id, $session);
        } elseif ($new) {
            self::money_elsewhere($order_id, $session);
        }
    }

    /**
     * Money on its way, held for review, or part of a payment, on another
     * page of an order that no longer waits for it (a page paid it, or it
     * was cancelled or paid another way since): a note, once a page and
     * kind, and one email when something is to be done (held money, part of
     * it to send back); money on its way gets a note only, and is emailed
     * once it lands ("paid as well") or leaves the chain ({@see vanished()}).
     * The page's state is kept, so money that later leaves the chain there is
     * seen.
     *
     * @param  array<string, mixed>  $session
     */
    private static function money_elsewhere($order_id, array $session)
    {
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        if ($payment === 'unpaid') {
            // What was on that page left the chain or never confirmed: said, and nothing more to look for there.
            if (self::vanished($order_id, $session, __('This order no longer waits for it: nothing is to be sent back for it.', 'orboni-for-latepoint'))) {
                self::set_state($order_id, $session);
            }

            return;
        }
        if (! in_array($payment, ['processing', 'held', 'partially_paid'], true)) {
            return;
        }
        // Part paid on the page while open, then when it closed, is said once: it is money to send back either way.
        $kind = static function ($payment) {
            return $payment === 'partially_paid' ? 'back' : $payment;
        };
        $was = (string) (explode(':', (string) (self::states($order_id)[$id] ?? ''), 2)[1] ?? '');
        $now = $kind($payment);
        if ($kind($was) !== $now) {
            if ($now === 'processing') {
                $text = sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('A payment is on its way to Orboni payment page %s of this order, which no longer waits for it. It is not counted for this order: once it is final, a note here says so.', 'orboni-for-latepoint'),
                    $id
                );
            } elseif ($now === 'held') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which no longer waits for it: %2$s, held for your review in the Orboni dashboard. Decide there, and send it back to the customer from your wallet if they paid twice.', 'orboni-for-latepoint'),
                    $id,
                    self::money($session, 'amount_received')
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the amount received, 3: the amount the page asked, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, which no longer waits for it: %2$s of %3$s. It is not counted for this order: send it back to the customer from your wallet.', 'orboni-for-latepoint'),
                    $id,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            }
            self::note($order_id, $text);
            Orboni_LatePoint_Log::error(sprintf('Order %d: money %s on session %s of an order that no longer waits for it.', $order_id, $payment, $id));
            if ($now !== 'processing') {
                self::alert($order_id, 'elsewhere:'.$id.':'.$now, $text);
            }
        }
        self::set_state($order_id, $session);
    }

    /**
     * What the order keeps of what was paid: the coin, its amount and
     * network, and whether it came late.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function payment_summary(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];

        return array_filter([
            'orboni_session' => (string) $session['id'],
            'coin' => isset($payment['coin']) ? (string) $payment['coin'] : null,
            'amount' => isset($payment['amount']) ? (string) $payment['amount'] : null,
            'network' => isset($payment['chain']) ? self::chain($payment) : null,
            'received' => self::money($session, 'amount_received'),
            'paid_late' => ! empty($session['paid_late']) ? true : null,
            'test' => empty($session['livemode']) ? true : null,
        ], static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    public static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-latepoint') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-latepoint') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-latepoint'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::chain($payment),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-latepoint'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /** "TRON", "BNB Chain". @param  array<string, mixed>  $payment */
    public static function chain(array $payment)
    {
        $chain = (string) ($payment['chain'] ?? '');

        return self::CHAIN_NAMES[$chain] ?? ucfirst($chain);
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    public static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_LatePoint_Settings::decimals($currency), '.', '').' '.$currency;
    }
}
