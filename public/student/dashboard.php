<?php
$pageTitle = 'ડેશબોર્ડ - Devangi Student';
$activePage = 'dashboard';
require_once __DIR__ . '/includes/header.php';
require_student_login();

reload_student_session();
$s = current_student();
$studentId = (int)$s['id'];

// Handle ready date submission from student
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_my_ready_date'])) {
    $readyDate = trim($_POST['ready_date'] ?? '');
    if (!empty($readyDate)) {
        require_once __DIR__ . '/../../includes/services/StudentService.php';
        StudentService::updateResumeReadyDate($studentId, $readyDate, 'વિદ્યાર્થી દ્વારા પોર્ટલ પરથી નોંધાવેલ');
        flash('success', 'તમારી ફરી ક્લાસ આવવા માટેની તારીખ (' . date('d M, Y', strtotime($readyDate)) . ') સફળતાપૂર્વક નોંધાઈ ગઈ છે.');
        redirect('public/student/dashboard.php');
    }
}

// Check joined, paused & completion status accurately
$isPaused = (!empty($s['is_paused']) || $s['status'] === 'paused');
$isJoined = !empty($s['entry_date']) || !empty($s['joined_batch_id']) || in_array($s['status'], ['active', 'extended', 'course_completed', 'joining_confirmed', 'paused']);
$isCourseCompleted = ($s['status'] === 'course_completed' || ($s['course_status'] ?? '') === 'completed');

// Fetch total extension days
$totalExtensionDays = 0;
try {
    $stmtExt = db()->prepare("SELECT COALESCE(SUM(extension_days), 0) FROM extensions WHERE student_id = ?");
    $stmtExt->execute([$studentId]);
    $totalExtensionDays = (int)$stmtExt->fetchColumn();
} catch (Throwable $e) {
    $totalExtensionDays = 0;
}

// Fallback check from base and final expiry dates
if ($totalExtensionDays === 0 && !empty($s['base_expiry_date']) && !empty($s['final_expiry_date'])) {
    try {
        $bDate = new DateTime($s['base_expiry_date']);
        $fDate = new DateTime($s['final_expiry_date']);
        if ($fDate > $bDate) {
            $diff = $bDate->diff($fDate)->days;
            if ($diff > 0) $totalExtensionDays = $diff;
        }
    } catch (Throwable $e) {}
}

// Fee calculation
$totalPaid = 0;
try {
    $stmtFees = db()->prepare("SELECT SUM(amount) FROM payments WHERE student_id = ? AND status = 'success'");
    $stmtFees->execute([$studentId]);
    $totalPaid = (float)($stmtFees->fetchColumn() ?: 0);
} catch (Throwable $e) {
    $totalPaid = 0;
}

// Balance due check
$balanceDue = 0;
try {
    $invStmt = db()->prepare("SELECT COALESCE(SUM(total_amount), 0) FROM invoices WHERE student_id = ? AND (payment_status != 'paid' OR payment_status IS NULL)");
    $invStmt->execute([$studentId]);
    $balanceDue = (float)$invStmt->fetchColumn();
} catch (Throwable $e) {
    $balanceDue = 0;
}

$latestNotice = ($hasUnreadNotices && !empty($latestUnreadNotice)) ? $latestUnreadNotice : null;

$statusLabels = [
    'draft' => ['લુક' => 'badge-draft', 'ટેક્સ્ટ' => 'Draft'],
    'confirmed' => ['લુક' => 'badge-draft', 'ટેક્સ્ટ' => 'Confirmed'],
    'waiting_ready' => ['લુક' => 'badge-waiting', 'ટેક્સ્ટ' => 'Waiting (Ready)'],
    'waiting_future_date' => ['લુક' => 'badge-waiting', 'ટેક્સ્ટ' => 'Waiting (Future Date)'],
    'waiting_date_not_confirmed' => ['લુક' => 'badge-waiting', 'ટેક્સ્ટ' => 'Waiting (Pending Date)'],
    'joining_confirmed' => ['લુક' => 'badge-active', 'ટેક્સ્ટ' => 'Joining Confirmed'],
    'active' => ['લુક' => 'badge-active', 'ટેક્સ્ટ' => 'Active'],
    'extended' => ['લુક' => 'badge-active', 'ટેક્સ્ટ' => 'Active (Extended)'],
    'course_completed' => ['લુક' => 'badge-completed', 'ટેક્સ્ટ' => 'Completed'],
    'cancelled' => ['લુક' => 'badge-draft', 'ટેક્સ્ટ' => 'Cancelled'],
];

if ($isCourseCompleted) {
    $currStatus = ['લુક' => 'badge-completed', 'ટેક્સ્ટ' => 'Course Completed'];
} elseif ($isPaused) {
    $currStatus = ['લુક' => 'badge-waiting', 'ટેક્સ્ટ' => 'On Hold (Paused)'];
} elseif ($isJoined) {
    if ($totalExtensionDays > 0) {
        $currStatus = ['લુક' => 'badge-active', 'ટેક્સ્ટ' => 'Active (+' . $totalExtensionDays . ' Days Ext.)'];
    } else {
        $currStatus = ['લુક' => 'badge-active', 'ટેક્સ્ટ' => 'Active'];
    }
} else {
    $currStatus = $statusLabels[$s['status']] ?? ['લુક' => 'badge-draft', 'ટેક્સ્ટ' => $s['status']];
}

$percentComplete = 0;
$daysRemaining = 0;
if ($s['entry_date'] && $s['final_expiry_date']) {
    $start = new DateTime($s['entry_date']);
    $end = new DateTime($s['final_expiry_date']);
    $today = new DateTime();
    $totalDuration = max(1, $start->diff($end)->days);
    
    if ($today >= $end || $isCourseCompleted) {
        $percentComplete = 100;
        $daysRemaining = 0;
    } else {
        $daysCompleted = $today < $start ? 0 : min($totalDuration, $start->diff($today)->days);
        $percentComplete = min(100, round(($daysCompleted / $totalDuration) * 100));
        $daysRemaining = $today > $end ? 0 : $today->diff($end)->days;
    }
}

$heroStatusClass = 'is-draft';
if ($isCourseCompleted) {
    $heroStatusClass = 'is-completed';
} elseif ($isPaused || !$isJoined) {
    $heroStatusClass = ($currStatus['લુક'] ?? '') === 'badge-waiting' ? 'is-waiting' : 'is-draft';
} elseif ($isJoined) {
    $heroStatusClass = 'is-active';
}

$nameParts = preg_split('/\s+/', trim((string)($s['name'] ?? 'S')));
$avatarInitials = strtoupper(mb_substr($nameParts[0] ?? 'S', 0, 1, 'UTF-8') . (isset($nameParts[1]) ? mb_substr($nameParts[1], 0, 1, 'UTF-8') : ''));
$assignedBatchLabel = $s['joined_batch_name'] ?: ($s['preferred_batch_name'] ?: 'ગમે તે બેચ');
$ringCircumference = 2 * M_PI * 31;
$ringOffset = $ringCircumference * (1 - ($percentComplete / 100));
?>

<div class="ds-stagger">

<!-- Notice Banner (Only when unread) -->
<?php if ($latestNotice): ?>
<a href="/public/student/notices.php" class="ds-notice-banner text-decoration-none">
    <div class="ds-notice-icon"><i class="bi bi-bell-fill"></i></div>
    <div style="min-width:0;flex:1;">
        <div class="fw-bold text-dark" style="font-size: 0.9rem;"><?= htmlspecialchars($latestNotice['title']) ?></div>
        <div class="text-muted mt-1" style="font-size: 0.8rem; line-height: 1.45;"><?= nl2br(htmlspecialchars($latestNotice['content'])) ?></div>
    </div>
    <i class="bi bi-chevron-right text-muted align-self-center"></i>
</a>
<?php endif; ?>

<!-- PWA Install Banner on Dashboard -->
<div id="pwaInstallCard" class="pwa-install-card mb-3">
    <div class="d-flex align-items-center gap-2">
        <div style="background: rgba(255,255,255,0.18); width: 42px; height: 42px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; flex-shrink: 0;">
            <i class="bi bi-phone-fill"></i>
        </div>
        <div>
            <div class="fw-bold" style="font-size: 0.95rem;">મોબાઈલ એપ ઇન્સ્ટોલ કરો</div>
            <div class="opacity-75" style="font-size: 0.78rem;">ઝડપી એક્સેસ માટે હોમ સ્ક્રીન પર રાખો</div>
        </div>
    </div>
    <button type="button" class="pwa-install-big-btn pwa-install-trigger" style="padding: 11px 14px; font-size: 0.95rem;" onclick="triggerPwaInstall();">
        <i class="bi bi-download"></i>
        <span>એપ ઇન્સ્ટોલ કરો (Install App)</span>
    </button>
</div>

<!-- Mobile Push Notification Opt-In Card (shown whenever notifications are not ON) -->
<div id="pushNotifyCard" class="pwa-install-card mb-3" style="display:none; background: linear-gradient(135deg, #064e3b 0%, #059669 55%, #10b981 100%); box-shadow: 0 12px 26px -6px rgba(5, 150, 105, 0.32);">
    <div class="d-flex align-items-center gap-2">
        <div style="background: rgba(255,255,255,0.18); width: 42px; height: 42px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.3rem; flex-shrink: 0;">
            <i class="bi bi-bell-fill"></i>
        </div>
        <div>
            <div class="fw-bold" style="font-size: 0.95rem;" id="pushNotifyTitle">નોટિફિકેશન ચાલુ કરો</div>
            <div class="opacity-75" style="font-size: 0.78rem;" id="pushNotifyDesc">ક્લાસની નોટિસ, રજા અને ફી અપડેટ્સ મોબાઇલમાં મેળવો</div>
        </div>
    </div>
    <button type="button" id="pushNotifyBtn" class="pwa-install-big-btn" style="padding: 11px 14px; font-size: 0.95rem; color: #065f46;" onclick="enableStudentPushNotifications();">
        <i class="bi bi-bell-fill"></i>
        <span id="pushNotifyBtnText">નોટિફિકેશન ચાલુ કરો (Allow)</span>
    </button>
</div>

<!-- Student ID Hero Card -->
<div class="ds-hero">
    <div class="ds-hero-top">
        <div class="ds-hero-identity">
            <div class="ds-hero-avatar">
                <?php if (!empty($s['photo_path'])): ?>
                    <img src="<?= htmlspecialchars($s['photo_path']) ?>" alt="<?= htmlspecialchars($s['name']) ?>" class="ds-face-avatar">
                <?php else: ?>
                    <?= htmlspecialchars($avatarInitials) ?>
                <?php endif; ?>
            </div>
            <div style="min-width:0;">
                <div class="ds-hero-name"><?= htmlspecialchars($s['name']) ?></div>
                <div class="ds-hero-id"><?= htmlspecialchars($s['registration_no'] ?: $s['form_no']) ?></div>
            </div>
        </div>
        <span class="ds-hero-status <?= $heroStatusClass ?>">
            <span class="ds-status-dot"></span>
            <?= $currStatus['ટેક્સ્ટ'] ?>
        </span>
    </div>

    <div class="ds-hero-strip">
        <div class="ds-hero-stat">
            <div class="ds-hero-stat-label">Batch</div>
            <div class="ds-hero-stat-val"><?= htmlspecialchars($assignedBatchLabel) ?></div>
        </div>
        <div class="ds-hero-stat">
            <?php if ($isCourseCompleted): ?>
                <div class="ds-hero-stat-label">Course</div>
                <div class="ds-hero-stat-val">100% Completed</div>
            <?php elseif ($isJoined): ?>
                <div class="ds-hero-stat-label">Remaining</div>
                <div class="ds-hero-stat-val"><?= $daysRemaining ?> Days Left</div>
            <?php else: ?>
                <div class="ds-hero-stat-label">Fee Paid</div>
                <div class="ds-hero-stat-val">₹<?= number_format($totalPaid) ?></div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (($s['form_status'] ?? '') === 'draft' || ($s['status'] ?? '') === 'draft'): ?>
<!-- Form Registration Pending Confirmation Banner -->
<div class="card-app mb-3" style="background: linear-gradient(135deg, #FFFBEB 0%, #FEF3C7 100%); border: 1.5px solid #FDE68A;">
    <div class="d-flex align-items-center gap-3">
        <div style="width: 44px; height: 44px; border-radius: 12px; background: #fff; color: #D97706; display: flex; align-items: center; justify-content: center; font-size: 22px; flex-shrink: 0; border: 1px solid #FCD34D;">
            <i class="bi bi-clock-history"></i>
        </div>
        <div>
            <div class="fw-bold mb-1" style="color: #92400E; font-size: 0.95rem;">ફોર્મ સબમિટ થયેલ છે (Registration Pending)</div>
            <div class="small" style="color: #78350F; line-height: 1.4;">
                તમારું ફોર્મ સફળતાપૂર્વક નોંધાઈ ગયું છે. ફોર્મ ફી (₹<?= number_format(!empty($s['form_fee_amount']) ? (float)$s['form_fee_amount'] : 500, 0) ?>) જમા થયા બાદ તમારો રજીસ્ટ્રેશન નંબર કન્ફર્મ થશે અને બેચ ફાળવવામાં આવશે.
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ================= COURSE PAUSED / ON-HOLD SPECIAL SECTION ================= -->
<?php if ($isPaused): ?>
<div class="card-app" style="background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%); border: 1.5px solid #fde68a; position: relative; overflow: hidden; margin-bottom: 20px;">
    <div style="position: absolute; right: -10px; top: -10px; opacity: 0.1; font-size: 7rem; color: #b45309;">
        <i class="bi bi-pause-circle-fill"></i>
    </div>
    <div class="d-flex align-items-center gap-3 mb-3">
        <div style="width: 48px; height: 48px; border-radius: 12px; background: #fff; color: #b45309; display: flex; align-items: center; justify-content: center; font-size: 24px; flex-shrink: 0; border: 1px solid #fcd34d;">
            <i class="bi bi-pause-fill"></i>
        </div>
        <div>
            <h5 class="fw-bold mb-1" style="color: #92400e;">Course Currently On Hold</h5>
            <div class="text-muted small">તમારી વિનંતી મુજબ કોર્સ રોકેલ છે. બાકી દિવસો સુરક્ષિત છે.</div>
        </div>
    </div>
    
    <div class="row g-2 mb-3">
        <div class="col-4">
            <div class="p-2 bg-white rounded border text-center">
                <div class="text-muted" style="font-size: 0.72rem;">Paused On</div>
                <div class="fw-bold text-dark small"><?= !empty($s['paused_at']) ? date('d M, Y', strtotime($s['paused_at'])) : 'N/A' ?></div>
            </div>
        </div>
        <div class="col-4">
            <div class="p-2 bg-white rounded border text-center">
                <div class="text-muted" style="font-size: 0.72rem;">Banked Batches</div>
                <div class="fw-bold text-warning small" style="font-size:0.95rem; color:#b45309 !important;"><?= (int)(($s['paused_remaining_batches'] ?? 0) ?: ($s['paused_remaining_days'] ?? 0)) ?> Batches Safe</div>
            </div>
        </div>
        <div class="col-4">
            <div class="p-2 bg-white rounded border text-center">
                <div class="text-muted" style="font-size: 0.72rem;">Expected Resume</div>
                <div class="fw-bold text-success small"><?= !empty($s['resume_ready_date']) ? date('d M, Y', strtotime($s['resume_ready_date'])) : 'Not Set' ?></div>
            </div>
        </div>
    </div>

    <div class="p-3 bg-white rounded border">
        <form method="post" class="d-flex flex-column gap-2">
            <label class="fw-bold small text-dark"><i class="bi bi-calendar-check text-primary me-1"></i> તમે કઈ તારીખ પછી ફરી શરૂ કરવા તૈયાર છો? (Resume Date)</label>
            <div class="d-flex gap-2">
                <input type="date" name="ready_date" class="form-control form-control-sm" value="<?= htmlspecialchars($s['resume_ready_date'] ?? '') ?>" min="<?= date('Y-m-d') ?>" required>
                <button type="submit" name="update_my_ready_date" class="btn btn-sm btn-primary text-nowrap px-3">Update Date</button>
            </div>
            <div class="text-muted" style="font-size: 0.75rem;">
                <i class="bi bi-info-circle me-1"></i> તમે જણાવેલ તારીખ પછી બેચમાં જગ્યા ખાલી થતાં તમને જોઈન કરવામાં આવશે.
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ================= COURSE COMPLETED SPECIAL SECTION ================= -->
<?php if ($isCourseCompleted): ?>
<div class="card-app" style="background: linear-gradient(135deg, #ffffff 0%, #f8fafc 100%); border: 1.5px solid #cbd5e1; position: relative; overflow: hidden; margin-bottom: 20px;">
    <div style="position: absolute; right: -10px; top: -10px; opacity: 0.07; font-size: 7rem; color: #4338ca;">
        <i class="bi bi-mortarboard-fill"></i>
    </div>
    <div class="d-flex align-items-center gap-3 mb-3">
        <div style="width: 48px; height: 48px; border-radius: 12px; background: #eef2ff; color: #4338ca; display: flex; align-items: center; justify-content: center; font-size: 24px; flex-shrink: 0;">
            <i class="bi bi-mortarboard"></i>
        </div>
        <div>
            <h5 class="fw-bold mb-1" style="color: #1e1b4b;">Congratulations! Course Completed</h5>
            <div class="text-muted small">તમે સફળતાપૂર્વક સિલાઈ અને ફેશન ડિઝાઈનિંગ કોર્સ પૂર્ણ કર્યો છે.</div>
        </div>
    </div>
    
    <div class="row g-2 mb-3">
        <div class="col-4">
            <div class="p-2 bg-white rounded border text-center">
                <div class="text-muted" style="font-size: 0.72rem;">Start Date</div>
                <div class="fw-bold text-dark small"><?= !empty($s['entry_date']) ? date('d M, Y', strtotime($s['entry_date'])) : 'N/A' ?></div>
            </div>
        </div>
        <div class="col-4">
            <div class="p-2 bg-white rounded border text-center">
                <div class="text-muted" style="font-size: 0.72rem;">Completion Date</div>
                <div class="fw-bold text-success small"><?= !empty($s['final_expiry_date']) ? date('d M, Y', strtotime($s['final_expiry_date'])) : date('d M, Y') ?></div>
            </div>
        </div>
        <div class="col-4">
            <div class="p-2 bg-white rounded border text-center">
                <div class="text-muted" style="font-size: 0.72rem;">Duration</div>
                <div class="fw-bold text-primary small">45 <?= $totalExtensionDays > 0 ? '(+' . $totalExtensionDays . ' Ext)' : '' ?> Days</div>
            </div>
        </div>
    </div>

    <!-- Certificate Button -->
    <a href="/public/student/certificate.php" target="_blank" class="btn btn-primary w-100 fw-bold py-2 shadow-sm" style="background: #4338ca; border-color: #4338ca;">
        <i class="bi bi-award-fill me-2"></i> View Certificate
    </a>
</div>
<?php endif; ?>

<!-- Course Progress Card (If active / ongoing) -->
<?php if ($isJoined && !$isCourseCompleted): ?>
<div class="ds-progress-card">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div class="fw-bold text-dark d-flex align-items-center gap-2" style="font-size: 0.98rem;">
            <span style="width: 30px; height: 30px; border-radius: 9px; background: #eff6ff; color: #1e3a8a; display: inline-flex; align-items: center; justify-content: center; font-size: 0.95rem;">
                <i class="bi bi-graph-up-arrow"></i>
            </span>
            <span>Course Progress</span>
        </div>
        <span class="fw-bold" style="font-size: 0.78rem; color: #1e3a8a; background: #eff6ff; border: 1px solid #dbeafe; padding: 4px 10px; border-radius: 999px;">
            <?= $daysRemaining ?> Days Left
        </span>
    </div>

    <div class="ds-progress-head">
        <div class="ds-ring-wrap">
            <svg viewBox="0 0 78 78">
                <defs>
                    <linearGradient id="dsRingGrad" x1="0%" y1="0%" x2="100%" y2="100%">
                        <stop offset="0%" stop-color="#1e3a8a"/>
                        <stop offset="100%" stop-color="#10b981"/>
                    </linearGradient>
                </defs>
                <circle class="ds-ring-bg" cx="39" cy="39" r="31"></circle>
                <circle class="ds-ring-fill" cx="39" cy="39" r="31"
                        stroke-dasharray="<?= number_format($ringCircumference, 2, '.', '') ?>"
                        stroke-dashoffset="<?= number_format($ringOffset, 2, '.', '') ?>"></circle>
            </svg>
            <div class="ds-ring-center">
                <span class="ds-ring-pct"><?= (int)$percentComplete ?>%</span>
                <span class="ds-ring-sub">Done</span>
            </div>
        </div>
        <div style="flex:1;min-width:0;">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="text-muted" style="font-size: 0.78rem;">Started On</span>
                <span class="fw-bold text-dark" style="font-size: 0.85rem;"><?= date('d M, Y', strtotime($s['entry_date'])) ?></span>
            </div>
            <div class="d-flex justify-content-between align-items-center">
                <span class="text-muted" style="font-size: 0.78rem;">Last Class</span>
                <span class="fw-bold text-primary" style="font-size: 0.85rem;"><?= date('d M, Y', strtotime($s['final_expiry_date'])) ?></span>
            </div>
        </div>
    </div>

    <div class="ds-bento-3">
        <div class="ds-bento-cell">
            <div class="ds-bento-cell-label">Base</div>
            <div class="ds-bento-cell-val">45 Days</div>
        </div>
        <div class="ds-bento-cell">
            <div class="ds-bento-cell-label">Extension</div>
            <div class="ds-bento-cell-val <?= $totalExtensionDays > 0 ? 'text-warning' : 'text-muted' ?>">
                <?= $totalExtensionDays > 0 ? '+' . $totalExtensionDays . ' Days' : 'None' ?>
            </div>
        </div>
        <div class="ds-bento-cell">
            <div class="ds-bento-cell-label">Validity</div>
            <div class="ds-bento-cell-val text-success"><?= 45 + $totalExtensionDays ?> Days</div>
        </div>
    </div>

    <?php if ($totalExtensionDays > 0): ?>
    <div class="p-2 mt-3 rounded-3 bg-warning-subtle text-dark small text-center border border-warning-subtle">
        <i class="bi bi-info-circle-fill text-warning me-1"></i>
        તમારા કોર્સમાં <strong>+<?= $totalExtensionDays ?> દિવસનું એક્સટેન્શન</strong> માન્ય રાખેલ છે. તાલીમનો છેલ્લો દિવસ: <strong><?= date('d-M-Y', strtotime($s['final_expiry_date'])) ?></strong> રહેશે.
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- Quick Actions Bento Grid -->
<div class="ds-quick-grid">
    <?php if ($isCourseCompleted): ?>
        <a href="/public/student/certificate.php" target="_blank" class="ds-quick-card is-rose">
            <div class="ds-quick-icon"><i class="bi bi-award"></i></div>
            <div>
                <div class="ds-quick-title">Certificate</div>
                <div class="ds-quick-sub">Download PDF</div>
            </div>
        </a>
    <?php else: ?>
        <a href="/public/student/profile.php" class="ds-quick-card is-blue">
            <div class="ds-quick-icon"><i class="bi bi-person-badge"></i></div>
            <div>
                <div class="ds-quick-title">My Profile</div>
                <div class="ds-quick-sub">ID &amp; Info</div>
            </div>
        </a>
    <?php endif; ?>

    <a href="/public/student/fees.php" class="ds-quick-card is-green">
        <?php if ($balanceDue > 0): ?>
            <span class="ds-due-chip">Due</span>
        <?php endif; ?>
        <div class="ds-quick-icon"><i class="bi bi-wallet2"></i></div>
        <div>
            <div class="ds-quick-title">Fees &amp; Receipts</div>
            <div class="ds-quick-sub"><?= $balanceDue > 0 ? '₹' . number_format($balanceDue) . ' બાકી' : 'All Paid' ?></div>
        </div>
    </a>

    <?php if (!$isJoined && !$isCourseCompleted): ?>
        <a href="/public/student/queue.php" class="ds-quick-card is-amber">
            <div class="ds-quick-icon"><i class="bi bi-hourglass-split"></i></div>
            <div>
                <div class="ds-quick-title">Waiting Queue</div>
                <div class="ds-quick-sub">Live Position</div>
            </div>
        </a>
    <?php else: ?>
        <a href="/public/student/notices.php" class="ds-quick-card is-amber">
            <div class="ds-quick-icon"><i class="bi bi-bell"></i></div>
            <div>
                <div class="ds-quick-title">Notices</div>
                <div class="ds-quick-sub">Class Updates</div>
            </div>
        </a>
    <?php endif; ?>

    <a href="/public/student/profile.php#batchDetails" class="ds-quick-card is-purple">
        <div class="ds-quick-icon"><i class="bi bi-clock-history"></i></div>
        <div>
            <div class="ds-quick-title">Batch &amp; Timing</div>
            <div class="ds-quick-sub">Schedule</div>
        </div>
    </a>
</div>

<!-- Profile & Fee Summary Card -->
<div class="card-app" style="border-radius: 20px; padding: 18px;">
    <div class="card-title" style="margin-bottom: 10px;">
        <span><i class="bi bi-person-lines-fill"></i> Profile Summary</span>
        <a href="/public/student/profile.php" class="text-primary small text-decoration-none fw-bold">View Full &rarr;</a>
    </div>
    <div class="info-row">
        <span class="info-label"><i class="bi bi-telephone me-2 text-muted"></i>Mobile</span>
        <span class="info-value font-monospace"><?= htmlspecialchars($s['student_mobile']) ?></span>
    </div>
    <div class="info-row">
        <span class="info-label"><i class="bi bi-calendar2-week me-2 text-muted"></i>Batch</span>
        <span class="info-value"><?= htmlspecialchars($assignedBatchLabel) ?></span>
    </div>
    <div class="info-row">
        <span class="info-label"><i class="bi bi-plus-circle me-2 text-muted"></i>Extension</span>
        <span class="info-value fw-bold text-dark"><?= $totalExtensionDays > 0 ? '+' . $totalExtensionDays . ' Days' : 'None' ?></span>
    </div>
    <div class="info-row">
        <span class="info-label"><i class="bi bi-check-circle me-2 text-success"></i>Total Fee Paid</span>
        <span class="info-value fw-bold text-success">₹<?= number_format($totalPaid) ?></span>
    </div>
    <?php if ($balanceDue > 0): ?>
    <div class="info-row">
        <span class="info-label"><i class="bi bi-exclamation-circle me-2 text-danger"></i>Balance Due</span>
        <a href="/public/student/fees.php" class="info-value fw-bold text-danger text-decoration-none">₹<?= number_format($balanceDue) ?> (બાકી) &rsaquo;</a>
    </div>
    <?php endif; ?>
</div>

</div> <!-- End ds-stagger -->

<?php require_once __DIR__ . '/includes/footer.php'; ?>