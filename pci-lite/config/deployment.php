<?php
return [
    // Single explicitly trusted reverse proxy, never wildcard. Empty outside Compose.
    'trusted_proxy' => env('PCI_LITE_TRUSTED_PROXY'),
];
