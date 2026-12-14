<?php
$pageTitle = 'મારી માપ બુક - Devangi Student';
$activePage = 'measurements';
require_once __DIR__ . '/includes/header.php';
require_student_login();
require_once __DIR__ . '/../../includes/services/MeasurementService.php';

reload_student_session();
$s = current_student();
$studentId = (int)$s['id'];

$templates = MeasurementService::getActiveTemplates();
$tplBySlug = [];
foreach ($templates as $t) {
    $tplBySlug[$t['slug']] = $t;
}
$pdo = db();

$msg = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'save_measurement') {
        $editId = (int)($_POST['measurement_id'] ?? 0);
        $personName = trim((string)($_POST['person_name'] ?? ''));
        $cat = trim((string)($_POST['category'] ?? ''));
        $tpl = $tplBySlug[$cat] ?? ($templates[0] ?? null);
        $catSlug = $tpl ? $tpl['slug'] : ($cat ?: 'other');
        $title = trim((string)($_POST['title'] ?? '')) ?: ($tpl ? $tpl['name'] : 'માપ');
        $notes = trim((string)($_POST['notes'] ?? ''));

        $fieldLabels = $_POST['field_label'] ?? [];
        $fieldVals = $_POST['field_val'] ?? [];
        $vals = [];
        $invalidNum = false;

        if (is_array($fieldLabels) && is_array($fieldVals)) {
            foreach ($fieldLabels as $i => $lbl) {
                $lbl = trim((string)$lbl);
                $v = trim((string)($fieldVals[$i] ?? ''));
                if ($lbl === '' || $v === '') continue;
                if (!preg_match('/^\d+(\.\d{1,2})?$/', $v) || (float)$v <= 0 || (float)$v > 150) {
                    $invalidNum = true;
                    break;
                }
                $vals[$lbl] = $v;
            }
        }

        $extraLabels = $_POST['extra_label'] ?? [];
        $extraVals = $_POST['extra_val'] ?? [];
        $extras = [];
        if (!$invalidNum && is_array($extraLabels) && is_array($extraVals)) {
            foreach ($extraLabels as $i => $lbl) {
                $lbl = trim((string)$lbl);
                $v = trim((string)($extraVals[$i] ?? ''));
                if ($lbl === '' && $v === '') continue;
                if ($lbl === '' || $v === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $v) || (float)$v <= 0 || (float)$v > 150) {
                    $invalidNum = true;
                    break;
                }
                $extras[$lbl] = $v;
            }
        }

        if ($personName === '') {
            $error = 'મહેરબાની કરીને "કોનું માપ છે?" (નામ) દાખલ કરો.';
        } elseif ($invalidNum) {
            $error = 'બધા માપ ફક્ત ઇંચમાં (અંકોમાં, દા.ત. 36 અથવા 36.5) દાખલ કરો.';
        } elseif (empty($vals) && empty($extras)) {
            $error = 'ઓછામાં ઓછું એક માપ દાખલ કરો.';
        } else {
            $json = json_encode($vals, JSON_UNESCAPED_UNICODE);
            $extraJson = !empty($extras) ? json_encode($extras, JSON_UNESCAPED_UNICODE) : null;
            if ($editId > 0) {
                $stmt = $pdo->prepare("UPDATE student_measurements SET person_name = ?, title = ?, category = ?, measurements_json = ?, extra_fields_json = ?, notes = ? WHERE id = ? AND student_id = ?");
                $stmt->execute([$personName, $title, $catSlug, $json, $extraJson, $notes ?: null, $editId, $studentId]);
                $msg = 'માપ સફળતાપૂર્વક અપડેટ થઈ ગયું છે.';
            } else {
                $stmt = $pdo->prepare("INSERT INTO student_measurements (student_id, person_name, title, category, measurements_json, extra_fields_json, notes) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$studentId, $personName, $title, $catSlug, $json, $extraJson, $notes ?: null]);
                $msg = 'નવું માપ તમારી માપ બુકમાં સેવ થઈ ગયું છે.';
            }
        }
    } elseif ($action === 'delete_measurement') {
        $delId = (int)($_POST['measurement_id'] ?? 0);
        if ($delId > 0) {
            $pdo->prepare("DELETE FROM student_measurements WHERE id = ? AND student_id = ?")->execute([$delId, $studentId]);
            $msg = 'માપ ડિલીટ કરવામાં આવ્યું છે.';
        }
    }
}

$stmtList = $pdo->prepare("SELECT * FROM student_measurements WHERE student_id = ? ORDER BY updated_at DESC, id DESC");
$stmtList->execute([$studentId]);
$list = $stmtList->fetchAll(PDO::FETCH_ASSOC);
?>

<style>
.ds-meas-card {
    background: var(--card-bg);
    border: 1px solid var(--border-color);
    border-radius: 18px;
    padding: 16px;
    box-shadow: var(--shadow-card);
    margin-bottom: 12px;
}
.ds-meas-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 10px;
    padding-bottom: 10px;
    margin-bottom: 12px;
    border-bottom: 1px solid var(--border-color);
}
.ds-meas-person {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    font-size: 0.74rem;
    font-weight: 700;
    padding: 3px 9px;
    border-radius: 999px;
    background: var(--primary-light);
    color: var(--primary);
    margin-bottom: 4px;
}
.ds-meas-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 8px;
}
.ds-meas-pill {
    background: var(--bg-color);
    border: 1px solid var(--border-color);
    border-radius: 12px;
    padding: 8px 6px;
    text-align: center;
}
.ds-meas-pill-lbl {
    font-size: 0.7rem;
    color: var(--text-muted);
    font-weight: 600;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.ds-meas-pill-val {
    font-size: 0.92rem;
    font-weight: 800;
    color: var(--text-dark);
    margin-top: 2px;
}
.ds-inch-wrap {
    position: relative;
}
.ds-inch-wrap input {
    padding-right: 36px;
}
.ds-inch-unit {
    position: absolute;
    right: 10px;
    top: 50%;
    transform: translateY(-50%);
    font-size: 0.72rem;
    font-weight: 700;
    color: var(--text-muted);
    pointer-events: none;
}
.ds-extra-row {
    display: grid;
    grid-template-columns: 1fr 110px 38px;
    gap: 6px;
    align-items: center;
    margin-bottom: 8px;
}
.ds-meas-actions {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-shrink: 0;
}
.ds-mbtn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    height: 34px;
    padding: 0 12px;
    border-radius: 10px;
    font-size: 0.78rem;
    font-weight: 700;
    border: 1px solid transparent;
    cursor: pointer;
    text-decoration: none;
    line-height: 1;
    transition: transform 0.1s ease, background-color 0.14s ease;
}
.ds-mbtn:active {
    transform: scale(0.96);
}
.ds-mbtn-primary {
    background: var(--primary);
    color: #ffffff;
}
.ds-mbtn-edit {
    background: var(--primary-light);
    color: var(--primary);
    border-color: rgba(37, 99, 235, 0.25);
}
.ds-mbtn-del {
    width: 34px;
    padding: 0;
    background: #fef2f2;
    color: #dc2626;
    border-color: #fecaca;
}
.ds-mbtn-add {
    height: 30px;
    padding: 0 10px;
    font-size: 0.74rem;
    border-radius: 999px;
    background: var(--primary-light);
    color: var(--primary);
    border-color: rgba(37, 99, 235, 0.25);
}
html[data-theme="dark"] .ds-mbtn-del {
    background: rgba(220, 38, 38, 0.15);
    color: #f87171;
    border-color: rgba(220, 38, 38, 0.35);
}
</style>

<div class="ds-stagger">
    <div class="ds-notices-head" style="align-items: center;">
        <h1 class="ds-notices-title">મારી માપ બુક</h1>
        <button type="button" class="ds-mbtn ds-mbtn-primary" onclick="openMeasModal(null);">
            <i class="bi bi-plus-lg"></i>
            <span>નવું માપ</span>
        </button>
    </div>

    <?php if ($msg): ?>
        <div class="alert alert-success py-2 small rounded-3 mb-3"><?= htmlspecialchars($msg) ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger py-2 small rounded-3 mb-3"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <?php if (empty($list)): ?>
        <div class="ds-notice-empty">
            <i class="bi bi-rulers fs-2 d-block mb-2 text-muted"></i>
            <div class="fw-bold text-dark mb-1">હજુ કોઈ માપ સેવ કરેલ નથી</div>
            <div class="small text-muted mb-3">તમારા કે ગ્રાહકના બ્લાઉઝ, કુરતી કે ચણિયા ચોળીના માપ ઇંચમાં અહીં સેવ કરો.</div>
            <button type="button" class="btn btn-primary rounded-pill px-4 fw-bold" onclick="openMeasModal(null);">
                <i class="bi bi-plus-circle me-1"></i> પહેલું માપ ઉમેરો
            </button>
        </div>
    <?php else: ?>
        <?php foreach ($list as $row):
            $mData = json_decode($row['measurements_json'], true) ?: [];
            $eData = !empty($row['extra_fields_json']) ? (json_decode($row['extra_fields_json'], true) ?: []) : [];
            $allMerged = $mData + $eData;
            $payload = [
                'id' => (int)$row['id'],
                'person_name' => $row['person_name'] ?? '',
                'title' => $row['title'],
                'category' => $row['category'],
                'notes' => $row['notes'] ?? '',
                'values' => $mData,
                'extras' => $eData,
            ];
        ?>
            <div class="ds-meas-card">
                <div class="ds-meas-head">
                    <div style="min-width:0;">
                        <?php if (!empty($row['person_name'])): ?>
                            <div class="ds-meas-person"><i class="bi bi-person-fill"></i> <?= htmlspecialchars($row['person_name']) ?></div>
                        <?php endif; ?>
                        <div class="fw-bold text-dark text-truncate" style="font-size: 0.96rem;"><?= htmlspecialchars($row['title']) ?></div>
                    </div>
                    <div class="ds-meas-actions">
                        <button type="button" class="ds-mbtn ds-mbtn-edit"
                                data-meas="<?= htmlspecialchars(json_encode($payload, JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>"
                                onclick="openMeasModalFromBtn(this)">
                            <i class="bi bi-pencil-square"></i>
                            <span>Edit</span>
                        </button>
                        <form method="POST" style="margin:0; display:inline-flex;" onsubmit="return confirm('આ માપ ડિલીટ કરવું છે?');">
                            <input type="hidden" name="action" value="delete_measurement">
                            <input type="hidden" name="measurement_id" value="<?= (int)$row['id'] ?>">
                            <button type="submit" class="ds-mbtn ds-mbtn-del" aria-label="Delete" title="Delete">
                                <i class="bi bi-trash"></i>
                            </button>
                        </form>
                    </div>
                </div>

                <div class="ds-meas-grid">
                    <?php foreach ($allMerged as $fk => $fv): ?>
                        <div class="ds-meas-pill">
                            <div class="ds-meas-pill-lbl" title="<?= htmlspecialchars($fk) ?>"><?= htmlspecialchars($fk) ?></div>
                            <div class="ds-meas-pill-val"><?= htmlspecialchars($fv) ?>"</div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php if (!empty($row['notes'])): ?>
                    <div class="small text-muted mt-2 pt-2 border-top">
                        <i class="bi bi-sticky me-1"></i><?= htmlspecialchars($row['notes']) ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- Add / Edit Measurement Modal -->
<div class="modal fade" id="dsMeasModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable" style="max-width: 470px; margin: 12px auto;">
        <div class="modal-content border-0 shadow-lg ds-search-modal" style="border-radius: 20px;">
            <div class="modal-header border-0 pb-1">
                <h6 class="modal-title fw-bold" id="dsMeasModalTitle">નવું માપ ઉમેરો</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" class="modal-body pt-2" onsubmit="return validateMeasForm(this);">
                <input type="hidden" name="action" value="save_measurement">
                <input type="hidden" name="measurement_id" id="dsMeasId" value="0">

                <div class="mb-2">
                    <label class="form-label small fw-bold">કોનું માપ છે? (નામ) *</label>
                    <input type="text" name="person_name" id="dsMeasPerson" class="form-control-app" placeholder="દા.ત. મારું પોતાનું / મમ્મી / રિયાબેન" required>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-bold">કપડાંનો પ્રકાર પસંદ કરો *</label>
                    <select name="category" id="dsMeasCat" class="form-control-app" onchange="renderTemplateFields(this.value, {})">
                        <?php foreach ($templates as $tpl): ?>
                            <option value="<?= htmlspecialchars($tpl['slug']) ?>"><?= htmlspecialchars($tpl['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="row g-2 mb-3" id="dsTemplateFieldsBox"></div>

                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="small fw-bold text-muted">વધારાનું માપ (Extra)</span>
                        <button type="button" class="ds-mbtn ds-mbtn-add" onclick="addExtraMeasRow('', '')">
                            <i class="bi bi-plus-lg"></i>
                            <span>માપ ઉમેરો</span>
                        </button>
                    </div>
                    <div id="dsExtraFieldsBox"></div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-bold">ખાસ નોંધ (વૈકલ્પિક)</label>
                    <input type="text" name="notes" id="dsMeasNotes" class="form-control-app" placeholder="દા.ત. ગળું ડીપ રાખવું / લૂઝ ફિટિંગ">
                </div>

                <button type="submit" class="btn-app btn-primary">
                    <i class="bi bi-check2-circle me-1"></i> માપ સેવ કરો
                </button>
            </form>
        </div>
    </div>
</div>

<script>
var DS_MEAS_TEMPLATES = <?= json_encode(array_column($templates, null, 'slug'), JSON_UNESCAPED_UNICODE) ?>;

function escAttr(s) {
    return String(s || '').replace(/[&<>"']/g, function(m) {
        return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[m];
    });
}

function renderTemplateFields(slug, existingVals) {
    var box = document.getElementById('dsTemplateFieldsBox');
    if (!box) return;
    var tpl = DS_MEAS_TEMPLATES[slug];
    var fields = (tpl && Array.isArray(tpl.fields)) ? tpl.fields : [];
    var vals = existingVals || {};
    var matchedKeys = {};

    box.innerHTML = fields.map(function(lbl) {
        matchedKeys[lbl] = true;
        var val = (vals[lbl] !== undefined && vals[lbl] !== null) ? vals[lbl] : '';
        return '<div class="col-6">' +
            '<label class="form-label mb-1" style="font-size:0.76rem;font-weight:600;">' + escAttr(lbl) + '</label>' +
            '<input type="hidden" name="field_label[]" value="' + escAttr(lbl) + '">' +
            '<div class="ds-inch-wrap">' +
                '<input type="number" step="0.25" min="0.5" max="150" inputmode="decimal" name="field_val[]" class="form-control-app py-2" placeholder="0.0" value="' + escAttr(val) + '">' +
                '<span class="ds-inch-unit">ઇંચ</span>' +
            '</div>' +
        '</div>';
    }).join('');

    // Any saved measurements whose labels aren't in the template go into Extra so nothing is lost on Edit
    Object.keys(vals).forEach(function(k) {
        if (!matchedKeys[k] && vals[k] !== '') {
            addExtraMeasRow(k, vals[k]);
        }
    });
}

function addExtraMeasRow(lbl, val) {
    var box = document.getElementById('dsExtraFieldsBox');
    if (!box) return;
    var row = document.createElement('div');
    row.className = 'ds-extra-row';
    row.innerHTML =
        '<input type="text" name="extra_label[]" class="form-control-app py-2" placeholder="માપનું નામ (દા.ત. કફ)" value="' + escAttr(lbl) + '">' +
        '<div class="ds-inch-wrap">' +
            '<input type="number" step="0.25" min="0.5" max="150" inputmode="decimal" name="extra_val[]" class="form-control-app py-2" placeholder="ઇંચ" value="' + escAttr(val) + '">' +
            '<span class="ds-inch-unit">ઇંચ</span>' +
        '</div>' +
        '<button type="button" class="ds-mbtn ds-mbtn-del" style="width:38px;height:38px;" onclick="this.parentElement.remove();" aria-label="Remove">&times;</button>';
    box.appendChild(row);
}

function openMeasModalFromBtn(btn) {
    if (!btn) return;
    var raw = btn.getAttribute('data-meas');
    if (!raw) {
        openMeasModal(null);
        return;
    }
    try {
        openMeasModal(JSON.parse(raw));
    } catch (e) {
        openMeasModal(null);
    }
}

function validateMeasForm(form) {
    var nums = form.querySelectorAll('input[type="number"]');
    var hasAny = false;
    for (var i = 0; i < nums.length; i++) {
        var v = String(nums[i].value || '').trim();
        if (v !== '') {
            hasAny = true;
            var n = parseFloat(v);
            if (isNaN(n) || n <= 0 || n > 150) {
                alert('મહેરબાની કરીને સાચું ઇંચ માપ (0.5 થી 150 વચ્ચે) દાખલ કરો.');
                nums[i].focus();
                return false;
            }
        }
    }
    if (!hasAny) {
        alert('ઓછામાં ઓછું એક માપ ઇંચમાં દાખલ કરો.');
        return false;
    }
    return true;
}

function openMeasModal(data) {
    var modalEl = document.getElementById('dsMeasModal');
    var titleEl = document.getElementById('dsMeasModalTitle');
    var idEl = document.getElementById('dsMeasId');
    var personEl = document.getElementById('dsMeasPerson');
    var catEl = document.getElementById('dsMeasCat');
    var notesEl = document.getElementById('dsMeasNotes');
    var extraBox = document.getElementById('dsExtraFieldsBox');
    if (extraBox) extraBox.innerHTML = '';

    if (data) {
        if (titleEl) titleEl.textContent = 'માપ સુધારો (Edit)';
        if (idEl) idEl.value = data.id || 0;
        if (personEl) personEl.value = data.person_name || '';
        var targetSlug = (data.category && DS_MEAS_TEMPLATES[data.category])
            ? data.category
            : (catEl && catEl.options[0] ? catEl.options[0].value : '');
        if (catEl) catEl.value = targetSlug;
        if (notesEl) notesEl.value = data.notes || '';
        renderTemplateFields(targetSlug, data.values || {});
        if (data.extras) {
            Object.keys(data.extras).forEach(function(k) {
                addExtraMeasRow(k, data.extras[k]);
            });
        }
    } else {
        if (titleEl) titleEl.textContent = 'નવું માપ ઉમેરો';
        if (idEl) idEl.value = '0';
        if (personEl) personEl.value = '';
        if (catEl && catEl.options[0]) catEl.selectedIndex = 0;
        if (notesEl) notesEl.value = '';
        renderTemplateFields(catEl ? catEl.value : '', {});
    }

    if (modalEl && window.bootstrap && window.bootstrap.Modal) {
        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
