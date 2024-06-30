<?php

namespace Pixeldev\SquareWooSync\REST;

use Pixeldev\SquareWooSync\Abstracts\RESTController;
use Pixeldev\SquareWooSync\Logger\Logger;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * API SettingsController class for plugin settings.
 *
 * @since 0.5.0
 */
class LogController extends RESTController
{

    /**
     * Endpoint namespace.
     *
     * @var string
     */
    protected $namespace = 'sws/v1';

    /**
     * Route base.
     *
     * @var string
     */
    protected $base = 'logs';

    /**
     * Register routes for settings.
     *
     * @return void
     */
    public function register_routes()
    {
        register_rest_route(
            $this->namespace,
            '/' . $this->base,
            [
                [
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => [$this, 'get_logs'],
                    'permission_callback' => [$this, 'check_permission'],
                ],
                [
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => [$this, 'write_log'],
                    'permission_callback' => [$this, 'check_permission'],
                ],
            ]
        );
    }



    /**
     * Retrieves logs from dv
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    public function get_logs(): WP_REST_Response
    {
        $logger = new Logger();
        $logs = $logger->get_square_woo_sync_logs(array('limit' => 1000, 'offset' => 0));
    
        if (isset($logs) && is_array($logs)) {
            // Process each log to ensure the context is JSON-friendly
            foreach ($logs as $key => $log) {
                // Check if 'context' exists and is not empty
                if (isset($log['context']) && !empty($log['context'])) {
                    // Unserialize the context field to PHP array/object
                    // maybe_unserialize is a WordPress function that safely unserializes data,
                    // returning the original data if it was not serialized.
                    $logs[$key]['context'] = maybe_unserialize($log['context']);
                }
            }
            
            // Return the modified logs with unserialized context and a 200 status code
            return rest_ensure_response(['logs' => $logs, 'status' => 200]);
        }
    
        // If logs are not set or an empty array, signify an error with a 501 status code
        return rest_ensure_response(['logs' => 'Unable to retrieve logs', 'status' => 501]);
    }
    

    /**
     * Writes logs
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    public function write_log(WP_REST_Request $request): WP_REST_Response
    {

        $logger = new Logger();

        try {
            $log = $request->get_param('log');

            if (!isset($log['type'], $log['message'], $log['context'])) {
                $logger->log('error', "Invalid log parameters");
                return new WP_REST_Response(
                    new WP_Error(400, 'invalid_log_parameters', "Log parameters are missing or incomplete"),
                    400
                );
            }

            $logger->log($log['type'], $log['message'], $log['context']);
            return new WP_REST_Response(['message' => 'success'], 200); // Proper JSON response
        } catch (\InvalidArgumentException $e) {
            $logger->log('error', "Invalid argument: " . $e->getMessage());
            return new WP_REST_Response(
                new WP_Error(400, 'invalid_argument', $e->getMessage()),
                400
            );
        } catch (\Exception $e) {
            $logger->log('error', "Exception encountered: " . $e->getMessage());
            return new WP_REST_Response(
                new WP_Error(500, 'internal_server_error', $e->getMessage()),
                500
            );
        }
    }
}