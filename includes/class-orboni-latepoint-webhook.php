<?php

defined('ABSPATH') || exit;

/**
 * `POST /wp-json/orboni-latepoint/v1/webhook`: Orboni's events for this site.
 * The signature is checked, the event matched to its order, and the session
 * read back from Orboni before anything changes — the order follows the
 * session as it is now, never an old event's copy of it.
 *
 * Its own route, not one of LatePoint's (`admin-post.php` routes answer
 * every case with a page and a 200, which Orboni would count as an event
 * taken). WordPress's REST API answers each case with its own status.
 *
 * Answers: 200 for an event taken or one that is not this site's (Orboni
 * sends every event of a project to each of its endpoints, and a non-2xx
 * would be sent again for days); 401 for a bad signature; 400 for a body that
 * is no event; 503 while the site cannot decide yet (no signing secret or no
 * key saved, LatePoint still saving the order, Orboni not answering, the
 * order busy) — Orboni retries it later.
 */
class Orboni_LatePoint_Webhook
{
    /** Apart from the other Orboni plugins' routes: a site may run several. */
    public const ROUTE_NAMESPACE = 'orboni-latepoint/v1';

    public const ROUTE = '/webhook';

    public static function register()
    {
        add_action('rest_api_init', static function () {
            register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE, [
                'methods' => 'POST',
                'callback' => [self::class, 'handle'],
                // Orboni's server, not a signed-in user: the signature is the check.
                'permission_callback' => '__return_true',
            ]);
        });
    }

    /** The address to add in the Orboni dashboard; with plain permalinks, its `?rest_route=` form. */
    public static function url()
    {
        return rest_url(self::ROUTE_NAMESPACE.self::ROUTE);
    }

    public static function handle(WP_REST_Request $request)
    {
        $secrets = Orboni_LatePoint_Settings::webhook_secrets();
        if ($secrets === [] || (Orboni_LatePoint_Settings::secret_key('live') === '' && Orboni_LatePoint_Settings::secret_key('test') === '')) {
            return self::answer(503, 'not_configured');
        }

        $body = (string) $request->get_body();
        $header = $request->get_header('webhook_signature');
        $signed = false;
        foreach ($secrets as $secret) {
            $signed = $signed || Orboni_LatePoint_Signature::verify($secret, $body, $header);
        }
        if (! $signed) {
            // Anyone can post here: written only with the debug log on, so nobody fills the log.
            Orboni_LatePoint_Log::info('Webhook refused: the signature does not match this site\'s signing secrets.');

            return self::answer(401, 'bad_signature');
        }

        $event = json_decode($body, true);
        if (! is_array($event) || ! is_string($event['type'] ?? null) || ! is_array($event['data']['object'] ?? null)) {
            return self::answer(400, 'bad_event');
        }

        $type = $event['type'];
        $object = $event['data']['object'];
        if (strpos($type, 'checkout.session.') !== 0) {
            return self::answer(200, 'ignored');
        }

        $id = (string) ($object['id'] ?? '');
        $reference = (string) ($object['client_reference_id'] ?? '');
        $site = (string) (((array) ($object['metadata'] ?? []))['latepoint_site'] ?? '');
        if (preg_match(Orboni_LatePoint_Api::SESSION_ID, $id) !== 1 || ! ctype_digit($reference) || $site !== Orboni_LatePoint_Settings::site_key()) {
            // Another site's, or a payment link's: not ours to act on.
            return self::answer(200, 'ignored');
        }

        $intent = new OsOrderIntentModel((int) $reference);
        $order_id = $intent->is_new_record() ? 0 : Orboni_LatePoint_Orders::order_of_intent($intent);
        if ($order_id <= 0) {
            $kept = $intent->is_new_record() ? [] : Orboni_LatePoint_Checkout::intent_data($intent);
            if (in_array($id, (array) ($kept['sessions'] ?? []), true) && $intent->is_processing()) {
                // LatePoint is saving the order this page was made for: in a moment.
                return self::answer(503, 'busy');
            }
            Orboni_LatePoint_Log::info(sprintf('Webhook %s for session %s: no order of this site has it.', $type, $id));

            return self::answer(200, 'ignored');
        }
        if (! in_array($id, Orboni_LatePoint_Orders::sessions($order_id), true)) {
            Orboni_LatePoint_Log::info(sprintf('Webhook %s for session %s: not one of order %d\'s pages.', $type, $id, $order_id));

            return self::answer(200, 'ignored');
        }
        if (Orboni_LatePoint_Settings::key_for_session($id) === '') {
            // The key of the page's mode is not saved (yet): Orboni sends it again later.
            return self::answer(503, 'not_configured');
        }

        // Nothing more is asked of Orboni in this answer's time: a paid order's other pages are closed a minute on.
        Orboni_LatePoint_Orders::answering();
        // What the site prints while the order changes is held back: it would go out
        // before this answer's status, and a 503 sent as a 200 is a retry lost.
        ob_start();
        try {
            [$result] = Orboni_LatePoint_Orders::sync($order_id, $id, $type, (string) ($event['id'] ?? ''));
        } finally {
            $printed = (string) ob_get_clean();
        }
        if ($printed !== '') {
            Orboni_LatePoint_Log::error(sprintf('Webhook %s, order %d: %d bytes the site printed meanwhile were not sent with the answer.', $type, $order_id, strlen($printed)));
        }
        Orboni_LatePoint_Log::info(sprintf('Webhook %s, order %d: %s.', $type, $order_id, $result));

        // Not all done: Orboni sends it again.
        if (in_array($result, ['busy', 'unavailable', 'failed'], true)) {
            return self::answer(503, $result);
        }

        return self::answer(200, $result === 'applied' ? 'received' : $result);
    }

    private static function answer($code, $result)
    {
        return new WP_REST_Response(['result' => $result], $code);
    }
}
