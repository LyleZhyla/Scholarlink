<?php
/**
 * ISKO Chatbot Response Cache & Zero-API Local Handlers.
 *
 * Cuts Gemini API usage by serving:
 *   1. Live database answers for common personal student queries (missing docs, matched grants, status, deadlines)
 *      without ever caching personal data across users.
 *   2. Pre-seeded ScholarLink FAQs (Source='FAQ') scoped by user role.
 *   3. Automatically learned shared AI answers (Source='AI_Cache') for repeated non-personal questions.
 */

if (!function_exists('chatbotNormalizeQuestion')) {

    /**
     * Normalize a user question into a canonical lowercase string so punctuation,
     * extra spaces, greetings, and polite fillers map to the same cache key.
     */
    function chatbotNormalizeQuestion(string $text): string {
        $q = mb_strtolower(trim($text), 'UTF-8');
        // Strip non-alphanumeric characters (keep ASCII letters, digits, spaces)
        $q = preg_replace('/[^a-z0-9\s]+/u', ' ', $q) ?? $q;
        // Strip leading greetings / bot name
        $q = preg_replace('/^(?:hi|hello|hey|kumusta|kamusta|good\s+morning|good\s+afternoon|good\s+evening|isko|excuse\s+me)\b[\s]*/i', '', $q) ?? $q;
        // Strip polite filler words anywhere
        $q = preg_replace('/\b(?:please|pls|plz|po|thank\s+you|thanks)\b/i', ' ', $q) ?? $q;
        // Collapse whitespace
        $q = trim(preg_replace('/\s+/', ' ', $q) ?? $q);
        if (mb_strlen($q, 'UTF-8') > 480) {
            $q = mb_substr($q, 0, 480, 'UTF-8');
        }
        return $q;
    }

    function chatbotQuestionHash(string $normalized): string {
        return hash('sha256', $normalized);
    }

    /**
     * Extract meaningful tokens (excluding common stop words) for fuzzy cache matching.
     *
     * @return string[]
     */
    function chatbotSignificantTokens(string $normalized): array {
        static $stop = [
            'a' => 1, 'an' => 1, 'the' => 1, 'is' => 1, 'are' => 1, 'was' => 1, 'were' => 1,
            'be' => 1, 'been' => 1, 'being' => 1, 'am' => 1, 'do' => 1, 'does' => 1, 'did' => 1,
            'to' => 1, 'for' => 1, 'of' => 1, 'in' => 1, 'on' => 1, 'at' => 1, 'by' => 1, 'with' => 1,
            'from' => 1, 'about' => 1, 'as' => 1, 'into' => 1, 'and' => 1, 'or' => 1, 'but' => 1,
            'if' => 1, 'so' => 1, 'that' => 1, 'this' => 1, 'these' => 1, 'those' => 1, 'it' => 1,
            'i' => 1, 'me' => 1, 'my' => 1, 'we' => 1, 'our' => 1, 'you' => 1, 'your' => 1,
            'can' => 1, 'could' => 1, 'would' => 1, 'should' => 1, 'will' => 1, 'may' => 1,
            'how' => 1, 'what' => 1, 'where' => 1, 'when' => 1, 'who' => 1, 'why' => 1, 'which' => 1,
            'give' => 1, 'tell' => 1, 'show' => 1, 'explain' => 1, 'know' => 1, 'need' => 1,
            'want' => 1, 'get' => 1, 'have' => 1, 'has' => 1, 'had' => 1, 'there' => 1, 'here' => 1,
            'ang' => 1, 'ng' => 1, 'sa' => 1, 'na' => 1, 'ko' => 1, 'ba' => 1, 'pa' => 1, 'lang' => 1,
        ];
        $parts = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokens = [];
        foreach ($parts as $w) {
            if (strlen($w) < 2) {
                continue;
            }
            if (isset($stop[$w])) {
                continue;
            }
            // Light singularization so "scholarships" matches "scholarship", "documents" matches "document"
            if (strlen($w) > 4 && substr($w, -1) === 's' && substr($w, -2) !== 'ss') {
                $w = substr($w, 0, -1);
            }
            $tokens[$w] = true;
        }
        return array_keys($tokens);
    }

    /**
     * Returns true when a question depends on a specific user's personal record,
     * live diagnostics, human handoff, email action, or prior conversation turn,
     * meaning it MUST NOT be shared via AI_Cache across different users.
     */
    function chatbotIsPersonalQuestion(string $rawText, int $priorHistoryCount = 0): bool {
        $norm = chatbotNormalizeQuestion($rawText);
        if (strlen($norm) < 4 || strlen($norm) > 350) {
            return true;
        }

        // Human escalation, email actions, live diagnostics, or troubleshooting
        if (preg_match('/\b(talk to|speak to|human|live chat|agent|owner|support|email me|send me|remind me|diagnostics|how many users|uptime|latency|bug|error|broken|cannot login|cant login|locked out)\b/i', $rawText)) {
            return true;
        }

        // Personal account / status / GPA / matching / missing documents
        if (preg_match('/\b(my gpa|my gwa|my course|my program|my year|my status|my application|my applications|my docs|my documents|my vault|my profile|my email|my account|my score|my rank|my waitlist|my appeal|my benefit|missing|match me|matched|am i eligible|am i qualified|do i qualify|for me|check my|track my|update my|edit my|did i|have i|was i)\b/i', $rawText)) {
            return true;
        }

        // Specific numeric IDs (application ID, student number, etc.)
        if (preg_match('/(#\d+|\b\d{4,}\b|\bapplication\s+\d+\b)/i', $rawText)) {
            return true;
        }

        // Time-sensitive live queries
        if (preg_match('/\b(today|right now|currently open|this week|closing soon|live count)\b/i', $rawText)) {
            return true;
        }

        // Contextual follow-ups that depend on earlier chat turns
        if ($priorHistoryCount > 0 && preg_match('/^(?:and |what about |how about |why|explain more|tell me more|more details|can you elaborate|it |that |those |they |yes|no|ok|okay)\b/i', $norm)) {
            return true;
        }

        return false;
    }

    /**
     * Look up a cached response for ($role, $question).
     *
     * @param string|null $onlySource Pass 'FAQ' to search only verified seeded FAQs, or null for both FAQ & AI_Cache.
     * @return array{cache_id:int, reply:string, source:string, match_type:string}|null
     */
    function chatbotLookupCache(PDO $pdo, string $role, string $question, ?string $onlySource = null): ?array {
        $norm = chatbotNormalizeQuestion($question);
        if (strlen($norm) < 4) {
            return null;
        }
        $hash = chatbotQuestionHash($norm);

        try {
            // 1. Fast exact normalized hash match (O(1) via unique index)
            $sql = "SELECT CacheID, ResponseText, Source
                    FROM chatbot_response_cache
                    WHERE RoleScope = ? AND QuestionHash = ?
                      AND (ExpiresAt IS NULL OR ExpiresAt > NOW())";
            $params = [$role, $hash];
            if ($onlySource !== null) {
                $sql .= " AND Source = ?";
                $params[] = $onlySource;
            }
            $sql .= " LIMIT 1";

            $st = $pdo->prepare($sql);
            $st->execute($params);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                chatbotRecordCacheHit($pdo, (int) $row['CacheID']);
                return [
                    'cache_id'   => (int) $row['CacheID'],
                    'reply'      => (string) $row['ResponseText'],
                    'source'     => (string) $row['Source'],
                    'match_type' => 'exact',
                ];
            }

            // 2. Fuzzy token-similarity match against active entries in the same role
            $qTokens = chatbotSignificantTokens($norm);
            if (count($qTokens) < 2) {
                return null;
            }

            $listSql = "SELECT CacheID, NormalizedQuestion, ResponseText, Source
                        FROM chatbot_response_cache
                        WHERE RoleScope = ?
                          AND (ExpiresAt IS NULL OR ExpiresAt > NOW())";
            $listParams = [$role];
            if ($onlySource !== null) {
                $listSql .= " AND Source = ?";
                $listParams[] = $onlySource;
            }
            $listSql .= " ORDER BY (Source = 'FAQ') DESC, HitCount DESC LIMIT 250";

            $st = $pdo->prepare($listSql);
            $st->execute($listParams);
            $candidates = $st->fetchAll(PDO::FETCH_ASSOC);

            $best = null;
            $bestScore = 0.0;

            foreach ($candidates as $cand) {
                $cTokens = chatbotSignificantTokens((string) $cand['NormalizedQuestion']);
                if (count($cTokens) < 2) {
                    continue;
                }
                $shared = count(array_intersect($qTokens, $cTokens));
                if ($shared < 2) {
                    continue;
                }
                $union = count(array_unique(array_merge($qTokens, $cTokens)));
                $jaccard = $union > 0 ? ($shared / $union) : 0.0;
                $minLen = min(count($qTokens), count($cTokens));
                $overlap = $minLen > 0 ? ($shared / $minLen) : 0.0;

                // Blend Jaccard + containment overlap so short direct queries ("how to appeal rejected")
                // match longer seeded FAQ titles ("how do i submit an appeal if my application was rejected")
                $score = ($jaccard * 0.55) + ($overlap * 0.45);
                $passes = ($jaccard >= 0.60)
                    || ($overlap >= 0.85 && $shared >= 2 && $jaccard >= 0.35)
                    || ($shared >= 3 && $overlap >= 0.75 && $jaccard >= 0.40);

                if ($passes && $score > $bestScore) {
                    $bestScore = $score;
                    $best = $cand;
                }
            }

            if ($best !== null) {
                chatbotRecordCacheHit($pdo, (int) $best['CacheID']);
                return [
                    'cache_id'   => (int) $best['CacheID'],
                    'reply'      => (string) $best['ResponseText'],
                    'source'     => (string) $best['Source'],
                    'match_type' => 'fuzzy',
                ];
            }
        } catch (PDOException $e) {
            // Gracefully skip cache if migration hasn't been applied yet
            return null;
        }

        return null;
    }

    function chatbotRecordCacheHit(PDO $pdo, int $cacheId): void {
        try {
            $upd = $pdo->prepare("UPDATE chatbot_response_cache SET HitCount = HitCount + 1, LastHitAt = NOW() WHERE CacheID = ?");
            $upd->execute([$cacheId]);
        } catch (PDOException $e) {
            // Non-fatal
        }
    }

    /**
     * Store a verified non-personal Gemini response so future users asking the same
     * question are served directly from MariaDB with 0 Gemini API calls.
     */
    function chatbotStoreCache(PDO $pdo, string $role, string $question, string $reply, string $firstName = '', int $ttlDays = 30): bool {
        $norm = chatbotNormalizeQuestion($question);
        $cleanReply = trim($reply);

        if (strlen($norm) < 4 || strlen($cleanReply) < 20 || strlen($cleanReply) > 4000) {
            return false;
        }

        // Never cache errors, handoffs, or email confirmations
        if (
            stripos($cleanReply, '[ACTION:TRANSFER_TO_HUMAN]') !== false
            || stripos($cleanReply, 'System Network Error:') !== false
            || stripos($cleanReply, 'Google API Error:') !== false
            || stripos($cleanReply, 'Connection Error.') !== false
            || stripos($cleanReply, 'DB Error.') !== false
            || preg_match('/\b(sent (?:you )?an email|email was (?:just )?sent|emailed your)\b/i', $cleanReply)
        ) {
            return false;
        }

        // Never cache a reply that mentions the specific user's first name (prevents leaking personalized greetings)
        $fn = trim($firstName);
        if (strlen($fn) >= 3 && !in_array(strtolower($fn), ['user', 'guest', 'student', 'admin'], true)) {
            if (preg_match('/\b' . preg_quote($fn, '/') . '\b/i', $cleanReply)) {
                return false;
            }
        }

        $hash = chatbotQuestionHash($norm);
        $sample = mb_substr(trim($question), 0, 480, 'UTF-8');
        $days = max(1, min(365, $ttlDays));

        try {
            $sql = "INSERT INTO chatbot_response_cache
                        (RoleScope, NormalizedQuestion, QuestionHash, SampleQuestion, ResponseText, Source, HitCount, ExpiresAt)
                    VALUES (?, ?, ?, ?, ?, 'AI_Cache', 0, DATE_ADD(NOW(), INTERVAL ? DAY))
                    ON DUPLICATE KEY UPDATE
                        SampleQuestion = IF(Source = 'FAQ', SampleQuestion, VALUES(SampleQuestion)),
                        ResponseText   = IF(Source = 'FAQ', ResponseText, VALUES(ResponseText)),
                        ExpiresAt      = IF(Source = 'FAQ', ExpiresAt, VALUES(ExpiresAt))";
            $st = $pdo->prepare($sql);
            $st->execute([$role, $norm, $hash, $sample, $cleanReply, $days]);
            return true;
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Zero-API live database answers for frequent personal student queries and live deadline checks.
     * Results are generated per-request for the logged-in user and NEVER stored in shared cache.
     *
     * @return array{reply:string, source:string}|null
     */
    function chatbotLocalLiveResponse(PDO $pdo, string $role, ?int $userId, string $firstName, string $question): ?array {
        $norm = chatbotNormalizeQuestion($question);
        if ($norm === '') {
            return null;
        }

        // Never intercept email requests or human-support requests
        if (preg_match('/\b(email|send|talk to|speak to|human|admin|staff)\b/i', $question)) {
            return null;
        }

        try {
            // 1. Live scholarship deadlines (works for Student & Guest)
            if (preg_match('/\b(deadline|deadlines|closing date|until when|when .*close|open scholarships|available scholarships)\b/i', $question)
                && !preg_match('/\b(match|gpa|gwa|my )\b/i', $question)) {
                $st = $pdo->query("
                    SELECT COUNT(*) AS cnt, MIN(Deadline) AS soonest, MAX(Deadline) AS latest
                    FROM scholarship
                    WHERE Status = 'Active' AND Deadline >= CURDATE()
                ");
                $stats = $st->fetch(PDO::FETCH_ASSOC);
                $cnt = (int) ($stats['cnt'] ?? 0);
                if ($cnt > 0) {
                    $soonest = date('F j, Y', strtotime($stats['soonest']));
                    $latest  = date('F j, Y', strtotime($stats['latest']));
                    $range   = ($soonest === $latest) ? "**$soonest**" : "**$soonest** to **$latest**";
                    $goto    = ($role === 'Student') ? '[GOTO:student/programs.php]' : '[GOTO:student_login.php]';
                    $reply   = "There are currently **$cnt active scholarships** open for applications.\n\n"
                             . "- **Application Deadline Window:** $range\n"
                             . "- Tip: Submit your documents early so the Scholarship Office has time to verify them before the cutoff.\n\n$goto";
                    return ['reply' => $reply, 'source' => 'Live_DB'];
                }
            }

            if ($role !== 'Student' || !$userId) {
                return null;
            }

            // 2. Student: Missing Documents (live per-student DB check)
            if (preg_match('/\b(missing\s+(doc|docs|document|documents|requirement|requirements)|what\s+documents?\s+am\s+i\s+missing|incomplete\s+documents?)\b/i', $question)) {
                $missing_stmt = $pdo->prepare("
                    SELECT sch.Name AS ScholarshipName, dr.DocumentName
                    FROM application a
                    JOIN scholarship sch ON a.ScholarshipID = sch.ScholarshipID
                    JOIN document_requirement dr ON sch.ScholarshipID = dr.ScholarshipID AND COALESCE(dr.IsActive, 1) = 1
                    LEFT JOIN submitted_document sd ON dr.RequirementID = sd.RequirementID AND sd.ApplicationID = a.ApplicationID
                    WHERE a.UserID = ? AND a.Status IN ('Draft', 'Pending', 'Submitted', 'Under Review', 'For Resubmission')
                      AND (sd.SubmittedDocID IS NULL OR sd.FilePath = '' OR sd.FilePath IS NULL)
                    ORDER BY sch.Name ASC, dr.DocumentName ASC
                ");
                $missing_stmt->execute([$userId]);
                $rows = $missing_stmt->fetchAll(PDO::FETCH_ASSOC);

                if (empty($rows)) {
                    $reply = "Good news, **$firstName**! You currently have **no missing documents** on your active applications.\n\n"
                           . "You can still upload reusable files to your Document Vault or review your submitted checklist anytime.\n\n"
                           . "[GOTO:student/requirements.php] [GOTO:student/vault.php]";
                } else {
                    $grouped = [];
                    foreach ($rows as $r) {
                        $grouped[$r['ScholarshipName']][] = $r['DocumentName'];
                    }
                    $lines = ["Here are your current **missing documents**, **$firstName**:\n"];
                    foreach ($grouped as $schName => $docs) {
                        $lines[] = "- **$schName:** " . implode(', ', array_unique($docs));
                    }
                    $lines[] = "\nUpload these files in **Requirements** (or say \"email me my missing documents\" if you want a copy sent to your inbox).\n\n[GOTO:student/requirements.php]";
                    $reply = implode("\n", $lines);
                }
                return ['reply' => $reply, 'source' => 'Live_DB'];
            }

            // 3. Student: Matched Scholarships by Course, Year Level & GPA (live per-student DB check)
            if (preg_match('/\b(match(?:ed|ing)?\s+(?:grant|grants|scholarship|scholarships)|scholarships?\s+match(?:ing)?\s+my|what\s+scholarships?\s+(?:can\s+i|am\s+i|do\s+i|match|fit|qualify))\b/i', $question)) {
                $uStmt = $pdo->prepare("SELECT ProgramID, YearLevel, GPA FROM users WHERE UserID = ?");
                $uStmt->execute([$userId]);
                $student = $uStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $pid = $student['ProgramID'] ?? 0;
                $yl  = $student['YearLevel'] ?? '';
                $gpa = (isset($student['GPA']) && $student['GPA'] !== '' && $student['GPA'] !== null) ? (float) $student['GPA'] : null;

                $sStmt = $pdo->prepare("
                    SELECT s.Name, s.MinimumGWA, s.Deadline
                    FROM scholarship s
                    WHERE s.Status = 'Active'
                      AND s.Deadline >= CURDATE()
                      AND (s.ProgramID = ? OR s.ProgramID IS NULL)
                      AND (s.YearLevel = ? OR s.YearLevel IS NULL OR s.YearLevel = '')
                    ORDER BY s.Deadline ASC, s.MinimumGWA DESC
                ");
                $sStmt->execute([$pid, $yl]);
                $scholarships = $sStmt->fetchAll(PDO::FETCH_ASSOC);

                $matched = [];
                foreach ($scholarships as $s) {
                    $minGwa = (float) ($s['MinimumGWA'] ?? 5.0);
                    if ($gpa === null || $minGwa <= 0 || $gpa <= $minGwa) {
                        $matched[] = $s;
                    }
                }

                if (empty($matched)) {
                    $gpaNote = $gpa !== null ? number_format($gpa, 2) : 'not set yet';
                    $reply = "I checked open scholarships for your profile (GWA: **$gpaNote**), **$firstName**, and didn't find an exact automatic match right now.\n\n"
                           . "Make sure your course, year level, and GWA are up to date in your **Profile**, then browse all open grants in **Scholarships**.\n\n"
                           . "[GOTO:student/profile.php] [GOTO:student/programs.php]";
                } else {
                    $total = count($matched);
                    $top = array_slice($matched, 0, 6);
                    $gpaTxt = $gpa !== null ? " (GWA: **" . number_format($gpa, 2) . "**)" : "";
                    $lines = ["You currently match **$total open scholarship" . ($total === 1 ? '' : 's') . "**$gpaTxt, **$firstName**! Here are your top matches:\n"];
                    foreach ($top as $s) {
                        $dl = date('M j, Y', strtotime($s['Deadline']));
                        $gwaReq = number_format((float) $s['MinimumGWA'], 2);
                        $lines[] = "- **{$s['Name']}** (Min GWA: $gwaReq • Deadline: $dl)";
                    }
                    if ($total > count($top)) {
                        $more = $total - count($top);
                        $lines[] = "- ...plus **$more more** open grants on your Scholarships page.";
                    }
                    $lines[] = "\nOpen **Scholarships** to view full details and apply.\n\n[GOTO:student/programs.php]";
                    $reply = implode("\n", $lines);
                }
                return ['reply' => $reply, 'source' => 'Live_DB'];
            }

            // 4. Student: My Application Status & Waitlist Rank (live per-student DB check)
            if (preg_match('/\b(my\s+application\s+status|status\s+of\s+my\s+application|check\s+my\s+applications?|track\s+my\s+applications?|what\s+is\s+my\s+status)\b/i', $question)) {
                $aStmt = $pdo->prepare("
                    SELECT s.Name AS ScholarshipName, a.Status, w.RankPosition
                    FROM application a
                    JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
                    LEFT JOIN application_waitlist w ON w.ApplicationID = a.ApplicationID
                    WHERE a.UserID = ?
                    ORDER BY a.DateSubmitted DESC
                    LIMIT 8
                ");
                $aStmt->execute([$userId]);
                $apps = $aStmt->fetchAll(PDO::FETCH_ASSOC);

                if (empty($apps)) {
                    $reply = "You haven't submitted any scholarship applications yet, **$firstName**.\n\n"
                           . "Browse your matched scholarships to start your first application!\n\n"
                           . "[GOTO:student/programs.php]";
                } else {
                    $lines = ["Here is your latest **application status**, **$firstName**:\n"];
                    foreach ($apps as $a) {
                        $extra = (!empty($a['RankPosition']) && in_array($a['Status'], ['Waitlisted', 'Waitlist Offered'], true))
                            ? " (Waitlist Rank #{$a['RankPosition']})"
                            : '';
                        $lines[] = "- **{$a['ScholarshipName']}:** {$a['Status']}{$extra}";
                    }
                    $lines[] = "\nOpen **My Applications** to view full activity timelines, submit appeals, or upload updates.\n\n[GOTO:student/applications.php]";
                    $reply = implode("\n", $lines);
                }
                return ['reply' => $reply, 'source' => 'Live_DB'];
            }
        } catch (PDOException $e) {
            return null;
        }

        return null;
    }
}
