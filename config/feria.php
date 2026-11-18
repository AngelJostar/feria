<?php

$document = file_get_contents(resource_path('data/fee-policy.json'));

return [
    'node_binary' => env('FERIA_NODE_BINARY', 'node'),
    'policy' => json_decode($document, true, 512, JSON_THROW_ON_ERROR),
    'policy_document' => $document,
];
