<?php

declare(strict_types=1);

// Every request to PHP's built-in web server, started by `qa-impact dashboard`, comes here.

use QaImpact\Dashboard\Dashboard;
use QaImpact\Dashboard\RunSettings;
use QaImpact\Dashboard\Response;
use QaImpact\Store\ReportStore;
use QaImpact\TestCases\Settings;

// The tool's own vendor/ (checkout, create-project, Docker image), or the project's when installed as a dependency.
foreach ([__DIR__ . '/../../vendor/autoload.php', __DIR__ . '/../../../../autoload.php'] as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        break;
    }
}

try {
    $store = ReportStore::open((string) getenv('QA_IMPACT_STORE'));
    $headers = [];
    foreach (['host' => 'HTTP_HOST', 'origin' => 'HTTP_ORIGIN', 'sec-fetch-site' => 'HTTP_SEC_FETCH_SITE'] as $name => $key) {
        if (isset($_SERVER[$key]) && \is_string($_SERVER[$key])) {
            $headers[$name] = $_SERVER[$key];
        }
    }
    $response = (new Dashboard($store, Settings::fromEnvironment(), runs: RunSettings::fromEnvironment()))->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string) ($_SERVER['REQUEST_URI'] ?? '/'), $_POST, $headers);
} catch (Throwable $e) {
    error_log('QA Impact dashboard: ' . $e->getMessage());
    $response = new Response(500, "The dashboard could not read the report store. See the dashboard's log.\n", 'text/plain; charset=utf-8');
}

http_response_code($response->status);
foreach ($response->allHeaders() as $name => $value) {
    header($name . ': ' . $value);
}
if ('HEAD' !== ($_SERVER['REQUEST_METHOD'] ?? 'GET')) {
    echo $response->body;
}

return true;
