<?php
require_once __DIR__ . '/config/app.php';
requireLogin();
requireCompanyAccess();

if (!hasModule('treasury') && !hasModule('expenses')) {
    setFlash('error', 'هذه الميزة تتطلب تفعيل الخزنة أو المصروفات للشركة.');
    header('Location: dashboard.php');
    exit;
}

$currentUser = getCurrentUser();
$activeCompanyId = (int)$currentUser['active_company_id'];
$currency = $currentUser['currency'] ?? 'ج.م';
$db = getDBConnection();
ensureClientModuleTables();

// Handle POST Actions: Create / Edit / Toggle Client
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        die('خطأ في التحقق من صحة الطلب');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'create_client') {
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $countryCity = trim($_POST['country_city'] ?? '');
        $notes = trim($_POST['notes'] ?? '');

        // Optional first project / job right on client creation
        $firstProjectTitle = trim($_POST['project_title'] ?? '');
        $firstProjectAmount = (float)($_POST['agreed_amount'] ?? 0);
        $firstProjectCurrency = trim($_POST['project_currency'] ?? '$');
        $firstProjectDesc = trim($_POST['project_description'] ?? '');

        if (empty($name)) {
            setFlash('error', 'يرجى إدخال اسم العميل.');
        } else {
            $db->beginTransaction();
            try {
                $token = generateClientShareToken();
                $now = date('Y-m-d H:i:s');

                $ins = $db->prepare("
                    INSERT INTO clients (company_id, name, phone, email, country_city, notes, share_token, is_active, created_at)
                    VALUES (:cid, :name, :phone, :email, :cc, :notes, :tok, 1, :now)
                ");
                $ins->execute([
                    ':cid' => $activeCompanyId,
                    ':name' => $name,
                    ':phone' => $phone,
                    ':email' => $email,
                    ':cc' => $countryCity,
                    ':notes' => $notes,
                    ':tok' => $token,
                    ':now' => $now
                ]);
                $newClientId = (int)$db->lastInsertId();

                if (!empty($firstProjectTitle)) {
                    $insProj = $db->prepare("
                        INSERT INTO client_projects (company_id, client_id, title, description, agreed_amount, currency, status, start_date, created_at)
                        VALUES (:cid, :clid, :title, :desc, :amt, :curr, 'active', :sdate, :now)
                    ");
                    $insProj->execute([
                        ':cid' => $activeCompanyId,
                        ':clid' => $newClientId,
                        ':title' => $firstProjectTitle,
                        ':desc' => $firstProjectDesc,
                        ':amt' => max(0, $firstProjectAmount),
                        ':curr' => $firstProjectCurrency ?: '$',
                        ':sdate' => date('Y-m-d'),
                        ':now' => $now
                    ]);
                }

                $db->commit();
                setFlash('success', "تم إنشاء حساب وخزنة العميل ({$name}) بنجاح!");
                header('Location: client_view.php?id=' . $newClientId);
                exit;
            } catch (Exception $e) {
                $db->rollBack();
                setFlash('error', 'حدث خطأ: ' . $e->getMessage());
            }
        }
    } elseif ($action === 'update_client') {
        $clientId = (int)($_POST['client_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $countryCity = trim($_POST['country_city'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        if ($clientId > 0 && !empty($name)) {
            $upd = $db->prepare("
                UPDATE clients
                SET name = :name, phone = :phone, email = :email, country_city = :cc, notes = :notes, is_active = :act
                WHERE id = :id AND company_id = :cid
            ");
            $upd->execute([
                ':name' => $name,
                ':phone' => $phone,
                ':email' => $email,
                ':cc' => $countryCity,
                ':notes' => $notes,
                ':act' => $isActive,
                ':id' => $clientId,
                ':cid' => $activeCompanyId
            ]);
            setFlash('success', 'تم تحديث بيانات العميل بنجاح.');
            header('Location: clients.php');
            exit;
        }
    } elseif ($action === 'delete_client') {
        if (!canDeleteClients()) {
            setFlash('error', 'ليس لديك صلاحية حذف العملاء.');
            header('Location: clients.php');
            exit;
        }
        $delClientId = (int)($_POST['client_id'] ?? 0);
        try {
            $deleted = deleteClientAccount($activeCompanyId, $delClientId);
            setFlash('success', "تم حذف العميل ({$deleted['name']}) وجميع مشاريعه وحركاته بنجاح.");
        } catch (Exception $e) {
            setFlash('error', $e->getMessage());
        }
        header('Location: clients.php');
        exit;
    }
}

// Search & Filter
$search = trim($_GET['search'] ?? '');
$statusFilter = $_GET['status'] ?? 'active';

$sql = "SELECT * FROM clients WHERE company_id = :cid";
$params = [':cid' => $activeCompanyId];

if ($statusFilter === 'active') {
    $sql .= " AND is_active = 1";
} elseif ($statusFilter === 'inactive') {
    $sql .= " AND is_active = 0";
}

if (!empty($search)) {
    $sql .= " AND (name LIKE :s OR phone LIKE :s OR country_city LIKE :s)";
    $params[':s'] = "%{$search}%";
}
$sql .= " ORDER BY id DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$clients = $stmt->fetchAll();

// Preload balances, advances, projects, and summary per client cleanly without N+1 bottlenecks
$clientBalancesMap = [];
$clientAdvancesMap = [];
$balStmt = $db->prepare("SELECT client_id, currency, balance, advance_balance FROM client_safe_balances WHERE company_id = :cid");
$balStmt->execute([':cid' => $activeCompanyId]);
foreach ($balStmt->fetchAll() as $bRow) {
    $clientBalancesMap[(int)$bRow['client_id']][$bRow['currency']] = (float)$bRow['balance'];
    if ((float)$bRow['advance_balance'] > 0.001) {
        $clientAdvancesMap[(int)$bRow['client_id']][$bRow['currency']] = (float)$bRow['advance_balance'];
    }
}

$clientProjectsMap = [];
$projStmt = $db->prepare("SELECT * FROM client_projects WHERE company_id = :cid ORDER BY id DESC");
$projStmt->execute([':cid' => $activeCompanyId]);
foreach ($projStmt->fetchAll() as $pRow) {
    $clientProjectsMap[(int)$pRow['client_id']][] = $pRow;
}

// Compute received amounts per project & per client by currency
$clientDepositsMap = [];
$clientExpensesMap = [];
$projectReceivedMap = [];
$txAggStmt = $db->prepare("
    SELECT client_id, project_id, type, currency, COALESCE(SUM(amount), 0) as total
    FROM client_transactions
    WHERE company_id = :cid
    GROUP BY client_id, project_id, type, currency
");
$txAggStmt->execute([':cid' => $activeCompanyId]);
foreach ($txAggStmt->fetchAll() as $row) {
    $clid = (int)$row['client_id'];
    $pid = (int)($row['project_id'] ?? 0);
    $curr = $row['currency'];
    $amt = (float)$row['total'];
    if ($row['type'] === 'deposit') {
        $clientDepositsMap[$clid][$curr] = ($clientDepositsMap[$clid][$curr] ?? 0.0) + $amt;
        if ($pid > 0) {
            $projectReceivedMap[$pid][$curr] = ($projectReceivedMap[$pid][$curr] ?? 0.0) + $amt;
        }
    } else {
        $clientExpensesMap[$clid][$curr] = ($clientExpensesMap[$clid][$curr] ?? 0.0) + $amt;
    }
}

// Aggregate company-wide client metrics
$totalClientsCount = count($clients);
$totalSafeBalancesByCurr = [];
$totalAdvancesByCurr = [];
$totalRemainingByCurr = [];
$openProjectsCount = 0;

foreach ($clients as $c) {
    $clid = (int)$c['id'];
    foreach (($clientBalancesMap[$clid] ?? []) as $curr => $bal) {
        $totalSafeBalancesByCurr[$curr] = ($totalSafeBalancesByCurr[$curr] ?? 0.0) + $bal;
    }
    foreach (($clientAdvancesMap[$clid] ?? []) as $curr => $adv) {
        $totalAdvancesByCurr[$curr] = ($totalAdvancesByCurr[$curr] ?? 0.0) + $adv;
    }
    foreach (($clientProjectsMap[$clid] ?? []) as $proj) {
        if ($proj['status'] === 'active' || $proj['status'] === 'pending') {
            $openProjectsCount++;
        }
        if ($proj['status'] !== 'cancelled' && (float)$proj['agreed_amount'] > 0) {
            $pCurr = $proj['currency'];
            $received = $projectReceivedMap[(int)$proj['id']][$pCurr] ?? 0.0;
            $rem = (float)$proj['agreed_amount'] - $received;
            if ($rem > 0) {
                $totalRemainingByCurr[$pCurr] = ($totalRemainingByCurr[$pCurr] ?? 0.0) + $rem;
            }
        }
    }
}

$pageTitle = 'العملاء وخزائن المشاريع';
require_once __DIR__ . '/includes/header.php';
?>

<div class="space-y-6">
    <!-- Page Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-black text-slate-900 flex items-center gap-2">
                <span class="w-10 h-10 rounded-2xl bg-indigo-600 text-white flex items-center justify-center text-lg shadow-md">
                    <i class="fa-solid fa-briefcase"></i>
                </span>
                العملاء وخزائن المشاريع والشحنات
            </h1>
            <p class="text-xs text-slate-500 mt-1">
                خزنة مستقلة متعددة العملات لكل عميل، متابعة الحاويات والشغل والمبالغ المتبقية، إرفاق إيصالات التحويل، والتصدير كإكسيل أو رابط
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button onclick="openModal('create-client-modal')" class="inline-flex items-center bg-indigo-600 hover:bg-indigo-700 text-white font-bold px-4 py-2.5 rounded-xl shadow-md shadow-indigo-600/20 transition text-xs sm:text-sm">
                <i class="fa-solid fa-user-plus ml-2"></i>
                إضافة عميل وشغل جديد
            </button>
        </div>
    </div>

    <!-- Summary KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-xs flex items-center justify-between">
            <div>
                <p class="text-xs font-bold text-slate-500">إجمالي العملاء</p>
                <p class="text-2xl font-black text-slate-900 mt-1"><?= $totalClientsCount ?></p>
                <span class="text-[11px] text-indigo-600 font-semibold">لكل عميل خزنة مستقلة</span>
            </div>
            <div class="w-12 h-12 rounded-xl bg-indigo-50 text-indigo-600 flex items-center justify-center text-xl">
                <i class="fa-solid fa-users"></i>
            </div>
        </div>

        <div class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-xs flex items-center justify-between">
            <div>
                <p class="text-xs font-bold text-slate-500">الشغل والمشاريع المفتوحة</p>
                <p class="text-2xl font-black text-amber-600 mt-1"><?= $openProjectsCount ?></p>
                <span class="text-[11px] text-slate-400">حاويات / مصانع قيد التنفيذ</span>
            </div>
            <div class="w-12 h-12 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center text-xl">
                <i class="fa-solid fa-ship"></i>
            </div>
        </div>

        <div class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-xs flex items-center justify-between">
            <div class="min-w-0 flex-1">
                <p class="text-xs font-bold text-slate-500">إجمالي أرصدة خزائن العملاء</p>
                <div class="mt-1.5 flex flex-wrap gap-1.5">
                    <?php if (empty($totalSafeBalancesByCurr)): ?>
                        <span class="text-lg font-black text-emerald-600">0.00 $</span>
                    <?php else: ?>
                        <?php foreach ($totalSafeBalancesByCurr as $c => $bal): ?>
                            <span class="text-xs font-black px-2 py-0.5 rounded-lg border dir-ltr <?= $bal >= 0 ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-rose-50 text-rose-700 border-rose-200' ?>">
                                <?= formatMoney($bal, $c) ?>
                            </span>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="w-12 h-12 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-xl shrink-0 mr-2">
                <i class="fa-solid fa-vault"></i>
            </div>
        </div>

        <div class="bg-white rounded-2xl p-5 border border-slate-200/80 shadow-xs flex items-center justify-between">
            <div class="min-w-0 flex-1">
                <p class="text-xs font-bold text-slate-500">بند سلفيات العملاء (مستحق)</p>
                <div class="mt-1.5 flex flex-wrap gap-1.5">
                    <?php if (empty($totalAdvancesByCurr)): ?>
                        <span class="text-sm font-black text-slate-400">0.00 (لا توجد سلفيات)</span>
                    <?php else: ?>
                        <?php foreach ($totalAdvancesByCurr as $c => $adv): ?>
                            <span class="text-xs font-black px-2 py-0.5 rounded-lg bg-amber-100 text-rose-700 border border-amber-300 dir-ltr">
                                <?= formatMoney($adv, $c) ?>
                            </span>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="w-12 h-12 rounded-xl bg-amber-50 text-amber-600 flex items-center justify-center text-xl shrink-0 mr-2">
                <i class="fa-solid fa-hand-holding-dollar"></i>
            </div>
        </div>
    </div>

    <!-- Search & Filter -->
    <div class="bg-white rounded-2xl p-4 border border-slate-200/80 shadow-xs">
        <form method="GET" action="clients.php" class="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end text-xs">
            <div class="sm:col-span-2">
                <label class="block font-bold text-slate-700 mb-1">بحث عن عميل</label>
                <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="اسم العميل، رقم الهاتف، أو الدولة..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5 focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
            </div>
            <div>
                <label class="block font-bold text-slate-700 mb-1">حالة الحساب</label>
                <select name="status" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2.5 focus:bg-white focus:outline-none">
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>العملاء النشطين فقط</option>
                    <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>جميع العملاء</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>المؤرشفين / الموقوفين</option>
                </select>
            </div>
            <div class="flex gap-2">
                <button type="submit" class="flex-1 bg-slate-800 hover:bg-slate-900 text-white font-bold py-2.5 px-4 rounded-xl transition">
                    <i class="fa-solid fa-magnifying-glass ml-1"></i> بحث
                </button>
                <a href="clients.php" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold py-2.5 px-3 rounded-xl transition">إلغاء</a>
            </div>
        </form>
    </div>

    <!-- Clients Cards Grid -->
    <?php if (empty($clients)): ?>
        <div class="bg-white rounded-3xl border border-slate-200 p-10 text-center">
            <div class="w-16 h-16 rounded-2xl bg-indigo-50 text-indigo-600 mx-auto flex items-center justify-center text-3xl mb-4">
                <i class="fa-solid fa-briefcase"></i>
            </div>
            <h3 class="text-lg font-black text-slate-800">لا يوجد عملاء مضافين حتى الآن</h3>
            <p class="text-xs text-slate-500 mt-1 max-w-md mx-auto">
                أضف أول عميل وأنشئ له الشغل أو الحاوية الخاصة به لبدء استقبال التحويلات وإيداعها في خزنته ومتابعة المصروفات وإصدار الفواتير.
            </p>
            <button onclick="openModal('create-client-modal')" class="mt-5 inline-flex items-center bg-indigo-600 hover:bg-indigo-700 text-white font-bold px-5 py-2.5 rounded-xl shadow-md text-xs">
                <i class="fa-solid fa-user-plus ml-2"></i> إضافة أول عميل الآن
            </button>
        </div>
    <?php else: ?>
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-5">
            <?php foreach ($clients as $c):
                $clid = (int)$c['id'];
                $cBalances = $clientBalancesMap[$clid] ?? [];
                $cProjects = $clientProjectsMap[$clid] ?? [];
                $publicLink = getClientPublicUrl($c);

                // Calculate remaining due across projects for this client
                $remByCurr = [];
                foreach ($cProjects as $proj) {
                    if ($proj['status'] !== 'cancelled' && (float)$proj['agreed_amount'] > 0) {
                        $pCurr = $proj['currency'];
                        $rec = $projectReceivedMap[(int)$proj['id']][$pCurr] ?? 0.0;
                        $diff = (float)$proj['agreed_amount'] - $rec;
                        if ($diff > 0) {
                            $remByCurr[$pCurr] = ($remByCurr[$pCurr] ?? 0.0) + $diff;
                        }
                    }
                }
            ?>
                <div class="bg-white rounded-3xl border border-slate-200/80 shadow-xs hover:shadow-md transition flex flex-col justify-between overflow-hidden">
                    <div class="p-5 space-y-4">
                        <!-- Top Row: Client Info -->
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex items-center gap-3 min-w-0">
                                <div class="w-12 h-12 rounded-2xl bg-gradient-to-tr from-indigo-600 to-blue-500 text-white flex items-center justify-center font-black text-lg shrink-0 shadow-sm">
                                    <?= mb_substr($c['name'], 0, 1) ?>
                                </div>
                                <div class="min-w-0">
                                    <a href="client_view.php?id=<?= $clid ?>" class="font-black text-slate-900 hover:text-indigo-600 text-base truncate block transition">
                                        <?= htmlspecialchars($c['name']) ?>
                                    </a>
                                    <div class="flex flex-wrap items-center gap-2 text-[11px] text-slate-500 mt-0.5">
                                        <?php if (!empty($c['phone'])): ?>
                                            <span><i class="fa-solid fa-phone ml-1 text-slate-400"></i><?= htmlspecialchars($c['phone']) ?></span>
                                        <?php endif; ?>
                                        <?php if (!empty($c['country_city'])): ?>
                                            <span><i class="fa-solid fa-location-dot ml-1 text-slate-400"></i><?= htmlspecialchars($c['country_city']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <div class="flex items-center gap-1">
                                <button type="button" onclick='openEditClientModal(<?= json_encode($c, JSON_UNESCAPED_UNICODE) ?>)' class="p-1.5 text-slate-400 hover:text-indigo-600 rounded-lg hover:bg-slate-100" title="تعديل بيانات العميل">
                                    <i class="fa-solid fa-pen-to-square"></i>
                                </button>
                                <?php if (canDeleteClients()): ?>
                                    <form action="clients.php" method="POST" class="inline" onsubmit="return confirm('هل أنت متأكد من حذف العميل (<?= htmlspecialchars(addslashes($c['name'])) ?>) وجميع مشاريعه وحركاته نهائياً؟');">
                                        <?= getCSRFInput() ?>
                                        <input type="hidden" name="action" value="delete_client">
                                        <input type="hidden" name="client_id" value="<?= $clid ?>">
                                        <button type="submit" class="p-1.5 text-slate-400 hover:text-rose-600 rounded-lg hover:bg-rose-50 transition" title="حذف العميل">
                                            <i class="fa-solid fa-trash"></i>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Client Safe Balances -->
                        <div class="bg-slate-50 rounded-2xl p-3.5 border border-slate-200/60">
                            <div class="flex items-center justify-between mb-2">
                                <span class="text-[11px] font-bold text-slate-500 flex items-center">
                                    <i class="fa-solid fa-vault ml-1.5 text-emerald-600"></i> رصيد خزنة العميل:
                                </span>
                                <span class="text-[10px] text-slate-400"><?= count($cProjects) ?> مشروع / شغل</span>
                            </div>
                            <div class="flex flex-wrap gap-1.5">
                                <?php if (empty($cBalances)): ?>
                                    <span class="text-xs font-bold text-slate-400">0.00 (لم يتم إيداع مبالغ بعد)</span>
                                <?php else: ?>
                                    <?php foreach ($cBalances as $curr => $bal): ?>
                                        <span class="inline-flex items-center px-2.5 py-1 rounded-xl text-xs font-black border dir-ltr bg-emerald-50 text-emerald-700 border-emerald-200">
                                            <?= formatMoney($bal, $curr) ?>
                                        </span>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($clientAdvancesMap[$clid])): ?>
                                <div class="mt-2 pt-2 border-t border-slate-200/70 flex flex-wrap items-center gap-1.5">
                                    <span class="text-[10px] font-black text-amber-800">بند سلفيات العميل:</span>
                                    <?php foreach ($clientAdvancesMap[$clid] as $aCurr => $aVal): ?>
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-lg text-[11px] font-black bg-amber-100 text-rose-700 border border-amber-300 dir-ltr">
                                            <?= formatMoney($aVal, $aCurr) ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Projects Preview & Remaining Due -->
                        <?php if (!empty($cProjects)): ?>
                            <div class="space-y-2">
                                <span class="text-[11px] font-bold text-slate-500 block">أحدث الأعمال / الشحنات:</span>
                                <?php foreach (array_slice($cProjects, 0, 2) as $proj):
                                    $pAgreed = (float)$proj['agreed_amount'];
                                    $pCurr = $proj['currency'];
                                    $pRec = $projectReceivedMap[(int)$proj['id']][$pCurr] ?? 0.0;
                                    $pRem = $pAgreed - $pRec;
                                ?>
                                    <div class="p-2.5 rounded-xl border border-slate-100 bg-white flex items-center justify-between gap-2 text-xs">
                                        <span class="font-bold text-slate-700 truncate"><?= htmlspecialchars($proj['title']) ?></span>
                                        <?php if ($pAgreed > 0): ?>
                                            <?php if ($pRem > 0.01): ?>
                                                <span class="shrink-0 text-[10px] font-black px-2 py-0.5 rounded-full bg-orange-50 text-orange-700 border border-orange-200 dir-ltr">
                                                    ناقص: <?= formatMoney($pRem, $pCurr) ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="shrink-0 text-[10px] font-black px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                    مسدد ✓
                                                </span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="p-2.5 rounded-xl border border-dashed border-slate-200 text-center text-[11px] text-slate-400">
                                لم يتم إضافة مشاريع أو حاويات لهذا العميل بعد
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Actions Footer -->
                    <div class="px-5 py-3.5 bg-slate-50 border-t border-slate-100 flex flex-wrap items-center justify-between gap-2">
                        <a href="client_view.php?id=<?= $clid ?>" class="flex-1 text-center bg-indigo-600 hover:bg-indigo-700 text-white font-bold px-3 py-2 rounded-xl text-xs transition shadow-xs">
                            <i class="fa-solid fa-folder-open ml-1"></i> فتح الخزنة والشغل
                        </a>
                        <a href="export_client.php?id=<?= $clid ?>&scope=expenses" class="bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-bold px-2.5 py-2 rounded-xl text-xs transition" title="تصدير مصاريف العميل كملف Excel">
                            <i class="fa-solid fa-file-excel"></i>
                        </a>
                        <button type="button" onclick="copyShareUrl('<?= htmlspecialchars($publicLink, ENT_QUOTES) ?>')" class="bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 font-bold px-2.5 py-2 rounded-xl text-xs transition" title="نسخ رابط كشف حساب ومصاريف العميل">
                            <i class="fa-solid fa-link"></i>
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<!-- CREATE CLIENT & FIRST PROJECT MODAL -->
<div id="create-client-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
    <div class="modal-backdrop fixed inset-0"></div>
    <div class="relative bg-white rounded-3xl shadow-2xl max-w-lg w-full p-6 modal-animate-enter z-10 border border-slate-100 my-auto max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
            <div class="flex items-center gap-2">
                <div class="w-9 h-9 rounded-xl bg-indigo-100 text-indigo-600 flex items-center justify-center">
                    <i class="fa-solid fa-user-plus"></i>
                </div>
                <h3 class="font-black text-slate-800 text-lg">إضافة عميل جديد مع خزنته</h3>
            </div>
            <button onclick="closeModal('create-client-modal')" class="text-slate-400 hover:text-slate-600 text-lg">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form action="clients.php" method="POST" class="space-y-4">
            <?= getCSRFInput() ?>
            <input type="hidden" name="action" value="create_client">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-slate-700 mb-1">اسم العميل / التاجر <span class="text-red-500">*</span></label>
                    <input type="text" name="name" required placeholder="مثال: شركة النور للتجارة / أ. محمد أحمد" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:ring-2 focus:ring-indigo-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">رقم الهاتف / الواتساب</label>
                    <input type="text" name="phone" placeholder="01xxxxxxxxx" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">الدولة / المدينة</label>
                    <input type="text" name="country_city" placeholder="مصر - القاهرة / السعودية..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <!-- First Project / Work Order -->
            <div class="p-4 rounded-2xl bg-indigo-50/70 border border-indigo-200/80 space-y-3">
                <p class="text-xs font-black text-indigo-900 flex items-center">
                    <i class="fa-solid fa-ship ml-1.5 text-indigo-600"></i>
                    الشغل / الحاوية المطلوب تنفيذها للعميل (اختياري الآن)
                </p>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">اسم الشغل / المشروع / الشحنة</label>
                    <input type="text" name="project_title" placeholder="مثال: حجز وشحن حاوية 40 قدم - أجهزة كهربائية" class="w-full bg-white border border-indigo-200 rounded-xl px-3 py-2 text-xs focus:ring-2 focus:ring-indigo-500 focus:outline-none">
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block text-[11px] font-bold text-slate-700 mb-1">قيمة الشغل المتفق عليها</label>
                        <input type="number" step="0.01" min="0" name="agreed_amount" placeholder="مثال: 4000" class="w-full bg-white border border-indigo-200 rounded-xl px-3 py-2 text-xs font-bold focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-slate-700 mb-1">العملة</label>
                        <select name="project_currency" class="w-full bg-white border border-indigo-200 rounded-xl px-2.5 py-2 text-xs font-bold focus:outline-none">
                            <?php foreach (getSupportedCurrencies() as $cCode => $cLabel): ?>
                                <option value="<?= $cCode ?>" <?= $cCode === '$' ? 'selected' : '' ?>><?= htmlspecialchars($cLabel) ?> (<?= htmlspecialchars($cCode) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">تفاصيل إضافية للشغل</label>
                    <input type="text" name="project_description" placeholder="اسم المصنع، مواصفات البضاعة، ميناء الوصول..." class="w-full bg-white border border-indigo-200 rounded-xl px-3 py-2 text-xs focus:outline-none">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">ملاحظات عن العميل</label>
                <textarea name="notes" rows="2" placeholder="أي ملاحظات..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none"></textarea>
            </div>

            <div class="flex items-center space-x-2 space-x-reverse pt-2">
                <button type="submit" class="flex-1 bg-indigo-600 hover:bg-indigo-700 text-white font-bold py-2.5 px-4 rounded-xl shadow-md transition text-xs">
                    حفظ وفتح خزنة العميل
                </button>
                <button type="button" onclick="closeModal('create-client-modal')" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold py-2.5 px-4 rounded-xl transition text-xs">
                    إلغاء
                </button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT CLIENT MODAL -->
<div id="edit-client-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
    <div class="modal-backdrop fixed inset-0"></div>
    <div class="relative bg-white rounded-3xl shadow-2xl max-w-md w-full p-6 modal-animate-enter z-10 border border-slate-100">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
            <h3 class="font-black text-slate-800 text-lg">تعديل بيانات العميل</h3>
            <button onclick="closeModal('edit-client-modal')" class="text-slate-400 hover:text-slate-600 text-lg">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form action="clients.php" method="POST" class="space-y-4">
            <?= getCSRFInput() ?>
            <input type="hidden" name="action" value="update_client">
            <input type="hidden" name="client_id" id="edit_client_id">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">اسم العميل <span class="text-red-500">*</span></label>
                <input type="text" name="name" id="edit_client_name" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">الهاتف</label>
                    <input type="text" name="phone" id="edit_client_phone" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">الدولة / المدينة</label>
                    <input type="text" name="country_city" id="edit_client_cc" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">ملاحظات</label>
                <textarea name="notes" id="edit_client_notes" rows="2" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none"></textarea>
            </div>

            <div class="flex items-center space-x-2 space-x-reverse">
                <input type="checkbox" name="is_active" id="edit_client_active" value="1" class="rounded text-indigo-600 w-4 h-4">
                <label for="edit_client_active" class="text-xs font-bold text-slate-700">حساب نشط</label>
            </div>

            <div class="flex items-center space-x-2 space-x-reverse pt-2">
                <button type="submit" class="flex-1 bg-indigo-600 hover:bg-indigo-700 text-white font-bold py-2.5 px-4 rounded-xl shadow-md transition text-xs">حفظ التعديلات</button>
                <button type="button" onclick="closeModal('edit-client-modal')" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold py-2.5 px-4 rounded-xl transition text-xs">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<script>
function openEditClientModal(c) {
    document.getElementById('edit_client_id').value = c.id;
    document.getElementById('edit_client_name').value = c.name || '';
    document.getElementById('edit_client_phone').value = c.phone || '';
    document.getElementById('edit_client_cc').value = c.country_city || '';
    document.getElementById('edit_client_notes').value = c.notes || '';
    document.getElementById('edit_client_active').checked = parseInt(c.is_active) === 1;
    openModal('edit-client-modal');
}

function copyShareUrl(url) {
    if (navigator.clipboard) {
        navigator.clipboard.writeText(url).then(() => {
            alert('تم نسخ رابط كشف حساب ومصاريف العميل بنجاح! يمكنك إرساله للعميل الآن.');
        });
    } else {
        prompt('انسخ الرابط التالي:', url);
    }
}
</script>

<?php include_once __DIR__ . '/includes/footer.php'; ?>
