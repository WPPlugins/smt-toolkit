<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SMTTOOL_Router {

    const REST_NAMESPACE = 'smt/v1';

    protected static $routes = [];

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    /**
     * Store routes temporarily
     */
    public static function register( $route, $callback, $permission = 'public', $methods = 'POST' ) {

        self::$routes[] = [
            'route'      => $route,
            'callback'   => $callback,
            'permission' => $permission,
            'methods'    => $methods,
        ];
    }

    /**
     * Actually register routes at rest_api_init
     */
    public static function register_routes() {

        foreach ( self::$routes as $route ) {

            register_rest_route(
                self::REST_NAMESPACE,
                $route['route'],
                [
                    'methods'             => $route['methods'],
                    'callback'            => function( $request ) use ( $route ) {
                        return self::execute( $route['callback'], $request );
                    },
                    'permission_callback' => self::permission_callback( $route['permission'] ),
                ]
            );
        }
    }

    protected static function execute( $callback, $request ) {

        if ( ! is_callable( $callback ) ) {
            return self::error( 'Invalid route callback.', 500 );
        }

        try {

            $result = call_user_func( $callback, $request );

            if ( is_wp_error( $result ) ) {
				$data   = $result->get_error_data();
				$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400;

				return self::error( $result->get_error_message(), $status );
            }

            return self::success( $result );

        } catch (Throwable $e) {
			if (defined('WP_DEBUG') && WP_DEBUG) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log('SMT Router error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
			}
			return self::error( __( 'Internal server error.', 'smt-toolkit' ), 500 );
		}
    }

    protected static function permission_callback($type) {
		if ($type === 'admin') {
			return function () {
				return current_user_can(SMTTOOL_CAPABILITY);
			};
		}

		if ($type === 'public') {
			return [__CLASS__, 'public_permission'];
		}

		if ($type === 'authenticated') {
			return [__CLASS__, 'authenticated_permission'];
		}

		return '__return_false';
	}

    public static function authenticated_permission( $request ) {
        return is_user_logged_in();
    }

    /**
     * Verify the WP REST nonce sent by the browser.
     *
     * Despite being registered as 'public', this callback still requires a
     * valid wp_rest nonce (X-WP-Nonce header).  "Public" here means the route
     * is open to any WordPress-bootstrapped browser session (logged-in or
     * logged-out) that has the nonce available via wp_create_nonce('wp_rest').
     * It is NOT open to arbitrary unauthenticated API clients without a nonce.
     */
    public static function public_permission( $request ) {

        $nonce = $request->get_header( 'X-WP-Nonce' );

        if ( ! $nonce ) {
            return false;
        }

        return (bool) wp_verify_nonce( $nonce, 'wp_rest' );
    }

    protected static function success( $data = null, $message = '' ) {

        return new WP_REST_Response(
            [
                'success' => true,
                'data'    => $data,
                'message' => $message,
            ],
            200
        );
    }

    protected static function error( $message = '', $status = 400 ) {

        return new WP_REST_Response(
            [
                'success' => false,
                'data'    => null,
                'message' => $message,
            ],
            $status
        );
    }
}
