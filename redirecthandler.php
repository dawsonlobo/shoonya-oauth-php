<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use MongoDB\Client;
use MongoDB\BSON\ObjectId;
use MongoDB\Exception\Exception as MongoException;

// ---------------------------------------------------------
// Configuration
// ---------------------------------------------------------


declare(strict_types=1);

$configPath = PHP_OS_FAMILY === 'Windows'
    ? '/private/config.php'
    : '/home/YOUR_CPANEL_USER/private/config.php';

$config = require_once $configPath;
$mongoUri = $config['mongodb']['uri'];
$databaseName = $config['mongodb']['database'];
$collectionName = $config['mongodb']['collection'];

if (!$mongoUri || !$databaseName || !$collectionName) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Server configuration error',
    ]);
    exit;
}

// ---------------------------------------------------------
// Response helper
// ---------------------------------------------------------

function respond(int $statusCode, string $message, array $extra = []): never
{
    http_response_code($statusCode);

    header('Content-Type: application/json');

    echo json_encode(array_merge([
        'success' => $statusCode >= 200 && $statusCode < 300,
        'message' => $message,
    ], $extra));

    exit;
}

// ---------------------------------------------------------
// Only allow GET requests
// ---------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    respond(405, 'Method not allowed');
}

// ---------------------------------------------------------
// Validate code
// ---------------------------------------------------------

$code = $_GET['code'] ?? null;

if (!is_string($code)) {
    respond(400, 'Code is required');
}

// 10-50 characters
$codeLength = strlen($code);

if ($codeLength < 10 || $codeLength > 50) {
    respond(400, 'Code must be between 10 and 50 characters');
}

// ---------------------------------------------------------
// Get request IP
// ---------------------------------------------------------

$requestIp = $_SERVER['REMOTE_ADDR'] ?? null;

if (!$requestIp) {
    respond(400, 'Unable to determine request IP');
}

// ---------------------------------------------------------
// MongoDB
// ---------------------------------------------------------

try {
    $client = new Client($mongoUri);

    $collection = $client
        ->selectDatabase($databaseName)
        ->selectCollection($collectionName);

    // -----------------------------------------------------
    // Find latest initiated document
    // -----------------------------------------------------

    $document = $collection->findOne(
        [
            'status' => 'initiated',
        ],
        [
            'sort' => [
                'createdAt' => -1,
            ],
        ]
    );

    if ($document === null) {
        respond(404, 'No initiated document found');
    }

    // -----------------------------------------------------
    // Check IP
    // -----------------------------------------------------

    $documentIp = $document['ip'] ?? null;

    if (!$documentIp || !hash_equals((string) $documentIp, $requestIp)) {
        respond(403, 'IP address does not match');
    }

    // -----------------------------------------------------
    // Update the same document
    //
    // Re-check status and IP in the update filter so that
    // another request cannot update the document after its
    // state has changed between findOne() and updateOne().
    // -----------------------------------------------------

    $updateResult = $collection->updateOne(
        [
            '_id' => $document['_id'],
            'status' => 'initiated',
            'ip' => $requestIp,
        ],
        [
            '$set' => [
                'code' => $code,
                'status' => 'completed',
            ],
        ]
    );

    if ($updateResult->getModifiedCount() !== 1) {
        respond(409, 'Document could not be updated');
    }

    respond(200, 'Code updated successfully');

} catch (MongoException $e) {

    // Log the real error server-side.
    error_log('MongoDB error: ' . $e->getMessage());

    // Do not expose database credentials or internal
    // MongoDB error details to the client.
    respond(500, 'Database error');

} catch (Throwable $e) {

    error_log('Unexpected error: ' . $e->getMessage());

    respond(500, 'Internal server error');
}