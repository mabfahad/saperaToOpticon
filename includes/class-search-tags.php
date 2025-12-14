<?php

if (!defined('ABSPATH')) {
    exit; // Prevent direct access if used in WordPress
}

class Aagaard_SearchTags {

    private $apiUrl = 'https://prod02shadow.cloudretailsystems.dk/api/inventory/searchtag/getallsearchtags';
    private $bearerToken;
    private $page = 1;
    private $pageSize = 100;

    public function __construct() {
        $token_data = get_option('aagaard_api_token_data');
        $token = isset($token_data['token']) ? $token_data['token'] : null;

        // Remove "Bearer " prefix if it exists
        if ($token) {
            $token = preg_replace('/^Bearer\s+/i', '', $token);
        }
        $this->bearerToken = $token;
    }

    /**
     * Fetch search tags from API
     */
    public function getSearchTags($searchTerm = '') {
        $payload = json_encode([
            'searchTerm' => $searchTerm,
            'page' => $this->page,
            'pageSize' => $this->pageSize
        ]);

        $curl = curl_init();

        curl_setopt_array($curl, [
            CURLOPT_URL => $this->apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Authorization: Bearer ' . $this->bearerToken
            ],
        ]);

        $response = curl_exec($curl);
        $error = curl_error($curl);
        curl_close($curl);

        if ($error) {
            return [
                'success' => false,
                'error' => $error
            ];
        }

        $decoded = json_decode($response, true);

        $allTags = [];
        $decoded = $decoded['errorOrValue']['value'];
        foreach ($decoded as $tag) {
            $allTags[] = $tag['id'];
        }
        return $allTags;
    }
}