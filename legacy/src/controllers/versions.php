<?php

echo json_encode([
    'aula-backend' => [
        // injected by docker build argument DOCKER_TAG
        'running' => getenv('APP_VERSION', 'unknown'),
        'latest' => 'TODO',
    ],
    'aula-frontend' => [
        // minimum FE version that is free of Backward Compatibility Breaking Changes
        // FE should refuse to work if its version is lower
        'minimum' => 'v1.12.0',
        // recommended FE version that supports all new features
        'recommended' => 'v1.12.0',
    ],
]);
