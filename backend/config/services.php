<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    */

    'line' => [
        'channel_access_token' => env('LINE_CHANNEL_ACCESS_TOKEN'),
        'channel_secret'       => env('LINE_CHANNEL_SECRET'),
        'liff_id'              => env('LINE_LIFF_ID'),
    ],

    // #6468: reads a sentence the home-page assistant's rules did not. No key = off. See docs/REF_ASSISTANT_MODEL.md.
    'openai' => [
        'assistant_pilot'  => env('OPENAI_ASSISTANT_PILOT', ''), // #6468 opt-in pairs, empty = rules only
        'key'              => env('OPENAI_API_KEY'),
        'model'            => env('OPENAI_MODEL', 'gpt-6-luna'), // must accept reasoning effort "none" and Structured Outputs
        'timeout'          => (int) env('OPENAI_TIMEOUT_SECONDS', 6),
        'monthly_requests' => (int) env('OPENAI_MONTHLY_REQUESTS', 1000), // all campuses together
        'monthly_tokens'   => (int) env('OPENAI_MONTHLY_TOKENS', 1000000),
    ],

];
