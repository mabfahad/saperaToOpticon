<?php
/**
 * Plugin Name: Aagaard Sapera API
 * Plugin URI: https://yourwebsite.com
 * Description: Integration with Aagaard Sapera API for authentication and data management
 * Version: 1.1.0
 * Author: Your Name
 * Author URI: https://yourwebsite.com
 * License: GPL v2 or later
 * Text Domain: aagaard-sapera-api
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('AAGAARD_API_VERSION', '1.1.0');
define('AAGAARD_API_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('AAGAARD_API_PLUGIN_URL', plugin_dir_url(__FILE__));

// Include additional classes
require_once AAGAARD_API_PLUGIN_DIR . 'includes/class-search-tags.php';
require_once AAGAARD_API_PLUGIN_DIR . 'includes/class-products.php';

class Aagaard_Sapera_API {

    private static $instance = null;
    private $api_url = 'https://prod02shadow.cloudretailsystems.dk/api';
    private $token = null;
    private $token_expiry = null;
    private $refresh_token = null;
    private $refresh_token_expiry = null;
    private $token_option_name = 'aagaard_api_token_data';
    private $max_retry_attempts = 2;

    // Token refresh buffer time (refresh 10 minutes before expiry)
    private $token_refresh_buffer = 600; // 10 minutes in seconds
    private $refresh_token_buffer = 86400; // 1 day in seconds

    public static function getInstance() {
        if (self::$instance == null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Load cached token data
        $this->load_token_data();

        // Initialize hooks
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));

        // AJAX hooks
        add_action('wp_ajax_aagaard_test_connection', array($this, 'ajax_test_connection'));
        add_action('wp_ajax_aagaard_clear_token', array($this, 'ajax_clear_token'));

        // Scheduled token refresh (runs every 5 minutes)
        add_action('aagaard_token_refresh', array($this, 'scheduled_token_refresh'));
        if (!wp_next_scheduled('aagaard_token_refresh')) {
            wp_schedule_event(time(), 'aagaard_five_minutes', 'aagaard_token_refresh');
        }

        // Schedule the products cron
        add_action('aagaard_products', array('SaperaProducts', 'get_products'));

        if (!wp_next_scheduled('aagaard_products')) {
            // 6:00 AM today or tomorrow
            $timestamp = strtotime('06:00:00', current_time('timestamp'));

            if ($timestamp < current_time('timestamp')) {
                $timestamp = strtotime('tomorrow 06:00:00', current_time('timestamp'));
            }

            wp_schedule_event($timestamp, 'daily', 'aagaard_products');
        }

    }

    /**
     * Load token data from WordPress options
     */
    private function load_token_data() {
        $token_data = get_option($this->token_option_name);

        if ($token_data && is_array($token_data)) {
            $this->token = isset($token_data['token']) ? $token_data['token'] : null;
            $this->token_expiry = isset($token_data['token_expiry']) ? $token_data['token_expiry'] : null;
            $this->refresh_token = isset($token_data['refresh_token']) ? $token_data['refresh_token'] : null;
            $this->refresh_token_expiry = isset($token_data['refresh_token_expiry']) ? $token_data['refresh_token_expiry'] : null;
        }
    }

    /**
     * Save token data to WordPress options
     */
    private function save_token_data() {
        $token_data = array(
            'token' => $this->token,
            'token_expiry' => $this->token_expiry,
            'refresh_token' => $this->refresh_token,
            'refresh_token_expiry' => $this->refresh_token_expiry,
            'last_updated' => current_time('timestamp'),
            'last_refresh_attempt' => current_time('timestamp')
        );

        update_option($this->token_option_name, $token_data);

        // Log successful token save
        $this->log_token_event('Token data saved successfully');
    }

    /**
     * Check if token needs refresh (expires within buffer time)
     */
    private function needs_token_refresh() {
        if (!$this->token || !$this->token_expiry) {
            return true;
        }

        // Check if token will expire within the buffer time
        return time() >= ($this->token_expiry - $this->token_refresh_buffer);
    }

    /**
     * Check if token is completely expired
     */
    private function is_token_expired() {
        if (!$this->token || !$this->token_expiry) {
            return true;
        }

        return time() >= $this->token_expiry;
    }

    /**
     * Check if refresh token is valid and usable
     */
    private function is_refresh_token_valid() {
        if (!$this->refresh_token || !$this->refresh_token_expiry) {
            return false;
        }

        // Check if refresh token will expire within buffer time
        return time() < ($this->refresh_token_expiry - $this->refresh_token_buffer);
    }

    /**
     * Scheduled token refresh (runs every 5 minutes via cron)
     */
    public function scheduled_token_refresh() {
        // Only run if credentials are configured
        $tenant = get_option('aagaard_tenant_domain');
        $username = get_option('aagaard_username');
        $password = get_option('aagaard_password');

        if (empty($tenant) || empty($username) || empty($password)) {
            return;
        }

        // Load current token data
        $this->load_token_data();

        // Check if we need to refresh
        if ($this->needs_token_refresh()) {
            $this->log_token_event('Scheduled refresh triggered');

            if ($this->is_refresh_token_valid()) {
                // Try refresh token first
                $result = $this->refresh_access_token();

                if (is_wp_error($result)) {
                    $this->log_token_event('Scheduled refresh failed, attempting full auth: ' . $result->get_error_message());
                    // Fallback to full authentication
                    $this->authenticate(true);
                } else {
                    $this->log_token_event('Scheduled refresh successful');
                }
            } else {
                // Refresh token expired or invalid, do full auth
                $this->log_token_event('Refresh token invalid, performing full authentication');
                $this->authenticate(true);
            }
        }
    }

    /**
     * Log token-related events for debugging
     */
    private function log_token_event($message) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[Aagaard API] ' . $message);
        }
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_menu_page(
            'Aagaard API Settings',
            'Aagaard API',
            'manage_options',
            'aagaard-sapera-api',
            array($this, 'settings_page'),
            'dashicons-admin-network',
            100
        );
    }

    /**
     * Register plugin settings
     */
    public function register_settings() {
        register_setting('aagaard_api_settings', 'aagaard_tenant_domain');
        register_setting('aagaard_api_settings', 'aagaard_username');
        register_setting('aagaard_api_settings', 'aagaard_password');
        register_setting('aagaard_api_settings', 'aagaard_api_url');
    }

    /**
     * Enqueue admin scripts
     */
    public function enqueue_admin_scripts($hook) {
        if ($hook !== 'toplevel_page_aagaard-sapera-api') {
            return;
        }

        wp_enqueue_style('aagaard-api-admin', AAGAARD_API_PLUGIN_URL . 'assets/admin.css', array(), AAGAARD_API_VERSION);
        wp_enqueue_script('aagaard-api-admin', AAGAARD_API_PLUGIN_URL . 'assets/admin.js', array('jquery'), AAGAARD_API_VERSION, true);

        wp_localize_script('aagaard-api-admin', 'aagaardAPI', array(
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('aagaard_api_nonce')
        ));
    }

    /**
     * Settings page HTML
     */
    public function settings_page() {
        $token_data = get_option($this->token_option_name);
        $has_token = $token_data && isset($token_data['token']);
        $token_expired = $has_token ? $this->is_token_expired() : true;
        $needs_refresh = $has_token ? $this->needs_token_refresh() : true;
        $refresh_token_valid = $has_token ? $this->is_refresh_token_valid() : false;
        ?>
        <div class="wrap">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

            <?php if ($has_token): ?>
            <div class="notice notice-info">
                <p>
                    <strong>Token Status:</strong>
                    <?php if ($token_expired): ?>
                        <span style="color: #dc3545;">⚠️ Expired</span>
                    <?php elseif ($needs_refresh): ?>
                        <span style="color: #ffc107;">⏰ Expiring soon - will auto-refresh</span>
                    <?php else: ?>
                        <span style="color: #28a745;">✓ Active</span>
                    <?php endif; ?>
                    <?php if (isset($token_data['token_expiry'])): ?>
                        - Expires: <?php echo date('Y-m-d H:i:s', $token_data['token_expiry']); ?>
                    <?php endif; ?>
                </p>
                <?php if (isset($token_data['last_updated'])): ?>
                    <p style="margin-top: 5px; font-size: 12px; color: #666;">
                        Last updated: <?php echo date('Y-m-d H:i:s', $token_data['last_updated']); ?>
                    </p>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <div id="aagaard-api-message"></div>

            <form method="post" action="options.php">
                <?php
                settings_fields('aagaard_api_settings');
                do_settings_sections('aagaard_api_settings');
                ?>

                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="aagaard_api_url">API URL</label>
                        </th>
                        <td>
                            <input type="text"
                                   id="aagaard_api_url"
                                   name="aagaard_api_url"
                                   value="<?php echo esc_attr(get_option('aagaard_api_url', 'https://prod02shadow.cloudretailsystems.dk/api')); ?>"
                                   class="regular-text">
                            <p class="description">Base API URL (default is production)</p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="aagaard_tenant_domain">Tenant Domain</label>
                        </th>
                        <td>
                            <input type="text"
                                   id="aagaard_tenant_domain"
                                   name="aagaard_tenant_domain"
                                   value="<?php echo esc_attr(get_option('aagaard_tenant_domain')); ?>"
                                   class="regular-text"
                                   required>
                            <p class="description">Your tenant domain name (e.g., aagaard)</p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="aagaard_username">API Username</label>
                        </th>
                        <td>
                            <input type="text"
                                   id="aagaard_username"
                                   name="aagaard_username"
                                   value="<?php echo esc_attr(get_option('aagaard_username')); ?>"
                                   class="regular-text"
                                   required>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="aagaard_password">API Password</label>
                        </th>
                        <td>
                            <input type="password"
                                   id="aagaard_password"
                                   name="aagaard_password"
                                   value="<?php echo esc_attr(get_option('aagaard_password')); ?>"
                                   class="regular-text"
                                   required>
                        </td>
                    </tr>
                </table>

                <?php submit_button('Save Settings'); ?>
            </form>

            <hr>

            <h2>Connection Management</h2>
            <p>Test your API credentials and manage token status. The plugin automatically refreshes tokens every 5 minutes.</p>
            <button type="button" class="button button-secondary" id="aagaard-test-connection">
                Test API Connection
            </button>
            <div id="aagaard-test-result" style="margin-top: 15px;"></div>

        </div>
        <?php
    }

    /**
     * Authenticate with API and get token
     */
    public function authenticate($force_refresh = false) {
        // If forcing refresh, clear current token
        if ($force_refresh) {
            $this->token = null;
            $this->token_expiry = null;
        }

        // Check if we have a valid token that doesn't need refresh yet
        if (!$this->needs_token_refresh() && $this->token) {
            return $this->token;
        }

        // Try to use refresh token if available
        if (!$force_refresh && $this->is_refresh_token_valid()) {
            $this->log_token_event('Attempting token refresh');
            $refreshed = $this->refresh_access_token();
            if (!is_wp_error($refreshed)) {
                return $this->token;
            }
            $this->log_token_event('Token refresh failed: ' . $refreshed->get_error_message());
            // If refresh failed, continue to full authentication
        }

        // Perform full authentication
        $this->log_token_event('Performing full authentication');
        $tenant = get_option('aagaard_tenant_domain');
        $username = get_option('aagaard_username');
        $password = get_option('aagaard_password');
        $api_url = get_option('aagaard_api_url', $this->api_url);

        if (empty($tenant) || empty($username) || empty($password)) {
            return new WP_Error('missing_credentials', 'API credentials are not configured');
        }

        $response = wp_remote_post($api_url . '/security/authentication/login', array(
            'headers' => array(
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'body' => json_encode(array(
                'TenantDomainName' => $tenant,
                'UserNameOrEmail' => $username,
                'Password' => $password
            )),
            'timeout' => 30
        ));

        if (is_wp_error($response)) {
            $this->clear_token_data();
            $this->log_token_event('Authentication failed: ' . $response->get_error_message());
            return $response;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (isset($body['errorOrValue']['value']['token'])) {
            $this->token = $body['errorOrValue']['value']['token'];

            // Parse expiry time
            if (isset($body['errorOrValue']['value']['expiresIn'])) {
                $this->token_expiry = strtotime($body['errorOrValue']['value']['expiresIn']);
            } else {
                $this->token_expiry = time() + 3600; // Default 1 hour
            }

            // Store refresh token if available
            if (isset($body['errorOrValue']['value']['refreshTokenInfo'])) {
                $this->refresh_token = $body['errorOrValue']['value']['refreshTokenInfo']['token'];
                if (isset($body['errorOrValue']['value']['refreshTokenInfo']['expiresIn'])) {
                    $this->refresh_token_expiry = strtotime($body['errorOrValue']['value']['refreshTokenInfo']['expiresIn']);
                }
            }

            // Save token data to database
            $this->save_token_data();
            $this->log_token_event('Authentication successful');

            return $this->token;
        }

        $this->clear_token_data();
        $this->log_token_event('Authentication failed: No token in response');
        return new WP_Error('auth_failed', 'Authentication failed');
    }

    /**
     * Refresh access token using refresh token
     */
    private function refresh_access_token() {
        if (!$this->is_refresh_token_valid()) {
            return new WP_Error('invalid_refresh_token', 'Refresh token is invalid or expired');
        }

        $api_url = get_option('aagaard_api_url', $this->api_url);

        $response = wp_remote_post($api_url . '/security/authentication/refresh', array(
            'headers' => array(
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'body' => json_encode(array(
                'RefreshToken' => $this->refresh_token
            )),
            'timeout' => 30
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (isset($body['errorOrValue']['value']['token'])) {
            $this->token = $body['errorOrValue']['value']['token'];

            if (isset($body['errorOrValue']['value']['expiresIn'])) {
                $this->token_expiry = strtotime($body['errorOrValue']['value']['expiresIn']);
            } else {
                $this->token_expiry = time() + 3600;
            }

            // Update refresh token if new one provided
            if (isset($body['errorOrValue']['value']['refreshTokenInfo'])) {
                $this->refresh_token = $body['errorOrValue']['value']['refreshTokenInfo']['token'];
                if (isset($body['errorOrValue']['value']['refreshTokenInfo']['expiresIn'])) {
                    $this->refresh_token_expiry = strtotime($body['errorOrValue']['value']['refreshTokenInfo']['expiresIn']);
                }
            }

            $this->save_token_data();
            $this->log_token_event('Token refresh successful');

            return $this->token;
        }

        return new WP_Error('refresh_failed', 'Token refresh failed');
    }

    /**
     * Make API request with automatic token refresh
     */
    public function api_request($endpoint, $method = 'GET', $data = array(), $retry_count = 0) {
        // Ensure we have a valid token (will auto-refresh if needed)
        $token = $this->authenticate();

        if (is_wp_error($token)) {
            return $token;
        }

        $api_url = get_option('aagaard_api_url', $this->api_url);
        $url = $api_url . '/' . ltrim($endpoint, '/');

        $args = array(
            'method' => $method,
            'headers' => array(
                'Authorization' => $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'timeout' => 30
        );

        if (!empty($data) && in_array($method, array('POST', 'PUT', 'PATCH'))) {
            $args['body'] = json_encode($data);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);

        // Handle 401 Unauthorized - token expired
        if ($status_code == 401 && $retry_count < $this->max_retry_attempts) {
            $this->log_token_event('401 received, attempting token refresh');

            // Clear current token and try to re-authenticate
            $this->token = null;
            $this->token_expiry = null;

            // Try with refresh token first, then full auth if needed
            $new_token = $this->authenticate(true);

            if (!is_wp_error($new_token)) {
                // Retry the request with new token
                return $this->api_request($endpoint, $method, $data, $retry_count + 1);
            }

            return new WP_Error('auth_expired', 'Authentication token expired and refresh failed');
        }

        // Handle other error status codes
        if ($status_code >= 400) {
            $body = json_decode(wp_remote_retrieve_body($response), true);
            $error_message = 'API request failed with status ' . $status_code;

            if (isset($body['errorOrValue']['error'])) {
                $error_message = $body['errorOrValue']['error'];
            }

            return new WP_Error('api_error', $error_message, array('status' => $status_code));
        }

        $body = wp_remote_retrieve_body($response);
        return json_decode($body, true);
    }

    /**
     * AJAX: Test connection
     */
    public function ajax_test_connection() {
        check_ajax_referer('aagaard_api_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        // Force a fresh authentication
        $result = $this->authenticate(true);

        if (is_wp_error($result)) {
            wp_send_json_error($result->get_error_message());
        } else {
            $expiry = $this->token_expiry ? date('Y-m-d H:i:s', $this->token_expiry) : 'Unknown';
            $refresh_expiry = $this->refresh_token_expiry ? date('Y-m-d H:i:s', $this->refresh_token_expiry) : 'Unknown';

            $message = 'Connection successful!<br>';
            $message .= 'Access Token expires: ' . $expiry . '<br>';
            $message .= 'Refresh Token expires: ' . $refresh_expiry;

            wp_send_json_success($message);
        }
    }

    /**
     * AJAX: Clear cached token
     */
    public function ajax_clear_token() {
        check_ajax_referer('aagaard_api_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        $this->clear_token_data();
        wp_send_json_success('Cached tokens cleared successfully. A new token will be generated on the next API request.');
    }
}

// Initialize plugin
function aagaard_sapera_api_init() {
    return Aagaard_Sapera_API::getInstance();
}
add_action('plugins_loaded', 'aagaard_sapera_api_init');

// Helper function for external use
function aagaard_api_request($endpoint, $method = 'GET', $data = array()) {
    $api = Aagaard_Sapera_API::getInstance();
    return $api->api_request($endpoint, $method, $data);
}

/**
 * Add custom cron schedule for 5-minute intervals
 */
function aagaard_api_custom_cron_schedules($schedules) {
    $schedules['aagaard_five_minutes'] = array(
        'interval' => 300, // 5 minutes in seconds
        'display'  => __('Every 5 Minutes (Aagaard API)', 'aagaard-sapera-api')
    );
    return $schedules;
}
add_filter('cron_schedules', 'aagaard_api_custom_cron_schedules');

/**
 * Activation hook
 */
function aagaard_api_activate() {
    // Set default API URL if not set
    if (!get_option('aagaard_api_url')) {
        update_option('aagaard_api_url', 'https://prod02shadow.cloudretailsystems.dk/api');
    }

    // Schedule the token refresh cron job
    if (!wp_next_scheduled('aagaard_token_refresh')) {
        wp_schedule_event(time(), 'aagaard_five_minutes', 'aagaard_token_refresh');
    }
}
register_activation_hook(__FILE__, 'aagaard_api_activate');

/**
 * Deactivation hook
 */
function aagaard_api_deactivate() {
    wp_clear_scheduled_hook('aagaard_token_refresh');
    delete_option('aagaard_api_token_data');
}
register_deactivation_hook(__FILE__, 'aagaard_api_deactivate');