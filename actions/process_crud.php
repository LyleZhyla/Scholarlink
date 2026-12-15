<?php
session_start();
require '../includes/db_connect.php';
require_once '../includes/application_lifecycle.php';
require_once '../includes/appeals.php';
require_once '../includes/application_authority.php';
require_once '../includes/approval_workflow.php';
require_once '../includes/scholarship_config_versions.php';
require_once '../includes/evaluation_conflicts.php';
require_once '../includes/scoring_rubrics.php';

// Using require_once to ensure the function is defined and paths are correct
if (file_exists('../includes/email_config.php')) {
    require_once '../includes/email_config.php';
}

// Security: Check if user is logged in
if (!isset($_SESSION['logged_in'])) {
    header("Location: ../admin_login.php");
    exit();
}

$module = $_POST['module'] ?? '';
$action = $_POST['action'] ?? '';

// ==========================================
// ROLE GUARD: Each module/action is only allowed for the roles that use it
// ==========================================
$all_admins = ['Internal_Admin', 'External_Admin', 'Super_Admin'];
$allowed_roles = [
    'student_apply'     => ['Student'],
    'student_documents' => ['Student'],
    'requirements'      => ['Student'],
    'scholarships'      => ['External_Admin', 'Super_Admin'],
    'verification'      => $all_admins,
    'notifications'     => $all_admins,
    'super_admin'       => ['Super_Admin'],
    'admin_actions'     => ['Internal_Admin', 'Super_Admin'],
    'logs'              => ['Super_Admin'],
    'security'          => ['Super_Admin'],
    'academic_terms'    => ['Internal_Admin'],
    'renewals'          => ['Internal_Admin', 'Super_Admin'],
    'applications'      => [
        'score'              => ['External_Admin', 'Super_Admin'],
        'update_status'      => $all_admins,
        'bulk_update_status' => $all_admins,
        'final_decision'     => $all_admins,
    ],
    'users'             => [
        'create'         => ['Super_Admin'],
        'toggle_archive' => ['Super_Admin'],
        'bulk_status'    => ['Super_Admin'],
        'send_reset'     => ['Super_Admin'],
        'update_gwa'     => ['Internal_Admin', 'Super_Admin'],
    ],
];

$roles = $allowed_roles[$module] ?? [];
if ($roles && !array_is_list($roles)) {
    $roles = $roles[$action] ?? [];
}

if (!in_array($_SESSION['role'] ?? '', $roles, true)) {
    $_SESSION['error'] = "Unauthorized action.";
    header("Location: " . (($_SESSION['role'] ?? '') === 'Student' ? '../student_login.php' : '../admin_login.php'));
    exit();
}

// ✨ DECISION AUTHORITY: internally funded scholarships are decided by the OSSD (Internal Admin),
// externally funded ones only by the provider account that created them (see application_authority.php)
if ($module === 'applications' && in_array($action, ['score', 'update_status', 'final_decision'], true)) {
    $decision_app_id=(int)($_POST['id'] ?? $_POST['application_id'] ?? 0);
    if($action==='score'){
        if(!canEvaluateApplication($pdo,$decision_app_id,$_SESSION['role']??'',(int)($_SESSION['user_id']??0))){$_SESSION['error']='This application is assigned to another evaluator or awaiting reassignment.';header('Location: '.(($_SESSION['role']??'')==='External_Admin'?'../external_admin/score.php':'../super_admin/manage_applications.php'));exit;}
    }else requireApplicationAuthority($pdo,$decision_app_id,'../admin_login.php');
}

define('PROCESS_CRUD_ROUTER', true);

$module_handlers = [
    'student_apply'     => 'student_apply.php',
    'student_documents' => 'student_apply.php',
    'requirements'      => 'student_apply.php',
    'applications'      => 'applications.php',
    'verification'      => 'applications.php',
    'scholarships'      => 'scholarships.php',
    'users'             => 'users.php',
    'super_admin'       => 'admin_ops.php',
    'admin_actions'     => 'admin_ops.php',
    'notifications'     => 'admin_ops.php',
    'logs'              => 'admin_ops.php',
    'security'          => 'admin_ops.php',
    'academic_terms'    => 'academic_renewals.php',
    'renewals'          => 'academic_renewals.php',
];

if (isset($module_handlers[$module])) {
    require __DIR__ . '/crud/' . $module_handlers[$module];
}
