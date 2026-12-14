<?php
session_start();

include '../includes/session_manager.php';
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['logged_in']) || !in_array($_SESSION['role'], ['External_Admin', 'Super_Admin'], true)) {
    header("Location: ../admin_login.php");
    exit();
}

$is_super_admin = ($_SESSION['role'] === 'Super_Admin');
include '../includes/db_connect.php';
include '../includes/header.php';
if ($is_super_admin) {
    include file_exists('../includes/super_sidebar.php') ? '../includes/super_sidebar.php' : '../includes/super_admin_sidebar.php';
} else {
    include '../includes/external_sidebar.php';
}

$manage_apps_mode = $is_super_admin ? 'super' : 'external';
include '../includes/manage_applications_view.php';
include '../includes/footer.php';
