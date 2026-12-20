<?php

/*
|--------------------------------------------------------------------------
| Presentation Edition Feature Switches (#2411)
|--------------------------------------------------------------------------
|
| Health Dashboard ships a presentation edition in which Tickets and Zabbix
| are absent from the demo experience and from web/API access. The modules'
| code, migrations, tables, permissions and configuration are kept intact so
| a deployment can re-enable them by setting the matching environment flag
| to true and clearing config cache (`php artisan config:clear`).
|
| Disabled features fail closed with a normal 404. Keep the default here
| false for the preview edition; set FEATURE_TICKETS=true /
| FEATURE_ZABBIX=true in the deployment environment to re-enable a module.
|
*/

return [
    'tickets' => (bool) env('FEATURE_TICKETS', false),
    'zabbix' => (bool) env('FEATURE_ZABBIX', false),
];
