<?php

namespace Pixeldev\SquareWooSync\REST;

use Error;
use Pixeldev\SquareWooSync\Abstracts\RESTController;
use Pixeldev\SquareWooSync\Square\SquareHelper;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

class CustomersController extends RESTController
{
  protected $namespace = 'sws/v1';
  protected $base = 'customers';

  public function register_routes()
  {
    register_rest_route(
      $this->namespace,
      '/' . $this->base,
      [
        [
          'methods'             => WP_REST_Server::READABLE,
          'callback'            => [$this, 'get_customers'],
          'permission_callback' => [$this, 'check_permission'],
        ],
        [
          'methods'             => WP_REST_Server::CREATABLE,
          'callback'            => [$this, 'handle_process_customers'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/search',
      [
        [
          'methods'             => WP_REST_Server::READABLE,
          'callback'            => [$this, 'search_customers'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/saved-customers',
      [
        [
          'methods'             => WP_REST_Server::READABLE,
          'callback'            => [$this, 'get_saved_customers'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/match',
      [
        [
          'methods'             => WP_REST_Server::READABLE,
          'callback'            => [$this, 'match_customers'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/get-groups',
      [
        [
          'methods'             => WP_REST_Server::READABLE,
          'callback'            => [$this, 'get_groups'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/groups-segments',
      [
        [
          'methods'             => WP_REST_Server::READABLE,
          'callback'            => [$this, 'get_groups_segments'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/import',
      [
        'methods'             => WP_REST_Server::CREATABLE,
        'callback'            => [$this, 'import_customers'],
        'permission_callback' => [$this, 'check_permission'],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/import/status',
      [
        'methods'             => WP_REST_Server::READABLE,
        'callback'            => [$this, 'get_import_status'],
        'permission_callback' => [$this, 'check_permission'],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/import/clear',
      [
        'methods'             => WP_REST_Server::CREATABLE,
        'callback'            => [$this, 'clear_import_progress'],
        'permission_callback' => [$this, 'check_permission'],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/import/stop',
      [
        'methods'             => WP_REST_Server::CREATABLE,
        'callback'            => [$this, 'stop_import'],
        'permission_callback' => [$this, 'check_permission'],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/reset',
      [
        'methods'             => WP_REST_Server::CREATABLE,
        'callback'            => [$this, 'reset_customer_state'],
        'permission_callback' => [$this, 'check_permission'],
      ]
    );

    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/fetch/status',
      [
        'methods'             => WP_REST_Server::READABLE,
        'callback'            => [$this, 'get_fetch_status_endpoint'],
        'permission_callback' => [$this, 'check_permission'],
      ]
    );
  }

  /**
   * Customer import progress is stored in its own, NON-autoloaded option so the
   * per-item results don't bloat the autoloaded `square-woo-sync_settings`
   * option (which is loaded on every request). All readers/writers must go
   * through these helpers.
   */
  const IMPORT_OPTION = 'sws_customer_import_state';

  /** Maximum number of per-item result rows retained for the UI. */
  const IMPORT_RESULTS_CAP = 500;

  /**
   * Default import-state shape.
   *
   * @return array
   */
  public static function default_import_state(): array
  {
    return [
      'isImporting' => false,
      'progress'    => [
        'total'     => 0,
        'processed' => 0,
        'imported'  => 0,
        'failed'    => 0,
        'results'   => [],
        'finished'  => false,
        'error'     => '',
      ],
    ];
  }

  /**
   * Read the current import state (non-autoloaded option).
   *
   * @return array
   */
  public static function get_import_state(): array
  {
    $state = get_option(self::IMPORT_OPTION, null);
    if (!is_array($state)) {
      return self::default_import_state();
    }
    if (!isset($state['progress']) || !is_array($state['progress'])) {
      $state['progress'] = self::default_import_state()['progress'];
    }
    return $state;
  }

  /**
   * Persist import state without autoloading it.
   *
   * @param array $state
   * @return void
   */
  public static function save_import_state(array $state): void
  {
    // Cap the retained results so the option can't grow without bound.
    if (isset($state['progress']['results']) && is_array($state['progress']['results'])) {
      $count = count($state['progress']['results']);
      if ($count > self::IMPORT_RESULTS_CAP) {
        $state['progress']['results'] = array_slice($state['progress']['results'], -self::IMPORT_RESULTS_CAP);
      }
    }
    update_option(self::IMPORT_OPTION, $state, false);
  }

  /**************************************************************************
   * 2) import_customers (POST)
   *    Receives all IDs (or empty array) plus importData and batchSize
   *    Schedules chunked jobs via Action Scheduler
   **************************************************************************/
  public function import_customers(WP_REST_Request $request)
  {
    global $wpdb;

    $params     = $request->get_json_params();
    $ids        = isset($params['ids']) ? (array) $params['ids'] : [];
    $importData = isset($params['importData']) ? (array) $params['importData'] : [];
    $batchSize  = !empty($params['batchSize']) ? (int) $params['batchSize'] : 10;

    // 1) If no IDs passed => fetch all from "square_woo_customers" table.
    if (empty($ids)) {
      $table_name = $wpdb->prefix . 'square_woo_customers';
      // Grab all IDs from the DB
      $ids = $wpdb->get_col("SELECT id FROM {$table_name}");
    }


    $total = count($ids);

    // Mark as importing in the dedicated (non-autoloaded) import-state option
    $state = self::get_import_state();

    // If already importing, return error
    if (!empty($state['isImporting'])) {
      return new WP_REST_Response([
        'error'   => 'An import is already in progress.',
        'message' => 'Wait for it to complete or stop it first.'
      ], 409);
    }

    $state['isImporting'] = true;
    $state['progress'] = [
      'total'     => $total,
      'processed' => 0,
      'imported'  => 0,
      'failed'    => 0,
      'results'   => [],
      'started'   => current_time('mysql'),
      'finished'  => false,
      'error'     => ''
    ];
    self::save_import_state($state);

    // If no IDs => we do nothing, but mark progress as done
    if ($total === 0) {
      $state['isImporting'] = false;
      $state['progress']['processed'] = 0;
      $state['progress']['finished']  = true;
      $state['progress']['error']     = 'No IDs provided; import ended.';
      self::save_import_state($state);

      return new WP_REST_Response([
        'message' => 'No IDs provided, import ended.',
        'total'   => 0,
        'status'  => 'done'
      ], 200);
    }

    // Break the IDs into chunks
    $chunks = array_chunk($ids, $batchSize);
    $total_chunks = count($chunks);

    foreach ($chunks as $index => $chunk) {
      $queued = as_enqueue_async_action(
        'sws_run_customer_import_chunk',
        [array_values($chunk), $importData, $index, $total_chunks],
        'square_customers_import'
      );

      if (!$queued) {
        // If we fail to queue, update the error
        $state = self::get_import_state();
        $state['progress']['error'] = 'Failed to queue import job';
        self::save_import_state($state);

        return new WP_REST_Response([
          'error' => 'Failed to queue import job',
          'message' => 'Please check your queue configuration'
        ], 500);
      }
    }

    return new WP_REST_Response([
      'message' => 'Import scheduled in background',
      'total'   => $total,
      'batchSize' => $batchSize,
      'chunks' => $total_chunks
    ], 200);
  }

  /**************************************************************************
   * 3) get_import_status (GET)
   *    Return isImporting + progress + queue info => front end can poll
   **************************************************************************/
  public function get_import_status(WP_REST_Request $request)
  {
    $state = self::get_import_state();

    $isImporting = !empty($state['isImporting']);
    $progress    = $state['progress'] ?? null;

    // Check Action Scheduler for actual job status
    $queue_depth = 0;

    try {
      if (function_exists('as_get_scheduled_actions')) {
        foreach (['sws_run_customer_import_chunk', 'sws_import_customers_chunk'] as $hook) {
          foreach ([\ActionScheduler_Store::STATUS_PENDING, \ActionScheduler_Store::STATUS_RUNNING] as $status) {
            $queue_depth += count(as_get_scheduled_actions([
              'hook'     => $hook,
              'status'   => $status,
              'per_page' => -1,
            ], 'ids'));
          }
        }
      }

      // If no jobs remain but isImporting is still true, mark as finished
      if ($isImporting && $queue_depth == 0) {
        if (!isset($progress['finished']) || !$progress['finished']) {
          $progress['finished'] = true;
          $progress['finished_at'] = current_time('mysql');
          $state['isImporting'] = false;
          $state['progress'] = $progress;
          self::save_import_state($state);
          $isImporting = false;
        }
      }
    } catch (\Exception $e) {
      // Silently continue if there's an error checking queue
    }

    return new WP_REST_Response([
      'isImporting' => $isImporting,
      'progress'    => $progress,
      'queue_depth' => $queue_depth,
      'connection_display' => 'Action Scheduler'
    ], 200);
  }

  /**************************************************************************
   * 4) stop_import (POST)
   *    Cancels any ongoing import. Clears scheduled jobs.
   **************************************************************************/
  /**
   * Clear leftover import progress after the user dismisses the import log,
   * so it stays dismissed across page loads until the next run finishes.
   * Refused while an import is running so live progress cannot be wiped.
   */
  public function clear_import_progress(WP_REST_Request $request)
  {
    $state = self::get_import_state();

    if (!empty($state['isImporting'])) {
      return new WP_REST_Response([
        'message' => 'An import is currently in progress.',
        'success' => false
      ], 200);
    }

    self::save_import_state(self::default_import_state());

    return new WP_REST_Response(['success' => true], 200);
  }

  public function stop_import(WP_REST_Request $request)
  {
    // Mark isImporting = false
    $state = self::get_import_state();

    if (empty($state['isImporting'])) {
      return new WP_REST_Response([
        'message' => 'No import in progress to stop.',
        'success' => false
      ], 200);
    }

    $state['isImporting'] = false;
    $state['progress']['finished'] = true;
    $state['progress']['error']    = 'Import stopped by user';
    $state['progress']['stopped']  = current_time('mysql');

    self::save_import_state($state);

    // Clear pending customer import actions from Action Scheduler
    try {
      if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('sws_run_customer_import_chunk', [], 'square_customers_import');
        as_unschedule_all_actions('sws_import_customers_chunk', [], 'square_customers_import');
      }
    } catch (\Exception $e) {
      // Continue even if deletion fails
    }

    return new WP_REST_Response([
      'message' => 'Import stopped',
      'success' => true
    ], 200);
  }

  /**************************************************************************
   * 5) reset_customer_state (POST)
   *    Resets both the fetching (isFetching) and importing (isImporting) states
   *    This is useful when the process gets stuck
   **************************************************************************/
  public function reset_customer_state(WP_REST_Request $request)
  {
    $settings = get_option('square-woo-sync_settings', []);

    // Reset fetching state (legacy)
    if (!isset($settings['customers'])) {
      $settings['customers'] = [];
    }
    $settings['customers']['isFetching'] = 0;

    // Drop any legacy import progress that may still live in the autoloaded
    // settings option (pre-migration) so it stops bloating every page load.
    unset($settings['customersImport']);

    update_option('square-woo-sync_settings', $settings);

    // Reset import state (dedicated non-autoloaded option)
    $state = self::default_import_state();
    $state['progress']['finished'] = true;
    $state['progress']['error'] = 'Reset by user';
    self::save_import_state($state);

    // Clear new fetch status
    $this->clear_fetch_status();

    // Clear pending customer fetch and import actions from Action Scheduler
    try {
      if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions('sws_run_customer_import_chunk', [], 'square_customers_import');
        as_unschedule_all_actions('sws_run_customer_fetch', [], 'square_customers_import');
        as_unschedule_all_actions('sws_import_customers_chunk', [], 'square_customers_import');
      }
    } catch (\Exception $e) {
      // Continue even if deletion fails
    }

    return new WP_REST_Response([
      'message' => 'Customer state reset successfully',
      'success' => true
    ], 200);
  }

  /**************************************************************************
   * 6) The worker function that processes each chunk of IDs.
   *    We'll define a static method or public method. You must 
   *    hook it to 'sws_import_customers_chunk' in your plugin or theme.
   **************************************************************************/
  public static function process_customers_chunk($chunk_ids, $import_data)
  {
    // This is called by Action Scheduler.
    // We'll update the progress, then call your existing logic
    // e.g. process_customers() for each ID or batch them. Up to you.

    $state = self::get_import_state();
    if (empty($state['isImporting'])) {
      // The import was probably stopped or not started
      return;
    }

    // We'll do each ID in a loop, calling the existing 'process_customers' logic item-by-item
    // Or we can pass the entire chunk to 'process_customers' if that is efficient.
    // For demonstration, let's do item-by-item:
    $controller = new self();

    foreach ($chunk_ids as $id) {
      // Call your existing process_customers method
      $result = $controller->process_customers([$id], $import_data);
      // $result = [ 'success' => [ 'Bob', 'Jane' ], 'failed' => [ maybe WP_Errors ] ]

      // Extract success names
      $successNames = $result['success'] ?? [];
      // Extract failures (could be WP_Error objects or strings)
      $failures = $result['failed'] ?? [];

      // For each success, add a log entry: "Synced user: X"
      foreach ($successNames as $name) {
        $state['progress']['results'][] = [
          'status'  => 'SUCCESS',
          'message' => "Synced user: $name"
        ];
      }

      // For each failure, add a log entry: "Failed to sync user: {error message}"
      foreach ($failures as $err) {
        $errorMessage = '';
        if (is_wp_error($err)) {
          $errorMessage = $err->get_error_message();
        } elseif (is_string($err)) {
          $errorMessage = $err;
        } else {
          $errorMessage = 'Unknown error.';
        }
        $state['progress']['results'][] = [
          'status'  => 'FAILED',
          'message' => "Failed to sync user: $errorMessage"
        ];
      }

      // Increment 'processed' count
      $state['progress']['processed'] = ($state['progress']['processed'] ?? 0) + 1;

      // Save after each ID
      self::save_import_state($state);
    }

    // If we have processed everything, mark finished.
    $processed = $state['progress']['processed'] ?? 0;
    $total     = $state['progress']['total']     ?? 0;
    if ($processed >= $total) {
      $state['isImporting'] = false;
      $state['progress']['finished']   = true;
      $state['progress']['finished_at'] = current_time('mysql');
      self::save_import_state($state);
    }
  }

  public function handle_process_customers(WP_REST_Request $request)
  {
    $ids = $request->get_json_params()['ids'];
    $import_data = $request->get_json_params()['importData'];

    if (empty($ids) || !is_array($ids)) {
      return new WP_Error('invalid_ids', 'Invalid or missing IDs parameter', ['status' => 400]);
    }


    return new WP_REST_Response(['success' => true, 'message' => esc_html__('Customers processed', 'squarewoosync'), 'data' => $this->process_customers($ids, $import_data)], 200);
  }

  /**
   * Our existing process_customers method (unchanged).
   * Called by the chunk worker for each item or chunk.
   */
  public function process_customers(array $ids, array $import_data, bool $run_match = true)
  {
    global $wpdb;

    if (empty($ids) || !is_array($ids)) {
      return new WP_Error('invalid_ids', 'Invalid or missing IDs parameter');
    }

    // Match WordPress users to Square customers. This scans the entire user
    // base, so it must run only ONCE per import (the caller passes false for
    // every chunk except the first), not once per chunk.
    if ($run_match) {
      $this->match_customers(new WP_REST_Request());
    }

    $table_name = $wpdb->prefix . 'square_woo_customers';
    $new_square_customers = [];
    $errors = [];

    // Import Square Customers logic
    if (!empty($import_data['squareToWoo'])) {
      foreach ($ids as $id) {
        $orig = $wpdb->get_row(
          $wpdb->prepare(
            "SELECT email, phone FROM {$table_name} WHERE id = %d",
            $id
          ),
          ARRAY_A
        );
        // Skip customers without any contact info (email or phone)
        if (! $orig || (empty($orig['email']) && empty($orig['phone']))) {
          continue;
        }

        // 2) Fetch just id + has_loyalty for *all* rows with matching email or phone
        $rows = [];
        if (!empty($orig['email'])) {
          $lower_email = strtolower($orig['email']);
          $rows = $wpdb->get_results(
            $wpdb->prepare(
              "SELECT id, has_loyalty
                     FROM {$table_name}
                    WHERE LOWER(email) = %s",
              $lower_email
            ),
            ARRAY_A
          );
        } elseif (!empty($orig['phone'])) {
          // For phone-only customers, match by phone
          $rows = $wpdb->get_results(
            $wpdb->prepare(
              "SELECT id, has_loyalty
                     FROM {$table_name}
                    WHERE phone = %s",
              $orig['phone']
            ),
            ARRAY_A
          );
        }

        // 3) If any row has_loyalty = 1, but it's *not* this $id, skip it
        $loyaltyId = null;
        foreach ($rows as $r) {
          if ((int) $r['has_loyalty'] === 1) {
            $loyaltyId = (int) $r['id'];
            break;
          }
        }
        if ($loyaltyId !== null && $loyaltyId !== (int) $id) {
          // a loyalty account exists elsewhere → skip this non-loyalty row
          continue;
        }

        // 4) Now load the *full* customer record (either the loyalty row itself,
        //    or if no loyalty exists, this first-seen row)
        $customer = $wpdb->get_row(
          $wpdb->prepare(
            "SELECT * FROM {$table_name} WHERE id = %d",
            $id
          ),
          ARRAY_A
        );
        if (! $customer) {
          continue;
        }

        if ($customer !== null && $customer['source'] === 'Square') {
          $result = $this->create_wordpress_user($customer, $import_data);
          if (is_wp_error($result)) {
            $errors[] = $result;
          } else {
            $new_square_customers[] = $result;
          }
        }
      }
    }

    // Return an array with success/failed for logging
    return [
      'success' => $new_square_customers,
      'failed'  => $errors,
    ];
  }

  private function create_wordpress_user(array $customer, array $import_data)
  {
    try {
      global $wpdb;

      $email = !empty($customer['email']) ? sanitize_email($customer['email']) : null;
      $phone = !empty($customer['phone']) ? sanitize_text_field($customer['phone']) : null;
      $name = sanitize_user(sanitize_text_field($customer['first_name'] ?? ''));
      $square_id = sanitize_text_field($customer['square_customer_id']);

      // Try to find existing user by email first, then by phone
      $existing_user = null;
      if (!empty($email) && email_exists($email)) {
        $existing_user = get_user_by('email', $email);
      }

      // If no email match, try phone matching
      if (!$existing_user && !empty($phone)) {
        $existing_user = $this->find_woo_user_by_phone($phone);
      }

      // If user exists, just link them and return
      if ($existing_user) {
        update_user_meta($existing_user->ID, 'square_customer_id', $square_id);
        if (!empty($phone)) {
          update_user_meta($existing_user->ID, 'billing_phone', $phone);
        }
        $wpdb->update(
          $wpdb->prefix . 'square_woo_customers',
          ['status' => 1, 'source' => 'Both'],
          ['square_customer_id' => $square_id]
        );
        return $existing_user->display_name . ' (matched by ' . (!empty($email) ? 'email' : 'phone') . ')';
      }

      // Cannot create WordPress user without email
      if (empty($email)) {
        return new WP_Error('no_email', 'Cannot create WordPress user without email (Square customer: ' . $square_id . ')');
      }

      $username = sanitize_user(strtolower(preg_replace('/[^a-zA-Z0-9._-]/', '', $name)));
      $original_name = $username;
      $suffix = 1;

      while (username_exists($username)) {
        $username = sanitize_user($original_name . '.' . $suffix);
        $suffix++;
      }

      $password = wp_generate_password();

      // Suppress notification emails unless the user explicitly opted in.
      // (This condition was previously inverted: choosing "send emails: Yes"
      // installed the suppression filters.)
      $send_emails = !empty($import_data['emails']);
      if (!$send_emails) {
        add_filter('wp_new_user_notification_email', '__return_false');
        add_filter('send_password_change_email', '__return_false');
      }

      $user_id = wp_insert_user([
        'user_login' => $username,
        'user_email' => $email,
        'user_pass'  => $password,
        'role'       => 'customer',
        'display_name' => $name,
        'first_name' => $customer['first_name'] ?? '',
        'last_name' => $customer['last_name'] ?? ''
      ]);

      if (!$send_emails) {
        remove_filter('wp_new_user_notification_email', '__return_false');
        remove_filter('send_password_change_email', '__return_false');
      }

      if (is_wp_error($user_id)) {
        return new WP_Error('creating_user', 'Unable to create user with email: ' . $email);
      }

      update_user_meta($user_id, 'square_customer_id', $square_id);

      $wpdb->update(
        $wpdb->prefix . 'square_woo_customers',
        ['status' => 1, 'source' => 'Both'],
        ['square_customer_id' => $square_id]
      );

      return $name;
    } catch (\Exception $e) {
      error_log('Error in create_wordpress_user: ' . $e->getMessage());
      return new WP_Error('rest_create_wordpress_user', esc_html($e->getMessage()));
    }
  }

  /**
   * Find a WooCommerce user by phone number.
   * Searches billing_phone user meta with format normalization.
   *
   * @param string $phone Phone number to search (expected in E.164 format from Square)
   * @return \WP_User|null The matched user or null if not found
   */
  private function find_woo_user_by_phone($phone)
  {
    if (empty($phone)) {
      return null;
    }

    global $wpdb;

    // Square sends phone in E.164 format (e.g., +15551234567)
    // Extract just digits for flexible matching
    $digits_only = preg_replace('/\D/', '', $phone);

    // Try exact E.164 match first
    $user_id = $wpdb->get_var($wpdb->prepare(
      "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'billing_phone' AND meta_value = %s LIMIT 1",
      $phone
    ));

    if ($user_id) {
      return get_user_by('ID', $user_id);
    }

    // Try matching with digits only (handles various formatting differences)
    $user_id = $wpdb->get_var($wpdb->prepare(
      "SELECT user_id FROM {$wpdb->usermeta}
       WHERE meta_key = 'billing_phone'
       AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(meta_value, '-', ''), ' ', ''), '(', ''), ')', ''), '+', '') = %s
       LIMIT 1",
      $digits_only
    ));

    if ($user_id) {
      return get_user_by('ID', $user_id);
    }

    // Try without country code (last 10 digits for US numbers)
    if (strlen($digits_only) > 10) {
      $last_ten = substr($digits_only, -10);
      $user_id = $wpdb->get_var($wpdb->prepare(
        "SELECT user_id FROM {$wpdb->usermeta}
         WHERE meta_key = 'billing_phone'
         AND REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(meta_value, '-', ''), ' ', ''), '(', ''), ')', ''), '+', '') LIKE %s
         LIMIT 1",
        '%' . $last_ten
      ));

      if ($user_id) {
        return get_user_by('ID', $user_id);
      }
    }

    return null;
  }


  public function match_customers(WP_REST_Request $request)
  {
    global $wpdb;

    try {
      $batch_size  = 100;
      $total_users = $wpdb->get_var("SELECT COUNT(ID) FROM {$wpdb->users}");

      if ($total_users === null) {
        throw new \Exception('Error retrieving the total number of WordPress users');
      }

      for ($offset = 0; $offset < $total_users; $offset += $batch_size) {
        $wp_users = new \WP_User_Query([
          'number' => $batch_size,
          'offset' => $offset,
        ]);

        $user_results = $wp_users->get_results();
        if ($user_results === null) {
          throw new \Exception('Error retrieving WordPress users');
        }

        $user_emails = array_map(function ($user) {
          return strtolower($user->user_email);
        }, $user_results);

        if (!empty($user_emails)) {
          $placeholders = implode(',', array_fill(0, count($user_emails), '%s'));
          $sql = "
            SELECT id, LOWER(email) AS email, square_customer_id, group_ids
              FROM {$wpdb->prefix}square_woo_customers
             WHERE source = 'Square'
               AND status != 1
               AND LOWER(email) IN ($placeholders)
          ORDER BY LOWER(email) ASC, has_loyalty DESC, id ASC
          ";

          $square_customers = $wpdb->get_results(
            $wpdb->prepare($sql, ...$user_emails),
            ARRAY_A
          );
          if ($square_customers === null) {
            throw new \Exception('Error retrieving Square customers from the database');
          }

          // Build map, loyalty-first wins
          $square_customers_map = [];
          foreach ($square_customers as $cust) {
            $email = $cust['email'];
            if (!isset($square_customers_map[$email])) {
              $square_customers_map[$email] = [
                'square_customer_id' => $cust['square_customer_id'],
                'group_ids'          => $cust['group_ids'],
              ];
            }
          }

          // Match each WP user
          foreach ($user_results as $user) {
            $lowercase_email = strtolower($user->user_email);
            if (!isset($square_customers_map[$lowercase_email])) {
              continue;
            }

            $square_customer_id = sanitize_text_field(
              $square_customers_map[$lowercase_email]['square_customer_id']
            );

            if (empty($square_customer_id) || $square_customer_id === 'n/a') {
              continue;
            }

            // Skip if already set
            $existing_meta = get_user_meta($user->ID, 'square_customer_id', true);
            if ($existing_meta === $square_customer_id) {
              continue;
            }

            // Update meta. Don't abort the whole match run if a single user
            // fails - log it and move on to the next user.
            $result = update_user_meta($user->ID, 'square_customer_id', $square_customer_id);
            if ($result === false) {
              error_log("Failed to add/update user meta for user ID {$user->ID} with square_customer_id {$square_customer_id}");
              continue;
            }

            // Ensure DB row status/source updated
            $wpdb->update(
              "{$wpdb->prefix}square_woo_customers",
              ['status' => 1, 'source' => 'Both'],
              ['email' => $lowercase_email]
            );

            // Remove any Woo-only duplicates
            $wpdb->query(
              $wpdb->prepare(
                "DELETE FROM {$wpdb->prefix}square_woo_customers WHERE email = %s AND source = 'Woo'",
                $lowercase_email
              )
            );
          }
        }
      }

      return new WP_REST_Response([
        'success' => true,
        'message' => esc_html__('Customers matched successfully', 'squarewoosync'),
      ], 200);
    } catch (\Exception $e) {
      error_log('Error in match_customers: ' . $e->getMessage());
      return new WP_Error(
        'rest_match_customers_error',
        esc_html($e->getMessage()),
        ['status' => 500]
      );
    }
  }



  public function get_customers(WP_REST_Request $request): WP_REST_Response
  {
    global $wpdb;
    try {
      $this->maybe_create_customers_table();


      $squareHelper = new SquareHelper();

      if ($squareHelper->get_active_token() !== null) {
        $force = $request->get_param('force') === 'true';
        $table_name = $wpdb->prefix . 'square_woo_customers';

        // Check fetch status first
        $fetch_status = $this->get_fetch_status();

        if ($force) {
          // Check if already fetching
          if (in_array($fetch_status['state'], ['queuing', 'processing'])) {
            $last_update = $fetch_status['last_update'] ?? 0;
            if (time() - $last_update < 1800) { // Less than 30 minutes
              return new WP_REST_Response([
                'success' => false,
                'message' => 'Fetch already in progress',
                'loading' => true,
                'data' => [],
                'fetch_status' => $fetch_status
              ], 409);
            }
            // It's stuck, clear it
            $this->clear_fetch_status();
          }

          // Update status to queuing
          $this->update_fetch_status([
            'state' => 'queuing',
            'progress' => 0,
            'total' => 0,
            'message' => 'Preparing to fetch customers...',
            'started_at' => time(),
          ]);

          $queued = as_enqueue_async_action(
            'sws_run_customer_fetch',
            [true],
            'square_customers_import'
          );

          if (!$queued) {
            $this->update_fetch_status([
              'state' => 'failed',
              'message' => 'Failed to queue fetch job'
            ]);
            throw new \Exception('Failed to queue customer fetch job');
          }

          // Update status to processing
          $this->update_fetch_status([
            'state' => 'processing',
            'message' => 'Fetch job queued, processing will begin shortly...',
          ]);

          return new WP_REST_Response([
            'success' => true,
            'message' => 'Fetching data, please wait...',
            'loading' => true,
            'data' => [],
            'fetch_status' => $this->get_fetch_status()
          ], 200);
        } else {
          // If currently fetching, return loading state
          if (in_array($fetch_status['state'], ['queuing', 'processing'])) {
            return new WP_REST_Response([
              'success' => true,
              'message' => 'Data is being fetched, please wait...',
              'loading' => true,
              'data' => [],
              'fetch_status' => $fetch_status
            ], 200);
          }

          $per_page = $request->get_param('page_size') ?? 10;

          // 1. Get total count of records (no LIMIT)
          $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");

          // 2. Query the first $per_page rows
          $results = $wpdb->get_results(
            $wpdb->prepare(
              "SELECT * FROM {$table_name} LIMIT %d",
              $per_page
            ),
            ARRAY_A
          );

          $filteredTotal = $total; // The total count from the database (assumes LIKE filtering is sufficient)
          $response = rest_ensure_response(['message' => 'Data has been fetched', 'loading' => false, 'data' => $results]);
          $response->header('X-WP-Total', $filteredTotal);
          $response->header('X-WP-TotalPages', ceil($filteredTotal / $per_page));


          return $response;
        }
      } else {
        error_log('Invalid Access Token');
        return new WP_REST_Response(['message' => 'Invalid Access Token', 'loading' => false], 500);
      }
    } catch (\Exception $e) {
      error_log('Error in get_customers: ' . $e->getMessage());
      return new WP_REST_Response(['message' => 'An error occurred: ' . $e->getMessage(), 'loading' => false, 'data' => []], 500);
    }
  }

  private function maybe_create_customers_table()
  {
    global $wpdb;

    // 1) Define the canonical schema, including phone column and nullable email
    $table_name = $wpdb->prefix . 'square_woo_customers';

    // Always use utf8mb4 - mismatched charset/collation (e.g. latin1 + utf8mb4_unicode_ci) causes CREATE TABLE to fail
    $charset = 'utf8mb4';
    $collate = 'utf8mb4_unicode_ci';

    $sql = "CREATE TABLE `{$table_name}` (
        id                   INT            NOT NULL AUTO_INCREMENT,
        first_name           VARCHAR(255)   DEFAULT '',
        last_name            VARCHAR(255)   DEFAULT '',
        email                VARCHAR(100)   DEFAULT NULL,
        phone                VARCHAR(20)    DEFAULT NULL,
        source               VARCHAR(50)    NOT NULL,
        group_ids            VARCHAR(100)   DEFAULT 'N/A',
        group_names          VARCHAR(255)   DEFAULT 'N/A',
        role                 VARCHAR(100)   DEFAULT 'N/A',
        status               BOOLEAN        DEFAULT 0,
        square_customer_id   VARCHAR(255),
        has_loyalty          TINYINT(1)     NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        UNIQUE KEY idx_square_customer_id (square_customer_id),
        KEY idx_email (email),
        KEY idx_phone (phone),
        KEY idx_source_status (source, status)
    ) DEFAULT CHARACTER SET {$charset} COLLATE {$collate};";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    // 2) Only if the table really exists, check for missing columns and schema updates
    $table_exists = $wpdb->get_var($wpdb->prepare(
      "SHOW TABLES LIKE %s",
      $table_name
    ));

    if ($table_exists === $table_name) {
      // Check for has_loyalty column
      $col = $wpdb->get_var($wpdb->prepare(
        "SHOW COLUMNS FROM `{$table_name}` LIKE %s",
        'has_loyalty'
      ));

      if (! $col) {
        $wpdb->query(
          "ALTER TABLE `{$table_name}`
                 ADD COLUMN `has_loyalty` TINYINT(1) NOT NULL DEFAULT 0"
        );
      }

      // Check for phone column
      $phone_col = $wpdb->get_var($wpdb->prepare(
        "SHOW COLUMNS FROM `{$table_name}` LIKE %s",
        'phone'
      ));

      if (! $phone_col) {
        $wpdb->query(
          "ALTER TABLE `{$table_name}`
                 ADD COLUMN `phone` VARCHAR(20) DEFAULT NULL AFTER `email`"
        );
      }

      // Make email nullable if it's currently NOT NULL
      $email_nullable = $wpdb->get_var($wpdb->prepare(
        "SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'email'",
        DB_NAME,
        $table_name
      ));

      if ($email_nullable === 'NO') {
        $wpdb->query("ALTER TABLE `{$table_name}` MODIFY COLUMN `email` VARCHAR(100) DEFAULT NULL");
      }

      // Add performance indexes if missing
      $this->add_performance_indexes($table_name);
    }
  }

  /**
   * Add performance indexes to the customers table.
   *
   * @param string $table_name The table name.
   */
  private function add_performance_indexes($table_name)
  {
    global $wpdb;

    // Get existing indexes
    $existing_indexes = $wpdb->get_results("SHOW INDEX FROM `{$table_name}`", ARRAY_A);
    $index_names = array_column($existing_indexes, 'Key_name');

    // Add UNIQUE index on square_customer_id (most critical)
    if (!in_array('idx_square_customer_id', $index_names)) {
      // First, clean up data to allow UNIQUE index:
      // 1. Convert empty strings to NULL (Woo-only customers don't have Square IDs)
      $wpdb->query("UPDATE `{$table_name}` SET square_customer_id = NULL WHERE square_customer_id = ''");

      // 2. Remove duplicate square_customer_id entries (keep the one with loyalty, or lowest ID)
      $wpdb->query("
        DELETE t1 FROM `{$table_name}` t1
        INNER JOIN `{$table_name}` t2
        WHERE t1.square_customer_id = t2.square_customer_id
          AND t1.square_customer_id IS NOT NULL
          AND (t1.has_loyalty < t2.has_loyalty OR (t1.has_loyalty = t2.has_loyalty AND t1.id > t2.id))
      ");

      // Now add the UNIQUE index
      $wpdb->query("ALTER TABLE `{$table_name}` ADD UNIQUE KEY idx_square_customer_id (square_customer_id)");
    }

    // Add index on email
    if (!in_array('idx_email', $index_names)) {
      $wpdb->query("ALTER TABLE `{$table_name}` ADD KEY idx_email (email)");
    }

    // Add index on phone
    if (!in_array('idx_phone', $index_names)) {
      $wpdb->query("ALTER TABLE `{$table_name}` ADD KEY idx_phone (phone)");
    }

    // Add composite index on source + status
    if (!in_array('idx_source_status', $index_names)) {
      $wpdb->query("ALTER TABLE `{$table_name}` ADD KEY idx_source_status (source, status)");
    }
  }

  /**
   * Batch upsert customers using INSERT ... ON DUPLICATE KEY UPDATE.
   * This is much faster than individual INSERT/UPDATE queries.
   *
   * @param array $customers Array of customer data arrays.
   */
  private function batch_upsert_customers(array $customers)
  {
    global $wpdb;

    if (empty($customers)) {
      return;
    }

    $table_name = $wpdb->prefix . 'square_woo_customers';
    $columns = ['first_name', 'last_name', 'email', 'phone', 'source', 'group_ids', 'group_names', 'role', 'status', 'square_customer_id', 'has_loyalty'];

    // Build the VALUES part
    $values = [];
    $placeholders = [];

    foreach ($customers as $customer) {
      $row_placeholders = [];
      foreach ($columns as $col) {
        $value = $customer[$col] ?? null;
        if ($value === null) {
          $row_placeholders[] = 'NULL';
        } elseif (is_numeric($value) && !is_string($value)) {
          $row_placeholders[] = '%d';
          $values[] = $value;
        } else {
          $row_placeholders[] = '%s';
          $values[] = $value;
        }
      }
      $placeholders[] = '(' . implode(', ', $row_placeholders) . ')';
    }

    // Build the ON DUPLICATE KEY UPDATE part (update all columns except square_customer_id)
    $update_parts = [];
    foreach ($columns as $col) {
      if ($col !== 'square_customer_id') {
        $update_parts[] = "`$col` = VALUES(`$col`)";
      }
    }

    $columns_sql = '`' . implode('`, `', $columns) . '`';
    $placeholders_sql = implode(', ', $placeholders);
    $update_sql = implode(', ', $update_parts);

    $sql = "INSERT INTO `{$table_name}` ({$columns_sql}) VALUES {$placeholders_sql}
            ON DUPLICATE KEY UPDATE {$update_sql}";

    // Only prepare if there are placeholders
    if (!empty($values)) {
      $wpdb->query($wpdb->prepare($sql, $values));
    } else {
      $wpdb->query($sql);
    }
  }


  public function fetch_and_store_square_customers(): void
  {
    global $wpdb;
    $squareHelper = new SquareHelper();
    $cursor = null;

    $settings = get_option('square-woo-sync_settings', []);

    // Debug: Log current filter settings
    if (class_exists('\Pixeldev\SquareWooSync\Logger\DebugLogger')) {
      \Pixeldev\SquareWooSync\Logger\DebugLogger::log('CUSTOMER_FETCH', 'Starting customer fetch', [
        'group_filter' => $settings['customers']['filters']['group'] ?? 'not set',
        'segment_filter' => $settings['customers']['filters']['segment'] ?? 'not set'
      ], 'info');
    }

    try {
      $groups = $squareHelper->square_api_request('/customers/groups');
      $groups = $groups['data']['groups'] ?? [];

      $groupIdToNameMap = [];
      foreach ($groups as $group) {
        $groupIdToNameMap[$group['id']] = $group['name'];
      }

      do {
        $filter = [];

        if (!empty($settings['customers']['filters']['group']) && $settings['customers']['filters']['group'] !== "0") {
          $filter['group_ids'] = ['any' => [$settings['customers']['filters']['group']]];
        }

        if (!empty($settings['customers']['filters']['segment']) && $settings['customers']['filters']['segment'] !== "0") {
          $filter['segment_ids'] = ['any' => [$settings['customers']['filters']['segment']]];
        }

        $body = [
          'limit' => 100  // Maximum allowed by Square API
        ];

        if (!empty($filter)) {
          $body['query'] = [
            'filter' => $filter
          ];
        }

        if ($cursor) {
          $body['cursor'] = $cursor;
        }


        $url = '/customers/search';

        $response = $squareHelper->square_api_request($url, 'POST', $body);

        if (!$response['success']) {
          throw new \Exception('Failed to fetch customers from Square');
        }

        $skipped_no_contact = 0;
        $processed = 0;
        $batch_data = [];

        if (isset($response['data']['customers']) && is_array($response['data']['customers'])) {
          foreach ($response['data']['customers'] as $customer) {
            $customer_email = $customer['email_address'] ?? null;
            $customer_phone = $customer['phone_number'] ?? null;

            // Skip customers without both email and phone - no way to match them
            if (empty($customer_email) && empty($customer_phone)) {
              $skipped_no_contact++;
              continue;
            }
            $processed++;

            $has_loyalty = false;

            $group_ids = isset($customer['group_ids']) ? implode(', ', $customer['group_ids']) : '';
            $group_names = array_map(function ($id) use ($groupIdToNameMap) {
              return $groupIdToNameMap[$id] ?? '';
            }, explode(', ', $group_ids));

            $batch_data[] = [
              'first_name' => sanitize_text_field(($customer['given_name'] ?? '')),
              'last_name' => sanitize_text_field(($customer['family_name'] ?? '')),
              'email' => !empty($customer_email) ? sanitize_email($customer_email) : null,
              'phone' => !empty($customer_phone) ? sanitize_text_field($customer_phone) : null,
              'source' => 'Square',
              'group_ids' => sanitize_text_field($group_ids),
              'group_names' => sanitize_text_field(implode(', ', $group_names)),
              'role' => '',
              'status' => 0,
              'square_customer_id' => sanitize_text_field($customer['id']),
              'has_loyalty' => $has_loyalty ? '1' : '0'
            ];
          }

          // Batch upsert for better performance
          if (!empty($batch_data)) {
            $this->batch_upsert_customers($batch_data);
          }
        }

        error_log("Batch complete - Processed: $processed, Skipped (no email or phone): $skipped_no_contact");

        $cursor = $response['data']['cursor'] ?? null;
        error_log('Next cursor: ' . ($cursor ? 'EXISTS' : 'NULL - ending loop'));
      } while ($cursor);
    } catch (\Exception $e) {
      error_log('Error in fetch_and_store_square_customers: ' . $e->getMessage());
    }
  }


  public function process_wp_users(): void
  {
    global $wpdb;

    try {
      $squareHelper = new SquareHelper();
      $groups = $squareHelper->square_api_request('/customers/groups');
      $groups = $groups['data']['groups'] ?? [];

      $groupIdToNameMap = [];
      foreach ($groups as $group) {
        $groupIdToNameMap[$group['id']] = $group['name'];
      }

      $wp_users = new \WP_User_Query([
        'number' => -1
      ]);

      $user_results = $wp_users->get_results();

      if (!empty($user_results)) {
        foreach ($user_results as $user) {
          $square_customer_id = get_user_meta($user->ID, 'square_customer_id', true);
          $square_customer = null;

          $billing_first_name = get_user_meta($user->ID, 'billing_first_name', true);
          $billing_last_name = get_user_meta($user->ID, 'billing_last_name', true);

          $first_name = sanitize_text_field($user->first_name ?: $billing_first_name);
          $last_name = sanitize_text_field($user->last_name ?: $billing_last_name);

          if ($square_customer_id) {
            $square_customer = $wpdb->get_row($wpdb->prepare("
                        SELECT * FROM {$wpdb->prefix}square_woo_customers
                        WHERE square_customer_id = %s
                    ", $square_customer_id), ARRAY_A);
          }

          if ($square_customer) {
            $group_ids = explode(', ', $square_customer['group_ids']);
            $group_names = array_map(function ($id) use ($groupIdToNameMap) {
              return $groupIdToNameMap[$id] ?? '';
            }, $group_ids);

            $customer_data = [
              'first_name' => $first_name ?: '',
              'last_name' => $last_name ?: '',
              'email' => sanitize_email($user->user_email ?: ''),
              'source' => 'Both',
              'group_ids' => sanitize_text_field($square_customer['group_ids']),
              'group_names' => sanitize_text_field(implode(', ', $group_names)),
              'role' => sanitize_text_field(implode(', ', $user->roles)),
              'status' => 1,
              'square_customer_id' => $square_customer_id
            ];

            $wpdb->update(
              $wpdb->prefix . 'square_woo_customers',
              $customer_data,
              ['id' => $square_customer['id']]
            );
          } else {
            // Dedupe guard: never insert a second unlinked row for the same
            // email. Duplicate 'Woo' rows caused the same user to be exported
            // to Square multiple times in a single run.
            $user_email = sanitize_email($user->user_email ?: '');
            if (!empty($user_email)) {
              $already_staged = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}square_woo_customers WHERE email = %s AND source IN ('Woo', 'Both')",
                $user_email
              ));
              if ($already_staged > 0) {
                continue;
              }
            }

            $group_ids = '';
            $group_names = '';

            $user_group_ids = get_user_meta($user->ID, 'square_group_ids', true);
            if (!empty($user_group_ids)) {
              $group_ids = sanitize_text_field($user_group_ids);
              $group_names_array = array_map(function ($id) use ($groupIdToNameMap) {
                return $groupIdToNameMap[$id] ?? '';
              }, explode(', ', $group_ids));
              $group_names = sanitize_text_field(implode(', ', $group_names_array));
            }

            $customer_data = [
              'first_name' => $first_name ?: '',
              'last_name' => $last_name ?: '',
              'email' => sanitize_email($user->user_email ?: ''),
              'source' => 'Woo',
              'group_ids' => $group_ids,
              'group_names' => $group_names,
              'role' => sanitize_text_field(implode(', ', $user->roles)),
              'status' => 0,
              'square_customer_id' => !empty($square_customer_id) ? sanitize_text_field($square_customer_id) : null
            ];

            $wpdb->insert(
              $wpdb->prefix . 'square_woo_customers',
              $customer_data
            );
          }
        }
      }
    } catch (\Exception $e) {
      error_log('Error in process_wp_users: ' . $e->getMessage());
    }
  }


  /**
   * Retrieves Square Customer Groups and Segments with transient caching and optional force refresh.
   *
   * @param WP_REST_Request $request
   * @return WP_REST_Response|WP_Error
   */
  public function get_groups_segments(WP_REST_Request $request)
  {
    $cache_key = 'sws_square_groups_segments';
    $force_refresh = $request->get_param('force');

    if (!$force_refresh && ($cached = get_transient($cache_key)) !== false) {
      return new WP_REST_Response($cached, 200);
    }

    try {
      $squareHelper = new SquareHelper();

      if ($squareHelper->get_active_token() === null) {
        return new WP_REST_Response('invalid access token', 401);
      }

      $groups = $squareHelper->square_api_request('/customers/groups');
      $segments = $squareHelper->square_api_request('/customers/segments');

      $groups = $groups['data']['groups'] ?? [];
      $segments = $segments['data']['segments'] ?? [];

      $response_data = [
        'groups' => $groups,
        'segments' => $segments,
        'cached' => false,
      ];

      set_transient($cache_key, $response_data, 600); // Cache for 10 minutes

      return new WP_REST_Response($response_data, 200);
    } catch (\Exception $e) {
      error_log('Error retrieving Square Customer Groups or Segments: ' . $e->getMessage());
      return new WP_Error('rest_square_error', esc_html($e->getMessage()), ['status' => 500]);
    }
  }


  public function get_groups(WP_REST_Request $request): WP_REST_Response
  {

    try {
      $squareHelper = new SquareHelper();

      if ($squareHelper->get_active_token() !== null) {
        $groups = $squareHelper->square_api_request('/customers/groups');
        $groups = $groups['data']['groups'] ?? [];

        global $wp_roles;
        if (!isset($wp_roles)) {
          $wp_roles = new \WP_Roles();
        }
        $roles = $wp_roles->get_names();

        $response_data = [
          'square_groups' => $groups,
          'wp_user_roles' => $roles,
        ];

        return new WP_REST_Response($response_data, 200);
      } else {
        return new WP_REST_Response('invalid access token', 401);
      }
    } catch (\Exception $e) {
      error_log('Error retrieving Square Customer Groups or WordPress User Roles: ' . $e->getMessage());
      return new WP_REST_Response(esc_html($e->getMessage()), 500);
    }
  }


  /**
   * Fetches saved customer data from the database (limited to 10).
   *
   * @return WP_REST_Response|WP_Error
   */
  public function get_saved_customers(WP_REST_Request $request)
  {
    // Check if fetch is in progress using new status system
    $fetch_status = $this->get_fetch_status();

    if (in_array($fetch_status['state'], ['queuing', 'processing'])) {
      return new WP_REST_Response([
        'message' => $fetch_status['message'] ?? 'Customers loading',
        'finished' => false,
        'fetch_status' => $fetch_status
      ], 200);
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'square_woo_customers';

    // We'll define per_page = 10 for this "first 10" scenario.
    $per_page = $request->get_param('page_size') ?? 10;

    // 1. Get total count of records (no LIMIT)
    $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");

    // 2. Query the first $per_page rows
    $results = $wpdb->get_results(
      $wpdb->prepare(
        "SELECT * FROM {$table_name} LIMIT %d",
        $per_page
      ),
      ARRAY_A
    );

    // 4. Prepare REST response
    $response = rest_ensure_response(['customers' => $results, 'finished' => true]);

    // 5. Calculate total pages (in this fixed scenario, there's only one page shown in the response, 
    //    but let's still provide the headers for consistency)
    $total_pages = ceil($total / $per_page);

    $response->header('X-WP-Total', $total);
    $response->header('X-WP-TotalPages', $total_pages);

    return $response;
  }

  /**
   * Search customers with optional filters, pagination, and sorting.
   * 
   * GET Parameters:
   *  - search    (string) : free-text search, matches first_name, last_name, email, group_ids, group_names (case-insensitive)
   *  - page      (int)    : 1-based page index (default 1)
   *  - per_page  (int)    : items per page (default 20, max 100)
   *  - orderby   (string) : sorting field (allowed: id, first_name, last_name, email, role, status)
   *  - order     (string) : "asc" or "desc" (default asc)
   *  - source    (string) : "Square", "Woo", or "Both" - filter by customer source
   *  - status    (string) : "true"/"1" or "false"/"0" - filter by status column
   *  - role      (string) : filter by role
   *  - group     (string) : filter by group, matches group_ids
   */
  public function search_customers(WP_REST_Request $request)
  {
    global $wpdb;
    $table_name = $wpdb->prefix . 'square_woo_customers';

    try {
      // 1) Gather and sanitize input
      $search   = trim($request->get_param('search'));
      $page     = max(1, (int) $request->get_param('page', 1));
      $per_page = max(1, min(100, (int) $request->get_param('per_page', 20)));
      $offset   = ($page - 1) * $per_page;

      // Sorting
      $sortBy = sanitize_text_field($request->get_param('orderby'));
      $sortOrder = strtoupper(sanitize_text_field($request->get_param('order')));
      $sortOrder = ($sortOrder === 'DESC') ? 'DESC' : 'ASC';

      // Additional filters
      $sourceParam = trim($request->get_param('source'));
      $statusParam = trim($request->get_param('status'));
      $roleParam   = trim($request->get_param('role'));
      $groupParam  = trim($request->get_param('group'));
      $loyaltyParam  = trim($request->get_param('has_loyalty'));

      // 2) Allowed sort fields (column => real DB column)
      $allowedSort = [
        'id'         => 'id',
        'first_name' => 'first_name',
        'last_name'  => 'last_name',
        'email'      => 'email',
        'role'       => 'role',
        'status'     => 'status', // boolean
        'source'     => 'source'
      ];

      // Build ORDER BY clause
      $orderByClause = '';
      if ($sortBy && array_key_exists($sortBy, $allowedSort)) {
        $orderByClause = "ORDER BY {$allowedSort[$sortBy]} {$sortOrder}";
      }

      // 3) Build WHERE clauses
      $clauses = [];
      $where_params = [];

      // search: match first_name, last_name, email, group_ids, group_names
      if ($search !== '') {
        $search_like = '%' . $wpdb->esc_like(strtolower($search)) . '%';
        $clauses[] = "(
                LOWER(first_name) LIKE %s OR 
                LOWER(last_name)  LIKE %s OR
                LOWER(email)      LIKE %s OR
                LOWER(group_ids)  LIKE %s OR
                LOWER(group_names) LIKE %s
            )";
        array_push($where_params, $search_like, $search_like, $search_like, $search_like, $search_like);
      }

      // Filter by source, e.g. 'Square', 'Woo', 'Both'
      if ($sourceParam !== '') {
        $clauses[] = "LOWER(source) = %s";
        $where_params[] = strtolower($sourceParam);
      }

      // Filter by role
      if ($roleParam !== '') {
        // If you want exact match: "role = %s"
        // Or partial match if a user can have multiple roles stored in that column
        $clauses[] = "LOWER(role) LIKE %s";
        $where_params[] = '%' . $wpdb->esc_like(strtolower($roleParam)) . '%';
      }

      // Filter by status (boolean 0/1)
      if ($statusParam !== '') {
        // "true"/"1" => status=1, "false"/"0" => status=0
        if (in_array(strtolower($statusParam), ['1', 'true'], true)) {
          $clauses[] = "status = 1";
        } else if (in_array(strtolower($statusParam), ['0', 'false'], true)) {
          $clauses[] = "status = 0";
        }
      }

      // Filter by group in group_ids
      if ($groupParam !== '') {
        // A simple approach is searching the groupParam as a substring in group_ids
        // e.g. "FIND_IN_SET" if group_ids are comma-separated IDs:
        // $clauses[] = "FIND_IN_SET(%s, group_ids) <> 0";
        // $where_params[] = $groupParam;

        // Or partial match (in case group_ids is a string)
        $clauses[] = "LOWER(group_ids) LIKE %s";
        $where_params[] = '%' . $wpdb->esc_like(strtolower($groupParam)) . '%';
      }

      if ($loyaltyParam !== '') {
        $clauses[] = in_array(strtolower($loyaltyParam), ['1', 'true', 'yes'], true)
          ? 'has_loyalty = 1'
          : 'has_loyalty = 0';
      }

      // Combine where
      $where_sql = '';
      if (!empty($clauses)) {
        $where_sql = 'WHERE ' . implode(' AND ', $clauses);
      }

      // 4) Count total
      $count_sql = "SELECT COUNT(*) FROM {$table_name} {$where_sql}";
      $total = (int) $wpdb->get_var($wpdb->prepare($count_sql, $where_params));

      // 5) Fetch the data
      $data_sql = "SELECT * FROM {$table_name} {$where_sql} {$orderByClause} LIMIT %d OFFSET %d";
      $all_params = array_merge($where_params, [$per_page, $offset]);
      $results = $wpdb->get_results($wpdb->prepare($data_sql, $all_params), ARRAY_A);

      // 6) Return paginated response
      $response = rest_ensure_response($results);
      $response->header('X-WP-Total', $total);
      $response->header('X-WP-TotalPages', ceil($total / $per_page));
      return $response;
    } catch (\Exception $e) {
      return new WP_Error(
        'search_customers_error',
        'An error occurred while searching customers: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Get fetch status from options
   *
   * @return array Status information
   */
  private function get_fetch_status()
  {
    $default = [
      'state' => 'idle', // idle, queuing, processing, completed, failed
      'progress' => 0,
      'total' => 0,
      'message' => '',
      'started_at' => null,
      'completed_at' => null,
      'last_update' => null,
      'error' => null,
    ];

    return get_option('sws_customer_fetch_status', $default);
  }

  /**
   * Update fetch status
   *
   * @param array $updates Status updates to merge
   */
  private function update_fetch_status($updates)
  {
    $status = $this->get_fetch_status();
    $status = array_merge($status, $updates);
    $status['last_update'] = time();

    // Set completed_at if state is completed or failed
    if (in_array($status['state'], ['completed', 'failed']) && !isset($updates['completed_at'])) {
      $status['completed_at'] = time();
    }

    update_option('sws_customer_fetch_status', $status);
  }

  /**
   * Clear fetch status
   */
  private function clear_fetch_status()
  {
    delete_option('sws_customer_fetch_status');
  }

  /**
   * Get fetch status endpoint
   */
  public function get_fetch_status_endpoint(WP_REST_Request $request)
  {
    $status = $this->get_fetch_status();

    // Auto-clear if stuck for more than 30 minutes
    if (in_array($status['state'], ['queuing', 'processing'])) {
      $last_update = $status['last_update'] ?? 0;
      if (time() - $last_update > 1800) {
        $this->clear_fetch_status();
        $status = $this->get_fetch_status();
      }
    }

    return new WP_REST_Response([
      'success' => true,
      'status' => $status,
    ], 200);
  }

}
