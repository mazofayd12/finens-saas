<?php
require_once __DIR__ . '/config/app.php';
ensureClientModuleTables();

$db = getDBConnection();

$clientId = (int)($_GET['id'] ?? 0);
$token = trim($_GET['token'] ?? '');
$projectId = !empty($_GET['project_id']) ? (int)$_GET['project_id'] : 0;
$scope = ($_GET['scope'] ?? 'expenses') === 'all' ? 'all' : 'expenses';

$client = null;
if (!empty($token)) {
    $stmt = $db->prepare("
        SELECT cl.*, co.name as company_name, co.phone as company_phone
        FROM clients cl
        JOIN companies co ON cl.company_id = co.id
        WHERE cl.share_token = :tok
        LIMIT 1
    ");
    $stmt->execute([':tok' => $token]);
    $client = $stmt->fetch();
} else {
    requireLogin();
    requireCompanyAccess();
    $currentUser = getCurrentUser();
    $activeCompanyId = (int)$currentUser['active_company_id'];
    $stmt = $db->prepare("
        SELECT cl.*, co.name as company_name, co.phone as company_phone
        FROM clients cl
        JOIN companies co ON cl.company_id = co.id
        WHERE cl.id = :id AND cl.company_id = :cid
        LIMIT 1
    ");
    $stmt->execute([':id' => $clientId, ':cid' => $activeCompanyId]);
    $client = $stmt->fetch();
}

if (!$client) {
    http_response_code(404);
    die('بيانات العميل غير موجودة أو رابط غير صالح.');
}

$clid = (int)$client['id'];
$cid = (int)$client['company_id'];

// Fetch projects
$pSql = "SELECT * FROM client_projects WHERE client_id = :clid AND company_id = :cid";
$pParams = [':clid' => $clid, ':cid' => $cid];
if ($projectId > 0) {
    $pSql .= " AND id = :pid";
    $pParams[':pid'] = $projectId;
}
$pSql .= " ORDER BY id ASC";
$pStmt = $db->prepare($pSql);
$pStmt->execute($pParams);
$projects = $pStmt->fetchAll();

// Fetch project totals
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

// Fetch Safe & Advance Balances
$balances = getClientSafeBalances($clid);
$advances = getClientAdvanceBalances($clid);

// Fetch Transactions
$txSql = "
    SELECT ct.*, cp.title as project_title, cp.sub_client as project_sub_client, r.receipt_number, r.qr_token as receipt_qr_token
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
$txSql .= " ORDER BY ct.transaction_date ASC, ct.id ASC";
$txStmt = $db->prepare($txSql);
$txStmt->execute($txParams);
$allTx = $txStmt->fetchAll();

$expenses = array_values(array_filter($allTx, fn($t) => $t['type'] === 'expense'));
$deposits = array_values(array_filter($allTx, fn($t) => $t['type'] === 'deposit'));

// Totals by currency
$expTotals = [];
foreach ($expenses as $e) {
    $expTotals[$e['currency']] = ($expTotals[$e['currency']] ?? 0.0) + (float)$e['amount'];
}
$depTotals = [];
foreach ($deposits as $d) {
    $depTotals[$d['currency']] = ($depTotals[$d['currency']] ?? 0.0) + (float)$d['amount'];
}

$safeNameSlug = preg_replace('/[^\p{L}\p{N}_-]+/u', '_', $client['name']) ?: ('client_' . $clid);
$format = strtolower(trim($_GET['format'] ?? 'xlsx'));

// Output genuine OOXML .xlsx workbook matching Account Control design by default
if ($format !== 'xls') {
    require_once __DIR__ . '/includes/xlsx_export.php';
    $xlsxFilename = ($scope === 'expenses' ? 'Expenses_' : 'Account_Control_') . $safeNameSlug . '_' . date('Y-m-d') . '.xlsx';
    $arabicDisplayName = ($scope === 'expenses' ? 'مصاريف_' : 'كشف_حساب_') . $safeNameSlug . '_' . date('Y-m-d') . '.xlsx';
    $tmpXlsx = tempnam(sys_get_temp_dir(), 'fin_xlsx_');
    try {
        generateClientAccountControlXlsx(
            $client,
            $projects,
            $projStats,
            $balances,
            $advances,
            $deposits,
            $expenses,
            $scope,
            $tmpXlsx
        );
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $xlsxFilename . '"; filename*=UTF-8\'\'' . rawurlencode($arabicDisplayName));
        header('Content-Length: ' . filesize($tmpXlsx));
        header('Cache-Control: max-age=0');
        readfile($tmpXlsx);
    } finally {
        if ($tmpXlsx && file_exists($tmpXlsx)) {
            @unlink($tmpXlsx);
        }
    }
    exit;
}

$filename = ($scope === 'expenses' ? 'مصاريف_' : 'كشف_حساب_') . $safeNameSlug . '_' . date('Y-m-d') . '.xls';

header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

echo "\xEF\xBB\xBF"; // UTF-8 BOM for clean Arabic display in Excel
?>
<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40" dir="rtl" lang="ar">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <style>
        body { font-family: 'Cairo', 'Arial', sans-serif; direction: rtl; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 20px; }
        th, td { border: 1px solid #cbd5e1; padding: 8px 12px; text-align: right; font-size: 12pt; }
        th { background-color: #1e293b; color: #ffffff; font-weight: bold; }
        .header-title { font-size: 16pt; font-weight: bold; background-color: #4f46e5; color: #ffffff; text-align: center; }
        .section-title { font-size: 13pt; font-weight: bold; background-color: #e2e8f0; color: #0f172a; }
        .total-row td { background-color: #f1f5f9; font-weight: bold; }
        .num { text-align: left; direction: ltr; font-weight: bold; }
        .green { color: #047857; }
        .red { color: #be123c; }
    </style>
</head>
<body>

    <table>
        <tr>
            <td colspan="6" class="header-title">
                <?= htmlspecialchars($client['company_name']) ?> - <?= $scope === 'expenses' ? 'كشف مصاريف العميل' : 'كشف الحساب المالي الشامل للعميل' ?>
            </td>
        </tr>
        <tr>
            <td><strong>اسم العميل:</strong></td>
            <td colspan="2"><?= htmlspecialchars($client['name']) ?></td>
            <td><strong>تاريخ التصدير:</strong></td>
            <td colspan="2"><?= date('Y-m-d H:i') ?></td>
        </tr>
        <tr>
            <td><strong>الهاتف:</strong></td>
            <td colspan="2"><?= htmlspecialchars($client['phone'] ?: '-') ?></td>
            <td><strong>الدولة / المدينة:</strong></td>
            <td colspan="2"><?= htmlspecialchars($client['country_city'] ?: '-') ?></td>
        </tr>
        <tr>
            <td><strong>رصيد خزنة العميل الحالي:</strong></td>
            <td colspan="2" class="green">
                <?php
                $balParts = [];
                foreach ($balances as $c => $b) {
                    $balParts[] = formatMoney($b, $c);
                }
                echo $balParts ? implode('  |  ', $balParts) : '0.00';
                ?>
            </td>
            <td><strong>بند سلفيات العميل (مستحق):</strong></td>
            <td colspan="2" class="red">
                <?php
                $advParts = [];
                foreach ($advances as $c => $a) {
                    if ($a > 0.001) $advParts[] = formatMoney($a, $c);
                }
                echo $advParts ? implode('  |  ', $advParts) : '0.00';
                ?>
            </td>
        </tr>
    </table>

    <?php if (!empty($projects)): ?>
    <table>
        <tr><td colspan="6" class="section-title">ملخص الشغل والمشاريع والحاويات</td></tr>
        <tr>
            <th>المشروع / الشغل</th>
            <th>الحالة</th>
            <th>قيمة الشغل المتفق عليها</th>
            <th>إجمالي المستلم من العميل</th>
            <th>المتبقي على العميل</th>
            <th>مصروفات الشغل</th>
        </tr>
        <?php foreach ($projects as $p):
            $pid = (int)$p['id'];
            $pCurr = $p['currency'];
            $agreed = (float)$p['agreed_amount'];
            $rec = $projStats[$pid]['deposits'][$pCurr] ?? 0.0;
            $spent = $projStats[$pid]['expenses'][$pCurr] ?? 0.0;
            $rem = $agreed - $rec;
        ?>
        <tr>
            <td><?= htmlspecialchars($p['title']) ?></td>
            <td><?= htmlspecialchars($p['status']) ?></td>
            <td class="num"><?= formatMoney($agreed, $pCurr) ?></td>
            <td class="num green"><?= formatMoney($rec, $pCurr) ?></td>
            <td class="num red"><?= $rem > 0 ? formatMoney($rem, $pCurr) : 'مسدد بالكامل' ?></td>
            <td class="num red"><?= formatMoney($spent, $pCurr) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>

    <!-- Expenses Table -->
    <table>
        <tr><td colspan="8" class="section-title">سجل المصروفات والمدفوعات للمصانع والشحن وسلفيات العميل (<?= count($expenses) ?>)</td></tr>
        <tr>
            <th>#</th>
            <th>التاريخ</th>
            <th>الشغل / المشروع</th>
            <th>البند / الجهة</th>
            <th>التفاصيل / البيان</th>
            <th>المدفوع من الخزنة</th>
            <th>بند سلفيات العميل</th>
            <th>إجمالي المصروف</th>
        </tr>
        <?php if (empty($expenses)): ?>
            <tr><td colspan="8" style="text-align:center;">لا توجد مصروفات مسجلة</td></tr>
        <?php else: ?>
            <?php foreach ($expenses as $idx => $e): ?>
                <tr>
                    <td><?= $idx + 1 ?></td>
                    <td><?= htmlspecialchars($e['transaction_date']) ?></td>
                    <td><?= htmlspecialchars($e['project_title'] ?: 'حساب عام') ?></td>
                    <td><?= htmlspecialchars($e['category']) ?></td>
                    <td><?= htmlspecialchars($e['description'] ?: '-') ?></td>
                    <td class="num green"><?= formatMoney($e['paid_from_safe'] ?? $e['amount'], $e['currency']) ?></td>
                    <td class="num red"><?= (float)($e['advance_amount'] ?? 0) > 0 ? formatMoney($e['advance_amount'], $e['currency']) : '-' ?></td>
                    <td class="num red"><?= formatMoney($e['amount'], $e['currency']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($expTotals as $c => $tot): ?>
                <tr class="total-row">
                    <td colspan="7">إجمالي المصروفات بعملة (<?= htmlspecialchars($c) ?>)</td>
                    <td class="num red"><?= formatMoney($tot, $c) ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>

    <?php if ($scope === 'all'): ?>
    <table>
        <tr><td colspan="7" class="section-title">سجل التحويلات والإيداعات المستلمة من العميل (<?= count($deposits) ?>)</td></tr>
        <tr>
            <th>#</th>
            <th>التاريخ</th>
            <th>الشغل / المشروع</th>
            <th>البند / طريقة الاستلام</th>
            <th>رقم الإيصال الإلكتروني</th>
            <th>التفاصيل</th>
            <th>المبلغ والعملة</th>
        </tr>
        <?php if (empty($deposits)): ?>
            <tr><td colspan="7" style="text-align:center;">لا توجد إيداعات مسجلة</td></tr>
        <?php else: ?>
            <?php foreach ($deposits as $idx => $d): ?>
                <tr>
                    <td><?= $idx + 1 ?></td>
                    <td><?= htmlspecialchars($d['transaction_date']) ?></td>
                    <td><?= htmlspecialchars($d['project_title'] ?: 'حساب عام') ?></td>
                    <td><?= htmlspecialchars($d['category']) ?></td>
                    <td><?= htmlspecialchars($d['receipt_number'] ?: '-') ?></td>
                    <td><?= htmlspecialchars($d['description'] ?: '-') ?></td>
                    <td class="num green"><?= formatMoney($d['amount'], $d['currency']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($depTotals as $c => $tot): ?>
                <tr class="total-row">
                    <td colspan="6">إجمالي التحويلات المستلمة بعملة (<?= htmlspecialchars($c) ?>)</td>
                    <td class="num green"><?= formatMoney($tot, $c) ?></td>
                </tr>
            <?php endforeach; ?>
        <?php endif; ?>
    </table>
    <?php endif; ?>

</body>
</html>
