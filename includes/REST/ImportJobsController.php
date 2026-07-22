<?php

namespace Pixeldev\SquareWooSync\REST;

use Pixeldev\SquareWooSync\Abstracts\RESTController;
use Pixeldev\SquareWooSync\Logger\DebugLogger;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if (!defined('ABSPATH')) {
  exit; // Exit if accessed directly
}

/**
 * Import Jobs Controller - Action Scheduler backed queue management
 *
 * @since 7.0.0
 */
class ImportJobsController extends RESTController
{
  /**
   * Endpoint namespace.
   */
  protected $namespace = 'sws/v1';

  /**
   * Route base.
   */
  protected $base = 'import-jobs';

  /**
   * Action Scheduler hooks owned by this plugin, mapped to the job class
   * each one runs (used for display in the queue UI).
   */
  private const JOB_HOOKS = [
    'sws_run_product_import_chunk'  => 'Pixeldev\\SquareWooSync\\Jobs\\ProductImportJob',
    'sws_run_customer_import_chunk' => 'Pixeldev\\SquareWooSync\\Jobs\\CustomerImportJob',
    'sws_run_customer_fetch'        => 'Pixeldev\\SquareWooSync\\Jobs\\CustomerFetchJob',
    'sws_run_product_export_chunk'  => 'Pixeldev\\SquareWooSync\\Jobs\\ProductExportJob',
    'sws_run_order_sync'            => 'Pixeldev\\SquareWooSync\\Jobs\\OrderSyncJob',
    'sws_run_order_status_update'   => 'Pixeldev\\SquareWooSync\\Jobs\\OrderStatusUpdateJob',
    'sws_run_inventory_after_sale'  => 'Pixeldev\\SquareWooSync\\Jobs\\InventorySyncAfterSaleJob',
    'sws_run_inventory_sync'        => 'Pixeldev\\SquareWooSync\\REST\\InventorySyncController',
    'sws_bulk_match_products_batch' => 'Pixeldev\\SquareWooSync\\Admin\\Helpers\\BulkMatchProductsJob',
  ];

  /**
   * Hook => Action Scheduler group.
   */
  private const HOOK_GROUPS = [
    'sws_run_product_import_chunk'  => 'square_imports',
    'sws_run_customer_import_chunk' => 'square_customers_import',
    'sws_run_customer_fetch'        => 'square_customers_import',
    'sws_run_product_export_chunk'  => 'square_exports',
    'sws_run_order_sync'            => 'sws_orders',
    'sws_run_order_status_update'   => 'sws_orders',
    'sws_run_inventory_after_sale'  => 'sws_orders',
    'sws_run_inventory_sync'        => 'square_imports',
    'sws_bulk_match_products_batch' => 'squarewoosync_bulk_match',
  ];

  /**
   * Action Scheduler groups owned by this plugin.
   */
  private const JOB_GROUPS = [
    'square_imports',
    'square_customers_import',
    'square_exports',
    'sws_orders',
    'squarewoosync_bulk_match',
  ];

  /**
   * Hooks used by import flows (targeted by clear-stale).
   */
  private const IMPORT_HOOKS = [
    'sws_run_product_import_chunk',
    'sws_run_customer_import_chunk',
    'sws_run_customer_fetch',
  ];

  /**
   * Constructor
   */
  public function __construct() {
    DebugLogger::init();
  }

  /**
   * Register simplified routes for import jobs
   */
  public function register_routes()
  {
    // Get current import progress
    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/progress',
      [
        [
          'methods' => WP_REST_Server::READABLE,
          'callback' => [$this, 'get_import_progress'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    // Clear import queue
    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/clear-queue',
      [
        [
          'methods' => WP_REST_Server::CREATABLE,
          'callback' => [$this, 'clear_queue'],
          'permission_callback' => [$this, 'check_permission'],
        ]
      ]
    );

    // Manually trigger queue processing
    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/process-manually',
      [
        [
          'methods' => WP_REST_Server::CREATABLE,
          'callback' => [$this, 'process_queue_manually'],
          'permission_callback' => [$this, 'check_permission'],
        ]
      ]
    );

    // Get queue connection info
    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/connection-info',
      [
        [
          'methods' => WP_REST_Server::READABLE,
          'callback' => [$this, 'get_connection_info'],
          'permission_callback' => [$this, 'check_permission'],
        ]
      ]
    );

    // List all queue jobs with pagination
    register_rest_route(
      $this->namespace,
      '/queue-jobs',
      [
        [
          'methods' => WP_REST_Server::READABLE,
          'callback' => [$this, 'get_queue_jobs'],
          'permission_callback' => [$this, 'check_permission'],
          'args' => [
            'page' => [
              'default' => 1,
              'sanitize_callback' => 'absint',
            ],
            'per_page' => [
              'default' => 20,
              'sanitize_callback' => 'absint',
            ],
            'status' => [
              'default' => '',
              'sanitize_callback' => 'sanitize_text_field',
            ],
          ],
        ],
      ]
    );

    // Process a specific job
    register_rest_route(
      $this->namespace,
      '/queue-jobs/(?P<id>\d+)/process',
      [
        [
          'methods' => WP_REST_Server::CREATABLE,
          'callback' => [$this, 'process_single_job'],
          'permission_callback' => [$this, 'check_permission'],
          'args' => [
            'id' => [
              'required' => true,
              'validate_callback' => function($param) {
                return is_numeric($param);
              },
            ],
          ],
        ],
      ]
    );

    // Delete a specific job
    register_rest_route(
      $this->namespace,
      '/queue-jobs/(?P<id>\d+)',
      [
        [
          'methods' => WP_REST_Server::DELETABLE,
          'callback' => [$this, 'delete_job'],
          'permission_callback' => [$this, 'check_permission'],
          'args' => [
            'id' => [
              'required' => true,
              'validate_callback' => function($param) {
                return is_numeric($param);
              },
            ],
          ],
        ],
      ]
    );

    // Process all pending jobs
    register_rest_route(
      $this->namespace,
      '/queue-jobs/process-all',
      [
        [
          'methods' => WP_REST_Server::CREATABLE,
          'callback' => [$this, 'process_all_jobs'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    // Clear failed jobs
    register_rest_route(
      $this->namespace,
      '/queue-jobs/clear-failed',
      [
        [
          'methods' => WP_REST_Server::CREATABLE,
          'callback' => [$this, 'clear_failed_jobs'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    // Clear stale import jobs
    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/clear-stale',
      [
        [
          'methods' => WP_REST_Server::CREATABLE,
          'callback' => [$this, 'clear_stale_jobs'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    // Clean up jobs stuck in a processing state
    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/cleanup-stuck',
      [
        [
          'methods' => WP_REST_Server::CREATABLE,
          'callback' => [$this, 'cleanup_stuck_jobs'],
          'permission_callback' => [$this, 'check_permission'],
          'args' => [
            'timeout_minutes' => [
              'default' => 30,
              'sanitize_callback' => 'absint',
              'description' => 'Jobs older than this many minutes will be cleaned',
            ],
            'force' => [
              'default' => false,
              'sanitize_callback' => 'rest_sanitize_boolean',
              'description' => 'Force cleanup of all processing jobs including corrupted entries',
            ],
          ],
        ],
      ]
    );

    // Get queue health status
    register_rest_route(
      $this->namespace,
      '/' . $this->base . '/queue-health',
      [
        [
          'methods' => WP_REST_Server::READABLE,
          'callback' => [$this, 'get_queue_health'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );

    // Clear all pending and processing jobs
    register_rest_route(
      $this->namespace,
      '/queue-jobs/clear-all',
      [
        [
          'methods' => WP_REST_Server::CREATABLE,
          'callback' => [$this, 'clear_all_jobs'],
          'permission_callback' => [$this, 'check_permission'],
        ],
      ]
    );
  }

  /**
   * Permission check
   */
  public function check_permission($request)
  {
    return current_user_can('manage_woocommerce');
  }

  /**
   * Whether the Action Scheduler tables are available.
   */
  private function tables_exist(): bool
  {
    global $wpdb;
    $table = $wpdb->prefix . 'actionscheduler_actions';
    return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
  }

  /**
   * SQL fragment matching actions owned by this plugin (by hook or group).
   * Assumes `a` aliases actionscheduler_actions and `g` actionscheduler_groups.
   */
  private function scope_where(): string
  {
    global $wpdb;

    $hooks = implode(',', array_map(function ($hook) use ($wpdb) {
      return $wpdb->prepare('%s', $hook);
    }, array_keys(self::JOB_HOOKS)));

    $groups = implode(',', array_map(function ($group) use ($wpdb) {
      return $wpdb->prepare('%s', $group);
    }, self::JOB_GROUPS));

    return "(a.hook IN ({$hooks}) OR g.slug IN ({$groups}))";
  }

  /**
   * FROM/JOIN fragment shared by the queue queries.
   */
  private function scope_from(): string
  {
    global $wpdb;
    return "{$wpdb->prefix}actionscheduler_actions a
            LEFT JOIN {$wpdb->prefix}actionscheduler_groups g ON a.group_id = g.group_id";
  }

  /**
   * Map an Action Scheduler status to the status names used by the UI.
   */
  private function map_status(string $status, bool $is_future = false): string
  {
    switch ($status) {
      case 'pending':
        return $is_future ? 'scheduled' : 'pending';
      case 'in-progress':
        return 'processing';
      case 'failed':
        return 'failed';
      case 'complete':
        return 'completed';
      default:
        return $status;
    }
  }

  /**
   * Queue stats for the actions owned by this plugin.
   *
   * @return array{pending:int, reserved:int, delayed:int, failed:int, completed:int, total:int}
   */
  private function get_status_counts(): array
  {
    global $wpdb;

    $counts = [
      'pending'   => 0,
      'reserved'  => 0,
      'delayed'   => 0,
      'failed'    => 0,
      'completed' => 0,
      'total'     => 0,
    ];

    if (!$this->tables_exist()) {
      return $counts;
    }

    $where = $this->scope_where();
    $from  = $this->scope_from();

    $rows = $wpdb->get_results(
      "SELECT a.status,
              SUM(CASE WHEN a.status = 'pending' AND a.scheduled_date_gmt > UTC_TIMESTAMP() THEN 1 ELSE 0 END) AS future,
              COUNT(*) AS cnt
       FROM {$from}
       WHERE {$where}
       GROUP BY a.status",
      ARRAY_A
    );

    foreach ((array) $rows as $row) {
      $cnt = (int) $row['cnt'];
      switch ($row['status']) {
        case 'pending':
          $future = (int) $row['future'];
          $counts['delayed'] = $future;
          $counts['pending'] = max(0, $cnt - $future);
          break;
        case 'in-progress':
          $counts['reserved'] = $cnt;
          break;
        case 'failed':
          $counts['failed'] = $cnt;
          break;
        case 'complete':
          $counts['completed'] = $cnt;
          break;
      }
    }

    $counts['total'] = $counts['pending'] + $counts['reserved'] + $counts['delayed'] + $counts['failed'];

    return $counts;
  }

  /**
   * Build a display payload from an action's hook + args.
   *
   * @param string $hook
   * @param string|null $args_json JSON-encoded args (extended_args preferred).
   * @return array
   */
  private function build_payload(string $hook, $args_json): array
  {
    $args = is_string($args_json) ? json_decode($args_json, true) : null;
    if (!is_array($args)) {
      $args = [];
    }

    if ($hook === 'sws_run_product_import_chunk') {
      $productItems = isset($args[0]) && is_array($args[0]) ? $args[0] : [];

      $payload = [
        'type' => 'product_import',
        'product_count' => count($productItems),
        'chunk_index' => isset($args[2]) ? (int) $args[2] : 0,
        'total_chunks' => isset($args[3]) ? (int) $args[3] : 1,
        'data_to_import' => isset($args[1]) && is_array($args[1]) ? $args[1] : [],
      ];

      // Add first few product IDs for reference
      $sample_ids = [];
      foreach (array_slice($productItems, 0, 3) as $item) {
        if (isset($item['parent_id'])) {
          $sample_ids[] = $item['parent_id'];
        }
      }
      if (!empty($sample_ids)) {
        $payload['sample_product_ids'] = $sample_ids;
      }

      return $payload;
    }

    $payload = [
      'type'  => 'unknown',
      'class' => self::JOB_HOOKS[$hook] ?? $hook,
      'hook'  => $hook,
    ];

    if (!empty($args)) {
      $encoded = wp_json_encode($args);
      $payload['args'] = (is_string($encoded) && strlen($encoded) > 2000)
        ? 'Args too large to display'
        : $args;
    }

    return $payload;
  }

  /**
   * Get current import progress
   */
  public function get_import_progress($request)
  {
    try {
      // Get progress from option
      $progress = get_option('sws_order_import_progress', []);

      // Calculate remaining items from progress data
      $total_queued = $progress['total_queued'] ?? 0;
      $processed = $progress['processed'] ?? 0;
      $queue_depth = max(0, $total_queued - $processed);

      $is_processing = isset($progress['status']) && $progress['status'] === 'processing';

      // If nothing is left but progress shows processing, check if it's stale
      if ($queue_depth === 0 && $is_processing) {
        $last_activity = $progress['last_activity'] ?? null;
        if ($last_activity) {
          $last_activity_time = strtotime($last_activity);
          $stale_threshold = 300; // 5 minutes
          if ((time() - $last_activity_time) > $stale_threshold) {
            $is_processing = false;
          }
        }
      }

      // Calculate percentage
      $percentage = 0;
      if (isset($progress['total_queued']) && $progress['total_queued'] > 0) {
        $processed = $progress['processed'] ?? 0;
        $percentage = round(($processed / $progress['total_queued']) * 100, 2);
      }

      // Determine actual status
      $status = $progress['status'] ?? 'idle';

      // Auto-complete detection
      if ($status === 'processing' && !$is_processing && $percentage >= 100) {
        $status = 'completed';
        $progress['status'] = 'completed';
        update_option('sws_order_import_progress', $progress);
      }

      // Add completion details if completed
      $completion_details = [];
      if ($status === 'completed') {
        $completion_details = [
          'success_rate' => $progress['success_rate'] ?? null,
          'duration_seconds' => $progress['duration_seconds'] ?? null,
          'completed_at' => $progress['completed_at'] ?? null,
          'summary' => sprintf(
            '%d imported, %d failed out of %d total',
            $progress['imported'] ?? 0,
            $progress['failed'] ?? 0,
            $progress['total_queued'] ?? 0
          )
        ];
      }

      return new WP_REST_Response([
        'status' => $status,
        'is_processing' => $is_processing,
        'queue_depth' => $queue_depth,
        'progress' => [
          'total_queued' => $progress['total_queued'] ?? 0,
          'processed' => $progress['processed'] ?? 0,
          'imported' => $progress['imported'] ?? 0,
          'failed' => $progress['failed'] ?? 0,
          'percentage' => $percentage,
          'current_order' => $progress['current_order'] ?? null
        ],
        'timestamps' => [
          'started_at' => $progress['started_at'] ?? null,
          'completed_at' => $progress['completed_at'] ?? null,
          'last_activity' => $progress['last_activity'] ?? null
        ],
        'completion' => $completion_details,
        'errors' => $progress['errors'] ?? []
      ], 200);

    } catch (\Exception $e) {
      DebugLogger::log('API', 'Error getting import progress', [
        'error' => $e->getMessage()
      ], 'error');

      return new WP_Error(
        'progress_error',
        'Failed to get import progress: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Clear import queue
   */
  public function clear_queue($request)
  {
    try {
      $counts = $this->get_status_counts();
      $deleted_count = $counts['pending'] + $counts['delayed'];

      if (function_exists('as_unschedule_all_actions')) {
        foreach (self::HOOK_GROUPS as $hook => $group) {
          as_unschedule_all_actions($hook, [], $group);
        }
      }

      // Unscheduling sws_bulk_match_products_batch above orphans a running
      // bulk match: mark its progress option cancelled (a terminal status for
      // the Bulk Match UI) so the page stops polling and allows new runs.
      \Pixeldev\SquareWooSync\Admin\Helpers\BulkMatchProductsJob::cancel();

      // Clear the progress option
      delete_option('sws_order_import_progress');

      DebugLogger::log('QUEUE', 'Import queue cleared', [
        'deleted_jobs' => $deleted_count
      ], 'info');

      return new WP_REST_Response([
        'success' => true,
        'message' => "Import queue cleared successfully ({$deleted_count} jobs removed)",
        'deleted_jobs' => $deleted_count
      ], 200);

    } catch (\Exception $e) {
      DebugLogger::log('API', 'Error clearing queue', [
        'error' => $e->getMessage()
      ], 'error');

      return new WP_Error(
        'clear_error',
        'Failed to clear queue: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Manually trigger queue processing
   * Useful for localhost where cron doesn't run automatically
   */
  public function process_queue_manually($request)
  {
    try {
      DebugLogger::log('QUEUE', 'Manual queue processing triggered', [], 'info');

      $counts = $this->get_status_counts();
      $due_jobs_count = $counts['pending'];

      if ($due_jobs_count == 0) {
        return new WP_REST_Response([
          'success' => false,
          'message' => 'No items in queue to process',
          'queue_empty' => true
        ], 200);
      }

      try {
        DebugLogger::log('QUEUE', 'Starting manual Action Scheduler run', [
          'jobs_in_queue' => $due_jobs_count
        ], 'info');

        $processed_count = 0;
        if (class_exists('ActionScheduler_QueueRunner')) {
          $processed_count = (int) \ActionScheduler_QueueRunner::instance()->run('Square Sync manual');
        }

        DebugLogger::log('QUEUE', 'Manual queue processing completed', [
          'processed_count' => $processed_count,
          'initial_queue_size' => $due_jobs_count
        ], 'success');

        // Get updated progress
        $progress = get_option('sws_order_import_progress', []);

        return new WP_REST_Response([
          'success' => true,
          'message' => "Processed {$processed_count} jobs successfully",
          'processed_jobs' => $processed_count,
          'initial_queue_size' => $due_jobs_count,
          'progress' => [
            'processed' => $progress['processed'] ?? 0,
            'total' => $progress['total_queued'] ?? 0,
            'current' => $progress['current_order'] ?? null
          ]
        ], 200);

      } catch (\Exception $e) {
        DebugLogger::log('QUEUE', 'Error processing queue manually', [
          'error' => $e->getMessage(),
          'trace' => $e->getTraceAsString()
        ], 'error');

        return new WP_REST_Response([
          'success' => false,
          'error' => 'process_error',
          'message' => 'Failed to process queue: ' . $e->getMessage()
        ], 500);
      }

    } catch (\Exception $e) {
      DebugLogger::log('QUEUE', 'Exception in manual queue processing', [
        'error' => $e->getMessage()
      ], 'error');

      return new WP_REST_Response([
        'success' => false,
        'error' => 'process_error',
        'message' => 'An error occurred: ' . $e->getMessage()
      ], 500);
    }
  }

  /**
   * Get all queue jobs with pagination
   */
  public function get_queue_jobs($request)
  {
    try {
      $page = $request->get_param('page') ?: 1;
      $per_page = $request->get_param('per_page') ?: 20;
      $status = $request->get_param('status') ?: '';

      global $wpdb;

      if (!$this->tables_exist()) {
        return new WP_REST_Response([
          'jobs' => [],
          'stats' => $this->get_status_counts(),
          'connection' => 'action_scheduler',
          'pagination' => [
            'total' => 0,
            'page' => (int) $page,
            'per_page' => (int) $per_page,
            'total_pages' => 0
          ]
        ], 200);
      }

      $where = $this->scope_where();
      $from  = $this->scope_from();

      // Build query based on status
      if ($status === 'pending') {
        $where .= " AND a.status = 'pending' AND a.scheduled_date_gmt <= UTC_TIMESTAMP()";
      } elseif ($status === 'processing') {
        $where .= " AND a.status = 'in-progress'";
      } elseif ($status === 'scheduled') {
        $where .= " AND a.status = 'pending' AND a.scheduled_date_gmt > UTC_TIMESTAMP()";
      } elseif ($status === 'failed') {
        $where .= " AND a.status = 'failed'";
      } elseif ($status === 'completed') {
        $where .= " AND a.status = 'complete'";
      } else {
        // Default view: everything still relevant (completed runs are pruned
        // automatically by Action Scheduler and would flood the list).
        $where .= " AND a.status IN ('pending', 'in-progress', 'failed')";
      }

      // Get total count
      $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$from} WHERE {$where}");

      // Calculate offset
      $offset = ($page - 1) * $per_page;

      // Get jobs
      $jobs = $wpdb->get_results($wpdb->prepare(
        "SELECT a.action_id, a.hook, a.status, a.scheduled_date_gmt, a.scheduled_date_local,
                a.args, a.extended_args, a.attempts, a.last_attempt_gmt, a.last_attempt_local,
                g.slug AS group_slug
         FROM {$from}
         WHERE {$where}
         ORDER BY a.scheduled_date_gmt DESC, a.action_id DESC
         LIMIT %d OFFSET %d",
        $per_page,
        $offset
      ), ARRAY_A);

      // Process job data for display
      $processed_jobs = [];
      $now_gmt = gmdate('Y-m-d H:i:s');

      foreach ((array) $jobs as $job) {
        $hook = (string) $job['hook'];
        $class_name = self::JOB_HOOKS[$hook] ?? $hook;
        $args_json = !empty($job['extended_args']) ? $job['extended_args'] : $job['args'];

        $is_future = $job['status'] === 'pending' && $job['scheduled_date_gmt'] > $now_gmt;
        $is_processing = $job['status'] === 'in-progress';

        $processed_jobs[] = [
          'id' => (int) $job['action_id'],
          'status' => $this->map_status((string) $job['status'], $is_future),
          'class' => $class_name,
          'queue' => $job['group_slug'] ?: 'default',
          'job_type' => basename(str_replace('\\', '/', $class_name)),
          'payload' => $this->build_payload($hook, $args_json),
          'attempts' => (int) $job['attempts'],
          'available_at' => $job['scheduled_date_local'],
          'reserved_at' => $is_processing ? $job['last_attempt_local'] : null,
          'created_at' => $job['scheduled_date_local']
        ];
      }

      // Stats for the queue UI
      $stats = $this->get_status_counts();

      $response = new WP_REST_Response([
        'jobs' => $processed_jobs,
        'stats' => $stats,
        'connection' => 'action_scheduler',
        'pagination' => [
          'total' => (int) $total,
          'page' => (int) $page,
          'per_page' => (int) $per_page,
          'total_pages' => ceil($total / $per_page)
        ]
      ], 200);

      // Add pagination headers
      $response->header('X-WP-Total', (int) $total);
      $response->header('X-WP-TotalPages', ceil($total / $per_page));

      return $response;

    } catch (\Exception $e) {
      DebugLogger::log('API', 'Error getting queue jobs', [
        'error' => $e->getMessage()
      ], 'error');

      return new WP_Error(
        'queue_error',
        'Failed to get queue jobs: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Process a single job manually
   */
  public function process_single_job($request)
  {
    $job_id = (int) $request->get_param('id');

    try {
      if (!class_exists('ActionScheduler_Store') || !class_exists('ActionScheduler_QueueRunner')) {
        return new WP_Error(
          'scheduler_unavailable',
          'Action Scheduler is not available',
          ['status' => 500]
        );
      }

      $store = \ActionScheduler_Store::instance();
      $action = $store->fetch_action((string) $job_id);

      if (!$action || (class_exists('ActionScheduler_NullAction') && $action instanceof \ActionScheduler_NullAction)) {
        return new WP_Error(
          'job_not_found',
          'Job not found or could not be processed',
          ['status' => 404]
        );
      }

      \ActionScheduler_QueueRunner::instance()->process_action($job_id, 'Square Sync manual');

      DebugLogger::log('QUEUE', 'Job processed manually', [
        'job_id' => $job_id
      ], 'info');

      return new WP_REST_Response([
        'success' => true,
        'message' => 'Job processed successfully'
      ], 200);

    } catch (\Exception $e) {
      DebugLogger::log('API', 'Error processing single job', [
        'error' => $e->getMessage(),
        'job_id' => $job_id
      ], 'error');

      return new WP_Error(
        'process_error',
        'Failed to process job: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Delete a job from the queue
   */
  public function delete_job($request)
  {
    $job_id = (int) $request->get_param('id');

    try {
      if (!class_exists('ActionScheduler_Store')) {
        return new WP_Error(
          'scheduler_unavailable',
          'Action Scheduler is not available',
          ['status' => 500]
        );
      }

      try {
        \ActionScheduler_Store::instance()->delete_action((string) $job_id);
      } catch (\Exception $e) {
        return new WP_Error(
          'delete_failed',
          'Failed to delete job or job not found',
          ['status' => 404]
        );
      }

      DebugLogger::log('QUEUE', 'Job deleted manually', [
        'job_id' => $job_id
      ], 'info');

      return new WP_REST_Response([
        'success' => true,
        'message' => 'Job deleted successfully'
      ], 200);

    } catch (\Exception $e) {
      DebugLogger::log('API', 'Error deleting job', [
        'error' => $e->getMessage(),
        'job_id' => $job_id
      ], 'error');

      return new WP_Error(
        'delete_error',
        'Failed to delete job: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Process all pending jobs
   */
  public function process_all_jobs($request)
  {
    try {
      $processed_count = 0;

      if (class_exists('ActionScheduler_QueueRunner')) {
        $processed_count = (int) \ActionScheduler_QueueRunner::instance()->run('Square Sync manual');
      }

      DebugLogger::log('QUEUE', 'Processed all pending jobs', [
        'processed_count' => $processed_count
      ], 'info');

      return new WP_REST_Response([
        'success' => true,
        'message' => "Processed {$processed_count} jobs",
        'processed_count' => $processed_count
      ], 200);

    } catch (\Exception $e) {
      DebugLogger::log('API', 'Error processing all jobs', [
        'error' => $e->getMessage()
      ], 'error');

      return new WP_Error(
        'process_error',
        'Failed to process jobs: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Clear all failed jobs
   */
  public function clear_failed_jobs($request)
  {
    try {
      global $wpdb;
      $deleted = 0;

      if ($this->tables_exist() && class_exists('ActionScheduler_Store')) {
        $where = $this->scope_where();
        $from  = $this->scope_from();

        $failed_ids = $wpdb->get_col(
          "SELECT a.action_id FROM {$from} WHERE {$where} AND a.status = 'failed'"
        );

        $store = \ActionScheduler_Store::instance();
        foreach ((array) $failed_ids as $failed_id) {
          try {
            $store->delete_action((string) $failed_id);
            $deleted++;
          } catch (\Exception $e) {
            // Skip actions that vanished between the query and the delete.
          }
        }
      }

      $message = "{$deleted} failed jobs cleared";

      DebugLogger::log('QUEUE', 'Failed jobs cleared', [
        'connection' => 'action_scheduler',
        'message' => $message
      ], 'info');

      return new WP_REST_Response([
        'success' => true,
        'message' => $message
      ], 200);

    } catch (\Exception $e) {
      DebugLogger::log('API', 'Error clearing failed jobs', [
        'error' => $e->getMessage()
      ], 'error');

      return new WP_Error(
        'clear_error',
        'Failed to clear failed jobs: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Clear stale import jobs
   * Removes stuck product/customer import actions
   */
  public function clear_stale_jobs($request)
  {
    try {
      global $wpdb;
      $cleared_count = 0;

      if ($this->tables_exist()) {
        $from = $this->scope_from();

        $hooks = implode(',', array_map(function ($hook) use ($wpdb) {
          return $wpdb->prepare('%s', $hook);
        }, self::IMPORT_HOOKS));

        // Pending import chunks
        $cleared_count = (int) $wpdb->get_var(
          "SELECT COUNT(*) FROM {$from} WHERE a.hook IN ({$hooks}) AND a.status = 'pending'"
        );

        if (function_exists('as_unschedule_all_actions')) {
          foreach (self::IMPORT_HOOKS as $hook) {
            as_unschedule_all_actions($hook, [], self::HOOK_GROUPS[$hook]);
          }
        }

        // Import chunks stuck in-progress for more than 30 minutes
        if (class_exists('ActionScheduler_Store')) {
          $stuck_ids = $wpdb->get_col(
            "SELECT a.action_id FROM {$from}
             WHERE a.hook IN ({$hooks})
             AND a.status = 'in-progress'
             AND a.last_attempt_gmt < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE)"
          );

          $store = \ActionScheduler_Store::instance();
          foreach ((array) $stuck_ids as $stuck_id) {
            try {
              $store->mark_failure((string) $stuck_id);
              $cleared_count++;
            } catch (\Exception $e) {
              // Skip actions that vanished between the query and the update.
            }
          }
        }
      }

      $message = "Cleared {$cleared_count} stale import jobs";

      // Also clear any stuck import progress
      $this->clear_stuck_import_progress();

      DebugLogger::log('QUEUE', $message, [
        'connection' => 'action_scheduler',
        'cleared_count' => $cleared_count
      ], 'info');

      return rest_ensure_response([
        'success' => true,
        'cleared_count' => $cleared_count,
        'message' => $message,
        'connection' => 'action_scheduler'
      ]);

    } catch (\Exception $e) {
      return new WP_Error(
        'clear_error',
        'Failed to clear stale jobs: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Clean up jobs stuck in a processing state
   */
  public function cleanup_stuck_jobs($request)
  {
    try {
      $timeout_minutes = $request->get_param('timeout_minutes') ?? 30;
      $force = $request->get_param('force') ?? false;

      global $wpdb;
      $cleaned_count = 0;

      if ($this->tables_exist() && class_exists('ActionScheduler_Store')) {
        $where = $this->scope_where();
        $from  = $this->scope_from();

        if ($force) {
          $stuck_ids = $wpdb->get_col(
            "SELECT a.action_id FROM {$from} WHERE {$where} AND a.status = 'in-progress'"
          );
        } else {
          $stuck_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT a.action_id FROM {$from}
             WHERE {$where}
             AND a.status = 'in-progress'
             AND a.last_attempt_gmt < DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d MINUTE)",
            $timeout_minutes
          ));
        }

        $store = \ActionScheduler_Store::instance();
        foreach ((array) $stuck_ids as $stuck_id) {
          try {
            $store->mark_failure((string) $stuck_id);
            $cleaned_count++;
          } catch (\Exception $e) {
            // Skip actions that vanished between the query and the update.
          }
        }
      }

      DebugLogger::log('QUEUE', 'Cleaned up stuck jobs', [
        'cleaned_count' => $cleaned_count,
        'timeout_minutes' => $timeout_minutes,
        'force' => $force
      ], 'info');

      return new WP_REST_Response([
        'success' => true,
        'message' => "Released {$cleaned_count} stuck jobs",
        'cleaned_count' => $cleaned_count,
        'timeout_minutes' => $timeout_minutes,
        'force' => $force
      ], 200);

    } catch (\Exception $e) {
      DebugLogger::log('API', 'Error cleaning up stuck jobs', [
        'error' => $e->getMessage()
      ], 'error');

      return new WP_Error(
        'cleanup_error',
        'Failed to clean up stuck jobs: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Clear stuck import progress for all import types
   */
  private function clear_stuck_import_progress()
  {
    // Clear product import progress
    $settings = get_option('square-woo-sync_settings', []);
    if (isset($settings['inventory']['importProgress']) &&
        isset($settings['inventory']['importProgress']['finished']) &&
        $settings['inventory']['importProgress']['finished']) {
      // Keep finished imports for reference, only clear if stuck
      $finished_at = $settings['inventory']['importProgress']['finished_at'] ?? '';
      if ($finished_at && strtotime($finished_at) < strtotime('-1 hour')) {
        // Clear if finished more than 1 hour ago
        unset($settings['inventory']['importProgress']);
        $settings['inventory']['isImporting'] = false;
        update_option('square-woo-sync_settings', $settings);
      }
    }

    // Clear order import progress if stuck
    $order_progress = get_option('sws_order_import_progress', []);
    if (!empty($order_progress) && isset($order_progress['status']) &&
        $order_progress['status'] === 'completed') {
      $completed_at = $order_progress['completed_at'] ?? '';
      if ($completed_at && strtotime($completed_at) < strtotime('-1 hour')) {
        delete_option('sws_order_import_progress');
      }
    }
  }

  /**
   * Get queue connection information
   */
  public function get_connection_info($request)
  {
    try {
      $data_store = null;
      if (class_exists('ActionScheduler_Store')) {
        $data_store = get_class(\ActionScheduler_Store::instance());
      }

      return new WP_REST_Response([
        'success' => true,
        'connection_info' => [
          'current_connection' => 'action_scheduler',
          'scheduler_available' => class_exists('ActionScheduler_QueueRunner'),
          'data_store' => $data_store,
          'queue_stats' => $this->get_status_counts(),
        ]
      ], 200);

    } catch (\Exception $e) {
      return new WP_REST_Response([
        'success' => false,
        'error' => $e->getMessage()
      ], 500);
    }
  }

  /**
   * Clear all pending and processing jobs
   */
  public function clear_all_jobs($request)
  {
    try {
      global $wpdb;
      $cleared_count = 0;

      if ($this->tables_exist()) {
        $where = $this->scope_where();
        $from  = $this->scope_from();

        $cleared_count = (int) $wpdb->get_var(
          "SELECT COUNT(*) FROM {$from} WHERE {$where} AND a.status IN ('pending', 'in-progress')"
        );

        // Cancel all pending actions for our hooks
        if (function_exists('as_unschedule_all_actions')) {
          foreach (self::HOOK_GROUPS as $hook => $group) {
            as_unschedule_all_actions($hook, [], $group);
          }
        }

        // Unscheduling sws_bulk_match_products_batch above orphans a running
        // bulk match: mark its progress option cancelled (a terminal status
        // for the Bulk Match UI) so the page stops polling and allows new runs.
        \Pixeldev\SquareWooSync\Admin\Helpers\BulkMatchProductsJob::cancel();

        // Fail anything left in-progress so it can't linger forever
        if (class_exists('ActionScheduler_Store')) {
          $processing_ids = $wpdb->get_col(
            "SELECT a.action_id FROM {$from} WHERE {$where} AND a.status = 'in-progress'"
          );

          $store = \ActionScheduler_Store::instance();
          foreach ((array) $processing_ids as $processing_id) {
            try {
              $store->mark_failure((string) $processing_id);
            } catch (\Exception $e) {
              // Skip actions that vanished between the query and the update.
            }
          }
        }
      }

      $message = "Cleared {$cleared_count} jobs (pending + processing)";

      DebugLogger::log('QUEUE', 'Cleared all jobs', [
        'connection' => 'action_scheduler',
        'cleared_count' => $cleared_count
      ], 'info');

      return new WP_REST_Response([
        'success' => true,
        'message' => $message,
        'cleared_count' => $cleared_count,
        'connection' => 'action_scheduler'
      ], 200);

    } catch (\Exception $e) {
      DebugLogger::log('API', 'Error clearing all jobs', [
        'error' => $e->getMessage()
      ], 'error');

      return new WP_Error(
        'clear_error',
        'Failed to clear all jobs: ' . $e->getMessage(),
        ['status' => 500]
      );
    }
  }

  /**
   * Get queue health status
   *
   * @param WP_REST_Request $request
   * @return WP_REST_Response
   */
  public function get_queue_health($request)
  {
    try {
      $health_data = [
        'overall_health' => 'unknown',
        'queue_metrics' => [
          'active_queues' => 0,
          'total_queues' => 0,
          'total_batches' => 0,
          'pending_jobs' => 0,
          'processing_jobs' => 0,
          'failed_jobs' => 0,
          'processing_rate' => 0,
        ],
        'issues' => [],
        'recommendations' => [],
        'estimated_completion' => null,
      ];

      if (!$this->tables_exist()) {
        $health_data['issues'][] = 'Action Scheduler tables do not exist';
        $health_data['recommendations'][] = 'Ensure WooCommerce is installed and active';
        $health_data['overall_health'] = 'error';
        $health_data['queue_metrics']['connection'] = 'action_scheduler';
        $health_data['queue_metrics']['connection_type'] = 'action_scheduler';
        return new WP_REST_Response($health_data, 200);
      }

      $counts = $this->get_status_counts();

      $health_data['queue_metrics']['pending_jobs'] = $counts['pending'];
      $health_data['queue_metrics']['processing_jobs'] = $counts['reserved'];
      $health_data['queue_metrics']['failed_jobs'] = $counts['failed'];
      $health_data['queue_metrics']['total_batches'] = $counts['total'];
      $health_data['queue_metrics']['active_queues'] = 1;
      $health_data['queue_metrics']['total_queues'] = 1;

      // Check for stuck jobs (in-progress for more than 30 minutes)
      global $wpdb;
      $where = $this->scope_where();
      $from  = $this->scope_from();

      $stuck_count = (int) $wpdb->get_var(
        "SELECT COUNT(*) FROM {$from}
         WHERE {$where}
         AND a.status = 'in-progress'
         AND a.last_attempt_gmt < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE)"
      );

      if ($stuck_count > 0) {
        $health_data['issues'][] = "{$stuck_count} jobs appear to be stuck";
        $health_data['recommendations'][] = 'Run cleanup for stuck jobs';
      }

      // Calculate processing rate (last 5 minutes)
      $recent_processed = get_transient('sws_queue_processed_count_5min') ?: 0;
      if ($recent_processed > 0) {
        $health_data['queue_metrics']['processing_rate'] = round($recent_processed / 5, 1);
      }

      // Determine overall health
      $pending = $health_data['queue_metrics']['pending_jobs'];
      $processing = $health_data['queue_metrics']['processing_jobs'];
      $failed = $health_data['queue_metrics']['failed_jobs'];

      if (!empty($health_data['issues'])) {
        // If we have issues, determine severity
        if ($failed > 10) {
          $health_data['overall_health'] = 'error';
        } else {
          $health_data['overall_health'] = 'warning';
        }
      } elseif ($pending === 0 && $processing === 0 && $failed === 0) {
        // No jobs in queue
        $health_data['overall_health'] = 'healthy';
        $health_data['queue_metrics']['status_message'] = 'Queue is empty and ready';
      } elseif ($processing > 0 || $pending > 0) {
        // Jobs are being processed or waiting
        $health_data['overall_health'] = 'healthy';
        $health_data['queue_metrics']['status_message'] = 'Queue is processing normally';

        // Estimate completion time if we have a processing rate
        if ($health_data['queue_metrics']['processing_rate'] > 0 && $pending > 0) {
          $minutes_remaining = ceil($pending / $health_data['queue_metrics']['processing_rate']);
          $health_data['estimated_completion'] = date('c', time() + ($minutes_remaining * 60));
        }
      } else {
        $health_data['overall_health'] = 'healthy';
      }

      // Add recommendations based on metrics
      if ($pending > 100) {
        $health_data['recommendations'][] = 'Large number of pending jobs. Consider increasing worker frequency.';
      }

      if ($failed > 0) {
        $health_data['recommendations'][] = "There are {$failed} failed jobs. Review and retry or clear them.";
      }

      // Add connection type to metrics
      $health_data['queue_metrics']['connection'] = 'action_scheduler';
      $health_data['queue_metrics']['connection_type'] = 'action_scheduler';

      return new WP_REST_Response($health_data, 200);

    } catch (\Exception $e) {
      DebugLogger::log('QUEUE_HEALTH', 'Error getting queue health', [
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
      ], 'error');

      return new WP_REST_Response([
        'overall_health' => 'error',
        'queue_metrics' => [],
        'issues' => ['Failed to retrieve queue health: ' . $e->getMessage()],
        'recommendations' => ['Check error logs for details'],
      ], 200); // Return 200 with error data so frontend can display it
    }
  }
}
