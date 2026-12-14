<?php
session_start();

include '../includes/session_manager.php';
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['logged_in']) || $_SESSION['role'] !== 'External_Admin') {
    header("Location: ../admin_login.php");
    exit();
}

include '../includes/db_connect.php';
include '../includes/header.php';
include '../includes/external_sidebar.php';

$manage_apps_mode = 'external';
include '../includes/manage_applications_view.php';
include '../includes/footer.php';
