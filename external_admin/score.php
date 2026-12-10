<?php
session_start();
include '../includes/session_manager.php';
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['logged_in']) || $_SESSION['role'] !== 'External_Admin') {
    header("Location: ../admin_login.php"); exit();
}

include '../includes/db_connect.php'; 
include '../includes/header.php'; 
include '../includes/external_sidebar.php'; 

$courses = $pdo->query("SELECT DISTINCT Major FROM users WHERE Major IS NOT NULL AND Major != ''")->fetchAll();
// Only the provider's own active scholarships (fetch_live_score.php lists only their applicants too)
$sch_stmt = $pdo->prepare("SELECT DISTINCT s.ScholarshipID,s.Name FROM scholarship s LEFT JOIN application a ON a.ScholarshipID=s.ScholarshipID LEFT JOIN evaluation_assignments ea ON ea.ApplicationID=a.ApplicationID AND ea.AssignmentStatus='Active' WHERE s.Status='Active' AND (s.CreatedBy=? OR ea.EvaluatorID=?) ORDER BY s.Name");
$sch_stmt->execute([$_SESSION['user_id'],$_SESSION['user_id']]);
$scholarships = $sch_stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <header class="mb-8 flex flex-col sm:flex-row sm:items-end justify-between gap-4">
        <div>
            <h2 class="text-3xl lg:text-4xl font-black text-slate-900 tracking-tight">Merit Evaluation</h2>
            <p class="text-slate-500 text-md lg:text-base font-medium mt-1">Score applicants dynamically based on the scholarship's assigned criteria.</p>
        </div>
        
        <div class="flex items-center gap-3 bg-white px-4 py-2 rounded-xl border border-slate-200 shadow-sm shrink-0">
            <span class="text-xs font-bold text-slate-500 uppercase tracking-widest hidden sm:inline">Show:</span>
            <select id="itemsPerPage" onchange="changeItemsPerPage()" class="bg-slate-50 border border-slate-200 text-slate-900 text-sm font-bold rounded-lg focus:ring-green-500 focus:border-green-500 block px-2 py-1 outline-none cursor-pointer">
                <option value="5">5 items</option>
                <option value="10" selected>10 items</option>
                <option value="25">25 items</option>
                <option value="50">50 items</option>
                <option value="999">All items</option>
            </select>
        </div>
    </header>

    <div class="bg-white p-6 rounded-[2rem] border border-slate-200 shadow-sm mb-10">
        <div class="flex flex-wrap items-end gap-5">
            <div class="flex-1 min-w-[200px]">
                <label class="block text-[14px] font-black text-black uppercase tracking-widest mb-2">🔍 Search Applicant</label>
                <input type="search" id="live_search" onkeyup="liveScoreFilter()" placeholder="Name or ID..." autocomplete="off" class="w-full bg-slate-50 border border-slate-100 px-5 py-3.5 rounded-xl font-bold text-sm text-black outline-none focus:ring-2 focus:ring-green-500/20 shadow-inner transition-all">
            </div>
            
            <div class="w-36">
                <label class="block text-[14px] font-black text-black uppercase tracking-widest mb-2">🔍 Year</label>
                <select id="filter_year" onchange="liveScoreFilter()" class="w-full bg-slate-50 border border-slate-100 px-4 py-3.5 rounded-xl font-bold text-sm text-black cursor-pointer shadow-inner outline-none focus:ring-2 focus:ring-green-500/20">
                    <option value="">All</option>
                    <option value="1st Year">1st Year</option>
                    <option value="2nd Year">2nd Year</option>
                    <option value="3rd Year">3rd Year</option>
                    <option value="4th Year">4th Year</option>
                </select>
            </div>

            <div class="flex-1 min-w-[150px]">
                <label class="block text-[14px] font-black text-black uppercase tracking-widest mb-2">🔍 Search Program</label>
                <input type="search" id="filter_course" list="courseList" onchange="updateScholarshipAndFilter(this.value, 'score')" placeholder="Type program..." autocomplete="off" class="w-full bg-slate-50 border border-slate-100 px-5 py-3.5 rounded-xl font-bold text-sm text-black outline-none focus:ring-2 focus:ring-green-500/20 shadow-inner transition-all">
                <datalist id="courseList">
                    <option value="">All Programs</option>
                    <?php foreach($courses as $c): ?>
                        <option value="<?= htmlspecialchars($c['Major']) ?>">
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div class="flex-1 min-w-[200px]">
                <label class="block text-[14px] font-black text-black uppercase tracking-widest mb-2">🔍 Search Scholarship</label>
                <input type="search" id="filter_scholarship" list="scholarshipList" onchange="liveScoreFilter()" placeholder="Type scholarship..." autocomplete="off" class="w-full bg-slate-50 border border-slate-100 px-5 py-3.5 rounded-xl font-bold text-sm text-black outline-none focus:ring-2 focus:ring-green-500/20 shadow-inner transition-all">
                <datalist id="scholarshipList">
                    <option value="">All Scholarships</option>
                    <?php foreach($scholarships as $s): ?>
                        <option value="<?= $s['ScholarshipID'] ?>"><?= htmlspecialchars($s['Name']) ?></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
        </div>
    </div>

    <div id="scoreGrid" class="flex flex-col gap-3"></div>

    <div class="flex flex-col items-center justify-center mt-12 gap-4 border-t border-slate-200 pt-8 pb-10">
        <div id="paginationControls" class="flex flex-wrap justify-center gap-2"></div>
        <div id="pageInfo" class="text-[11px] font-black text-slate-400 uppercase tracking-widest text-center mt-2">
            Showing 1 to X of X Applicants
        </div>
    </div>

    <div id="scoreModal" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-[9999] hidden items-center justify-center p-4">
        <div class="bg-white w-full max-w-4xl rounded-[2.5rem] shadow-2xl overflow-hidden flex flex-col max-h-[90vh]">
            <form action="../actions/process_crud.php" method="POST" class="flex flex-col flex-1 min-h-0">
                <input type="hidden" name="module" value="applications">
                <input type="hidden" name="action" value="score">
                <input type="hidden" id="modalAppId" name="id">
                <input type="hidden" id="finalScoreInput" name="score">

                <div class="p-8 border-b border-slate-100 bg-slate-50 flex justify-between items-center shrink-0">
                    <div>
                        <h3 class="text-xl font-black text-slate-900 uppercase tracking-tight">Merit Rubric</h3>
                        <p id="modalStudentName" class="text-md text-blue-600 font-bold mt-1 uppercase tracking-widest">Name</p>
                    </div>
                    <div class="text-right">
                        <p class="text-3xl font-black text-green-600"><span id="displayTotal">0</span><span class="text-md text-slate-300">/100</span></p>
                    </div>
                </div>

                <div class="p-8 overflow-y-auto flex-1 space-y-6 custom-scrollbar">
                    
                    <div class="grid grid-cols-2 gap-4">
                        <div class="bg-blue-50 p-4 rounded-xl border border-blue-100 col-span-2">
                            <p class="text-[9px] font-black text-blue-500 uppercase tracking-widest mb-1">Declared GWA</p>
                            <p class="font-black text-blue-700 text-lg" id="refGPA"></p>
                        </div>
                    </div>

                    <div class="border-t border-slate-100 pt-6">
                        <h4 class="text-[14px] font-black uppercase tracking-widest mb-4 text-slate-900">Applicant's Form Answers</h4>
                        <div id="modalCustomAnswers" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            </div>
                    </div>

                    <div class="border-t border-slate-100 pt-6">
                        <h4 class="text-[14px] font-black uppercase tracking-widest mb-4 text-slate-900">Scoring Breakdown</h4>
                        <div id="rubricPolicy" class="mb-4 p-4 rounded-xl bg-violet-50 border border-violet-100 text-xs text-violet-800"></div>
                        <div id="dynamicCriteriaContainer" class="space-y-3"></div>
                    </div>
                    <label class="block text-xs font-black uppercase text-slate-500">Overall evaluator comments<textarea name="evaluator_comments" id="evaluatorComments" minlength="10" rows="3" class="mt-2 w-full p-3 rounded-xl border border-slate-200" placeholder="Explain the evaluation result"></textarea></label>
                    <label class="flex items-start gap-3 p-4 rounded-xl bg-amber-50 border border-amber-200 text-sm font-bold text-amber-900"><input type="checkbox" name="coi_certification" value="1" required class="mt-1"><span>I certify that this applicant is not my relative, is not personally known to me, and has no financial, business, or other prohibited relationship with me. This declaration is audited.</span></label>
                </div>

                <div class="p-8 bg-slate-50 border-t border-slate-100 flex justify-end gap-3 shrink-0">
                    <button type="button" onclick="closeScoreModal()" class="px-6 py-3 font-black text-[14px] uppercase tracking-widest text-slate-500 hover:text-red-500 transition-colors">Cancel</button>
                    <button type="submit" id="submitBtn" disabled class="bg-slate-300 text-slate-500 px-10 py-3 rounded-xl font-black text-[14px] uppercase tracking-widest transition-all">Submit Final Score</button>
                </div>
            </form>
        </div>
    </div>

    <div id="conflictModal" class="fixed inset-0 bg-slate-900/60 z-[10001] hidden items-center justify-center p-4"><form action="../actions/process_evaluation_conflict.php" method="post" class="bg-white rounded-3xl p-7 w-full max-w-lg shadow-2xl"><input type="hidden" name="application_id" id="conflictAppId"><h3 class="text-xl font-black">Disclose Conflict of Interest</h3><p id="conflictApplicant" class="text-sm text-slate-500 mt-1"></p><label class="block mt-5 text-xs font-black uppercase text-slate-500">Prohibited relationship<select name="relationship_type" required class="mt-2 w-full p-3 rounded-xl border border-slate-200"><option value="">Select…</option><option>Relative</option><option>Personally Known</option><option>Financial or Business Interest</option><option>Other Prohibited Relationship</option></select></label><label class="block mt-4 text-xs font-black uppercase text-slate-500">Explanation<textarea name="details" minlength="10" required rows="4" class="mt-2 w-full p-3 rounded-xl border border-slate-200"></textarea></label><div class="flex justify-end gap-3 mt-5"><button type="button" onclick="closeConflictModal()" class="px-5 py-3 font-black text-slate-500">Cancel</button><button class="px-5 py-3 rounded-xl bg-red-600 text-white font-black">Disclose and withdraw</button></div></form></div>

    <script>
    const scoreEsc = value => String(value ?? '').replace(/[&<>'"]/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[char]));
    let scoringData = [];
    let currentPage = 1;
    let itemsPerPage = parseInt(document.getElementById('itemsPerPage')?.value) || 10;

    function renderPagination() {
        const totalItems = scoringData.length;
        const totalPages = Math.ceil(totalItems / itemsPerPage) || 1;
        const grid = document.getElementById('scoreGrid');
        grid.innerHTML = '';

        if(totalItems === 0) {
            grid.innerHTML = '<div class="col-span-full bg-white p-10 lg:p-20 rounded-[2rem] border border-slate-200 text-center shadow-sm"><div class="w-16 h-16 bg-slate-50 rounded-2xl flex items-center justify-center text-3xl mx-auto mb-4 grayscale opacity-50">🔍</div><h3 class="text-lg font-black text-slate-900">No Applicants Found</h3><p class="text-slate-500 text-sm mt-1">Adjust your filters to see more students.</p></div>';
            document.getElementById('paginationControls').innerHTML = '';
            document.getElementById('pageInfo').innerText = 'Showing 0 to 0 of 0 Applicants';
            return;
        }

        const start = (currentPage - 1) * itemsPerPage;
        const end = start + itemsPerPage;
        const pageData = scoringData.slice(start, end);

        pageData.forEach(app => {
            grid.insertAdjacentHTML('beforeend', `
                <div class="score-card bg-white rounded-2xl border border-slate-200 shadow-sm hover:shadow-md hover:border-green-300 transition-all flex flex-col lg:flex-row items-start lg:items-center justify-between p-5 relative overflow-hidden group">
                    <div class="absolute top-0 left-0 w-1 h-full bg-green-500"></div>
                    
                    <div class="flex-1 min-w-0 pr-4 lg:pr-8 pl-3 w-full lg:w-auto">
                        <div class="flex items-center gap-3 mb-1.5 flex-wrap">
                            <span class="bg-green-50 text-green-700 px-2 py-0.5 rounded-md text-[9px] font-black uppercase tracking-widest border border-green-200 shrink-0">Awaiting Score</span>
                            <h4 class="text-base font-black text-slate-900 truncate">${scoreEsc(app.FirstName)} ${scoreEsc(app.LastName)}</h4>
                        </div>
                        <div class="flex items-center gap-2 text-xs font-medium text-slate-500 truncate">
                            <span class="text-slate-700 font-bold">ID: ${scoreEsc(app.StudentID_Num || 'N/A')}</span>
                            <span class="hidden md:inline">•</span>
                            <span class="truncate hidden md:inline">${scoreEsc(app.YearLevel || 'N/A')}</span>
                        </div>
                    </div>

                    <div class="hidden md:flex items-center justify-center px-6 border-x border-slate-100 shrink-0 min-w-[200px]">
                        <span class="text-[11px] font-black text-blue-600 uppercase tracking-widest truncate">${scoreEsc(app.scholarship_name)}</span>
                    </div>

                    <div class="mt-4 lg:mt-0 flex items-center justify-end w-full lg:w-auto shrink-0 gap-3 pl-0 lg:pl-6">
                        <button onclick="openConflictModal(${app.ApplicationID})" class="bg-red-50 text-red-700 hover:bg-red-600 hover:text-white px-4 py-2.5 rounded-xl text-[10px] font-black uppercase tracking-widest border border-red-200">Disclose Conflict</button>
                        <button onclick="triggerScoreModal(${app.ApplicationID})" class="bg-slate-900 text-white hover:bg-blue-600 px-6 py-2.5 rounded-xl text-[11px] font-black uppercase tracking-widest transition-all shadow-md active:scale-95 whitespace-nowrap">Evaluate ✍️</button>
                    </div>
                </div>
            `);
        });

        // Pagination Buttons
        let btnHtml = '';
        btnHtml += `<button onclick="changePage(${currentPage - 1})" ${currentPage === 1 ? 'disabled' : ''} class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === 1 ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&larr;</button>`;
        
        let startPage = Math.max(1, currentPage - 1);
        let endPage = Math.min(totalPages, currentPage + 1);

        if (currentPage === 1) endPage = Math.min(totalPages, 3);
        else if (currentPage === totalPages) startPage = Math.max(1, totalPages - 2);

        if (startPage > 1) {
            btnHtml += `<button onclick="changePage(1)" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all bg-white border border-slate-200 text-slate-700 hover:bg-slate-100">1</button>`;
            if (startPage > 2) btnHtml += `<span class="w-10 h-10 flex items-center justify-center text-slate-400 font-bold">...</span>`;
        }

        for(let i = startPage; i <= endPage; i++) {
            btnHtml += `<button onclick="changePage(${i})" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === i ? 'bg-green-600 text-white shadow-md' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">${i}</button>`;
        }

        if (endPage < totalPages) {
            if (endPage < totalPages - 1) btnHtml += `<span class="w-10 h-10 flex items-center justify-center text-slate-400 font-bold">...</span>`;
            btnHtml += `<button onclick="changePage(${totalPages})" class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all bg-white border border-slate-200 text-slate-700 hover:bg-slate-100">${totalPages}</button>`;
        }
        
        btnHtml += `<button onclick="changePage(${currentPage + 1})" ${currentPage === totalPages ? 'disabled' : ''} class="w-10 h-10 rounded-xl font-black text-sm flex items-center justify-center transition-all ${currentPage === totalPages ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'}">&rarr;</button>`;
        
        document.getElementById('paginationControls').innerHTML = btnHtml;
        document.getElementById('pageInfo').innerText = `Showing ${start + 1} to ${Math.min(end, totalItems)} of ${totalItems} Applicants`;
    }

    function changePage(page) {
        const totalPages = Math.ceil(scoringData.length / itemsPerPage);
        if(page < 1 || page > totalPages) return;
        currentPage = page;
        renderPagination();
        document.getElementById('scoreGrid').scrollIntoView({ behavior: 'smooth' });
    }

    function openConflictModal(appId){const app=scoringData.find(a=>a.ApplicationID==appId);if(!app)return;document.getElementById('conflictAppId').value=appId;document.getElementById('conflictApplicant').innerText=`${app.FirstName} ${app.LastName} · ${scoreEsc(app.scholarship_name)}`;document.getElementById('conflictModal').classList.remove('hidden');document.getElementById('conflictModal').classList.add('flex');}
    function closeConflictModal(){document.getElementById('conflictModal').classList.add('hidden');document.getElementById('conflictModal').classList.remove('flex');}

    function changeItemsPerPage() {
        const selector = document.getElementById('itemsPerPage');
        if(selector) {
            itemsPerPage = parseInt(selector.value);
            currentPage = 1;
            renderPagination();
        }
    }

    // Modal and Filter Logic
    function calculateTotal() {
        const inputs = document.querySelectorAll('.dynamic-score-input');
        let total = 0;
        inputs.forEach(input => { const max=parseFloat(input.dataset.max)||1;const weight=parseFloat(input.dataset.weight)||0;total += ((parseFloat(input.value)||0)/max)*weight; });
        total = Math.min(100, Math.round(total * 100) / 100);

        document.getElementById('displayTotal').innerText = total;
        document.getElementById('finalScoreInput').value = total;
        
        const btn = document.getElementById('submitBtn');
        const complete = inputs.length > 0 && Array.from(inputs).every(input => input.value !== '');
        if (complete) {
            btn.disabled = false; 
            btn.className = 'bg-slate-900 text-white px-10 py-3 rounded-xl font-black text-[14px] uppercase tracking-widest hover:bg-green-600 shadow-xl transition-all active:scale-[0.98]'; 
        } else { 
            btn.disabled = true; 
            btn.className = 'bg-slate-300 text-slate-500 px-10 py-3 rounded-xl font-black text-[14px] uppercase tracking-widest transition-all'; 
        }
    }

    function triggerScoreModal(appId) {
        const app = scoringData.find(a => a.ApplicationID == appId);
        if(!app) return;
        
        document.getElementById('modalAppId').value = app.ApplicationID;
        document.querySelector('#scoreModal input[name="coi_certification"]').checked = false;
        document.getElementById('evaluatorComments').value = '';
        document.getElementById('modalStudentName').innerText = app.FirstName + ' ' + app.LastName;
        document.getElementById('refGPA').innerText = app.GPA || 'N/A';

        const escHtml = s => String(s ?? '').replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#39;");

        // ✨ RENDER DYNAMIC CUSTOM ANSWERS (Replacing Essay & Income)
        const ansContainer = document.getElementById('modalCustomAnswers');
        ansContainer.innerHTML = '';
        
        if (app.custom_answers && app.custom_answers.length > 0) {
            app.custom_answers.forEach(ans => {
                let safeAnswer = ans.AnswerText ? escHtml(ans.AnswerText) : '<i>No answer provided</i>';
                let html = `<div class="${ans.FieldType === 'Textarea' ? 'col-span-full' : ''}">
                    <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-2">${escHtml(ans.FieldName)}</p>`;
                
                if (ans.FieldType === 'Textarea') {
                    html += `<div class="p-5 bg-slate-50 rounded-xl border border-slate-100 text-sm text-slate-700 leading-relaxed whitespace-pre-wrap font-medium">${safeAnswer}</div>`;
                } else {
                    html += `<p class="font-bold text-slate-900 text-sm p-4 bg-slate-50 border border-slate-100 rounded-xl">${safeAnswer}</p>`;
                }
                html += `</div>`;
                ansContainer.innerHTML += html;
            });
        } else {
            ansContainer.innerHTML = '<p class="text-sm font-medium text-slate-400 italic col-span-full">No custom form answers provided for this application.</p>';
        }

        // Render Dynamic Criteria Scoring
        const container = document.getElementById('dynamicCriteriaContainer');
        container.innerHTML = '';

        const rubric = app.Rubric || {}; let criteria = rubric.criteria || [];
        document.getElementById('rubricPolicy').innerHTML = `<b>Passing score:</b> ${escHtml(rubric.PassingScore || 75)}/100 &nbsp; <b>Tie breaker:</b> ${escHtml(rubric.TieBreakingRules || 'Highest score, GWA, then submission time.')}`;
        document.getElementById('evaluatorComments').required = !!parseInt(rubric.GeneralCommentsRequired || 0);

        if (criteria.length > 0) {
            criteria.forEach(crit => {
                const critId = parseInt(crit.CriteriaID, 10) || 0;
                const maxScore = parseFloat(crit.MaximumScore) || 0;
                const weightPct = parseFloat(crit.WeightPercent) || 0;
                container.innerHTML += `
                    <div class="bg-white p-4 border border-slate-200 rounded-xl grid md:grid-cols-[1fr_9rem_1fr] items-center gap-4 hover:border-purple-300 transition-colors">
                        <label class="text-md font-black uppercase tracking-wide text-black">${escHtml(crit.CriteriaName)}<span class="block text-[10px] text-violet-600">${weightPct}% weight · max ${maxScore}</span></label>
                        <input name="criteria_scores[${critId}]" data-max="${maxScore}" data-weight="${weightPct}" type="number" oninput="calculateTotal()" required min="0" max="${maxScore}" step="0.01" placeholder="Score" class="dynamic-score-input w-full bg-slate-50 border border-slate-200 px-3 py-2 rounded-lg font-black text-black text-center">
                        <input name="criteria_comments[${critId}]" ${parseInt(crit.CommentRequired||0)?'required minlength="5"':''} placeholder="${parseInt(crit.CommentRequired||0)?'Required comment':'Optional comment'}" class="w-full bg-slate-50 border border-slate-200 px-3 py-2 rounded-lg text-sm">
                    </div>`;
            });
        } else {
            container.innerHTML = `<div class="p-4 bg-red-50 text-red-700 rounded-xl font-bold">This scholarship has no active rubric criteria. Configure its scoring rubric first.</div>`;
        }

        document.getElementById('displayTotal').innerText = '0';
        document.getElementById('finalScoreInput').value = '0';
        document.getElementById('submitBtn').disabled = true;
        document.getElementById('submitBtn').className = 'bg-slate-300 text-slate-500 px-10 py-3 rounded-xl font-black text-[14px] uppercase tracking-widest transition-all';
        document.getElementById('scoreModal').classList.remove('hidden');
        document.getElementById('scoreModal').classList.add('flex');
    }

    function closeScoreModal() { document.getElementById('scoreModal').classList.add('hidden'); }
    document.getElementById('scoreModal').addEventListener('click', function(e) { if(e.target === this) closeScoreModal(); });

    function liveScoreFilter() {
        const search = document.getElementById('live_search').value;
        const year = document.getElementById('filter_year').value;
        const course = document.getElementById('filter_course').value;
        const scholarship = document.getElementById('filter_scholarship').value;

        const params = new URLSearchParams({ search, year, course, scholarship_name: scholarship }).toString();
        fetch(`../actions/fetch_live_score.php?${params}`)
            .then(res => res.json())
            .then(data => {
                scoringData = data;
                currentPage = 1;
                renderPagination();
            });
    }

    function updateScholarshipAndFilter(major, type) {
        const schList = document.getElementById('scholarshipList');
        fetch(`../actions/get_scholarships_by_program.php?major=${encodeURIComponent(major)}`)
            .then(res => res.json())
            .then(data => {
                schList.innerHTML = '<option value="">All Scholarships</option>';
                data.forEach(sch => {
                    const opt = document.createElement('option');
                    opt.value = sch.Name; 
                    schList.appendChild(opt);
                });
                if(type === 'score') liveScoreFilter();
            });
    }

    window.onload = liveScoreFilter;
    </script>
</main>
<?php include '../includes/footer.php'; ?>
