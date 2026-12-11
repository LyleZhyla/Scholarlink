<?php
// ✨ FORM BUILDER VIEW (shared by the Internal, External and Super Admin portals)
// The form is shown exactly as students see it; admins add, edit, reorder and delete questions in place.
// Expects: $pdo, $scholarship (row), $back_url. Saves through actions/save_application_form.php.
require_once __DIR__ . '/form_fields.php';
require_once __DIR__ . '/pdf_templates.php';

require_once __DIR__ . '/form_versions.php';

// The form as saved (questions, PDF changes); includes/form_versions.php keeps the same shape for every version
$form_state = loadFormState($pdo, (int) $scholarship['ScholarshipID']);
$builder_fields = $form_state['fields'];

$doc_stmt = $pdo->prepare("SELECT DocumentName FROM document_requirement WHERE ScholarshipID = ? AND IsActive = 1 ORDER BY RequirementID ASC");
$doc_stmt->execute([$scholarship['ScholarshipID']]);
$builder_documents = $doc_stmt->fetchAll(PDO::FETCH_COLUMN);

$answered_stmt = $pdo->prepare("SELECT COUNT(*) FROM application WHERE ScholarshipID = ?");
$answered_stmt->execute([$scholarship['ScholarshipID']]);
$application_count = (int) $answered_stmt->fetchColumn();

$field_types = [];
foreach (FORM_FIELD_TYPES as $key => [$label, $icon, $needsOptions]) {
    $field_types[$key] = ['label' => $label, 'icon' => $icon, 'options' => $needsOptions];
}
$auto_types = getAutoFillTypes($pdo);

// Official PDF forms this admin can use (built-in + their own uploads): fillable fields and which ones the profile fills
$pdf_templates = [];
foreach (visiblePdfTemplates($pdo, $_SESSION['role'], (int) $_SESSION['user_id'], $scholarship['FormTemplate'] ?? null) as $file => $t) {
    $pdf_templates[$file] = $t + ['fields' => getPdfTemplateFields($file), 'auto' => profilePdfFieldNames($file)];
}
$chosen_template = isset($pdf_templates[$scholarship['FormTemplate'] ?? '']) ? $scholarship['FormTemplate'] : '';

// Edits to the PDF's printed content, in order; 'break' = where a page that grew continues on a new printed page
// (worked out again in the designer, see pageBreakAt)
$pdf_edits = array_values(array_filter($form_state['edits'], fn($e) => $e['kind'] !== 'break'));
$pdf_breaks = array_values(array_filter($form_state['edits'], fn($e) => $e['kind'] === 'break'));
// Fields of the PDF this scholarship hid or moved in the PDF designer
$pdf_overrides = $form_state['overrides'];
// The Word-style document (when the scholarship has one) and which form prints
$form_mode = $form_state['mode'] ?? 'pdf';
$form_document = $form_state['document'] ?? null;
$default_template = defaultPdfTemplate($scholarship['Name']);
?>

<!-- The admin header doesn't load Font Awesome; the builder's icons need it -->
<link rel="stylesheet" href="../assets/lib/fontawesome/css/all.min.css">

<link rel="stylesheet" href="../assets/css/form_builder.css?v=<?= @filemtime(__DIR__ . '/../assets/css/form_builder.css') ?: '1' ?>">

<main class="flex-1 p-5 lg:p-10 lg:ml-72 bg-slate-50/50 min-h-screen transition-all duration-300">
    <!-- STICKY BAR -->
    <header class="sticky top-0 z-40 -mx-5 lg:-mx-10 -mt-5 lg:-mt-10 mb-8 px-5 lg:px-10 py-4 bg-white/90 backdrop-blur border-b border-slate-200 flex flex-col md:flex-row md:items-center justify-between gap-3">
        <div class="flex items-center gap-4 min-w-0">
            <a href="<?= htmlspecialchars($back_url) ?>" class="w-10 h-10 shrink-0 bg-white border border-slate-200 rounded-xl flex items-center justify-center text-slate-500 hover:text-slate-900 transition-all" title="Back">
                <i class="fas fa-arrow-left"></i>
            </a>
            <div class="min-w-0">
                <p class="text-[10px] font-black text-blue-600 uppercase tracking-widest">Application Form Builder</p>
                <p class="text-xs text-slate-500 font-medium truncate">
                    <?php if (!empty($scholarship['FormUpdatedAt'])): ?>
                        Last saved <span id="fbSavedAt"><?= date('M j, Y g:i A', strtotime($scholarship['FormUpdatedAt'])) ?></span>
                    <?php else: ?>
                        <span id="fbSavedAt">Not customised yet</span>
                    <?php endif; ?>
                    <span id="fbDirty" class="hidden text-amber-600 font-black"> · <i class="fas fa-circle text-[6px] align-middle"></i> Unsaved changes</span>
                </p>
            </div>
        </div>
        <div class="flex items-center gap-2 shrink-0">
            <button type="button" onclick="openFormHistory()" title="Earlier versions of this form" class="bg-white border border-slate-200 text-slate-700 hover:border-slate-900 px-4 py-2.5 rounded-xl text-[11px] font-black uppercase tracking-widest transition-all"><i class="fas fa-clock-rotate-left"></i> History</button>
            <button type="button" id="fbRedoBtn" onclick="redoChange()" disabled title="Redo (Ctrl+Y)" class="order-last bg-white border border-slate-200 text-slate-700 hover:border-slate-900 px-4 py-2.5 rounded-xl text-[11px] font-black uppercase tracking-widest transition-all disabled:opacity-40 disabled:cursor-not-allowed"><i class="fas fa-rotate-right"></i> Redo</button>
            <button type="button" id="fbUndoBtn" onclick="undoChange()" disabled title="Undo (Ctrl+Z)" class="bg-white border border-slate-200 text-slate-700 hover:border-slate-900 px-4 py-2.5 rounded-xl text-[11px] font-black uppercase tracking-widest transition-all disabled:opacity-40 disabled:cursor-not-allowed"><i class="fas fa-rotate-left"></i> Undo</button>
            <button type="button" id="fbPreviewBtn" onclick="togglePreview()" class="bg-white border border-slate-200 text-slate-700 hover:border-slate-900 px-4 py-2.5 rounded-xl text-[11px] font-black uppercase tracking-widest transition-all">
                <i class="fas fa-eye"></i> <span>Preview as student</span>
            </button>
            <button type="button" id="fbSaveBtn" onclick="saveForm()" class="bg-slate-900 text-white px-5 py-2.5 rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-blue-600 transition-all shadow-lg disabled:opacity-50">
                <i class="fas fa-floppy-disk"></i> Save Form
            </button>
        </div>
    </header>

    <div class="max-w-7xl mx-auto">
        <div id="fbVersionBar" class="hidden mb-5 px-5 py-4 rounded-2xl bg-amber-50 border border-amber-300 text-amber-900 text-sm font-bold flex flex-wrap items-center gap-3"></div>
        <div id="fbAlert" class="hidden mb-5 px-5 py-4 rounded-2xl text-sm font-bold"></div>
        <?php if ($application_count > 0): ?>
            <p class="mb-4 text-xs font-bold text-amber-700"><i class="fas fa-circle-info"></i> <?= $application_count ?> application<?= $application_count === 1 ? ' has' : 's have' ?> already been submitted — removed fields are archived so those answers are kept.</p>
        <?php endif; ?>

        <div id="fbLayout" class="grid lg:grid-cols-[300px_minmax(0,1fr)] gap-6 items-start">
            <!-- FORM ELEMENTS: drag onto the form, or click to add after the selected field -->
            <aside id="fbPalette" class="lg:sticky lg:top-24 bg-white border border-slate-200 rounded-2xl shadow-sm lg:max-h-[calc(100vh-7.5rem)] lg:overflow-y-auto">
                <div class="px-5 py-4 border-b border-slate-100 flex items-center gap-2.5">
                    <i class="fas fa-clipboard-list text-orange-500 text-lg"></i>
                    <h2 class="text-base font-black text-slate-900">Form elements</h2>
                </div>
                <p id="fbPaletteHint" class="px-5 pt-3 text-xs font-medium text-slate-500">Drag an element onto the form — between two rows, or beside a field to put them side by side. Or click it to add it after the selected field.</p>
                <div id="fbPaletteGroups" class="p-3 space-y-2"></div>
            </aside>

            <section class="min-w-0">
                <div class="flex bg-white border border-slate-200 rounded-2xl mb-5 overflow-hidden" role="tablist">
                    <button type="button" role="tab" data-fbtab="edit" onclick="showTab('edit')" class="fb-tabbtn active">Edit<span class="count" id="fbQuestionCount">0</span></button>
                    <button type="button" role="tab" data-fbtab="preview" onclick="showTab('preview')" class="fb-tabbtn">Preview</button>
                    <button type="button" role="tab" data-fbtab="pdf" onclick="showTab('pdf')" class="fb-tabbtn">PDF form<span class="count" id="fbPdfCount">–</span></button>
                </div>

                <!-- EDIT: the fields as rows -->
                <div id="fbTabEdit">
                    <div class="bg-white border border-slate-200 rounded-2xl p-5 mb-4">
                        <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Application form</p>
                        <h2 class="text-xl lg:text-2xl font-black text-slate-900 tracking-tight">Apply for <?= htmlspecialchars($scholarship['Name']) ?></h2>
                        <textarea id="fbInstructions" rows="2" oninput="markDirty(); autoGrow(this);" placeholder="✏️ Instructions shown at the top of the form (optional)"
                            class="mt-3 w-full p-3 bg-blue-50 border border-blue-100 rounded-xl text-sm text-blue-900 font-medium outline-none resize-none focus:ring-4 focus:ring-blue-500/10 focus:border-blue-400 placeholder:text-blue-300"><?= htmlspecialchars($scholarship['FormInstructions'] ?? '') ?></textarea>
                    </div>
                    <div id="fbCanvas" class="space-y-3 min-h-[120px]"></div>
                    <button type="button" onclick="addElement(JSON.stringify({ type: 'Text', edit: true }), true)" class="w-full mt-3 py-4 rounded-2xl border-2 border-dashed border-blue-200 text-blue-600 hover:bg-blue-50 hover:border-blue-400 text-sm font-black uppercase tracking-widest transition-all">
                        <i class="fas fa-plus"></i> Add field
                    </button>
                    <p class="text-xs font-medium text-slate-400 mt-4"><i class="fas fa-lock"></i> Every form also asks for the student's GWA and the required documents (<?= count($builder_documents) ?>), which are set in the scholarship settings.</p>
                </div>

                <!-- PREVIEW: exactly what students see (mirrors student/apply_form.php) -->
                <div id="fbTabPreview" class="hidden">
                    <div class="bg-white p-6 lg:p-10 rounded-[2rem] border border-slate-200 shadow-sm space-y-8">
                        <div>
                            <h2 class="text-2xl lg:text-3xl font-black text-slate-900 tracking-tight leading-tight">Apply for <?= htmlspecialchars($scholarship['Name']) ?></h2>
                            <p class="text-slate-500 font-medium text-xs lg:text-sm mt-1">Complete the dynamic form and upload your requirements.</p>
                        </div>
                        <div class="space-y-4">
                            <h3 class="text-sm font-black text-slate-900 uppercase tracking-widest border-b border-slate-100 pb-2">Academic Profile</h3>
                            <div>
                                <label class="text-[10px] font-black text-slate-400 uppercase tracking-widest block mb-2">Declared GWA / GPA</label>
                                <div class="w-full p-4 bg-slate-50 border border-slate-200 rounded-xl font-bold text-slate-400">1.50</div>
                            </div>
                        </div>
                        <div class="space-y-4">
                            <h3 class="text-sm font-black text-slate-900 uppercase tracking-widest border-b border-slate-100 pb-2">Application Questions</h3>
                            <div id="fbInstructionsBox" class="hidden p-4 bg-blue-50 border border-blue-100 rounded-xl text-sm text-blue-900 font-medium whitespace-pre-line"></div>
                            <div id="fbPreviewCanvas" class="grid sm:grid-cols-2 gap-x-4 gap-y-6"></div>
                        </div>
                        <div class="space-y-4">
                            <h3 class="text-sm font-black text-slate-900 uppercase tracking-widest border-b border-slate-100 pb-2">Required Documents</h3>
                            <?php if (empty($builder_documents)): ?>
                                <p class="text-xs text-slate-400 font-bold">No documents required.</p>
                            <?php endif; ?>
                            <?php foreach ($builder_documents as $doc): ?>
                                <div class="flex items-center justify-between p-4 border border-slate-200 rounded-xl bg-slate-50 gap-4">
                                    <div>
                                        <p class="font-bold text-slate-900 text-sm"><?= htmlspecialchars($doc) ?></p>
                                        <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mt-1">Pending Upload</p>
                                    </div>
                                    <span class="bg-blue-100 text-blue-700 px-4 py-2 rounded-lg text-xs font-black uppercase tracking-widest">From Vault</span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="flex justify-end pt-2">
                            <span class="w-full sm:w-auto text-center bg-slate-900/90 text-white px-10 py-4 rounded-xl font-black text-sm uppercase tracking-widest cursor-not-allowed">Submit Application</span>
                        </div>
                    </div>
                </div>

        <!-- OFFICIAL PDF FORM: which template is printed, and which of its fields the questions fill -->
        <div id="fbTabPdf" class="hidden">
        <!-- Which form students print -->
        <div class="grid md:grid-cols-2 gap-3 mb-5" role="radiogroup" aria-label="The printed form">
            <button type="button" role="radio" data-formmode="pdf" onclick="setFormMode('pdf')" class="fb-mode">
                <i class="fas fa-file-pdf text-red-600"></i>
                <span><b>Official PDF form</b><small>Students' answers are printed on the official PDF. Edit it in the PDF designer.</small></span>
            </button>
            <button type="button" role="radio" data-formmode="document" onclick="setFormMode('document')" class="fb-mode">
                <i class="fas fa-file-word text-blue-700"></i>
                <span><b>Word-style document</b><small>Write the form like in Microsoft Word: text, tables, pictures, header and footer. It becomes the PDF.</small></span>
            </button>
        </div>
        <div id="fbModeDoc" class="hidden bg-white border border-slate-200 rounded-[1.5rem] p-6 shadow-sm flex flex-col md:flex-row md:items-center gap-5">
            <div class="w-14 h-14 shrink-0 rounded-2xl bg-blue-50 text-blue-700 flex items-center justify-center text-2xl"><i class="fas fa-file-word"></i></div>
            <div class="flex-1 min-w-0">
                <h3 class="text-lg font-black text-slate-900">Edit the document</h3>
                <p class="text-sm font-medium text-slate-500">It works like Word: type, change the font and size, add tables and pictures, and write the header and footer. <b>Insert answer</b> puts a student's answer in the text. Tip: copy the form from its Word file and paste it in.</p>
                <p id="fbDocInfo" class="text-xs font-bold text-slate-400 mt-1"></p>
            </div>
            <div class="flex flex-col gap-2 shrink-0">
                <button type="button" id="fbDocOpen" onclick="openDocEditor()" class="px-5 py-3 rounded-xl bg-blue-700 text-white text-[11px] font-black uppercase tracking-widest hover:bg-blue-800"><i class="fas fa-pen"></i> Open the document</button>
                <button type="button" onclick="convertPdfToDocument()" class="px-5 py-2.5 rounded-xl bg-white border border-blue-200 text-blue-700 text-[11px] font-black uppercase tracking-widest hover:bg-blue-50"><i class="fas fa-wand-magic-sparkles"></i> Copy the official PDF into it</button>
                <button type="button" onclick="previewDocument()" class="px-5 py-2.5 rounded-xl bg-white border border-slate-200 text-slate-700 text-[11px] font-black uppercase tracking-widest hover:border-slate-900"><i class="fas fa-eye"></i> Preview PDF</button>
            </div>
        </div>
        <div id="fbModePdf">
        <div class="bg-white border border-slate-200 rounded-[1.5rem] p-5 shadow-sm">
            <p class="text-sm font-bold text-slate-600 mb-4">Pick the official PDF students' answers are printed on. Below, the form is read line by line so you can change it.</p>
            <div class="flex flex-col md:flex-row md:items-center gap-4">
                <div class="w-11 h-11 shrink-0 rounded-xl bg-red-50 text-red-600 flex items-center justify-center text-lg"><i class="fas fa-file-pdf"></i></div>
                <div class="flex-1 min-w-0">
                    <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Official PDF form <span class="normal-case tracking-normal font-bold">(from the /forms folder)</span></p>
                    <select id="fbTemplate" onchange="changeTemplate(this.value)" class="mt-1 w-full bg-slate-50 border border-slate-200 rounded-xl px-3 py-2.5 text-sm font-bold outline-none focus:border-blue-500 cursor-pointer">
                        <option value="">Automatic — <?= htmlspecialchars($pdf_templates[$default_template]['label'] ?? $default_template) ?></option>
                        <?php foreach ($pdf_templates as $file => $t): ?>
                            <option value="<?= htmlspecialchars($file) ?>" <?= $file === $chosen_template ? 'selected' : '' ?>><?= htmlspecialchars($t['label']) ?><?= $t['custom'] ? ' (uploaded)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-1 mt-2 text-xs font-black">
                        <button type="button" onclick="toggleUploadPanel()" class="text-blue-600 hover:underline"><i class="fas fa-upload"></i> Upload your own PDF form</button>
                        <button type="button" id="fbDeleteTemplate" onclick="deleteUploadedTemplate()" class="hidden text-red-600 hover:underline"><i class="fas fa-trash-can"></i> Delete this uploaded form</button>
                    </div>
                    <!-- Upload your own PDF form -->
                    <div id="fbUploadPanel" class="hidden mt-3 p-4 rounded-xl bg-blue-50 border border-blue-100 space-y-3">
                        <div class="grid sm:grid-cols-2 gap-3">
                            <input type="text" id="fbUploadLabel" maxlength="150" placeholder="Form name, e.g. DOST Application Form 2026" class="bg-white border border-slate-200 rounded-lg px-3 py-2 text-sm font-bold outline-none focus:border-blue-500">
                            <input type="file" id="fbUploadFile" accept="application/pdf,.pdf" class="text-xs font-bold text-slate-600 file:mr-2 file:py-2 file:px-3 file:rounded-lg file:border-0 file:bg-blue-600 file:text-white file:font-black">
                        </div>
                        <p class="text-[11px] text-slate-600 leading-relaxed">
                            <strong>Any PDF works</strong> (10 MB max). A <strong>fillable PDF</strong> keeps its own fields. A <strong>plain or scanned PDF</strong> works too: open the PDF designer and draw boxes where the answers go. Only you (and the Super Admin) will see the forms you upload.
                        </p>
                        <div class="flex gap-2">
                            <button type="button" id="fbUploadBtn" onclick="uploadTemplate()" class="bg-blue-600 text-white px-4 py-2 rounded-lg text-xs font-black uppercase tracking-widest hover:bg-blue-700 disabled:opacity-50"><i class="fas fa-upload"></i> Upload &amp; use for this scholarship</button>
                            <button type="button" onclick="toggleUploadPanel()" class="px-4 py-2 rounded-lg text-xs font-black text-slate-500 hover:bg-white">Cancel</button>
                        </div>
                    </div>
                </div>
                <button type="button" onclick="openPdfDesigner()" class="shrink-0 self-stretch md:self-end bg-red-600 text-white px-4 py-2.5 rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-red-700 transition-all shadow-md">
                    <i class="fas fa-pen-ruler"></i> Open PDF designer
                </button>
                <div class="md:w-56 shrink-0">
                    <div class="flex items-center justify-between text-xs font-black mb-1.5">
                        <span class="text-slate-500 uppercase tracking-widest">PDF fields filled</span>
                        <span id="pdfCoverageText" class="text-slate-900"></span>
                    </div>
                    <div class="h-2.5 rounded-full bg-slate-100 overflow-hidden"><div id="pdfCoverageBar" class="h-full rounded-full bg-gradient-to-r from-emerald-500 to-green-600 transition-all"></div></div>
                </div>
            </div>
            <details id="pdfMissingPanel" class="mt-4 group">
                <summary class="cursor-pointer text-sm font-black text-blue-600 select-none"><i class="fas fa-chevron-right text-xs transition-transform group-open:rotate-90"></i> <span id="pdfMissingSummary"></span></summary>
                <p class="text-xs text-slate-500 mt-3 mb-2">These fields on the PDF are still blank. Click one to add a question that fills it. Fields marked ☑ are checkboxes on the PDF and become a Yes / No question.</p>
                <div id="pdfMissingList" class="flex flex-wrap gap-2"></div>
            </details>
        </div>

        <!-- The PDF is edited in the PDF designer: the form line by line beside the real page, and its history -->
        <div class="mt-5 bg-white border border-slate-200 rounded-[1.5rem] p-6 shadow-sm flex flex-col md:flex-row md:items-center gap-5">
            <div class="w-14 h-14 shrink-0 rounded-2xl bg-red-50 text-red-600 flex items-center justify-center text-2xl"><i class="fas fa-pen-ruler"></i></div>
            <div class="flex-1 min-w-0">
                <h3 class="text-lg font-black text-slate-900">Edit the PDF form</h3>
                <p class="text-sm font-medium text-slate-500">The PDF designer shows the form line by line beside the real page. Click a line and it lights up on the PDF; change its words or blanks, move it, copy it or add new lines and questions. <b>History</b> brings back an earlier version and shows what is different.</p>
            </div>
            <div class="flex flex-col gap-2 shrink-0">
                <button type="button" onclick="openPdfDesigner()" class="px-5 py-3 rounded-xl bg-red-600 text-white text-[11px] font-black uppercase tracking-widest hover:bg-red-700"><i class="fas fa-pen-ruler"></i> Open the PDF designer</button>
                <button type="button" onclick="openFormHistory()" class="px-5 py-2.5 rounded-xl bg-white border border-slate-200 text-slate-700 text-[11px] font-black uppercase tracking-widest hover:border-slate-900"><i class="fas fa-clock-rotate-left"></i> History</button>
            </div>
        </div>
        </div>
        </div>

            </section>
        </div>
    </div>
</main>

<!-- EDIT ONE FIELD (its pencil) -->
<div id="fieldEditor" class="hidden fixed inset-0 z-[9990] bg-slate-900/50 backdrop-blur-sm items-start justify-center p-4 overflow-y-auto" role="dialog" aria-modal="true" aria-label="Edit field" onmousedown="if (event.target === this) closeEditor()">
    <div id="fieldEditorBody" class="w-full max-w-2xl mt-10 mb-10"></div>
</div>
<div id="fbDropMark" class="hidden"></div>
<div id="pdGapMenu" class="hidden" role="menu" aria-label="Add to the PDF here"></div>

<!-- EDIT ONE PART OF THE PDF (its pencil on the PDF form tab) -->
<div id="pdfTileEditor" class="hidden fixed inset-0 z-[9999] bg-slate-900/50 backdrop-blur-sm items-start justify-center p-4 overflow-y-auto" role="dialog" aria-modal="true" aria-label="Edit this part of the PDF" onmousedown="if (event.target === this) closePdfTile(true)">
    <div id="pdfTileEditorBody" class="w-full max-w-xl mt-16 mb-10 bg-white rounded-2xl shadow-2xl p-6"></div>
</div>

<!-- PDF DESIGNER: the real PDF with its fields and the boxes admins draw -->
<div id="pdfDesigner" class="hidden fixed inset-0 z-[9998] bg-slate-900/80 backdrop-blur-sm flex flex-col">
    <div class="bg-white px-4 lg:px-6 py-3 flex flex-wrap items-center justify-between gap-3 shadow-lg">
        <div class="min-w-0">
            <p class="text-[10px] font-black text-red-600 uppercase tracking-widest"><i class="fas fa-file-pdf"></i> PDF Designer</p>
            <p id="pdTitle" class="text-sm font-black text-slate-900 truncate"></p>
        </div>
        <div class="flex flex-wrap items-center justify-center gap-2 flex-1 min-w-0">
            <!-- Home: how text looks (what is being typed, or the text selected) -->
            <div id="pdRibbon" class="pd-ribbon" role="toolbar" aria-label="Text">
                <select id="rbFont" title="Font" onchange="ribbonSet('font', this.value)">
                    <option value="Helvetica" style="font-family:Arial,Helvetica,sans-serif">Helvetica</option>
                    <option value="Times" style="font-family:'Times New Roman',Times,serif">Times</option>
                    <option value="Courier" style="font-family:'Courier New',monospace">Courier</option>
                </select>
                <input id="rbSize" type="text" inputmode="decimal" list="fbSizeList" autocomplete="off" title="Size: type one (like 8.5) or pick one · Ctrl+] / Ctrl+[ bigger / smaller"
                    onfocus="this.select()" onkeydown="if (event.key === 'Enter') { event.preventDefault(); this.blur(); }"
                    onchange="const v = sizeValue(this.value); if (v === null) { syncRibbon(); return; } ribbonSet('size', v)">
                <datalist id="fbSizeList"></datalist>
                <span class="rb-sep"></span>
                <button type="button" class="rb" data-rb="bold" title="Bold (Ctrl+B)" onmousedown="event.preventDefault()" onclick="ribbonToggle('bold')"><b>B</b></button>
                <button type="button" class="rb" data-rb="italic" title="Italic (Ctrl+I)" onmousedown="event.preventDefault()" onclick="ribbonToggle('italic')"><i class="font-serif">I</i></button>
                <button type="button" class="rb" data-rb="underline" title="Underline (Ctrl+U)" onmousedown="event.preventDefault()" onclick="ribbonToggle('underline')"><u>U</u></button>
                <label class="rb rb-color" title="Text colour"><span class="font-black">A</span><span id="rbColorBar" class="rb-colorbar"></span><input type="color" id="rbColor" oninput="ribbonSet('color', this.value)"></label>
                <span class="rb-sep"></span>
                <button type="button" class="rb" data-rb-align="left" title="Align left (Ctrl+L)" onmousedown="event.preventDefault()" onclick="ribbonSet('align', 'left')"><i class="fas fa-align-left"></i></button>
                <button type="button" class="rb" data-rb-align="center" title="Center (Ctrl+E)" onmousedown="event.preventDefault()" onclick="ribbonSet('align', 'center')"><i class="fas fa-align-center"></i></button>
                <button type="button" class="rb" data-rb-align="right" title="Align right (Ctrl+R)" onmousedown="event.preventDefault()" onclick="ribbonSet('align', 'right')"><i class="fas fa-align-right"></i></button>
                <span class="rb-sep"></span>
                <button type="button" class="rb rb-wide" title="Insert something under the selected line" onmousedown="event.preventDefault()" onclick="openInsertMenu(event)"><i class="fas fa-plus"></i> Insert <i class="fas fa-caret-down text-[9px]"></i></button>
            </div>
            <div class="inline-flex flex-wrap rounded-xl bg-slate-100 p-1 gap-0.5" role="toolbar" aria-label="PDF tools">
                <button type="button" data-tool="boxes" onclick="pickTool('boxes')" class="pd-tool px-3 py-2 rounded-lg text-[11px] font-black"><i class="fas fa-square-plus"></i> Answer boxes</button>
                <button type="button" data-tool="select" onclick="pickTool('select')" class="pd-tool px-3 py-2 rounded-lg text-[11px] font-black"><i class="fas fa-i-cursor"></i> Select &amp; type</button>
                <button type="button" data-tool="addtext" onclick="pickTool('addtext')" class="pd-tool px-3 py-2 rounded-lg text-[11px] font-black"><i class="fas fa-font"></i> Add text</button>
                <button type="button" data-tool="erase" onclick="pickTool('erase')" class="pd-tool px-3 py-2 rounded-lg text-[11px] font-black"><i class="fas fa-eraser"></i> Erase</button>
                <button type="button" data-tool="row" onclick="pickTool('row')" class="pd-tool px-3 py-2 rounded-lg text-[11px] font-black"><i class="fas fa-grip-lines"></i> Insert row</button>
                <button type="button" data-tool="column" onclick="pickTool('column')" class="pd-tool px-3 py-2 rounded-lg text-[11px] font-black"><i class="fas fa-grip-lines-vertical"></i> Insert column</button>
            </div>
            <button type="button" id="pdRedoBtn" onclick="redoChange()" disabled title="Redo (Ctrl+Y)" class="fb-undo order-last px-3 py-2 rounded-xl border border-slate-200 bg-white text-[11px] font-black text-slate-700 hover:border-slate-900 disabled:opacity-40 disabled:cursor-not-allowed"><i class="fas fa-rotate-right"></i> Redo</button>
            <button type="button" id="pdUndoBtn" onclick="undoChange()" disabled title="Undo (Ctrl+Z)" class="fb-undo px-3 py-2 rounded-xl border border-slate-200 bg-white text-[11px] font-black text-slate-700 hover:border-slate-900 disabled:opacity-40 disabled:cursor-not-allowed"><i class="fas fa-rotate-left"></i> Undo</button>
        </div>
        <button type="button" onclick="closePdfDesigner()" class="bg-slate-900 text-white px-5 py-2.5 rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-blue-600">Done</button>
    </div>
    <div class="flex-1 min-h-0 flex flex-col lg:flex-row">
        <!-- LEFT: the form line by line (click one to see it on the PDF), and the earlier versions -->
        <aside id="pdLeft" class="lg:w-[330px] 2xl:w-[400px] shrink-0 bg-slate-50 border-b lg:border-b-0 lg:border-r border-slate-200 flex flex-col min-h-0 max-h-[45vh] lg:max-h-none">
            <div class="flex bg-white border-b border-slate-200 shrink-0" role="tablist">
                <button type="button" data-pdside="lines" onclick="showDesignerSide('lines')" class="pd-side-tab active"><i class="fas fa-list"></i> Lines</button>
                <button type="button" data-pdside="history" onclick="showDesignerSide('history')" class="pd-side-tab"><i class="fas fa-clock-rotate-left"></i> History</button>
            </div>
            <div id="pdSideLines" class="flex-1 min-h-0 overflow-y-auto p-3">
                <details id="pdAddBox" class="pd-add mb-3">
                    <summary><span><i class="fas fa-plus"></i> Add to the PDF</span><i class="fas fa-chevron-down chev"></i></summary>
                    <p class="text-[11px] text-slate-500 px-1 pt-2">Click a line below, then an element: it goes on a new line under it. Or drag an element onto a line (next to what is there) or between two lines. Quicker: hover between two lines and press ＋.</p>
                    <div id="pdPalette" class="pt-2 space-y-2"></div>
                </details>
                <p class="text-[11px] font-medium text-slate-500 mb-2 px-1">Click a line or a part to light it up on the PDF. <b>✎</b> edits · <b>🗑</b> removes · hover <b>between two lines</b> and press <b>＋</b> to add something there · <b>⋮⋮</b> or the arrows move a line.</p>
                <div id="pdfRows"></div>
            </div>
            <div id="pdSideHistory" class="hidden flex-1 min-h-0 overflow-y-auto p-3">
                <p class="text-[11px] font-medium text-slate-500 mb-3 px-1">Every save is kept. Open one to see it on the PDF: what is different from your form now lights up. Restore it, or go back.</p>
                <div id="pdHistory" class="space-y-2"></div>
            </div>
        </aside>
        <div class="flex-1 min-h-0 min-w-0 flex flex-col relative">
            <div class="zoom-bar absolute right-5 bottom-4 z-20" role="group" aria-label="Zoom">
                <button type="button" onclick="setPdZoom(pdZoom - 0.1)" title="Zoom out (Ctrl + mouse wheel)">−</button>
                <span id="pdZoomVal" class="zoom-val">100%</span>
                <button type="button" onclick="setPdZoom(pdZoom + 0.1)" title="Zoom in (Ctrl + mouse wheel)">+</button>
                <button type="button" onclick="setPdZoom(1)" title="Back to 100%">Fit</button>
            </div>
            <div id="pdVersionBar" class="hidden shrink-0 px-6 py-2.5 bg-amber-300 text-amber-950 text-xs font-black flex flex-wrap items-center gap-3"></div>
            <div id="pdToast" class="hidden shrink-0 px-6 py-2 text-xs font-black"></div>
            <div id="pdHint" class="shrink-0 px-6 py-2.5 bg-slate-800 text-white text-xs font-bold flex items-center gap-2"></div>
            <div id="pdPages" class="flex-1 min-h-0 overflow-auto p-6 pt-8"></div>
        </div>
        <aside class="lg:w-80 shrink-0 bg-white border-t lg:border-t-0 lg:border-l border-slate-200 overflow-y-auto max-h-[45vh] lg:max-h-none">
            <div id="pdSelected" class="p-4 border-b border-slate-100"></div>
            <div id="pdQuestionsWrap" class="p-4 border-b border-slate-100">
                <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-2">Questions</p>
                <div id="pdQuestions" class="space-y-1"></div>
            </div>
            <div id="pdChangedWrap" class="p-4">
                <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-2">Changed PDF fields</p>
                <div id="pdChanged" class="space-y-1"></div>
            </div>
            <div id="pdEditsWrap" class="hidden p-4">
                <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest mb-2">Content edits</p>
                <div id="pdEdits" class="space-y-1"></div>
            </div>
        </aside>
    </div>
</div>

<!-- WORD-STYLE DOCUMENT: TinyMCE (assets/lib/tinymce) on a page with a header and a footer -->
<div id="docEditor" class="hidden fixed inset-0 z-[9998] bg-slate-300 flex-col" role="dialog" aria-modal="true" aria-label="Word-style document">
    <div class="bg-white px-4 py-2.5 flex flex-wrap items-center gap-3 shadow-sm">
        <div class="min-w-0 flex items-center gap-3">
            <div class="min-w-0">
                <p class="text-[10px] font-black text-blue-700 uppercase tracking-widest"><i class="fas fa-file-word"></i> Word-style document</p>
                <p class="text-sm font-black text-slate-900 truncate">Application form · <?= htmlspecialchars($scholarship['Name']) ?></p>
            </div>
            <span id="docSaveBadge" class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-black uppercase tracking-widest bg-emerald-50 text-emerald-700 border border-emerald-200 shrink-0">
                <i class="fas fa-check-circle"></i> Saved
            </span>
        </div>
        <div class="ml-auto flex flex-wrap items-center gap-2">
            <label class="text-[11px] font-black text-slate-500 uppercase tracking-widest">Paper
                <select id="docPaper" onchange="setDocPaper(this.value)" class="ml-1 bg-slate-50 border border-slate-200 rounded-lg px-2 py-1.5 text-xs font-bold normal-case tracking-normal">
                    <option value="A4">A4</option><option value="Letter">Letter (8.5 × 11 in)</option><option value="Legal">Legal / long (8.5 × 14 in)</option>
                </select>
            </label>
            <button type="button" onclick="convertPdfToDocument()" title="Make the document again from the official PDF" class="px-3.5 py-2 rounded-xl border border-blue-200 bg-white text-[11px] font-black uppercase tracking-widest text-blue-700 hover:bg-blue-50"><i class="fas fa-wand-magic-sparkles"></i> Copy PDF</button>
            <button type="button" id="docSampleToggle" onclick="toggleDocSamplePreview()" title="Temporarily fill fields with a demo student's info to check wrapping and page breaks" class="px-3.5 py-2 rounded-xl border border-emerald-200 bg-white text-[11px] font-black uppercase tracking-widest text-emerald-700 hover:bg-emerald-50"><i class="fas fa-user-check"></i> Sample Data</button>
            <button type="button" id="docPrintToggle" onclick="togglePrintPane()" title="See the real printed pages beside the document, kept up to date as you type" class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white text-[11px] font-black uppercase tracking-widest text-slate-700 hover:border-slate-900"><i class="fas fa-table-columns"></i> Printed pages</button>
            <button type="button" onclick="previewDocument()" class="px-3.5 py-2 rounded-xl border border-slate-200 bg-white text-[11px] font-black uppercase tracking-widest text-slate-700 hover:border-slate-900"><i class="fas fa-eye"></i> Preview PDF</button>
            <button type="button" id="docSaveBtn" onclick="saveDocFromEditor()" title="Save form changes now (Ctrl+S)" class="bg-emerald-600 hover:bg-emerald-700 text-white px-4 py-2 rounded-xl text-[11px] font-black uppercase tracking-widest shadow-sm active:scale-95 transition-all"><i class="fas fa-floppy-disk"></i> Save</button>
            <button type="button" onclick="closeDocEditor()" class="bg-slate-900 text-white px-4 py-2 rounded-xl text-[11px] font-black uppercase tracking-widest hover:bg-blue-600">Done</button>
        </div>
    </div>
    <div id="docToolbar" class="bg-white border-y border-slate-200 min-h-[42px]"><p id="docToolbarHint" class="px-4 py-3 text-xs font-bold text-slate-500"><i class="fas fa-i-cursor"></i> Click in the page to type. The toolbar appears here.</p></div>
    <div id="docSampleBanner" class="hidden bg-emerald-50 border-b border-emerald-200 px-4 py-1.5 text-xs font-bold text-emerald-800 flex items-center justify-between gap-3">
        <span><i class="fas fa-eye"></i> <strong>Sample Student Preview Mode</strong> — showing realistic demo data (editing paused; your real placeholders stay safe).</span>
        <button type="button" onclick="toggleDocSamplePreview(false)" class="px-3 py-1 rounded-lg bg-emerald-600 text-white text-[10px] font-black uppercase tracking-widest hover:bg-emerald-700">Exit Sample Preview</button>
    </div>
    <div class="flex-1 min-h-0 flex">
    <div id="docScroll" class="flex-1 min-w-0 overflow-auto py-8 px-4">
        <div id="docPage" class="doc-page">
            <div id="docSheets" class="doc-sheets"></div>
            <div class="doc-zone" data-zone="Header"><div id="docHeader" class="doc-part"></div></div>
            <div id="docBody" class="doc-part doc-body"></div>
            <div class="doc-zone" data-zone="Footer"><div id="docFooter" class="doc-part"></div></div>
        </div>
    </div>
    <!-- the real printed pages (the same PDF a student gets, answer spots shown by name), beside the document -->
    <aside id="docPrintPane" class="hidden w-[400px] max-w-[45vw] shrink-0 bg-slate-600 border-l border-slate-400 flex-col min-h-0">
        <div class="flex items-center gap-2 px-3 py-2 bg-white border-b border-slate-200">
            <p class="text-[11px] font-black text-slate-700 uppercase tracking-widest">Printed pages</p>
            <span id="docPrintInfo" class="text-[11px] font-semibold text-slate-500 truncate"></span>
            <button type="button" onclick="refreshPrintPane()" title="Make the printed pages again now" class="ml-auto px-2.5 py-1 rounded-lg border border-slate-200 text-[11px] font-black text-slate-700 hover:border-slate-900"><i class="fas fa-rotate"></i></button>
        </div>
        <div id="docPrintPages" class="flex-1 min-h-0 overflow-auto p-3 space-y-3"></div>
    </aside>
    </div>
    <div class="bg-white border-t border-slate-200 px-4 py-1.5 text-[11px] font-medium text-slate-500 flex items-center justify-between gap-3 relative">
        <span id="docStatus" class="truncate font-semibold"></span>
        <div class="flex items-center gap-3 shrink-0">
            <div class="relative">
                <button type="button" onclick="document.getElementById('docShortcutsPop').classList.toggle('hidden')" class="px-2.5 py-1 rounded-lg border border-slate-200 bg-slate-50 hover:bg-slate-100 text-[10px] font-black uppercase tracking-widest text-slate-600">
                    <i class="fas fa-keyboard"></i> Shortcuts &amp; Tips
                </button>
                <div id="docShortcutsPop" class="hidden absolute right-0 bottom-9 w-80 bg-white border border-slate-200 rounded-2xl shadow-2xl p-4 text-[11px] text-slate-600 z-50 space-y-1.5">
                    <div class="flex items-center justify-between pb-1.5 border-b border-slate-100">
                        <span class="font-black uppercase tracking-widest text-slate-800 text-[10px]">Word Shortcuts &amp; Tips</span>
                        <button type="button" onclick="document.getElementById('docShortcutsPop').classList.add('hidden')" class="text-slate-400 hover:text-slate-700 font-black">&times;</button>
                    </div>
                    <p><b>Ctrl+S</b> Save · <b>Ctrl+P</b> Preview PDF · <b>Ctrl+Z / Y</b> Undo / Redo</p>
                    <p><b>Ctrl+B / I / U</b> Bold / Italic / Underline · <b>Ctrl+E / L / R / J</b> Align</p>
                    <p><b>Ctrl+] / [</b> Font size up/down · <b>Ctrl+Enter</b> New page · <b>Ctrl+Space</b> Clear formatting</p>
                    <p class="pt-1 border-t border-slate-100 text-slate-500"><b>Tip:</b> Use <b>Insert answer</b> in the toolbar to place student fields, or copy/paste directly from Microsoft Word.</p>
                </div>
            </div>
            <span class="zoom-bar" role="group" aria-label="Zoom">
                <button type="button" onclick="setDocZoom(docZoom - 0.1)" title="Zoom out (Ctrl + mouse wheel)">−</button>
                <span id="docZoomVal" class="zoom-val">100%</span>
                <button type="button" onclick="setDocZoom(docZoom + 0.1)" title="Zoom in (Ctrl + mouse wheel)">+</button>
                <span class="w-px h-4 bg-slate-200 mx-0.5"></span>
                <button type="button" onclick="setDocZoom(1)" title="Reset zoom to 100%" class="text-[10px] uppercase tracking-wider">Reset</button>
            </span>
        </div>
    </div>
</div>

<!-- Crop a picture of the Word-style document -->
<div id="docCrop" class="hidden fixed inset-0 z-[10000] bg-slate-900/70 items-center justify-center p-4" role="dialog" aria-modal="true" aria-label="Crop the picture">
    <div class="bg-white rounded-2xl shadow-2xl p-5 max-w-[95vw]">
        <p class="text-sm font-black text-slate-900">Crop the picture</p>
        <p class="text-xs font-semibold text-slate-500 mb-3">Drag on the picture to choose the part to keep. Drag the box to move it, or its corners to resize it.</p>
        <div class="text-center bg-slate-100 rounded-xl p-3 overflow-auto max-h-[68vh]"><div id="docCropStage" class="crop-stage"></div></div>
        <div class="flex flex-wrap justify-end gap-2 mt-4">
            <button type="button" onclick="cropReset()" class="px-4 py-2 rounded-xl border border-slate-200 text-[11px] font-black uppercase tracking-widest text-slate-700 hover:border-slate-900">Whole picture</button>
            <button type="button" onclick="closeCrop()" class="px-4 py-2 rounded-xl border border-slate-200 text-[11px] font-black uppercase tracking-widest text-slate-700 hover:border-slate-900">Cancel</button>
            <button type="button" id="docCropApply" onclick="applyCrop()" class="px-5 py-2 rounded-xl bg-blue-700 text-white text-[11px] font-black uppercase tracking-widest hover:bg-blue-800"><i class="fas fa-crop-simple"></i> Crop</button>
        </div>
    </div>
</div>

<!-- pdf.js renders the official PDF inside the designer -->
<script src="../assets/lib/pdfjs/pdf.min.js"></script>
<script>
    const FB_SCHOLARSHIP_ID =<?= (int) $scholarship['ScholarshipID'] ?>;
    const FB_SCHOLARSHIP_NAME = <?= json_encode($scholarship['Name'] ?? 'TAU Merit Scholarship') ?>;
    const FB_TYPES = <?= json_encode($field_types) ?>;
    const FB_AUTO_TYPES = <?= json_encode($auto_types) ?>;
    const FB_PDF_TEMPLATES = <?= json_encode($pdf_templates) ?>;
    const FB_DEFAULT_TEMPLATE = <?= json_encode($default_template) ?>;
    let fbTemplate = <?= json_encode($chosen_template) ?>;
    // This scholarship's changes to the PDF's own fields: { name: { action: 'hide' } | { action: 'move', box } }
    let fbOverrides = <?= json_encode((object) $pdf_overrides) ?>;
    let fbFields = <?= json_encode($builder_fields) ?>;
    let fbEditingKey = null;
    let fbDirty = false;
    let fbKeySeq = 0;
    let fbSelectedKey = null;   // new fields go right after the selected one's row
    let fbTab = 'edit';
    fbFields.forEach(f => f.key = 'k' + (++fbKeySeq));
    // Edits to the PDF's printed content: [{ kind: 'erase'|'text'|'row'|'column', page, x, y, w, h, text, font, size, bold, cover }]
    // 'row' / 'column' insert a copy of the strip x,y,w,h (cover = copy its lines and labels; otherwise blank space), see layoutPieces()
    let fbEdits = <?= json_encode(array_values($pdf_edits)) ?>;
    let fbSavedBreaks = <?= json_encode($pdf_breaks) ?>;
    // Which form prints ('pdf' | 'document') and the Word-style document ({ body, header, footer, paper, header_mm, footer_mm })
    let fbFormMode = <?= json_encode($form_mode) ?>;
    let fbDoc = <?= json_encode($form_document) ?>;
    let fbDocStale = false;
    let docEditorsStarting = null;   // the PDF form was changed since the document was copied from it
    fbEdits.forEach(e => e.key = 'e' + (++fbKeySeq));

</script>
<script src="../assets/js/form_builder.js?v=<?= @filemtime(__DIR__ . '/../assets/js/form_builder.js') ?: '1' ?>"></script>
