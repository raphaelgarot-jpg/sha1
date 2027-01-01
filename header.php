<!DOCTYPE html>
<?php
error_reporting(0);
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);

if (session_status() === PHP_SESSION_NONE) { session_start(); }

require_once("core/functions.php");

$config_path = 'config/home_structure.conf';
if (!file_exists($config_path)) {
    die("Erreur : Fichier de configuration introuvable dans $config_path");
}
$rooms = parse_ini_file($config_path, true);
?>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="A.S.H.E.S.">
    <link rel="apple-touch-icon" href="/assets/img/favicon.png">
    <link rel="apple-touch-icon-precomposed" href="/assets/img/favicon.png">
    <link rel="manifest" href="/manifest.json">
    <title>A.S.H.E.S. v0.8</title>

    <link rel="icon" type="image/png" href="/assets/img/favicon.png">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">

    <script src="core/functions.js?v=<?= filemtime(__DIR__ . '/core/functions.js') ?>"></script>
</head>
<body>

<div class="backdrop" aria-hidden="true"></div>

<?php include("menu.php"); ?>

<header class="sha-header">
    <div class="header-title"><span class="phoenix" aria-hidden="true"></span><span class="ashes-glossary"><b>A.S.H.E.S. V0.8</b></span></div>
    <button type="button" class="burger" onclick="toggleSHA()" aria-label="Ouvrir le menu" aria-haspopup="dialog">☰</button>
</header>

<main class="container">