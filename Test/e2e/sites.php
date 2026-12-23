<?php

/** Every site of the test. GET /_set?host=shop.sites.example&status=502 changes what one of them answers. */
$file = '/tmp/' . preg_replace('/[^a-z.]/', '', parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/_set' ? $_GET['host'] : strtok($_SERVER['HTTP_HOST'], ':'));
if (str_starts_with($_SERVER['REQUEST_URI'], '/_set')) {
    file_put_contents($file, (int) $_GET['status']);
    exit('ok');
}
http_response_code(is_file($file) ? (int) file_get_contents($file) : (str_starts_with($_SERVER['HTTP_HOST'], 'members.') ? 403 : 200));
echo '<title>A site</title><p>Welcome</p>';
