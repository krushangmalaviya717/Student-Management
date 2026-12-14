<?php
$pageTitle = 'Learning Catalog & Materials';
require_once __DIR__ . '/../includes/auth.php';
require_login();
if (!has_any_permission(['students.view', 'notices.manage'])) {
    require_permission('students.view');
}
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/LearningService.php';
require_once __DIR__ . '/../includes/services/MeasurementService.php';
require_once __DIR__ . '/../includes/components/kpi_card.php';

LearningService::ensureSchema();
MeasurementService::ensureSchema();
$pdo = db();
$categories = LearningService::categories();
$difficulties = LearningService::difficulties();
$batches = $pdo->query("SELECT id, name FROM batches WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

$designDir = __DIR__ . '/../uploads/learning_designs';
$materialDir = __DIR__ . '/../uploads/learning_materials';
if (!is_dir($designDir)) @mkdir($designDir, 0755, true);
if (!is_dir($materialDir)) @mkdir($materialDir, 0755, true);

$activeTab = $_GET['tab'] ?? 'designs';
if (!in_array($activeTab, ['designs', 'materials', 'selections', 'measurements', 'student_meas'], true)) {
    $activeTab = 'designs';
}

// Export Student Selections CSV
if ($activeTab === 'selections' && isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="student_design_selections_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['Student Name', 'Reg No', 'Mobile', 'Category', 'Design', 'Status', 'Teacher Note', 'Selected On']);
    $rows = $pdo->query("
        SELECT s.name, s.registration_no, s.student_mobile, d.category, d.title, ssd.status, ssd.teacher_note, ssd.created_at
        FROM student_selected_designs ssd
        JOIN students s ON s.id = ssd.student_id
        JOIN learning_designs d ON d.id = ssd.design_id
        ORDER BY ssd.created_at DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['name'],
            $r['registration_no'] ?: '-',
            $r['student_mobile'],
            $categories[$r['category']] ?? $r['category'],
            $r['title'],
            ucfirst($r['status']),
            $r['teacher_note'] ?? '',
            $r['created_at'],
        ]);
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'save_design') {
            $editId = (int)($_POST['design_id'] ?? 0);
            $category = $_POST['category'] ?? 'other';
            if (!isset($categories[$category])) $category = 'other';
            $title = trim((string)($_POST['title'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            $difficulty = $_POST['difficulty'] ?? 'basic';
            if (!isset($difficulties[$difficulty])) $difficulty = 'basic';
            $estDays = max(1, min(60, (int)($_POST['est_days'] ?? 2)));

            if ($title === '') {
                throw new RuntimeException('Design title is required.');
            }

            $newRelPath = null;
            if (!empty($_FILES['image']['tmp_name']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                    throw new RuntimeException('Only JPG, PNG, or WEBP images are allowed for designs.');
                }
                $fname = 'design_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                if (!move_uploaded_file($_FILES['image']['tmp_name'], $designDir . '/' . $fname)) {
                    throw new RuntimeException('Failed to save uploaded design photo.');
                }
                $newRelPath = 'uploads/learning_designs/' . $fname;
            }

            if ($editId > 0) {
                if ($newRelPath) {
                    $old = $pdo->prepare("SELECT image_path FROM learning_designs WHERE id = ?");
                    $old->execute([$editId]);
                    $oldPath = $old->fetchColumn();
                    if ($oldPath && is_file(__DIR__ . '/../' . $oldPath)) @unlink(__DIR__ . '/../' . $oldPath);
                    $pdo->prepare("UPDATE learning_designs SET category=?, title=?, description=?, difficulty=?, est_days=?, image_path=? WHERE id=?")
                        ->execute([$category, $title, $desc ?: null, $difficulty, $estDays, $newRelPath, $editId]);
                } else {
                    $pdo->prepare("UPDATE learning_designs SET category=?, title=?, description=?, difficulty=?, est_days=? WHERE id=?")
                        ->execute([$category, $title, $desc ?: null, $difficulty, $estDays, $editId]);
                }
                flash('success', 'Design updated successfully.');
            } else {
                if (!$newRelPath) {
                    throw new RuntimeException('Please upload a design photo (JPG/PNG/WEBP).');
                }
                $pdo->prepare("INSERT INTO learning_designs (category, title, description, difficulty, est_days, image_path) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$category, $title, $desc ?: null, $difficulty, $estDays, $newRelPath]);
                flash('success', 'Design added to catalog.');
            }
            $activeTab = 'designs';
        } elseif ($action === 'toggle_design') {
            $id = (int)($_POST['id'] ?? 0);
            $pdo->prepare("UPDATE learning_designs SET is_active = 1 - is_active WHERE id = ?")->execute([$id]);
            flash('success', 'Design visibility updated.');
            $activeTab = 'designs';
        } elseif ($action === 'delete_design') {
            $id = (int)($_POST['id'] ?? 0);
            $row = $pdo->prepare("SELECT image_path FROM learning_designs WHERE id = ?");
            $row->execute([$id]);
            $imgPath = $row->fetchColumn();
            $pdo->prepare("DELETE FROM student_selected_designs WHERE design_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM learning_designs WHERE id = ?")->execute([$id]);
            if ($imgPath && is_file(__DIR__ . '/../' . $imgPath)) @unlink(__DIR__ . '/../' . $imgPath);
            flash('success', 'Design deleted.');
            $activeTab = 'designs';
        } elseif ($action === 'save_material') {
            $editId = (int)($_POST['material_id'] ?? 0);
            $category = $_POST['category'] ?? 'other';
            if (!isset($categories[$category])) $category = 'other';
            $batchId = !empty($_POST['batch_id']) ? (int)$_POST['batch_id'] : null;
            $title = trim((string)($_POST['title'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            if ($title === '') {
                throw new RuntimeException('Material title is required.');
            }

            $newRelPath = null;
            $newType = null;
            if (!empty($_FILES['material_file']['tmp_name']) && $_FILES['material_file']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['material_file']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
                    throw new RuntimeException('Only JPG, PNG, WEBP, or PDF files are allowed.');
                }
                $newType = ($ext === 'pdf') ? 'pdf' : 'image';
                $fname = 'mat_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
                if (!move_uploaded_file($_FILES['material_file']['tmp_name'], $materialDir . '/' . $fname)) {
                    throw new RuntimeException('Failed to save uploaded material.');
                }
                $newRelPath = 'uploads/learning_materials/' . $fname;
            }

            if ($editId > 0) {
                if ($newRelPath) {
                    $old = $pdo->prepare("SELECT file_path FROM learning_materials WHERE id = ?");
                    $old->execute([$editId]);
                    $oldPath = $old->fetchColumn();
                    if ($oldPath && is_file(__DIR__ . '/../' . $oldPath)) @unlink(__DIR__ . '/../' . $oldPath);
                    $pdo->prepare("UPDATE learning_materials SET category=?, batch_id=?, title=?, description=?, material_type=?, file_path=? WHERE id=?")
                        ->execute([$category, $batchId, $title, $desc ?: null, $newType, $newRelPath, $editId]);
                } else {
                    $pdo->prepare("UPDATE learning_materials SET category=?, batch_id=?, title=?, description=? WHERE id=?")
                        ->execute([$category, $batchId, $title, $desc ?: null, $editId]);
                }
                flash('success', 'Class material updated.');
            } else {
                if (!$newRelPath) {
                    throw new RuntimeException('Please upload a chart/diagram image or PDF.');
                }
                $pdo->prepare("INSERT INTO learning_materials (category, batch_id, title, description, material_type, file_path) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$category, $batchId, $title, $desc ?: null, $newType, $newRelPath]);
                flash('success', 'Protected class material uploaded.');
            }
            $activeTab = 'materials';
        } elseif ($action === 'toggle_material') {
            $id = (int)($_POST['id'] ?? 0);
            $pdo->prepare("UPDATE learning_materials SET is_active = 1 - is_active WHERE id = ?")->execute([$id]);
            flash('success', 'Material visibility updated.');
            $activeTab = 'materials';
        } elseif ($action === 'delete_material') {
            $id = (int)($_POST['id'] ?? 0);
            $row = $pdo->prepare("SELECT file_path FROM learning_materials WHERE id = ?");
            $row->execute([$id]);
            $fPath = $row->fetchColumn();
            $pdo->prepare("DELETE FROM learning_materials WHERE id = ?")->execute([$id]);
            if ($fPath && is_file(__DIR__ . '/../' . $fPath)) @unlink(__DIR__ . '/../' . $fPath);
            flash('success', 'Material deleted.');
            $activeTab = 'materials';
        } elseif ($action === 'update_selection_status') {
            $selId = (int)($_POST['selection_id'] ?? 0);
            $st = $_POST['status'] ?? 'requested';
            if (!in_array($st, ['requested', 'in_progress', 'completed'], true)) $st = 'requested';
            $note = trim((string)($_POST['teacher_note'] ?? ''));
            $pdo->prepare("UPDATE student_selected_designs SET status = ?, teacher_note = ? WHERE id = ?")
                ->execute([$st, $note ?: null, $selId]);
            flash('success', 'Student design progress updated.');
            $activeTab = 'selections';
        } elseif ($action === 'save_meas_template') {
            $tplId = (int)($_POST['tpl_id'] ?? 0);
            $name = trim((string)($_POST['tpl_name'] ?? ''));
            $rawFields = trim((string)($_POST['tpl_fields'] ?? ''));
            $fieldsArr = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $rawFields))));
            if ($name === '' || empty($fieldsArr)) {
                throw new RuntimeException('Garment name and at least one measurement field are required.');
            }
            $fieldsJson = json_encode($fieldsArr, JSON_UNESCAPED_UNICODE);
            if ($tplId > 0) {
                $pdo->prepare("UPDATE measurement_templates SET name = ?, fields_json = ? WHERE id = ?")
                    ->execute([$name, $fieldsJson, $tplId]);
                flash('success', 'Measurement template updated.');
            } else {
                $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $name));
                $slug = trim($slug, '_') ?: ('tpl_' . time());
                $chk = $pdo->prepare("SELECT COUNT(*) FROM measurement_templates WHERE slug = ?");
                $chk->execute([$slug]);
                if ((int)$chk->fetchColumn() > 0) $slug .= '_' . rand(10, 99);
                $pdo->prepare("INSERT INTO measurement_templates (slug, name, fields_json) VALUES (?, ?, ?)")
                    ->execute([$slug, $name, $fieldsJson]);
                flash('success', 'New measurement template added.');
            }
            $activeTab = 'measurements';
        } elseif ($action === 'toggle_meas_template') {
            $tplId = (int)($_POST['id'] ?? 0);
            $pdo->prepare("UPDATE measurement_templates SET is_active = 1 - is_active WHERE id = ?")->execute([$tplId]);
            flash('success', 'Template visibility updated.');
            $activeTab = 'measurements';
        } elseif ($action === 'delete_meas_template') {
            $tplId = (int)($_POST['id'] ?? 0);
            $pdo->prepare("DELETE FROM measurement_templates WHERE id = ?")->execute([$tplId]);
            flash('success', 'Template deleted.');
            $activeTab = 'measurements';
        } elseif ($action === 'add_category') {
            $catName = trim((string)($_POST['new_cat_name'] ?? ''));
            $returnTab = $_POST['return_tab'] ?? 'designs';
            if (!in_array($returnTab, ['designs', 'materials'], true)) $returnTab = 'designs';
            if ($catName === '') {
                throw new RuntimeException('Category name is required.');
            }
            $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', $catName));
            $slug = trim($slug, '_') ?: ('cat_' . time());
            $chk = $pdo->prepare("SELECT COUNT(*) FROM learning_categories WHERE slug = ?");
            $chk->execute([$slug]);
            if ((int)$chk->fetchColumn() > 0) $slug .= '_' . rand(10, 99);
            $pdo->prepare("INSERT INTO learning_categories (slug, name, sort_order) VALUES (?, ?, 50)")
                ->execute([$slug, $catName]);
            flash('success', 'Category "' . $catName . '" added!');
            $activeTab = $returnTab;
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    header('Location: learning_catalog.php?tab=' . urlencode($activeTab));
    exit;
}

// Filters
$q = trim((string)($_GET['q'] ?? ''));
$fCat = trim((string)($_GET['cat'] ?? 'all'));
$fState = trim((string)($_GET['state'] ?? 'all'));

$designs = $pdo->query("
    SELECT d.*, (SELECT COUNT(*) FROM student_selected_designs ssd WHERE ssd.design_id = d.id) AS pick_count
    FROM learning_designs d
    ORDER BY d.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$materials = $pdo->query("
    SELECT m.*, b.name AS batch_name
    FROM learning_materials m
    LEFT JOIN batches b ON b.id = m.batch_id
    ORDER BY m.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$selections = $pdo->query("
    SELECT ssd.id AS sel_id, ssd.status AS sel_status, ssd.teacher_note, ssd.created_at,
           s.id AS student_id, s.name AS student_name, s.registration_no, s.student_mobile,
           d.category, d.title AS design_title, d.image_path
    FROM student_selected_designs ssd
    JOIN students s ON s.id = ssd.student_id
    JOIN learning_designs d ON d.id = ssd.design_id
    ORDER BY ssd.created_at DESC
    LIMIT 200
")->fetchAll(PDO::FETCH_ASSOC);

$measTemplates = $pdo->query("SELECT * FROM measurement_templates ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

$studentMeas = $pdo->query("
    SELECT sm.*, s.name AS student_name, s.registration_no
    FROM student_measurements sm
    JOIN students s ON s.id = sm.student_id
    ORDER BY sm.updated_at DESC
    LIMIT 150
")->fetchAll(PDO::FETCH_ASSOC);

$activeDesignsCount = count(array_filter($designs, fn($d) => (int)$d['is_active'] === 1));
$activeMaterialsCount = count(array_filter($materials, fn($m) => (int)$m['is_active'] === 1));

require_once __DIR__ . '/../includes/layout_header.php';
?>

<style>
.lc-filter-bar {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    align-items: center;
    margin-bottom: 16px;
}
.lc-filter-bar input,
.lc-filter-bar select {
    max-width: 220px;
}
.lc-design-grid {
    column-count: 3;
    column-gap: 16px;
}
@media (max-width: 1150px) {
    .lc-design-grid { column-count: 2; }
}
@media (max-width: 600px) {
    .lc-design-grid { column-count: 1; }
}
.lc-design-card {
    break-inside: avoid;
    margin-bottom: 16px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: 14px;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    transition: transform 0.14s ease, box-shadow 0.14s ease;
}
.lc-design-card:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-md);
}
.lc-design-thumb {
    position: relative;
    background: var(--surface-subtle);
    overflow: hidden;
    cursor: pointer;
}
.lc-design-thumb img {
    width: 100%;
    height: auto;
    display: block;
}
.lc-design-thumb .lc-state-pill {
    position: absolute;
    top: 8px;
    right: 8px;
}
.lc-design-body {
    padding: 12px;
    display: flex;
    flex-direction: column;
    gap: 6px;
    flex: 1;
}
.lc-design-actions {
    padding: 10px 12px;
    border-top: 1px solid var(--border);
    background: var(--surface-subtle);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
}
.lc-upload-preview {
    width: 100%;
    height: 150px;
    border: 1.5px dashed var(--border);
    border-radius: 10px;
    background: var(--surface-subtle);
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    margin-bottom: 10px;
    color: var(--muted);
    font-size: 12.5px;
}
.lc-upload-preview img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.lc-lightbox {
    position: fixed;
    inset: 0;
    z-index: 9999;
    background: rgba(15, 23, 42, 0.82);
    display: none;
    align-items: center;
    justify-content: center;
    padding: 20px;
}
.lc-lightbox.is-open {
    display: flex;
}
.lc-lightbox-box {
    background: var(--surface);
    border-radius: 14px;
    max-width: 720px;
    width: 100%;
    overflow: hidden;
    box-shadow: 0 24px 50px rgba(0,0,0,0.35);
}
.lc-lightbox-head {
    padding: 12px 16px;
    border-bottom: 1px solid var(--border);
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.lc-lightbox-body {
    padding: 14px;
    text-align: center;
    background: #0f172a;
}
.lc-lightbox-body img {
    max-width: 100%;
    max-height: 70vh;
    border-radius: 8px;
}
.lc-chip-row {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 8px;
}
.lc-chip {
    border: 1px solid var(--border);
    background: var(--surface-subtle);
    color: var(--text);
    border-radius: 999px;
    padding: 3px 10px;
    font-size: 12px;
    font-weight: 600;
    cursor: pointer;
}
.lc-chip:hover {
    border-color: var(--primary);
    color: var(--primary);
}
</style>

<!-- KPI Summary Strip -->
<div class="kpi-grid">
    <?php
    render_kpi_card('Design Catalog', (string)count($designs), $activeDesignsCount . ' active on student portal', 'purple');
    render_kpi_card('Protected Materials', (string)count($materials), $activeMaterialsCount . ' active charts & PDFs', 'blue');
    render_kpi_card('Student Selections', (string)count($selections), 'Designs picked to learn', 'amber');
    render_kpi_card('Measurement Templates', (string)count($measTemplates), count($studentMeas) . ' saved student records', 'green');
    ?>
</div>

<!-- Native Admin Underline Tabs -->
<div class="tabs-underline">
    <a class="tab-underline-btn <?= $activeTab === 'designs' ? 'active' : '' ?>" href="?tab=designs">
        Design Catalog (<?= count($designs) ?>)
    </a>
    <a class="tab-underline-btn <?= $activeTab === 'materials' ? 'active' : '' ?>" href="?tab=materials">
        Protected Charts &amp; PDFs (<?= count($materials) ?>)
    </a>
    <a class="tab-underline-btn <?= $activeTab === 'selections' ? 'active' : '' ?>" href="?tab=selections">
        Student Selections (<?= count($selections) ?>)
    </a>
    <a class="tab-underline-btn <?= $activeTab === 'measurements' ? 'active' : '' ?>" href="?tab=measurements">
        Measurement Templates (<?= count($measTemplates) ?>)
    </a>
    <a class="tab-underline-btn <?= $activeTab === 'student_meas' ? 'active' : '' ?>" href="?tab=student_meas">
        Student Measurements (<?= count($studentMeas) ?>)
    </a>
</div>

<?php if ($activeTab === 'designs'): ?>
<div class="layout-split">
    <!-- Add / Edit Design Form -->
    <div class="card">
        <div class="card-header-bar" style="margin-bottom: 14px;">
            <div>
                <h2 id="designFormTitle">Add New Design</h2>
                <small class="muted">Students can browse and select what they want to learn.</small>
            </div>
            <button type="button" class="btn btn-sm btn-secondary" onclick="resetDesignForm()" id="designResetBtn" style="display:none;">Cancel Edit</button>
        </div>

        <form method="POST" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_design">
            <input type="hidden" name="design_id" id="designIdInput" value="0">

            <div class="lc-upload-preview" id="designPreviewBox">
                <span>Design photo preview will appear here</span>
            </div>

            <div class="form-group">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <label>Category *</label>
                    <button type="button" class="btn-link" style="font-size:12px;" onclick="toggleQuickCatBox('design')">+ Add Category</button>
                </div>
                <select name="category" id="designCatInput" required>
                    <?php foreach ($categories as $k => $lbl): ?>
                        <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label>Design Name *</label>
                <input type="text" name="title" id="designTitleInput" placeholder="e.g. Puff Sleeve / Boat Neck Blouse" required>
            </div>

            <div class="layout-split" style="grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 0;">
                <div class="form-group">
                    <label>Difficulty Level</label>
                    <select name="difficulty" id="designDiffInput">
                        <?php foreach ($difficulties as $dk => $dl): ?>
                            <option value="<?= e($dk) ?>"><?= e($dl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Est. Days</label>
                    <input type="number" name="est_days" id="designDaysInput" min="1" max="60" value="2">
                </div>
            </div>

            <div class="form-group">
                <label>Short Note (Optional)</label>
                <textarea name="description" id="designDescInput" rows="2" placeholder="Fabric requirement or pattern tips..."></textarea>
            </div>

            <div class="form-group">
                <label id="designFileLbl">Design Photo (JPG/PNG/WEBP) *</label>
                <input type="file" name="image" id="designFileInput" accept="image/*" onchange="previewDesignImg(this)">
            </div>

            <div class="form-actions" style="margin-top: 14px;">
                <button type="submit" class="btn btn-block" id="designSubmitBtn">Upload Design</button>
            </div>
        </form>

        <form method="POST" id="quickCatForm_design" style="display:none; margin-top:12px; padding-top:12px; border-top:1px dashed var(--border);">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_category">
            <input type="hidden" name="return_tab" value="designs">
            <label style="font-size:12px; font-weight:700; display:block; margin-bottom:4px;">New Category Name</label>
            <div style="display:flex; gap:6px;">
                <input type="text" name="new_cat_name" placeholder="e.g. કોલર (Collar)" required style="flex:1; padding:6px 10px;">
                <button type="submit" class="btn btn-sm btn-success">Add</button>
            </div>
        </form>
    </div>

    <!-- Designs Catalog Grid -->
    <div class="card">
        <div class="card-header-bar">
            <div>
                <h2>Uploaded Designs</h2>
                <small class="muted">Click any image to preview, or edit/hide designs.</small>
            </div>
            <span class="badge badge-purple"><?= count($designs) ?> Total</span>
        </div>

        <form method="GET" class="lc-filter-bar">
            <input type="hidden" name="tab" value="designs">
            <input type="text" name="q" value="<?= e($q) ?>" placeholder="Search design name...">
            <select name="cat" onchange="this.form.submit()">
                <option value="all">All Categories</option>
                <?php foreach ($categories as $k => $lbl): ?>
                    <option value="<?= e($k) ?>" <?= $fCat === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="state" onchange="this.form.submit()">
                <option value="all" <?= $fState === 'all' ? 'selected' : '' ?>>All Status</option>
                <option value="active" <?= $fState === 'active' ? 'selected' : '' ?>>Active Only</option>
                <option value="hidden" <?= $fState === 'hidden' ? 'selected' : '' ?>>Hidden Only</option>
            </select>
            <button type="submit" class="btn btn-sm btn-secondary">Filter</button>
        </form>

        <?php
        $filteredDesigns = array_values(array_filter($designs, function($d) use ($q, $fCat, $fState) {
            if ($fCat !== 'all' && $d['category'] !== $fCat) return false;
            if ($fState === 'active' && (int)$d['is_active'] !== 1) return false;
            if ($fState === 'hidden' && (int)$d['is_active'] !== 0) return false;
            if ($q !== '' && stripos($d['title'] . ' ' . ($d['description'] ?? ''), $q) === false) return false;
            return true;
        }));
        ?>

        <?php if (empty($filteredDesigns)): ?>
            <div style="text-align:center; padding: 36px 16px; color: var(--muted);">
                No designs match your filter. Use the form on the left to upload designs.
            </div>
        <?php else: ?>
            <div class="lc-design-grid">
                <?php foreach ($filteredDesigns as $d):
                    $diffBadge = $d['difficulty'] === 'advanced' ? 'badge-red' : ($d['difficulty'] === 'intermediate' ? 'badge-amber' : 'badge-blue');
                    $editPayload = [
                        'id' => (int)$d['id'],
                        'category' => $d['category'],
                        'title' => $d['title'],
                        'description' => $d['description'] ?? '',
                        'difficulty' => $d['difficulty'] ?? 'basic',
                        'est_days' => (int)($d['est_days'] ?? 2),
                        'image_url' => url($d['image_path']),
                    ];
                ?>
                    <div class="lc-design-card">
                        <div class="lc-design-thumb" onclick="openLightbox('<?= e(url($d['image_path'])) ?>', '<?= e(addslashes($d['title'])) ?>')">
                            <img src="<?= url($d['image_path']) ?>" alt="<?= e($d['title']) ?>">
                            <span class="badge lc-state-pill <?= $d['is_active'] ? 'badge-green' : 'badge-gray' ?>">
                                <?= $d['is_active'] ? 'Active' : 'Hidden' ?>
                            </span>
                        </div>
                        <div class="lc-design-body">
                            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                                <span class="badge badge-gray"><?= e(explode(' (', $categories[$d['category']] ?? $d['category'])[0]) ?></span>
                                <span class="badge <?= $diffBadge ?>"><?= e(ucfirst($d['difficulty'] ?? 'basic')) ?></span>
                                <span class="badge badge-purple"><?= (int)($d['est_days'] ?? 2) ?>d</span>
                            </div>
                            <div style="font-weight:700; font-size:14px; color:var(--text); margin-top:2px;"><?= e($d['title']) ?></div>
                            <?php if (!empty($d['description'])): ?>
                                <div class="muted" style="font-size:12px; line-height:1.4;"><?= e($d['description']) ?></div>
                            <?php endif; ?>
                            <div class="muted" style="font-size:12px; margin-top:auto;">
                                Selected by <strong><?= (int)$d['pick_count'] ?></strong> student(s)
                            </div>
                        </div>
                        <div class="lc-design-actions">
                            <button type="button" class="btn btn-sm btn-secondary" onclick='editDesign(<?= htmlspecialchars(json_encode($editPayload), ENT_QUOTES) ?>)'>Edit</button>
                            <div style="display:flex; gap:6px;">
                                <form method="POST" style="display:inline;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_design">
                                    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                    <button type="submit" class="btn btn-sm <?= $d['is_active'] ? 'btn-secondary' : 'btn-success' ?>">
                                        <?= $d['is_active'] ? 'Hide' : 'Show' ?>
                                    </button>
                                </form>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this design permanently?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_design">
                                    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger-ghost">Delete</button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php elseif ($activeTab === 'materials'): ?>
<div class="layout-split">
    <div class="card">
        <div class="card-header-bar" style="margin-bottom: 14px;">
            <div>
                <h2 id="matFormTitle">Upload Chart / Diagram / PDF</h2>
                <small class="muted">Watermarked &amp; download-protected for students.</small>
            </div>
            <button type="button" class="btn btn-sm btn-secondary" onclick="resetMatForm()" id="matResetBtn" style="display:none;">Cancel Edit</button>
        </div>

        <form method="POST" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_material">
            <input type="hidden" name="material_id" id="matIdInput" value="0">

            <div class="form-group">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <label>Category *</label>
                    <button type="button" class="btn-link" style="font-size:12px;" onclick="toggleQuickCatBox('mat')">+ Add Category</button>
                </div>
                <select name="category" id="matCatInput" required>
                    <?php foreach ($categories as $k => $lbl): ?>
                        <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label>Target Batch</label>
                <select name="batch_id" id="matBatchInput">
                    <option value="">All Batches</option>
                    <?php foreach ($batches as $b): ?>
                        <option value="<?= (int)$b['id'] ?>"><?= e($b['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label>Material Title *</label>
                <input type="text" name="title" id="matTitleInput" placeholder="e.g. Princess Cut Blouse Chart" required>
            </div>

            <div class="form-group">
                <label>Description (Optional)</label>
                <input type="text" name="description" id="matDescInput" placeholder="Short instructions for students...">
            </div>

            <div class="form-group">
                <label id="matFileLbl">File (Image or PDF) *</label>
                <input type="file" name="material_file" id="matFileInput" accept="image/*,application/pdf">
            </div>

            <div class="form-actions" style="margin-top: 14px;">
                <button type="submit" class="btn btn-block" id="matSubmitBtn">Upload Protected Material</button>
            </div>
        </form>

        <form method="POST" id="quickCatForm_mat" style="display:none; margin-top:12px; padding-top:12px; border-top:1px dashed var(--border);">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_category">
            <input type="hidden" name="return_tab" value="materials">
            <label style="font-size:12px; font-weight:700; display:block; margin-bottom:4px;">New Category Name</label>
            <div style="display:flex; gap:6px;">
                <input type="text" name="new_cat_name" placeholder="e.g. કોલર (Collar)" required style="flex:1; padding:6px 10px;">
                <button type="submit" class="btn btn-sm btn-success">Add</button>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="card-header-bar">
            <div>
                <h2>Class Charts &amp; PDFs</h2>
                <small class="muted">Protected materials visible inside student viewer.</small>
            </div>
            <span class="badge badge-blue"><?= count($materials) ?> Files</span>
        </div>

        <?php if (empty($materials)): ?>
            <div style="text-align:center; padding: 36px 16px; color: var(--muted);">No protected materials uploaded yet.</div>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Title</th>
                            <th>Category</th>
                            <th>Batch</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($materials as $m):
                            $matEdit = [
                                'id' => (int)$m['id'],
                                'category' => $m['category'],
                                'batch_id' => $m['batch_id'] ? (string)$m['batch_id'] : '',
                                'title' => $m['title'],
                                'description' => $m['description'] ?? '',
                            ];
                        ?>
                            <tr>
                                <td>
                                    <div style="font-weight:700;"><?= e($m['title']) ?></div>
                                    <?php if (!empty($m['description'])): ?>
                                        <div class="muted" style="font-size:12px;"><?= e($m['description']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= e(explode(' (', $categories[$m['category']] ?? $m['category'])[0]) ?></td>
                                <td><span class="badge badge-gray"><?= e($m['batch_name'] ?: 'All Batches') ?></span></td>
                                <td><span class="badge <?= $m['material_type'] === 'pdf' ? 'badge-red' : 'badge-blue' ?>"><?= strtoupper($m['material_type']) ?></span></td>
                                <td><span class="badge <?= $m['is_active'] ? 'badge-green' : 'badge-gray' ?>"><?= $m['is_active'] ? 'Active' : 'Hidden' ?></span></td>
                                <td style="text-align:right; white-space:nowrap;">
                                    <?php if ($m['material_type'] === 'image'): ?>
                                        <button type="button" class="btn btn-sm btn-secondary" onclick="openLightbox('<?= e(url($m['file_path'])) ?>', '<?= e(addslashes($m['title'])) ?>')">View</button>
                                    <?php else: ?>
                                        <a href="<?= e(url($m['file_path'])) ?>" target="_blank" class="btn btn-sm btn-secondary">Open PDF</a>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-sm btn-secondary" onclick='editMaterial(<?= htmlspecialchars(json_encode($matEdit), ENT_QUOTES) ?>)'>Edit</button>
                                    <form method="POST" style="display:inline;">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle_material">
                                        <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-secondary"><?= $m['is_active'] ? 'Hide' : 'Show' ?></button>
                                    </form>
                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this material?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="delete_material">
                                        <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-danger-ghost">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php elseif ($activeTab === 'selections'): ?>
<div class="card">
    <div class="card-header-bar">
        <div>
            <h2>Student Design Selections</h2>
            <small class="muted">Track what each student selected to learn and update progress.</small>
        </div>
        <a href="?tab=selections&export=csv" class="btn btn-sm btn-secondary btn-export">Export CSV</a>
    </div>

    <?php if (empty($selections)): ?>
        <div style="text-align:center; padding: 36px 16px; color: var(--muted);">No student has selected any designs yet.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Category</th>
                        <th>Selected Design</th>
                        <th>Progress Status &amp; Teacher Note</th>
                        <th>Selected On</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($selections as $sel): ?>
                        <tr>
                            <td>
                                <a href="<?= url('public/student_profile.php?id=' . (int)$sel['student_id']) ?>" style="font-weight:700;"><?= e($sel['student_name']) ?></a>
                                <div class="muted" style="font-size:12px;"><?= e($sel['registration_no'] ?: $sel['student_mobile']) ?></div>
                            </td>
                            <td><span class="badge badge-gray"><?= e(explode(' (', $categories[$sel['category']] ?? $sel['category'])[0]) ?></span></td>
                            <td style="font-weight:600;"><?= e($sel['design_title']) ?></td>
                            <td>
                                <form method="POST" style="display:flex; gap:6px; align-items:center; flex-wrap:wrap;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="update_selection_status">
                                    <input type="hidden" name="selection_id" value="<?= (int)$sel['sel_id'] ?>">
                                    <select name="status" style="width:130px; padding:5px 8px;">
                                        <option value="requested" <?= $sel['sel_status'] === 'requested' ? 'selected' : '' ?>>Requested</option>
                                        <option value="in_progress" <?= $sel['sel_status'] === 'in_progress' ? 'selected' : '' ?>>In Progress</option>
                                        <option value="completed" <?= $sel['sel_status'] === 'completed' ? 'selected' : '' ?>>Completed</option>
                                    </select>
                                    <input type="text" name="teacher_note" value="<?= e($sel['teacher_note'] ?? '') ?>" placeholder="Teacher note..." style="width:160px; padding:5px 8px;">
                                    <button type="submit" class="btn btn-sm btn-success">Save</button>
                                </form>
                            </td>
                            <td class="muted" style="font-size:12.5px;"><?= date('d M, Y', strtotime($sel['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php elseif ($activeTab === 'measurements'): ?>
<div class="layout-split">
    <div class="card">
        <div class="card-header-bar" style="margin-bottom: 14px;">
            <div>
                <h2 id="tplFormTitle">Add / Edit Measurement Template</h2>
                <small class="muted">Fixed inch fields shown to students per garment type.</small>
            </div>
            <button type="button" class="btn btn-sm btn-secondary" onclick="resetTplForm()">Reset</button>
        </div>

        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_meas_template">
            <input type="hidden" name="tpl_id" id="tplIdInput" value="0">

            <div class="form-group">
                <label>Garment Type Name *</label>
                <input type="text" name="tpl_name" id="tplNameInput" placeholder="e.g. બ્લાઉઝ (Blouse)" required>
            </div>

            <div class="form-group">
                <label>Quick-Add Common Fields</label>
                <?php
                $quickFields = ['લંબાઈ', 'છાતી', 'કમર', 'સીટ / હિપ', 'શોલ્ડર', 'બાય લંબાઈ', 'બાય ગોળાઈ', 'આર્મહોલ', 'આગળનું ગળું', 'પાછળનું ગળું', 'ટક્સ પોઇન્ટ', 'ઘેર'];
                foreach ($measTemplates as $mtRow) {
                    foreach ((json_decode($mtRow['fields_json'], true) ?: []) as $usedField) {
                        if (!in_array($usedField, $quickFields, true)) {
                            $quickFields[] = $usedField;
                        }
                    }
                }
                ?>
                <div class="lc-chip-row" id="tplQuickChips">
                    <?php foreach ($quickFields as $qf): ?>
                        <button type="button" class="lc-chip" onclick="appendTplField('<?= e($qf) ?>')">+ <?= e($qf) ?></button>
                    <?php endforeach; ?>
                </div>
                <div style="display:flex; gap:6px; margin-top:6px;">
                    <input type="text" id="customChipInput" placeholder="નવું માપ ઉમેરો (દા.ત. કટોરી / કોલર)" style="flex:1; padding:6px 10px;">
                    <button type="button" class="btn btn-sm btn-secondary" onclick="addCustomTplChip()">+ Add Chip</button>
                </div>
            </div>

            <div class="form-group">
                <label>Required Fields (comma or new line) *</label>
                <textarea name="tpl_fields" id="tplFieldsInput" rows="5" placeholder="લંબાઈ, છાતી, કમર, શોલ્ડર..." required></textarea>
            </div>

            <div class="form-actions" style="margin-top: 14px;">
                <button type="submit" class="btn btn-block">Save Template</button>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="card-header-bar">
            <div>
                <h2>Garment Measurement Templates</h2>
                <small class="muted">Students pick a garment type and get these fields automatically.</small>
            </div>
            <span class="badge badge-green"><?= count($measTemplates) ?> Templates</span>
        </div>

        <?php if (empty($measTemplates)): ?>
            <div style="text-align:center; padding: 36px 16px; color: var(--muted);">No measurement templates found.</div>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:12px;">
                <?php foreach ($measTemplates as $mt):
                    $fList = json_decode($mt['fields_json'], true) ?: [];
                ?>
                    <div style="border:1px solid var(--border); border-radius:10px; padding:12px;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px;">
                            <div>
                                <div style="font-weight:700; font-size:14.5px;">
                                    <?= e($mt['name']) ?>
                                    <span class="badge <?= $mt['is_active'] ? 'badge-green' : 'badge-gray' ?>" style="margin-left:6px;"><?= $mt['is_active'] ? 'Active' : 'Hidden' ?></span>
                                </div>
                                <div style="display:flex; flex-wrap:wrap; gap:6px; margin-top:8px;">
                                    <?php foreach ($fList as $fl): ?>
                                        <span class="badge badge-gray"><?= e($fl) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div style="display:flex; gap:6px; flex-shrink:0;">
                                <button type="button" class="btn btn-sm btn-secondary"
                                        onclick='editTpl(<?= (int)$mt['id'] ?>, <?= htmlspecialchars(json_encode($mt['name'], JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode(implode(", ", $fList), JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>)'>
                                    Edit
                                </button>
                                <form method="POST" style="display:inline;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_meas_template">
                                    <input type="hidden" name="id" value="<?= (int)$mt['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-secondary"><?= $mt['is_active'] ? 'Hide' : 'Show' ?></button>
                                </form>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this template?');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete_meas_template">
                                    <input type="hidden" name="id" value="<?= (int)$mt['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger-ghost">Delete</button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php else: ?>
<div class="card">
    <div class="card-header-bar">
        <div>
            <h2>Student Saved Measurements</h2>
            <small class="muted">Measurements saved by students in their Measurement Book (in inches).</small>
        </div>
        <span class="badge badge-green"><?= count($studentMeas) ?> Records</span>
    </div>

    <?php if (empty($studentMeas)): ?>
        <div style="text-align:center; padding: 36px 16px; color: var(--muted);">No student has saved measurements yet.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>For Person</th>
                        <th>Garment</th>
                        <th>Measurements (Inches)</th>
                        <th>Updated</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($studentMeas as $sm):
                        $m = (json_decode($sm['measurements_json'], true) ?: []) + (!empty($sm['extra_fields_json']) ? (json_decode($sm['extra_fields_json'], true) ?: []) : []);
                    ?>
                        <tr>
                            <td>
                                <a href="<?= url('public/student_profile.php?id=' . (int)$sm['student_id']) ?>" style="font-weight:700;"><?= e($sm['student_name']) ?></a>
                                <div class="muted" style="font-size:12px;"><?= e($sm['registration_no'] ?: '-') ?></div>
                            </td>
                            <td><span class="badge badge-blue"><?= e($sm['person_name'] ?: '-') ?></span></td>
                            <td style="font-weight:600;"><?= e($sm['title']) ?></td>
                            <td>
                                <div style="display:flex; flex-wrap:wrap; gap:5px;">
                                    <?php foreach ($m as $k => $v): ?>
                                        <span class="badge badge-gray"><?= e($k) ?>: <strong><?= e($v) ?>"</strong></span>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td class="muted" style="font-size:12.5px;"><?= date('d M, Y', strtotime($sm['updated_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- Image Lightbox Modal -->
<div class="lc-lightbox" id="lcLightbox" onclick="if(event.target===this) closeLightbox();">
    <div class="lc-lightbox-box">
        <div class="lc-lightbox-head">
            <strong id="lcLightboxTitle">Preview</strong>
            <button type="button" class="btn btn-sm btn-secondary" onclick="closeLightbox()">Close</button>
        </div>
        <div class="lc-lightbox-body">
            <img id="lcLightboxImg" src="" alt="Preview">
        </div>
    </div>
</div>

<script>
function previewDesignImg(input) {
    var box = document.getElementById('designPreviewBox');
    if (!box || !input.files || !input.files[0]) return;
    var reader = new FileReader();
    reader.onload = function(e) {
        box.innerHTML = '<img src="' + e.target.result + '" alt="Preview">';
    };
    reader.readAsDataURL(input.files[0]);
}

function editDesign(d) {
    document.getElementById('designIdInput').value = d.id;
    document.getElementById('designCatInput').value = d.category;
    document.getElementById('designTitleInput').value = d.title;
    document.getElementById('designDescInput').value = d.description || '';
    document.getElementById('designDiffInput').value = d.difficulty || 'basic';
    document.getElementById('designDaysInput').value = d.est_days || 2;
    document.getElementById('designFormTitle').textContent = 'Edit Design #' + d.id;
    document.getElementById('designSubmitBtn').textContent = 'Update Design';
    document.getElementById('designFileLbl').textContent = 'Replace Photo (Optional)';
    document.getElementById('designResetBtn').style.display = 'inline-flex';
    document.getElementById('designPreviewBox').innerHTML = '<img src="' + d.image_url + '" alt="Current">';
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetDesignForm() {
    document.getElementById('designIdInput').value = '0';
    document.getElementById('designTitleInput').value = '';
    document.getElementById('designDescInput').value = '';
    document.getElementById('designDiffInput').value = 'basic';
    document.getElementById('designDaysInput').value = 2;
    document.getElementById('designFileInput').value = '';
    document.getElementById('designFormTitle').textContent = 'Add New Design';
    document.getElementById('designSubmitBtn').textContent = 'Upload Design';
    document.getElementById('designFileLbl').textContent = 'Design Photo (JPG/PNG/WEBP) *';
    document.getElementById('designResetBtn').style.display = 'none';
    document.getElementById('designPreviewBox').innerHTML = '<span>Design photo preview will appear here</span>';
}

function editMaterial(m) {
    document.getElementById('matIdInput').value = m.id;
    document.getElementById('matCatInput').value = m.category;
    document.getElementById('matBatchInput').value = m.batch_id || '';
    document.getElementById('matTitleInput').value = m.title;
    document.getElementById('matDescInput').value = m.description || '';
    document.getElementById('matFormTitle').textContent = 'Edit Material #' + m.id;
    document.getElementById('matSubmitBtn').textContent = 'Update Material';
    document.getElementById('matFileLbl').textContent = 'Replace File (Optional)';
    document.getElementById('matResetBtn').style.display = 'inline-flex';
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetMatForm() {
    document.getElementById('matIdInput').value = '0';
    document.getElementById('matBatchInput').value = '';
    document.getElementById('matTitleInput').value = '';
    document.getElementById('matDescInput').value = '';
    document.getElementById('matFileInput').value = '';
    document.getElementById('matFormTitle').textContent = 'Upload Chart / Diagram / PDF';
    document.getElementById('matSubmitBtn').textContent = 'Upload Protected Material';
    document.getElementById('matFileLbl').textContent = 'File (Image or PDF) *';
    document.getElementById('matResetBtn').style.display = 'none';
}

function editTpl(id, name, fields) {
    document.getElementById('tplIdInput').value = id;
    document.getElementById('tplNameInput').value = name;
    document.getElementById('tplFieldsInput').value = fields;
    document.getElementById('tplFormTitle').textContent = 'Edit Template: ' + name;
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetTplForm() {
    document.getElementById('tplIdInput').value = '0';
    document.getElementById('tplNameInput').value = '';
    document.getElementById('tplFieldsInput').value = '';
    document.getElementById('tplFormTitle').textContent = 'Add / Edit Measurement Template';
}

function appendTplField(f) {
    var ta = document.getElementById('tplFieldsInput');
    if (!ta) return;
    var cur = ta.value.trim();
    var parts = cur ? cur.split(/[\r\n,]+/).map(function(x) { return x.trim(); }).filter(Boolean) : [];
    if (parts.indexOf(f) === -1) {
        parts.push(f);
        ta.value = parts.join(', ');
    }
}

function addCustomTplChip() {
    var inp = document.getElementById('customChipInput');
    var row = document.getElementById('tplQuickChips');
    if (!inp) return;
    var val = inp.value.trim();
    if (!val) return;
    appendTplField(val);
    if (row) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'lc-chip';
        btn.textContent = '+ ' + val;
        btn.onclick = function() { appendTplField(val); };
        row.appendChild(btn);
    }
    inp.value = '';
    inp.focus();
}

function openLightbox(src, title) {
    document.getElementById('lcLightboxImg').src = src;
    document.getElementById('lcLightboxTitle').textContent = title || 'Preview';
    document.getElementById('lcLightbox').classList.add('is-open');
}

function closeLightbox() {
    document.getElementById('lcLightbox').classList.remove('is-open');
}

function toggleQuickCatBox(key) {
    var f = document.getElementById('quickCatForm_' + key);
    if (!f) return;
    f.style.display = f.style.display === 'none' ? 'block' : 'none';
}
</script>

<?php require_once __DIR__ . '/../includes/layout_footer.php'; ?>
