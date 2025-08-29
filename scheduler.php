<?php
require_once 'vendor/autoload.php';
require_once 'config.php';
require_once 'functions.php';

// Add lock file mechanism to prevent overlapping executions
$lockFile = 'scheduler.lock';
if (file_exists($lockFile)) {
    // Check if lock is stale (older than 1 hour)
    if (time() - filemtime($lockFile) > 3600) {
        unlink($lockFile);
    } else {
        logError("Scheduler already running");
        exit(0);
    }
}

// Create lock file
file_put_contents($lockFile, getmypid());

try {
    // Database connection
    try {
        $pdo = new PDO("mysql:host=$host;dbname=$dbname", $username, $password);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $e) {
        logError("Connection failed: " . $e->getMessage());
        exit(1);
    }

    // Google API Client Setup
    try {
        $client = new Google_Client();
        $client->setApplicationName('Job Poster');
        $client->setScopes(Google_Service_Blogger::BLOGGER);
        $client->setAuthConfig('client_secret.json');
        $client->setAccessType('offline');

        // Load previously saved access token
        if (file_exists('token.json')) {
            $accessToken = json_decode(file_get_contents('token.json'), true);
            $client->setAccessToken($accessToken);
        }

        // Refresh token if expired
        if ($client->isAccessTokenExpired()) {
            if ($client->getRefreshToken()) {
                $client->fetchAccessTokenWithRefreshToken($client->getRefreshToken());
                file_put_contents('token.json', json_encode($client->getAccessToken()));
            } else {
                logError("Access token expired and no refresh token available.");
                exit(1);
            }
        }
    } catch (Exception $e) {
        logError("Google API setup failed: " . $e->getMessage());
        exit(1);
    }

    // Execute scheduling
    try {
        global $blogId;
        $result = scheduleAllPosts($pdo, $client);
        logSuccess($result['message']);
        echo $result['message'];
    } catch (Exception $e) {
        logError("Scheduler execution failed: " . $e->getMessage());
        echo "Error: Scheduler execution failed. Check logs.";
    }
} finally {
    // Remove lock file
    if (file_exists($lockFile)) {
        unlink($lockFile);
    }
}
?>