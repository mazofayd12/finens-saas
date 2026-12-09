<?php
/**
 * Video Montage Studio (استوديو المونتاج التلقائي)
 * Multi-Tenant SaaS Feature:
 * - Drag & Drop Photos + Videos
 * - Custom PNG Frame Overlay per Tenant
 * - Branded Company Logo Outro
 * - Direct Shortcut from Real Estate Project Reports (Last 7 Days / 30 Days / All)
 * - 100% Client-Side Canvas + MediaRecorder Rendering (Shared Hosting Compatible)
 */

require_once __DIR__ . '/config/app.php';
requireLogin();

require_once __DIR__ . '/includes/social/SocialSecurity.php';

$currentUser = getCurrentUser();
$activeCompanyId = (int)($currentUser['active_company_id'] ?? $currentUser['company_id']);

if (empty($activeCompanyId)) {
    die('الحساب غير مرتبط بأي شركة نشطة.');
}

$db = getDBConnection();
$db->exec("
    CREATE TABLE IF NOT EXISTS montage_outros (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        tenant_id INTEGER NOT NULL,
        name VARCHAR(150) NOT NULL,
        file_path VARCHAR(255) NOT NULL,
        is_default INTEGER DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )
");

// Handle POST Actions (Upload Frame, Delete Frame, Set Default Frame, Upload/Delete Outro Video)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireNotViewOnly();
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        die('خطأ في التحقق من صحة الطلب (CSRF)');
    }

    $action = $_POST['action'] ?? '';
    $redirectQuery = !empty($_POST['redirect_query']) ? ('?' . ltrim($_POST['redirect_query'], '?')) : '';

    if ($action === 'upload_frame') {
        $frameName = trim($_POST['frame_name'] ?? 'فريم مخصص');
        $aspectRatio = in_array($_POST['aspect_ratio'] ?? '', ['9:16', '1:1', '16:9']) ? $_POST['aspect_ratio'] : '9:16';
        $setDefault = !empty($_POST['is_default']) ? 1 : 0;

        if (!isset($_FILES['frame_file']) || $_FILES['frame_file']['error'] !== UPLOAD_ERR_OK) {
            setFlash('error', 'يرجى اختيار ملف صورة الفريم (يفضل PNG بخلفية شفافة).');
            header('Location: video_montage.php' . $redirectQuery);
            exit;
        }

        $origName = $_FILES['frame_file']['name'];
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['png', 'webp'])) {
            setFlash('error', 'صيغة الفريم يجب أن تكون PNG أو WebP للحفاظ على شفافية المنتصف.');
            header('Location: video_montage.php' . $redirectQuery);
            exit;
        }

        $relDir = "uploads/montage_frames/{$activeCompanyId}";
        $absDir = APP_PATH . '/' . $relDir;
        if (!is_dir($absDir)) {
            mkdir($absDir, 0755, true);
        }

        $safeName = 'frame_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (move_uploaded_file($_FILES['frame_file']['tmp_name'], $absDir . '/' . $safeName)) {
            $relPath = $relDir . '/' . $safeName;
            if ($setDefault) {
                $db->prepare("UPDATE montage_frames SET is_default = 0 WHERE tenant_id = :tid")->execute([':tid' => $activeCompanyId]);
            }
            $db->prepare("
                INSERT INTO montage_frames (tenant_id, name, file_path, aspect_ratio, is_default, created_at)
                VALUES (:tid, :name, :fpath, :ar, :def, :now)
            ")->execute([
                ':tid' => $activeCompanyId,
                ':name' => $frameName ?: 'فريم مخصص',
                ':fpath' => $relPath,
                ':ar' => $aspectRatio,
                ':def' => $setDefault,
                ':now' => date('Y-m-d H:i:s')
            ]);
            setFlash('success', 'تم رفع وإضافة الفريم بنجاح!');
        } else {
            setFlash('error', 'فشل حفظ ملف الفريم على السيرفر.');
        }
        header('Location: video_montage.php' . $redirectQuery);
        exit;
    }

    if ($action === 'set_default_frame') {
        $frameId = (int)($_POST['frame_id'] ?? 0);
        $db->prepare("UPDATE montage_frames SET is_default = 0 WHERE tenant_id = :tid")->execute([':tid' => $activeCompanyId]);
        $db->prepare("UPDATE montage_frames SET is_default = 1 WHERE id = :id AND tenant_id = :tid")->execute([':id' => $frameId, ':tid' => $activeCompanyId]);
        setFlash('success', 'تم تعيين الفريم كافتراضي للمونتاج.');
        header('Location: video_montage.php' . $redirectQuery);
        exit;
    }

    if ($action === 'delete_frame') {
        $frameId = (int)($_POST['frame_id'] ?? 0);
        $stmt = $db->prepare("SELECT file_path FROM montage_frames WHERE id = :id AND tenant_id = :tid LIMIT 1");
        $stmt->execute([':id' => $frameId, ':tid' => $activeCompanyId]);
        $row = $stmt->fetch();
        if ($row) {
            $full = APP_PATH . '/' . $row['file_path'];
            if (file_exists($full)) @unlink($full);
            $db->prepare("DELETE FROM montage_frames WHERE id = :id AND tenant_id = :tid")->execute([':id' => $frameId, ':tid' => $activeCompanyId]);
            setFlash('success', 'تم حذف الفريم بنجاح.');
        }
        header('Location: video_montage.php' . $redirectQuery);
        exit;
    }

    if ($action === 'upload_outro') {
        $outroName = trim($_POST['outro_name'] ?? 'خاتمة الشركة');
        $setDefault = !empty($_POST['is_default']) ? 1 : 0;

        if (!isset($_FILES['outro_file']) || $_FILES['outro_file']['error'] !== UPLOAD_ERR_OK) {
            setFlash('error', 'يرجى اختيار ملف فيديو الـ Outro (MP4 / MOV / WebM).');
            header('Location: video_montage.php' . $redirectQuery);
            exit;
        }

        $origName = $_FILES['outro_file']['name'];
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['mp4', 'mov', 'webm', 'm4v'])) {
            setFlash('error', 'صيغة فيديو الـ Outro يجب أن تكون MP4 أو MOV أو WebM.');
            header('Location: video_montage.php' . $redirectQuery);
            exit;
        }

        $relDir = "uploads/montage_outros/{$activeCompanyId}";
        $absDir = APP_PATH . '/' . $relDir;
        if (!is_dir($absDir)) {
            mkdir($absDir, 0755, true);
        }

        $safeName = 'outro_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (move_uploaded_file($_FILES['outro_file']['tmp_name'], $absDir . '/' . $safeName)) {
            $relPath = $relDir . '/' . $safeName;
            if ($setDefault) {
                $db->prepare("UPDATE montage_outros SET is_default = 0 WHERE tenant_id = :tid")->execute([':tid' => $activeCompanyId]);
            }
            $db->prepare("
                INSERT INTO montage_outros (tenant_id, name, file_path, is_default, created_at)
                VALUES (:tid, :name, :fpath, :def, :now)
            ")->execute([
                ':tid' => $activeCompanyId,
                ':name' => $outroName ?: 'خاتمة الشركة',
                ':fpath' => $relPath,
                ':def' => $setDefault,
                ':now' => date('Y-m-d H:i:s')
            ]);
            setFlash('success', 'تم رفع وحفظ فيديو الـ Outro بنجاح وسيُستخدم تلقائياً!');
        } else {
            setFlash('error', 'فشل حفظ ملف فيديو الـ Outro على السيرفر.');
        }
        header('Location: video_montage.php' . $redirectQuery);
        exit;
    }

    if ($action === 'delete_outro') {
        $outroId = (int)($_POST['outro_id'] ?? 0);
        $stmt = $db->prepare("SELECT file_path FROM montage_outros WHERE id = :id AND tenant_id = :tid LIMIT 1");
        $stmt->execute([':id' => $outroId, ':tid' => $activeCompanyId]);
        $row = $stmt->fetch();
        if ($row) {
            $full = APP_PATH . '/' . $row['file_path'];
            if (file_exists($full)) @unlink($full);
            $db->prepare("DELETE FROM montage_outros WHERE id = :id AND tenant_id = :tid")->execute([':id' => $outroId, ':tid' => $activeCompanyId]);
            setFlash('success', 'تم حذف فيديو الـ Outro بنجاح.');
        }
        header('Location: video_montage.php' . $redirectQuery);
        exit;
    }
}

// Fetch tenant's saved frames
$framesStmt = $db->prepare("SELECT * FROM montage_frames WHERE tenant_id = :tid ORDER BY is_default DESC, id DESC");
$framesStmt->execute([':tid' => $activeCompanyId]);
$savedFrames = $framesStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch tenant's saved Outro videos
$outrosStmt = $db->prepare("SELECT * FROM montage_outros WHERE tenant_id = :tid ORDER BY is_default DESC, id DESC");
$outrosStmt->execute([':tid' => $activeCompanyId]);
$savedOutros = $outrosStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch tenant's projects (for the Project Reports Shortcut importer)
$projectsList = [];
if (hasModule('projects')) {
    $pStmt = $db->prepare("SELECT id, name FROM projects WHERE company_id = :cid ORDER BY id DESC");
    $pStmt->execute([':cid' => $activeCompanyId]);
    $projectsList = $pStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Check if launched via Project Shortcut (?project_id=X&days=7)
$preloadedProject = null;
$preloadedMedia = [];
$selectedProjectId = isset($_GET['project_id']) ? (int)$_GET['project_id'] : 0;
$selectedDays = $_GET['days'] ?? '7';

if ($selectedProjectId > 0) {
    $projChk = $db->prepare("SELECT id, name, location FROM projects WHERE id = :pid AND company_id = :cid LIMIT 1");
    $projChk->execute([':pid' => $selectedProjectId, ':cid' => $activeCompanyId]);
    $preloadedProject = $projChk->fetch(PDO::FETCH_ASSOC);

    if ($preloadedProject) {
        $dateClause = "";
        $params = [':pid' => $selectedProjectId, ':cid' => $activeCompanyId];
        if (is_numeric($selectedDays) && (int)$selectedDays > 0) {
            $cutoffDate = date('Y-m-d', strtotime('-' . (int)$selectedDays . ' days'));
            $dateClause = " AND r.report_date >= :cutoff";
            $params[':cutoff'] = $cutoffDate;
        }

        // Fetch reports in range
        $repStmt = $db->prepare("
            SELECT r.id, r.report_date, r.title, r.video_file
            FROM project_daily_reports r
            WHERE r.project_id = :pid AND r.company_id = :cid {$dateClause}
            ORDER BY r.report_date ASC, r.id ASC
        ");
        $repStmt->execute($params);
        $reports = $repStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($reports)) {
            $repIds = array_column($reports, 'id');
            $placeholders = implode(',', array_fill(0, count($repIds), '?'));
            $mStmt = $db->prepare("
                SELECT m.id, m.file_path, m.file_type, m.caption, r.report_date
                FROM project_report_media m
                JOIN project_daily_reports r ON m.report_id = r.id
                WHERE m.report_id IN ($placeholders) AND m.company_id = ?
                ORDER BY r.report_date ASC, m.id ASC
            ");
            $mStmt->execute(array_merge($repIds, [$activeCompanyId]));
            $mediaRows = $mStmt->fetchAll(PDO::FETCH_ASSOC);

            $seenPaths = [];
            foreach ($mediaRows as $mr) {
                if (!empty($mr['file_path']) && file_exists(APP_PATH . '/' . $mr['file_path']) && !isset($seenPaths[$mr['file_path']])) {
                    $seenPaths[$mr['file_path']] = true;
                    $preloadedMedia[] = [
                        'url' => $mr['file_path'],
                        'type' => $mr['file_type'],
                        'name' => basename($mr['file_path']),
                        'label' => $mr['caption'] ?: $mr['report_date']
                    ];
                }
            }

            // Include legacy video_file if not already included
            foreach ($reports as $rep) {
                if (!empty($rep['video_file']) && file_exists(APP_PATH . '/' . $rep['video_file']) && !isset($seenPaths[$rep['video_file']])) {
                    $seenPaths[$rep['video_file']] = true;
                    $preloadedMedia[] = [
                        'url' => $rep['video_file'],
                        'type' => 'video',
                        'name' => basename($rep['video_file']),
                        'label' => $rep['title']
                    ];
                }
            }
        }
    }
}

$companyLogo = (!empty($currentUser['company_logo']) && file_exists(APP_PATH . '/' . $currentUser['company_logo'])) ? $currentUser['company_logo'] : '';
$companyName = $currentUser['company_name'] ?? 'شركتي';
$companyPhone = $currentUser['company_phone'] ?? '';
$companyColor = $currentUser['company_dashboard_color'] ?? '#0f2942';

$pageTitle = 'استوديو المونتاج التلقائي للفيديو';
include_once __DIR__ . '/includes/header.php';
?>

<!-- Studio Top Header -->
<div class="mb-6 bg-white p-4 sm:p-5 rounded-3xl border border-slate-200/80 shadow-xs flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
    <div class="flex items-center space-x-3.5 space-x-reverse">
        <div class="w-12 h-12 rounded-2xl bg-gradient-to-tr from-indigo-600 via-purple-600 to-rose-500 text-white flex items-center justify-center text-xl shadow-md shadow-indigo-600/20 shrink-0">
            <i class="fa-solid fa-clapperboard"></i>
        </div>
        <div>
            <div class="flex items-center gap-2">
                <h1 class="text-lg sm:text-xl font-black text-slate-900">استوديو المونتاج التلقائي (Video Montage)</h1>
                <span class="bg-indigo-100 text-indigo-700 text-[10px] font-black px-2.5 py-0.5 rounded-full border border-indigo-200">تلقائي بالفريم والشعار</span>
            </div>
            <p class="text-xs text-slate-500 font-medium">
                ادمج صور وفيديوهات الموقع تلقائياً مع الفريم الرسمي لشركتك وخاتمة Outro بشعار الشركة في ثوانٍ
            </p>
        </div>
    </div>

    <?php if (hasModule('social_media')): ?>
        <a href="social_post_create.php" class="inline-flex items-center gap-1.5 bg-purple-50 hover:bg-purple-100 text-purple-700 font-bold px-3.5 py-2.5 rounded-xl text-xs transition shrink-0">
            <i class="fa-solid fa-share-nodes"></i>
            <span>مركز السوشيال ميديا</span>
        </a>
    <?php endif; ?>
</div>

<?php if ($preloadedProject): ?>
    <!-- Preloaded Project Reports Banner -->
    <div class="mb-6 p-4 rounded-2xl border <?= !empty($preloadedMedia) ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : 'bg-amber-50 border-amber-200 text-amber-900' ?> flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
        <div class="flex items-center gap-3">
            <i class="fa-solid <?= !empty($preloadedMedia) ? 'fa-circle-check text-emerald-600' : 'fa-triangle-exclamation text-amber-600' ?> text-xl shrink-0"></i>
            <div>
                <strong class="font-black block">
                    مشروع: <?= htmlspecialchars($preloadedProject['name']) ?> (<?= $selectedDays === 'all' ? 'كل التقارير' : "تقارير آخر {$selectedDays} أيام" ?>)
                </strong>
                <span>
                    <?php if (!empty($preloadedMedia)): ?>
                        تم استيراد <strong><?= count($preloadedMedia) ?></strong> ملف (صور وفيديوهات) تلقائياً إلى شريط المونتاج! اضغط "بدء المونتاج" لإخراج الفيديو.
                    <?php else: ?>
                        لم يتم العثور على صور أو فيديوهات في تقارير هذه الفترة. يمكنك تغيير المدة أو رفع ملفات يدوياً بالأسفل.
                    <?php endif; ?>
                </span>
            </div>
        </div>
        <a href="project_view.php?id=<?= $selectedProjectId ?>&tab=tab-reports" class="bg-white border border-slate-200 hover:bg-slate-50 text-slate-700 font-bold px-3 py-1.5 rounded-xl shrink-0">
            العودة للمشروع
        </a>
    </div>
<?php endif; ?>

<!-- Main 2-Column Studio Grid -->
<div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">

    <!-- RIGHT COLUMN: Controls, Media Timeline, Frame Overlay, Outro (lg:col-span-7) -->
    <div class="lg:col-span-7 space-y-5">

        <!-- 1. Quick Import from Real Estate Project Reports -->
        <?php if (!empty($projectsList)): ?>
            <div class="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-3">
                <div class="flex items-center justify-between">
                    <h3 class="text-xs font-black text-slate-900 flex items-center gap-1.5">
                        <i class="fa-solid fa-helmet-safety text-amber-600"></i>
                        <span>استيراد سريع من تقارير المشاريع العقارية:</span>
                    </h3>
                </div>
                <form method="GET" action="video_montage.php" class="grid grid-cols-1 sm:grid-cols-12 gap-2.5">
                    <div class="sm:col-span-6">
                        <select name="project_id" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs font-bold focus:ring-2 focus:ring-indigo-500 focus:outline-none">
                            <option value="">-- اختر المشروع العقاري --</option>
                            <?php foreach ($projectsList as $proj): ?>
                                <option value="<?= $proj['id'] ?>" <?= $selectedProjectId === (int)$proj['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($proj['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="sm:col-span-3">
                        <select name="days" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs font-bold focus:ring-2 focus:ring-indigo-500 focus:outline-none">
                            <option value="7" <?= $selectedDays == '7' ? 'selected' : '' ?>>آخر 7 أيام</option>
                            <option value="14" <?= $selectedDays == '14' ? 'selected' : '' ?>>آخر 14 يوم</option>
                            <option value="30" <?= $selectedDays == '30' ? 'selected' : '' ?>>آخر 30 يوم</option>
                            <option value="all" <?= $selectedDays == 'all' ? 'selected' : '' ?>>كل التقارير</option>
                        </select>
                    </div>
                    <div class="sm:col-span-3">
                        <button type="submit" class="w-full bg-amber-600 hover:bg-amber-700 text-white font-bold py-2 px-3 rounded-xl text-xs transition flex items-center justify-center gap-1">
                            <i class="fa-solid fa-download"></i>
                            <span>جلب الوسائط</span>
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <!-- 2. Media Dropzone & Timeline -->
        <div class="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-xs sm:text-sm font-black text-slate-900 flex items-center gap-2">
                    <span class="w-6 h-6 rounded-lg bg-indigo-100 text-indigo-700 inline-flex items-center justify-center text-xs font-black">1</span>
                    <span>الصور والفيديوهات (ترتيب العرض وتخصيص كل لقطة)</span>
                </h3>
                <div class="flex items-center gap-2">
                    <span id="montage_total_duration_badge" class="text-[11px] font-bold bg-slate-100 text-slate-700 px-2.5 py-0.5 rounded-full border border-slate-200">
                        المدة: 0 ث
                    </span>
                    <span id="montage_clips_count" class="text-[11px] font-bold bg-indigo-50 text-indigo-700 px-2.5 py-0.5 rounded-full border border-indigo-200">
                        0 لقطات
                    </span>
                    <button type="button" onclick="clearAllClips()" class="text-[11px] font-bold text-rose-600 hover:bg-rose-50 px-2 py-0.5 rounded-lg transition" title="حذف كل اللقطات">
                        مسح الكل
                    </button>
                </div>
            </div>

            <!-- Drag & Drop Upload Box -->
            <div id="montage_dropzone"
                 onclick="document.getElementById('montage_file_input').click()"
                 ondragover="event.preventDefault(); this.classList.add('border-indigo-600','bg-indigo-50/70')"
                 ondragleave="this.classList.remove('border-indigo-600','bg-indigo-50/70')"
                 ondrop="handleMontageDrop(event)"
                 class="border-2 border-dashed border-indigo-300 hover:border-indigo-500 rounded-2xl p-5 text-center cursor-pointer transition bg-indigo-50/20">
                <input type="file" id="montage_file_input" multiple accept="image/*,video/*" onchange="handleMontageFiles(this.files)" class="hidden">
                <div class="pointer-events-none space-y-1">
                    <i class="fa-solid fa-photo-film text-indigo-500 text-2xl"></i>
                    <p class="text-xs font-black text-slate-800">اسحب وأفلت الصور والفيديوهات معاً هنا أو اضغط للاختيار</p>
                    <p class="text-[10px] text-slate-500">يمكنك إضافة نص توضيحي على كل لقطة، تعديل مدة كل صورة، أو قص الفيديو (Trim)</p>
                </div>
            </div>

            <!-- Timeline Clips List -->
            <div id="montage_timeline_list" class="space-y-2.5 max-h-[430px] overflow-y-auto pr-0.5">
                <!-- Populated by JS -->
            </div>
        </div>

        <!-- 3. Frame Overlay Manager -->
        <div class="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-4">
            <div class="flex items-center justify-between">
                <h3 class="text-xs sm:text-sm font-black text-slate-900 flex items-center gap-2">
                    <span class="w-6 h-6 rounded-lg bg-purple-100 text-purple-700 inline-flex items-center justify-center text-xs font-black">2</span>
                    <span>الفريم الرسمي (Frame Overlay PNG)</span>
                </h3>
                <button type="button" onclick="openModal('upload-frame-modal')" class="text-xs font-bold bg-purple-600 hover:bg-purple-700 text-white px-3 py-1.5 rounded-xl transition flex items-center gap-1">
                    <i class="fa-solid fa-plus"></i>
                    <span>رفع فريم جديد</span>
                </button>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3" id="frames_selector_grid">
                <!-- Option: No Frame -->
                <label class="cursor-pointer rounded-2xl border-2 p-2.5 flex flex-col items-center justify-center text-center gap-1.5 transition hover:bg-slate-50 border-slate-200" id="frame_card_none">
                    <input type="radio" name="selected_frame" value="" onchange="selectMontageFrame('')" class="hidden">
                    <div class="w-12 h-20 rounded-xl bg-slate-100 border border-dashed border-slate-300 flex items-center justify-center text-slate-400">
                        <i class="fa-solid fa-ban"></i>
                    </div>
                    <span class="text-[11px] font-bold text-slate-600">بدون فريم</span>
                </label>

                <?php foreach ($savedFrames as $idx => $fr): ?>
                    <div class="relative group rounded-2xl border-2 p-2 flex flex-col items-center justify-between text-center gap-1 transition <?= ($fr['is_default'] || $idx === 0) ? 'border-purple-600 bg-purple-50/50' : 'border-slate-200 bg-white' ?>" id="frame_card_<?= $fr['id'] ?>">
                        <label class="cursor-pointer w-full flex flex-col items-center gap-1.5">
                            <input type="radio" name="selected_frame" value="<?= htmlspecialchars($fr['file_path']) ?>" <?= ($fr['is_default'] || $idx === 0) ? 'checked' : '' ?> onchange="selectMontageFrame('<?= htmlspecialchars($fr['file_path']) ?>', '<?= $fr['id'] ?>')" class="hidden">
                            <div class="w-14 h-24 rounded-xl bg-slate-900/5 border border-slate-200 overflow-hidden flex items-center justify-center">
                                <img src="<?= htmlspecialchars($fr['file_path']) ?>" alt="Frame" class="w-full h-full object-contain">
                            </div>
                            <span class="text-[11px] font-bold text-slate-800 truncate w-full"><?= htmlspecialchars($fr['name']) ?></span>
                        </label>
                        <!-- Delete Frame button -->
                        <form method="POST" onsubmit="return confirm('حذف هذا الفريم نهائياً؟')" class="absolute top-1.5 left-1.5 opacity-0 group-hover:opacity-100 transition">
                            <?= getCSRFInput() ?>
                            <input type="hidden" name="action" value="delete_frame">
                            <input type="hidden" name="frame_id" value="<?= $fr['id'] ?>">
                            <input type="hidden" name="redirect_query" value="<?= htmlspecialchars($_SERVER['QUERY_STRING'] ?? '') ?>">
                            <button type="submit" class="w-5 h-5 rounded-full bg-rose-600 text-white text-[10px] flex items-center justify-center shadow-xs" title="حذف الفريم">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if (empty($savedFrames)): ?>
                <p class="text-[11px] text-amber-700 bg-amber-50 p-2.5 rounded-xl border border-amber-200">
                    <i class="fa-solid fa-lightbulb ml-1"></i>
                    لم تقم برفع أي فريم PNG بعد. اضغط على <strong>"رفع فريم جديد"</strong> لرفع الفريم المفرغ الخاص بشركتك وسيتم حفظه تلقائياً للاستخدام الدائم.
                </p>
            <?php endif; ?>
        </div>

        <!-- 4. Pro Montage, Intro, Outro & Export Settings -->
        <div class="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-4">
            <h3 class="text-xs sm:text-sm font-black text-slate-900 flex items-center gap-2">
                <span class="w-6 h-6 rounded-lg bg-emerald-100 text-emerald-700 inline-flex items-center justify-center text-xs font-black">3</span>
                <span>إعدادات المونتاج الاحترافية والمقدمة والخاتمة (MP4 Full HD)</span>
            </h3>

            <!-- Quality, Aspect Ratio, Fit Mode & Transitions -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">دقة وجودة التصدير (MP4)</label>
                    <select id="export_quality_select" onchange="updateCanvasDimensions()" class="w-full bg-indigo-50/60 border border-indigo-300 text-indigo-950 rounded-xl px-3 py-2 font-black">
                        <option value="1080p" selected>فائقة Full HD 1080p (10 Mbps - بدون بكسلة)</option>
                        <option value="720p">عالية HD 720p (6 Mbps - ملف أخف)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">مقاس الفيديو (Aspect Ratio)</label>
                    <select id="montage_aspect_select" onchange="updateCanvasDimensions()" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 font-bold">
                        <option value="9:16" selected>عمودي 9:16 (Reels / TikTok / Stories)</option>
                        <option value="1:1">مربع 1:1 (Instagram / Facebook)</option>
                        <option value="16:9">أفقي 16:9 (YouTube / عرضي)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">طريقة عرض الصور والفيديو داخل الإطار</label>
                    <select id="fit_mode_select" onchange="drawPreviewFrame()" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 font-bold">
                        <option value="blur_fit" selected>احتواء كامل + خلفية ضبابية سينمائية (موصى به)</option>
                        <option value="cover">تغطية كاملة للشاشة (Cover / قص الزوائد)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">الانتقالات بين اللقطات (Transitions)</label>
                    <select id="transition_select" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 font-bold">
                        <option value="zoom_fade" selected>تكبير سينمائي + تلاشي متداخل (Pro)</option>
                        <option value="fade">تلاشي ناعم متداخل (Crossfade)</option>
                        <option value="slide">سحب انسيابي جانبي (Slide)</option>
                        <option value="flash">وميض أبيض سينمائي (Flash)</option>
                        <option value="none">ثابت (بدون انتقال)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">فلتر الألوان والإضاءة</label>
                    <select id="color_filter_select" onchange="drawPreviewFrame()" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 font-bold">
                        <option value="none" selected>طبيعي (الأصل)</option>
                        <option value="crisp">سينمائي واضح (Crisp Contrast)</option>
                        <option value="warm">دافئ عقاري (Warm Golden)</option>
                        <option value="vivid">ألوان زاهية مشرقة (Vivid)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">المدة الافتراضية لكل صورة</label>
                    <select id="photo_duration_select" onchange="updateTotalDurationBadge()" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 font-bold">
                        <option value="2">2 ثانية لكل صورة</option>
                        <option value="3" selected>3 ثوانٍ لكل صورة</option>
                        <option value="4">4 ثوانٍ لكل صورة</option>
                        <option value="5">5 ثوانٍ لكل صورة</option>
                    </select>
                </div>
                <div class="sm:col-span-2">
                    <label class="block text-[11px] font-bold text-slate-600 mb-1">سرعة الفيديوهات المرفقة (Slow Motion / Normal / Fast)</label>
                    <select id="global_video_speed_select" onchange="updateTotalDurationBadge()" class="w-full bg-rose-50/50 border border-rose-200 text-rose-950 rounded-xl px-3 py-2 font-bold">
                        <option value="clip" selected>حسب سرعة كل فيديو في الشريط (الافتراضي: عادي 1x — السرعة الأصلية)</option>
                        <option value="0.5">Slow Motion بطيء جداً (0.5x)</option>
                        <option value="0.75">Slow Motion بطيء خفيف (0.75x)</option>
                        <option value="1">عادي — السرعة الأصلية بالضبط (1x Normal)</option>
                        <option value="1.5">سريع (1.5x Fast)</option>
                        <option value="2">سريع جداً (2x Fast)</option>
                    </select>
                </div>
            </div>

            <!-- Intro & Watermark Toggles -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-slate-100">
                <div class="p-3 bg-slate-50 rounded-2xl border border-slate-200 space-y-2">
                    <label for="enable_intro_chk" class="text-xs font-bold text-slate-800 cursor-pointer flex items-center gap-2">
                        <input type="checkbox" id="enable_intro_chk" onchange="updateTotalDurationBadge(); drawPreviewFrame();" class="rounded text-indigo-600 w-4 h-4">
                        <span>مقدمة افتتاحية بالشعار (Intro اختياري)</span>
                    </label>
                    <input type="text" id="intro_title_input" value="<?= htmlspecialchars($preloadedProject['name'] ?? 'تقرير الإنجاز الميداني') ?>" placeholder="عنوان المقدمة..." oninput="drawPreviewFrame()" class="w-full bg-white border border-slate-300 rounded-xl px-3 py-1.5 text-xs font-bold">
                </div>
                <div class="p-3 bg-slate-50 rounded-2xl border border-slate-200 flex flex-col justify-between gap-2">
                    <label for="enable_watermark_chk" class="text-xs font-bold text-slate-800 cursor-pointer flex items-center gap-2">
                        <input type="checkbox" id="enable_watermark_chk" checked onchange="drawPreviewFrame()" class="rounded text-indigo-600 w-4 h-4">
                        <span>علامة مائية بشعار الشركة في الزاوية</span>
                    </label>
                    <span class="text-[10px] text-slate-500">يظهر شعار الشركة على اللقطات بدون التأثير على فيديو الـ Outro</span>
                </div>
            </div>

            <!-- Custom Video Outro Manager (Uploaded Video as Outro) -->
            <div class="p-4 bg-emerald-50/60 rounded-2xl border border-emerald-200 space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h4 class="text-xs font-black text-emerald-950 flex items-center gap-1.5">
                            <i class="fa-solid fa-clapperboard text-emerald-600"></i>
                            <span>فيديو الخاتمة (Outro فيديو مرفق في نهاية المونتاج)</span>
                        </h4>
                        <p class="text-[10px] text-emerald-800/80 mt-0.5">ارفق فيديو الخاتمة الجاهز لشركتك ليتم دمجه تلقائياً في نهاية كل فيديو مونتاج</p>
                    </div>
                    <button type="button" onclick="openModal('upload-outro-modal')" class="text-[11px] font-bold bg-emerald-600 hover:bg-emerald-700 text-white px-3 py-1.5 rounded-xl transition flex items-center gap-1 shadow-xs">
                        <i class="fa-solid fa-cloud-arrow-up"></i>
                        <span>رفع وحفظ Outro دائم</span>
                    </button>
                </div>

                <!-- Saved Outro Videos Grid -->
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5" id="outros_selector_grid">
                    <!-- No Outro -->
                    <label class="cursor-pointer rounded-2xl border-2 p-2 flex flex-col items-center justify-center text-center gap-1 transition bg-white <?= empty($savedOutros) ? 'border-emerald-600 bg-emerald-50' : 'border-slate-200' ?>" id="outro_card_none">
                        <input type="radio" name="selected_outro" value="none" <?= empty($savedOutros) ? 'checked' : '' ?> onchange="selectMontageOutro('none', '', '')" class="hidden">
                        <div class="w-10 h-14 rounded-xl bg-slate-100 border border-dashed border-slate-300 flex items-center justify-center text-slate-400">
                            <i class="fa-solid fa-ban"></i>
                        </div>
                        <span class="text-[11px] font-bold text-slate-600">بدون Outro</span>
                    </label>

                    <!-- Saved Outro Videos -->
                    <?php foreach ($savedOutros as $oidx => $ou): ?>
                        <?php $isDefOutro = ($ou['is_default'] || $oidx === 0); ?>
                        <div class="relative group rounded-2xl border-2 p-2 flex flex-col items-center justify-between text-center gap-1 transition <?= $isDefOutro ? 'border-emerald-600 bg-white shadow-xs' : 'border-slate-200 bg-white' ?>" id="outro_card_<?= $ou['id'] ?>">
                            <label class="cursor-pointer w-full flex flex-col items-center gap-1">
                                <input type="radio" name="selected_outro" value="<?= htmlspecialchars($ou['file_path']) ?>" <?= $isDefOutro ? 'checked' : '' ?> onchange="selectMontageOutro('video', '<?= htmlspecialchars($ou['file_path']) ?>', '<?= $ou['id'] ?>')" class="hidden">
                                <div class="w-12 h-14 rounded-xl bg-emerald-950 text-emerald-300 flex items-center justify-center text-lg overflow-hidden relative">
                                    <i class="fa-solid fa-film"></i>
                                    <span class="absolute bottom-0.5 right-0.5 bg-emerald-600 text-white text-[8px] px-1 rounded">MP4</span>
                                </div>
                                <span class="text-[11px] font-bold text-slate-800 truncate w-full"><?= htmlspecialchars($ou['name']) ?></span>
                            </label>
                            <form method="POST" onsubmit="return confirm('حذف فيديو الـ Outro هذا نهائياً؟')" class="absolute top-1 left-1 opacity-0 group-hover:opacity-100 transition">
                                <?= getCSRFInput() ?>
                                <input type="hidden" name="action" value="delete_outro">
                                <input type="hidden" name="outro_id" value="<?= $ou['id'] ?>">
                                <input type="hidden" name="redirect_query" value="<?= htmlspecialchars($_SERVER['QUERY_STRING'] ?? '') ?>">
                                <button type="submit" class="w-5 h-5 rounded-full bg-rose-600 text-white text-[10px] flex items-center justify-center shadow-xs" title="حذف">
                                    <i class="fa-solid fa-xmark"></i>
                                </button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Quick one-off local Outro video picker -->
                <div class="pt-2 border-t border-emerald-200/70 space-y-2">
                    <label class="block text-[11px] font-bold text-emerald-900">
                        <i class="fa-solid fa-video ml-1"></i> أو أرفق فيديو Outro مباشرة من جهازك لهذه المرة:
                    </label>
                    <div class="flex flex-wrap items-center gap-2">
                        <input type="file" id="quick_outro_video_input" accept="video/*" onchange="handleQuickOutroFile(this)" class="flex-1 min-w-[200px] text-xs text-slate-600 file:ml-2 file:py-1.5 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-emerald-600 file:text-white hover:file:bg-emerald-700 border border-emerald-200 rounded-xl p-1 bg-white">
                        <button type="button" id="btn_clear_quick_outro" onclick="clearQuickOutroFile()" class="hidden text-[11px] font-bold text-rose-600 bg-rose-50 px-2.5 py-1.5 rounded-xl border border-rose-200">
                            إزالة المرفق
                        </button>
                    </div>
                    <p id="quick_outro_status" class="hidden text-[10px] font-bold text-emerald-700"></p>
                    <label class="flex items-center gap-1.5 text-[11px] font-bold text-slate-700 cursor-pointer pt-1">
                        <input type="checkbox" id="apply_frame_to_outro_chk" class="rounded text-emerald-600 w-3.5 h-3.5">
                        <span>تطبيق الفريم PNG فوق فيديو الـ Outro أيضاً (اتركه غير محدد إذا كان الـ Outro مصمماً بالكامل)</span>
                    </label>
                </div>
            </div>

            <!-- Optional Background Audio & Original Video Audio -->
            <div class="pt-2 border-t border-slate-100 space-y-2.5">
                <label class="block text-[11px] font-bold text-slate-600">
                    <i class="fa-solid fa-music text-indigo-500 ml-1"></i> موسيقى أو صوت خلفي للفيديو (MP3 / WAV / M4A - اختياري):
                </label>
                <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 items-center">
                    <div class="sm:col-span-6">
                        <input type="file" id="bg_audio_input" accept="audio/*" class="w-full text-xs text-slate-600 file:ml-2 file:py-1.5 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-indigo-50 file:text-indigo-700 hover:file:bg-indigo-100 border border-slate-200 rounded-xl p-1.5 bg-slate-50">
                    </div>
                    <div class="sm:col-span-3 flex items-center gap-2">
                        <span class="text-[11px] font-bold text-slate-600 shrink-0">الصوت:</span>
                        <input type="range" id="audio_volume_range" min="10" max="100" value="80" class="w-full accent-indigo-600">
                    </div>
                    <div class="sm:col-span-3">
                        <label class="flex items-center gap-1.5 text-[11px] font-bold text-slate-700 cursor-pointer">
                            <input type="checkbox" id="audio_fadeout_chk" checked class="rounded text-indigo-600 w-3.5 h-3.5">
                            <span>تلاشي في النهاية</span>
                        </label>
                    </div>
                </div>
                <div class="flex flex-wrap gap-4 pt-1">
                    <label class="flex items-center gap-1.5 text-[11px] font-bold text-slate-700 cursor-pointer">
                        <input type="checkbox" id="preserve_outro_audio_chk" checked class="rounded text-emerald-600 w-3.5 h-3.5">
                        <span>الاحتفاظ بصوت فيديو الـ Outro الأصلي</span>
                    </label>
                    <label class="flex items-center gap-1.5 text-[11px] font-bold text-slate-700 cursor-pointer">
                        <input type="checkbox" id="preserve_clip_audio_chk" checked class="rounded text-indigo-600 w-3.5 h-3.5">
                        <span>دمج الصوت الأصلي للفيديوهات (عند السرعة العادية 1x)</span>
                    </label>
                </div>
            </div>
        </div>

    </div>

    <!-- LEFT COLUMN: Live Canvas Studio & Output Video (lg:col-span-5) -->
    <div class="lg:col-span-5 sticky top-6 space-y-4">
        <div class="bg-white rounded-3xl border border-slate-200/80 shadow-xs p-5 space-y-4">
            <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                <h3 class="font-black text-slate-900 text-sm flex items-center gap-2">
                    <i class="fa-solid fa-display text-indigo-600"></i>
                    <span>معاينة وإخراج الفيديو النهائي</span>
                </h3>
                <span id="render_status_badge" class="text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-indigo-50 text-indigo-700 border border-indigo-200">
                    جاهز • MP4 1080p
                </span>
            </div>

            <!-- Canvas Live Preview Area -->
            <div class="bg-slate-950 rounded-2xl p-3 flex items-center justify-center overflow-hidden relative">
                <canvas id="montage_canvas" width="1080" height="1920" class="max-h-[440px] w-auto rounded-xl shadow-2xl bg-black"></canvas>
            </div>

            <!-- Render Progress Bar -->
            <div id="montage_render_progress_wrap" class="hidden space-y-1.5 p-3 bg-indigo-50 rounded-2xl border border-indigo-200">
                <div class="flex items-center justify-between text-xs font-bold text-indigo-900">
                    <span id="montage_render_label"><i class="fa-solid fa-spinner fa-spin ml-1"></i> جاري المونتاج...</span>
                    <span id="montage_render_pct" class="font-mono">0%</span>
                </div>
                <div class="w-full bg-indigo-200 h-2.5 rounded-full overflow-hidden">
                    <div id="montage_render_bar" class="h-full bg-indigo-600 rounded-full transition-all duration-150" style="width: 0%"></div>
                </div>
            </div>

            <!-- Render Error Box -->
            <div id="montage_error_box" class="hidden p-3 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-bold flex items-start gap-2">
                <i class="fa-solid fa-triangle-exclamation text-rose-600 mt-0.5 shrink-0"></i>
                <span id="montage_error_text"></span>
            </div>

            <!-- Preview & Export CTAs -->
            <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5">
                <button type="button" id="btn_preview_montage" onclick="toggleLivePreview()" class="sm:col-span-4 bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold py-3.5 px-3 rounded-2xl transition text-xs flex items-center justify-center gap-1.5 border border-slate-200">
                    <i class="fa-solid fa-play"></i>
                    <span>معاينة سريعة</span>
                </button>
                <button type="button" id="btn_start_montage" onclick="startMontageRender()" class="sm:col-span-8 bg-gradient-to-r from-indigo-600 via-purple-600 to-rose-500 hover:opacity-95 text-white font-black py-3.5 px-5 rounded-2xl shadow-lg shadow-indigo-600/25 transition text-xs sm:text-sm flex items-center justify-center gap-2">
                    <i class="fa-solid fa-wand-magic-sparkles"></i>
                    <span>إخراج الفيديو بجودة عالية (MP4)</span>
                </button>
            </div>

            <!-- Output Video Result Box (Shown after render) -->
            <div id="montage_output_box" class="hidden space-y-3 pt-3 border-t border-slate-100">
                <div class="flex items-center justify-between text-xs font-black text-emerald-700">
                    <span><i class="fa-solid fa-circle-check ml-1"></i> تم إخراج الفيديو بنجاح!</span>
                    <div class="flex items-center gap-1.5">
                        <span id="output_video_format" class="font-mono text-[10px] bg-indigo-50 text-indigo-700 px-2 py-0.5 rounded-lg border border-indigo-200">MP4</span>
                        <span id="output_video_size" class="font-mono text-[11px] bg-emerald-50 px-2 py-0.5 rounded-lg"></span>
                    </div>
                </div>

                <video id="montage_output_video" controls playsinline class="w-full max-h-[380px] rounded-2xl bg-black border border-slate-200"></video>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                    <a id="btn_download_montage" href="#" download="montage_video.mp4" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold py-2.5 px-4 rounded-xl text-xs text-center transition flex items-center justify-center gap-1.5 shadow-sm">
                        <i class="fa-solid fa-download"></i>
                        <span>تحميل الفيديو (MP4)</span>
                    </a>
                    <?php if (hasModule('social_media')): ?>
                        <button type="button" onclick="sendMontageToSocial()" id="btn_send_to_social" class="bg-purple-600 hover:bg-purple-700 text-white font-bold py-2.5 px-4 rounded-xl text-xs transition flex items-center justify-center gap-1.5 shadow-sm">
                            <i class="fa-solid fa-share-nodes"></i>
                            <span>نشر في السوشيال ميديا</span>
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

</div>

<!-- Modal: Upload New PNG Frame -->
<div id="upload-frame-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
    <div class="modal-backdrop fixed inset-0" onclick="closeModal('upload-frame-modal')"></div>
    <div class="relative bg-white rounded-3xl shadow-2xl max-w-md w-full p-6 modal-animate-enter z-10 border border-slate-100">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
            <h3 class="font-black text-slate-900 text-base">رفع فريم جديد للمونتاج (PNG)</h3>
            <button type="button" onclick="closeModal('upload-frame-modal')" class="text-slate-400 hover:text-slate-600 text-lg">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <form method="POST" action="video_montage.php" enctype="multipart/form-data" class="space-y-4">
            <?= getCSRFInput() ?>
            <input type="hidden" name="action" value="upload_frame">
            <input type="hidden" name="redirect_query" value="<?= htmlspecialchars($_SERVER['QUERY_STRING'] ?? '') ?>">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">اسم الفريم</label>
                <input type="text" name="frame_name" required placeholder="مثال: فريم التقارير العمودي" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 text-xs font-bold">
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">ملف الفريم (PNG بخلفية شفافة في المنتصف)</label>
                <input type="file" name="frame_file" accept=".png,.webp" required class="w-full text-xs text-slate-600 file:ml-2 file:py-2 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-purple-50 file:text-purple-700 border border-slate-300 rounded-xl p-2 bg-slate-50">
            </div>

            <div>
                <label class="flex items-center gap-2 text-xs font-bold text-slate-700 cursor-pointer">
                    <input type="checkbox" name="is_default" value="1" checked class="rounded text-purple-600 w-4 h-4">
                    <span>تعيين كفريم افتراضي تلقائي</span>
                </label>
            </div>

            <button type="submit" class="w-full bg-purple-600 hover:bg-purple-700 text-white font-bold py-2.5 px-4 rounded-xl text-xs shadow-md transition">
                حفظ ورفع الفريم
            </button>
        </form>
    </div>
</div>

<!-- Modal: Upload Custom Video Outro -->
<div id="upload-outro-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
    <div class="modal-backdrop fixed inset-0" onclick="closeModal('upload-outro-modal')"></div>
    <div class="relative bg-white rounded-3xl shadow-2xl max-w-md w-full p-6 modal-animate-enter z-10 border border-slate-100">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
            <h3 class="font-black text-slate-900 text-base">رفع وحفظ فيديو Outro للشركة</h3>
            <button type="button" onclick="closeModal('upload-outro-modal')" class="text-slate-400 hover:text-slate-600 text-lg">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <form method="POST" action="video_montage.php" enctype="multipart/form-data" class="space-y-4">
            <?= getCSRFInput() ?>
            <input type="hidden" name="action" value="upload_outro">
            <input type="hidden" name="redirect_query" value="<?= htmlspecialchars($_SERVER['QUERY_STRING'] ?? '') ?>">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">اسم الـ Outro</label>
                <input type="text" name="outro_name" required placeholder="مثال: خاتمة شعار الشركة الرسمية" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3.5 py-2.5 text-xs font-bold">
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">ملف فيديو الـ Outro (MP4 / MOV / WebM)</label>
                <input type="file" name="outro_file" accept=".mp4,.mov,.webm,.m4v,video/*" required class="w-full text-xs text-slate-600 file:ml-2 file:py-2 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-emerald-50 file:text-emerald-700 border border-slate-300 rounded-xl p-2 bg-slate-50">
            </div>

            <div>
                <label class="flex items-center gap-2 text-xs font-bold text-slate-700 cursor-pointer">
                    <input type="checkbox" name="is_default" value="1" checked class="rounded text-emerald-600 w-4 h-4">
                    <span>تعيين كـ Outro افتراضي تلقائي لكل المونتاجات</span>
                </label>
            </div>

            <button type="submit" class="w-full bg-emerald-600 hover:bg-emerald-700 text-white font-bold py-2.5 px-4 rounded-xl text-xs shadow-md transition">
                حفظ ورفع فيديو الـ Outro
            </button>
        </form>
    </div>
</div>

<script src="assets/js/mp4-muxer.min.js"></script>
<script>
const csrfToken = "<?= generateCSRFToken() ?>";
const companyLogoUrl = "<?= htmlspecialchars($companyLogo) ?>";
const companyBrandName = "<?= htmlspecialchars($companyName) ?>";
const companyBrandColor = "<?= htmlspecialchars($companyColor) ?>";
const preloadedProjectMedia = <?= json_encode($preloadedMedia, JSON_UNESCAPED_UNICODE) ?>;

let montageClips = []; // { id, type: 'image'|'video', name, url, file, caption, duration, fitMode, trimStart, trimEnd, nativeDuration, speed }
let selectedFrameUrl = "<?= !empty($savedFrames) ? htmlspecialchars($savedFrames[0]['file_path']) : '' ?>";
let selectedFrameImg = null;
let selectedOutroMode = "<?= !empty($savedOutros) ? 'video' : 'none' ?>";
let selectedOutroUrl = "<?= !empty($savedOutros) ? htmlspecialchars($savedOutros[0]['file_path']) : '' ?>";
let quickOutroObjectUrl = '';
let quickOutroName = '';
let selectedOutroDuration = null;
let logoImgObj = null;
let renderedVideoBlob = null;
let renderedVideoUrl = null;
let isRenderingMontage = false;
let isPreviewPlaying = false;
let previewCancelToken = { cancelled: false };

function escapeHtml(str) {
    return String(str || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function applySafeCrossOrigin(el, url) {
    if (!url) return;
    if (/^blob:|^data:/i.test(url)) return;
    try {
        const resolved = new URL(url, window.location.href);
        if (resolved.origin !== window.location.origin) {
            el.crossOrigin = 'anonymous';
        }
    } catch (_) {}
}

function isImageDrawable(img) {
    return !!(img && img.complete && img.naturalWidth > 0 && img.naturalHeight > 0);
}

function applyHighQuality(ctx) {
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
}

function drawRoundedRectPath(ctx, x, y, width, height, radius) {
    const r = Math.min(radius, width / 2, height / 2);
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.lineTo(x + width - r, y);
    ctx.quadraticCurveTo(x + width, y, x + width, y + r);
    ctx.lineTo(x + width, y + height - r);
    ctx.quadraticCurveTo(x + width, y + height, x + width - r, y + height);
    ctx.lineTo(x + r, y + height);
    ctx.quadraticCurveTo(x, y + height, x, y + height - r);
    ctx.lineTo(x, y + r);
    ctx.quadraticCurveTo(x, y, x + r, y);
    ctx.closePath();
}

function getEffectiveOutro() {
    if (quickOutroObjectUrl) {
        return { enabled: true, url: quickOutroObjectUrl, name: quickOutroName || 'فيديو Outro مرفق' };
    }
    if (selectedOutroMode === 'video' && selectedOutroUrl) {
        return { enabled: true, url: selectedOutroUrl, name: 'فيديو Outro المحفوظ' };
    }
    return { enabled: false, url: '', name: '' };
}

function probeOutroDuration(url) {
    selectedOutroDuration = null;
    if (!url) { updateTotalDurationBadge(); return; }
    const v = document.createElement('video');
    applySafeCrossOrigin(v, url);
    v.preload = 'metadata';
    v.onloadedmetadata = () => {
        if (v.duration && isFinite(v.duration) && v.duration > 0) {
            selectedOutroDuration = Math.round(v.duration * 10) / 10;
            const stEl = document.getElementById('quick_outro_status');
            if (quickOutroObjectUrl && stEl && !stEl.classList.contains('hidden')) {
                stEl.innerText = `جاهز: ${quickOutroName} (${selectedOutroDuration} ثانية)`;
            }
            updateTotalDurationBadge();
        }
        v.removeAttribute('src');
        v.load();
    };
    v.src = url;
}

function selectMontageOutro(mode, url, outroId) {
    selectedOutroMode = mode;
    selectedOutroUrl = url || '';
    document.querySelectorAll('#outros_selector_grid > div, #outro_card_none').forEach(el => {
        el.classList.remove('border-emerald-600', 'bg-emerald-50');
        el.classList.add('border-slate-200');
    });
    const activeEl = (mode === 'none' || !outroId)
        ? document.getElementById('outro_card_none')
        : document.getElementById('outro_card_' + outroId);
    if (activeEl) {
        activeEl.classList.remove('border-slate-200');
        activeEl.classList.add('border-emerald-600');
        if (mode === 'none') activeEl.classList.add('bg-emerald-50');
    }
    probeOutroDuration(getEffectiveOutro().url);
}

function handleQuickOutroFile(input) {
    if (quickOutroObjectUrl) {
        try { URL.revokeObjectURL(quickOutroObjectUrl); } catch (_) {}
        quickOutroObjectUrl = '';
    }
    const file = input && input.files && input.files[0];
    const clearBtn = document.getElementById('btn_clear_quick_outro');
    const stEl = document.getElementById('quick_outro_status');
    if (!file) {
        if (clearBtn) clearBtn.classList.add('hidden');
        if (stEl) stEl.classList.add('hidden');
        probeOutroDuration(getEffectiveOutro().url);
        return;
    }
    quickOutroObjectUrl = URL.createObjectURL(file);
    quickOutroName = file.name;
    if (clearBtn) clearBtn.classList.remove('hidden');
    if (stEl) {
        stEl.innerText = `تم إرفاق فيديو Outro: ${file.name}`;
        stEl.classList.remove('hidden');
    }
    probeOutroDuration(quickOutroObjectUrl);
}

function clearQuickOutroFile() {
    const inp = document.getElementById('quick_outro_video_input');
    if (inp) inp.value = '';
    if (quickOutroObjectUrl) {
        try { URL.revokeObjectURL(quickOutroObjectUrl); } catch (_) {}
        quickOutroObjectUrl = '';
    }
    quickOutroName = '';
    document.getElementById('btn_clear_quick_outro').classList.add('hidden');
    document.getElementById('quick_outro_status').classList.add('hidden');
    probeOutroDuration(getEffectiveOutro().url);
}

function getEffectiveClipSpeed(clip, globalSpeed) {
    if (globalSpeed && globalSpeed !== 'clip') {
        const g = parseFloat(globalSpeed);
        if (!isNaN(g) && g > 0) return g;
    }
    const c = parseFloat(clip.speed);
    return (!isNaN(c) && c > 0) ? c : 1.0;
}

function getExportSettings() {
    const ar = document.getElementById('montage_aspect_select').value;
    const quality = document.getElementById('export_quality_select').value;
    const is1080 = quality === '1080p';
    let width = 1080, height = 1920;
    if (ar === '9:16') {
        width = is1080 ? 1080 : 720;
        height = is1080 ? 1920 : 1280;
    } else if (ar === '1:1') {
        width = is1080 ? 1080 : 720;
        height = is1080 ? 1080 : 720;
    } else {
        width = is1080 ? 1920 : 1280;
        height = is1080 ? 1080 : 720;
    }
    const outroInfo = getEffectiveOutro();
    return {
        ar,
        quality,
        width,
        height,
        bitrate: is1080 ? 10_000_000 : 6_000_000,
        fps: 30,
        fitMode: document.getElementById('fit_mode_select').value || 'blur_fit',
        transition: document.getElementById('transition_select').value || 'zoom_fade',
        colorFilter: document.getElementById('color_filter_select').value || 'none',
        defaultPhotoSec: parseFloat(document.getElementById('photo_duration_select').value) || 3,
        globalVideoSpeed: document.getElementById('global_video_speed_select').value || 'clip',
        enableIntro: document.getElementById('enable_intro_chk').checked,
        introTitle: (document.getElementById('intro_title_input').value || '').trim(),
        enableWatermark: document.getElementById('enable_watermark_chk').checked,
        outroInfo,
        applyFrameToOutro: document.getElementById('apply_frame_to_outro_chk').checked,
        preserveOutroAudio: document.getElementById('preserve_outro_audio_chk').checked,
        preserveClipAudio: document.getElementById('preserve_clip_audio_chk').checked,
        outroTitle: companyBrandName,
        outroSubtitle: '',
        outroBgColor: companyBrandColor || '#0f2942'
    };
}

function getColorFilterCss(filterKey) {
    if (filterKey === 'crisp') return 'contrast(1.12) saturate(1.1) brightness(1.02)';
    if (filterKey === 'warm') return 'sepia(0.14) saturate(1.18) contrast(1.06) brightness(1.03)';
    if (filterKey === 'vivid') return 'saturate(1.32) contrast(1.08) brightness(1.02)';
    return 'none';
}

// Preload logo if exists
if (companyLogoUrl) {
    logoImgObj = new Image();
    applySafeCrossOrigin(logoImgObj, companyLogoUrl);
    logoImgObj.onload = () => drawPreviewFrame();
    logoImgObj.onerror = () => { logoImgObj = null; };
    logoImgObj.src = companyLogoUrl;
}

// Preload initial default frame
if (selectedFrameUrl) {
    loadFrameImage(selectedFrameUrl);
}
// Probe initial default Outro video if any
if (selectedOutroMode === 'video' && selectedOutroUrl) {
    probeOutroDuration(selectedOutroUrl);
}

// Probe native video duration for trim UI
function probeVideoClipMetadata(clip) {
    const v = document.createElement('video');
    applySafeCrossOrigin(v, clip.url);
    v.preload = 'metadata';
    v.onloadedmetadata = () => {
        if (v.duration && isFinite(v.duration) && v.duration > 0) {
            clip.nativeDuration = Math.round(v.duration * 10) / 10;
            if (clip.trimEnd === null || clip.trimEnd > clip.nativeDuration) {
                clip.trimEnd = clip.nativeDuration;
            }
            renderTimeline();
        }
        v.removeAttribute('src');
        v.load();
    };
    v.src = clip.url;
}

// Preload project reports media if launched from project shortcut
if (Array.isArray(preloadedProjectMedia) && preloadedProjectMedia.length > 0) {
    preloadedProjectMedia.forEach((m, idx) => {
        const clip = {
            id: 'proj_' + idx + '_' + Date.now(),
            type: m.type === 'video' ? 'video' : 'image',
            name: m.name || ('ملف ' + (idx + 1)),
            url: m.url,
            file: null,
            caption: '',
            duration: null,
            fitMode: 'default',
            trimStart: 0,
            trimEnd: null,
            nativeDuration: null,
            speed: 1
        };
        montageClips.push(clip);
        if (clip.type === 'video') probeVideoClipMetadata(clip);
    });
}

function loadFrameImage(url) {
    if (!url) {
        selectedFrameImg = null;
        drawPreviewFrame();
        return;
    }
    const img = new Image();
    applySafeCrossOrigin(img, url);
    img.onload = () => {
        selectedFrameImg = img;
        drawPreviewFrame();
    };
    img.onerror = () => {
        selectedFrameImg = null;
        drawPreviewFrame();
    };
    img.src = url;
}

function selectMontageFrame(url, frameId) {
    selectedFrameUrl = url;
    document.querySelectorAll('#frames_selector_grid > div, #frame_card_none').forEach(el => {
        el.classList.remove('border-purple-600', 'bg-purple-50/50');
        el.classList.add('border-slate-200');
    });
    const activeEl = frameId ? document.getElementById('frame_card_' + frameId) : document.getElementById('frame_card_none');
    if (activeEl) {
        activeEl.classList.remove('border-slate-200');
        activeEl.classList.add('border-purple-600', 'bg-purple-50/50');
    }
    loadFrameImage(url);
}

function handleMontageDrop(e) {
    e.preventDefault();
    document.getElementById('montage_dropzone').classList.remove('border-indigo-600', 'bg-indigo-50/70');
    if (e.dataTransfer && e.dataTransfer.files) {
        handleMontageFiles(e.dataTransfer.files);
    }
}

function handleMontageFiles(fileList) {
    Array.from(fileList).forEach((file, idx) => {
        const isVid = file.type.startsWith('video/') || /\.(mp4|mov|webm|mkv|avi)$/i.test(file.name);
        const isImg = file.type.startsWith('image/') || /\.(jpg|jpeg|png|webp|gif)$/i.test(file.name);
        if (!isVid && !isImg) return;

        const clip = {
            id: 'local_' + Date.now() + '_' + idx + '_' + Math.random().toString(36).slice(2, 6),
            type: isVid ? 'video' : 'image',
            name: file.name,
            url: URL.createObjectURL(file),
            file: file,
            caption: '',
            duration: null,
            fitMode: 'default',
            trimStart: 0,
            trimEnd: null,
            nativeDuration: null,
            speed: 1
        };
        montageClips.push(clip);
        if (isVid) probeVideoClipMetadata(clip);
    });
    renderTimeline();
    drawPreviewFrame();
}

function moveClip(index, dir) {
    const newIdx = index + dir;
    if (newIdx < 0 || newIdx >= montageClips.length) return;
    const temp = montageClips[index];
    montageClips[index] = montageClips[newIdx];
    montageClips[newIdx] = temp;
    renderTimeline();
    drawPreviewFrame();
}

function removeClip(index) {
    const removed = montageClips.splice(index, 1)[0];
    if (removed && removed.file && removed.url && removed.url.startsWith('blob:')) {
        try { URL.revokeObjectURL(removed.url); } catch (_) {}
    }
    renderTimeline();
    drawPreviewFrame();
}

function clearAllClips() {
    if (montageClips.length === 0) return;
    montageClips.forEach(c => {
        if (c.file && c.url && c.url.startsWith('blob:')) {
            try { URL.revokeObjectURL(c.url); } catch (_) {}
        }
    });
    montageClips = [];
    renderTimeline();
    drawPreviewFrame();
}

function updateClipField(index, field, value) {
    const clip = montageClips[index];
    if (!clip) return;
    if (field === 'caption') {
        clip.caption = value;
        if (index === 0) drawPreviewFrame();
    } else if (field === 'duration') {
        clip.duration = value ? parseFloat(value) : null;
        updateTotalDurationBadge();
    } else if (field === 'fitMode') {
        clip.fitMode = value || 'default';
        if (index === 0) drawPreviewFrame();
    } else if (field === 'speed') {
        clip.speed = parseFloat(value) || 1;
        updateTotalDurationBadge();
    } else if (field === 'trimStart') {
        clip.trimStart = Math.max(0, parseFloat(value) || 0);
        if (clip.trimEnd !== null && clip.trimStart >= clip.trimEnd) {
            clip.trimEnd = Math.min(clip.nativeDuration || (clip.trimStart + 1), clip.trimStart + 0.5);
        }
        updateTotalDurationBadge();
    } else if (field === 'trimEnd') {
        const val = parseFloat(value);
        clip.trimEnd = (!isNaN(val) && val > 0) ? val : clip.nativeDuration;
        if (clip.trimEnd !== null && clip.trimEnd <= clip.trimStart) {
            clip.trimStart = Math.max(0, clip.trimEnd - 0.5);
        }
        updateTotalDurationBadge();
    }
}

function getClipEffectiveDuration(clip, defaultPhotoSec, globalSpeed = 'clip') {
    if (clip.type === 'image') {
        return clip.duration || defaultPhotoSec;
    }
    const total = clip.nativeDuration || 8;
    const start = Math.max(0, clip.trimStart || 0);
    const end = (clip.trimEnd !== null && clip.trimEnd > start) ? clip.trimEnd : total;
    const speed = getEffectiveClipSpeed(clip, globalSpeed);
    return Math.max(0.5, (end - start) / speed);
}

function updateTotalDurationBadge() {
    const badge = document.getElementById('montage_total_duration_badge');
    if (!badge) return;
    const s = getExportSettings();
    let totalSec = 0;
    if (montageClips.length > 0) {
        if (s.enableIntro) totalSec += 1.8;
        montageClips.forEach(c => { totalSec += getClipEffectiveDuration(c, s.defaultPhotoSec, s.globalVideoSpeed); });
        if (s.outroInfo && s.outroInfo.enabled) totalSec += (selectedOutroDuration || 4.0);
    }
    badge.innerText = 'المدة: ' + Math.round(totalSec) + ' ث';
}

function renderTimeline() {
    const list = document.getElementById('montage_timeline_list');
    const badge = document.getElementById('montage_clips_count');
    if (!list) return;

    badge.innerText = montageClips.length + ' لقطات';
    updateTotalDurationBadge();
    list.innerHTML = '';

    if (montageClips.length === 0) {
        list.innerHTML = '<div class="text-center py-4 text-xs text-slate-400 italic">لم يتم إضافة أي صور أو فيديوهات بعد</div>';
        return;
    }

    montageClips.forEach((clip, idx) => {
        const row = document.createElement('div');
        row.className = 'p-2.5 rounded-2xl bg-slate-50 border border-slate-200 space-y-2';

        const thumb = clip.type === 'video'
            ? `<div class="w-11 h-11 rounded-xl bg-rose-100 text-rose-600 flex items-center justify-center shrink-0"><i class="fa-solid fa-film"></i></div>`
            : `<img src="${escapeHtml(clip.url)}" class="w-11 h-11 rounded-xl object-cover border border-slate-200 shrink-0">`;

        const cSpeed = parseFloat(clip.speed) || 1;
        const durationMeta = clip.type === 'image'
            ? `<select onchange="updateClipField(${idx}, 'duration', this.value)" class="bg-white border border-slate-200 rounded-lg px-2 py-1 text-[10px] font-bold text-slate-700" title="مدة هذه الصورة">
                    <option value="" ${!clip.duration ? 'selected' : ''}>المدة الافتراضية</option>
                    <option value="1.5" ${clip.duration === 1.5 ? 'selected' : ''}>1.5 ث</option>
                    <option value="2" ${clip.duration === 2 ? 'selected' : ''}>2 ث</option>
                    <option value="3" ${clip.duration === 3 ? 'selected' : ''}>3 ث</option>
                    <option value="4" ${clip.duration === 4 ? 'selected' : ''}>4 ث</option>
                    <option value="5" ${clip.duration === 5 ? 'selected' : ''}>5 ث</option>
                    <option value="7" ${clip.duration === 7 ? 'selected' : ''}>7 ث</option>
               </select>`
            : `<div class="flex items-center gap-1 text-[10px] font-bold text-slate-600 bg-white border border-slate-200 rounded-lg px-2 py-0.5">
                    <span>من</span>
                    <input type="number" step="0.5" min="0" value="${clip.trimStart || 0}" onchange="updateClipField(${idx}, 'trimStart', this.value)" class="w-10 text-center border-b border-slate-300 focus:outline-none">
                    <span>إلى</span>
                    <input type="number" step="0.5" min="0.5" value="${clip.trimEnd !== null ? clip.trimEnd : ''}" placeholder="${clip.nativeDuration || 'الكل'}" onchange="updateClipField(${idx}, 'trimEnd', this.value)" class="w-11 text-center border-b border-slate-300 focus:outline-none">
                    <span>ث</span>
               </div>
               <select onchange="updateClipField(${idx}, 'speed', this.value)" class="bg-white border border-rose-200 rounded-lg px-1.5 py-0.5 text-[10px] font-bold text-rose-700" title="سرعة هذا الفيديو">
                    <option value="0.5" ${cSpeed === 0.5 ? 'selected' : ''}>0.5x بطيء جداً</option>
                    <option value="0.75" ${cSpeed === 0.75 ? 'selected' : ''}>0.75x بطيء</option>
                    <option value="1" ${cSpeed === 1 ? 'selected' : ''}>1x عادي</option>
                    <option value="1.5" ${cSpeed === 1.5 ? 'selected' : ''}>1.5x سريع</option>
                    <option value="2" ${cSpeed === 2 ? 'selected' : ''}>2x سريع جداً</option>
               </select>`;

        row.innerHTML = `
            <div class="flex items-center justify-between gap-2">
                <div class="flex items-center gap-2.5 min-w-0 flex-1">
                    <span class="text-[10px] font-black text-slate-400 w-4 text-center">${idx + 1}</span>
                    ${thumb}
                    <div class="min-w-0 flex-1">
                        <p class="text-xs font-bold text-slate-800 truncate">${escapeHtml(clip.name)}</p>
                        <div class="flex flex-wrap items-center gap-1.5 mt-0.5">
                            <span class="text-[10px] font-bold ${clip.type === 'video' ? 'text-rose-600' : 'text-blue-600'}">${clip.type === 'video' ? ('فيديو' + (clip.nativeDuration ? ' (' + clip.nativeDuration + 'ث)' : '')) : 'صورة'}</span>
                            ${durationMeta}
                            <select onchange="updateClipField(${idx}, 'fitMode', this.value)" class="bg-white border border-slate-200 rounded-lg px-1.5 py-0.5 text-[10px] font-bold text-slate-600" title="ملاءمة الإطار لهذه اللقطة">
                                <option value="default" ${clip.fitMode === 'default' ? 'selected' : ''}>الإطار: عام</option>
                                <option value="blur_fit" ${clip.fitMode === 'blur_fit' ? 'selected' : ''}>احتواء + ضبابي</option>
                                <option value="cover" ${clip.fitMode === 'cover' ? 'selected' : ''}>تغطية كاملة</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="flex items-center gap-1 shrink-0">
                    <button type="button" onclick="moveClip(${idx}, -1)" class="w-7 h-7 rounded-lg bg-white border border-slate-200 hover:bg-slate-100 text-slate-600 text-[10px]" title="تحريك لأعلى"><i class="fa-solid fa-arrow-up"></i></button>
                    <button type="button" onclick="moveClip(${idx}, 1)" class="w-7 h-7 rounded-lg bg-white border border-slate-200 hover:bg-slate-100 text-slate-600 text-[10px]" title="تحريك لأسفل"><i class="fa-solid fa-arrow-down"></i></button>
                    <button type="button" onclick="removeClip(${idx})" class="w-7 h-7 rounded-lg bg-rose-50 hover:bg-rose-600 hover:text-white text-rose-600 text-[10px]" title="حذف"><i class="fa-solid fa-xmark"></i></button>
                </div>
            </div>
            <div>
                <input type="text" value="${escapeHtml(clip.caption)}" placeholder="نص توضيحي على اللقطة (اختياري) مثال: صب الخرسانة - الدور الأول" oninput="updateClipField(${idx}, 'caption', this.value)" class="w-full bg-white border border-slate-200 rounded-xl px-2.5 py-1.5 text-[11px] font-bold text-slate-700 placeholder:text-slate-400 focus:ring-1 focus:ring-indigo-400 focus:outline-none">
            </div>
        `;
        list.appendChild(row);
    });
}

function updateCanvasDimensions() {
    const s = getExportSettings();
    const canvas = document.getElementById('montage_canvas');
    canvas.width = s.width;
    canvas.height = s.height;
    const badge = document.getElementById('render_status_badge');
    if (badge && !isRenderingMontage && !isPreviewPlaying) {
        const useWebCodecs = (typeof VideoEncoder !== 'undefined' && typeof Mp4Muxer !== 'undefined');
        badge.innerText = 'جاهز • ' + (useWebCodecs ? 'MP4 ' : '') + s.quality;
    }
    drawPreviewFrame();
}

function drawMediaWithFit(ctx, media, w, h, fitMode, zoom = 1.0, filterCss = 'none') {
    try {
        const mw = media.videoWidth || media.naturalWidth || media.width;
        const mh = media.videoHeight || media.naturalHeight || media.height;
        if (!mw || !mh) return;

        applyHighQuality(ctx);

        if (fitMode === 'blur_fit') {
            // 1. Blurred ambient background
            ctx.save();
            const bgScale = Math.max(w / mw, h / mh) * 1.15;
            const bgW = mw * bgScale;
            const bgH = mh * bgScale;
            try {
                ctx.filter = 'blur(34px) brightness(0.42)';
            } catch (_) {}
            ctx.drawImage(media, (w - bgW) / 2, (h - bgH) / 2, bgW, bgH);
            ctx.restore();

            // Darken slightly if filter blur wasn't supported
            ctx.save();
            ctx.fillStyle = 'rgba(4, 9, 20, 0.25)';
            ctx.fillRect(0, 0, w, h);
            ctx.restore();

            // 2. Crisp centered fitted foreground with soft shadow & rounded frame
            ctx.save();
            if (filterCss && filterCss !== 'none') {
                try { ctx.filter = filterCss; } catch (_) {}
            }
            const fgScale = Math.min((w * 0.94) / mw, (h * 0.88) / mh) * zoom;
            const fgW = mw * fgScale;
            const fgH = mh * fgScale;
            const fgX = (w - fgW) / 2;
            const fgY = (h - fgH) / 2;

            ctx.shadowColor = 'rgba(0, 0, 0, 0.55)';
            ctx.shadowBlur = Math.round(w * 0.03);
            ctx.shadowOffsetY = Math.round(w * 0.01);

            drawRoundedRectPath(ctx, fgX, fgY, fgW, fgH, Math.round(Math.min(w, h) * 0.022));
            ctx.clip();
            ctx.drawImage(media, fgX, fgY, fgW, fgH);
            ctx.restore();
        } else {
            // Cover fill
            ctx.save();
            if (filterCss && filterCss !== 'none') {
                try { ctx.filter = filterCss; } catch (_) {}
            }
            const scale = Math.max(w / mw, h / mh) * zoom;
            const dw = mw * scale;
            const dh = mh * scale;
            ctx.drawImage(media, (w - dw) / 2, (h - dh) / 2, dw, dh);
            ctx.restore();
        }
    } catch (e) {
        console.warn('drawMediaWithFit skipped:', e);
    }
}

function drawFrameOverlay(ctx, w, h) {
    if (!isImageDrawable(selectedFrameImg)) return;
    try {
        applyHighQuality(ctx);
        ctx.drawImage(selectedFrameImg, 0, 0, w, h);
    } catch (e) {
        console.warn('Frame overlay skipped:', e);
    }
}

function drawCornerWatermark(ctx, w, h, enableWatermark) {
    if (!enableWatermark || !isImageDrawable(logoImgObj)) return;
    try {
        ctx.save();
        ctx.globalAlpha = 0.88;
        const size = Math.round(Math.min(w, h) * 0.11);
        const margin = Math.round(Math.min(w, h) * 0.045);
        const x = w - size - margin;
        const y = margin;

        ctx.fillStyle = 'rgba(255, 255, 255, 0.92)';
        ctx.shadowColor = 'rgba(0, 0, 0, 0.25)';
        ctx.shadowBlur = 12;
        drawRoundedRectPath(ctx, x, y, size, size, Math.round(size * 0.22));
        ctx.fill();

        ctx.shadowBlur = 0;
        const pad = size * 0.14;
        const lw = logoImgObj.naturalWidth;
        const lh = logoImgObj.naturalHeight;
        const lScale = Math.min((size - pad * 2) / lw, (size - pad * 2) / lh);
        const dlw = lw * lScale;
        const dlh = lh * lScale;
        ctx.drawImage(logoImgObj, x + (size - dlw) / 2, y + (size - dlh) / 2, dlw, dlh);
        ctx.restore();
    } catch (_) {}
}

function drawCaptionOverlay(ctx, w, h, captionText, progress, accentHex) {
    const text = (captionText || '').trim();
    if (!text) return;

    const fadeAlpha = Math.min(1, progress * 5) * (progress > 0.9 ? Math.max(0.2, (1 - progress) * 10) : 1);
    ctx.save();
    ctx.globalAlpha = Math.max(0, Math.min(1, fadeAlpha));

    const fontSize = Math.round(w * 0.036);
    ctx.font = `800 ${fontSize}px sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';

    const maxTextWidth = w * 0.80;
    const measured = Math.min(maxTextWidth, ctx.measureText(text).width);
    const pillPadX = Math.round(w * 0.05);
    const pillW = Math.max(w * 0.36, measured + pillPadX * 2);
    const pillH = Math.round(fontSize * 2.15);
    const pillX = (w - pillW) / 2;
    const pillY = Math.round(h * 0.80);

    // Pill backdrop
    ctx.fillStyle = 'rgba(15, 23, 42, 0.82)';
    ctx.shadowColor = 'rgba(0, 0, 0, 0.4)';
    ctx.shadowBlur = 18;
    drawRoundedRectPath(ctx, pillX, pillY, pillW, pillH, Math.round(pillH * 0.35));
    ctx.fill();

    // Accent right stripe
    ctx.shadowBlur = 0;
    ctx.fillStyle = accentHex || '#6366f1';
    drawRoundedRectPath(ctx, pillX + pillW - Math.round(w * 0.012), pillY + pillH * 0.2, Math.round(w * 0.008), pillH * 0.6, 4);
    ctx.fill();

    // Text
    ctx.fillStyle = '#ffffff';
    ctx.fillText(text, w / 2, pillY + pillH / 2 + 1, maxTextWidth);
    ctx.restore();
}

function drawBrandedScene(ctx, w, h, progress, { bgHex, title, subtitle, badgeText }) {
    applyHighQuality(ctx);
    const grad = ctx.createRadialGradient(w / 2, h / 2, 20, w / 2, h / 2, Math.max(w, h) * 0.85);
    grad.addColorStop(0, bgHex || '#0f2942');
    grad.addColorStop(1, '#040b14');
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, w, h);

    // Subtle decorative glow rings
    ctx.save();
    ctx.strokeStyle = 'rgba(255, 255, 255, 0.06)';
    ctx.lineWidth = Math.max(2, Math.round(w * 0.003));
    ctx.beginPath();
    ctx.arc(w / 2, h / 2, Math.min(w, h) * (0.36 + progress * 0.05), 0, Math.PI * 2);
    ctx.stroke();
    ctx.restore();

    const ease = 1 - Math.pow(1 - Math.min(1, progress * 2.2), 3);
    const alpha = Math.min(1, Math.max(0.08, progress * 2.8));
    const scale = 0.88 + ease * 0.12;

    ctx.save();
    ctx.globalAlpha = alpha;
    ctx.translate(w / 2, h / 2);
    ctx.scale(scale, scale);

    if (isImageDrawable(logoImgObj)) {
        try {
            const boxSize = Math.min(w, h) * 0.27;
            ctx.fillStyle = '#ffffff';
            ctx.shadowColor = 'rgba(0, 0, 0, 0.35)';
            ctx.shadowBlur = 24;
            drawRoundedRectPath(ctx, -boxSize / 2, -boxSize - Math.round(h * 0.025), boxSize, boxSize, Math.round(boxSize * 0.16));
            ctx.fill();
            ctx.shadowBlur = 0;

            const pad = boxSize * 0.14;
            const lw = logoImgObj.naturalWidth;
            const lh = logoImgObj.naturalHeight;
            const lScale = Math.min((boxSize - pad * 2) / lw, (boxSize - pad * 2) / lh);
            const dlw = lw * lScale;
            const dlh = lh * lScale;
            ctx.drawImage(logoImgObj, -dlw / 2, -boxSize - Math.round(h * 0.025) + (boxSize - dlh) / 2, dlw, dlh);
        } catch (_) {}
    }

    ctx.fillStyle = '#ffffff';
    ctx.textAlign = 'center';
    ctx.font = `900 ${Math.round(w * 0.058)}px sans-serif`;
    ctx.fillText(title || '', 0, Math.round(h * 0.032), w * 0.86);

    if (subtitle) {
        ctx.fillStyle = '#cbd5e1';
        ctx.font = `700 ${Math.round(w * 0.036)}px sans-serif`;
        ctx.fillText(subtitle, 0, Math.round(h * 0.078), w * 0.84);
    }

    if (badgeText) {
        const bw = Math.round(w * 0.42);
        const bh = Math.round(w * 0.068);
        const by = Math.round(h * 0.115);
        ctx.fillStyle = 'rgba(255, 255, 255, 0.14)';
        drawRoundedRectPath(ctx, -bw / 2, by, bw, bh, Math.round(bh / 2));
        ctx.fill();
        ctx.fillStyle = '#ffffff';
        ctx.font = `800 ${Math.round(w * 0.030)}px sans-serif`;
        ctx.fillText(badgeText, 0, by + bh * 0.62, bw * 0.9);
    }

    ctx.restore();
}

function drawIntroScene(ctx, w, h, progress, settings) {
    drawBrandedScene(ctx, w, h, progress, {
        bgHex: settings.outroBgColor,
        title: settings.introTitle || settings.outroTitle,
        subtitle: settings.outroTitle,
        badgeText: ''
    });
}

function drawOutroScene(ctx, w, h, progress, settings) {
    drawBrandedScene(ctx, w, h, progress, {
        bgHex: settings.outroBgColor,
        title: settings.outroTitle,
        subtitle: settings.outroSubtitle,
        badgeText: settings.outroSubtitle ? 'للتواصل والاستفسار' : ''
    });
}

function renderClipSceneToCtx(ctx, media, w, h, clip, settings, progress) {
    ctx.fillStyle = '#000000';
    ctx.fillRect(0, 0, w, h);

    const effFit = (clip.fitMode && clip.fitMode !== 'default') ? clip.fitMode : settings.fitMode;
    const isZoom = (settings.transition === 'zoom_fade');
    const zoom = (clip.type === 'image' && isZoom) ? (1.0 + progress * 0.09) : 1.0;
    const filterCss = getColorFilterCss(settings.colorFilter);

    drawMediaWithFit(ctx, media, w, h, effFit, zoom, filterCss);
    drawFrameOverlay(ctx, w, h);
    drawCornerWatermark(ctx, w, h, settings.enableWatermark);
    if (clip.caption) {
        drawCaptionOverlay(ctx, w, h, clip.caption, progress, settings.outroBgColor);
    }
}

function compositeWithTransition(outCtx, prevCanvas, currCanvas, hasPrev, w, h, transition, transProgress) {
    applyHighQuality(outCtx);
    if (!hasPrev || transition === 'none' || transProgress >= 1) {
        outCtx.drawImage(currCanvas, 0, 0, w, h);
        return;
    }

    const t = Math.max(0, Math.min(1, transProgress));
    const ease = t < 0.5 ? 2 * t * t : 1 - Math.pow(-2 * t + 2, 2) / 2;

    if (transition === 'slide') {
        const offset = Math.round(w * ease);
        outCtx.drawImage(prevCanvas, -offset, 0, w, h);
        outCtx.drawImage(currCanvas, w - offset, 0, w, h);
    } else if (transition === 'flash') {
        outCtx.drawImage(t < 0.5 ? prevCanvas : currCanvas, 0, 0, w, h);
        const flashAlpha = Math.sin(Math.PI * t) * 0.72;
        outCtx.save();
        outCtx.fillStyle = `rgba(255, 255, 255, ${flashAlpha.toFixed(3)})`;
        outCtx.fillRect(0, 0, w, h);
        outCtx.restore();
    } else {
        // fade / zoom_fade cross-dissolve
        outCtx.drawImage(prevCanvas, 0, 0, w, h);
        outCtx.save();
        outCtx.globalAlpha = ease;
        outCtx.drawImage(currCanvas, 0, 0, w, h);
        outCtx.restore();
    }
}

function drawPreviewFrame() {
    if (isRenderingMontage || isPreviewPlaying) return;
    const canvas = document.getElementById('montage_canvas');
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    const s = getExportSettings();
    const w = canvas.width;
    const h = canvas.height;

    ctx.fillStyle = '#0f172a';
    ctx.fillRect(0, 0, w, h);

    if (montageClips.length > 0 && montageClips[0].type === 'image') {
        const img = new Image();
        applySafeCrossOrigin(img, montageClips[0].url);
        img.onload = () => {
            if (!isRenderingMontage && !isPreviewPlaying) {
                renderClipSceneToCtx(ctx, img, w, h, montageClips[0], s, 0.35);
            }
        };
        img.onerror = () => drawFrameOverlay(ctx, w, h);
        img.src = montageClips[0].url;
    } else if (isImageDrawable(selectedFrameImg)) {
        drawFrameOverlay(ctx, w, h);
    } else if (s.enableIntro) {
        drawIntroScene(ctx, w, h, 1, s);
    }
}

function loadImagePromise(url, timeoutMs = 15000) {
    return new Promise((resolve) => {
        const img = new Image();
        applySafeCrossOrigin(img, url);
        let done = false;
        const timer = setTimeout(() => { if (!done) { done = true; resolve(null); } }, timeoutMs);
        img.onload = () => { if (!done) { done = true; clearTimeout(timer); resolve(img); } };
        img.onerror = () => { if (!done) { done = true; clearTimeout(timer); resolve(null); } };
        img.src = url;
    });
}

function seekVideoToTime(vid, targetTime) {
    return new Promise((resolve) => {
        const maxT = (vid.duration && isFinite(vid.duration) && vid.duration > 0.05) ? (vid.duration - 0.01) : targetTime;
        const t = Math.max(0, Math.min(maxT, targetTime));
        if (Math.abs((vid.currentTime || 0) - t) < 0.002) {
            resolve();
            return;
        }
        let done = false;
        const finish = () => {
            if (done) return;
            done = true;
            clearTimeout(guard);
            vid.removeEventListener('seeked', finish);
            resolve();
        };
        const guard = setTimeout(finish, 450);
        vid.addEventListener('seeked', finish, { once: true });
        try {
            vid.currentTime = t;
        } catch (_) {
            finish();
        }
    });
}

function loadVideoForCapture(url, trimStart = 0, timeoutMs = 15000) {
    return new Promise((resolve) => {
        const vid = document.createElement('video');
        applySafeCrossOrigin(vid, url);
        vid.muted = true;
        vid.playsInline = true;
        vid.preload = 'auto';

        let done = false;
        const finish = (v) => {
            if (done) return;
            done = true;
            clearTimeout(guard);
            vid.oncanplay = null;
            vid.onloadeddata = null;
            vid.onseeked = null;
            vid.onerror = null;
            resolve(v);
        };
        const guard = setTimeout(() => finish(null), timeoutMs);

        const onReady = () => {
            if (trimStart > 0 && vid.duration && trimStart < vid.duration) {
                vid.onseeked = () => finish(vid);
                try { vid.currentTime = trimStart; } catch (_) { finish(vid); }
            } else {
                finish(vid);
            }
        };
        vid.oncanplay = onReady;
        vid.onerror = () => finish(null);
        vid.src = url;
        vid.load();
    });
}

function renderOutroVideoFrameToCtx(ctx, vid, w, h, settings) {
    ctx.fillStyle = '#000000';
    ctx.fillRect(0, 0, w, h);
    drawMediaWithFit(ctx, vid, w, h, settings.fitMode, 1.0, 'none');
    if (settings.applyFrameToOutro) {
        drawFrameOverlay(ctx, w, h);
    }
}

// =========================================================
// LIVE INTERACTIVE PREVIEW IN CANVAS BEFORE EXPORT
// =========================================================
async function toggleLivePreview() {
    if (isRenderingMontage) return;
    const btn = document.getElementById('btn_preview_montage');
    const badge = document.getElementById('render_status_badge');

    if (isPreviewPlaying) {
        previewCancelToken.cancelled = true;
        isPreviewPlaying = false;
        btn.innerHTML = '<i class="fa-solid fa-play"></i><span>معاينة سريعة</span>';
        updateCanvasDimensions();
        return;
    }

    if (montageClips.length === 0) {
        alert('يرجى إضافة صورة أو فيديو واحد على الأقل للمعاينة.');
        return;
    }

    isPreviewPlaying = true;
    previewCancelToken = { cancelled: false };
    const token = previewCancelToken;
    btn.innerHTML = '<i class="fa-solid fa-stop text-rose-600"></i><span>إيقاف المعاينة</span>';
    badge.innerText = 'معاينة حية...';
    badge.className = 'text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800';

    const settings = getExportSettings();
    const outCanvas = document.getElementById('montage_canvas');
    const outCtx = outCanvas.getContext('2d');
    const w = outCanvas.width;
    const h = outCanvas.height;

    const prevCanvas = document.createElement('canvas'); prevCanvas.width = w; prevCanvas.height = h;
    const prevCtx = prevCanvas.getContext('2d');
    const currCanvas = document.createElement('canvas'); currCanvas.width = w; currCanvas.height = h;
    const currCtx = currCanvas.getContext('2d');
    let hasPrev = false;

    const runTimedScene = (durSec, drawCurrFn) => new Promise((resolve) => {
        const durMs = Math.max(400, durSec * 1000);
        const start = performance.now();
        const transMs = 500;
        const step = () => {
            if (token.cancelled) { resolve(); return; }
            const elapsed = performance.now() - start;
            const p = Math.min(1, elapsed / durMs);
            drawCurrFn(currCtx, p);
            compositeWithTransition(outCtx, prevCanvas, currCanvas, hasPrev, w, h, settings.transition, Math.min(1, elapsed / transMs));
            if (elapsed >= durMs) {
                prevCtx.clearRect(0, 0, w, h);
                prevCtx.drawImage(currCanvas, 0, 0, w, h);
                hasPrev = true;
                resolve();
                return;
            }
            requestAnimationFrame(step);
        };
        requestAnimationFrame(step);
    });

    const playPreviewVideo = (url, startT, endT, speed, drawFn) => new Promise(async (resolve) => {
        const vid = await loadVideoForCapture(url, startT);
        if (!vid || token.cancelled) { resolve(); return; }
        const total = (vid.duration && isFinite(vid.duration)) ? vid.duration : 10;
        const sT = Math.max(0, startT || 0);
        const eT = (endT !== null && endT > sT) ? Math.min(total, endT) : total;
        const span = Math.max(0.5, eT - sT);
        const outSpan = span / speed;
        try { vid.playbackRate = speed; } catch (_) {}
        await vid.play().catch(() => {});
        const startWall = performance.now();
        const stepV = () => {
            if (token.cancelled || vid.ended || vid.currentTime >= eT || (performance.now() - startWall) > (outSpan + 4) * 1000) {
                prevCtx.clearRect(0, 0, w, h);
                prevCtx.drawImage(currCanvas, 0, 0, w, h);
                hasPrev = true;
                try { vid.pause(); vid.removeAttribute('src'); vid.load(); } catch (_) {}
                resolve();
                return;
            }
            const p = Math.min(1, Math.max(0, (vid.currentTime - sT) / span));
            drawFn(currCtx, vid, p);
            compositeWithTransition(outCtx, prevCanvas, currCanvas, hasPrev, w, h, settings.transition, Math.min(1, (performance.now() - startWall) / 500));
            requestAnimationFrame(stepV);
        };
        requestAnimationFrame(stepV);
    });

    try {
        if (settings.enableIntro && !token.cancelled) {
            await runTimedScene(1.8, (c, p) => drawIntroScene(c, w, h, p, settings));
        }

        for (let i = 0; i < montageClips.length && !token.cancelled; i++) {
            const clip = montageClips[i];
            if (clip.type === 'image') {
                const img = await loadImagePromise(clip.url);
                if (img && !token.cancelled) {
                    await runTimedScene(clip.duration || settings.defaultPhotoSec, (c, p) => renderClipSceneToCtx(c, img, w, h, clip, settings, p));
                }
            } else {
                const speed = getEffectiveClipSpeed(clip, settings.globalVideoSpeed);
                await playPreviewVideo(clip.url, clip.trimStart || 0, clip.trimEnd, speed, (c, vid, p) => renderClipSceneToCtx(c, vid, w, h, clip, settings, p));
            }
        }

        if (settings.outroInfo && settings.outroInfo.enabled && !token.cancelled) {
            await playPreviewVideo(settings.outroInfo.url, 0, null, 1.0, (c, vid) => renderOutroVideoFrameToCtx(c, vid, w, h, settings));
        }
    } finally {
        isPreviewPlaying = false;
        btn.innerHTML = '<i class="fa-solid fa-play"></i><span>معاينة سريعة</span>';
        badge.className = 'text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-indigo-50 text-indigo-700 border border-indigo-200';
        updateCanvasDimensions();
    }
}

// =========================================================
// EXPORT ENGINE: PRIMARY WEBCODECS H.264/AAC MP4 + FALLBACK
// =========================================================
function showMontageError(msg) {
    const errBox = document.getElementById('montage_error_box');
    const errText = document.getElementById('montage_error_text');
    if (errBox && errText) {
        errText.innerText = msg;
        errBox.classList.remove('hidden');
    } else {
        alert(msg);
    }
}

async function findSupportedH264Config(width, height, fps, bitrate) {
    if (typeof VideoEncoder === 'undefined' || typeof Mp4Muxer === 'undefined') return null;
    const codecs = ['avc1.640028', 'avc1.4d002a', 'avc1.42E028', 'avc1.420028', 'avc1.42001f'];
    const hwModes = ['prefer-hardware', 'no-preference'];

    for (const hw of hwModes) {
        for (const codec of codecs) {
            const cfg = {
                codec,
                width,
                height,
                bitrate,
                framerate: fps,
                hardwareAcceleration: hw,
                avc: { format: 'avc' }
            };
            try {
                const res = await VideoEncoder.isConfigSupported(cfg);
                if (res && res.supported) {
                    return cfg;
                }
            } catch (_) {}
        }
    }
    return null;
}

async function decodeAudioFromFileOrUrl(fileOrUrl) {
    const audioCtx = new (window.AudioContext || window.webkitAudioContext)();
    try {
        let buf;
        if (fileOrUrl instanceof Blob) {
            buf = await fileOrUrl.arrayBuffer();
        } else {
            const resp = await fetch(fileOrUrl);
            buf = await resp.arrayBuffer();
        }
        return await audioCtx.decodeAudioData(buf);
    } catch (e) {
        return null;
    } finally {
        try { await audioCtx.close(); } catch (_) {}
    }
}

async function renderMixedAudioTrackForMp4({ totalDurationSec, bgAudioBuf, clipAudioSegments, outroAudioSegment, bgVolume, bgFadeOut, muxer }) {
    const sampleRate = 48000;
    const channels = 2;
    const totalSamples = Math.max(1024, Math.ceil(totalDurationSec * sampleRate));

    // Decode clip & outro audio buffers if needed
    const decodedClips = [];
    for (const seg of clipAudioSegments) {
        const ab = await decodeAudioFromFileOrUrl(seg.url);
        if (ab) decodedClips.push({ ...seg, buffer: ab });
    }
    let decodedOutroBuf = null;
    if (outroAudioSegment && outroAudioSegment.url) {
        decodedOutroBuf = await decodeAudioFromFileOrUrl(outroAudioSegment.url);
    }

    if (!bgAudioBuf && decodedClips.length === 0 && !decodedOutroBuf) {
        return false;
    }

    const offlineCtx = new OfflineAudioContext(channels, totalSamples, sampleRate);

    // 1. Background music layer (ducks smoothly when Outro audio plays)
    if (bgAudioBuf) {
        const bgSrc = offlineCtx.createBufferSource();
        bgSrc.buffer = bgAudioBuf;
        bgSrc.loop = true;

        const bgGain = offlineCtx.createGain();
        const baseVol = Math.max(0.01, Math.min(1.0, bgVolume));
        bgGain.gain.setValueAtTime(baseVol, 0);

        // Duck music during video clips that have original speech/audio
        for (const dc of decodedClips) {
            bgGain.gain.setValueAtTime(baseVol, Math.max(0, dc.startSec - 0.15));
            bgGain.gain.linearRampToValueAtTime(baseVol * 0.28, dc.startSec + 0.15);
            bgGain.gain.setValueAtTime(baseVol * 0.28, Math.max(dc.startSec + 0.15, dc.startSec + dc.durationSec - 0.15));
            bgGain.gain.linearRampToValueAtTime(baseVol, dc.startSec + dc.durationSec + 0.15);
        }

        // Duck music cleanly when Outro video with audio begins
        if (decodedOutroBuf && outroAudioSegment) {
            const duckStart = Math.max(0, outroAudioSegment.startSec - 0.3);
            bgGain.gain.setValueAtTime(baseVol, duckStart);
            bgGain.gain.linearRampToValueAtTime(0.02, outroAudioSegment.startSec + 0.35);
        } else if (bgFadeOut && totalDurationSec > 1.5) {
            const fadeStart = Math.max(0, totalDurationSec - 1.3);
            bgGain.gain.setValueAtTime(baseVol, fadeStart);
            bgGain.gain.linearRampToValueAtTime(0.0001, totalDurationSec);
        }

        bgSrc.connect(bgGain);
        bgGain.connect(offlineCtx.destination);
        bgSrc.start(0);
    }

    // 2. Original video clips audio layer
    for (const dc of decodedClips) {
        const s = offlineCtx.createBufferSource();
        s.buffer = dc.buffer;
        const g = offlineCtx.createGain();
        g.gain.setValueAtTime(1.0, 0);
        s.connect(g);
        g.connect(offlineCtx.destination);
        const avail = Math.max(0, dc.buffer.duration - dc.trimStart);
        if (avail > 0.05) {
            s.start(dc.startSec, dc.trimStart, Math.min(dc.durationSec, avail));
        }
    }

    // 3. Outro video original audio layer
    if (decodedOutroBuf && outroAudioSegment) {
        const os = offlineCtx.createBufferSource();
        os.buffer = decodedOutroBuf;
        const og = offlineCtx.createGain();
        og.gain.setValueAtTime(1.0, 0);
        os.connect(og);
        og.connect(offlineCtx.destination);
        os.start(outroAudioSegment.startSec, 0, Math.min(outroAudioSegment.durationSec, decodedOutroBuf.duration));
    }

    const rendered = await offlineCtx.startRendering();
    const ch0 = rendered.getChannelData(0);
    const ch1 = rendered.numberOfChannels > 1 ? rendered.getChannelData(1) : ch0;

    let audioErr = null;
    const audioEncoder = new AudioEncoder({
        output: (chunk, meta) => muxer.addAudioChunk(chunk, meta),
        error: (e) => { audioErr = e; }
    });

    audioEncoder.configure({
        codec: 'mp4a.40.2',
        sampleRate,
        numberOfChannels: channels,
        bitrate: 128000
    });

    const chunkFrames = 1024;
    for (let offset = 0; offset < totalSamples; offset += chunkFrames) {
        if (audioErr) throw audioErr;
        const frames = Math.min(chunkFrames, totalSamples - offset);
        const planar = new Float32Array(frames * channels);
        planar.set(ch0.subarray(offset, offset + frames), 0);
        planar.set(ch1.subarray(offset, offset + frames), frames);

        const audioData = new AudioData({
            format: 'f32-planar',
            sampleRate,
            numberOfFrames: frames,
            numberOfChannels: channels,
            timestamp: Math.round((offset / sampleRate) * 1_000_000),
            data: planar
        });
        try {
            while (audioEncoder.encodeQueueSize > 8) {
                await new Promise(r => setTimeout(r, 4));
            }
            audioEncoder.encode(audioData);
        } finally {
            audioData.close();
        }
    }

    await audioEncoder.flush();
    audioEncoder.close();
    return true;
}

async function startMontageRender() {
    if (isRenderingMontage) return;
    if (isPreviewPlaying) {
        previewCancelToken.cancelled = true;
        isPreviewPlaying = false;
        document.getElementById('btn_preview_montage').innerHTML = '<i class="fa-solid fa-play"></i><span>معاينة سريعة</span>';
    }
    if (montageClips.length === 0) {
        alert('يرجى إضافة صورة أو فيديو واحد على الأقل للبدء بالمونتاج.');
        return;
    }

    isRenderingMontage = true;
    const btn = document.getElementById('btn_start_montage');
    const progWrap = document.getElementById('montage_render_progress_wrap');
    const progLabel = document.getElementById('montage_render_label');
    const progPct = document.getElementById('montage_render_pct');
    const progBar = document.getElementById('montage_render_bar');
    const statusBadge = document.getElementById('render_status_badge');
    const errBox = document.getElementById('montage_error_box');

    btn.disabled = true;
    btn.classList.add('opacity-60', 'cursor-not-allowed');
    if (errBox) errBox.classList.add('hidden');
    progWrap.classList.remove('hidden');
    progPct.innerText = '0%';
    progBar.style.width = '0%';
    document.getElementById('montage_output_box').classList.add('hidden');
    statusBadge.innerText = 'جاري الرندر بجودة عالية...';
    statusBadge.className = 'text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-indigo-100 text-indigo-700';

    const setProgress = (pct, labelHtml) => {
        const clamped = Math.max(0, Math.min(99, Math.round(pct)));
        progPct.innerText = clamped + '%';
        progBar.style.width = clamped + '%';
        if (labelHtml) progLabel.innerHTML = labelHtml;
    };

    try {
        const settings = getExportSettings();
        const previewCanvas = document.getElementById('montage_canvas');
        previewCanvas.width = settings.width;
        previewCanvas.height = settings.height;

        const h264Config = await findSupportedH264Config(settings.width, settings.height, settings.fps, settings.bitrate);
        let result = null;

        if (h264Config) {
            result = await exportWithWebCodecsMP4(settings, h264Config, previewCanvas, setProgress);
        } else {
            result = await exportWithMediaRecorderFallback(settings, previewCanvas, setProgress);
        }

        if (!result || !result.blob || result.blob.size === 0) {
            throw new Error('انتهى التصدير ولكن لم يتم إنتاج ملف فيديو صالح.');
        }

        renderedVideoBlob = result.blob;
        if (renderedVideoUrl) {
            try { URL.revokeObjectURL(renderedVideoUrl); } catch (_) {}
        }
        renderedVideoUrl = URL.createObjectURL(renderedVideoBlob);

        const vidEl = document.getElementById('montage_output_video');
        vidEl.src = renderedVideoUrl;
        vidEl.load();

        const dlBtn = document.getElementById('btn_download_montage');
        dlBtn.href = renderedVideoUrl;
        dlBtn.download = 'montage_' + Date.now() + '.' + result.ext;
        dlBtn.innerHTML = `<i class="fa-solid fa-download"></i><span>تحميل الفيديو (${result.ext.toUpperCase()})</span>`;

        document.getElementById('output_video_format').innerText = `${result.ext.toUpperCase()} • ${settings.quality}`;
        document.getElementById('output_video_size').innerText = (renderedVideoBlob.size / (1024 * 1024)).toFixed(2) + ' MB';

        const outputBox = document.getElementById('montage_output_box');
        outputBox.classList.remove('hidden');

        progPct.innerText = '100%';
        progBar.style.width = '100%';
        progWrap.classList.add('hidden');
        statusBadge.innerText = `اكتمل (${result.ext.toUpperCase()} ${settings.quality})`;
        statusBadge.className = 'text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-700';

        setTimeout(() => {
            outputBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }, 120);
    } catch (err) {
        console.error('Montage export error:', err);
        progWrap.classList.add('hidden');
        statusBadge.innerText = 'تعذر الإخراج';
        statusBadge.className = 'text-[10px] font-bold px-2.5 py-0.5 rounded-full bg-rose-100 text-rose-700';
        showMontageError((err && err.message) ? err.message : 'حدث خطأ أثناء إخراج الفيديو. يرجى المحاولة مرة أخرى.');
    } finally {
        btn.disabled = false;
        btn.classList.remove('opacity-60', 'cursor-not-allowed');
        isRenderingMontage = false;
    }
}

async function exportWithWebCodecsMP4(settings, h264Config, previewCanvas, setProgress) {
    const w = settings.width;
    const h = settings.height;
    const fps = settings.fps;
    const frameDurUs = Math.round(1_000_000 / fps);
    const transFrames = Math.round(0.5 * fps);

    // Check AAC support & optional background audio
    const audioInput = document.getElementById('bg_audio_input');
    let bgAudioBuf = null;
    let canEncodeAac = false;
    if (typeof AudioEncoder !== 'undefined') {
        try {
            const aacSupport = await AudioEncoder.isConfigSupported({
                codec: 'mp4a.40.2',
                sampleRate: 48000,
                numberOfChannels: 2,
                bitrate: 128000
            });
            canEncodeAac = !!(aacSupport && aacSupport.supported);
            if (canEncodeAac && audioInput && audioInput.files && audioInput.files[0]) {
                setProgress(2, '<i class="fa-solid fa-spinner fa-spin ml-1"></i> تجهيز الصوت الخلفي...');
                bgAudioBuf = await decodeAudioFromFileOrUrl(audioInput.files[0]);
            }
        } catch (e) {
            console.warn('Audio init skipped:', e);
        }
    }

    const hasPotentialAudio = canEncodeAac && (
        !!bgAudioBuf ||
        (settings.outroInfo.enabled && settings.preserveOutroAudio) ||
        (settings.preserveClipAudio && montageClips.some(c => c.type === 'video' && getEffectiveClipSpeed(c, settings.globalVideoSpeed) === 1))
    );

    const muxer = new Mp4Muxer.Muxer({
        target: new Mp4Muxer.ArrayBufferTarget(),
        video: { codec: 'avc', width: w, height: h },
        audio: hasPotentialAudio ? { codec: 'aac', numberOfChannels: 2, sampleRate: 48000 } : undefined,
        fastStart: 'in-memory',
        firstTimestampBehavior: 'offset'
    });

    let videoErr = null;
    const videoEncoder = new VideoEncoder({
        output: (chunk, meta) => muxer.addVideoChunk(chunk, meta),
        error: (e) => { videoErr = e; }
    });
    videoEncoder.configure(h264Config);

    const outCanvas = document.createElement('canvas'); outCanvas.width = w; outCanvas.height = h;
    const outCtx = outCanvas.getContext('2d');
    const prevCanvas = document.createElement('canvas'); prevCanvas.width = w; prevCanvas.height = h;
    const prevCtx = prevCanvas.getContext('2d');
    const currCanvas = document.createElement('canvas'); currCanvas.width = w; currCanvas.height = h;
    const currCtx = currCanvas.getContext('2d');
    const previewCtx = previewCanvas.getContext('2d');
    let hasPrev = false;

    let frameIdx = 0;
    const clipAudioSegments = [];
    let outroAudioSegment = null;

    const encodeFrame = async (sourceCanvas) => {
        if (videoErr) throw videoErr;
        while (videoEncoder.encodeQueueSize > 5) {
            await new Promise(r => setTimeout(r, 6));
        }
        const timestampUs = frameIdx * frameDurUs;
        const vf = new VideoFrame(sourceCanvas, { timestamp: timestampUs, duration: frameDurUs });
        try {
            videoEncoder.encode(vf, { keyFrame: frameIdx % (fps * 2) === 0 });
        } finally {
            vf.close();
        }
        previewCtx.drawImage(sourceCanvas, 0, 0, w, h);
        frameIdx++;
        if (frameIdx % 4 === 0) {
            await new Promise(r => setTimeout(r, 0));
        }
    };

    const savePrevSnapshot = () => {
        prevCtx.clearRect(0, 0, w, h);
        prevCtx.drawImage(currCanvas, 0, 0, w, h);
        hasPrev = true;
    };

    const encodeDeterministicVideo = async ({ url, startT, endT, speed, drawFrameFn, startPct, endPct, label }) => {
        const vid = await loadVideoForCapture(url, startT);
        if (!vid) return 0;
        const nativeDur = (vid.duration && isFinite(vid.duration) && vid.duration > 0) ? vid.duration : 6;
        const sT = Math.max(0, startT || 0);
        const eT = (endT !== null && endT > sT) ? Math.min(nativeDur, endT) : nativeDur;
        const spanSec = Math.max(0.5, eT - sT);
        const outDurSec = spanSec / speed;
        const totalOutFrames = Math.max(15, Math.round(outDurSec * fps));

        try {
            for (let f = 0; f < totalOutFrames; f++) {
                const p = f / totalOutFrames;
                const srcTime = Math.min(Math.max(0, eT - 0.015), sT + (f / fps) * speed);
                await seekVideoToTime(vid, srcTime);
                drawFrameFn(currCtx, vid, p);
                compositeWithTransition(outCtx, prevCanvas, currCanvas, hasPrev, w, h, settings.transition, f / transFrames);
                await encodeFrame(outCanvas);
                if (f % 4 === 0) {
                    setProgress(startPct + (endPct - startPct) * p, label);
                }
            }
            savePrevSnapshot();
            return outDurSec;
        } finally {
            try { vid.pause(); vid.removeAttribute('src'); vid.load(); } catch (_) {}
        }
    };

    const hasOutroVideo = !!(settings.outroInfo && settings.outroInfo.enabled && settings.outroInfo.url);
    const totalSteps = (settings.enableIntro ? 1 : 0) + montageClips.length + (hasOutroVideo ? 1 : 0);
    let stepCursor = 0;

    try {
        // 1. Optional Intro Scene
        if (settings.enableIntro) {
            const startPct = (stepCursor / totalSteps) * 90;
            const endPct = ((stepCursor + 1) / totalSteps) * 90;
            setProgress(startPct, '<i class="fa-solid fa-spinner fa-spin ml-1"></i> إنشاء مشهد المقدمة (Intro) بدقة Full HD...');
            const introFrames = Math.round(1.8 * fps);
            for (let f = 0; f < introFrames; f++) {
                const p = f / introFrames;
                drawIntroScene(currCtx, w, h, p, settings);
                outCtx.drawImage(currCanvas, 0, 0, w, h);
                await encodeFrame(outCanvas);
                if (f % 6 === 0) setProgress(startPct + (endPct - startPct) * p);
            }
            savePrevSnapshot();
            stepCursor++;
        }

        // 2. Main Media Clips
        for (let i = 0; i < montageClips.length; i++) {
            const clip = montageClips[i];
            const startPct = (stepCursor / totalSteps) * 90;
            const endPct = ((stepCursor + 1) / totalSteps) * 90;
            const label = `<i class="fa-solid fa-spinner fa-spin ml-1"></i> معالجة اللقطة ${i + 1} من ${montageClips.length} (${settings.quality})...`;
            setProgress(startPct, label);

            if (clip.type === 'image') {
                const img = await loadImagePromise(clip.url);
                if (img) {
                    const durSec = clip.duration || settings.defaultPhotoSec;
                    const nFrames = Math.max(15, Math.round(durSec * fps));
                    for (let f = 0; f < nFrames; f++) {
                        const p = f / nFrames;
                        renderClipSceneToCtx(currCtx, img, w, h, clip, settings, p);
                        compositeWithTransition(outCtx, prevCanvas, currCanvas, hasPrev, w, h, settings.transition, f / transFrames);
                        await encodeFrame(outCanvas);
                        if (f % 6 === 0) setProgress(startPct + (endPct - startPct) * p);
                    }
                    savePrevSnapshot();
                }
            } else {
                const speed = getEffectiveClipSpeed(clip, settings.globalVideoSpeed);
                const clipStartSec = frameIdx / fps;
                const sT = Math.max(0, clip.trimStart || 0);
                const renderedSec = await encodeDeterministicVideo({
                    url: clip.url,
                    startT: sT,
                    endT: clip.trimEnd,
                    speed,
                    drawFrameFn: (c, vid, p) => renderClipSceneToCtx(c, vid, w, h, clip, settings, p),
                    startPct,
                    endPct,
                    label
                });
                if (renderedSec > 0 && settings.preserveClipAudio && speed === 1) {
                    clipAudioSegments.push({
                        url: clip.url,
                        startSec: clipStartSec,
                        trimStart: sT,
                        durationSec: renderedSec
                    });
                }
            }
            stepCursor++;
        }

        // 3. Uploaded Custom Video Outro Scene
        if (hasOutroVideo) {
            const startPct = (stepCursor / totalSteps) * 90;
            const outroLabel = `<i class="fa-solid fa-spinner fa-spin ml-1"></i> دمج فيديو الخاتمة (Outro)...`;
            setProgress(startPct, outroLabel);
            const outroStartSec = frameIdx / fps;
            const outroDurSec = await encodeDeterministicVideo({
                url: settings.outroInfo.url,
                startT: 0,
                endT: null,
                speed: 1.0,
                drawFrameFn: (c, vid) => renderOutroVideoFrameToCtx(c, vid, w, h, settings),
                startPct,
                endPct: 92,
                label: outroLabel
            });
            if (outroDurSec > 0 && settings.preserveOutroAudio) {
                outroAudioSegment = {
                    url: settings.outroInfo.url,
                    startSec: outroStartSec,
                    durationSec: outroDurSec
                };
            }
        }

        if (frameIdx === 0) {
            throw new Error('لم يتمكن المتصفح من قراءة أي صورة أو فيديو لإنتاج الفيديو.');
        }

        // 4. Encode mixed AAC Audio Track matching exact video duration
        if (hasPotentialAudio) {
            setProgress(94, '<i class="fa-solid fa-spinner fa-spin ml-1"></i> دمج ومعالجة الصوت (AAC)...');
            const totalVideoSec = frameIdx / fps;
            const vol = (parseFloat(document.getElementById('audio_volume_range').value) || 80) / 100;
            const fadeOut = document.getElementById('audio_fadeout_chk').checked;
            await renderMixedAudioTrackForMp4({
                totalDurationSec: totalVideoSec,
                bgAudioBuf,
                clipAudioSegments,
                outroAudioSegment,
                bgVolume: vol,
                bgFadeOut: fadeOut,
                muxer
            });
        }

        setProgress(97, '<i class="fa-solid fa-spinner fa-spin ml-1"></i> إتمام وحفظ ملف MP4 عالي الجودة...');
        await videoEncoder.flush();
        videoEncoder.close();
        muxer.finalize();

        const blob = new Blob([muxer.target.buffer], { type: 'video/mp4' });
        return { blob, ext: 'mp4', mimeType: 'video/mp4' };
    } catch (e) {
        try { if (videoEncoder.state !== 'closed') videoEncoder.close(); } catch (_) {}
        throw e;
    }
}

// Fallback for older browsers without H.264 WebCodecs
async function exportWithMediaRecorderFallback(settings, previewCanvas, setProgress) {
    if (typeof MediaRecorder === 'undefined') {
        throw new Error('متصفحك لا يدعم تصدير الفيديو. يرجى استخدام Chrome أو Edge أو Safari الحديث.');
    }
    const w = settings.width;
    const h = settings.height;
    const fps = settings.fps;
    const ctx = previewCanvas.getContext('2d');
    const prevCanvas = document.createElement('canvas'); prevCanvas.width = w; prevCanvas.height = h;
    const prevCtx = prevCanvas.getContext('2d');
    const currCanvas = document.createElement('canvas'); currCanvas.width = w; currCanvas.height = h;
    const currCtx = currCanvas.getContext('2d');
    let hasPrev = false;

    ctx.fillStyle = '#000000';
    ctx.fillRect(0, 0, w, h);

    const stream = previewCanvas.captureStream(fps);
    const mimeCandidates = ['video/mp4;codecs=avc1', 'video/mp4', 'video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm'];
    const chosenMime = mimeCandidates.find(t => { try { return MediaRecorder.isTypeSupported(t); } catch (_) { return false; } }) || 'video/webm';

    let recorder;
    try {
        recorder = new MediaRecorder(stream, { mimeType: chosenMime, videoBitsPerSecond: settings.bitrate });
    } catch (_) {
        recorder = new MediaRecorder(stream);
    }

    const chunks = [];
    let stopDone = false;
    let resStop, rejStop;
    const stopPromise = new Promise((res, rej) => { resStop = res; rejStop = rej; });

    recorder.ondataavailable = (e) => { if (e.data && e.data.size > 0) chunks.push(e.data); };
    recorder.onstop = () => { if (!stopDone) { stopDone = true; resStop(); } };
    recorder.onerror = () => { if (!stopDone) { stopDone = true; rejStop(new Error('خطأ في MediaRecorder')); } };

    recorder.start(250);

    const requestFrame = () => {
        try {
            const vt = stream.getVideoTracks()[0];
            if (vt && typeof vt.requestFrame === 'function') vt.requestFrame();
        } catch (_) {}
    };

    const runRealTime = (durSec, drawFn) => new Promise((resolve) => {
        const durMs = Math.max(400, durSec * 1000);
        const start = performance.now();
        const tick = () => {
            const elapsed = performance.now() - start;
            const p = Math.min(1, elapsed / durMs);
            drawFn(currCtx, p);
            compositeWithTransition(ctx, prevCanvas, currCanvas, hasPrev, w, h, settings.transition, Math.min(1, elapsed / 500));
            requestFrame();
            if (elapsed >= durMs) {
                clearInterval(tid);
                prevCtx.clearRect(0, 0, w, h);
                prevCtx.drawImage(currCanvas, 0, 0, w, h);
                hasPrev = true;
                resolve();
            }
        };
        tick();
        const tid = setInterval(tick, Math.round(1000 / fps));
    });

    const playRealTimeVideo = async (url, startT, endT, speed, drawFn) => {
        const vid = await loadVideoForCapture(url, startT);
        if (!vid) return;
        const nat = vid.duration || 10;
        const sT = Math.max(0, startT || 0);
        const eT = (endT !== null && endT > sT) ? Math.min(nat, endT) : nat;
        const span = Math.max(0.5, eT - sT);
        const outSpan = span / speed;
        try { vid.playbackRate = speed; } catch (_) {}
        await vid.play().catch(() => {});
        await new Promise((resolve) => {
            const st = performance.now();
            const tid = setInterval(() => {
                if (vid.ended || vid.currentTime >= eT || (performance.now() - st) > (outSpan + 5) * 1000) {
                    clearInterval(tid);
                    prevCtx.clearRect(0, 0, w, h); prevCtx.drawImage(currCanvas, 0, 0, w, h); hasPrev = true;
                    try { vid.pause(); vid.removeAttribute('src'); vid.load(); } catch (_) {}
                    resolve();
                    return;
                }
                const p = Math.min(1, (vid.currentTime - sT) / span);
                drawFn(currCtx, vid, p);
                compositeWithTransition(ctx, prevCanvas, currCanvas, hasPrev, w, h, settings.transition, Math.min(1, (performance.now() - st) / 500));
                requestFrame();
            }, Math.round(1000 / fps));
        });
    };

    try {
        if (settings.enableIntro) {
            setProgress(5, '<i class="fa-solid fa-spinner fa-spin ml-1"></i> إنشاء المقدمة...');
            await runRealTime(1.8, (c, p) => drawIntroScene(c, w, h, p, settings));
        }
        for (let i = 0; i < montageClips.length; i++) {
            const clip = montageClips[i];
            setProgress(Math.round(((i + 1) / (montageClips.length + 1)) * 85), `<i class="fa-solid fa-spinner fa-spin ml-1"></i> معالجة اللقطة ${i + 1}...`);
            if (clip.type === 'image') {
                const img = await loadImagePromise(clip.url);
                if (img) await runRealTime(clip.duration || settings.defaultPhotoSec, (c, p) => renderClipSceneToCtx(c, img, w, h, clip, settings, p));
            } else {
                const speed = getEffectiveClipSpeed(clip, settings.globalVideoSpeed);
                await playRealTimeVideo(clip.url, clip.trimStart || 0, clip.trimEnd, speed, (c, vid, p) => renderClipSceneToCtx(c, vid, w, h, clip, settings, p));
            }
        }
        if (settings.outroInfo && settings.outroInfo.enabled && settings.outroInfo.url) {
            setProgress(90, '<i class="fa-solid fa-spinner fa-spin ml-1"></i> دمج فيديو الخاتمة (Outro)...');
            await playRealTimeVideo(settings.outroInfo.url, 0, null, 1.0, (c, vid) => renderOutroVideoFrameToCtx(c, vid, w, h, settings));
        }

        await new Promise(r => setTimeout(r, 200));
        if (recorder.state === 'recording') {
            try { recorder.requestData(); } catch (_) {}
            recorder.stop();
        }
        await Promise.race([stopPromise, new Promise((_, rej) => setTimeout(() => rej(new Error('انتهت مهلة معالجة الفيديو.')), 12000))]);
        const isMp4 = (recorder.mimeType || chosenMime).includes('mp4');
        const blob = new Blob(chunks, { type: (recorder.mimeType || chosenMime).split(';')[0] });
        return { blob, ext: isMp4 ? 'mp4' : 'webm', mimeType: blob.type };
    } finally {
        try { stream.getTracks().forEach(t => t.stop()); } catch (_) {}
    }
}

function sendMontageToSocial() {
    if (!renderedVideoBlob) return;
    const btn = document.getElementById('btn_send_to_social');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin ml-1"></i> جاري التجهيز...';

    const ext = renderedVideoBlob.type.includes('mp4') ? 'mp4' : 'webm';
    const fd = new FormData();
    fd.append('action', 'upload_media');
    fd.append('csrf_token', csrfToken);
    fd.append('file', renderedVideoBlob, 'montage_' + Date.now() + '.' + ext);

    fetch('social_ajax.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.media_id) {
                window.location.href = 'social_post_create.php?media_id=' + data.media_id;
            } else {
                alert(data.error || 'فشل رفع الفيديو للسوشيال ميديا');
                btn.disabled = false;
                btn.innerHTML = '<i class="fa-solid fa-share-nodes ml-1"></i> نشر في السوشيال ميديا';
            }
        });
}

document.addEventListener('DOMContentLoaded', () => {
    renderTimeline();
    updateCanvasDimensions();
});
</script>

<?php include_once __DIR__ . '/includes/footer.php'; ?>
