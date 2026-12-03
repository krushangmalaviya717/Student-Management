<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/services/CoursePlanService.php';
require_permission('import.manage');

function import_parse_date(?string $raw): ?string
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return null;
    }
    foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'd-M-Y', 'd M Y', 'm/d/Y', 'Y/m/d', 'd.m.Y'] as $fmt) {
        $dt = DateTime::createFromFormat($fmt, $raw);
        if ($dt && $dt->format($fmt) === $raw) {
            return $dt->format('Y-m-d');
        }
    }
    $ts = strtotime($raw);
    return $ts ? date('Y-m-d', $ts) : null;
}

function import_guess_col(array $headers, array $candidates): string
{
    foreach ($headers as $idx => $h) {
        $norm = strtolower(trim(str_replace([' ', '-', '.'], '_', preg_replace('/^\xEF\xBB\xBF/', '', (string)$h))));
        if (in_array($norm, $candidates, true)) {
            return (string)$idx;
        }
    }
    foreach ($headers as $idx => $h) {
        $norm = strtolower(trim(str_replace([' ', '-', '.'], '_', preg_replace('/^\xEF\xBB\xBF/', '', (string)$h))));
        foreach ($candidates as $cand) {
            if ($cand !== '' && str_contains($norm, $cand)) {
                return (string)$idx;
            }
        }
    }
    return '';
}

$pdo = db();
$results = null;
$error = null;
$previewData = null;

// Handle Sample CSV Download
if (isset($_GET['sample'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="devangi_student_import_sample.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'form_no', 'registration_no', 'name', 'student_mobile', 'husband_father_mobile',
        'home_mobile', 'age', 'address', 'knows_sewing', 'previous_sewing_work',
        'batch_id_or_time', 'entry_date', 'expiry_date', 'status',
        'relative_name', 'relative_mobile', 'relation'
    ]);
    fputcsv($out, [
        'F-2025-001', 'REG-001', 'Pooja Patel', '9876543210', '9876543211',
        '', '24', '12, Shanti Nagar, Surat', '1', 'Basic stitching experience',
        '10:00 AM - 12:00 PM', '2026-08-01', '2026-09-15', 'active',
        'Riya Patel', '9876543212', 'Sister'
    ]);
    fputcsv($out, [
        'F-2025-002', 'REG-002', 'Anjali Sharma', '9123456780', '',
        '', '28', '45, Navrang Society, Surat', '0', '',
        '1:00 PM - 3:00 PM', '2026-07-10', '2026-08-24', 'course_completed',
        '', '', ''
    ]);
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $step = $_POST['step'] ?? 'upload';

    if ($step === 'upload' && isset($_FILES['csv_file'])) {
        if ($_FILES['csv_file']['error'] !== UPLOAD_ERR_OK) {
            $error = 'File upload failed. Please choose a valid CSV file.';
        } else {
            $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
            if (!$handle) {
                $error = 'Unable to read uploaded file.';
            } else {
                $allRows = [];
                while (($row = fgetcsv($handle)) !== false) {
                    if (empty(array_filter($row, fn($v) => trim((string)$v) !== ''))) {
                        continue;
                    }
                    $allRows[] = $row;
                }
                fclose($handle);

                if (empty($allRows)) {
                    $error = 'Uploaded CSV file is empty.';
                } else {
                    $tmpToken = bin2hex(random_bytes(12));
                    $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'devangi_imp_' . $tmpToken . '.json';
                    file_put_contents($tmpPath, json_encode($allRows));
                    $_SESSION['_import_csv_token'] = $tmpToken;
                    $_SESSION['_import_csv_path'] = $tmpPath;

                    $firstRow = $allRows[0];
                    $origFileBase = pathinfo((string)($_FILES['csv_file']['name'] ?? ''), PATHINFO_FILENAME);
                    $previewData = [
                        'token' => $tmpToken,
                        'filename_batch' => trim(str_replace(['_', '.csv'], [' ', ''], $origFileBase)),
                        'total_rows' => count($allRows),
                        'headers' => $firstRow,
                        'sample_rows' => array_slice($allRows, 0, 4),
                        'guesses' => [
                            'name' => import_guess_col($firstRow, ['name', 'student_name', 'full_name']),
                            'mobile' => import_guess_col($firstRow, ['student_mobile', 'mobile', 'number', 'phone', 'mobile_no', 'contact']),
                            'address' => import_guess_col($firstRow, ['address', 'addr', 'city']),
                            'entry_date' => import_guess_col($firstRow, ['entry_date', 'joining_date', 'join_date', 'start_date', 'date']),
                            'expiry_date' => import_guess_col($firstRow, ['expiry_date', 'exit_date', 'final_expiry_date', 'last_class_day', 'end_date']),
                            'batch' => import_guess_col($firstRow, ['batch_id_or_time', 'batch', 'batch_time']),
                            'form_no' => import_guess_col($firstRow, ['form_no', 'form']),
                            'reg_no' => import_guess_col($firstRow, ['registration_no', 'reg_no', 'reg']),
                            'status' => import_guess_col($firstRow, ['status']),
                        ],
                    ];
                }
            }
        }
    } elseif ($step === 'execute') {
        $token = trim((string)($_POST['import_token'] ?? ''));
        $tmpPath = $_SESSION['_import_csv_path'] ?? '';
        if ($token === '' || $token !== ($_SESSION['_import_csv_token'] ?? '') || !$tmpPath || !is_file($tmpPath)) {
            $error = 'Import session expired. Please upload your CSV file again.';
        } else {
            $allRows = json_decode(file_get_contents($tmpPath), true);
            @unlink($tmpPath);
            unset($_SESSION['_import_csv_token'], $_SESSION['_import_csv_path']);

            $hasHeader = !empty($_POST['has_header']);
            $defaultOldCompleted = !empty($_POST['mark_old_completed']);
            $createClosedBatches = !empty($_POST['create_closed_batches']);
            $defaultBatchName = trim((string)($_POST['default_batch_name'] ?? ''));
            if ($defaultBatchName === '__custom__') {
                $defaultBatchName = trim((string)($_POST['default_batch_custom'] ?? ''));
            }
            $colMap = [
                'name' => $_POST['col_name'] ?? '',
                'mobile' => $_POST['col_mobile'] ?? '',
                'address' => $_POST['col_address'] ?? '',
                'entry_date' => $_POST['col_entry_date'] ?? '',
                'expiry_date' => $_POST['col_expiry_date'] ?? '',
                'batch' => $_POST['col_batch'] ?? '',
                'form_no' => $_POST['col_form_no'] ?? '',
                'reg_no' => $_POST['col_reg_no'] ?? '',
                'status' => $_POST['col_status'] ?? '',
            ];

            if ($colMap['name'] === '') {
                $error = 'Please select which column is Student Name.';
            } elseif (!is_array($allRows) || empty($allRows)) {
                $error = 'No rows found to import.';
            } else {
                $batches = $pdo->query("SELECT id, name, start_time FROM batches ORDER BY start_time ASC")->fetchAll();
                $batchList = [];
                foreach ($batches as $b) {
                    $batchList[strtolower(trim($b['name']))] = (int)$b['id'];
                    $batchList[(string)$b['id']] = (int)$b['id'];
                }

                $getVal = function (array $row, string $key) use ($colMap): string {
                    $idx = $colMap[$key] ?? '';
                    if ($idx === '' || !is_numeric($idx)) return '';
                    return trim((string)($row[(int)$idx] ?? ''));
                };

                $importedCount = 0;
                $skippedCount = 0;
                $errors = [];

                $pdo->beginTransaction();
                try {
                    foreach ($allRows as $i => $row) {
                        $rowNum = $i + 1;
                        if ($hasHeader && $i === 0) {
                            continue;
                        }

                        $name = $getVal($row, 'name');
                        $mobile = $getVal($row, 'mobile');
                        if ($name === '' || preg_match('/^[\W_]+$/u', $name)) {
                            $skippedCount++;
                            $errors[] = "Row #$rowNum: Empty or invalid Student Name (skipped).";
                            continue;
                        }
                        if ($mobile === '' || in_array(strtolower($mobile), ['na', 'n/a', 'null', 'none'], true)) {
                            $mobile = '-';
                        }

                        $formNo = $getVal($row, 'form_no');
                        if ($formNo === '') {
                            $formNo = generate_form_no();
                        }
                        $regNo = $getVal($row, 'reg_no') ?: null;

                        $dupStmt = $pdo->prepare("SELECT id FROM students WHERE form_no = ? OR (registration_no IS NOT NULL AND registration_no = ?)");
                        $dupStmt->execute([$formNo, $regNo]);
                        if ($dupStmt->fetch()) {
                            $skippedCount++;
                            $errors[] = "Row #$rowNum: Duplicate record for Form No '$formNo' or Reg No '$regNo'. Skipped.";
                            continue;
                        }

                        $batchRaw = $getVal($row, 'batch');
                        if ($batchRaw === '' && $defaultBatchName !== '') {
                            $batchRaw = $defaultBatchName;
                        }
                        $batchStr = strtolower($batchRaw);
                        $batchId = null;
                        if ($batchStr !== '') {
                            if (isset($batchList[$batchStr])) {
                                $batchId = $batchList[$batchStr];
                            } else {
                                foreach ($batches as $b) {
                                    $bNameNorm = strtolower(trim($b['name']));
                                    $start12 = !empty($b['start_time']) ? strtolower(date('g:i', strtotime($b['start_time']))) : '';
                                    $startHour = !empty($b['start_time']) ? strtolower(date('g', strtotime($b['start_time']))) : '';
                                    if (str_contains($batchStr, $bNameNorm) || ($start12 !== '' && str_contains($batchStr, $start12)) || ($startHour !== '' && preg_match('/\b' . preg_quote($startHour, '/') . '(?::\d{2})?\b/', $batchStr))) {
                                        $batchId = (int)$b['id'];
                                        break;
                                    }
                                }
                            }
                            if (!$batchId && $createClosedBatches) {
                                $startT = '08:00:00';
                                $endT = '10:00:00';
                                if (preg_match('/^(.+?)\s*(?:to|-|–)\s*(.+)$/i', $batchRaw, $bm)) {
                                    $ts1 = strtotime(trim($bm[1]));
                                    $ts2 = strtotime(trim($bm[2]));
                                    if ($ts1 !== false && $ts2 !== false) {
                                        $startT = date('H:i:s', $ts1);
                                        $endT = date('H:i:s', $ts2);
                                    } elseif (preg_match('/(\d{1,2})\s*(?:to|-|–)\s*(\d{1,2})/i', $batchRaw, $bm2)) {
                                        $h1 = (int)$bm2[1];
                                        $h2 = (int)$bm2[2];
                                        if ($h1 >= 1 && $h1 <= 7) $h1 += 12;
                                        if ($h2 >= 1 && $h2 <= 8) $h2 += 12;
                                        $startT = sprintf('%02d:00:00', $h1);
                                        $endT = sprintf('%02d:00:00', $h2);
                                    }
                                }
                                $insBatch = $pdo->prepare("INSERT INTO batches (name, batch_days, start_time, end_time, capacity, is_active) VALUES (?, 'Mon-Sat', ?, ?, 8, 0)");
                                $insBatch->execute([$batchRaw, $startT, $endT]);
                                $batchId = (int)$pdo->lastInsertId();
                                $newB = ['id' => $batchId, 'name' => $batchRaw, 'start_time' => $startT];
                                $batches[] = $newB;
                                $batchList[$batchStr] = $batchId;
                            }
                        }

                        $entryDate = import_parse_date($getVal($row, 'entry_date'));
                        $expiryDate = import_parse_date($getVal($row, 'expiry_date'));
                        if ($entryDate && !$expiryDate) {
                            $courseDays = max(1, (int)get_setting('course_duration_days', 45));
                            $totalBatches = max(1, (int)get_setting('course_45_batches', 39));
                            $expiryDate = CoursePlanService::calculateBaseExpiry($entryDate, $courseDays, false, $totalBatches);
                        }

                        $rawStatus = $getVal($row, 'status');
                        if ($rawStatus !== '') {
                            $status = $rawStatus;
                        } elseif ($defaultOldCompleted || ($expiryDate && $expiryDate < date('Y-m-d'))) {
                            $status = 'course_completed';
                        } else {
                            $status = 'active';
                        }
                        $validStatuses = ['draft', 'confirmed', 'waiting_ready', 'active', 'extended', 'course_completed', 'cancelled', 'inactive'];
                        if (!in_array($status, $validStatuses, true)) {
                            $status = $defaultOldCompleted ? 'course_completed' : 'active';
                        }

                        $snapFormFee = (float)get_setting('form_fee', 500);
                        $snapJoiningFee = (float)get_setting('joining_fee', 3500);
                        $snapSecondPayment = (float)get_setting('second_payment_amount', 4000);
                        $snapTotalCourseFee = $snapFormFee + $snapJoiningFee + $snapSecondPayment;

                        $formStatus = ($regNo || in_array($status, ['active', 'extended', 'course_completed'], true)) ? 'confirmed' : 'draft';
                        $confirmedAt = $formStatus === 'confirmed' ? ($entryDate ?: date('Y-m-d H:i:s')) : null;
                        $courseStatus = in_array($status, ['active', 'extended', 'course_completed'], true)
                            ? ($status === 'extended' ? 'extended' : ($status === 'course_completed' ? 'completed' : 'active'))
                            : 'not_started';

                        $address = $getVal($row, 'address') ?: 'Surat';

                        $stmt = $pdo->prepare(
                            "INSERT INTO students
                                (form_no, registration_no, form_submit_date, form_status, confirmed_at,
                                 name, student_mobile, address,
                                 joined_batch_id, preferred_batch_id,
                                 entry_date, base_expiry_date, final_expiry_date, course_status, status,
                                 is_imported, created_by, created_at,
                                 form_fee_amount, joining_fee_amount, second_payment_amount, total_course_fee)
                             VALUES
                                (?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, NOW(), ?, ?, ?, ?)"
                        );
                        $stmt->execute([
                            $formNo, $regNo, $formStatus, $confirmedAt,
                            $name, $mobile, $address,
                            $batchId, $batchId,
                            $entryDate, $expiryDate, $expiryDate, $courseStatus, $status,
                            current_user()['id'],
                            $snapFormFee, $snapJoiningFee, $snapSecondPayment, $snapTotalCourseFee
                        ]);
                        $importedCount++;
                    }

                    log_audit('import', null, 'csv_import', null, ['imported' => $importedCount, 'skipped' => $skippedCount]);
                    $pdo->commit();
                    $results = ['imported' => $importedCount, 'skipped' => $skippedCount, 'errors' => $errors];
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $error = 'Import failed: ' . $e->getMessage();
                }
            }
        }
    }
}

$pageTitle = 'Historical Data Migration (CSV Import)';
require_once __DIR__ . '/../includes/layout_header.php';
?>

<style>
.file-drop-input {
    width: 100%;
    padding: 12px 14px;
    border: 1px dashed var(--border-input);
    border-radius: var(--radius);
    background: var(--surface-subtle);
    font-size: 13.5px;
    cursor: pointer;
}
.import-error-box {
    background: var(--danger-bg);
    border: 1px solid var(--danger-border);
    color: #991B1B;
    padding: 12px 14px;
    border-radius: var(--radius);
    font-size: 13px;
    margin-top: 12px;
}
.map-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 14px;
}
@media (max-width: 820px) {
    .map-grid { grid-template-columns: 1fr; }
}
</style>

<div class="page-header">
    <div>
        <p class="page-header-subtitle">Upload your Excel/CSV in any column order and map columns below.</p>
    </div>
    <div class="action-group">
        <a href="?sample=1" class="btn btn-secondary btn-export btn-sm">
            Download Sample CSV Template
        </a>
    </div>
</div>

<?php if ($error): ?>
    <div class="flash flash-error"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($results): ?>
    <div class="card">
        <div class="card-header-bar">
            <h2>Import Summary</h2>
            <span class="badge badge-green">Completed</span>
        </div>
        <div style="display: flex; gap: 24px; flex-wrap: wrap; font-size: 13.5px;">
            <div><strong>Successfully Imported:</strong> <?= (int)$results['imported'] ?> student record<?= (int)$results['imported'] === 1 ? '' : 's' ?></div>
            <div><strong>Skipped / Failed:</strong> <?= (int)$results['skipped'] ?> record<?= (int)$results['skipped'] === 1 ? '' : 's' ?></div>
        </div>
        <?php if ($results['errors']): ?>
            <div class="import-error-box">
                <strong>Error Details:</strong>
                <ul style="margin: 6px 0 0 20px; padding: 0;">
                    <?php foreach ($results['errors'] as $err): ?>
                        <li><?= e($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($previewData): ?>
<div class="card">
    <div class="card-header-bar">
        <div>
            <h2>Step 2: Map Your Excel Columns (<?= (int)$previewData['total_rows'] ?> rows detected)</h2>
            <p class="muted" style="margin: 2px 0 0; font-size: 12.5px;">Select which column in your file belongs to each field below.</p>
        </div>
    </div>

    <div class="table-wrap" style="margin-bottom: 18px; border: 1px solid var(--border-light); border-radius: 8px;">
        <table>
            <thead>
                <tr>
                    <?php foreach ($previewData['headers'] as $idx => $h): ?>
                        <th>Col <?= $idx + 1 ?>: <?= e($h ?: '-') ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach (array_slice($previewData['sample_rows'], 1) as $sRow): ?>
                <tr>
                    <?php foreach ($previewData['headers'] as $idx => $_): ?>
                        <td><?= e($sRow[$idx] ?? '') ?></td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="step" value="execute">
        <input type="hidden" name="import_token" value="<?= e($previewData['token']) ?>">

        <?php
        $colOptions = function (string $selected, string $skipLabel = '-- Skip / Not in file --') use ($previewData): string {
            $html = '<option value="">' . e($skipLabel) . '</option>';
            foreach ($previewData['headers'] as $idx => $h) {
                $sampleVal = trim((string)($previewData['sample_rows'][1][$idx] ?? ''));
                $label = 'Col ' . ($idx + 1) . ': ' . ($h !== '' ? $h : '(No Header)') . ($sampleVal !== '' ? ' [e.g. ' . mb_substr($sampleVal, 0, 22) . ']' : '');
                $selAttr = ($selected !== '' && (string)$idx === $selected) ? ' selected' : '';
                $html .= '<option value="' . $idx . '"' . $selAttr . '>' . e($label) . '</option>';
            }
            return $html;
        };
        ?>

        <div class="map-grid">
            <div class="form-group">
                <label>Student Name *</label>
                <select name="col_name" required><?= $colOptions($previewData['guesses']['name'], '-- Select Name Column --') ?></select>
            </div>
            <div class="form-group">
                <label>Mobile / Number (Optional)</label>
                <select name="col_mobile"><?= $colOptions($previewData['guesses']['mobile'], '-- Use "-" if missing --') ?></select>
            </div>
            <div class="form-group">
                <label>Address (Optional)</label>
                <select name="col_address"><?= $colOptions($previewData['guesses']['address']) ?></select>
            </div>
            <div class="form-group">
                <label>Entry Date (Optional)</label>
                <select name="col_entry_date"><?= $colOptions($previewData['guesses']['entry_date']) ?></select>
            </div>
            <div class="form-group">
                <label>Exit / Expiry Date (Optional)</label>
                <select name="col_expiry_date"><?= $colOptions($previewData['guesses']['expiry_date'], '-- Auto-calculate 45 days --') ?></select>
            </div>
            <div class="form-group">
                <label>Batch Column (Optional)</label>
                <select name="col_batch"><?= $colOptions($previewData['guesses']['batch']) ?></select>
            </div>
            <div class="form-group">
                <label>Or Select Default Batch (if no Batch column)</label>
                <?php
                $allDbBatches = $pdo->query("SELECT name, is_active FROM batches ORDER BY start_time ASC")->fetchAll();
                $presetBatches = [
                    '8:00 AM - 10:00 AM',
                    '7:00 AM - 9:00 AM',
                    '9:00 AM - 11:00 AM',
                    '12:00 PM - 2:00 PM',
                    '7:00 PM - 9:00 PM',
                ];
                $existingNamesLower = array_map(fn($b) => strtolower(trim($b['name'])), $allDbBatches);
                $fnameGuess = strtolower(trim((string)($previewData['filename_batch'] ?? '')));
                $matchedPreset = '';
                foreach ($allDbBatches as $dbB) {
                    if ($fnameGuess !== '' && str_contains(strtolower($dbB['name']), $fnameGuess)) {
                        $matchedPreset = $dbB['name'];
                        break;
                    }
                }
                if ($matchedPreset === '' && preg_match('/\b8\b.*\b10\b/', $fnameGuess)) {
                    $matchedPreset = '8:00 AM - 10:00 AM';
                }
                ?>
                <select name="default_batch_name" id="defaultBatchSelect" onchange="document.getElementById('defaultBatchCustomWrap').style.display = (this.value === '__custom__') ? 'block' : 'none';">
                    <option value="">-- No Batch / Skip --</option>
                    <?php foreach ($allDbBatches as $dbB): ?>
                        <option value="<?= e($dbB['name']) ?>" <?= $matchedPreset === $dbB['name'] ? 'selected' : '' ?>>
                            <?= e($dbB['name']) ?><?= empty($dbB['is_active']) ? ' (Closed / Inactive)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                    <?php foreach ($presetBatches as $pb):
                        if (in_array(strtolower($pb), $existingNamesLower, true)) continue;
                    ?>
                        <option value="<?= e($pb) ?>" <?= $matchedPreset === $pb ? 'selected' : '' ?>>
                            <?= e($pb) ?> (Will save as Closed / Historical)
                        </option>
                    <?php endforeach; ?>
                    <option value="__custom__">-- Other Custom Batch Name --</option>
                </select>
                <div id="defaultBatchCustomWrap" style="display:none; margin-top:6px;">
                    <input type="text" name="default_batch_custom" placeholder="e.g. 8:00 AM - 10:00 AM">
                </div>
            </div>
            <div class="form-group">
                <label>Form No (Optional)</label>
                <select name="col_form_no"><?= $colOptions($previewData['guesses']['form_no'], '-- Auto-generate --') ?></select>
            </div>
            <div class="form-group">
                <label>Registration No (Optional)</label>
                <select name="col_reg_no"><?= $colOptions($previewData['guesses']['reg_no']) ?></select>
            </div>
            <div class="form-group">
                <label>Status (Optional)</label>
                <select name="col_status"><?= $colOptions($previewData['guesses']['status'], '-- Use Checkbox Below --') ?></select>
            </div>
        </div>

        <div class="form-group" style="margin-top: 8px;">
            <label class="checkbox-label">
                <input type="checkbox" name="has_header" value="1" checked>
                <span>Row 1 is Column Header (skip Row 1 while importing)</span>
            </label>
            <label class="checkbox-label" style="margin-top: 6px;">
                <input type="checkbox" name="mark_old_completed" value="1" checked>
                <span>Import as Old / Completed Students (<code>course_completed</code> &mdash; active batch seat નહીં રોકે અને Alumni Practice માં દેખાશે)</span>
            </label>
            <label class="checkbox-label" style="margin-top: 6px;">
                <input type="checkbox" name="create_closed_batches" value="1" checked>
                <span>Auto-create missing old batches (e.g. <code>8 to 10</code>) as <strong>Closed / Inactive</strong> (નવા એડમિશનમાં નહીં દેખાય, ફક્ત જૂના રેકોર્ડમાં દેખાશે)</span>
            </label>
        </div>

        <div class="form-actions">
            <a href="<?= url('public/import.php') ?>" class="btn btn-secondary">Cancel / Upload Another File</a>
            <button type="submit" class="btn">Confirm &amp; Import Students</button>
        </div>
    </form>
</div>
<?php else: ?>
<div class="card">
    <div class="card-header-bar">
        <div>
            <h2>Step 1: Upload CSV File</h2>
            <p class="muted" style="margin: 2px 0 0; font-size: 12.5px;">Excel ને <strong>Save As &rarr; CSV</strong> કરીને upload કરો. પછીના સ્ટેપમાં તમે જાતે Column પસંદ કરી શકશો.</p>
        </div>
    </div>

    <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="step" value="upload">
        <div class="form-group">
            <label for="import_csv_file">Select CSV File (.csv) *</label>
            <input type="file" id="import_csv_file" name="csv_file" accept=".csv" required class="file-drop-input">
        </div>

        <div class="form-actions">
            <button type="submit" class="btn">
                Next: Map Columns &rarr;
            </button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/layout_footer.php'; ?>
