<?php

/*
 * Read-only Meta Catalog reference (Graph API GET only). Nothing is ever
 * created, updated or deleted in Meta. Disabled by default.
 * See docs/whatsapp-ai-knowledge-architecture.md.
 */
return [

    'access_token' => env('META_CATALOG_ACCESS_TOKEN'),
    'catalog_id' => env('META_CATALOG_ID'),
    'graph_api_version' => env('META_GRAPH_API_VERSION', 'v27.0'),
    'graph_base_url' => env('META_GRAPH_BASE_URL', 'https://graph.facebook.com'),

    'sync_enabled' => env('META_CATALOG_SYNC_ENABLED', false),
    'sync_interval_minutes' => (int) env('META_CATALOG_SYNC_INTERVAL_MINUTES', 60),

    'timeout_seconds' => (int) env('META_CATALOG_TIMEOUT', 20),
    'retries' => (int) env('META_CATALOG_RETRIES', 3),
    'page_size' => (int) env('META_CATALOG_PAGE_SIZE', 100),
    'max_pages' => (int) env('META_CATALOG_MAX_PAGES', 100),

    // Catalog prices older than this are not used as verified commercial data.
    'price_max_age_hours' => (int) env('META_CATALOG_PRICE_MAX_AGE_HOURS', 24),

    // Native WhatsApp catalog messages, sent through the direct Meta Cloud API
    // (config/meta_whatsapp.php). Must stay false until the messaging
    // credentials are verified and a controlled internal test delivery from
    // the Sales number succeeds.
    'send_enabled' => env('META_CATALOG_SEND_ENABLED', false),

    // Fallback link from a Meta Catalog item to an existing CRM product, used
    // only when the Website Catalog index has no entry for it. Key: the first
    // folder of the item's accretionaviation.com URL, whose file name must be
    // the retailer ID. Value: the exact CRM product name (products.product)
    // and the customer locations it serves. retailer_overrides wins for a
    // folder that holds two CRM products. Root-level items (charters, no
    // price) are deliberately absent: they stay unmapped and get no cards.
    // OWNER CONFIRMATION REQUIRED before META_CATALOG_SEND_ENABLED=true.
    'url_folder_map' => [
        'motor-yacht-goa' => ['product' => 'Yacht in Goa', 'cities' => ['goa']],
        'sail-yacht-mumbai' => ['product' => 'Yacht in Mumbai', 'cities' => ['mumbai']],
        'sail-yacht-chennai' => ['product' => 'Yacht in Chennai', 'cities' => ['chennai']],
        'speed-boat-from-mumbai' => ['product' => 'Speed Boat Mumbai', 'cities' => ['mumbai', 'alibaug', 'mandwa', 'elephanta']],
        'helicopter-joy-ride-in-mumbai' => ['product' => 'Helicopter Tour Mumbai', 'cities' => ['mumbai']],
        'private-plane-ride-in-mumbai' => ['product' => 'Plane Ride in Mumbai', 'cities' => ['mumbai']],
        'bangalore-helicopter-joyride' => ['product' => 'Helicopter Tour Bangalore', 'cities' => ['bangalore', 'bengaluru']],
        'helicopter-joyride-pune' => ['product' => 'Helicopter Joyride in Pune', 'cities' => ['pune']],
        'helicopter-ride-in-mussoorie' => ['product' => 'Helicopter Ride In Mussoorie', 'cities' => ['mussoorie']],
        'helicopter-ride-in-gangtok' => ['product' => 'Gangtok to Bagdogra / Bagdogra to Gangtok helicopter', 'cities' => ['gangtok', 'bagdogra']],
        'private-helicopter-from-indore-to-ujjain' => ['product' => 'Ujjain/Indore/Omkareshwar', 'cities' => ['indore', 'ujjain', 'omkareshwar']],
        'plane-ride-in-mundra' => ['product' => 'Mundra Plane Ride', 'cities' => ['mundra', 'rajkot', 'diu', 'vadodara']],
        'shirdi-darshan-by-plane' => ['product' => 'Mumbai Shirdi Mumbai', 'cities' => ['mumbai', 'shirdi']],
        'private-plane-joy-ride-in-hyderabad' => ['product' => 'Private Plane Tour Hyderabad ( Nagarjuna Sagar)', 'cities' => ['hyderabad']],
        'sightseeing-plane-ride-surat' => ['product' => 'Private Plane Tour Surat', 'cities' => ['surat']],
        'hotairballoontour' => ['product' => 'Hot Air Balloon', 'cities' => ['jaipur']],
        'vaishno-devi-helicopter-booking' => ['product' => 'Vaishnodevi Yatra', 'cities' => ['vaishno devi', 'vaishnodevi', 'katra']],
        'chardham-yatra-by-helicopter-package' => ['product' => 'Chardham Yatra by Helicopter', 'cities' => ['chardham', 'char dham']],
    ],
    'retailer_overrides' => [
        'dodham-yatra-in-helicopter' => ['product' => 'Do Dham Yatra by Helicopter', 'cities' => ['do dham', 'dodham']],
    ],

    'product_fields' => [
        'id', 'retailer_id', 'name', 'description', 'price', 'sale_price', 'currency',
        'availability', 'image_url', 'url', 'brand', 'category', 'product_type',
        'visibility', 'review_status', 'custom_label_0', 'custom_label_1',
        'custom_label_2', 'custom_label_3', 'custom_label_4',
    ],
];
