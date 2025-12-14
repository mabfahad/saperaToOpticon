<?php

if (!defined('ABSPATH')) exit;


class Aagaard_API
{


    private $token_option = 'aagaard_api_token';


    public function __construct()
    {
        add_action('wp_ajax_aagaard_test_connection', [$this, 'ajax_test_connection']);
        add_action('wp_ajax_aagaard_clear_token', [$this, 'ajax_clear_token']);
    }


// Perform login request
    public function login()
    {
        $url = rtrim(get_option('aagaard_api_url'), '/') . '/auth/login';


        $response = wp_remote_post($url, [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => json_encode([
                'tenantDomain' => get_option('aagaard_tenant_domain'),
                'username' => get_option('aagaard_username'),
                'password' => get_option('aagaard_password')
            ]),
            'timeout' => 30
        ]);


        return Aagaard_Logger::response('LOGIN', $response);
    }


// Test API connection
    public function ajax_test_connection()
    {
        $result = $this->login();
        wp_send_json($result);
    }


// Clear cached token
    public function ajax_clear_token()
    {
        delete_option($this->token_option);
        wp_send_json(['success' => true, 'message' => 'Token removed']);
    }
}