<?php
/**
 * FooEvents Tickets Tab View
 *
 * @package NgirimWA_Woo
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/message/view-helper.php';

settings_errors('apivro_woonotify_fooevents');

$settings = APIvro_FooEvents::settings();
?>
<?php if (!APIvro_FooEvents::pdf_enabled()) : ?>
    <div class="notice notice-info inline">
        <p><?php esc_html_e('FooEvents PDF Tickets is not active, so the QR code image of the ticket is sent instead of a PDF.', 'apivro-woonotify'); ?></p>
    </div>
<?php endif; ?>

<div class="apivro-settings-wrapper">
    <div class="apivro-settings-content">
        <form method="post">
            <h2><?php esc_html_e('Tickets', 'apivro-woonotify'); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Send tickets automatically', 'apivro-woonotify'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="apivro_fooevents[enabled]" value="1" <?php checked($settings['enabled']); ?>>
                            <?php esc_html_e('Send each FooEvents ticket to WhatsApp as a PDF', 'apivro-woonotify'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('Every ticket counts as one message. Tickets can always be sent by hand from the order page, also for older orders.', 'apivro-woonotify'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="apivro_fooevents_trigger"><?php esc_html_e('Send when the order is', 'apivro-woonotify'); ?></label></th>
                    <td>
                        <select id="apivro_fooevents_trigger" name="apivro_fooevents[trigger]">
                            <option value="completed" <?php selected($settings['trigger'], 'completed'); ?>><?php esc_html_e('Completed', 'apivro-woonotify'); ?></option>
                            <option value="processing" <?php selected($settings['trigger'], 'processing'); ?>><?php esc_html_e('Processing or Completed', 'apivro-woonotify'); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="apivro_fooevents_recipient"><?php esc_html_e('Send to', 'apivro-woonotify'); ?></label></th>
                    <td>
                        <select id="apivro_fooevents_recipient" name="apivro_fooevents[recipient]">
                            <option value="attendee" <?php selected($settings['recipient'], 'attendee'); ?>><?php esc_html_e('Each attendee', 'apivro-woonotify'); ?></option>
                            <option value="customer" <?php selected($settings['recipient'], 'customer'); ?>><?php esc_html_e('The buyer', 'apivro-woonotify'); ?></option>
                        </select>
                        <p class="description"><?php esc_html_e('Attendees need a phone number: turn on the attendee telephone field in the event settings. Tickets without a valid number go to the buyer.', 'apivro-woonotify'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="apivro_fooevents_message"><?php esc_html_e('Ticket message', 'apivro-woonotify'); ?></label></th>
                    <td>
                        <textarea id="apivro_fooevents_message" name="apivro_fooevents[message]" class="large-text code" rows="10" maxlength="1000"><?php echo esc_textarea($settings['message']); ?></textarea>
                        <p class="description"><?php esc_html_e('Shown below the ticket file. Lines whose variables are empty are left out.', 'apivro-woonotify'); ?></p>
                    </td>
                </tr>
            </table>

            <h2><?php esc_html_e('Reminder', 'apivro-woonotify'); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Send a reminder', 'apivro-woonotify'); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="apivro_fooevents[reminder_enabled]" value="1" <?php checked($settings['reminder_enabled']); ?>>
                            <?php esc_html_e('Send the ticket again before the event', 'apivro-woonotify'); ?>
                        </label>
                        <p class="description"><?php esc_html_e('Goes to every valid ticket, including tickets sold before this was turned on. Events with Bookings dates are not supported yet.', 'apivro-woonotify'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="apivro_fooevents_reminder_days"><?php esc_html_e('Reminder time', 'apivro-woonotify'); ?></label></th>
                    <td>
                        <input type="number" id="apivro_fooevents_reminder_days" name="apivro_fooevents[reminder_days]" class="small-text" min="0" max="30" value="<?php echo esc_attr($settings['reminder_days']); ?>">
                        <?php esc_html_e('day(s) before the event, at', 'apivro-woonotify'); ?>
                        <input type="time" name="apivro_fooevents[reminder_time]" value="<?php echo esc_attr($settings['reminder_time']); ?>" aria-label="<?php esc_attr_e('Reminder hour', 'apivro-woonotify'); ?>">
                        <p class="description"><?php esc_html_e('In the time zone of the event. Reminders are sent one by one, 15–30 seconds apart, to protect your WhatsApp number.', 'apivro-woonotify'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="apivro_fooevents_reminder_message"><?php esc_html_e('Reminder message', 'apivro-woonotify'); ?></label></th>
                    <td>
                        <textarea id="apivro_fooevents_reminder_message" name="apivro_fooevents[reminder_message]" class="large-text code" rows="10" maxlength="1000"><?php echo esc_textarea($settings['reminder_message']); ?></textarea>
                    </td>
                </tr>
            </table>

            <?php wp_nonce_field('apivro_fooevents_action', 'apivro_fooevents_nonce'); ?>
            <p class="submit">
                <input type="submit" name="submit_fooevents_settings" class="button button-primary" value="<?php esc_attr_e('Save Changes', 'apivro-woonotify'); ?>">
            </p>
        </form>
    </div>

    <?php apivro_woonotify_render_variables_list(APIvro_FooEvents::variables()); ?>
</div>
