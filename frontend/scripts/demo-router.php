<?php
$backend=dirname(__DIR__,2).'/backend';
require $backend.'/vendor/autoload.php';
$app=require $backend.'/bootstrap/app.php';
$app->useStoragePath(getenv('LARAVEL_STORAGE_PATH'));
$app->handleRequest(Illuminate\Http\Request::capture());
