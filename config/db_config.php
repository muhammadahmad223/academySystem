<?php

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// Laragon's default local MySQL account is root with no password. Override
// these values with environment variables when using a different setup.
$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('DB_PORT') ?: 3306);
$dbname = getenv('DB_NAME') ?: 'academysystem';
$username = getenv('DB_USERNAME') ?: 'root';
$password = getenv('DB_PASSWORD') ?: '';

if ($dbname === '') {
    http_response_code(500);
    exit('Database configuration error: set DB_NAME to the name of your academy database.');
}

try {

    $conn = new mysqli($host, $username, $password, $dbname, $port);

    $conn->set_charset("utf8mb4");

} catch (mysqli_sql_exception $e) {

    error_log("Database Error: " . $e->getMessage());

    http_response_code(500);
    exit("Database connection failed. Check DB_HOST, DB_PORT, DB_NAME, DB_USERNAME, and DB_PASSWORD.");

}
