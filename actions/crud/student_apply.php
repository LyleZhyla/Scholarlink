<?php
if (!defined('PROCESS_CRUD_ROUTER')) { http_response_code(403); exit('Forbidden'); }

// ==========================================
// MODULE: STUDENT APPLICATIONS (100% DYNAMIC)
// ==========================================
if ($module === 'student_apply') {
    $user_id = $_SESSION['user_id'];

    // Save an incomplete application without entering the review queue.
    if ($action === 'save_draft') {
        $scholarship_id = (int) ($_POST['scholarship_id'] ?? 0);
        $app_id = (int) ($_POST['application_id'] ?? 0);
        try {
            $pdo->beginTransaction();
            $deadline = $pdo->prepare("SELECT Deadline FROM scholarship WHERE ScholarshipID = ? AND Status = 'Active'");
            $deadline->execute([$scholarship_id]);
            $deadline_date = $deadline->fetchColumn();
            if (!$deadline_date || strtotime($deadline_date) < strtotime(date('Y-m-d'))) throw new RuntimeException('This scholarship is no longer accepting applications.');
            if ($blocker = applicationBlocker($pdo, $scholarship_id, (int) $user_id)) throw new RuntimeException($blocker);
            if ($app_id) {
                $owned = $pdo->prepare("SELECT ApplicationID FROM application WHERE ApplicationID = ? AND UserID = ? AND ScholarshipID = ? AND Status = 'Draft'");
                $owned->execute([$app_id, $user_id, $scholarship_id]);
                if (!$owned->fetchColumn()) throw new RuntimeException('This draft is no longer editable.');
                $pdo->prepare("UPDATE application SET GPA = ?, LastSavedAt = NOW() WHERE ApplicationID = ?")
                    ->execute([verifiedStudentGwa($pdo, (int) $user_id), $app_id]);
            } else {
                $duplicate = $pdo->prepare("SELECT ApplicationID FROM application WHERE UserID = ? AND ScholarshipID = ?");
                $duplicate->execute([$user_id, $scholarship_id]);
                if ($duplicate->fetchColumn()) throw new RuntimeException('You already have an application for this scholarship.');
                $pdo->prepare("INSERT INTO application (UserID, ScholarshipID, Status, DateSubmitted, LastSavedAt, GPA, TermID) VALUES (?, ?, 'Draft', NOW(), NOW(), ?, (SELECT TermID FROM academic_terms WHERE Status = 'Active' ORDER BY TermID DESC LIMIT 1))")
                    ->execute([$user_id, $scholarship_id, verifiedStudentGwa($pdo, (int) $user_id)]);
                $app_id = (int) $pdo->lastInsertId();
            }

            require_once dirname(__DIR__, 2) . '/includes/form_fields.php';
            $fields = getFormFields($pdo, $scholarship_id);
            [$answers, $errors] = collectFormAnswers($fields, $_POST['custom_answers'] ?? [], false);
            if ($errors) throw new RuntimeException(implode(' ', $errors));
            replaceApplicationAnswers($pdo, $app_id, array_column($fields, 'FieldID'), $answers);
            saveRequestedApplicationDocuments($pdo, $app_id, $scholarship_id, $user_id);
            snapshotApplicationVersion($pdo, $app_id, 'Draft Saved', $user_id);
            logAudit($pdo, $user_id, 'Application Draft Saved', "Saved draft application #$app_id");
            $pdo->commit();
            $_SESSION['success'] = 'Draft saved. You can continue it any time before the deadline.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['error'] = 'Draft could not be saved: ' . $e->getMessage();
        }
        header("Location: ../student/apply_form.php?id=$scholarship_id");
        exit();
    }

    // Final submission of a saved draft, withdrawn application, or reviewer-authorized correction.
    if ($action === 'submit_draft') {
        $app_id = (int) ($_POST['application_id'] ?? 0);
        try {
            $pdo->beginTransaction();
            $owned = $pdo->prepare("SELECT a.ScholarshipID, a.Status, a.ResubmissionAllowed, s.Deadline FROM application a JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID WHERE a.ApplicationID = ? AND a.UserID = ? FOR UPDATE");
            $owned->execute([$app_id, $user_id]);
            $app = $owned->fetch(PDO::FETCH_ASSOC);
            if (!$app || !in_array($app['Status'], ['Draft', 'Withdrawn', 'For Resubmission'], true)) throw new RuntimeException('This application cannot be submitted from its current status.');
            if ($app['Status'] !== 'For Resubmission' && strtotime($app['Deadline']) < strtotime(date('Y-m-d'))) throw new RuntimeException('The scholarship deadline has passed.');
            if ($app['Status'] === 'Withdrawn' && !(int) $app['ResubmissionAllowed']) throw new RuntimeException('Resubmission has not been permitted.');
            if ($app['Status'] !== 'For Resubmission' && ($blocker = applicationBlocker($pdo, (int) $app['ScholarshipID'], (int) $user_id))) throw new RuntimeException($blocker);

            require_once dirname(__DIR__, 2) . '/includes/form_fields.php';
            $fields = getFormFields($pdo, (int) $app['ScholarshipID']);
            [$answers, $errors] = collectFormAnswers($fields, $_POST['custom_answers'] ?? []);
            if ($errors) throw new RuntimeException(implode(' ', $errors));
            replaceApplicationAnswers($pdo, $app_id, array_column($fields, 'FieldID'), $answers);
            saveRequestedApplicationDocuments($pdo, $app_id, (int) $app['ScholarshipID'], $user_id);
            $event = $app['Status'] === 'Draft' ? 'Submitted' : 'Resubmitted';
            $pdo->prepare("UPDATE application SET GPA = ?, Status = 'Submitted', DateSubmitted = NOW(), LastSavedAt = NOW(), WithdrawnAt = NULL, ResubmissionAllowed = 0 WHERE ApplicationID = ?")
                ->execute([verifiedStudentGwa($pdo, (int) $user_id), $app_id]);
            snapshotApplicationVersion($pdo, $app_id, $event, $user_id);
            assignApplicationConfigurationVersion($pdo, $app_id, $user_id);
            initializeApplicationWorkflow($pdo, $app_id);
            logAudit($pdo, $user_id, "Application $event", "$event application #$app_id");
            $pdo->commit();
            $_SESSION['success'] = $event === 'Submitted' ? 'Application submitted successfully!' : 'Corrected application resubmitted successfully!';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['error'] = 'Application could not be submitted: ' . $e->getMessage();
        }
        header('Location: ../student/applications.php');
        exit();
    }

    if ($action === 'withdraw') {
        $app_id = (int) ($_POST['application_id'] ?? 0);
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT a.ApplicationID, s.Deadline FROM application a JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID WHERE a.ApplicationID = ? AND a.UserID = ? AND a.Status = 'Submitted' FOR UPDATE");
            $stmt->execute([$app_id, $user_id]);
            $app = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$app) throw new RuntimeException('Only your submitted application can be withdrawn.');
            if (strtotime($app['Deadline']) < strtotime(date('Y-m-d'))) throw new RuntimeException('Applications cannot be withdrawn after the deadline.');
            $pdo->prepare("UPDATE application SET Status = 'Withdrawn', WithdrawnAt = NOW(), ResubmissionAllowed = 1, LastSavedAt = NOW() WHERE ApplicationID = ?")->execute([$app_id]);
            snapshotApplicationVersion($pdo, $app_id, 'Withdrawn', $user_id, 'Withdrawn by applicant before the deadline');
            logAudit($pdo, $user_id, 'Application Withdrawn', "Withdrew application #$app_id before the deadline");
            $pdo->commit();
            $_SESSION['success'] = 'Application withdrawn. You may correct and resubmit it before the deadline.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['error'] = $e->getMessage();
        }
        header('Location: ../student/applications.php');
        exit();
    }
    // --- ✨ ACTION: ONE CLICK APPLY (NEW) ---
    if ($action === 'one_click_apply') {
        $scholarship_id = (int)$_POST['scholarship_id'];

        // 1-Click skips the questions, so it only works for scholarships whose form has none
        require_once dirname(__DIR__, 2) . '/includes/form_fields.php';
        if (array_filter(getFormFields($pdo, $scholarship_id), fn($f) => $f['FieldType'] !== 'Section')) {
            $_SESSION['error'] = "This scholarship has application questions. Please complete the form to apply.";
            header("Location: ../student/apply_form.php?id=" . $scholarship_id);
            exit();
        }

        try {
            if ($blocker = applicationBlocker($pdo, $scholarship_id, (int) $user_id)) throw new RuntimeException($blocker);
            $pdo->beginTransaction();

            // 1. Check for Duplicate Application
            $check = $pdo->prepare("SELECT COUNT(*) FROM application WHERE UserID = ? AND ScholarshipID = ?");
            $check->execute([$user_id, $scholarship_id]);
            if ($check->fetchColumn() > 0) {
                $pdo->rollBack();
                $_SESSION['error'] = "You have already applied for this scholarship.";
                header("Location: ../student/applications.php");
                exit();
            }

            // 2. Fetch Student GPA
            $user_stmt = $pdo->prepare("SELECT GPA FROM users WHERE UserID = ?");
            $user_stmt->execute([$user_id]);
            $student = $user_stmt->fetch(PDO::FETCH_ASSOC);
            $student_gwa = $student['GPA'] ?? 5.00;

            // 3. Create Application Record
            $sql = "INSERT INTO application (UserID, ScholarshipID, Status, DateSubmitted, GPA, TermID) VALUES (:uid, :sid, 'Submitted', NOW(), :gpa, (SELECT TermID FROM academic_terms WHERE Status = 'Active' ORDER BY TermID DESC LIMIT 1))";
            $stmt = $pdo->prepare($sql);
            $stmt->execute(['uid' => $user_id, 'sid' => $scholarship_id, 'gpa' => $student_gwa]);
            $new_app_id = $pdo->lastInsertId();
            assignApplicationConfigurationVersion($pdo, (int) $new_app_id, $user_id);
            initializeApplicationWorkflow($pdo, (int) $new_app_id);

            // 4. Fetch Requirements & Vault Docs
            $req_stmt = $pdo->prepare("SELECT RequirementID, DocumentName FROM document_requirement WHERE ScholarshipID = ? AND IsActive = 1");
            $req_stmt->execute([$scholarship_id]);
            $requirements = $req_stmt->fetchAll(PDO::FETCH_ASSOC);

            $vault_stmt = $pdo->prepare("SELECT DocumentType, FilePath FROM user_vault WHERE UserID = ?");
            $vault_stmt->execute([$user_id]);
            $vault_docs = $vault_stmt->fetchAll(PDO::FETCH_ASSOC);

            // 5. The Copy-Paste Magic
            $upload_dir = '../uploads/documents/';
            if (!is_dir($upload_dir)) { mkdir($upload_dir, 0777, true); }

            $doc_insert_stmt = $pdo->prepare("INSERT INTO submitted_document (ApplicationID, RequirementID, FilePath, VerificationStatus) VALUES (?, ?, ?, 'Pending')");
            $docs_inserted = 0;

            foreach ($requirements as $req) {
                $reqName = strtolower(trim($req['DocumentName']));
                $final_file_path = null;
                
                foreach ($vault_docs as $v) {
                    if (strtolower(trim($v['DocumentType'])) === $reqName) {
                        $vault_file_path = $v['FilePath'];
                        $final_file_path = $vault_file_path; // Fallback kung dummy DB data
                        
                        // Kopyahin ang physical file kung nandiyan
                        if (file_exists($vault_file_path)) {
                            $file_ext = pathinfo($vault_file_path, PATHINFO_EXTENSION);
                            $new_file_name = "STU-" . $user_id . "-APP-" . $new_app_id . "-REQ-" . $req['RequirementID'] . "-" . uniqid() . "." . $file_ext;
                            $target_path = $upload_dir . $new_file_name;

                            if (copy($vault_file_path, $target_path)) {
                                $final_file_path = $target_path;
                            }
                        }
                        
                        $doc_insert_stmt->execute([$new_app_id, $req['RequirementID'], $final_file_path]);
                        recordDocumentVersion($pdo, (int) $pdo->lastInsertId(), (int) $new_app_id, (int) $req['RequirementID'], $final_file_path, basename($vault_file_path), $user_id, 'Uploaded');
                        $docs_inserted++;
                        break; 
                    }
                }
            }

            // ✨ Failsafe: I-cancel ang application kapag may kulang na document sa vault
            if ($docs_inserted < count($requirements)) {
                $pdo->rollBack();
                $_SESSION['error'] = "System Error: Missing vault documents. Please check your vault.";
                header("Location: ../student/scholarships.php");
                exit();
            }

            snapshotApplicationVersion($pdo, (int) $new_app_id, 'Submitted', $user_id, 'Submitted through 1-Click Apply');
            logAudit($pdo, $user_id, 'Application Submitted', "Submitted application #$new_app_id through 1-Click Apply");
            $pdo->commit();
            $_SESSION['success'] = "⚡ 1-Click Application submitted successfully!";
            header("Location: ../student/applications.php");
            exit();

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['error'] = $e instanceof RuntimeException ? $e->getMessage() : "Application Error: " . $e->getMessage();
            header("Location: ../student/applications.php");
            exit();
        }
    }
   // --- ACTION: CREATE ---
    if ($action === 'create') {
        $scholarship_id = $_POST['scholarship_id'];
        $gpa = verifiedStudentGwa($pdo, (int) $user_id) ?? 0;

        try {
            if ($blocker = applicationBlocker($pdo, (int) $scholarship_id, (int) $user_id)) throw new RuntimeException($blocker);
            $deadline_stmt = $pdo->prepare("SELECT Deadline FROM scholarship WHERE ScholarshipID = ? AND Status = 'Active'");
            $deadline_stmt->execute([$scholarship_id]);
            $deadline_date = $deadline_stmt->fetchColumn();
            if (!$deadline_date || strtotime($deadline_date) < strtotime(date('Y-m-d'))) {
                throw new RuntimeException('This scholarship is no longer accepting applications.');
            }
            // ✨ STRICT DUAL SCHOLARSHIP CHECK (Backend Protection)
            $check_approved = $pdo->prepare("SELECT COUNT(*) FROM application WHERE UserID = ? AND Status = 'Approved'");
            $check_approved->execute([$user_id]);
            
            if ($check_approved->fetchColumn() > 0) {
                // IBABLOCK NATIN SILA AGAD KAPAG SCHOLAR NA
                $_SESSION['error'] = "Action Denied: You are already an active scholar. Multiple scholarships are strictly prohibited.";
                header("Location: ../student/programs.php");
                exit();
            }

            // Check if already applied to this specific one
            $check = $pdo->prepare("SELECT COUNT(*) FROM application WHERE UserID = ? AND ScholarshipID = ?");
            $check->execute([$user_id, $scholarship_id]);
            
            if ($check->fetchColumn() > 0) {
                $_SESSION['error'] = "You have already applied for this scholarship.";
            } else {
                // ✨ Check the answers against the scholarship's current application form (Form Builder)
                require_once dirname(__DIR__, 2) . '/includes/form_fields.php';
                [$form_answers, $form_errors] = collectFormAnswers(getFormFields($pdo, $scholarship_id), $_POST['custom_answers'] ?? []);
                if ($form_errors) {
                    $_SESSION['error'] = implode('<br>', $form_errors);
                    header("Location: " . safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', '../student/programs.php'));
                    exit();
                }

                // 1. Insert Base Application Data
                // All of it or nothing: if a document is refused, no half-submitted application is left behind
                $pdo->beginTransaction();
                $sql = "INSERT INTO application (UserID, ScholarshipID, Status, DateSubmitted, GPA, TermID)
                        VALUES (:uid, :sid, 'Submitted', NOW(), :gpa, (SELECT TermID FROM academic_terms WHERE Status = 'Active' ORDER BY TermID DESC LIMIT 1))";
                $stmt = $pdo->prepare($sql);
                $stmt->execute(['uid' => $user_id, 'sid' => $scholarship_id, 'gpa' => $gpa]);
                
                $new_app_id = $pdo->lastInsertId();
                assignApplicationConfigurationVersion($pdo, (int) $new_app_id, $user_id);
                initializeApplicationWorkflow($pdo, (int) $new_app_id);

                // ✨ 2. SAVE DYNAMIC CUSTOM ANSWERS (already validated above)
                $ans_stmt = $pdo->prepare("INSERT INTO application_custom_answers (ApplicationID, FieldID, AnswerText) VALUES (?, ?, ?)");
                foreach ($form_answers as $fieldId => $answerText) {
                    $ans_stmt->execute([$new_app_id, $fieldId, $answerText]);
                }

                // Every direct or vault-backed document passes through the same
                // ownership, MIME/signature, size, malware, and checksum controls.
                if (!isset($_FILES['files']) && isset($_FILES['new_docs'])) $_FILES['files'] = $_FILES['new_docs'];
                saveRequestedApplicationDocuments($pdo, (int)$new_app_id, (int)$scholarship_id, (int)$user_id);

                snapshotApplicationVersion($pdo, (int) $new_app_id, 'Submitted', $user_id);
                logAudit($pdo, $user_id, 'Application Submitted', "Submitted application #$new_app_id");
                $pdo->commit();
                $_SESSION['success'] = "Application submitted successfully!";
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                // the files already saved for it go too (their records are undone with the application)
                $saved = [];
                if (!empty($new_app_id)) {
                    $files = $pdo->prepare('SELECT FilePath FROM submitted_document WHERE ApplicationID = ?');
                    $files->execute([$new_app_id]);
                    $saved = $files->fetchAll(PDO::FETCH_COLUMN);
                }
                $pdo->rollBack();
                foreach ($saved as $path) if (is_string($path) && str_starts_with($path, '../uploads/documents/')) @unlink(dirname(__DIR__) . '/' . $path);
            }
            $_SESSION['error'] = "Application Error: " . $e->getMessage() . ' Nothing was submitted: please fix it and submit again.';
        }
        
        header("Location: ../student/applications.php");
        exit();
    }

    // --- ACTION: UPDATE ---
    if ($action === 'update') {
        $app_id = $_POST['application_id'];
        $gpa    = verifiedStudentGwa($pdo, (int) $user_id) ?? 0;

        try {
            // Only the student's own, still-editable application
            $own_stmt = $pdo->prepare("SELECT a.ScholarshipID, a.Status, a.ResubmissionAllowed, s.Deadline FROM application a JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID WHERE a.ApplicationID = ? AND a.UserID = ?");
            $own_stmt->execute([$app_id, $user_id]);
            $owned_app = $own_stmt->fetch(PDO::FETCH_ASSOC);
            $editable = $owned_app && (
                ($owned_app['Status'] === 'Submitted' && strtotime($owned_app['Deadline']) >= strtotime(date('Y-m-d')))
                || $owned_app['Status'] === 'For Resubmission'
                || ($owned_app['Status'] === 'Withdrawn' && (int) $owned_app['ResubmissionAllowed'] && strtotime($owned_app['Deadline']) >= strtotime(date('Y-m-d')))
            );
            if (!$editable) {
                $_SESSION['error'] = "This application can no longer be edited.";
                header("Location: ../student/applications.php");
                exit();
            }
            $own_scholarship_id = (int) $owned_app['ScholarshipID'];

            // ✨ Check the answers against the scholarship's current application form (Form Builder)
            require_once dirname(__DIR__, 2) . '/includes/form_fields.php';
            $form_fields = getFormFields($pdo, $own_scholarship_id);
            [$form_answers, $form_errors] = collectFormAnswers($form_fields, $_POST['custom_answers'] ?? []);
            if ($form_errors) {
                $_SESSION['error'] = implode('<br>', $form_errors);
                header("Location: " . safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', '../student/applications.php'));
                exit();
            }

            // All of it or nothing (a refused document leaves the application as it was)
            $files_of = function () use ($pdo, $app_id) {
                $q = $pdo->prepare('SELECT FilePath FROM submitted_document WHERE ApplicationID = ?');
                $q->execute([$app_id]);
                return $q->fetchAll(PDO::FETCH_COLUMN);
            };
            $files_before = $files_of();
            $pdo->beginTransaction();

            // 1. Update Base Application Data
            $stmt = $pdo->prepare("UPDATE application SET GPA = :gpa, LastSavedAt = NOW() WHERE ApplicationID = :aid AND UserID = :uid");
            $stmt->execute(['gpa' => $gpa, 'aid' => $app_id, 'uid' => $user_id]);

            // 2. UPDATE DYNAMIC CUSTOM ANSWERS: replace answers to the current questions only
            // (answers to questions later removed from the form stay with the application)
            $current_ids = array_column($form_fields, 'FieldID');
            if ($current_ids) {
                $placeholders = implode(',', array_fill(0, count($current_ids), '?'));
                $pdo->prepare("DELETE FROM application_custom_answers WHERE ApplicationID = ? AND FieldID IN ($placeholders)")
                    ->execute(array_merge([$app_id], $current_ids));
            }
            $ans_stmt = $pdo->prepare("INSERT INTO application_custom_answers (ApplicationID, FieldID, AnswerText) VALUES (?, ?, ?)");
            foreach ($form_answers as $fieldId => $answerText) {
                $ans_stmt->execute([$app_id, $fieldId, $answerText]);
            }

            saveRequestedApplicationDocuments($pdo, (int)$app_id, $own_scholarship_id, (int)$user_id);

            $resubmitted = in_array($owned_app['Status'], ['For Resubmission', 'Withdrawn'], true);
            if ($resubmitted) {
                $pdo->prepare("UPDATE application SET Status = 'Submitted', DateSubmitted = NOW(), WithdrawnAt = NULL, ResubmissionAllowed = 0 WHERE ApplicationID = ?")->execute([$app_id]);
                initializeApplicationWorkflow($pdo, (int) $app_id);
            }
            assignApplicationConfigurationVersion($pdo, (int) $app_id, $user_id);
            snapshotApplicationVersion($pdo, (int) $app_id, $resubmitted ? 'Resubmitted' : 'Updated', $user_id);
            logAudit($pdo, $user_id, $resubmitted ? 'Application Resubmitted' : 'Application Updated', "Updated application #$app_id");
            $pdo->commit();
            $_SESSION['success'] = $resubmitted ? "Corrected application resubmitted successfully!" : "Application updated successfully!";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                // the files saved by this attempt go (earlier files stay: they are the application's)
                $new_files = array_diff($files_of(), $files_before ?? []);
                $pdo->rollBack();
                foreach ($new_files as $path) if (is_string($path) && str_starts_with($path, '../uploads/documents/')) @unlink(dirname(__DIR__) . '/' . $path);
                $_SESSION['error'] = "Update Error: " . $e->getMessage() . ' Your application was left as it was: please fix it and save again.';
            } else {
                $_SESSION['error'] = "Update Error: " . $e->getMessage();
            }
        }
        
        header("Location: ../student/applications.php");
        exit();
    }
}

// ==========================================
// MODULE: STUDENT DOCUMENT UPLOADS
// ==========================================
if ($module === 'student_documents') {
    $user_id = (int) $_SESSION['user_id'];
    // Compatibility path for older forms: enforce ownership and route changes through version tracking.
    if (in_array($action, ['upload', 'delete'], true)) {
        $application_id = (int) ($_POST['application_id'] ?? 0);
        $document_id = (int) ($_POST['doc_id'] ?? 0);
        if ($action === 'delete' && $document_id) {
            $lookup = $pdo->prepare("SELECT sd.ApplicationID FROM submitted_document sd JOIN application a ON a.ApplicationID = sd.ApplicationID WHERE sd.SubmittedDocID = ? AND a.UserID = ?");
            $lookup->execute([$document_id, $user_id]);
            $application_id = (int) $lookup->fetchColumn();
        }
        $owned = $pdo->prepare("SELECT a.ScholarshipID, a.Status, a.ResubmissionAllowed, s.Deadline FROM application a JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID WHERE a.ApplicationID = ? AND a.UserID = ?");
        $owned->execute([$application_id, $user_id]);
        $application = $owned->fetch(PDO::FETCH_ASSOC);
        $before_deadline = $application && strtotime($application['Deadline']) >= strtotime(date('Y-m-d'));
        $editable = $application && ($application['Status'] === 'For Resubmission'
            || (in_array($application['Status'], ['Draft', 'Submitted'], true) && $before_deadline)
            || ($application['Status'] === 'Withdrawn' && (int) $application['ResubmissionAllowed'] && $before_deadline));
        if (!$editable) {
            $_SESSION['error'] = 'This application is not open for document changes.';
            header('Location: ../student/requirements.php');
            exit();
        }

        try {
            $pdo->beginTransaction();
            if ($action === 'upload') {
                $requirement_id = (int) ($_POST['requirement_id'] ?? 0);
                $_FILES['files'] = [
                    'name' => [$requirement_id => $_FILES['document']['name'] ?? ''],
                    'type' => [$requirement_id => $_FILES['document']['type'] ?? ''],
                    'tmp_name' => [$requirement_id => $_FILES['document']['tmp_name'] ?? ''],
                    'error' => [$requirement_id => $_FILES['document']['error'] ?? UPLOAD_ERR_NO_FILE],
                    'size' => [$requirement_id => $_FILES['document']['size'] ?? 0],
                ];
                saveRequestedApplicationDocuments($pdo, $application_id, (int) $application['ScholarshipID'], $user_id);
                snapshotApplicationVersion($pdo, $application_id, 'Document Updated', $user_id, "Requirement #$requirement_id updated");
                $_SESSION['success'] = 'Document saved and added to the version history.';
            } else {
                $doc = $pdo->prepare("SELECT SubmittedDocID, RequirementID, FilePath, VerificationStatus FROM submitted_document WHERE SubmittedDocID = ? AND ApplicationID = ?");
                $doc->execute([$document_id, $application_id]);
                $row = $doc->fetch(PDO::FETCH_ASSOC);
                if (!$row || $row['VerificationStatus'] === 'Verified') throw new RuntimeException('A verified or unavailable document cannot be removed.');
                recordDocumentVersion($pdo, $document_id, $application_id, (int) $row['RequirementID'], $row['FilePath'], basename($row['FilePath']), $user_id, 'Removed');
                $pdo->prepare("DELETE FROM submitted_document WHERE SubmittedDocID = ?")->execute([$document_id]);
                snapshotApplicationVersion($pdo, $application_id, 'Document Removed', $user_id, "Requirement #{$row['RequirementID']} removed");
                $_SESSION['success'] = 'Document removed from the current application; its history was retained.';
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['error'] = $e->getMessage();
        }
        header('Location: ../student/requirements.php');
        exit();
    }
}


// ==========================================
// MODULE: REQUIREMENTS (STUDENT)
// ==========================================
if ($module === 'requirements' && $action === 'delete') {
    $document_id = $_POST['document_id'] ?? null;
    $user_id = $_SESSION['user_id'];

    if ($document_id) {
        try {
            $stmt = $pdo->prepare("
                SELECT d.file_path 
                FROM document d
                JOIN application a ON d.application_id = a.application_id
                JOIN student s ON a.student_id = s.student_id
                WHERE d.document_id = :did AND s.user_id = :uid
            ");
            $stmt->execute(['did' => $document_id, 'uid' => $user_id]);
            $doc = $stmt->fetch();

            if ($doc) {
                if (file_exists($doc['file_path'])) { unlink($doc['file_path']); }
                $delete_stmt = $pdo->prepare("DELETE FROM document WHERE document_id = :did");
                $delete_stmt->execute(['did' => $document_id]);
                $_SESSION['success'] = "Document deleted successfully.";
            } else {
                $_SESSION['error'] = "Unauthorized action or document not found.";
            }
        } catch (PDOException $e) {
            $_SESSION['error'] = "Database error: " . $e->getMessage();
        }
    }
    header("Location: ../student/requirements.php");
    exit();
}
