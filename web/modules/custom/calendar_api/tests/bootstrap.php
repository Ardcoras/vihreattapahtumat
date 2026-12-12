<?php
$root = dirname(__DIR__, 5);
$loader = require $root . '/vendor/autoload.php';
foreach (['redirect' => '/web/modules/contrib/redirect/src', 'path_alias' => '/web/core/modules/path_alias/src', 'key_auth' => '/web/modules/contrib/key_auth/src', 'calendar_api' => '/web/modules/custom/calendar_api/src', 'taxonomy' => '/web/core/modules/taxonomy/src', 'node' => '/web/core/modules/node/src', 'user' => '/web/core/modules/user/src', 'sqlite' => '/web/core/modules/sqlite/src', 'candidate_registration' => '/web/modules/custom/candidate_registration/src'] as $name => $path) {
  $loader->addPsr4('Drupal\\' . $name . '\\', $root . $path);
}
require_once $root . '/web/core/lib/Drupal.php';
require_once dirname(__DIR__) . '/calendar_api.install';
require_once dirname(__DIR__) . '/calendar_api.module';
