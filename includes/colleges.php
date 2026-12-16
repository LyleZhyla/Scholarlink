<?php
// Shared TAU College & Program classification and filter helpers.
// Supports filtering by an entire College (value "college:CET") or a specific Program (value "program:18").

const TAU_COLLEGES = [
    'CAF' => 'CAF — College of Agriculture and Forestry',
    'CAS' => 'CAS — College of Arts and Sciences',
    'CBM' => 'CBM — College of Business and Management',
    'CEd' => 'CEd — College of Education',
    'CET' => 'CET — College of Engineering and Technology',
    'CVM' => 'CVM — College of Veterinary Medicine',
];

function collegeCodeForProgram(?string $programName): string {
    $name = strtolower(trim((string) $programName));
    if ($name === '') return 'OTHER';

    if (preg_match('/veterinary|\bdvm\b/', $name)) return 'CVM';
    if (preg_match('/engineering|information technology|\bbsit\b|\bbsabe\b|\bbsge\b|computer|geodetic|biosystems/', $name)) return 'CET';
    if (preg_match('/education|\bbeed\b|\bbsed\b|\bbeced\b|\bbtled\b|\bbsess\b|exercise|sports|teaching/', $name)) return 'CEd';
    if (preg_match('/business|entrepreneur|agribusiness|tourism|hospitality|account|\bbsba\b|\bbsm\b|\bbstm\b/', $name)) return 'CBM';
    if (preg_match('/agriculture|animal science|\bbas\b|\bbsa\b|\bbsf\b|\bbsft\b|forestry|food tech|fisheries/', $name)) return 'CAF';
    if (preg_match('/economics|psychology|communication|\barts\b|\bbaecon\b|\bbspsych\b|\bbsdc\b|biology|math|political science|social science/', $name)) return 'CAS';
    return 'OTHER';
}

function collegeShortLabel(string $code): string {
    return TAU_COLLEGES[$code] ?? 'Other Programs';
}

function collegeProgramFilterLabel(PDO $pdo, string $normalizedValue): string {
    if ($normalizedValue === '') return '';
    if (str_starts_with($normalizedValue, 'college:')) {
        $code = substr($normalizedValue, 8);
        return 'College: ' . (TAU_COLLEGES[$code] ?? $code);
    }
    if (str_starts_with($normalizedValue, 'program:')) {
        $pid = (int) substr($normalizedValue, 8);
        $all = allProgramsWithColleges($pdo);
        return isset($all[$pid]) ? ('Program: ' . $all[$pid]['name']) : '';
    }
    return '';
}

function allProgramsWithColleges(PDO $pdo): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $rows = $pdo->query("SELECT ProgramID, ProgramName FROM program ORDER BY ProgramName ASC")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $pid = (int) $r['ProgramID'];
        $name = (string) $r['ProgramName'];
        $out[$pid] = [
            'id'      => $pid,
            'name'    => $name,
            'college' => collegeCodeForProgram($name),
        ];
    }
    return $cache = $out;
}

function programIdsForCollege(PDO $pdo, string $collegeCode): array {
    $ids = [];
    foreach (allProgramsWithColleges($pdo) as $p) {
        if ($p['college'] === $collegeCode) $ids[] = $p['id'];
    }
    return $ids;
}

function programNamesForCollege(PDO $pdo, string $collegeCode): array {
    $names = [];
    foreach (allProgramsWithColleges($pdo) as $p) {
        if ($p['college'] === $collegeCode) $names[] = $p['name'];
    }
    return $names;
}

/**
 * Normalizes a filter value coming from $_GET:
 * - "college:CET" -> valid college filter
 * - "program:18" or numeric "18" -> valid program filter ("program:18")
 * - "" -> no filter
 */
function normalizeCollegeProgramFilter(PDO $pdo, string $raw): string {
    $raw = trim($raw);
    if ($raw === '') return '';
    if (str_starts_with($raw, 'college:')) {
        $code = substr($raw, 8);
        return isset(TAU_COLLEGES[$code]) ? ('college:' . $code) : '';
    }
    if (str_starts_with($raw, 'program:')) {
        $pid = (int) substr($raw, 8);
        $all = allProgramsWithColleges($pdo);
        return isset($all[$pid]) ? ('program:' . $pid) : '';
    }
    if (ctype_digit($raw)) {
        $pid = (int) $raw;
        $all = allProgramsWithColleges($pdo);
        return isset($all[$pid]) ? ('program:' . $pid) : '';
    }
    return '';
}

/**
 * Appends a parameterized SQL filter for either a whole college or a specific program.
 * Supports positional (?) or named (:prefix) placeholders.
 */
function appendCollegeProgramSqlFilter(PDO $pdo, string $normalizedValue, string $programIdExpr, string $majorExpr, array &$where, array &$params, bool $useNamed = false, string $prefix = 'cp'): void {
    if ($normalizedValue === '') return;
    $all = allProgramsWithColleges($pdo);

    if (str_starts_with($normalizedValue, 'program:')) {
        $pid = (int) substr($normalizedValue, 8);
        $pname = $all[$pid]['name'] ?? '';
        if ($useNamed) {
            $where[] = "($programIdExpr = :{$prefix}_pid OR ($programIdExpr IS NULL AND $majorExpr = :{$prefix}_pname))";
            $params[":{$prefix}_pid"] = $pid;
            $params[":{$prefix}_pname"] = $pname;
        } else {
            $where[] = "($programIdExpr = ? OR ($programIdExpr IS NULL AND $majorExpr = ?))";
            $params[] = $pid;
            $params[] = $pname;
        }
        return;
    }

    if (str_starts_with($normalizedValue, 'college:')) {
        $code = substr($normalizedValue, 8);
        $ids = programIdsForCollege($pdo, $code);
        $names = programNamesForCollege($pdo, $code);
        if (!$ids) {
            $where[] = '1=0';
            return;
        }
        $idList = implode(',', array_map('intval', $ids));
        if ($names) {
            if ($useNamed) {
                $nameHolders = [];
                foreach ($names as $i => $nm) {
                    $k = ":{$prefix}_m{$i}";
                    $nameHolders[] = $k;
                    $params[$k] = $nm;
                }
                $where[] = "($programIdExpr IN ($idList) OR ($programIdExpr IS NULL AND $majorExpr IN (" . implode(',', $nameHolders) . ")))";
            } else {
                $qMarks = implode(',', array_fill(0, count($names), '?'));
                $where[] = "($programIdExpr IN ($idList) OR ($programIdExpr IS NULL AND $majorExpr IN ($qMarks)))";
                foreach ($names as $nm) $params[] = $nm;
            }
        } else {
            $where[] = "$programIdExpr IN ($idList)";
        }
    }
}

/**
 * Renders <option> and <optgroup> elements for a College / Program <select>.
 * Optional $countsByProgramId maps ProgramID => count (shows counts when provided).
 */
function renderCollegeProgramOptions(PDO $pdo, string $selected = '', array $countsByProgramId = [], string $placeholder = 'All Colleges & Programs', ?array $limitToProgramIds = null): string {
    $all = allProgramsWithColleges($pdo);
    $grouped = [];
    $collegeCounts = [];
    $hasCounts = !empty($countsByProgramId);

    foreach ($all as $pid => $p) {
        if ($limitToProgramIds !== null && !isset($limitToProgramIds[$pid])) continue;
        $code = $p['college'];
        $grouped[$code][] = $p;
        $collegeCounts[$code] = ($collegeCounts[$code] ?? 0) + (int) ($countsByProgramId[$pid] ?? 0);
    }

    $html = '<option value="">' . htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8') . '</option>';

    // 1. Whole-college options
    $collegeOpts = '';
    foreach (TAU_COLLEGES as $code => $label) {
        if (empty($grouped[$code])) continue;
        $val = 'college:' . $code;
        $sel = ($selected === $val) ? ' selected' : '';
        $suffix = $hasCounts ? ' (' . (int) ($collegeCounts[$code] ?? 0) . ')' : '';
        $collegeOpts .= '<option value="' . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . '"' . $sel . '>' . htmlspecialchars($label . $suffix, ENT_QUOTES, 'UTF-8') . '</option>';
    }
    if ($collegeOpts !== '') {
        $html .= '<optgroup label="Filter by College">' . $collegeOpts . '</optgroup>';
    }

    // 2. Individual programs grouped by their college
    foreach (array_merge(array_keys(TAU_COLLEGES), ['OTHER']) as $code) {
        if (empty($grouped[$code])) continue;
        $groupLabel = TAU_COLLEGES[$code] ?? 'Other Programs';
        $html .= '<optgroup label="' . htmlspecialchars($groupLabel, ENT_QUOTES, 'UTF-8') . '">';
        foreach ($grouped[$code] as $p) {
            $val = 'program:' . $p['id'];
            $sel = ($selected === $val) ? ' selected' : '';
            $suffix = $hasCounts ? ' (' . (int) ($countsByProgramId[$p['id']] ?? 0) . ')' : '';
            $html .= '<option value="' . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . '"' . $sel . '>' . htmlspecialchars($p['name'] . $suffix, ENT_QUOTES, 'UTF-8') . '</option>';
        }
        $html .= '</optgroup>';
    }

    return $html;
}
