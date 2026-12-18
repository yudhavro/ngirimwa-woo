<?php
/**
 * FooEvents tickets: settings form and the "WhatsApp tickets" box on the order page.
 *
 * @package NgirimWA_Woo
 */

if (!defined('ABSPATH')) {
    exit;
}

class APIvro_FooEvents_Admin {

    private $tickets;

    public function __construct() {
        $this->tickets = APIvro_FooEvents::instance();
        add_action('admin_init', array($this, 'save_settings'));
        add_action('add_meta_boxes', array($this, 'add_order_box'), 30, 2);
        add_action('admin_post_apivro_fooevents_send', array($this, 'handle_send'));
        add_action('admin_notices', array($this, 'sent_notice'));
    }

    public function save_settings() {
        if (!isset($_POST['submit_fooevents_settings']) || !check_admin_referer('apivro_fooevents_action', 'apivro_fooevents_nonce') || !current_user_can('manage_options')) {
            return;
        }
        $input = isset($_POST['apivro_fooevents']) && is_array($_POST['apivro_fooevents']) ? wp_unslash($_POST['apivro_fooevents']) : array();
        $text = function ($key) use ($input) {
            return isset($input[$key]) && is_string($input[$key]) ? trim(sanitize_textarea_field($input[$key])) : '';
        };
        $time = $text('reminder_time');

        update_option(APIvro_FooEvents::OPTION, array(
            'enabled'          => empty($input['enabled']) ? 0 : 1,
            'trigger'          => $text('trigger') === 'processing' ? 'processing' : 'completed',
            'recipient'        => $text('recipient') === 'customer' ? 'customer' : 'attendee',
            'message'          => $text('message'),
            'reminder_enabled' => empty($input['reminder_enabled']) ? 0 : 1,
            'reminder_days'    => min(30, absint($text('reminder_days'))),
            'reminder_time'    => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '09:00',
            'reminder_message' => $text('reminder_message'),
        ));
        $this->tickets->ensure_schedules();
        add_settings_error('apivro_woonotify_fooevents', 'settings_updated', __('Settings saved.', 'apivro-woonotify'), 'updated');
    }

    /** Works for both order storages: HPOS passes a WC_Order, the legacy screen a WP_Post. */
    public function add_order_box($screen, $object = null) {
        $order = $this->order_from($object);
        if (!$order || !$this->tickets->order_ticket_ids($order->get_id())) {
            return;
        }
        add_meta_box('apivro-fooevents-tickets', __('WhatsApp Tickets (NgirimWA)', 'apivro-woonotify'), array($this, 'render_order_box'), $screen, 'normal', 'default');
    }

    private function order_from($object) {
        if ($object instanceof WC_Order) {
            return $object;
        }
        return $object instanceof WP_Post && $object->post_type === 'shop_order' ? wc_get_order($object->ID) : null;
    }

    public function render_order_box($object) {
        $order = $this->order_from($object);
        $sendable = 0;
        ?>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php esc_html_e('Attendee', 'apivro-woonotify'); ?></th>
                    <th><?php esc_html_e('WhatsApp number', 'apivro-woonotify'); ?></th>
                    <th><?php esc_html_e('Ticket', 'apivro-woonotify'); ?></th>
                    <th><?php esc_html_e('Reminder', 'apivro-woonotify'); ?></th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($this->tickets->order_ticket_ids($order->get_id()) as $ticket_id) :
                    $record = $this->tickets->get_record($ticket_id, 'ticket');
                    $problem = $this->tickets->problem($ticket_id, $order, true);
                    $sendable += $problem === '' ? 1 : 0;
                    ?>
                    <tr>
                        <td>
                            <?php echo esc_html($this->tickets->attendee_name($ticket_id, $order)); ?><br>
                            <a href="<?php echo esc_url((string) get_edit_post_link($ticket_id)); ?>">#<?php echo esc_html($this->tickets->ticket_number($ticket_id)); ?></a>
                        </td>
                        <td><?php echo esc_html($this->tickets->recipient($ticket_id, $order) ?: '—'); ?></td>
                        <td><?php $this->render_state($record); ?></td>
                        <td><?php $this->render_state($this->tickets->get_record($ticket_id, 'reminder')); ?></td>
                        <td>
                            <?php if ($problem === '') : ?>
                                <a class="button button-small" href="<?php echo esc_url($this->send_url($order, $ticket_id)); ?>"><?php echo $record ? esc_html__('Send again', 'apivro-woonotify') : esc_html__('Send', 'apivro-woonotify'); ?></a>
                            <?php else : ?>
                                <span class="description"><?php echo esc_html(APIvro_FooEvents::describe($problem)); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($sendable > 1) : ?>
            <p><a class="button" href="<?php echo esc_url($this->send_url($order, 0)); ?>"><?php esc_html_e('Send all tickets', 'apivro-woonotify'); ?></a></p>
        <?php endif; ?>
        <p class="description"><?php esc_html_e('To correct a number, edit the attendee phone number on the FooEvents ticket, then send again.', 'apivro-woonotify'); ?></p>
        <?php
    }

    private function render_state($record) {
        if (!$record) {
            echo '—';
            return;
        }
        $labels = array(
            'scheduled' => __('Queued', 'apivro-woonotify'),
            'waiting'   => __('Waiting', 'apivro-woonotify'),
            'accepted'  => __('Accepted by NgirimWA', 'apivro-woonotify'),
            'sent'      => __('Sent', 'apivro-woonotify'),
            'failed'    => __('Failed', 'apivro-woonotify'),
            'skipped'   => __('Skipped', 'apivro-woonotify'),
        );
        echo '<strong>' . esc_html($labels[$record['state']]) . '</strong><br>';
        echo esc_html(wp_date(get_option('date_format') . ' H:i', $record['time']));
        if (!empty($record['to'])) {
            echo '<br>' . esc_html($record['to']);
        }
        if (!empty($record['error'])) {
            echo '<br><span class="description">' . esc_html($record['error']) . '</span>';
        }
    }

    private function send_url($order, $ticket_id) {
        return wp_nonce_url(add_query_arg(array(
            'action'    => 'apivro_fooevents_send',
            'order_id'  => $order->get_id(),
            'ticket_id' => $ticket_id,
        ), admin_url('admin-post.php')), 'apivro_fooevents_send_' . $order->get_id());
    }

    public function handle_send() {
        $order_id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        check_admin_referer('apivro_fooevents_send_' . $order_id);
        $order = wc_get_order($order_id);
        if (!current_user_can('edit_shop_orders') || !$order) {
            wp_die(esc_html__('You are not allowed to do this.', 'apivro-woonotify'), '', array('response' => 403));
        }

        $ticket_id = isset($_GET['ticket_id']) ? absint($_GET['ticket_id']) : 0;
        $send = array();
        foreach ($this->tickets->order_ticket_ids($order_id) as $id) {
            if ((!$ticket_id || $ticket_id === $id) && $this->tickets->problem($id, $order, true) === '') {
                $send[] = $id;
            }
        }
        $this->tickets->send_now($send);
        wp_safe_redirect(add_query_arg('apivro_tickets_queued', count($send), $order->get_edit_order_url()));
        exit;
    }

    public function sent_notice() {
        if (!isset($_GET['apivro_tickets_queued']) || !current_user_can('edit_shop_orders')) {
            return;
        }
        $count = absint($_GET['apivro_tickets_queued']);
        printf(
            '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
            $count ? 'success' : 'warning',
            /* translators: %d: number of tickets */
            esc_html($count ? sprintf(__('%d ticket(s) queued for WhatsApp. Reload this page in a minute to see the result.', 'apivro-woonotify'), $count) : __('No ticket can be sent for this order.', 'apivro-woonotify'))
        );
    }
}

new APIvro_FooEvents_Admin();
