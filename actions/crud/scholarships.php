<?php
if (!defined('PROCESS_CRUD_ROUTER')) { http_response_code(403); exit('Forbidden'); }

// ==========================================
// MODULE: EXTERNAL ADMIN & SUPER ADMIN SCHOLARSHIPS (100% UNIFIED BUILDER)
// ==========================================
if ($module === 'scholarships') {
    require_once dirname(__DIR__, 2) . '/includes/scholarship_categories.php';

    // Only categories from the shared list are accepted
    function scholarshipCategoryFromPost(): string {
        $category = $_POST['category'] ?? '';
        return array_key_exists($category, SCHOLARSHIP_CATEGORIES) ? $category : DEFAULT_SCHOLARSHIP_CATEGORY;
    }

    if ($action === 'create') {
        $name = trim($_POST['name']);
        $desc = trim($_POST['description']);
        $amount = $_POST['award_amount'];
        $release = $_POST['release_frequency'] ?? 'Per Semester';
        $slots = (isset($_POST['slots']) && $_POST['slots'] !== '') ? $_POST['slots'] : null; 
        $min_gpa = $_POST['min_gpa'];
        $deadline = $_POST['deadline'];
        
        $year_level = null;
        if (isset($_POST['year_levels']) && is_array($_POST['year_levels'])) {
            if (!in_array('all', $_POST['year_levels']) && !empty($_POST['year_levels'])) {
                $year_level = implode(', ', array_map('trim', $_POST['year_levels']));
            }
        }
        $scholarship_type = $_POST['scholarship_type'] ?? 'Private';
        $category = scholarshipCategoryFromPost();

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO scholarship (Name, Description, AwardAmount, ReleaseFrequency, NumberOfSlots, MinimumGWA, Deadline, YearLevel, Status, CreatedBy, ScholarshipType, Category)
                VALUES (:name, :desc, :amount, :release, :slots, :gpa, :deadline, :yl, 'Active', :created_by, :type, :category)
            ");
            $stmt->execute([
                'name' => $name, 'desc' => $desc, 'amount' => $amount, 'release' => $release,
                'slots' => $slots, 'gpa' => $min_gpa, 'deadline' => $deadline, 'yl' => $year_level,
                'created_by' => $_SESSION['user_id'], 'type' => $scholarship_type, 'category' => $category
            ]);

            $new_scholarship_id = $pdo->lastInsertId();
            createDefaultScholarshipWorkflow($pdo, (int) $new_scholarship_id);

            if (!empty($_POST['new_dynamic_names']) && is_array($_POST['new_dynamic_names'])) {
                $req_stmt   = $pdo->prepare("INSERT INTO document_requirement (ScholarshipID, DocumentName) VALUES (?, ?)");
                $crit_stmt  = $pdo->prepare("INSERT INTO scholarship_criteria (ScholarshipID, CriteriaName) VALUES (?, ?)");
                $field_stmt = $pdo->prepare("INSERT INTO scholarship_custom_fields (ScholarshipID, FieldName, FieldType, PDFFieldName) VALUES (?, ?, ?, ?)");

                for($i = 0; $i < count($_POST['new_dynamic_names']); $i++) {
                    $row_name = trim($_POST['new_dynamic_names'][$i]);
                    $row_type = $_POST['new_dynamic_types'][$i] ?? 'Text';
                    $pdf_field_name = !empty($_POST['new_pdf_field_names'][$i]) ? trim($_POST['new_pdf_field_names'][$i]) : null;

                    if ($row_name !== '') {
                        if ($row_type === 'Document') {
                            $req_stmt->execute([$new_scholarship_id, $row_name]);
                        } elseif ($row_type === 'Criteria') {
                            $crit_stmt->execute([$new_scholarship_id, $row_name]);
                        } else {
                            // ✨ DETERMINE EXACT DB FIELD TYPE
                            $db_type = 'Text';
                            if ($row_type === 'Paragraph') {
                                $db_type = 'Textarea';
                            } elseif ($row_type === 'Number' || $row_type === 'Date') {
                                $db_type = $row_type;
                            } elseif (strpos($row_type, 'Auto_') === 0) {
                                $db_type = $row_type; // Capture Auto_ values (Auto_Religion, Auto_Gender, etc.)
                            }
                            
                            // Execute strictly ONCE with 4 correct arguments
                            $field_stmt->execute([$new_scholarship_id, $row_name, $db_type, $pdf_field_name]);
                        }
                    }
                }
            }

            if (isset($_POST['program_ids']) && is_array($_POST['program_ids'])) {
                if (!in_array('all', $_POST['program_ids'])) {
                    $prog_bridge = $pdo->prepare("INSERT INTO scholarship_programs (ScholarshipID, ProgramID) VALUES (?, ?)");
                    foreach ($_POST['program_ids'] as $pid) {
                        $prog_bridge->execute([$new_scholarship_id, $pid]);
                    }
                }
            }

            currentScholarshipConfigurationVersion($pdo, (int) $new_scholarship_id, (int) $_SESSION['user_id'], 'Scholarship launched');
            $pdo->commit();
            $_SESSION['success'] = "Scholarship successfully launched with custom dynamic fields and multi-course rules!";
        } catch (PDOException $e) {
            $pdo->rollBack();
            $_SESSION['error'] = "Database Error: " . $e->getMessage();
        }
        $redirect = safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', $_SESSION['role'] === 'Super_Admin' ? '../super_admin/scholarships.php' : '../external_admin/scholarships.php');
        header("Location: " . $redirect);
        exit();
    }

    if ($action === 'edit') {
        $id = (int) ($_POST['scholarship_id'] ?? 0);
        if (($_SESSION['role'] ?? '') !== 'Super_Admin') {
            $own_stmt = $pdo->prepare("SELECT CreatedBy FROM scholarship WHERE ScholarshipID = ?");
            $own_stmt->execute([$id]);
            $owner_id = $own_stmt->fetchColumn();
            if ($owner_id === false || (int) $owner_id !== (int) ($_SESSION['user_id'] ?? 0)) {
                $_SESSION['error'] = "You can only edit scholarships that you created.";
                header("Location: ../external_admin/scholarships.php");
                exit();
            }
        }
        $name = trim($_POST['name']);
        $desc = trim($_POST['description']);
        $amount = $_POST['award_amount'];
        $release = $_POST['release_frequency'] ?? 'Per Semester';
        $slots = (isset($_POST['slots']) && $_POST['slots'] !== '') ? $_POST['slots'] : null; 
        $min_gpa = $_POST['min_gpa'];
        $deadline = $_POST['deadline'];
        $status = $_POST['status'];
        
        $gender = $_POST['gender_req'] ?? 'Any';
        $allows_dual = $_POST['allows_dual'] ?? 'No';

        $year_level = null;
        if (isset($_POST['year_levels']) && is_array($_POST['year_levels'])) {
            if (!in_array('all', $_POST['year_levels']) && !empty($_POST['year_levels'])) {
                $year_level = implode(', ', array_map('trim', $_POST['year_levels']));
            }
        }
        $scholarship_type = $_POST['scholarship_type'] ?? 'Private';
        $category = scholarshipCategoryFromPost();

        try {
            $pdo->beginTransaction();
            freezeUnversionedApplications($pdo, (int) $id, (int) $_SESSION['user_id']);

            $stmt = $pdo->prepare("UPDATE scholarship SET Name = :name, Description = :desc, AwardAmount = :amount, ReleaseFrequency = :release, NumberOfSlots = :slots, MinimumGWA = :gpa, Deadline = :deadline, YearLevel = :yl, Status = :status, ScholarshipType = :type, Category = :category, GenderRequirement = :gender, AllowsDual = :dual WHERE ScholarshipID = :id");
            $stmt->execute(['name' => $name, 'desc' => $desc, 'amount' => $amount, 'release' => $release, 'slots' => $slots, 'gpa' => $min_gpa, 'deadline' => $deadline, 'yl' => $year_level, 'status' => $status, 'type' => $scholarship_type, 'category' => $category, 'gender' => $gender, 'dual' => $allows_dual, 'id' => $id]);

            // Application questions (scholarship_custom_fields) are owned by the Form Builder
            // (actions/save_application_form.php), so this edit only touches documents and criteria
            $field_categories = ['Req' => 'Document', 'Crit' => 'Criteria'];

            foreach ($field_categories as $cat_prefix => $original_js_type) {
                if (isset($_POST['existing_' . $cat_prefix . '_ids'])) {
                    for ($i = 0; $i < count($_POST['existing_' . $cat_prefix . '_ids']); $i++) {
                        $field_id = $_POST['existing_' . $cat_prefix . '_ids'][$i];
                        $new_name = trim($_POST['existing_' . $cat_prefix . '_names'][$i]);
                        $new_type = $_POST['existing_' . $cat_prefix . '_types'][$i];

                        if ($new_name === '') continue;

                        $current_js_type = $original_js_type;
                        if ($cat_prefix === 'Custom') {
                            $type_stmt = $pdo->prepare("SELECT FieldType FROM scholarship_custom_fields WHERE FieldID = ?");
                            $type_stmt->execute([$field_id]);
                            $db_type = $type_stmt->fetchColumn();
                            if ($db_type === 'Textarea') $current_js_type = 'Paragraph';
                            else $current_js_type = $db_type; 
                        }

                        if ($new_type === $current_js_type) {
                            if ($cat_prefix === 'Req') {
                                $used = $pdo->prepare('SELECT COUNT(*) FROM submitted_document WHERE RequirementID = ?');
                                $used->execute([$field_id]);
                                if ((int) $used->fetchColumn() > 0) {
                                    $pdo->prepare('UPDATE document_requirement SET IsActive = 0 WHERE RequirementID = ? AND ScholarshipID = ?')->execute([$field_id, $id]);
                                    $pdo->prepare('INSERT INTO document_requirement (ScholarshipID, DocumentName) VALUES (?, ?)')->execute([$id, $new_name]);
                                } else {
                                    $pdo->prepare("UPDATE document_requirement SET DocumentName = ? WHERE RequirementID = ? AND ScholarshipID = ?")->execute([$new_name, $field_id, $id]);
                                }
                            } elseif ($cat_prefix === 'Crit') {
                                $pdo->prepare('UPDATE scholarship_criteria SET IsActive = 0 WHERE CriteriaID = ? AND ScholarshipID = ?')->execute([$field_id, $id]);
                                $pdo->prepare('INSERT INTO scholarship_criteria (ScholarshipID, CriteriaName) VALUES (?, ?)')->execute([$id, $new_name]);
                            } elseif ($cat_prefix === 'Custom') {
                                $db_type = 'Text';
                                if ($new_type === 'Paragraph') $db_type = 'Textarea';
                                elseif ($new_type === 'Number') $db_type = 'Number';
                                elseif ($new_type === 'Date') $db_type = 'Date';
                                elseif (strpos($new_type, 'Auto_') === 0) $db_type = $new_type;
                                
                                // ✨ SALUHIN ANG PDF FIELD NAME
                                $new_pdf = !empty($_POST['existing_Custom_pdfnames'][$i]) ? trim($_POST['existing_Custom_pdfnames'][$i]) : null;

                                $pdo->prepare("UPDATE scholarship_custom_fields SET FieldName = ?, FieldType = ?, PDFFieldName = ? WHERE FieldID = ? AND ScholarshipID = ?")->execute([$new_name, $db_type, $new_pdf, $field_id, $id]);
                            }
                        } else {
                            if ($cat_prefix === 'Req') $pdo->prepare("UPDATE document_requirement SET IsActive = 0 WHERE RequirementID = ? AND ScholarshipID = ?")->execute([$field_id, $id]);
                            if ($cat_prefix === 'Crit') $pdo->prepare("UPDATE scholarship_criteria SET IsActive = 0 WHERE CriteriaID = ? AND ScholarshipID = ?")->execute([$field_id, $id]);
                            if ($cat_prefix === 'Custom') $pdo->prepare("DELETE FROM scholarship_custom_fields WHERE FieldID = ? AND ScholarshipID = ?")->execute([$field_id, $id]);

                            if ($new_type === 'Document') {
                                $pdo->prepare("INSERT INTO document_requirement (ScholarshipID, DocumentName) VALUES (?, ?)")->execute([$id, $new_name]);
                            } elseif ($new_type === 'Criteria') {
                                $pdo->prepare("INSERT INTO scholarship_criteria (ScholarshipID, CriteriaName) VALUES (?, ?)")->execute([$id, $new_name]);
                            } else { 
                                $db_type = 'Text';
                                if ($new_type === 'Paragraph') $db_type = 'Textarea';
                                elseif ($new_type === 'Number') $db_type = 'Number';
                                elseif ($new_type === 'Date') $db_type = 'Date';
                                elseif (strpos($new_type, 'Auto_') === 0) $db_type = $new_type;
                                
                                // ✨ SALUHIN ANG PDF FIELD NAME
                                $new_pdf = !empty($_POST['existing_Custom_pdfnames'][$i]) ? trim($_POST['existing_Custom_pdfnames'][$i]) : null;

                                $pdo->prepare("INSERT INTO scholarship_custom_fields (ScholarshipID, FieldName, FieldType, PDFFieldName) VALUES (?, ?, ?, ?)")->execute([$id, $new_name, $db_type, $new_pdf]);
                            }
                        }
                    }
                }
            }

            if (!empty($_POST['delete_Req_ids'])) {
                $del = $pdo->prepare("UPDATE document_requirement SET IsActive = 0 WHERE RequirementID = ? AND ScholarshipID = ?");
                foreach ($_POST['delete_Req_ids'] as $del_id) { $del->execute([$del_id, $id]); }
            }
            if (!empty($_POST['delete_Crit_ids'])) {
                $del = $pdo->prepare("UPDATE scholarship_criteria SET IsActive = 0 WHERE CriteriaID = ? AND ScholarshipID = ?");
                foreach ($_POST['delete_Crit_ids'] as $del_id) { $del->execute([$del_id, $id]); }
            }

            if (!empty($_POST['new_dynamic_names']) && is_array($_POST['new_dynamic_names'])) {
                $req_stmt   = $pdo->prepare("INSERT INTO document_requirement (ScholarshipID, DocumentName) VALUES (?, ?)");
                $crit_stmt  = $pdo->prepare("INSERT INTO scholarship_criteria (ScholarshipID, CriteriaName) VALUES (?, ?)");
                $field_stmt = $pdo->prepare("INSERT INTO scholarship_custom_fields (ScholarshipID, FieldName, FieldType, PDFFieldName) VALUES (?, ?, ?, ?)");

                for($i = 0; $i < count($_POST['new_dynamic_names']); $i++) {
                    $row_name = trim($_POST['new_dynamic_names'][$i]);
                    $row_type = $_POST['new_dynamic_types'][$i] ?? 'Text';
                    $pdf_field_name = !empty($_POST['new_pdf_field_names'][$i]) ? trim($_POST['new_pdf_field_names'][$i]) : null;

                    if ($row_name !== '') {
                        if ($row_type === 'Document') { 
                            $req_stmt->execute([$id, $row_name]); 
                        } elseif ($row_type === 'Criteria') { 
                            $crit_stmt->execute([$id, $row_name]); 
                        } else {
                            $db_type = 'Text';
                            if ($row_type === 'Paragraph') $db_type = 'Textarea';
                            elseif ($row_type === 'Number') $db_type = 'Number';
                            elseif ($row_type === 'Date') $db_type = 'Date';
                            elseif (strpos($row_type, 'Auto_') === 0) $db_type = $row_type; // ✨ SALUHIN ANG AUTO-FILL!
                            
                            $field_stmt->execute([$id, $row_name, $db_type, $pdf_field_name]);
                        }
                    }
                }
            }

            $del_prog = $pdo->prepare("DELETE FROM scholarship_programs WHERE ScholarshipID = ?");
            $del_prog->execute([$id]);

            if (isset($_POST['program_ids']) && is_array($_POST['program_ids'])) {
                if (!in_array('all', $_POST['program_ids'])) {
                    $prog_bridge = $pdo->prepare("INSERT INTO scholarship_programs (ScholarshipID, ProgramID) VALUES (?, ?)");
                    foreach ($_POST['program_ids'] as $pid) {
                        $prog_bridge->execute([$id, $pid]);
                    }
                }
            }

            currentScholarshipConfigurationVersion($pdo, (int) $id, (int) $_SESSION['user_id'], 'Requirements, criteria, rubric, or scholarship settings updated');
            $pdo->commit();
            $_SESSION['success'] = "Scholarship successfully updated with multi-course rules!";
        } catch (PDOException $e) {
            $pdo->rollBack();
            $_SESSION['error'] = "Database Error: " . $e->getMessage();
        }
        $redirect = safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', $_SESSION['role'] === 'Super_Admin' ? '../super_admin/scholarships.php' : '../external_admin/scholarships.php');
        header("Location: " . $redirect);
        exit();
    }
    
    if ($action === 'delete_single') {
        $id = (int) ($_POST['scholarship_id'] ?? 0);
        $current_admin_id = (int) ($_SESSION['user_id'] ?? $_SESSION['UserID'] ?? 0);

        if ($id > 0) {
            if (($_SESSION['role'] ?? '') !== 'Super_Admin') {
                $own_stmt = $pdo->prepare("SELECT CreatedBy FROM scholarship WHERE ScholarshipID = ?");
                $own_stmt->execute([$id]);
                $owner_id = $own_stmt->fetchColumn();
                if ($owner_id === false || (int) $owner_id !== $current_admin_id) {
                    $_SESSION['error'] = "You can only delete scholarships that you created.";
                    header("Location: ../external_admin/scholarships.php");
                    exit();
                }
            }
            try {
                $pdo->beginTransaction();

                // 1. Delete uploaded physical files & records tied to applications of this scholarship
                $app_stmt = $pdo->prepare("SELECT ApplicationID FROM application WHERE ScholarshipID = ?");
                $app_stmt->execute([$id]);
                $app_ids = $app_stmt->fetchAll(PDO::FETCH_COLUMN);

                if (!empty($app_ids)) {
                    $in_query = implode(',', array_fill(0, count($app_ids), '?'));

                    // Remove physical uploaded documents from server
                    $doc_stmt = $pdo->prepare("SELECT FilePath FROM submitted_document WHERE ApplicationID IN ($in_query)");
                    $doc_stmt->execute($app_ids);
                    while ($doc = $doc_stmt->fetch(PDO::FETCH_ASSOC)) {
                        if (!empty($doc['FilePath']) && file_exists($doc['FilePath'])) {
                            unlink($doc['FilePath']);
                        }
                    }

                    $pdo->prepare("DELETE FROM submitted_document WHERE ApplicationID IN ($in_query)")->execute($app_ids);
                    $pdo->prepare("DELETE FROM application_custom_answers WHERE ApplicationID IN ($in_query)")->execute($app_ids);
                    $pdo->prepare("DELETE FROM scholar_renewals WHERE ApplicationID IN ($in_query)")->execute($app_ids);
                    $pdo->prepare("DELETE FROM application WHERE ScholarshipID = ?")->execute([$id]);
                }

                // 2. Delete dynamic requirements, criteria, custom fields, and program mappings
                $pdo->prepare("DELETE FROM document_requirement WHERE ScholarshipID = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM scholarship_criteria WHERE ScholarshipID = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM scholarship_custom_fields WHERE ScholarshipID = ?")->execute([$id]);
                $pdo->prepare("DELETE FROM scholarship_programs WHERE ScholarshipID = ?")->execute([$id]);

                // 3. ✨ Delete the scholarship (Super Admin can delete any; External Admin only their own)
                if ($_SESSION['role'] === 'Super_Admin') {
                    $del_stmt = $pdo->prepare("DELETE FROM scholarship WHERE ScholarshipID = ?");
                    $del_stmt->execute([$id]);
                } else {
                    $del_stmt = $pdo->prepare("DELETE FROM scholarship WHERE ScholarshipID = ? AND CreatedBy = ?");
                    $del_stmt->execute([$id, $current_admin_id]);
                }

                $pdo->commit();
                $_SESSION['success'] = "Scholarship and all associated records were permanently deleted.";
            } catch (PDOException $e) {
                $pdo->rollBack();
                $_SESSION['error'] = "Delete Error: " . $e->getMessage();
            }
        }
        $redirect = safeRedirectUrl($_SERVER['HTTP_REFERER'] ?? '', $_SESSION['role'] === 'Super_Admin' ? '../super_admin/scholarships.php' : '../external_admin/scholarships.php');
        header("Location: " . $redirect);
        exit();
    }
}
