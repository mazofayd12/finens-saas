<?php
require_once __DIR__ . '/config/app.php';
ensureClientModuleTables();

$db = getDBConnection();
$token = trim($_GET['token'] ?? '');
$projectId = !empty($_GET['project_id']) ? (int)$_GET['project_id'] : 0;

$client = null;
if (!empty($token)) {
    $stmt = $db->prepare("
        SELECT cl.*, co.name as company_name, co.phone as company_phone, co.logo as company_logo
        FROM clients cl
        JOIN companies co ON cl.company_id = co.id
        WHERE cl.share_token = :tok
        LIMIT 1
    ");
    $stmt->execute([':tok' => $token]);
    $client = $stmt->fetch();
}

if (!$client) {
    $error = 'عذراً، رابط كشف الحساب غير صالح أو تم تحديثه من قبل الشركة.';
} else {
    $clid = (int)$client['id'];
    $cid = (int)$client['company_id'];

    $balances = getClientSafeBalances($clid);
    $advances = getClientAdvanceBalances($clid);

    $pSql = "SELECT * FROM client_projects WHERE client_id = :clid AND company_id = :cid";
    $pParams = [':clid' => $clid, ':cid' => $cid];
    if ($projectId > 0) {
        $pSql .= " AND id = :pid";
        $pParams[':pid'] = $projectId;
    }
    $pSql .= " ORDER BY id DESC";
    $pStmt = $db->prepare($pSql);
    $pStmt->execute($pParams);
    $projects = $pStmt->fetchAll();

    // Stats per project
    $aggStmt = $db->prepare("
        SELECT project_id, type, currency, COALESCE(SUM(amount), 0) as total
        FROM client_transactions
        WHERE client_id = :clid AND company_id = :cid
        GROUP BY project_id, type, currency
    ");
    $aggStmt->execute([':clid' => $clid, ':cid' => $cid]);
    $projStats = [];
    foreach ($aggStmt->fetchAll() as $agg) {
        $pid = (int)($agg['project_id'] ?? 0);
        if ($agg['type'] === 'deposit') {
            $projStats[$pid]['deposits'][$agg['currency']] = ($projStats[$pid]['deposits'][$agg['currency']] ?? 0.0) + (float)$agg['total'];
        } else {
            $projStats[$pid]['expenses'][$agg['currency']] = ($projStats[$pid]['expenses'][$agg['currency']] ?? 0.0) + (float)$agg['total'];
        }
    }

    // Transactions
    $txSql = "
        SELECT ct.*, cp.title as project_title, r.receipt_number
        FROM client_transactions ct
        LEFT JOIN client_projects cp ON ct.project_id = cp.id
        LEFT JOIN receipts r ON ct.receipt_id = r.id
        WHERE ct.client_id = :clid AND ct.company_id = :cid
    ";
    $txParams = [':clid' => $clid, ':cid' => $cid];
    if ($projectId > 0) {
        $txSql .= " AND ct.project_id = :pid";
        $txParams[':pid'] = $projectId;
    }
    $txSql .= " ORDER BY ct.transaction_date DESC, ct.id DESC";
    $txStmt = $db->prepare($txSql);
    $txStmt->execute($txParams);
    $transactions = $txStmt->fetchAll();

    $expenses = array_values(array_filter($transactions, fn($t) => $t['type'] === 'expense'));
    $deposits = array_values(array_filter($transactions, fn($t) => $t['type'] === 'deposit'));
}

$pageTitle = $client ? ("كشف حساب العميل: " . $client['name']) : "كشف حساب عميل";
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <?php if ($client): ?>
    <meta property="og:title" content="كشف حساب ومصاريف العميل: <?= htmlspecialchars($client['name']) ?> - <?= htmlspecialchars($client['company_name']) ?>">
    <meta property="og:description" content="متابعة أرصدة الخزنة، المشاريع والحاويات، التحويلات المستلمة، وتفاصيل المصروفات والفواتير مباشرة.">
    <?php endif; ?>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        body { font-family: 'Cairo', sans-serif; background: #f8fafc; }
        .dir-ltr { direction: ltr; unicode-bidi: embed; }
        @media print { .no-print { display: none !important; } body { background: #fff; } }
    </style>
</head>
<body class="min-h-screen py-6 px-3 sm:px-6">
    <?php if (!empty($error)): ?>
        <div class="max-w-md mx-auto mt-16 bg-white rounded-3xl shadow-xl p-8 text-center border border-slate-200">
            <div class="w-16 h-16 rounded-2xl bg-rose-50 text-rose-500 mx-auto flex items-center justify-center text-3xl mb-4">
                <i class="fa-solid fa-link-slash"></i>
            </div>
            <h1 class="text-xl font-black text-slate-800">رابط غير صالح</h1>
            <p class="text-xs text-slate-500 mt-2"><?= htmlspecialchars($error) ?></p>
        </div>
    <?php else: ?>
        <div class="max-w-5xl mx-auto space-y-6">
            <!-- Company & Client Banner -->
            <div class="bg-white rounded-3xl p-5 sm:p-7 border border-slate-200 shadow-sm flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div class="flex items-center gap-4">
                    <?php if (!empty($client['company_logo']) && file_exists(APP_PATH . '/' . $client['company_logo'])): ?>
                        <img src="<?= htmlspecialchars($client['company_logo']) ?>" alt="شعار الشركة" class="w-16 h-16 rounded-2xl object-contain bg-slate-50 p-1.5 border border-slate-200 shrink-0">
                    <?php else: ?>
                        <div class="w-14 h-14 rounded-2xl bg-indigo-600 text-white flex items-center justify-center text-2xl shrink-0">
                            <i class="fa-solid fa-building"></i>
                        </div>
                    <?php endif; ?>
                    <div>
                        <span class="text-xs font-bold text-indigo-600 block"><?= htmlspecialchars($client['company_name']) ?></span>
                        <h1 class="text-xl sm:text-2xl font-black text-slate-900 mt-0.5">كشف حساب العميل: <?= htmlspecialchars($client['name']) ?></h1>
                        <div class="flex flex-wrap gap-3 text-xs text-slate-500 mt-1">
                            <?php if (!empty($client['phone'])): ?>
                                <span><i class="fa-solid fa-phone ml-1"></i><?= htmlspecialchars($client['phone']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($client['country_city'])): ?>
                                <span><i class="fa-solid fa-location-dot ml-1"></i><?= htmlspecialchars($client['country_city']) ?></span>
                            <?php endif; ?>
                            <span><i class="fa-regular fa-clock ml-1"></i>محدث بتاريخ <?= date('Y-m-d') ?></span>
                        </div>
                    </div>
                </div>

                <div class="no-print flex flex-wrap gap-2">
                    <a href="export_client.php?token=<?= urlencode($token) ?>&scope=expenses<?= $projectId ? '&project_id=' . $projectId : '' ?>" class="inline-flex items-center bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-4 py-2.5 rounded-xl text-xs shadow-sm transition">
                        <i class="fa-solid fa-file-excel ml-1.5"></i> تحميل المصاريف Excel
                    </a>
                    <button onclick="window.print()" class="inline-flex items-center bg-slate-800 hover:bg-slate-900 text-white font-bold px-4 py-2.5 rounded-xl text-xs shadow-sm transition">
                        <i class="fa-solid fa-print ml-1.5"></i> طباعة الكشف
                    </button>
                </div>
            </div>

            <!-- Safe Balances & Advances -->
            <?php
            $activePublicAdvances = array_filter($advances, fn($a) => $a > 0.001);
            if (!empty($activePublicAdvances)):
            ?>
                <div class="p-4 rounded-2xl bg-amber-50 border border-amber-300 shadow-xs flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div>
                        <span class="font-black text-amber-950 text-sm block">بند سلفيات العميل (مبالغ مصروفة بالزيادة عن الخزنة)</span>
                        <span class="text-xs text-amber-800">مبالغ تم دفعها لحسابكم وهي مستحقة السداد وتُخصم تلقائياً من التحويلات القادمة.</span>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <?php foreach ($activePublicAdvances as $aCurr => $aAmt): ?>
                            <span class="px-3 py-1.5 rounded-xl bg-white border border-amber-400 font-black text-rose-700 dir-ltr text-sm">
                                <?= formatMoney($aAmt, $aCurr) ?>
                            </span>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <?php if (empty($balances)): ?>
                    <div class="bg-white rounded-2xl p-5 border border-slate-200">
                        <span class="text-xs font-bold text-slate-500 block">رصيد خزنة العميل</span>
                        <span class="text-2xl font-black text-slate-800 mt-1 block">0.00</span>
                    </div>
                <?php else: ?>
                    <?php foreach ($balances as $curr => $bal):
                        $aBal = $advances[$curr] ?? 0.00;
                    ?>
                        <div class="bg-white rounded-2xl p-5 border <?= $aBal > 0.001 ? 'border-amber-300' : 'border-emerald-200' ?> shadow-xs">
                            <span class="text-xs font-bold text-slate-500 block">الرصيد الحالي بخزنة العميل (<?= htmlspecialchars($curr) ?>)</span>
                            <span class="text-2xl font-black mt-1 block dir-ltr text-right text-emerald-600">
                                <?= formatMoney($bal, $curr) ?>
                            </span>
                            <?php if ($aBal > 0.001): ?>
                                <div class="mt-2 pt-2 border-t border-slate-100 flex items-center justify-between text-xs">
                                    <span class="font-bold text-amber-900">بند سلفيات العميل:</span>
                                    <span class="font-black text-rose-700 dir-ltr"><?= formatMoney($aBal, $curr) ?></span>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <!-- Projects Summary -->
            <?php if (!empty($projects)): ?>
            <div class="space-y-3">
                <h2 class="text-base font-black text-slate-800 flex items-center">
                    <i class="fa-solid fa-ship ml-2 text-indigo-600"></i>
                    المشاريع والحاويات والأعمال
                </h2>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <?php foreach ($projects as $p):
                        $pid = (int)$p['id'];
                        $pCurr = $p['currency'];
                        $agreed = (float)$p['agreed_amount'];
                        $rec = $projStats[$pid]['deposits'][$pCurr] ?? 0.0;
                        $spent = $projStats[$pid]['expenses'][$pCurr] ?? 0.0;
                        $rem = $agreed - $rec;
                        $progress = $agreed > 0 ? min(100, round(($rec / $agreed) * 100)) : 0;
                    ?>
                        <div class="bg-white rounded-2xl p-5 border border-slate-200 shadow-xs space-y-3">
                            <div>
                                <h3 class="font-black text-slate-900 text-base"><?= htmlspecialchars($p['title']) ?></h3>
                                <?php if (!empty($p['description'])): ?>
                                    <p class="text-xs text-slate-500 mt-0.5"><?= htmlspecialchars($p['description']) ?></p>
                                <?php endif; ?>
                            </div>
                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2 text-xs">
                                <div class="bg-slate-50 p-2.5 rounded-xl border border-slate-200">
                                    <span class="text-[10px] text-slate-500 block">القيمة المطلوبة</span>
                                    <span class="font-black text-slate-900 dir-ltr inline-block"><?= formatMoney($agreed, $pCurr) ?></span>
                                </div>
                                <div class="bg-emerald-50 p-2.5 rounded-xl border border-emerald-200">
                                    <span class="text-[10px] text-emerald-700 block">تم استلامه</span>
                                    <span class="font-black text-emerald-700 dir-ltr inline-block"><?= formatMoney($rec, $pCurr) ?></span>
                                </div>
                                <div class="<?= $rem > 0.01 ? 'bg-orange-50 border-orange-200' : 'bg-emerald-50 border-emerald-200' ?> p-2.5 rounded-xl border">
                                    <span class="text-[10px] <?= $rem > 0.01 ? 'text-orange-700' : 'text-emerald-700' ?> block">المتبقي</span>
                                    <span class="font-black dir-ltr inline-block <?= $rem > 0.01 ? 'text-orange-700' : 'text-emerald-700' ?>">
                                        <?= $rem > 0.01 ? formatMoney($rem, $pCurr) : 'خالص ✓' ?>
                                    </span>
                                </div>
                                <div class="bg-rose-50 p-2.5 rounded-xl border border-rose-200">
                                    <span class="text-[10px] text-rose-700 block">المصروفات</span>
                                    <span class="font-black text-rose-700 dir-ltr inline-block"><?= formatMoney($spent, $pCurr) ?></span>
                                </div>
                            </div>
                            <?php if ($agreed > 0): ?>
                                <div class="w-full h-2 bg-slate-100 rounded-full overflow-hidden">
                                    <div class="h-full bg-indigo-600 rounded-full" style="width: <?= $progress ?>%"></div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Expenses Table -->
            <div class="bg-white rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
                <div class="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between">
                    <h3 class="font-black text-slate-800 text-base flex items-center">
                        <i class="fa-solid fa-receipt ml-2 text-rose-600"></i>
                        المصروفات والمدفوعات للمصانع والشحن (<?= count($expenses) ?>)
                    </h3>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-right text-xs">
                        <thead class="bg-slate-50 text-slate-500 font-bold border-b border-slate-200">
                            <tr>
                                <th class="p-3.5">التاريخ</th>
                                <th class="p-3.5">المشروع / الشغل</th>
                                <th class="p-3.5">البند والبيان</th>
                                <th class="p-3.5">المبلغ</th>
                                <th class="p-3.5 no-print">المستند المرفق</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($expenses)): ?>
                                <tr><td colspan="5" class="p-6 text-center text-slate-400">لا توجد مصروفات مسجلة حتى الآن.</td></tr>
                            <?php else: ?>
                                <?php foreach ($expenses as $e): ?>
                                    <tr>
                                        <td class="p-3.5 whitespace-nowrap text-slate-600"><?= htmlspecialchars($e['transaction_date']) ?></td>
                                        <td class="p-3.5 font-bold text-indigo-700"><?= htmlspecialchars($e['project_title'] ?: 'عام') ?></td>
                                        <td class="p-3.5">
                                            <span class="font-bold text-slate-900 block"><?= htmlspecialchars($e['category']) ?></span>
                                            <?php if (!empty($e['description'])): ?>
                                                <span class="text-[11px] text-slate-500 block"><?= htmlspecialchars($e['description']) ?></span>
                                            <?php endif; ?>
                                            <?php if ((float)($e['advance_amount'] ?? 0) > 0): ?>
                                                <span class="inline-block mt-1 bg-amber-100 text-amber-900 border border-amber-300 px-2 py-0.5 rounded-md text-[10px] font-bold">
                                                    منه في بند سلفيات العميل: <?= formatMoney($e['advance_amount'], $e['currency']) ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="p-3.5 whitespace-nowrap font-black text-rose-600 dir-ltr text-right">
                                            -<?= formatMoney($e['amount'], $e['currency']) ?>
                                        </td>
                                        <td class="p-3.5 no-print whitespace-nowrap">
                                            <?php if (!empty($e['attachment_path'])): ?>
                                                <a href="<?= htmlspecialchars($e['attachment_path']) ?>" target="_blank" class="inline-flex items-center bg-amber-50 text-amber-800 border border-amber-200 px-2.5 py-1 rounded-lg font-bold text-[11px]">
                                                    <i class="fa-solid fa-paperclip ml-1"></i> عرض المستند
                                                </a>
                                            <?php else: ?>
                                                <span class="text-slate-300">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Deposits & Receipts Table -->
            <div class="bg-white rounded-3xl border border-slate-200 shadow-xs overflow-hidden">
                <div class="p-4 sm:p-5 border-b border-slate-100">
                    <h3 class="font-black text-slate-800 text-base flex items-center">
                        <i class="fa-solid fa-money-bill-transfer ml-2 text-emerald-600"></i>
                        التحويلات والإيداعات المستلمة والفواتير (<?= count($deposits) ?>)
                    </h3>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-right text-xs">
                        <thead class="bg-slate-50 text-slate-500 font-bold border-b border-slate-200">
                            <tr>
                                <th class="p-3.5">التاريخ</th>
                                <th class="p-3.5">المشروع / الشغل</th>
                                <th class="p-3.5">البيان</th>
                                <th class="p-3.5">المبلغ</th>
                                <th class="p-3.5 no-print">الفاتورة وإيصال التحويل</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php if (empty($deposits)): ?>
                                <tr><td colspan="5" class="p-6 text-center text-slate-400">لا توجد تحويلات مسجلة حتى الآن.</td></tr>
                            <?php else: ?>
                                <?php foreach ($deposits as $d): ?>
                                    <tr>
                                        <td class="p-3.5 whitespace-nowrap text-slate-600"><?= htmlspecialchars($d['transaction_date']) ?></td>
                                        <td class="p-3.5 font-bold text-indigo-700"><?= htmlspecialchars($d['project_title'] ?: 'عام') ?></td>
                                        <td class="p-3.5">
                                            <span class="font-bold text-slate-900 block"><?= htmlspecialchars($d['category']) ?></span>
                                            <?php if (!empty($d['description'])): ?>
                                                <span class="text-[11px] text-slate-500"><?= htmlspecialchars($d['description']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="p-3.5 whitespace-nowrap font-black text-emerald-600 dir-ltr text-right">
                                            +<?= formatMoney($d['amount'], $d['currency']) ?>
                                        </td>
                                        <td class="p-3.5 no-print whitespace-nowrap flex flex-wrap gap-1.5">
                                            <?php if (!empty($d['receipt_number'])): ?>
                                                <a href="view_receipt.php?r=<?= urlencode($d['receipt_number']) ?>" target="_blank" class="inline-flex items-center bg-indigo-600 text-white px-2.5 py-1 rounded-lg font-bold text-[11px]">
                                                    <i class="fa-solid fa-qrcode ml-1"></i> فاتورة <?= htmlspecialchars($d['receipt_number']) ?>
                                                </a>
                                            <?php endif; ?>
                                            <?php if (!empty($d['attachment_path'])): ?>
                                                <a href="<?= htmlspecialchars($d['attachment_path']) ?>" target="_blank" class="inline-flex items-center bg-amber-50 text-amber-800 border border-amber-200 px-2.5 py-1 rounded-lg font-bold text-[11px]">
                                                    <i class="fa-solid fa-paperclip ml-1"></i> إيصال التحويل
                                                </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>
</body>
</html>
