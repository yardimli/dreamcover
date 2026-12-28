<?php

return [
    'enabled' => env('VOICE_STUDIO_ENABLED', false),
    'worker_hash' => env('VOICE_WORKER_SHA256'),
    'speakers' => ['Ryan', 'Aiden', 'Vivian', 'Serena', 'Uncle_Fu', 'Dylan', 'Eric', 'Ono_Anna', 'Sohee'],
    'languages' => ['Auto', 'English', 'Chinese', 'Japanese', 'Korean', 'German', 'French', 'Spanish', 'Italian', 'Portuguese', 'Russian'],
];
