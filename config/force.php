<?php

declare(strict_types=1);

return [
    'supabase_url' => env('SUPABASE_URL', 'https://nnhfynhgyikaimconqwr.supabase.co'),
    'publishable_key' => env('SUPABASE_PUBLISHABLE_KEY'),
    'customer_cancellation_enabled' => env('CUSTOMER_CANCELLATION_ENABLED', false),
];
