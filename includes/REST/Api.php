<?php

namespace Pixeldev\SquareWooSync\REST;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * API Manager class.
 *
 * All API classes would be registered here.
 *
 * @since 0.3.0
 */
class Api
{

    /**
     * Class dir and class name mapping.
     *
     * @var array
     *
     * @since 0.3.0
     */
    protected $class_map;

    /**
     * Constructor.
     */
    public function __construct()
    {
        if (!class_exists('WP_REST_Server')) {
            return;
        }

        $this->class_map = apply_filters(
            'sws_rest_api_class_map',
            [
                \Pixeldev\SquareWooSync\REST\SettingsController::class,
                \Pixeldev\SquareWooSync\REST\SquareController::class,
                \Pixeldev\SquareWooSync\REST\LogController::class,
                \Pixeldev\SquareWooSync\REST\OrdersController::class,
                \Pixeldev\SquareWooSync\REST\SquareAuthController::class,
                \Pixeldev\SquareWooSync\REST\CustomersController::class,
                \Pixeldev\SquareWooSync\REST\OnboardingController::class,
                \Pixeldev\SquareWooSync\REST\ToolsController::class,
                \Pixeldev\SquareWooSync\REST\BulkMatchController::class,
                \Pixeldev\SquareWooSync\REST\ImportJobsController::class,
                \Pixeldev\SquareWooSync\REST\InventorySyncController::class,
            ]
        );

        // Init REST API routes.
        add_action('rest_api_init', array($this, 'register_rest_routes'), 10);
    }

    /**
     * Register REST API routes.
     *
     * @since 0.3.0
     *
     * @return void
     */
    public function register_rest_routes(): void
    {
        foreach ($this->class_map as $controller_class) {
            $controller = new $controller_class();
            $controller->register_routes();
        }
    }
}
