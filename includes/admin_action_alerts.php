<?php
/**
 * Shared Actionable Bottleneck Alerts widget for Super Admin, Internal Admin, and External Admin dashboards.
 * Only renders cards when there are live items needing attention, scoped strictly to the admin's authority.
 */
if (!function_exists('renderAdminActionAlerts')) {
    function renderAdminActionAlerts(PDO $pdo, string $role, int $user_id): void {
        $scope_sql = '1=1';
        $scope_params = [];
        if ($role === 'Internal_Admin') {
            $scope_sql = "(cu.Role IS NULL OR cu.Role IN ('Internal_Admin', 'Super_Admin'))";
        } elseif ($role === 'External_Admin') {
            $scope_sql = 's.CreatedBy = ?';
            $scope_params[] = $user_id;
        }

        $alerts = [];
        try {
            // 1. Open Appeals (Submitted or Under Review)
            $st = $pdo->prepare("
                SELECT COUNT(*)
                FROM application_appeals ap
                JOIN application a ON a.ApplicationID = ap.ApplicationID
                JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
                LEFT JOIN users cu ON cu.UserID = s.CreatedBy
                WHERE ap.Status IN ('Submitted', 'Under Review') AND $scope_sql
            ");
            $st->execute($scope_params);
            $open_appeals = (int) $st->fetchColumn();
            if ($open_appeals > 0) {
                $alerts[] = [
                    'tone'  => 'amber',
                    'icon'  => '⚖️',
                    'label' => 'Pending Appeals',
                    'count' => $open_appeals,
                    'desc'  => $open_appeals === 1 ? '1 student appeal waiting for review' : "$open_appeals student appeals waiting for review",
                    'href'  => 'appeals.php',
                ];
            }

            // 2. Waitlist Offers Ready to Promote or Waitlisted Applicants with Vacant Slots
            $st = $pdo->prepare("
                SELECT COUNT(*)
                FROM application_waitlist w
                JOIN scholarship s ON s.ScholarshipID = w.ScholarshipID
                LEFT JOIN users cu ON cu.UserID = s.CreatedBy
                WHERE w.Status IN ('Waiting', 'Offered') AND $scope_sql
            ");
            $st->execute($scope_params);
            $waitlist_active = (int) $st->fetchColumn();
            if ($waitlist_active > 0) {
                $alerts[] = [
                    'tone'  => 'blue',
                    'icon'  => '📋',
                    'label' => 'Active Waitlist',
                    'count' => $waitlist_active,
                    'desc'  => "$waitlist_active qualified applicant(s) waiting or offered a slot",
                    'href'  => 'manage_applications.php?tab=waitlist',
                ];
            }

            // 3. Unverified Uploaded Documents
            $st = $pdo->prepare("
                SELECT COUNT(*)
                FROM submitted_document sd
                JOIN application a ON a.ApplicationID = sd.ApplicationID
                JOIN scholarship s ON s.ScholarshipID = a.ScholarshipID
                LEFT JOIN users cu ON cu.UserID = s.CreatedBy
                WHERE sd.VerificationStatus = 'Pending' AND $scope_sql
            ");
            $st->execute($scope_params);
            $pending_docs = (int) $st->fetchColumn();
            if ($pending_docs > 0) {
                $alerts[] = [
                    'tone'  => 'purple',
                    'icon'  => '📎',
                    'label' => 'Unverified Docs',
                    'count' => $pending_docs,
                    'desc'  => "$pending_docs uploaded document(s) pending verification",
                    'href'  => $role === 'External_Admin' ? 'verify.php' : 'manage_applications.php',
                ];
            }

            // 4. Active Scholarships Closing Within 7 Days
            $st = $pdo->prepare("
                SELECT COUNT(*)
                FROM scholarship s
                LEFT JOIN users cu ON cu.UserID = s.CreatedBy
                WHERE s.Status = 'Active'
                  AND s.Deadline BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                  AND $scope_sql
            ");
            $st->execute($scope_params);
            $closing_soon = (int) $st->fetchColumn();
            if ($closing_soon > 0) {
                $alerts[] = [
                    'tone'  => 'red',
                    'icon'  => '⏰',
                    'label' => 'Closing Soon',
                    'count' => $closing_soon,
                    'desc'  => "$closing_soon scholarship(s) closing within 7 days",
                    'href'  => $role === 'Internal_Admin' ? 'programs.php' : 'scholarships.php',
                ];
            }

            // 5. Super Admin: Pending Profile Change Requests
            if ($role === 'Super_Admin') {
                $pending_profile = (int) $pdo->query("SELECT COUNT(*) FROM profile_change_requests WHERE Status = 'Pending'")->fetchColumn();
                if ($pending_profile > 0) {
                    $alerts[] = [
                        'tone'  => 'emerald',
                        'icon'  => '🪪',
                        'label' => 'Profile Requests',
                        'count' => $pending_profile,
                        'desc'  => "$pending_profile student profile update request(s) pending",
                        'href'  => 'profile_requests.php',
                    ];
                }
            }
        } catch (Throwable $e) {
            error_log('Admin action alerts error: ' . $e->getMessage());
            return;
        }

        if (!$alerts) return;

        $tones = [
            'amber'   => 'bg-amber-50 border-amber-200 text-amber-900 hover:border-amber-400',
            'blue'    => 'bg-blue-50 border-blue-200 text-blue-900 hover:border-blue-400',
            'purple'  => 'bg-purple-50 border-purple-200 text-purple-900 hover:border-purple-400',
            'red'     => 'bg-red-50 border-red-200 text-red-900 hover:border-red-400',
            'emerald' => 'bg-emerald-50 border-emerald-200 text-emerald-900 hover:border-emerald-400',
        ];
        ?>
        <section class="mb-8" aria-label="Action Required Alerts">
            <p class="text-[11px] font-black text-slate-400 uppercase tracking-widest mb-3">Needs Your Attention</p>
            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
                <?php foreach ($alerts as $a): $cls = $tones[$a['tone']] ?? $tones['blue']; ?>
                    <a href="<?= htmlspecialchars($a['href']) ?>" class="flex items-center gap-4 p-4 rounded-2xl border transition-all shadow-sm hover:-translate-y-0.5 <?= $cls ?>">
                        <div class="w-11 h-11 rounded-xl bg-white/80 flex items-center justify-center text-xl shrink-0 shadow-sm"><?= $a['icon'] ?></div>
                        <div class="min-w-0 flex-1">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[11px] font-black uppercase tracking-widest truncate"><?= htmlspecialchars($a['label']) ?></span>
                                <span class="px-2 py-0.5 rounded-full bg-white text-slate-900 text-xs font-black shrink-0"><?= (int) $a['count'] ?></span>
                            </div>
                            <p class="text-xs font-semibold opacity-80 mt-0.5 truncate"><?= htmlspecialchars($a['desc']) ?></p>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>
        <?php
    }
}
