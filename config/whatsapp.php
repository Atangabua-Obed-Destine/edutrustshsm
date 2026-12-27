<?php

return [
    // Meta's WhatsApp Business Platform (Cloud API). The school's own number,
    // token and choices are kept in the database, set on the WhatsApp settings
    // screen; only what is the same for every school is here.
    'graph' => env('WHATSAPP_GRAPH', 'https://graph.facebook.com'),
    'version' => env('WHATSAPP_API_VERSION', 'v27.0'),

    // How many messages one run of whatsapp:work may send.
    'per_run' => (int) env('WHATSAPP_PER_RUN', 60),

    // A system for practice or training: everything can be tried, the lists,
    // the settings, the words, and nothing is ever handed to WhatsApp.
    'practice' => (bool) env('WHATSAPP_PRACTICE', false),
];
