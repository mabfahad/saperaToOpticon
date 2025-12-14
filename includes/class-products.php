<?php
if (!defined('ABSPATH')) {
    exit;
}

class Aagaard_Products {

    private $api;
    private $search_tags;

    public function __construct() {
        $this->api = Aagaard_Sapera_API::getInstance();
        $this->search_tags = new Aagaard_SearchTags();
    }

    /**
     * Get products using ALL search tags
     */
    public function get_products_by_all_search_tags($offset = 0, $count = 100) {

        $tag_ids = $this->search_tags->getSearchTags();

        $body = array(
            "searchTagIds" => array(
                "value" => $tag_ids
            ),
            "offset" => $offset,
            "count" => $count,
            "includeOverallEntryCount" => true,
            "sortInfo" => array(
                array(
                    "property" => 1,
                    "sortDirection" => 1
                )
            )
        );

        return $this->api->api_request(
            'inventory/product/getproductpage',
            'POST',
            $body
        );
    }
}
