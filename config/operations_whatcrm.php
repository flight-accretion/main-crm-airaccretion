<?php

return [
    'webhook_token' => env('OPERATIONS_WHATSAPP_WEBHOOK_TOKEN'),

    'send_message_url' => env(
        'OPERATIONS_WHATSAPP_SEND_URL',
        'https://web.airaccretion.com/api/v1/send-message'
    ),

    // Operations credentials only. Never fall back to Sales.
    'send_message_token' => env(
        'OPERATIONS_WHATSAPP_SEND_TOKEN',
        env('OPERATIONS_WHATSAPP_API_KEY')
    ),
];