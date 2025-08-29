<?php
session_start();
require_once 'vendor/autoload.php';
require_once 'config.php';

$client = new Google_Client();
$client->setAuthConfig('client_secret.json');
$client->setRedirectUri('http://localhost/job-poster/oauth2callback.php');

if (isset($_GET['code'])) {
    $token = $client->fetchAccessTokenWithAuthCode($_GET['code']);
    $_SESSION['access_token'] = $token;
    file_put_contents('token.json', json_encode($token));
    header('Location: index.php');
    exit();
}
?>