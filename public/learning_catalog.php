<?php
$pageTitle = 'Learning Catalog & Materials';
require_once __DIR__ . '/../includes/auth.php';
require_login();
if (!has_any_permission(['students.view', 'notices.manage'])) {
    require_permission('students.view');
}
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/LearningService.php';

LearningService::ensureSchema();
$pdo = db();
$categories = LearningService::categories();

$designDir = __DIR__ . '/../uploads/learning_designs';
$materialDir = __DIR__ . '/../uploads/learning_materials';
if (!is_dir($designDir)) {
    @mkdir($designDir, 0755, true);
}
if (!is_dir($materialDir)) {
    @mkdir($materialDir, 0755, true);
}

$activeTab = $_GET['tab'] ?? 'designs';
if (!in_array($activeTab, ['designs', 'materials', 'selections'], true)) {
    $activeTab = 'designs';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'add_design') {
            $category = $_POST['category'] ?? 'other';
            if (!isset($categories[$category])) $category = 'other';
            $title = trim((string)($_POST['title'] ?? ''));
            $desc = trim((string)($_POST['description'] ?? ''));
            if ($title === '') {
                throw new RuntimeException('Design title is required.');
            }
            if (empty($_FILES['image']['tmp_name']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Please upload a design photo (JPG/PNG/WEBP).');
            }
            $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                throw new RuntimeException('Only JPG, PNG, or WEBP images are allowed for designs.');
            }
            $fname = 'design_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $dest = $designDir . '/' . $fname;
            if (!move_uploaded_file($_FILES['image']['tmp_name'], $dest)) {
                throw new RuntimeException('Failed to save uploaded design photo.');
            }
            $relPath = 'uploads/learning_designs/' . $fname;
            $stmt = $pdo->prepare("INSERT INTO learning_designs (category, title, description, image_path) VALUES (?, ?, ?, ?)");
            $stmt->execute([$category, $title, $desc ?: null, $relPath]);
            flash('success', 'Design added to catalog.');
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
            if ($imgPath && is_file(__DIR__ . '/../' . $imgPath)) {
                @unlink(__DIR__ . '/../' . $imgPath);
            }
            flash('success', 'Design deleted.');
            $activeTab = 'designs';
        } elseif ($action === 'add_material') {
            $category = $_POST['category'] ?? 'other';
            if (!isset($categories[$category])) $category = 'other';
            $title = trim((string)($_POST['title'] ?? ''));
            if ($title === '') {
                throw new RuntimeException('Material title is required.');
            }
            if (empty($_FILES['material_file']['tmp_name']) || $_FILES['material_file']['error'] !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Please upload a chart/diagram image or PDF.');
            }
            $ext = strtolower(pathinfo($_FILES['material_file']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
                throw new RuntimeException('Only JPG, PNG, WEBP, or PDF files are allowed.');
            }
            $matType = ($ext === 'pdf') ? 'pdf' : 'image';
            $fname = 'mat_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            $dest = $materialDir . '/' . $fname;
            if (!move_uploaded_file($_FILES['material_file']['tmp_name'], $dest)) {
                throw new RuntimeException('Failed to save uploaded material.');
            }
            $relPath = 'uploads/learning_materials/' . $fname;
            $stmt = $pdo->prepare("INSERT INTO learning_materials (category, title, material_type, file_path) VALUES (?, ?, ?, ?)");
            $stmt->execute([$category, $title, $matType, $relPath]);
            flash('success', 'Protected class material uploaded.');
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
            if ($fPath && is_file(__DIR__ . '/../' . $fPath)) {
                @unlink(__DIR__ . '/../' . $fPath);
            }
            flash('success', 'Material deleted.');
            $activeTab = 'materials';
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    header('Location: learning_catalog.php?tab=' . urlencode($activeTab));
    exit;
}

$designs = $pdo->query("
    SELECT d.*, (SELECT COUNT(*) FROM student_selected_designs ssd WHERE ssd.design_id = d.id) AS pick_count
    FROM learning_designs d
    ORDER BY d.id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$materials = $pdo->query("SELECT * FROM learning_materials ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);

$selections = $pdo->query("
    SELECT s.id AS student_id, s.name AS student_name, s.registration_no, s.student_mobile,
           d.category, d.title AS design_title, ssd.created_at
    FROM student_selected_designs ssd
    JOIN students s ON s.id = ssd.student_id
    JOIN learning_designs d ON d.id = ssd.design_id
    ORDER BY ssd.created_at DESC
    LIMIT 150
")->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/layout_header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h4 class="mb-0 fw-bold">Learning Catalog &amp; Class Materials</h4>
        <div class="text-muted small">Manage design photos (Sleeve, Blouse, Kurti, Chaniya Choli) &amp; protected charts/PDFs</div>
    </div>
</div>

<ul class="nav nav-pills mb-3 gap-2">
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'designs' ? 'active' : '' ?>" href="?tab=designs">
            Design Catalog (<?= count($designs) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'materials' ? 'active' : '' ?>" href="?tab=materials">
            Protected Charts &amp; PDFs (<?= count($materials) ?>)
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === 'selections' ? 'active' : '' ?>" href="?tab=selections">
            Student Selections (<?= count($selections) ?>)
        </a>
    </li>
</ul>

<?php if ($activeTab === 'designs'): ?>
<div class="row g-3">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-bold">Add New Design</div>
            <div class="card-body">
                <form method="POST" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_design">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Category</label>
                        <select name="category" class="form-select" required>
                            <?php foreach ($categories as $k => $lbl): ?>
                                <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Design Name</label>
                        <input type="text" name="title" class="form-control" placeholder="e.g. Puff Sleeve / Boat Neck Blouse" required>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Short Note (Optional)</label>
                        <textarea name="description" class="form-control" rows="2" placeholder="Optional details..."></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Design Photo (JPG/PNG/WEBP)</label>
                        <input type="file" name="image" class="form-control" accept="image/*" required>
                    </div>
                    <button type="submit" class="btn btn-primary w-100 fw-bold">Upload Design</button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-bold">Uploaded Designs</div>
            <div class="card-body">
                <?php if (empty($designs)): ?>
                    <div class="text-muted text-center py-4">No designs added yet.</div>
                <?php else: ?>
                    <div class="row g-3">
                        <?php foreach ($designs as $d): ?>
                            <div class="col-sm-6 col-md-4">
                                <div class="border rounded-3 overflow-hidden h-100 d-flex flex-column bg-white">
                                    <img src="<?= url($d['image_path']) ?>" alt="<?= htmlspecialchars($d['title']) ?>" style="width:100%; height:150px; object-fit:cover;">
                                    <div class="p-2 flex-grow-1">
                                        <span class="badge bg-light text-dark border mb-1"><?= htmlspecialchars($categories[$d['category']] ?? $d['category']) ?></span>
                                        <div class="fw-bold small"><?= htmlspecialchars($d['title']) ?></div>
                                        <div class="text-muted" style="font-size:0.75rem;">Selected by <?= (int)$d['pick_count'] ?> students</div>
                                    </div>
                                    <div class="p-2 border-top d-flex gap-1 justify-content-between">
                                        <form method="POST" class="d-inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="toggle_design">
                                            <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                            <button type="submit" class="btn btn-sm <?= $d['is_active'] ? 'btn-outline-success' : 'btn-outline-secondary' ?>">
                                                <?= $d['is_active'] ? 'Active' : 'Hidden' ?>
                                            </button>
                                        </form>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('Delete this design?');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_design">
                                            <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php elseif ($activeTab === 'materials'): ?>
<div class="row g-3">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-bold">Upload Chart / Diagram / PDF</div>
            <div class="card-body">
                <form method="POST" enctype="multipart/form-data">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_material">
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Category</label>
                        <select name="category" class="form-select" required>
                            <?php foreach ($categories as $k => $lbl): ?>
                                <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($lbl) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Material Title</label>
                        <input type="text" name="title" class="form-control" placeholder="e.g. Princess Cut Blouse Measurement Chart" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">File (Image or PDF)</label>
                        <input type="file" name="material_file" class="form-control" accept="image/*,application/pdf" required>
                        <div class="form-text">Students view this inside a watermarked, right-click &amp; download-protected viewer.</div>
                    </div>
                    <button type="submit" class="btn btn-primary w-100 fw-bold">Upload Protected Material</button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white fw-bold">Class Materials</div>
            <div class="card-body">
                <?php if (empty($materials)): ?>
                    <div class="text-muted text-center py-4">No materials uploaded yet.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Title</th>
                                    <th>Category</th>
                                    <th>Type</th>
                                    <th>Status</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($materials as $m): ?>
                                    <tr>
                                        <td class="fw-bold"><?= htmlspecialchars($m['title']) ?></td>
                                        <td><?= htmlspecialchars($categories[$m['category']] ?? $m['category']) ?></td>
                                        <td><span class="badge <?= $m['material_type'] === 'pdf' ? 'bg-danger' : 'bg-info text-dark' ?>"><?= strtoupper($m['material_type']) ?></span></td>
                                        <td><span class="badge <?= $m['is_active'] ? 'bg-success' : 'bg-secondary' ?>"><?= $m['is_active'] ? 'Active' : 'Hidden' ?></span></td>
                                        <td class="text-end">
                                            <form method="POST" class="d-inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="toggle_material">
                                                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-secondary">Toggle</button>
                                            </form>
                                            <form method="POST" class="d-inline" onsubmit="return confirm('Delete this material?');">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete_material">
                                                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Delete</button>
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
    </div>
</div>
<?php else: ?>
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white fw-bold">Designs Selected by Students</div>
    <div class="card-body">
        <?php if (empty($selections)): ?>
            <div class="text-muted text-center py-4">No student has selected any designs yet.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Reg No</th>
                            <th>Category</th>
                            <th>Selected Design</th>
                            <th>Selected On</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($selections as $sel): ?>
                            <tr>
                                <td class="fw-bold">
                                    <a href="<?= url('public/student_profile.php?id=' . (int)$sel['student_id']) ?>"><?= htmlspecialchars($sel['student_name']) ?></a>
                                </td>
                                <td><?= htmlspecialchars($sel['registration_no'] ?: '-') ?></td>
                                <td><?= htmlspecialchars($categories[$sel['category']] ?? $sel['category']) ?></td>
                                <td><?= htmlspecialchars($sel['design_title']) ?></td>
                                <td class="small text-muted"><?= date('d M, Y', strtotime($sel['created_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/layout_footer.php'; ?>
