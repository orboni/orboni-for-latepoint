<?php

defined('ABSPATH') || exit;

/**
 * The processor's settings in LatePoint's own Payments screen (LatePoint →
 * Settings → Payments, the "Crypto (Orboni)" processor, its fields shown once
 * its toggle is on), saved by LatePoint's own form and nonce; and the crypto
 * box on an order's screen (LatePoint → Orders → the order).
 *
 * The keys and secrets never go back to the browser: their fields hold a
 * mask, which {@see validate()} turns back into the saved value when it is
 * posted unchanged. Emptied, a field's value is removed; one of the wrong
 * shape is refused (LatePoint saves the other settings and says "Settings
 * Updated With Errors"), the saved one stays, and the settings say why on
 * their next view.
 */
class Orboni_LatePoint_Admin
{
    public static function register()
    {
        add_action('latepoint_payment_processor_settings', [self::class, 'settings'], 10, 1);
        add_action('latepoint_model_validate', [self::class, 'validate'], 10, 1);
        add_action('latepoint_order_quick_edit_form_content_after', [self::class, 'order_box'], 10, 1);
    }

    /**
     * The keys and signing secrets kept among LatePoint's encrypted settings.
     *
     * @param  mixed  $settings
     * @return mixed
     */
    public static function encrypted($settings)
    {
        if (is_array($settings)) {
            foreach (Orboni_LatePoint_Settings::SECRETS as $name) {
                $settings[] = $name;
            }
        }

        return $settings;
    }

    /** What each secret must look like, and what to say when it does not. @return array<string, array{0: string, 1: string}> */
    private static function shapes()
    {
        return [
            'orboni_live_secret_key' => [Orboni_LatePoint_Settings::SECRET_KEY['live'], __('The Live Secret Key was not saved: it is not a live secret key (sk_live_…). A publishable key or a test key does not go there.', 'orboni-for-latepoint')],
            'orboni_test_secret_key' => [Orboni_LatePoint_Settings::SECRET_KEY['test'], __('The Test Secret Key was not saved: it is not a test secret key (sk_test_…).', 'orboni-for-latepoint')],
            'orboni_live_webhook_secret' => [Orboni_LatePoint_Settings::WEBHOOK_SECRET, __('The Live Webhook Signing Secret was not saved: it is not a signing secret (whsec_…).', 'orboni-for-latepoint')],
            'orboni_test_webhook_secret' => [Orboni_LatePoint_Settings::WEBHOOK_SECRET, __('The Test Webhook Signing Secret was not saved: it is not a signing secret (whsec_…).', 'orboni-for-latepoint')],
        ];
    }

    /**
     * One of the processor's secrets about to be saved (LatePoint encrypted
     * the posted value already): the mask posted back keeps the saved one, an
     * empty field removes it, one of the wrong shape is refused. Any other
     * setting is left alone.
     *
     * @param  mixed  $model
     */
    public static function validate($model)
    {
        if (! $model instanceof OsSettingsModel || ! isset(self::shapes()[(string) $model->name])) {
            return;
        }
        $name = (string) $model->name;
        $plain = OsEncryptHelper::decrypt_value((string) $model->value);
        $plain = is_string($plain) ? trim($plain, " \t\n\r\0\x0B") : '';
        if ($plain === Orboni_LatePoint_Settings::MASK) {
            // Posted back unchanged: the value saved before, as it is stored.
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LatePoint's own settings table, the row as stored now.
            $saved = $wpdb->get_var($wpdb->prepare('SELECT value FROM %i WHERE name = %s LIMIT 1', LATEPOINT_TABLE_SETTINGS, $name));
            $model->value = is_string($saved) ? $saved : '';

            return;
        }
        if ($plain === '') {
            $model->value = '';

            return;
        }
        [$pattern, $message] = self::shapes()[$name];
        if (preg_match($pattern, $plain) !== 1) {
            $model->add_error('validation', $message);
            $refused = get_transient(self::refused_key());
            $refused = is_array($refused) ? $refused : [];
            $refused[$name] = $message;
            set_transient(self::refused_key(), $refused, 10 * MINUTE_IN_SECONDS);

            return;
        }
        $model->value = OsEncryptHelper::encrypt_value($plain);
    }

    private static function refused_key()
    {
        return 'orboni_latepoint_refused_'.get_current_user_id();
    }

    /**
     * The processor's fields, under its toggle: what keeps crypto off the
     * booking form now, the live and the test keys and signing secrets, the
     * currency, the webhook address and the debug log.
     *
     * @param  mixed  $code
     */
    public static function settings($code)
    {
        if ($code !== Orboni_LatePoint_Settings::PROCESSOR) {
            return;
        }
        $refused = get_transient(self::refused_key());
        if (is_array($refused)) {
            delete_transient(self::refused_key());
        }
        $lines = is_array($refused) ? array_values(array_map('strval', $refused)) : [];
        $mode = Orboni_LatePoint_Settings::mode();
        $currency = Orboni_LatePoint_Settings::currency();
        if ($mode === 'test') {
            $lines[] = __('The payments Environment (below, under Other Settings) is Development: new bookings use the test key, and their payment pages are Orboni test pages.', 'orboni-for-latepoint');
        }
        if (Orboni_LatePoint_Settings::secret_key($mode) === '') {
            $lines[] = $mode === 'test'
                ? __('No test secret key is saved: crypto is not offered while the Environment is Development.', 'orboni-for-latepoint')
                : __('No live secret key is saved: crypto is not offered while the Environment is Live.', 'orboni-for-latepoint');
        }
        if (! Orboni_LatePoint_Settings::supports_currency($currency)) {
            $lines[] = sprintf(
                /* translators: %s: currency code */
                __('Orboni does not take payments in %s: choose a currency below.', 'orboni-for-latepoint'),
                $currency
            );
        }
        if (Orboni_LatePoint_Settings::webhook_secret($mode) === '') {
            $lines[] = __('No webhook signing secret of this mode is saved: payments are recorded by the plugin\'s own checks, minutes later, instead of at once.', 'orboni-for-latepoint');
        }

        $key_field = static function ($name, $label) {
            $saved = Orboni_LatePoint_Settings::saved($name) !== '';

            return OsFormHelper::password_field('settings['.$name.']', $label, $saved ? Orboni_LatePoint_Settings::MASK : '', ['autocomplete' => 'off', 'theme' => 'simple']);
        };
        $currencies = [];
        foreach (array_keys(Orboni_LatePoint_Settings::CURRENCIES) as $code_option) {
            $currencies[$code_option] = $code_option;
        } ?>
		<div class="sub-section-row">
			<div class="sub-section-label">
				<h3><?php esc_html_e('Crypto payments', 'orboni-for-latepoint'); ?></h3>
			</div>
			<div class="sub-section-content">
				<p><?php esc_html_e('Customers pay in crypto on Orboni\'s payment page, straight to your own wallets, when they choose to pay now. Their bookings wait as Payment Pending and hold their time until the payment arrives, or until the payment page runs out unpaid.', 'orboni-for-latepoint'); ?></p>
				<?php foreach ($lines as $line) { ?>
					<p class="orboni-latepoint-line"><strong><?php echo esc_html($line); ?></strong></p>
				<?php } ?>
			</div>
		</div>
		<div class="sub-section-row">
			<div class="sub-section-label">
				<h3><?php esc_html_e('Live', 'orboni-for-latepoint'); ?></h3>
			</div>
			<div class="sub-section-content">
				<div class="os-row">
					<div class="os-col-6"><?php echo $key_field('orboni_live_secret_key', __('Live Secret Key', 'orboni-for-latepoint')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- LatePoint's own field, escaped by it.?></div>
					<div class="os-col-6"><?php echo $key_field('orboni_live_webhook_secret', __('Live Webhook Signing Secret', 'orboni-for-latepoint')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- LatePoint's own field, escaped by it.?></div>
				</div>
			</div>
		</div>
		<div class="sub-section-row">
			<div class="sub-section-label">
				<h3><?php esc_html_e('Test', 'orboni-for-latepoint'); ?></h3>
			</div>
			<div class="sub-section-content">
				<div class="os-row">
					<div class="os-col-6"><?php echo $key_field('orboni_test_secret_key', __('Test Secret Key', 'orboni-for-latepoint')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- LatePoint's own field, escaped by it.?></div>
					<div class="os-col-6"><?php echo $key_field('orboni_test_webhook_secret', __('Test Webhook Signing Secret', 'orboni-for-latepoint')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- LatePoint's own field, escaped by it.?></div>
				</div>
				<p><?php esc_html_e('Your keys are in the Orboni dashboard under Developers. The test key is used while the payments Environment is Development.', 'orboni-for-latepoint'); ?></p>
			</div>
		</div>
		<div class="sub-section-row">
			<div class="sub-section-label">
				<h3><?php esc_html_e('Other Settings', 'orboni-for-latepoint'); ?></h3>
			</div>
			<div class="sub-section-content">
				<div class="os-row os-mb-2">
					<div class="os-col-6"><?php echo OsFormHelper::select_field('settings['.Orboni_LatePoint_Settings::CURRENCY.']', __('Currency Code', 'orboni-for-latepoint'), $currencies, Orboni_LatePoint_Settings::supports_currency($currency) ? $currency : 'USD'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- LatePoint's own field, escaped by it.?></div>
				</div>
				<p><?php esc_html_e('The currency your prices are in: LatePoint keeps only a currency symbol, so choose its code here. Crypto is not offered in a currency Orboni does not take.', 'orboni-for-latepoint'); ?></p>
				<p>
					<?php esc_html_e('Webhook address, to add in the Orboni dashboard under Developers → Webhooks (once for live, once for test):', 'orboni-for-latepoint'); ?>
					<br><code><?php echo esc_html(Orboni_LatePoint_Webhook::url()); ?></code>
				</p>
				<?php echo OsFormHelper::toggler_field('settings['.Orboni_LatePoint_Settings::DEBUG.']', __('Debug Log', 'orboni-for-latepoint'), Orboni_LatePoint_Settings::debug(), false, false, ['sub_label' => __('Write requests and webhooks to the site\'s PHP error log.', 'orboni-for-latepoint')]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- LatePoint's own field, escaped by it.?>
			</div>
		</div>
		<?php
    }

    /**
     * The crypto box on a crypto order's screen: what was paid, the order's
     * payment pages and its notes, and "View in Orboni".
     *
     * @param  mixed  $order
     */
    public static function order_box($order)
    {
        if (! $order instanceof OsOrderModel || $order->is_new_record() || ! Orboni_LatePoint_Orders::ours((int) $order->id)) {
            return;
        }
        $order_id = (int) $order->id;
        $summary = json_decode(Orboni_LatePoint_Orders::meta($order_id, Orboni_LatePoint_Orders::META_PAID), true);
        $states = Orboni_LatePoint_Orders::states($order_id);
        $mode = Orboni_LatePoint_Orders::mode($order_id); ?>
		<div class="orboni-latepoint-order">
			<?php
            // The order's step as this screen shows it: its save then tells a stale screen from a change made on purpose.
            $orboni_step = Orboni_LatePoint_Orders::meta($order_id, Orboni_LatePoint_Orders::META_STEP); ?>
			<input type="hidden" name="<?php echo esc_attr(Orboni_LatePoint_Orders::SHOWN_FIELD); ?>" value="<?php echo esc_attr($orboni_step !== '' ? $orboni_step : '-'); ?>">
			<div class="os-form-sub-header"><h3><?php esc_html_e('Crypto payment (Orboni)', 'orboni-for-latepoint'); ?></h3></div>
			<p>
				<?php
                echo esc_html(sprintf(
                    /* translators: 1: "live" or "test", 2: what is due, with its currency */
                    __('Mode: %1$s. Due from crypto now: %2$s.', 'orboni-for-latepoint'),
                    $mode,
                    Orboni_LatePoint_Settings::format_minor(Orboni_LatePoint_Orders::due_minor($order_id), Orboni_LatePoint_Orders::currency($order_id))
                ));
        if (is_array($summary) && isset($summary['amount'], $summary['coin'])) {
            echo '<br>'.esc_html(sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: what it counted for */
                __('Paid: %1$s %2$s on %3$s (%4$s).', 'orboni-for-latepoint'),
                (string) $summary['amount'],
                (string) $summary['coin'],
                (string) ($summary['network'] ?? ''),
                (string) ($summary['received'] ?? '')
            ));
        } ?>
			</p>
			<ul>
				<?php foreach (array_reverse(Orboni_LatePoint_Orders::sessions($order_id)) as $session) { ?>
					<li><code><?php echo esc_html($session); ?></code> <?php echo esc_html((string) ($states[$session] ?? '')); ?></li>
				<?php } ?>
			</ul>
			<?php if (Orboni_LatePoint_Orders::notes($order_id) !== []) { ?>
				<ul class="orboni-latepoint-notes">
					<?php foreach (array_reverse(Orboni_LatePoint_Orders::notes($order_id)) as $note) { ?>
						<li><small><?php echo esc_html(wp_date((string) get_option('date_format').' '.(string) get_option('time_format'), (int) $note[0])); ?></small><br><?php echo esc_html($note[1]); ?></li>
					<?php } ?>
				</ul>
			<?php } ?>
			<p><a href="<?php echo esc_url(Orboni_LatePoint_Settings::dashboard_url()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('View in Orboni', 'orboni-for-latepoint'); ?></a></p>
		</div>
		<?php
    }
}
