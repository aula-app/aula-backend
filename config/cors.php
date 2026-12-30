<?php

return [
    'paths' => ['api/*', 'public/*'],
    'allowed_methods'   => ['GET','HEAD','OPTIONS','POST','PUT','PATCH','DELETE'],
    'allowed_origins'   => ['*'],
    'allowed_origins_patterns' => [ ],
    'allowed_headers'   => ['DNT','User-Agent','X-Requested-With','If-Modified-Since','Cache-Control','Content-Type','Range','Referer','Authorization','User-Agent','Aula-Instance-Code','Aula-Frontend-Version'],
    'exposed_headers'   => ['Authorization','Content-Length','Content-Range','Content-Type','Referer','User-Agent'],
    'max_age'           => 3600,
    'supports_credentials' => true,
];
