<?php
/**
 * FooEvents tickets: send each ticket (PDF, or its QR image) to WhatsApp and remind attendees before the event.
 *
 * Loaded only when FooEvents is active (see apivro_woonotify_load_fooevents()).
 *
 * One record per ticket and kind ("ticket" | "reminder") in post meta `_apivro_wa_{kind}`:
 *   scheduled → a job is queued (or will be retried)
 *   waiting   → sending is paused or the device is offline; scan() queues it again once it is back
 *   accepted  → NgirimWA accepted the message; check_status() asks for the final result
 *   sent | failed | skipped → final
 * `_apivro_wa_{kind}_open` mirrors the state while it is not final, so open tickets can be found by index.
 *
 * @package NgirimWA_Woo
 */

if (!defined('ABSPATH')) {
    exit;
}

class APIvro_FooEvents {

    const OPTION = 'apivro_woonotify_fooevents';
    const SLOT_OPTION = 'apivro_woonotify_fooevents_slot';
    const GROUP = 'apivro_fooevents_tickets';

    const HOOK_ORDER = 'apivro_fooevents_process_order';
    const HOOK_SEND = 'apivro_fooevents_send_ticket';
    const HOOK_SCAN = 'apivro_fooevents_scan';
    const HOOK_CHECK = 'apivro_fooevents_check_status';

    const SCAN_INTERVAL = 900;
    const MAX_ATTEMPTS = 3;
    /** How often a ticket may go back from "waiting" to the queue before it is marked as failed. */
    const MAX_WAITS = 8;
    /** Largest file sent (the API accepts 25 MB of JSON; base64 adds a third). */
    const MAX_FILE_BYTES = 10485760;
    /** Reminders planned per scan. The rest follows in the next scans. */
    const PLAN_LIMIT = 300;

    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // FooEvents creates the tickets and their PDFs on this hook with priority 99.
        add_action('woocommerce_order_status_changed', array($this, 'on_status_changed'), 100, 3);

        add_action(self::HOOK_ORDER, array($this, 'process_order'), 10, 2);
        add_action(self::HOOK_SEND, array($this, 'send_ticket'), 10, 4);
        add_action(self::HOOK_SCAN, array($this, 'scan'));
        add_action(self::HOOK_CHECK, array($this, 'check_status'));

        add_action('admin_init', array($this, 'ensure_schedules'));
        if (wp_doing_cron()) {
            $this->ensure_schedules();
        }
    }

    /* ---------------------------------------------------------------- Settings */

    public static function default_message($kind) {
        if ($kind === 'reminder') {
            return __("Hi {attendee_name}, a reminder that *{event_name}* is coming up.\n\nDate: {event_date}\nTime: {event_time}\nVenue: {event_location}\nTicket: {ticket_number}\n\nYour ticket is attached. Please show the QR code at the entrance.", 'apivro-woonotify');
        }
        return __("Hi {attendee_name}, here is your ticket for *{event_name}*.\n\nDate: {event_date}\nTime: {event_time}\nVenue: {event_location}\nTicket: {ticket_number}\nOrder: {order_number}\n\nPlease show the QR code at the entrance.", 'apivro-woonotify');
    }

    /** Everything is off by default: updating the plugin must not start sending by itself. */
    public static function settings() {
        $saved = get_option(self::OPTION, array());
        return array_merge(array(
            'enabled'          => 0,
            'trigger'          => 'completed',
            'recipient'        => 'attendee',
            'message'          => self::default_message('ticket'),
            'reminder_enabled' => 0,
            'reminder_days'    => 1,
            'reminder_time'    => '09:00',
            'reminder_message' => self::default_message('reminder'),
        ), is_array($saved) ? $saved : array());
    }

    public static function variables() {
        return array(
            '{attendee_name}'  => __('Attendee name', 'apivro-woonotify'),
            '{event_name}'     => __('Event name', 'apivro-woonotify'),
            '{event_date}'     => __('Event date', 'apivro-woonotify'),
            '{event_time}'     => __('Event time', 'apivro-woonotify'),
            '{event_location}' => __('Event location', 'apivro-woonotify'),
            '{ticket_number}'  => __('Ticket number', 'apivro-woonotify'),
            '{ticket_type}'    => __('Ticket type (product variation)', 'apivro-woonotify'),
            '{customer_name}'  => __('Customer name', 'apivro-woonotify'),
            '{order_number}'   => __('Order number', 'apivro-woonotify'),
        );
    }

    /** True when FooEvents PDF Tickets creates a PDF for each ticket. */
    public static function pdf_enabled() {
        return class_exists('FooEvents_PDF_Tickets') && get_option('globalFooEventsPDFTicketsEnable') === 'yes';
    }

    /* ---------------------------------------------------------------- Records */

    public function get_record($ticket_id, $kind) {
        $record = get_post_meta($ticket_id, '_apivro_wa_' . $kind, true);
        return is_array($record) ? $record : array();
    }

    private function save_record($ticket_id, $kind, $record) {
        update_post_meta($ticket_id, '_apivro_wa_' . $kind, $record);
        if (in_array($record['state'], array('scheduled', 'waiting', 'accepted'), true)) {
            update_post_meta($ticket_id, '_apivro_wa_' . $kind . '_open', $record['state']);
        } else {
            $this->close_record($ticket_id, $kind);
        }
    }

    private function close_record($ticket_id, $kind) {
        delete_post_meta($ticket_id, '_apivro_wa_' . $kind . '_open');
    }

    /** Forget a job that no longer applies, so it can be planned again later. */
    private function drop_record($ticket_id, $kind) {
        $this->close_record($ticket_id, $kind);
        delete_post_meta($ticket_id, '_apivro_wa_' . $kind);
        if ($kind === 'reminder') {
            delete_post_meta($ticket_id, '_apivro_wa_reminder_for');
        }
    }

    private function open_tickets($kind, $state, $limit) {
        global $wpdb;
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s ORDER BY meta_id LIMIT %d",
            '_apivro_wa_' . $kind . '_open',
            $state,
            $limit
        )));
    }

    private function has_open_tickets() {
        global $wpdb;
        return (bool) $wpdb->get_var("SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_apivro_wa_ticket_open', '_apivro_wa_reminder_open') LIMIT 1");
    }

    /**
     * Queue one ticket.
     *
     * @param bool $new_round True sends a new message. False repeats the previous one with the same
     *                        Idempotency-Key, so NgirimWA never delivers it twice.
     */
    private function schedule($ticket_id, $kind, $delay = 0, $new_round = false, $fields = array()) {
        $record = $this->get_record($ticket_id, $kind);
        $round = isset($record['round']) ? (int) $record['round'] : 0;
        $record = array_merge(array('manual' => 0, 'waits' => 0, 'event_date' => ''), $record, array('error' => ''), $fields, array(
            'state' => 'scheduled',
            'round' => $round === 0 || $new_round ? $round + 1 : $round,
            'time'  => time() + $delay,
        ));
        $this->save_record($ticket_id, $kind, $record);
        as_schedule_single_action($record['time'], self::HOOK_SEND, array((int) $ticket_id, $kind, $record['round'], 1), self::GROUP);
    }

    /* ---------------------------------------------------------------- FooEvents data */

    /** All tickets of an order, oldest first. */
    public function order_ticket_ids($order_id) {
        global $wpdb;
        return array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'WooCommerceEventsOrderID' AND m.meta_value = %s
             WHERE p.post_type = 'event_magic_tickets' AND p.post_status NOT IN ('trash', 'auto-draft')
             GROUP BY p.ID ORDER BY p.ID",
            (string) $order_id
        )));
    }

    private function order_has_event($order) {
        return $order->get_meta('WooCommerceEventsOrderTickets', true) || $order->get_meta('WooCommerceEventsTicketsGenerated', true) === 'yes';
    }

    public function ticket_meta($ticket_id, $name) {
        $value = get_post_meta($ticket_id, 'WooCommerceEvents' . $name, true);
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function is_canceled($ticket_id) {
        return in_array(strtolower($this->ticket_meta($ticket_id, 'Status')), array('canceled', 'cancelled'), true);
    }

    /**
     * A partial refund does not mark any ticket in FooEvents; it simply stops sending the last ones.
     * Same rule here, after leaving out tickets that were canceled by hand.
     */
    private function is_refunded($ticket_id, $order) {
        $product_id = $this->ticket_meta($ticket_id, 'ProductID');
        $refunded = 0;
        foreach ($order->get_refunds() as $refund) {
            foreach ($refund->get_items('line_item') as $item) {
                if ((string) $item->get_product_id() === $product_id) {
                    $refunded += absint($item->get_quantity());
                }
            }
        }
        if ($refunded === 0) {
            return false;
        }

        $total = 0;
        $active = array();
        foreach ($this->order_ticket_ids($order->get_id()) as $id) {
            if ($this->ticket_meta($id, 'ProductID') !== $product_id) {
                continue;
            }
            $total++;
            if (!$this->is_canceled($id)) {
                $active[] = $id;
            }
        }
        return !in_array((int) $ticket_id, array_slice($active, 0, max(0, $total - $refunded)), true);
    }

    private function event_timezone($product_id) {
        $name = get_post_meta($product_id, 'WooCommerceEventsTimeZone', true);
        if (is_string($name) && $name !== '') {
            try {
                return new DateTimeZone($name);
            } catch (Exception $e) {
                return wp_timezone();
            }
        }
        return wp_timezone();
    }

    /** Start of the event, or null when unknown (Bookings: the date belongs to the ticket, not to the event). */
    public function event_start($product_id) {
        $local = (string) get_post_meta($product_id, 'WooCommerceEventsDateMySQLFormat', true);
        if (get_post_meta($product_id, 'WooCommerceEventsType', true) === 'bookings' || !preg_match('/^(\d{4})-\d\d-\d\d/', $local, $year) || (int) $year[1] < 2000) {
            return null;
        }
        try {
            return new DateTimeImmutable($local, $this->event_timezone($product_id));
        } catch (Exception $e) {
            return null;
        }
    }

    /** End of the last event day for this ticket, or null when unknown. */
    private function event_end($ticket_id) {
        $product_id = (int) $this->ticket_meta($ticket_id, 'ProductID');
        $timezone = $this->event_timezone($product_id);
        $type = get_post_meta($product_id, 'WooCommerceEventsType', true);

        if ($type === 'bookings') {
            $timestamp = (int) $this->ticket_meta($ticket_id, 'BookingDateTimestamp');
            return $timestamp > 0 ? (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone)->setTime(23, 59, 59) : null;
        }

        $end = $this->event_start($product_id);
        // FooEvents also stores an end date for one-day events, but it is not reliable there.
        if ($end && in_array($type, array('sequential', 'select'), true) && get_post_meta($product_id, 'WooCommerceEventsEndDate', true)) {
            $timestamp = (int) get_post_meta($product_id, 'WooCommerceEventsEndDateTimestamp', true);
            if ($timestamp > $end->getTimestamp()) {
                $end = (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone);
            }
        }
        return $end ? $end->setTime(23, 59, 59) : null;
    }

    /** Title as typed by the shop (get_the_title() adds typographic quotes and "Private:"). */
    private function event_name($product_id) {
        return trim(html_entity_decode((string) get_post_field('post_title', $product_id, 'raw'), ENT_QUOTES, 'UTF-8'));
    }

    public function attendee_name($ticket_id, $order = null) {
        $name = trim($this->ticket_meta($ticket_id, 'AttendeeName') . ' ' . $this->ticket_meta($ticket_id, 'AttendeeLastName'));
        if ($name === '' && $order) {
            $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        }
        return $name;
    }

    /** The number printed on the ticket. */
    public function ticket_number($ticket_id) {
        $product_id = $this->ticket_meta($ticket_id, 'ProductID');
        $formatted = $this->ticket_meta($ticket_id, 'TicketNumberFormatted');
        if ($formatted !== '' && get_post_meta($product_id, 'WooCommerceEventsTicketIdentifierOutput', true) === 'ticketnumberformatted') {
            return $formatted;
        }
        return $this->ticket_meta($ticket_id, 'TicketID');
    }

    private function ticket_type($ticket_id) {
        $variations = get_post_meta($ticket_id, 'WooCommerceEventsVariations', true);
        $names = array();
        foreach (is_array($variations) ? $variations : array() as $attribute => $value) {
            $taxonomy = str_replace('attribute_', '', $attribute);
            $term = taxonomy_exists($taxonomy) ? get_term_by('slug', $value, $taxonomy) : false;
            $names[] = $term ? $term->name : (string) $value;
        }
        return implode(', ', array_filter($names));
    }

    /** Attendee number, or the buyer's when it is missing or too short to be a phone number. */
    public function recipient($ticket_id, $order) {
        $settings = self::settings();
        $numbers = array($order->get_billing_phone());
        if ($settings['recipient'] === 'attendee') {
            array_unshift($numbers, $this->ticket_meta($ticket_id, 'AttendeeTelephone'));
        }
        foreach ($numbers as $number) {
            $number = preg_replace('/\D/', '', apivro_woonotify_format_phone_number((string) $number));
            if (strlen($number) >= 8 && strlen($number) <= 15) {
                return $number;
            }
        }
        return '';
    }

    /** Files FooEvents stores for a ticket: its own PDF and the QR/barcode image. */
    private function ticket_files($ticket_id) {
        $id = $this->ticket_meta($ticket_id, 'TicketID');
        $hash = $this->ticket_meta($ticket_id, 'TicketHash');
        $name = $hash !== '' ? $hash . '-' . $id : $id;
        if ($id === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            return array('pdf' => '', 'qr' => '');
        }
        $uploads = wp_upload_dir(null, false);
        $base = $uploads['basedir'] . '/fooevents/';
        $qr = $base . 'barcodes/' . $name;
        $product_id = $this->ticket_meta($ticket_id, 'ProductID');
        $formatted = get_post_meta($product_id, 'WooCommerceEventsTicketIdentifierOutput', true) === 'ticketnumberformatted' && is_readable($qr . '-tn.png');

        return apply_filters('apivro_fooevents_ticket_files', array(
            'pdf' => $base . 'pdftickets/' . $name . '-' . $name . '.pdf',
            'qr'  => $qr . ($formatted ? '-tn.png' : '.png'),
        ), $ticket_id);
    }

    /** @return array Extra API fields for apivro_send_message(), or array('error' => reason). */
    private function attachment($ticket_id, $attempt) {
        $files = $this->ticket_files($ticket_id);
        $usable = function ($file) {
            return $file !== '' && is_readable($file) && filesize($file) > 0;
        };

        if ($usable($files['pdf'])) {
            $kind = 'pdf';
        } elseif (self::pdf_enabled() && $attempt < self::MAX_ATTEMPTS) {
            return array('error' => 'not_ready'); // FooEvents may still be writing it
        } elseif ($usable($files['qr'])) {
            $kind = 'qr';
        } else {
            return array('error' => 'no_file');
        }

        if (filesize($files[$kind]) > self::MAX_FILE_BYTES) {
            return array('error' => 'too_large');
        }
        $data = base64_encode((string) file_get_contents($files[$kind]));
        if ($kind === 'qr') {
            return array('media' => 'data:image/png;base64,' . $data, 'media_type' => 'image');
        }
        $event = $this->event_name((int) $this->ticket_meta($ticket_id, 'ProductID'));
        $event = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/', ' ', $event)));
        return array(
            'media'      => 'data:application/pdf;base64,' . $data,
            'media_type' => 'document',
            'file_name'  => trim(wp_html_excerpt($event, 60) . ' ' . $this->ticket_number($ticket_id)) . '.pdf',
        );
    }

    /** Fill in the variables. A line whose variables are all empty is left out (e.g. "Venue: "). */
    private function render_message($template, $ticket_id, $order) {
        $product_id = (int) $this->ticket_meta($ticket_id, 'ProductID');
        $start = $this->event_start($product_id);
        if ($start) {
            $date = wp_date(get_option('date_format'), $start->getTimestamp(), $start->getTimezone());
            $time = $start->format('H:i') === '00:00' ? '' : wp_date(get_option('time_format'), $start->getTimestamp(), $start->getTimezone());
        } else {
            $date = $this->ticket_meta($ticket_id, 'BookingDate') ?: (string) get_post_meta($product_id, 'WooCommerceEventsDate', true);
            $time = $this->ticket_meta($ticket_id, 'BookingSlot');
        }

        $values = array(
            '{attendee_name}'  => $this->attendee_name($ticket_id, $order),
            '{event_name}'     => $this->event_name($product_id),
            '{event_date}'     => $date,
            '{event_time}'     => $time,
            '{event_location}' => trim(wp_strip_all_tags((string) get_post_meta($product_id, 'WooCommerceEventsLocation', true))),
            '{ticket_number}'  => $this->ticket_number($ticket_id),
            '{ticket_type}'    => $this->ticket_type($ticket_id),
            '{customer_name}'  => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            '{order_number}'   => (string) $order->get_order_number(),
        );

        $lines = array();
        foreach (preg_split('/\r\n|\r|\n/', $template) as $line) {
            $used = array_filter(array_keys($values), function ($name) use ($line) {
                return strpos($line, $name) !== false;
            });
            if ($used && implode('', array_intersect_key($values, array_flip($used))) === '') {
                continue;
            }
            $lines[] = strtr($line, $values);
        }
        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /* ---------------------------------------------------------------- Sending */

    private function allowed_statuses($manual) {
        $settings = self::settings();
        return !$manual && $settings['trigger'] === 'completed' ? array('completed') : wc_get_is_paid_statuses();
    }

    /** Why this ticket must not be sent: '' when it may. */
    public function problem($ticket_id, $order, $manual) {
        if (!$order) {
            return 'no_order';
        }
        if ($this->is_canceled($ticket_id)) {
            return 'canceled';
        }
        if (strtolower($this->ticket_meta($ticket_id, 'Status')) === 'unpaid' || !$order->has_status($this->allowed_statuses($manual))) {
            return 'order_status';
        }
        if ($this->is_refunded($ticket_id, $order)) {
            return 'refunded';
        }
        if (!$manual) {
            if (strtolower($this->ticket_meta($ticket_id, 'Status')) === 'checked in') {
                return 'checked_in';
            }
            // Shops often complete old orders in bulk after the event.
            $end = $this->event_end($ticket_id);
            if ($end && time() > $end->getTimestamp()) {
                return 'event_over';
            }
        }
        return '';
    }

    public static function describe($code) {
        $texts = array(
            'no_order'     => __('The order was not found.', 'apivro-woonotify'),
            'canceled'     => __('The ticket is canceled.', 'apivro-woonotify'),
            'order_status' => __('The order is not paid or not completed yet.', 'apivro-woonotify'),
            'refunded'     => __('The ticket is refunded.', 'apivro-woonotify'),
            'checked_in'   => __('The attendee is already checked in.', 'apivro-woonotify'),
            'event_over'   => __('The event is over.', 'apivro-woonotify'),
            'no_phone'     => __('No valid WhatsApp number on the ticket or the order.', 'apivro-woonotify'),
            'not_ready'    => __('The ticket PDF is not ready yet.', 'apivro-woonotify'),
            'no_file'      => __('FooEvents has no PDF or QR image for this ticket. Open the ticket in FooEvents to create it, then send again.', 'apivro-woonotify'),
            'too_large'    => __('The ticket PDF is larger than 10 MB. Use a smaller header image in FooEvents.', 'apivro-woonotify'),
        );
        return isset($texts[$code]) ? $texts[$code] : $code;
    }

    public function on_status_changed($order_id, $old_status, $new_status) {
        $settings = self::settings();
        if (!$settings['enabled'] || !in_array($new_status, $this->allowed_statuses(false), true)) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order || !$this->order_has_event($order)) {
            return;
        }
        $args = array((int) $order_id, 1);
        if (!as_has_scheduled_action(self::HOOK_ORDER, $args, self::GROUP)) {
            as_enqueue_async_action(self::HOOK_ORDER, $args, self::GROUP);
        }
    }

    /** Queue every ticket of an order that was not sent yet. */
    public function process_order($order_id, $attempt = 1) {
        $tickets = $this->order_ticket_ids($order_id);
        if (!$tickets) {
            // Another request may still be creating them, or FooEvents waits for a later order status.
            if ($attempt < self::MAX_ATTEMPTS) {
                as_schedule_single_action(time() + 300, self::HOOK_ORDER, array((int) $order_id, $attempt + 1), self::GROUP);
            }
            return;
        }
        $delay = 0;
        foreach ($tickets as $ticket_id) {
            $record = $this->get_record($ticket_id, 'ticket');
            if ($record && !in_array($record['state'], array('failed', 'skipped'), true)) {
                continue;
            }
            $this->schedule($ticket_id, 'ticket', $delay, true, array('manual' => 0, 'waits' => 0));
            $delay += 10;
        }
        $this->ensure_schedules();
    }

    /** Sent by an admin from the order page. Works even when automatic sending is off. */
    public function send_now($ticket_ids) {
        $delay = 0;
        foreach ($ticket_ids as $ticket_id) {
            $this->schedule($ticket_id, 'ticket', $delay, true, array('manual' => 1, 'waits' => 0));
            $delay += 5;
        }
        $this->ensure_schedules();
    }

    public function send_ticket($ticket_id, $kind, $round, $attempt = 1) {
        $record = $this->get_record($ticket_id, $kind);
        if (!$record || $record['state'] !== 'scheduled' || (int) $record['round'] !== (int) $round) {
            return; // already sent, or replaced by a newer job
        }
        $manual = !empty($record['manual']);
        $settings = self::settings();
        $product_id = (int) $this->ticket_meta($ticket_id, 'ProductID');
        $start = $this->event_start($product_id);

        if (!$manual) {
            $enabled = $kind === 'reminder' ? $settings['reminder_enabled'] : $settings['enabled'];
            // Turned off, or the event moved to another date: plan it again when it applies.
            if (!$enabled || ($kind === 'reminder' && (!$start || $start->format('Y-m-d') !== $record['event_date']))) {
                $this->drop_record($ticket_id, $kind);
                return;
            }
        }

        $order = wc_get_order((int) $this->ticket_meta($ticket_id, 'OrderID'));
        $problem = $this->problem($ticket_id, $order, $manual);
        if ($problem === '' && $kind === 'reminder' && $this->reminder_closes($start) <= time()) {
            $problem = 'event_over';
        }
        if ($problem !== '') {
            $this->finish($ticket_id, $kind, $record, 'skipped', self::describe($problem));
            return;
        }

        $paused = apivro_woonotify_paused();
        if ($paused) {
            $this->finish($ticket_id, $kind, $record, 'waiting', $paused['message']);
            return;
        }

        $record['to'] = $this->recipient($ticket_id, $order);
        if ($record['to'] === '') {
            $this->finish($ticket_id, $kind, $record, 'failed', self::describe('no_phone'));
            return;
        }

        $extra = $this->attachment($ticket_id, $attempt);
        if (isset($extra['error'])) {
            if ($extra['error'] === 'not_ready') {
                $this->retry($ticket_id, $kind, $record, $attempt, 120, self::describe('not_ready'));
            } else {
                $this->finish($ticket_id, $kind, $record, 'failed', self::describe($extra['error']));
            }
            return;
        }
        $record['file'] = $extra['media_type'] === 'image' ? 'qr' : 'pdf';
        if ($kind === 'reminder') {
            // A reminder that arrives after the event is worse than none. 3600 is the API default.
            $extra['expires_in'] = (int) max(30, min(3600, $this->reminder_closes($start) - time()));
        }

        $message = $this->render_message($kind === 'reminder' ? $settings['reminder_message'] : $settings['message'], $ticket_id, $order);
        $key = 'wcft-' . md5(implode('|', array(home_url(), $ticket_id, $kind, $record['event_date'], $record['round'])));
        $ref = preg_replace('/[^\x20-\x7E]/', '', 'WC-' . $order->get_order_number() . '-T' . $this->ticket_meta($ticket_id, 'TicketID'));

        $response = apivro_send_message($record['to'], $message, $key, $ref, $extra);
        $last = $response ? null : apivro_woonotify_last_error();
        if ($response || $last['code'] === 'idempotency_key_mismatch') {
            // Mismatch: this message was accepted before (the reply got lost) and the template changed since.
            $record['tracking_id'] = !empty($response['tracking_id']) ? sanitize_text_field($response['tracking_id']) : '';
            $this->finish($ticket_id, $kind, $record, 'accepted');
            return;
        }

        $error = apivro_woonotify_describe_error($last);
        if ($last['code'] === 'paused' || in_array($last['code'], apivro_woonotify_pause_codes(), true)) {
            $this->finish($ticket_id, $kind, $record, 'waiting', $error);
        } elseif (apivro_woonotify_is_permanent_error($last)) {
            $this->finish($ticket_id, $kind, $record, 'failed', $error);
        } else {
            $this->retry($ticket_id, $kind, $record, $attempt, max((int) $last['retry_after'], pow(2, $attempt) * 60), $error);
        }
    }

    private function finish($ticket_id, $kind, $record, $state, $error = '') {
        $record['state'] = $state;
        $record['error'] = $error;
        $record['time'] = time();
        $this->save_record($ticket_id, $kind, $record);

        if ($state === 'accepted') {
            if (empty($record['tracking_id'])) {
                $this->close_record($ticket_id, $kind); // nothing to ask for later
            } elseif (!as_has_scheduled_action(self::HOOK_CHECK, null, self::GROUP)) {
                as_schedule_single_action(time() + 120, self::HOOK_CHECK, array(), self::GROUP);
            }
        } elseif ($state === 'waiting') {
            $this->ensure_schedules();
        }
        if ($state === 'failed' || $state === 'waiting') {
            wc_get_logger()->warning(sprintf('Ticket #%d (%s) %s: %s', $ticket_id, $kind, $state, $error), array('source' => 'ngirimwa-woo'));
        }
    }

    /** Temporary failure: try again shortly, then leave it to scan(). */
    private function retry($ticket_id, $kind, $record, $attempt, $delay, $error) {
        if ($attempt >= self::MAX_ATTEMPTS) {
            $this->finish($ticket_id, $kind, $record, 'waiting', $error);
            return;
        }
        $record['time'] = time() + min($delay, 3600);
        $record['error'] = $error;
        $this->save_record($ticket_id, $kind, $record);
        as_schedule_single_action($record['time'], self::HOOK_SEND, array((int) $ticket_id, $kind, (int) $record['round'], $attempt + 1), self::GROUP);
    }

    /* ---------------------------------------------------------------- Background jobs */

    /** Keep the recurring scan running only while there is something to do. */
    public function ensure_schedules() {
        if (!function_exists('as_has_scheduled_action')) {
            return;
        }
        $settings = self::settings();
        $needed = $settings['enabled'] || $settings['reminder_enabled'] || $this->has_open_tickets();
        $scheduled = as_has_scheduled_action(self::HOOK_SCAN, null, self::GROUP);
        if ($needed && !$scheduled) {
            as_schedule_recurring_action(time() + 60, self::SCAN_INTERVAL, self::HOOK_SCAN, array(), self::GROUP);
        } elseif (!$needed && $scheduled) {
            as_unschedule_all_actions(self::HOOK_SCAN, array(), self::GROUP);
        }
    }

    /** Every 15 minutes: queue tickets that were waiting and plan reminders that are due. */
    public function scan() {
        if (apivro_woonotify_paused()) {
            return;
        }
        $waiting = array();
        foreach (array('ticket', 'reminder') as $kind) {
            foreach ($this->open_tickets($kind, 'waiting', 100) as $ticket_id) {
                $waiting[] = array($ticket_id, $kind);
            }
            // A job that never ran (cron stopped, PHP died): repeat it. Same round, so it cannot arrive twice.
            foreach ($this->open_tickets($kind, 'scheduled', 1000) as $ticket_id) {
                $record = $this->get_record($ticket_id, $kind);
                if ($record && $record['time'] < time() - HOUR_IN_SECONDS) {
                    $waiting[] = array($ticket_id, $kind);
                }
            }
        }
        $events = $this->due_events();
        if (!$waiting && !$events) {
            return;
        }

        // One cheap request decides for all of them; nothing is sent while the device is offline.
        $check = apivro_woonotify_check_connection();
        if (!$check['ok'] || !isset($check['data']['status']) || $check['data']['status'] !== 'connected') {
            if (in_array($check['code'], apivro_woonotify_pause_codes(), true)) {
                apivro_woonotify_pause($check);
            }
            return;
        }

        $delay = 0;
        foreach (array_slice($waiting, 0, 100) as $item) {
            list($ticket_id, $kind) = $item;
            $record = $this->get_record($ticket_id, $kind);
            if (!$record) {
                $this->close_record($ticket_id, $kind);
                continue;
            }
            if ($record['waits'] >= self::MAX_WAITS) {
                $this->finish($ticket_id, $kind, $record, 'failed', $record['error']);
                continue;
            }
            $this->schedule($ticket_id, $kind, $delay, false, array('waits' => $record['waits'] + 1));
            $delay += 10;
        }

        foreach ($events as $product_id => $start) {
            $this->plan_reminders($product_id, $start);
        }
    }

    public function reminder_due($start) {
        $settings = self::settings();
        list($hour, $minute) = array_map('intval', explode(':', $settings['reminder_time']));
        return $start->modify('-' . (int) $settings['reminder_days'] . ' days')->setTime($hour, $minute)->getTimestamp();
    }

    /** Reminders stop when the event starts (end of the day when no time is set). */
    private function reminder_closes($start) {
        return ($start->format('H:i') === '00:00' ? $start->setTime(23, 59, 59) : $start)->getTimestamp();
    }

    /** @return array product ID => start, for events whose reminders should go out now. */
    private function due_events() {
        $settings = self::settings();
        if (!$settings['reminder_enabled']) {
            return array();
        }
        global $wpdb;
        $ids = $wpdb->get_col(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'WooCommerceEventsEvent' AND m.meta_value = 'Event'
             WHERE p.post_type = 'product' AND p.post_status NOT IN ('trash', 'auto-draft') GROUP BY p.ID"
        );
        $events = array();
        foreach ($ids as $product_id) {
            $start = $this->event_start((int) $product_id);
            if ($start && time() >= $this->reminder_due($start) && time() < $this->reminder_closes($start)) {
                $events[(int) $product_id] = $start;
            }
        }
        return $events;
    }

    private function plan_reminders($product_id, $start) {
        $slot = max(time(), (int) get_option(self::SLOT_OPTION, 0));
        if ($slot > time() + 2 * self::SCAN_INTERVAL) {
            return; // enough reminders are queued already
        }

        global $wpdb;
        $event_date = $start->format('Y-m-d');
        $tickets = array_map('intval', $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'WooCommerceEventsProductID' AND m.meta_value = %s
             LEFT JOIN {$wpdb->postmeta} r ON r.post_id = p.ID AND r.meta_key = '_apivro_wa_reminder_for' AND r.meta_value = %s
             WHERE p.post_type = 'event_magic_tickets' AND p.post_status NOT IN ('trash', 'auto-draft') AND r.meta_id IS NULL
             GROUP BY p.ID ORDER BY p.ID",
            (string) $product_id,
            $event_date
        )));
        if (!$tickets) {
            return;
        }

        // 15–30 s apart protects the sender number; faster only when the event would start before the last one.
        $gap = (int) min(30, max(4, floor(($this->reminder_closes($start) - $slot) * 0.8 / count($tickets))));
        $due = $this->reminder_due($start);
        $planned = 0;
        foreach ($tickets as $ticket_id) {
            if ($planned >= self::PLAN_LIMIT) {
                break;
            }
            $order = wc_get_order((int) $this->ticket_meta($ticket_id, 'OrderID'));
            if ($this->problem($ticket_id, $order, false) !== '') {
                continue; // may still be paid or restored later
            }
            update_post_meta($ticket_id, '_apivro_wa_reminder_for', $event_date);
            if ($this->got_ticket_after($ticket_id, $order, $due)) {
                continue;
            }
            $this->schedule($ticket_id, 'reminder', $slot - time(), true, array('manual' => 0, 'waits' => 0, 'event_date' => $event_date));
            $slot += wp_rand((int) ceil($gap / 2), $gap);
            $planned++;
        }
        update_option(self::SLOT_OPTION, $slot, false);
    }

    /** Bought after the reminder time: the ticket itself just arrived, a reminder would only repeat it. */
    private function got_ticket_after($ticket_id, $order, $due) {
        $record = $this->get_record($ticket_id, 'ticket');
        if ($record && $record['time'] >= $due && in_array($record['state'], array('scheduled', 'waiting', 'accepted', 'sent'), true)) {
            return true;
        }
        $settings = self::settings();
        $date = $settings['trigger'] === 'completed' ? $order->get_date_completed() : $order->get_date_paid();
        return $settings['enabled'] && !$record && $date && $date->getTimestamp() >= $due;
    }

    /** Ask NgirimWA what happened to the accepted messages. */
    public function check_status() {
        $pending = array();
        foreach (array('ticket', 'reminder') as $kind) {
            foreach ($this->open_tickets($kind, 'accepted', 50) as $ticket_id) {
                $record = $this->get_record($ticket_id, $kind);
                if (empty($record['tracking_id']) || $record['time'] < time() - DAY_IN_SECONDS) {
                    $this->close_record($ticket_id, $kind); // stays "accepted"
                    continue;
                }
                $pending[$record['tracking_id']] = array($ticket_id, $kind, $record);
            }
        }
        if (!$pending) {
            return;
        }

        $result = apivro_woonotify_request('GET', '/messages?tracking_ids=' . implode(',', array_keys($pending)));
        foreach ($result['ok'] ? $result['data'] : array() as $row) {
            if (!isset($row['tracking_id'], $row['status'], $pending[$row['tracking_id']])) {
                continue;
            }
            list($ticket_id, $kind, $record) = $pending[$row['tracking_id']];
            if (in_array($row['status'], array('sent', 'delivered', 'read'), true)) {
                $record['state'] = 'sent';
                $this->save_record($ticket_id, $kind, $record);
            } elseif ($row['status'] === 'failed') {
                $error = array(
                    'code'    => isset($row['error']['code']) ? (string) $row['error']['code'] : 'failed',
                    'message' => isset($row['error']['message']) ? (string) $row['error']['message'] : '',
                );
                // Never reached WhatsApp because the device was offline: send a new message once it is back.
                $offline = in_array($error['code'], array('expired', 'device_not_connected', 'device_logged_out'), true);
                if ($offline) {
                    $record['round']++;
                }
                $this->finish($ticket_id, $kind, $record, $offline ? 'waiting' : 'failed', apivro_woonotify_describe_error($error));
            }
        }

        if ($this->open_tickets('ticket', 'accepted', 1) || $this->open_tickets('reminder', 'accepted', 1)) {
            as_schedule_single_action(time() + 600, self::HOOK_CHECK, array(), self::GROUP);
        }
    }
}
