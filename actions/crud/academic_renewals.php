<?php
if (!defined('PROCESS_CRUD_ROUTER')) { http_response_code(403); exit('Forbidden'); }

// ✨ ACADEMIC TERMS & MASS RENEWAL MODULE
if (isset($_POST['module']) && $_POST['module'] === 'academic_terms') {
    if (isset($_POST['action']) && $_POST['action'] === 'start_new_term') {
        $term_name = trim($_POST['term_name']);

        try {
            $pdo->beginTransaction();

            // 1. End current active term
            $pdo->query("UPDATE academic_terms SET Status = 'Ended', EndDate = CURRENT_DATE() WHERE Status = 'Active'");

            // 2. Insert new term
            $stmt = $pdo->prepare("INSERT INTO academic_terms (TermName, Status, StartDate) VALUES (?, 'Active', CURRENT_DATE())");
            $stmt->execute([$term_name]);
            $new_term_id = $pdo->lastInsertId();

            // 3. ✨ REVERT SCHOLARS TO PENDING & GENERATE RENEWAL FORMS
            $scholars_stmt = $pdo->query("SELECT ApplicationID, UserID FROM application WHERE Status = 'Approved'");
            $scholars = $scholars_stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($scholars)) {
                $insert_renewal = $pdo->prepare("INSERT INTO scholar_renewals (ApplicationID, UserID, TermID, Status) VALUES (?, ?, ?, 'Pending_Submission')");
                $update_app = $pdo->prepare("UPDATE application SET Status = 'Pending' WHERE ApplicationID = ?");

                foreach ($scholars as $s) {
                    // Create the wall block
                    $insert_renewal->execute([$s['ApplicationID'], $s['UserID'], $new_term_id]);
                    // Revert the main application status back to Pending
                    $update_app->execute([$s['ApplicationID']]);
                }
            }

            $pdo->commit();
            $_SESSION['success'] = "New semester started! " . count($scholars) . " scholars have been reverted to 'Pending' for verification.";
            header("Location: ../internal_admin/dashboard.php");
            exit();

        } catch (PDOException $e) {
            $pdo->rollBack();
            die("Mass Renewal Error: " . $e->getMessage());
        }
    }
}

// ✨ RENEWAL DECISION MODULE WITH EMAIL NOTIFICATION
if (isset($_POST['module']) && $_POST['module'] === 'renewals') {
    if (isset($_POST['action']) && $_POST['action'] === 'admin_decision') {
        $renewal_id = $_POST['renewal_id'];
        $decision = $_POST['decision']; // 'Renewed', 'Appeal_Requested', or 'Dropped'
        $admin_notes = $_POST['admin_notes'] ?? '';

        $renewals_page = ($_SESSION['role'] === 'Super_Admin' ? '../super_admin/' : '../internal_admin/') . 'manage_renewals.php';
        if (!in_array($decision, ['Renewed', 'Appeal_Requested', 'Dropped'], true)) {
            $_SESSION['error'] = "Invalid renewal decision.";
            header("Location: $renewals_page");
            exit();
        }

        if (($_SESSION['role'] ?? '') === 'Internal_Admin') {
            $ren_app = $pdo->prepare("SELECT ApplicationID FROM scholar_renewals WHERE RenewalID = ?");
            $ren_app->execute([$renewal_id]);
            $ren_app_id = (int) $ren_app->fetchColumn();
            $authority = $ren_app_id > 0 ? getApplicationAuthority($pdo, $ren_app_id) : null;
            if (!$authority || !canDecideApplication($authority, 'Internal_Admin', $_SESSION['user_id'])) {
                $_SESSION['error'] = "You do not have authority to decide renewals for this scholarship.";
                header("Location: $renewals_page");
                exit();
            }
        }

        try {
            // 1. I-update ang database
            $stmt = $pdo->prepare("
                UPDATE scholar_renewals 
                SET Status = ?, AdminNotes = ?, AdminDecisionDate = CURRENT_TIMESTAMP 
                WHERE RenewalID = ?
            ");
            $stmt->execute([$decision, $admin_notes, $renewal_id]);

            // ✨ Renewed: the scholar stays Approved (older semesters set them to Pending), and gets this semester's benefit
            $benefit_added = null;
            if ($decision === 'Renewed') {
                $pdo->prepare("
                    UPDATE application SET Status = 'Approved'
                    WHERE ApplicationID = (SELECT ApplicationID FROM scholar_renewals WHERE RenewalID = ?)
                ")->execute([$renewal_id]);
                require_once dirname(__DIR__, 2) . '/includes/semester.php';
                $benefit_added = addSemesterBenefit($pdo, (int) $renewal_id, (int) $_SESSION['user_id']);
            }
            logAudit($pdo, $_SESSION['user_id'], 'Renewal Decided', "Renewal #$renewal_id: " . str_replace('_', ' ', $decision));
            $emailed = null;

            // 2. Kunin ang detalye ng estudyante para sa Email
            $user_stmt = $pdo->prepare("
                SELECT u.Email, u.FirstName, u.LastName, s.Name as ScholarshipName 
                FROM scholar_renewals sr
                JOIN users u ON sr.UserID = u.UserID
                JOIN application a ON sr.ApplicationID = a.ApplicationID
                JOIN scholarship s ON a.ScholarshipID = s.ScholarshipID
                WHERE sr.RenewalID = ?
            ");
            $user_stmt->execute([$renewal_id]);
            $student = $user_stmt->fetch(PDO::FETCH_ASSOC);

            // 3. I-setup at I-send ang Email kung may nakuhang data
            if ($student && !empty($student['Email'])) {
                $to = $student['Email'];
                $scholarship_name = htmlspecialchars($student['ScholarshipName'], ENT_QUOTES, 'UTF-8');
                $first_name = htmlspecialchars($student['FirstName'], ENT_QUOTES, 'UTF-8');
                $admin_notes = nl2br(htmlspecialchars((string) $admin_notes, ENT_QUOTES, 'UTF-8'));
                
                // Dynamic content base sa admin decision
                if ($decision === 'Renewed') {
                    $subject = "🎉 Congratulations! Your Scholarship is Renewed";
                    $message_body = "We are pleased to inform you that your <strong>{$scholarship_name}</strong> has been successfully renewed for this academic term. Keep up the excellent work!";
                } elseif ($decision === 'Appeal_Requested') {
                    $subject = "⚠️ Action Required: Letter of Appeal Needed";
                    $message_body = "The OSSD requires further explanation regarding your academic performance for the <strong>{$scholarship_name}</strong>. <br><br><strong>Admin Note:</strong> {$admin_notes}<br><br>Please log in to your ScholarLink portal to submit your formal Letter of Appeal.";
                } else { 
                    $subject = "❌ Notice: Scholarship Dropped";
                    $message_body = "We regret to inform you that your <strong>{$scholarship_name}</strong> has been dropped for this academic term. <br><br><strong>Reason:</strong> {$admin_notes}<br><br>We wish you the best in your future endeavors.";
                }

                // Clean HTML Email Template
                $html_message = "
                <html>
                <body style='font-family: Arial, sans-serif; color: #333; line-height: 1.6; background-color: #f8fafc; padding: 20px;'>
                    <div style='max-width: 600px; margin: 0 auto; background: #ffffff; padding: 30px; border-radius: 12px; border: 1px solid #e2e8f0;'>
                        <h2 style='color: #0f172a; margin-top: 0;'>Hello {$first_name},</h2>
                        <p style='font-size: 15px; color: #475569;'>{$message_body}</p>
                        <br>
                        <hr style='border: none; border-top: 1px solid #f1f5f9; margin: 20px 0;'>
                        <p style='font-size: 11px; color: #94a3b8; margin-bottom: 0;'>This is an automated message from the ScholarLink System. Please do not reply directly to this email.</p>
                    </div>
                </body>
                </html>
                ";

                // Sent with ScholarLink's email settings (.env); a failure is reported, never claimed as sent
                require_once dirname(__DIR__, 2) . '/includes/email_config.php';
                $emailed = sendRenewalDecisionEmail($to, $first_name, $subject, $html_message);
            }
            $notice = $pdo->prepare("INSERT INTO notifications (UserID, Title, Message, Type) SELECT UserID, ?, ?, ? FROM scholar_renewals WHERE RenewalID = ?");
            $notice->execute(['Renewal: ' . str_replace('_', ' ', $decision),
                $decision === 'Renewed' ? 'Your scholarship was renewed for this semester.' . ($benefit_added ? ' PHP ' . number_format($benefit_added, 2) . ' was added to your benefits.' : '')
                    : ($decision === 'Appeal_Requested' ? 'The OSSD asks for a letter of appeal. Open Renewal to send it.' : 'Your scholarship was not renewed this semester. See Renewal for the reason.'),
                $decision === 'Renewed' ? 'success' : 'warning', $renewal_id]);

            $_SESSION['success'] = 'Decision saved.' . ($benefit_added ? ' ₱' . number_format($benefit_added, 2) . " for this semester was added to the scholar's benefits." : '')
                . ($emailed === true ? " {$student['FirstName']} was emailed and notified in the portal."
                    : ($emailed === false ? " {$student['FirstName']} was notified in the portal, but the email could not be sent (check the email settings)." : ' The scholar was notified in the portal.'));
            header("Location: $renewals_page");
            exit();

        } catch (PDOException $e) {
            die("Error updating renewal: " . $e->getMessage());
        }
    }
}
