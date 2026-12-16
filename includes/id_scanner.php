<?php
// ✨ STUDENT ID SCANNER (Google Vision OCR)
// Shared by registration (actions/scan_id_ocr.php) and program shifting (actions/process_program_shift.php).
// The student's program is always taken from the scanned ID, never typed in by the student.

if (!function_exists('readIdText')) {

    // Sends the image to Google Vision and returns the OCR text and Google's
    // average word confidence. Consumers must treat the result as a suggestion.
    function readIdText(string $image_path): array {
        $env_path = __DIR__ . '/../.env';
        if (!file_exists($env_path)) {
            return ['text' => '', 'error' => 'System Error: .env file is missing.'];
        }
        $env = parse_ini_file($env_path);
        $api_key = $env['GOOGLE_VISION_API_KEY'] ?? '';
        if (empty($api_key)) {
            return ['text' => '', 'error' => 'System Error: API Key is not set in .env file.'];
        }

        $request_body = [
            'requests' => [[
                'image' => ['content' => base64_encode(file_get_contents($image_path))],
                'features' => [['type' => 'DOCUMENT_TEXT_DETECTION', 'maxResults' => 1]]
            ]]
        ];

        $ch = curl_init('https://vision.googleapis.com/v1/images:annotate?key=' . $api_key);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($request_body));
        require_once __DIR__ . '/api_config.php';
        $verify_tls = curlSslVerifyPeer();
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verify_tls);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verify_tls ? 2 : 0);
        $response = curl_exec($ch);
        curl_close($ch);

        $vision_data = json_decode($response, true);
        $vision_response = $vision_data['responses'][0] ?? [];
        $detected_text = $vision_response['fullTextAnnotation']['text']
            ?? $vision_response['textAnnotations'][0]['description']
            ?? '';
        if ($detected_text !== '') {
            $word_confidences = [];
            foreach (($vision_response['fullTextAnnotation']['pages'] ?? []) as $page) {
                foreach (($page['blocks'] ?? []) as $block) {
                    foreach (($block['paragraphs'] ?? []) as $paragraph) {
                        foreach (($paragraph['words'] ?? []) as $word) {
                            if (isset($word['confidence']) && is_numeric($word['confidence'])) {
                                $word_confidences[] = (float)$word['confidence'];
                            }
                        }
                    }
                }
            }
            // Some Vision responses do not expose word confidence. A conservative
            // fallback keeps the result below the automatic-acceptance threshold.
            $confidence = $word_confidences
                ? round(array_sum($word_confidences) / count($word_confidences) * 100, 2)
                : 70.0;
            return ['text' => $detected_text, 'confidence' => $confidence, 'error' => ''];
        }

        // A real API problem (bad key, quota, etc.)
        $google_error = $vision_data['error']['message'] ?? $vision_data['responses'][0]['error']['message'] ?? null;
        if ($google_error !== null || !isset($vision_data['responses'])) {
            return ['text' => '', 'error' => 'Google API Alert: ' . ($google_error ?? 'No response from the scanner service.')];
        }

        // The request worked but Google found no text in the image (blurry, dark, glare, or no ID in frame)
        return ['text' => '', 'error' => 'No text could be read from the image. Make sure the whole ID is in frame, in focus, well-lit and without glare, then try again.'];
    }

    // 🧠 DATA EXTRACTION LOGIC (PERFECTED FOR TAU)
    function parseIdData(string $extracted_text, float $ocr_confidence = 0): array {
        $data = [
            'student_id' => '',
            'first_name' => '',
            'last_name' => '',
            'course' => '',
            'date_of_birth' => '',
            '_extractions' => []
        ];

        $addEvidence = static function (array &$target, string $field, string $label, string $value, string $source_field, float $confidence): void {
            if ($value === '') return;
            $target['_extractions'][] = [
                'field' => $field,
                'label' => $label,
                'value' => $value,
                'confidence' => round(max(0, min(100, $confidence)), 2),
                'source_document' => 'Student ID',
                'source_field' => $source_field
            ];
        };

        // 1. STUDENT NUMBER
        if (preg_match('/\b(20[0-9]{8})\b/', $extracted_text, $matches)) {
            $data['student_id'] = $matches[1];
            $addEvidence($data, 'student_id', 'Student number', $data['student_id'], '10-digit student number', $ocr_confidence);
        }

        // 2. DATE OF BIRTH
        if (preg_match('/(?:Date of Birth|DOB)[\s\S]{0,10}?([A-Za-z]+\s+\d{1,2},?\s+\d{4}|\d{2}[\/\-]\d{2}[\/\-]\d{4})/i', $extracted_text, $matches)) {
            $data['date_of_birth'] = date('Y-m-d', strtotime(trim($matches[1])));
            $addEvidence($data, 'date_of_birth', 'Date of birth', $data['date_of_birth'], 'Date of Birth / DOB', $ocr_confidence - 2);
        }

        // 3. COURSE / PROGRAM (raw text, for display only — see matchProgramFromText)
        if (preg_match('/(?:Bachelor\s+of\s+[A-Za-z\s]+\s+in\s+|Bachelor\s+of\s+|B\.?S\.?\s+(?:in\s+)?)([^\n\r]+)/i', $extracted_text, $matches)) {
            $data['course'] = trim($matches[1]);
        } elseif (preg_match('/(BSIT|BS[A-Z]{2,5})/i', $extracted_text, $matches)) {
            $data['course'] = trim($matches[1]);
        }
        $addEvidence($data, 'course', 'Program text', $data['course'], 'Degree / program line', $ocr_confidence - 3);

        // 4. SMART NAME PARSING
        $lines = explode("\n", $extracted_text);
        $blacklist = ['REPUBLIC', 'PHILIPPINES', 'TARLAC', 'AGRICULTURAL', 'UNIVERSITY', 'CAMILING', 'EMERGENCY', 'NOTIFY', 'ADDRESS', 'SIGNATURE', 'VALIDITY', 'SEMESTER', 'ID NUMBER', 'DATE OF BIRTH', 'STUDENT'];

        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) continue;

            $skip = false;
            foreach ($blacklist as $bad_word) {
                if (stripos($line, $bad_word) !== false) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) continue;

            // Eksaktong hahanapin ang format na: SANIDAD, CHRIS JUNE B.
            if (empty($data['last_name']) && preg_match('/^([A-ZÑ\-\s]+),\s*([A-ZÑ\-\s\.]+)$/i', $line, $matches)) {
                $data['last_name'] = ucwords(strtolower(trim($matches[1])));
                $data['first_name'] = ucwords(strtolower(trim($matches[2])));
                $addEvidence($data, 'last_name', 'Last name', $data['last_name'], 'Printed name line (before comma)', $ocr_confidence - 3);
                $addEvidence($data, 'first_name', 'First name', $data['first_name'], 'Printed name line (after comma)', $ocr_confidence - 3);
                break;
            }
        }

        return $data;
    }

    // Finds which program in the `program` table is printed on the ID.
    // Matches the program's full core name (including major when present) or its acronym in
    // parentheses (e.g. "BSIT", "BSESS", "BSBA-FM"); the longest match wins. If an ID only prints
    // the base degree/acronym without a major (e.g. "BSBA" or "BSEd"), falls back cleanly to it.
    function matchProgramFromText(PDO $pdo, string $extracted_text): ?array {
        $text = ' ' . strtoupper(preg_replace('/[^A-Za-z0-9]+/', ' ', $extracted_text)) . ' ';
        $programs = $pdo->query("SELECT ProgramID, ProgramName FROM program ORDER BY ProgramID ASC")->fetchAll(PDO::FETCH_ASSOC);

        // 1. Exact/longest core-name match (e.g. "INFORMATION TECHNOLOGY", "BUSINESS ADMINISTRATION MAJOR IN FINANCIAL MANAGEMENT")
        $best = null;
        $best_len = 0;
        foreach ($programs as $prog) {
            $name = $prog['ProgramName'];

            $core = preg_replace('/\(.*?\)/', '', $name);
            $core = preg_replace('/^\s*(?:BS|BA|AB|Bachelor\s+of\s+(?:Science|Arts)\s+in|Bachelor\s+of|Doctor\s+of)\s+/i', '', $core);
            $core = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', ' ', $core)));

            if ($core !== '' && strpos($text, ' ' . $core . ' ') !== false && strlen($core) > $best_len) {
                $best = $prog;
                $best_len = strlen($core);
            }
        }
        if ($best) return $best;

        // 2. Full acronym match including major suffix (e.g. "BSIT", "BSESS", "BSBA-FM" -> "BSBA FM", "BSED-MATH" -> "BSED MATH")
        $best = null;
        $best_len = 0;
        foreach ($programs as $prog) {
            if (preg_match('/\(([A-Za-z][A-Za-z0-9\-]{1,20})\)/', $prog['ProgramName'], $m)) {
                $acr = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', ' ', $m[1])));
                if ($acr !== '' && strpos($text, ' ' . $acr . ' ') !== false && strlen($acr) > $best_len) {
                    $best = $prog;
                    $best_len = strlen($acr);
                }
            }
        }
        if ($best) return $best;

        // 2b. Base degree/acronym + major keyword match (e.g. "BSEd Major in Mathematics", "BTLEd - Agri-Fishery Arts", "BSBA Financial Management")
        $best = null;
        $best_len = 0;
        foreach ($programs as $prog) {
            $name = $prog['ProgramName'];
            if (preg_match('/^(.*?)\s+major\s+in\s+([^(]+?)(?:\s*\(([^)]+)\))?$/i', $name, $m)) {
                $baseName = preg_replace('/^\s*(?:BS|BA|AB|Bachelor\s+of\s+(?:Science|Arts)\s+in|Bachelor\s+of|Doctor\s+of)\s+/i', '', $m[1]);
                $baseCore = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', ' ', $baseName)));
                $majorCore = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', ' ', $m[2])));
                $baseAcr = '';
                if (!empty($m[3]) && preg_match('/^([A-Za-z]{2,10})-/', trim($m[3]), $am)) {
                    $baseAcr = strtoupper($am[1]);
                }
                $hasBase = ($baseCore !== '' && strpos($text, ' ' . $baseCore . ' ') !== false)
                        || ($baseAcr !== '' && strpos($text, ' ' . $baseAcr . ' ') !== false);
                if ($hasBase && $majorCore !== '' && strpos($text, ' ' . $majorCore . ' ') !== false && strlen($majorCore) > $best_len) {
                    $best = $prog;
                    $best_len = strlen($majorCore);
                }
            }
        }
        if ($best) return $best;

        // 3. Base degree or base acronym fallback when an ID omits the major (e.g. "BSBA" or "Bachelor of Secondary Education")
        foreach ($programs as $prog) {
            $name = $prog['ProgramName'];
            if (stripos($name, ' major in ') !== false) {
                $base = preg_replace('/\s+major\s+in\s+.*$/i', '', $name);
                $base = preg_replace('/^\s*(?:BS|BA|AB|Bachelor\s+of\s+(?:Science|Arts)\s+in|Bachelor\s+of|Doctor\s+of)\s+/i', '', $base);
                $base = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', ' ', $base)));
                if ($base !== '' && strpos($text, ' ' . $base . ' ') !== false) {
                    return $prog;
                }
            }
            if (preg_match('/\(([A-Za-z]{2,10})-[A-Za-z0-9]+\)/', $name, $m)) {
                $baseAcr = strtoupper($m[1]);
                if (strpos($text, ' ' . $baseAcr . ' ') !== false) {
                    return $prog;
                }
            }
        }

        return null;
    }
}
