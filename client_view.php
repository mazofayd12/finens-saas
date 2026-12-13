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
$companyCurrency = $currentUser['currency'] ?? 'ج.م';
$db = getDBConnection();
ensureClientModuleTables();

$clientId = (int)($_GET['id'] ?? $_POST['client_id'] ?? 0);
if ($clientId <= 0) {
    header('Location: clients.php');
    exit;
}

$cStmt = $db->prepare("SELECT * FROM clients WHERE id = :id AND company_id = :cid LIMIT 1");
$cStmt->execute([':id' => $clientId, ':cid' => $activeCompanyId]);
$client = $cStmt->fetch();

if (!$client) {
    setFlash('error', 'العميل المطلوب غير موجود أو لا يخص شركتك.');
    header('Location: clients.php');
    exit;
}

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        die('خطأ في التحقق من صحة الطلب');
    }

    $action = $_POST['action'] ?? '';

    // 1. Add Project / Container / Work Order
    if ($action === 'create_project') {
        $title = trim($_POST['title'] ?? '');
        $subClient = trim($_POST['sub_client'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $orderCost = max(0.0, (float)($_POST['order_cost'] ?? 0));
        $commissionCost = max(0.0, (float)($_POST['commission_cost'] ?? 0));
        $shippingCost = max(0.0, (float)($_POST['shipping_cost'] ?? 0));
        $docsCost = max(0.0, (float)($_POST['docs_cost'] ?? 0));
        $saberCost = max(0.0, (float)($_POST['saber_cost'] ?? 0));
        $agreedAmount = max(0.0, (float)($_POST['agreed_amount'] ?? 0));
        $breakdownSum = $orderCost + $commissionCost + $shippingCost + $docsCost + $saberCost;
        if ($breakdownSum > 0.001) {
            $agreedAmount = $breakdownSum;
        } elseif ($agreedAmount > 0.001) {
            $orderCost = $agreedAmount;
        }
        $projCurrency = trim($_POST['currency'] ?? '$');
        $status = trim($_POST['status'] ?? 'active');
        $shippingStatus = trim($_POST['shipping_status'] ?? 'Pending');
        $docsStatus = trim($_POST['docs_status'] ?? 'Pending');
        $startDate = trim($_POST['start_date'] ?? date('Y-m-d'));
        $shippingDate = trim($_POST['shipping_date'] ?? '') ?: null;
        $containerBl = trim($_POST['container_bl'] ?? '') ?: null;
        $arrivalDate = trim($_POST['arrival_date'] ?? '') ?: null;

        if (empty($title)) {
            setFlash('error', 'يرجى إدخال اسم الشغل / المشروع / الشحنة.');
        } else {
            $ins = $db->prepare("
                INSERT INTO client_projects (
                    company_id, client_id, title, sub_client, description,
                    order_cost, commission_cost, shipping_cost, docs_cost, saber_cost, agreed_amount,
                    currency, status, shipping_status, docs_status,
                    start_date, shipping_date, container_bl, arrival_date, created_at
                ) VALUES (
                    :cid, :clid, :title, :subc, :desc,
                    :ocost, :ccost, :scost, :dcost, :sbcost, :amt,
                    :curr, :st, :sst, :dst,
                    :sdate, :shdate, :cbl, :adate, :now
                )
            ");
            $ins->execute([
                ':cid' => $activeCompanyId,
                ':clid' => $clientId,
                ':title' => $title,
                ':subc' => $subClient ?: null,
                ':desc' => $description,
                ':ocost' => $orderCost,
                ':ccost' => $commissionCost,
                ':scost' => $shippingCost,
                ':dcost' => $docsCost,
                ':sbcost' => $saberCost,
                ':amt' => $agreedAmount,
                ':curr' => $projCurrency ?: '$',
                ':st' => $status,
                ':sst' => $shippingStatus ?: 'Pending',
                ':dst' => $docsStatus ?: 'Pending',
                ':sdate' => $startDate ?: date('Y-m-d'),
                ':shdate' => $shippingDate,
                ':cbl' => $containerBl,
                ':adate' => $arrivalDate,
                ':now' => date('Y-m-d H:i:s')
            ]);
            setFlash('success', "تم إضافة الشغل/المشروع ({$title}) لحساب العميل بنجاح!");
            header("Location: client_view.php?id={$clientId}");
            exit;
        }
    }

    // 2. Update Project / Status
    elseif ($action === 'update_project') {
        $projId = (int)($_POST['project_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $subClient = trim($_POST['sub_client'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $orderCost = max(0.0, (float)($_POST['order_cost'] ?? 0));
        $commissionCost = max(0.0, (float)($_POST['commission_cost'] ?? 0));
        $shippingCost = max(0.0, (float)($_POST['shipping_cost'] ?? 0));
        $docsCost = max(0.0, (float)($_POST['docs_cost'] ?? 0));
        $saberCost = max(0.0, (float)($_POST['saber_cost'] ?? 0));
        $agreedAmount = max(0.0, (float)($_POST['agreed_amount'] ?? 0));
        $breakdownSum = $orderCost + $commissionCost + $shippingCost + $docsCost + $saberCost;
        if ($breakdownSum > 0.001) {
            $agreedAmount = $breakdownSum;
        } elseif ($agreedAmount > 0.001) {
            $orderCost = $agreedAmount;
        }
        $projCurrency = trim($_POST['currency'] ?? '$');
        $status = trim($_POST['status'] ?? 'active');
        $shippingStatus = trim($_POST['shipping_status'] ?? 'Pending');
        $docsStatus = trim($_POST['docs_status'] ?? 'Pending');
        $startDate = trim($_POST['start_date'] ?? date('Y-m-d'));
        $shippingDate = trim($_POST['shipping_date'] ?? '') ?: null;
        $containerBl = trim($_POST['container_bl'] ?? '') ?: null;
        $arrivalDate = trim($_POST['arrival_date'] ?? '') ?: null;

        if ($projId > 0 && !empty($title)) {
            $upd = $db->prepare("
                UPDATE client_projects
                SET title = :title, sub_client = :subc, description = :desc,
                    order_cost = :ocost, commission_cost = :ccost, shipping_cost = :scost, docs_cost = :dcost, saber_cost = :sbcost,
                    agreed_amount = :amt, currency = :curr, status = :st,
                    shipping_status = :sst, docs_status = :dst,
                    start_date = :sdate, shipping_date = :shdate, container_bl = :cbl, arrival_date = :adate
                WHERE id = :pid AND client_id = :clid AND company_id = :cid
            ");
            $upd->execute([
                ':title' => $title,
                ':subc' => $subClient ?: null,
                ':desc' => $description,
                ':ocost' => $orderCost,
                ':ccost' => $commissionCost,
                ':scost' => $shippingCost,
                ':dcost' => $docsCost,
                ':sbcost' => $saberCost,
                ':amt' => $agreedAmount,
                ':curr' => $projCurrency ?: '$',
                ':st' => $status,
                ':sst' => $shippingStatus ?: 'Pending',
                ':dst' => $docsStatus ?: 'Pending',
                ':sdate' => $startDate ?: date('Y-m-d'),
                ':shdate' => $shippingDate,
                ':cbl' => $containerBl,
                ':adate' => $arrivalDate,
                ':pid' => $projId,
                ':clid' => $clientId,
                ':cid' => $activeCompanyId
            ]);
            setFlash('success', 'تم تحديث تفاصيل الشغل/المشروع بنجاح.');
            header("Location: client_view.php?id={$clientId}");
            exit;
        }
    }

    // 3. Deposit / Client Transfer into Client's Safe (+ optional QR Receipt + attachment)
    elseif ($action === 'client_deposit') {
        $amount = (float)($_POST['amount'] ?? 0);
        $txCurrency = trim($_POST['currency'] ?? '$');
        $projectId = !empty($_POST['project_id']) ? (int)$_POST['project_id'] : null;
        $category = trim($_POST['category'] ?? 'تحويل / دفعة من العميل');
        $subClient = trim($_POST['sub_client'] ?? '');
        $referenceNo = trim($_POST['reference_no'] ?? '');
        $paymentMethod = trim($_POST['payment_method'] ?? 'تحويل بنكي');
        $description = trim($_POST['description'] ?? '');
        $txDate = trim($_POST['transaction_date'] ?? date('Y-m-d'));
        $issueReceipt = isset($_POST['issue_receipt']) ? 1 : 0;

        if ($amount <= 0) {
            setFlash('error', 'يرجى إدخال مبلغ تحويل صحيح أكبر من صفر.');
        } else {
            $db->beginTransaction();
            try {
                $attachmentPath = null;
                if (!empty($_FILES['attachment'])) {
                    $attachmentPath = uploadClientAttachment($_FILES['attachment'], $activeCompanyId, $clientId);
                }

                $projectRow = null;
                if ($projectId) {
                    $pStmt = $db->prepare("SELECT * FROM client_projects WHERE id = :pid AND client_id = :clid AND company_id = :cid LIMIT 1");
                    $pStmt->execute([':pid' => $projectId, ':clid' => $clientId, ':cid' => $activeCompanyId]);
                    $projectRow = $pStmt->fetch() ?: null;
                }

                $safeTxId = null;

                $receiptId = null;
                $receiptNum = null;
                if ($issueReceipt) {
                    $recPurpose = $category . ($projectRow ? " - مشروع: {$projectRow['title']}" : "");
                    if (!empty($description)) {
                        $recPurpose .= " ({$description})";
                    }
                    $recCreated = createReceiptForClientDeposit(
                        $activeCompanyId,
                        $currentUser['id'],
                        $client,
                        $projectRow,
                        $amount,
                        $txCurrency,
                        $paymentMethod,
                        $recPurpose,
                        $txDate,
                        $description,
                        $safeTxId
                    );
                    $receiptId = $recCreated['id'];
                    $receiptNum = $recCreated['receipt_number'];
                }

                $txRes = recordClientTransaction(
                    $activeCompanyId,
                    $clientId,
                    $projectId,
                    $currentUser['id'],
                    'deposit',
                    $category,
                    $amount,
                    $description,
                    $txDate,
                    $txCurrency,
                    $attachmentPath,
                    true,
                    $receiptId,
                    $safeTxId,
                    $subClient,
                    $referenceNo
                );

                $db->commit();
                $msg = "تم إيداع مبلغ " . formatMoney($amount, $txCurrency) . " في حساب العميل ({$client['name']}) بنجاح!";
                if (!empty($txRes['advance_amount']) && $txRes['advance_amount'] > 0) {
                    $msg .= " (تم تسوية " . formatMoney($txRes['advance_amount'], $txCurrency) . " من بند سلفيات العميل، وأُضيف الباقي " . formatMoney($txRes['paid_from_safe'], $txCurrency) . " لخزنة العميل).";
                }
                if ($receiptNum) {
                    $msg .= " وتم إصدار الفاتورة/الإيصال رقم {$receiptNum}.";
                }
                setFlash('success', $msg);
                header("Location: client_view.php?id={$clientId}" . ($projectId ? "&project_id={$projectId}" : ""));
                exit;
            } catch (Exception $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                setFlash('error', $e->getMessage());
            }
        }
    }

    // 4. Record Expense / Factory Payment from Client's Safe
    elseif ($action === 'client_expense') {
        $amount = (float)($_POST['amount'] ?? 0);
        $txCurrency = trim($_POST['currency'] ?? '$');
        $projectId = !empty($_POST['project_id']) ? (int)$_POST['project_id'] : null;
        $category = trim($_POST['category'] ?? 'دفع لمصنع / مصروفات شحن');
        $description = trim($_POST['description'] ?? '');
        $txDate = trim($_POST['transaction_date'] ?? date('Y-m-d'));

        if ($amount <= 0 || empty($category)) {
            setFlash('error', 'يرجى إدخال المبلغ وبند الصرف للعميل.');
        } else {
            $db->beginTransaction();
            try {
                $attachmentPath = null;
                if (!empty($_FILES['attachment'])) {
                    $attachmentPath = uploadClientAttachment($_FILES['attachment'], $activeCompanyId, $clientId);
                }

                $projectRow = null;
                if ($projectId) {
                    $pStmt = $db->prepare("SELECT * FROM client_projects WHERE id = :pid AND client_id = :clid AND company_id = :cid LIMIT 1");
                    $pStmt->execute([':pid' => $projectId, ':clid' => $clientId, ':cid' => $activeCompanyId]);
                    $projectRow = $pStmt->fetch() ?: null;
                }

                $safeTxId = null;

                $txRes = recordClientTransaction(
                    $activeCompanyId,
                    $clientId,
                    $projectId,
                    $currentUser['id'],
                    'expense',
                    $category,
                    $amount,
                    $description,
                    $txDate,
                    $txCurrency,
                    $attachmentPath,
                    true,
                    null,
                    $safeTxId
                );

                $db->commit();
                if (!empty($txRes['advance_amount']) && $txRes['advance_amount'] > 0) {
                    if ($txRes['paid_from_safe'] > 0) {
                        $expMsg = "تم تسجيل مصروف بمبلغ " . formatMoney($amount, $txCurrency) . " — خُصم " . formatMoney($txRes['paid_from_safe'], $txCurrency) . " من خزنة العميل، وتم ترحيل الفرق (" . formatMoney($txRes['advance_amount'], $txCurrency) . ") تلقائياً إلى بند سلفيات العميل!";
                    } else {
                        $expMsg = "تم تسجيل مصروف بمبلغ " . formatMoney($amount, $txCurrency) . " بالكامل ضمن بند سلفيات العميل (إجمالي السلفيات الآن: " . formatMoney($txRes['advance_after'], $txCurrency) . ").";
                    }
                    setFlash('warning', $expMsg);
                } else {
                    setFlash('success', "تم خصم مصروف بمبلغ " . formatMoney($amount, $txCurrency) . " من خزنة العميل ({$client['name']}) بنجاح!");
                }
                header("Location: client_view.php?id={$clientId}" . ($projectId ? "&project_id={$projectId}" : ""));
                exit;
            } catch (Exception $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                setFlash('error', $e->getMessage());
            }
        }
    }

    // 5. Generate Receipt on existing Deposit if not generated yet
    elseif ($action === 'generate_tx_receipt') {
        $txId = (int)($_POST['tx_id'] ?? 0);
        $txStmt = $db->prepare("SELECT * FROM client_transactions WHERE id = :tid AND client_id = :clid AND company_id = :cid AND type = 'deposit' LIMIT 1");
        $txStmt->execute([':tid' => $txId, ':clid' => $clientId, ':cid' => $activeCompanyId]);
        $tx = $txStmt->fetch();

        if ($tx && empty($tx['receipt_id'])) {
            $projectRow = null;
            if (!empty($tx['project_id'])) {
                $pStmt = $db->prepare("SELECT * FROM client_projects WHERE id = :pid LIMIT 1");
                $pStmt->execute([':pid' => $tx['project_id']]);
                $projectRow = $pStmt->fetch() ?: null;
            }

            $recPurpose = $tx['category'] . ($projectRow ? " - مشروع: {$projectRow['title']}" : "");
            if (!empty($tx['description'])) {
                $recPurpose .= " ({$tx['description']})";
            }

            $rec = createReceiptForClientDeposit(
                $activeCompanyId,
                $currentUser['id'],
                $client,
                $projectRow,
                (float)$tx['amount'],
                $tx['currency'],
                'تحويل / إيداع عميل',
                $recPurpose,
                $tx['transaction_date'],
                $tx['description'] ?? '',
                $tx['safe_transaction_id'] ? (int)$tx['safe_transaction_id'] : null
            );

            $db->prepare("UPDATE client_transactions SET receipt_id = :rid WHERE id = :tid")->execute([
                ':rid' => $rec['id'],
                ':tid' => $txId
            ]);

            setFlash('success', "تم إصدار الفاتورة/الإيصال رقم {$rec['receipt_number']} مع رمز QR بنجاح!");
            header("Location: client_view.php?id={$clientId}");
            exit;
        }
    }

    // 6. Attach/Replace receipt/invoice attachment on existing transaction
    elseif ($action === 'upload_tx_attachment') {
        $txId = (int)($_POST['tx_id'] ?? 0);
        $txStmt = $db->prepare("SELECT * FROM client_transactions WHERE id = :tid AND client_id = :clid AND company_id = :cid LIMIT 1");
        $txStmt->execute([':tid' => $txId, ':clid' => $clientId, ':cid' => $activeCompanyId]);
        $tx = $txStmt->fetch();

        if ($tx && !empty($_FILES['attachment'])) {
            try {
                $path = uploadClientAttachment($_FILES['attachment'], $activeCompanyId, $clientId);
                if ($path) {
                    $db->prepare("UPDATE client_transactions SET attachment_path = :att WHERE id = :tid")->execute([
                        ':att' => $path,
                        ':tid' => $txId
                    ]);
                    setFlash('success', 'تم إرفاق المستند / إيصال التحويل بنجاح!');
                }
            } catch (Exception $e) {
                setFlash('error', $e->getMessage());
            }
            header("Location: client_view.php?id={$clientId}");
            exit;
        }
    }

    // 7. Delete Transaction (requires canDeleteExpenses permission, resyncs client safe balances)
    elseif ($action === 'delete_transaction') {
        if (!canDeleteExpenses()) {
            setFlash('error', 'ليس لديك صلاحية حذف المصروفات والحركات.');
            header("Location: client_view.php?id={$clientId}");
            exit;
        }
        $txId = (int)($_POST['tx_id'] ?? 0);
        try {
            deleteClientTransaction($activeCompanyId, $clientId, $txId);
            setFlash('success', 'تم حذف الحركة وإعادة احتساب رصيد خزنة العميل بدقة.');
        } catch (Exception $e) {
            setFlash('error', $e->getMessage());
        }
        header("Location: client_view.php?id={$clientId}");
        exit;
    }

    // 7b. Delete Client Account (requires canDeleteClients permission)
    elseif ($action === 'delete_client') {
        if (!canDeleteClients()) {
            setFlash('error', 'ليس لديك صلاحية حذف العملاء.');
            header("Location: client_view.php?id={$clientId}");
            exit;
        }
        try {
            $deleted = deleteClientAccount($activeCompanyId, $clientId);
            setFlash('success', "تم حذف العميل ({$deleted['name']}) وجميع حساباته ومشاريعه بنجاح.");
            header('Location: clients.php');
            exit;
        } catch (Exception $e) {
            setFlash('error', $e->getMessage());
            header("Location: client_view.php?id={$clientId}");
            exit;
        }
    }

    // 8. Regenerate Share Token
    elseif ($action === 'regenerate_token') {
        $newTok = generateClientShareToken();
        $db->prepare("UPDATE clients SET share_token = :tok WHERE id = :id AND company_id = :cid")->execute([
            ':tok' => $newTok,
            ':id' => $clientId,
            ':cid' => $activeCompanyId
        ]);
        setFlash('success', 'تم إنشاء رابط مشاركة جديد للعميل (الرابط القديم لم يعد يعمل).');
        header("Location: client_view.php?id={$clientId}");
        exit;
    }
}

// Fetch Client Safe Balances & Client Advances ("بند سلفيات العميل")
$clientBalances = getClientSafeBalances($clientId);
$clientAdvances = getClientAdvanceBalances($clientId);

// Fetch Projects
$projStmt = $db->prepare("SELECT * FROM client_projects WHERE client_id = :clid AND company_id = :cid ORDER BY id DESC");
$projStmt->execute([':clid' => $clientId, ':cid' => $activeCompanyId]);
$projects = $projStmt->fetchAll();

// Fetch project-level totals (received vs spent per currency)
$projStats = [];
$allTxAggStmt = $db->prepare("
    SELECT project_id, type, currency, COALESCE(SUM(amount), 0) as total
    FROM client_transactions
    WHERE client_id = :clid AND company_id = :cid
    GROUP BY project_id, type, currency
");
$allTxAggStmt->execute([':clid' => $clientId, ':cid' => $activeCompanyId]);

$clientTotalDepositsByCurr = [];
$clientTotalExpensesByCurr = [];
foreach ($allTxAggStmt->fetchAll() as $agg) {
    $pid = (int)($agg['project_id'] ?? 0);
    $curr = $agg['currency'];
    $amt = (float)$agg['total'];
    if ($agg['type'] === 'deposit') {
        $clientTotalDepositsByCurr[$curr] = ($clientTotalDepositsByCurr[$curr] ?? 0.0) + $amt;
        if ($pid > 0) {
            $projStats[$pid]['deposits'][$curr] = ($projStats[$pid]['deposits'][$curr] ?? 0.0) + $amt;
        }
    } else {
        $clientTotalExpensesByCurr[$curr] = ($clientTotalExpensesByCurr[$curr] ?? 0.0) + $amt;
        if ($pid > 0) {
            $projStats[$pid]['expenses'][$curr] = ($projStats[$pid]['expenses'][$curr] ?? 0.0) + $amt;
        }
    }
}

// Ledger Filters
$filterType = $_GET['type'] ?? '';
$filterProjectId = !empty($_GET['project_id']) ? (int)$_GET['project_id'] : 0;
$filterCurrency = trim($_GET['currency'] ?? '');

$txQuery = "
    SELECT ct.*, cp.title as project_title, u.name as user_name, r.receipt_number
    FROM client_transactions ct
    LEFT JOIN client_projects cp ON ct.project_id = cp.id
    LEFT JOIN users u ON ct.user_id = u.id
    LEFT JOIN receipts r ON ct.receipt_id = r.id
    WHERE ct.client_id = :clid AND ct.company_id = :cid
";
$txParams = [':clid' => $clientId, ':cid' => $activeCompanyId];

if (!empty($filterType) && in_array($filterType, ['deposit', 'expense'], true)) {
    $txQuery .= " AND ct.type = :type";
    $txParams[':type'] = $filterType;
} elseif ($filterType === 'advances') {
    $txQuery .= " AND ct.is_advance = 1";
}
if ($filterProjectId > 0) {
    $txQuery .= " AND ct.project_id = :pid";
    $txParams[':pid'] = $filterProjectId;
}
if (!empty($filterCurrency)) {
    $txQuery .= " AND ct.currency = :curr";
    $txParams[':curr'] = $filterCurrency;
}
$txQuery .= " ORDER BY ct.transaction_date DESC, ct.id DESC";

$txStmt = $db->prepare($txQuery);
$txStmt->execute($txParams);
$transactions = $txStmt->fetchAll();

// Common Categories for Client Expenses (e.g. shipping, factories, customs + company categories)
$catStmt = $db->prepare("SELECT name FROM expense_categories WHERE company_id = :cid AND is_active = 1 ORDER BY name ASC");
$catStmt->execute([':cid' => $activeCompanyId]);
$companyCatNames = $catStmt->fetchAll(PDO::FETCH_COLUMN);
$suggestedExpenseCategories = array_unique(array_merge([
    'سداد دفعة لمصنع / مورد',
    'حجز وشحن حاوية (نولون بحري)',
    'تخليص جمركي وأرضيات',
    'فحص جودة وشهادة منشأ',
    'نقل داخلي وتستيف',
    'عمولة شراء ومتابعة',
], $companyCatNames));

$publicClientUrl = getClientPublicUrl($client, $filterProjectId ?: null);
$whatsappMsg = "مرحباً {$client['name']}، يمكنك متابعة كشف حسابك، الرصيد المتاح، ومصاريف المشاريع والفواتير عبر الرابط التالي:\n{$publicClientUrl}";
$whatsappUrl = "https://wa.me/?text=" . urlencode($whatsappMsg);

$pageTitle = 'خزنة وحساب العميل: ' . $client['name'];
require_once __DIR__ . '/includes/header.php';
?>

<div class="space-y-6">
    <!-- Top Breadcrumb & Client Header -->
    <div class="bg-white rounded-3xl p-5 sm:p-7 border border-slate-200/80 shadow-xs">
        <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-5">
            <div class="space-y-2">
                <div class="flex items-center gap-2 text-xs text-slate-400 font-bold">
                    <a href="clients.php" class="hover:text-indigo-600 transition flex items-center">
                        <i class="fa-solid fa-arrow-right ml-1"></i> العملاء وخزائن المشاريع
                    </a>
                    <span>/</span>
                    <span class="text-slate-600">ملف وخزنة العميل</span>
                </div>

                <div class="flex items-center gap-3.5">
                    <div class="w-14 h-14 rounded-2xl bg-gradient-to-tr from-indigo-600 to-blue-500 text-white flex items-center justify-center font-black text-2xl shadow-md shrink-0">
                        <?= mb_substr($client['name'], 0, 1) ?>
                    </div>
                    <div>
                        <h1 class="text-xl sm:text-2xl font-black text-slate-900"><?= htmlspecialchars($client['name']) ?></h1>
                        <div class="flex flex-wrap items-center gap-3 text-xs text-slate-500 mt-1">
                            <?php if (!empty($client['phone'])): ?>
                                <span class="bg-slate-100 px-2.5 py-0.5 rounded-lg font-semibold"><i class="fa-solid fa-phone ml-1 text-slate-400"></i><?= htmlspecialchars($client['phone']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($client['country_city'])): ?>
                                <span class="bg-slate-100 px-2.5 py-0.5 rounded-lg font-semibold"><i class="fa-solid fa-location-dot ml-1 text-slate-400"></i><?= htmlspecialchars($client['country_city']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($client['notes'])): ?>
                                <span class="text-slate-400"><?= htmlspecialchars($client['notes']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Action Buttons -->
            <div class="flex flex-wrap items-center gap-2">
                <button onclick="openDepositModal()" class="inline-flex items-center bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-4 py-2.5 rounded-xl shadow-md shadow-emerald-600/20 transition text-xs sm:text-sm">
                    <i class="fa-solid fa-circle-plus ml-1.5"></i>
                    استلام تحويل / إيداع في خزنة العميل
                </button>
                <button onclick="openExpenseModal()" class="inline-flex items-center bg-rose-600 hover:bg-rose-700 text-white font-bold px-4 py-2.5 rounded-xl shadow-md shadow-rose-600/20 transition text-xs sm:text-sm">
                    <i class="fa-solid fa-circle-minus ml-1.5"></i>
                    صرف مصروف / سداد لمصنع
                </button>
                <button onclick="openModal('add-project-modal')" class="inline-flex items-center bg-indigo-600 hover:bg-indigo-700 text-white font-bold px-4 py-2.5 rounded-xl shadow-md shadow-indigo-600/20 transition text-xs sm:text-sm">
                    <i class="fa-solid fa-ship ml-1.5"></i>
                    إضافة شغل / حاوية
                </button>
                <?php if (canDeleteClients()): ?>
                    <form action="client_view.php?id=<?= $clientId ?>" method="POST" class="inline" onsubmit="return confirm('هل أنت متأكد من حذف العميل (<?= htmlspecialchars(addslashes($client['name'])) ?>) وجميع مشاريعه وحركاته نهائياً؟');">
                        <?= getCSRFInput() ?>
                        <input type="hidden" name="action" value="delete_client">
                        <button type="submit" class="inline-flex items-center bg-rose-50 hover:bg-rose-600 text-rose-700 hover:text-white border border-rose-200 font-bold px-3.5 py-2.5 rounded-xl transition text-xs sm:text-sm" title="حذف هذا العميل نهائياً">
                            <i class="fa-solid fa-trash-can ml-1.5"></i>
                            حذف العميل
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <!-- Export & Share Toolbar -->
        <div class="mt-5 pt-4 border-t border-slate-100 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                <a href="export_client.php?id=<?= $clientId ?>&scope=expenses<?= $filterProjectId ? '&project_id=' . $filterProjectId : '' ?>" class="inline-flex items-center bg-emerald-50 hover:bg-emerald-100 text-emerald-800 border border-emerald-200 font-bold px-3.5 py-2 rounded-xl text-xs transition">
                    <i class="fa-solid fa-file-excel ml-1.5 text-emerald-600 text-sm"></i>
                    تصدير المصاريف Excel
                </a>
                <a href="export_client.php?id=<?= $clientId ?>&scope=all<?= $filterProjectId ? '&project_id=' . $filterProjectId : '' ?>" class="inline-flex items-center bg-slate-100 hover:bg-slate-200 text-slate-800 border border-slate-300 font-bold px-3.5 py-2 rounded-xl text-xs transition">
                    <i class="fa-solid fa-table ml-1.5 text-slate-600"></i>
                    تصدير كشف حساب شامل Excel
                </a>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button" onclick="copyText('<?= htmlspecialchars($publicClientUrl, ENT_QUOTES) ?>')" class="inline-flex items-center bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 font-bold px-3.5 py-2 rounded-xl text-xs transition">
                    <i class="fa-solid fa-link ml-1.5"></i>
                    نسخ رابط الكشف والمصاريف
                </button>
                <a href="<?= htmlspecialchars($whatsappUrl) ?>" target="_blank" class="inline-flex items-center bg-green-50 hover:bg-green-100 text-green-700 border border-green-200 font-bold px-3.5 py-2 rounded-xl text-xs transition">
                    <i class="fa-brands fa-whatsapp ml-1.5 text-sm"></i>
                    إرسال للعميل واتساب
                </a>
                <a href="<?= htmlspecialchars($publicClientUrl) ?>" target="_blank" class="inline-flex items-center bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 font-bold px-3 py-2 rounded-xl text-xs transition" title="معاينة صفحة العميل العامة">
                    <i class="fa-solid fa-arrow-up-right-from-square ml-1"></i>
                    معاينة الرابط
                </a>
                <form action="client_view.php?id=<?= $clientId ?>" method="POST" class="inline" onsubmit="return confirm('هل تريد تغيير رابط المشاركة؟ الرابط القديم لن يفتح مرة أخرى.');">
                    <?= getCSRFInput() ?>
                    <input type="hidden" name="action" value="regenerate_token">
                    <button type="submit" class="bg-slate-100 hover:bg-slate-200 text-slate-600 font-bold px-2.5 py-2 rounded-xl text-xs transition" title="تجديد رابط المشاركة">
                        <i class="fa-solid fa-rotate"></i>
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Client Safe Vault Balances & Advances Band (Multi-Currency Independent Cards) -->
    <div>
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-sm font-black text-slate-800 flex items-center">
                <i class="fa-solid fa-vault ml-2 text-emerald-600"></i>
                خزنة العميل الفعلية وبند سلفيات العميل
            </h2>
            <span class="text-xs text-slate-400 font-medium">أي مصروف يتجاوز خزنة العميل يُرحَّل الفرق تلقائياً إلى بند سلفيات العميل</span>
        </div>

        <?php
        $activeAdvances = array_filter($clientAdvances, fn($a) => $a > 0.001);
        if (!empty($activeAdvances)):
        ?>
            <div class="mb-4 p-4 rounded-2xl bg-gradient-to-r from-amber-50 to-orange-50 border border-amber-300 shadow-xs flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <div class="flex items-center gap-3">
                    <div class="w-11 h-11 rounded-2xl bg-amber-600 text-white flex items-center justify-center text-lg shadow-sm shrink-0">
                        <i class="fa-solid fa-hand-holding-dollar"></i>
                    </div>
                    <div>
                        <h3 class="font-black text-amber-950 text-sm">بند سلفيات العميل (مبالغ مصروفة بالزيادة ومستحقة السداد)</h3>
                        <p class="text-[11px] text-amber-800 mt-0.5">تم تغطيتها على حساب الشركة ويتم خصمها تلقائياً عند استلام تحويلات جديدة من العميل.</p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <?php foreach ($activeAdvances as $aCurr => $aAmt): ?>
                        <span class="inline-flex items-center px-3 py-1.5 rounded-xl bg-white border border-amber-400 text-rose-700 font-black text-sm dir-ltr shadow-2xs">
                            <?= formatMoney($aAmt, $aCurr) ?>
                        </span>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <?php
            $currenciesToDisplay = array_unique(array_merge(array_keys($clientBalances), array_keys($clientAdvances), array_keys($clientTotalDepositsByCurr), array_keys($clientTotalExpensesByCurr)));
            if (empty($currenciesToDisplay)) {
                $currenciesToDisplay = ['$'];
            }
            foreach ($currenciesToDisplay as $curr):
                $bal = $clientBalances[$curr] ?? 0.00;
                $adv = $clientAdvances[$curr] ?? 0.00;
                $totIn = $clientTotalDepositsByCurr[$curr] ?? 0.00;
                $totOut = $clientTotalExpensesByCurr[$curr] ?? 0.00;
            ?>
                <div class="bg-white rounded-2xl p-5 border <?= $adv > 0.001 ? 'border-amber-300 ring-2 ring-amber-50' : 'border-emerald-200' ?> shadow-xs flex flex-col justify-between">
                    <div class="flex items-center justify-between mb-2">
                        <span class="inline-flex items-center px-2.5 py-1 rounded-lg text-xs font-bold bg-slate-100 text-slate-700">
                            <?= htmlspecialchars(getCurrencyLabel($curr)) ?> (<?= htmlspecialchars($curr) ?>)
                        </span>
                        <?php if ($adv > 0.001): ?>
                            <span class="text-[10px] font-black bg-amber-100 text-amber-800 px-2 py-0.5 rounded-full">عليه سلفيات</span>
                        <?php else: ?>
                            <span class="text-[10px] font-bold bg-emerald-50 text-emerald-700 px-2 py-0.5 rounded-full">متاح بالخزنة</span>
                        <?php endif; ?>
                    </div>
                    <h3 class="text-2xl font-black dir-ltr text-right text-emerald-600">
                        <?= formatMoney($bal, $curr) ?>
                    </h3>

                    <?php if ($adv > 0.001): ?>
                        <div class="mt-2 p-2 rounded-xl bg-amber-50 border border-amber-200 flex items-center justify-between text-xs">
                            <span class="font-bold text-amber-900">بند سلفيات العميل:</span>
                            <span class="font-black text-rose-700 dir-ltr"><?= formatMoney($adv, $curr) ?></span>
                        </div>
                    <?php endif; ?>

                    <div class="mt-3 pt-2.5 border-t border-slate-100 grid grid-cols-2 gap-2 text-[11px]">
                        <div>
                            <span class="text-slate-400 block">إجمالي المستلم:</span>
                            <span class="font-bold text-emerald-700 dir-ltr inline-block">+<?= formatMoney($totIn, $curr) ?></span>
                        </div>
                        <div>
                            <span class="text-slate-400 block">إجمالي المصروفات:</span>
                            <span class="font-bold text-rose-600 dir-ltr inline-block">-<?= formatMoney($totOut, $curr) ?></span>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Client Work Orders / Projects / Containers Section -->
    <div>
        <div class="flex items-center justify-between mb-3">
            <h2 class="text-sm font-black text-slate-800 flex items-center">
                <i class="fa-solid fa-ship ml-2 text-indigo-600"></i>
                الشغل والمشاريع والحاويات الخاصة بالعميل (<?= count($projects) ?>)
            </h2>
            <button onclick="openModal('add-project-modal')" class="text-xs font-bold text-indigo-600 hover:text-indigo-700 bg-indigo-50 px-3 py-1.5 rounded-xl border border-indigo-200">
                <i class="fa-solid fa-plus ml-1"></i> شغل / مشروع جديد
            </button>
        </div>

        <?php if (empty($projects)): ?>
            <div class="bg-white rounded-2xl p-6 border border-dashed border-slate-300 text-center">
                <p class="text-xs text-slate-500 mb-3">لم يتم تسجيل مشاريع أو حاويات شحن لهذا العميل بعد. يمكنك إضافة مشروع لتحديد التكلفة المتفق عليها (مثلاً 4000$) وحساب المبلغ المتبقي تلقائياً عند كل تحويل.</p>
                <button onclick="openModal('add-project-modal')" class="inline-flex items-center bg-indigo-600 hover:bg-indigo-700 text-white font-bold px-4 py-2 rounded-xl text-xs">
                    <i class="fa-solid fa-plus ml-1.5"></i> إضافة أول شغل / مشروع
                </button>
            </div>
        <?php else: ?>
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <?php foreach ($projects as $proj):
                    $pid = (int)$proj['id'];
                    $pCurr = $proj['currency'];
                    $agreed = (float)$proj['agreed_amount'];
                    $received = $projStats[$pid]['deposits'][$pCurr] ?? 0.0;
                    $spent = $projStats[$pid]['expenses'][$pCurr] ?? 0.0;
                    $remaining = $agreed - $received;
                    $progress = $agreed > 0 ? min(100, round(($received / $agreed) * 100)) : 0;

                    $statusMap = [
                        'active' => ['قيد التنفيذ', 'bg-blue-100 text-blue-700'],
                        'completed' => ['مكتمل ✓', 'bg-emerald-100 text-emerald-700'],
                        'pending' => ['بانتظار الدفع', 'bg-amber-100 text-amber-700'],
                        'cancelled' => ['ملغي', 'bg-slate-200 text-slate-600'],
                    ];
                    [$stLabel, $stClass] = $statusMap[$proj['status']] ?? ['قيد التنفيذ', 'bg-blue-100 text-blue-700'];

                    // Other currencies if spent/received in additional currency on same project
                    $otherDeposits = $projStats[$pid]['deposits'] ?? [];
                    $otherExpenses = $projStats[$pid]['expenses'] ?? [];
                    unset($otherDeposits[$pCurr], $otherExpenses[$pCurr]);
                ?>
                    <div class="bg-white rounded-3xl p-5 border <?= $filterProjectId === $pid ? 'border-indigo-500 ring-2 ring-indigo-100' : 'border-slate-200/80' ?> shadow-xs flex flex-col justify-between gap-4">
                        <div>
                            <div class="flex items-start justify-between gap-2">
                                <div>
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <h3 class="font-black text-slate-900 text-base"><?= htmlspecialchars($proj['title']) ?></h3>
                                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold <?= $stClass ?>"><?= $stLabel ?></span>
                                    </div>
                                    <?php if (!empty($proj['description'])): ?>
                                        <p class="text-xs text-slate-500 mt-1"><?= htmlspecialchars($proj['description']) ?></p>
                                    <?php endif; ?>
                                    <?php if (!empty($proj['start_date'])): ?>
                                        <span class="text-[10px] text-slate-400 block mt-1"><i class="fa-regular fa-calendar ml-1"></i>تاريخ البدء: <?= htmlspecialchars($proj['start_date']) ?></span>
                                    <?php endif; ?>
                                </div>
                                <button type="button" onclick='openEditProjectModal(<?= json_encode($proj, JSON_UNESCAPED_UNICODE) ?>)' class="p-1.5 text-slate-400 hover:text-indigo-600 rounded-lg hover:bg-slate-100" title="تعديل الشغل">
                                    <i class="fa-solid fa-pen-to-square"></i>
                                </button>
                            </div>

                            <!-- Numbers Breakdown -->
                            <div class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                                <div class="bg-slate-50 rounded-xl p-2.5 border border-slate-200/70">
                                    <span class="text-[10px] font-bold text-slate-500 block">قيمة الشغل المتفق عليها</span>
                                    <span class="text-sm font-black text-slate-900 dir-ltr inline-block mt-0.5"><?= formatMoney($agreed, $pCurr) ?></span>
                                </div>
                                <div class="bg-emerald-50 rounded-xl p-2.5 border border-emerald-200/70">
                                    <span class="text-[10px] font-bold text-emerald-700 block">المستلم من العميل</span>
                                    <span class="text-sm font-black text-emerald-700 dir-ltr inline-block mt-0.5"><?= formatMoney($received, $pCurr) ?></span>
                                </div>
                                <div class="<?= $remaining > 0.01 ? 'bg-orange-50 border-orange-200' : 'bg-emerald-50 border-emerald-200' ?> rounded-xl p-2.5 border">
                                    <span class="text-[10px] font-bold <?= $remaining > 0.01 ? 'text-orange-700' : 'text-emerald-700' ?> block">
                                        <?= $remaining > 0.01 ? 'ناقص / متبقي على العميل' : ($remaining < -0.01 ? 'فائض للعميل' : 'الحالة') ?>
                                    </span>
                                    <span class="text-sm font-black dir-ltr inline-block mt-0.5 <?= $remaining > 0.01 ? 'text-orange-700' : 'text-emerald-700' ?>">
                                        <?= $remaining > 0.01 ? formatMoney($remaining, $pCurr) : ($remaining < -0.01 ? formatMoney(abs($remaining), $pCurr) : 'مسدد بالكامل ✓') ?>
                                    </span>
                                </div>
                                <div class="bg-rose-50 rounded-xl p-2.5 border border-rose-200/70">
                                    <span class="text-[10px] font-bold text-rose-700 block">مصروفات الشغل الفعلية</span>
                                    <span class="text-sm font-black text-rose-700 dir-ltr inline-block mt-0.5"><?= formatMoney($spent, $pCurr) ?></span>
                                </div>
                            </div>

                            <!-- Other currencies on same project if any -->
                            <?php if (!empty($otherDeposits) || !empty($otherExpenses)): ?>
                                <div class="mt-2 flex flex-wrap gap-1.5 text-[10px]">
                                    <?php foreach ($otherDeposits as $oc => $ov): ?>
                                        <span class="bg-emerald-50 text-emerald-700 px-2 py-0.5 rounded-md border border-emerald-200 font-bold">تحويل إضافي: <?= formatMoney($ov, $oc) ?></span>
                                    <?php endforeach; ?>
                                    <?php foreach ($otherExpenses as $oc => $ov): ?>
                                        <span class="bg-rose-50 text-rose-700 px-2 py-0.5 rounded-md border border-rose-200 font-bold">مصروف إضافي: <?= formatMoney($ov, $oc) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>

                            <!-- Collection Progress Bar -->
                            <?php if ($agreed > 0): ?>
                                <div class="mt-3">
                                    <div class="flex items-center justify-between text-[11px] font-bold mb-1">
                                        <span class="text-slate-500">نسبة تحصيل المطلوب من العميل</span>
                                        <span class="text-indigo-700"><?= $progress ?>%</span>
                                    </div>
                                    <div class="w-full h-2 bg-slate-100 rounded-full overflow-hidden">
                                        <div class="h-full rounded-full transition-all duration-500 <?= $progress >= 100 ? 'bg-emerald-500' : 'bg-indigo-600' ?>" style="width: <?= $progress ?>%"></div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Project Action Buttons -->
                        <div class="pt-3 border-t border-slate-100 flex flex-wrap items-center gap-2">
                            <button type="button" onclick="openDepositModal(<?= $pid ?>, '<?= htmlspecialchars($pCurr, ENT_QUOTES) ?>')" class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold px-3 py-1.5 rounded-xl text-[11px] transition">
                                <i class="fa-solid fa-plus ml-1"></i> استلام تحويل لهذا الشغل
                            </button>
                            <button type="button" onclick="openExpenseModal(<?= $pid ?>, '<?= htmlspecialchars($pCurr, ENT_QUOTES) ?>')" class="bg-rose-600 hover:bg-rose-700 text-white font-bold px-3 py-1.5 rounded-xl text-[11px] transition">
                                <i class="fa-solid fa-minus ml-1"></i> مصروف لهذا الشغل
                            </button>
                            <a href="client_view.php?id=<?= $clientId ?>&project_id=<?= $pid ?>" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-bold px-2.5 py-1.5 rounded-xl text-[11px] transition">
                                <i class="fa-solid fa-filter ml-1"></i> عرض الحركات
                            </a>
                            <a href="export_client.php?id=<?= $clientId ?>&project_id=<?= $pid ?>&scope=expenses" class="bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 font-bold px-2.5 py-1.5 rounded-xl text-[11px] transition" title="تصدير مصاريف هذا الشغل Excel">
                                <i class="fa-solid fa-file-excel"></i>
                            </a>
                            <button type="button" onclick="copyText('<?= htmlspecialchars(getClientPublicUrl($client, $pid), ENT_QUOTES) ?>')" class="bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 font-bold px-2.5 py-1.5 rounded-xl text-[11px] transition" title="نسخ رابط خاص بهذا المشروع">
                                <i class="fa-solid fa-link"></i>
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- Client Transactions Ledger (Transfers, Invoices, Attachments & Expenses) -->
    <div class="bg-white rounded-3xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="p-4 sm:p-5 border-b border-slate-100 flex flex-col md:flex-row md:items-center md:justify-between gap-3">
            <div>
                <h3 class="font-black text-slate-800 text-base flex items-center">
                    <i class="fa-solid fa-list-check ml-2 text-indigo-600"></i>
                    سجل التحويلات والمصروفات لخزنة العميل
                    <span class="mr-2 text-xs font-bold text-slate-400">(<?= count($transactions) ?> حركة)</span>
                </h3>
            </div>

            <!-- Filter Bar -->
            <form method="GET" action="client_view.php" class="flex flex-wrap items-center gap-2 text-xs">
                <input type="hidden" name="id" value="<?= $clientId ?>">
                <select name="type" onchange="this.form.submit()" class="bg-slate-50 border border-slate-300 rounded-xl px-3 py-1.5 font-bold focus:outline-none">
                    <option value="">كل الحركات</option>
                    <option value="deposit" <?= $filterType === 'deposit' ? 'selected' : '' ?>>التحويلات والإيداعات فقط</option>
                    <option value="expense" <?= $filterType === 'expense' ? 'selected' : '' ?>>المصروفات فقط</option>
                    <option value="advances" <?= $filterType === 'advances' ? 'selected' : '' ?>>بند سلفيات العميل فقط</option>
                </select>
                <select name="project_id" onchange="this.form.submit()" class="bg-slate-50 border border-slate-300 rounded-xl px-3 py-1.5 font-bold focus:outline-none">
                    <option value="">كل المشاريع / الشغل</option>
                    <?php foreach ($projects as $p): ?>
                        <option value="<?= $p['id'] ?>" <?= $filterProjectId === (int)$p['id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['title']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="currency" onchange="this.form.submit()" class="bg-slate-50 border border-slate-300 rounded-xl px-3 py-1.5 font-bold focus:outline-none">
                    <option value="">كل العملات</option>
                    <?php foreach (getSupportedCurrencies() as $cCode => $cLabel): ?>
                        <option value="<?= $cCode ?>" <?= $filterCurrency === $cCode ? 'selected' : '' ?>><?= htmlspecialchars($cCode) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($filterType || $filterProjectId || $filterCurrency): ?>
                    <a href="client_view.php?id=<?= $clientId ?>" class="bg-slate-100 hover:bg-slate-200 text-slate-600 font-bold px-3 py-1.5 rounded-xl">عرض الكل</a>
                <?php endif; ?>
            </form>
        </div>

        <?php if (empty($transactions)): ?>
            <div class="p-10 text-center text-slate-400 text-xs">
                لا توجد حركات مالية مسجلة مطابقة للبحث حتى الآن. ابدأ بإيداع تحويل من العميل أو تسجيل مصروف.
            </div>
        <?php else: ?>
            <!-- Mobile Cards View -->
            <div class="md:hidden divide-y divide-slate-100">
                <?php foreach ($transactions as $t):
                    $isDeposit = ($t['type'] === 'deposit');
                ?>
                    <div class="p-4 space-y-2.5">
                        <div class="flex items-start justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <span class="w-8 h-8 rounded-xl flex items-center justify-center text-sm <?= $isDeposit ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700' ?>">
                                    <i class="fa-solid <?= $isDeposit ? 'fa-arrow-down' : 'fa-arrow-up' ?>"></i>
                                </span>
                                <div>
                                    <span class="font-black text-slate-900 text-xs block"><?= htmlspecialchars($t['category']) ?></span>
                                    <span class="text-[10px] text-slate-400"><?= htmlspecialchars($t['transaction_date']) ?></span>
                                </div>
                            </div>
                            <div class="text-left">
                                <span class="text-sm font-black dir-ltr inline-block <?= $isDeposit ? 'text-emerald-600' : 'text-rose-600' ?>">
                                    <?= $isDeposit ? '+' : '-' ?><?= formatMoney($t['amount'], $t['currency']) ?>
                                </span>
                                <span class="text-[10px] text-slate-400 block dir-ltr">الرصيد: <?= formatMoney($t['balance_after'], $t['currency']) ?></span>
                            </div>
                        </div>

                        <?php if (!empty($t['project_title'])): ?>
                            <span class="inline-block text-[10px] font-bold bg-indigo-50 text-indigo-700 px-2 py-0.5 rounded-lg border border-indigo-100">
                                <i class="fa-solid fa-ship ml-1"></i><?= htmlspecialchars($t['project_title']) ?>
                            </span>
                        <?php endif; ?>

                        <?php if (!empty($t['description'])): ?>
                            <p class="text-xs text-slate-600 bg-slate-50 p-2 rounded-lg"><?= htmlspecialchars($t['description']) ?></p>
                        <?php endif; ?>

                        <?php if ((float)($t['advance_amount'] ?? 0) > 0): ?>
                            <div class="flex flex-wrap gap-1.5 text-[10px]">
                                <?php if ($isDeposit): ?>
                                    <span class="bg-emerald-50 text-emerald-800 border border-emerald-200 px-2 py-0.5 rounded-lg font-bold">
                                        سداد سلفيات العميل: <?= formatMoney($t['advance_amount'], $t['currency']) ?>
                                    </span>
                                <?php else: ?>
                                    <?php if ((float)$t['paid_from_safe'] > 0): ?>
                                        <span class="bg-slate-100 text-slate-700 border border-slate-200 px-2 py-0.5 rounded-lg font-bold">
                                            من الخزنة: <?= formatMoney($t['paid_from_safe'], $t['currency']) ?>
                                        </span>
                                    <?php endif; ?>
                                    <span class="bg-amber-100 text-amber-900 border border-amber-300 px-2 py-0.5 rounded-lg font-black">
                                        بند سلفيات العميل: +<?= formatMoney($t['advance_amount'], $t['currency']) ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <div class="flex flex-wrap items-center gap-1.5 pt-1">
                            <?php if (!empty($t['attachment_path'])): ?>
                                <button type="button" onclick="openAttachmentPreview('<?= htmlspecialchars($t['attachment_path'], ENT_QUOTES) ?>')" class="bg-amber-50 text-amber-800 border border-amber-200 px-2.5 py-1 rounded-lg text-[11px] font-bold">
                                    <i class="fa-solid fa-paperclip ml-1"></i> إيصال/مستند مرفق
                                </button>
                            <?php else: ?>
                                <button type="button" onclick="openUploadAttachmentModal(<?= $t['id'] ?>)" class="bg-slate-100 text-slate-600 px-2.5 py-1 rounded-lg text-[11px] font-bold">
                                    <i class="fa-solid fa-upload ml-1"></i> إرفاق صورة
                                </button>
                            <?php endif; ?>

                            <?php if ($isDeposit): ?>
                                <?php if (!empty($t['receipt_id'])): ?>
                                    <a href="receipt_print.php?id=<?= $t['receipt_id'] ?>" target="_blank" class="bg-indigo-600 text-white px-2.5 py-1 rounded-lg text-[11px] font-bold">
                                        <i class="fa-solid fa-print ml-1"></i> الفاتورة (<?= htmlspecialchars($t['receipt_number']) ?>)
                                    </a>
                                    <a href="view_receipt.php?r=<?= urlencode($t['receipt_number']) ?>" target="_blank" class="bg-blue-50 text-blue-700 border border-blue-200 px-2.5 py-1 rounded-lg text-[11px] font-bold">
                                        <i class="fa-solid fa-qrcode ml-1"></i> QR
                                    </a>
                                <?php else: ?>
                                    <form action="client_view.php?id=<?= $clientId ?>" method="POST" class="inline">
                                        <?= getCSRFInput() ?>
                                        <input type="hidden" name="action" value="generate_tx_receipt">
                                        <input type="hidden" name="tx_id" value="<?= $t['id'] ?>">
                                        <button type="submit" class="bg-indigo-50 text-indigo-700 border border-indigo-200 px-2.5 py-1 rounded-lg text-[11px] font-bold">
                                            <i class="fa-solid fa-file-invoice ml-1"></i> إصدار فاتورة QR
                                        </button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if (canDeleteExpenses()): ?>
                                <form action="client_view.php?id=<?= $clientId ?>" method="POST" class="inline mr-auto" onsubmit="return confirm('هل أنت متأكد من حذف هذه الحركة المالية؟ سيتم إعادة احتساب رصيد خزنة العميل.');">
                                    <?= getCSRFInput() ?>
                                    <input type="hidden" name="action" value="delete_transaction">
                                    <input type="hidden" name="tx_id" value="<?= $t['id'] ?>">
                                    <button type="submit" class="text-rose-500 hover:text-rose-700 px-2 py-1 text-xs">
                                        <i class="fa-solid fa-trash"></i>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Desktop Table View -->
            <div class="hidden md:block overflow-x-auto">
                <table class="w-full text-right text-xs">
                    <thead class="bg-slate-50 text-slate-500 font-bold border-b border-slate-200">
                        <tr>
                            <th class="p-4">التاريخ والنوع</th>
                            <th class="p-4">الشغل / المشروع</th>
                            <th class="p-4">البند والتفاصيل</th>
                            <th class="p-4">المبلغ</th>
                            <th class="p-4">الرصيد بعد</th>
                            <th class="p-4">إيصال التحويل / المرفق</th>
                            <th class="p-4">الفاتورة والإجراءات</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 text-slate-700">
                        <?php foreach ($transactions as $t):
                            $isDeposit = ($t['type'] === 'deposit');
                        ?>
                            <tr class="hover:bg-slate-50/80 transition">
                                <td class="p-4 whitespace-nowrap">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold <?= $isDeposit ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' ?>">
                                        <i class="fa-solid <?= $isDeposit ? 'fa-arrow-down' : 'fa-arrow-up' ?> ml-1"></i>
                                        <?= $isDeposit ? 'تحويل / إيداع' : 'مصروف / سداد' ?>
                                    </span>
                                    <span class="block text-[11px] text-slate-500 mt-1"><?= htmlspecialchars($t['transaction_date']) ?></span>
                                </td>
                                <td class="p-4">
                                    <?php if (!empty($t['project_title'])): ?>
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-lg bg-indigo-50 text-indigo-700 border border-indigo-100 font-bold text-[11px]">
                                            <?= htmlspecialchars($t['project_title']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-slate-400">حساب عام</span>
                                    <?php endif; ?>
                                </td>
                                <td class="p-4 max-w-xs">
                                    <span class="font-extrabold text-slate-900 block"><?= htmlspecialchars($t['category']) ?></span>
                                    <?php if (!empty($t['description'])): ?>
                                        <span class="text-[11px] text-slate-500 block mt-0.5"><?= htmlspecialchars($t['description']) ?></span>
                                    <?php endif; ?>
                                    <?php if ((float)($t['advance_amount'] ?? 0) > 0): ?>
                                        <div class="flex flex-wrap gap-1 mt-1.5 text-[10px]">
                                            <?php if ($isDeposit): ?>
                                                <span class="bg-emerald-50 text-emerald-800 border border-emerald-200 px-2 py-0.5 rounded-md font-bold">
                                                    سداد سلفيات: <?= formatMoney($t['advance_amount'], $t['currency']) ?>
                                                </span>
                                            <?php else: ?>
                                                <?php if ((float)$t['paid_from_safe'] > 0): ?>
                                                    <span class="bg-slate-100 text-slate-700 border border-slate-200 px-2 py-0.5 rounded-md font-bold">
                                                        من الخزنة: <?= formatMoney($t['paid_from_safe'], $t['currency']) ?>
                                                    </span>
                                                <?php endif; ?>
                                                <span class="bg-amber-100 text-amber-900 border border-amber-300 px-2 py-0.5 rounded-md font-black">
                                                    بند سلفيات العميل: +<?= formatMoney($t['advance_amount'], $t['currency']) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="p-4 whitespace-nowrap font-black text-sm dir-ltr text-right <?= $isDeposit ? 'text-emerald-600' : 'text-rose-600' ?>">
                                    <?= $isDeposit ? '+' : '-' ?><?= formatMoney($t['amount'], $t['currency']) ?>
                                </td>
                                <td class="p-4 whitespace-nowrap font-bold dir-ltr text-right <?= (float)$t['balance_after'] >= 0 ? 'text-slate-700' : 'text-rose-600' ?>">
                                    <?= formatMoney($t['balance_after'], $t['currency']) ?>
                                </td>
                                <td class="p-4 whitespace-nowrap">
                                    <?php if (!empty($t['attachment_path'])): ?>
                                        <button type="button" onclick="openAttachmentPreview('<?= htmlspecialchars($t['attachment_path'], ENT_QUOTES) ?>')" class="inline-flex items-center bg-amber-50 hover:bg-amber-100 text-amber-800 border border-amber-200 px-2.5 py-1 rounded-lg text-[11px] font-bold transition">
                                            <i class="fa-solid fa-paperclip ml-1"></i> عرض المرفق
                                        </button>
                                        <button type="button" onclick="openUploadAttachmentModal(<?= $t['id'] ?>)" class="text-slate-400 hover:text-indigo-600 p-1 text-xs" title="تحديث المرفق">
                                            <i class="fa-solid fa-rotate"></i>
                                        </button>
                                    <?php else: ?>
                                        <button type="button" onclick="openUploadAttachmentModal(<?= $t['id'] ?>)" class="inline-flex items-center bg-slate-100 hover:bg-slate-200 text-slate-600 px-2.5 py-1 rounded-lg text-[11px] font-bold transition">
                                            <i class="fa-solid fa-upload ml-1"></i> إرفاق إيصال
                                        </button>
                                    <?php endif; ?>
                                </td>
                                <td class="p-4 whitespace-nowrap">
                                    <div class="flex items-center gap-1.5">
                                        <?php if ($isDeposit): ?>
                                            <?php if (!empty($t['receipt_id'])): ?>
                                                <a href="receipt_print.php?id=<?= $t['receipt_id'] ?>" target="_blank" class="inline-flex items-center bg-indigo-600 hover:bg-indigo-700 text-white px-2.5 py-1 rounded-lg text-[11px] font-bold transition">
                                                    <i class="fa-solid fa-print ml-1"></i> <?= htmlspecialchars($t['receipt_number']) ?>
                                                </a>
                                                <a href="view_receipt.php?r=<?= urlencode($t['receipt_number']) ?>" target="_blank" class="inline-flex items-center bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200 px-2 py-1 rounded-lg text-[11px] font-bold transition" title="رابط الفاتورة والـ QR">
                                                    <i class="fa-solid fa-qrcode"></i>
                                                </a>
                                            <?php else: ?>
                                                <form action="client_view.php?id=<?= $clientId ?>" method="POST" class="inline">
                                                    <?= getCSRFInput() ?>
                                                    <input type="hidden" name="action" value="generate_tx_receipt">
                                                    <input type="hidden" name="tx_id" value="<?= $t['id'] ?>">
                                                    <button type="submit" class="inline-flex items-center bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 px-2.5 py-1 rounded-lg text-[11px] font-bold transition">
                                                        <i class="fa-solid fa-file-invoice ml-1"></i> إصدار فاتورة
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        <?php endif; ?>

                                        <?php if (canDeleteExpenses()): ?>
                                            <form action="client_view.php?id=<?= $clientId ?>" method="POST" class="inline" onsubmit="return confirm('حذف هذه الحركة سيعيد حساب رصيد خزنة العميل. هل أنت متأكد؟');">
                                                <?= getCSRFInput() ?>
                                                <input type="hidden" name="action" value="delete_transaction">
                                                <input type="hidden" name="tx_id" value="<?= $t['id'] ?>">
                                                <button type="submit" class="p-1.5 text-slate-400 hover:text-rose-600 rounded-lg hover:bg-rose-50 transition" title="حذف الحركة">
                                                    <i class="fa-solid fa-trash"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- MODAL 1: ADD PROJECT / JOB -->
<div id="add-project-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
    <div class="modal-backdrop fixed inset-0"></div>
    <div class="relative bg-white rounded-3xl shadow-2xl max-w-xl w-full p-6 modal-animate-enter z-10 border border-slate-100 my-auto max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
            <h3 class="font-black text-slate-800 text-lg">إضافة شغل / طلبية / حاوية للعميل</h3>
            <button onclick="closeModal('add-project-modal')" class="text-slate-400 hover:text-slate-600 text-lg"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form action="client_view.php?id=<?= $clientId ?>" method="POST" class="space-y-3.5">
            <?= getCSRFInput() ?>
            <input type="hidden" name="action" value="create_project">
            <input type="hidden" name="client_id" value="<?= $clientId ?>">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">اسم الطلبية / الشغل <span class="text-red-500">*</span></label>
                    <input type="text" name="title" required placeholder="مثال: فيتنج الوسام / حاوية 40 قدم..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:ring-2 focus:ring-indigo-500 focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">اسم العميل / الشركة الفرعية (اختياري)</label>
                    <input type="text" name="sub_client" placeholder="مثال: الوسام، مدخلات، العسيري..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <div class="p-3 bg-slate-50 rounded-2xl border border-slate-200/80 space-y-2.5">
                <p class="text-[11px] font-black text-slate-700">تفصيل تكلفة الطلبية (اختياري — يُجمع تلقائياً في الإجمالي)</p>
                <div class="grid grid-cols-2 sm:grid-cols-5 gap-2">
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">قيمة الطلبية</label>
                        <input type="number" step="0.01" min="0" name="order_cost" value="0" oninput="syncProjectTotal('add')" id="add_order_cost" class="w-full bg-white border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">العمولة</label>
                        <input type="number" step="0.01" min="0" name="commission_cost" value="0" oninput="syncProjectTotal('add')" id="add_commission_cost" class="w-full bg-white border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">الشحن</label>
                        <input type="number" step="0.01" min="0" name="shipping_cost" value="0" oninput="syncProjectTotal('add')" id="add_shipping_cost" class="w-full bg-white border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">المستندات</label>
                        <input type="number" step="0.01" min="0" name="docs_cost" value="0" oninput="syncProjectTotal('add')" id="add_docs_cost" class="w-full bg-white border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">سابر / CargoX</label>
                        <input type="number" step="0.01" min="0" name="saber_cost" value="0" oninput="syncProjectTotal('add')" id="add_saber_cost" class="w-full bg-white border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold">
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3 pt-1">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">إجمالي الطلبية المتفق عليه</label>
                        <input type="number" step="0.01" min="0" name="agreed_amount" id="add_agreed_amount" value="0.00" placeholder="4000" class="w-full bg-white border border-indigo-300 rounded-xl px-3 py-2 text-xs font-black text-indigo-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">العملة</label>
                        <select name="currency" class="w-full bg-white border border-slate-300 rounded-xl px-2.5 py-2 text-xs font-bold focus:outline-none">
                            <?php foreach (getSupportedCurrencies() as $cCode => $cLabel): ?>
                                <option value="<?= $cCode ?>" <?= $cCode === '$' ? 'selected' : '' ?>><?= htmlspecialchars($cLabel) ?> (<?= htmlspecialchars($cCode) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">حالة الطلبية</label>
                    <select name="status" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <option value="active">قيد التنفيذ (Open)</option>
                        <option value="pending">بانتظار الدفع (Pending)</option>
                        <option value="completed">مكتمل (Done)</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">هل تم الشحن؟</label>
                    <select name="shipping_status" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <option value="Pending">Pending</option>
                        <option value="Done">Done</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">حالة المستندات</label>
                    <select name="docs_status" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <option value="Pending">Pending</option>
                        <option value="Done">Done</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">تاريخ البدء</label>
                    <input type="date" name="start_date" value="<?= date('Y-m-d') ?>" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">تاريخ الشحن</label>
                    <input type="date" name="shipping_date" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">رقم الحاوية / البوليصة</label>
                    <input type="text" name="container_bl" placeholder="B/L or Container #" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">تاريخ الوصول</label>
                    <input type="date" name="arrival_date" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">تفاصيل ومواصفات الشغل</label>
                <textarea name="description" rows="2" placeholder="اسم المصنع، مواصفات الحاوية، الميناء..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none"></textarea>
            </div>

            <div class="flex items-center space-x-2 space-x-reverse pt-2">
                <button type="submit" class="flex-1 bg-indigo-600 hover:bg-indigo-700 text-white font-bold py-2.5 px-4 rounded-xl shadow-md transition text-xs">حفظ الشغل / المشروع</button>
                <button type="button" onclick="closeModal('add-project-modal')" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold py-2.5 px-4 rounded-xl transition text-xs">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 2: EDIT PROJECT -->
<div id="edit-project-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
    <div class="modal-backdrop fixed inset-0"></div>
    <div class="relative bg-white rounded-3xl shadow-2xl max-w-xl w-full p-6 modal-animate-enter z-10 border border-slate-100 my-auto max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
            <h3 class="font-black text-slate-800 text-lg">تعديل بيانات الشغل / الطلبية</h3>
            <button onclick="closeModal('edit-project-modal')" class="text-slate-400 hover:text-slate-600 text-lg"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form action="client_view.php?id=<?= $clientId ?>" method="POST" class="space-y-3.5">
            <?= getCSRFInput() ?>
            <input type="hidden" name="action" value="update_project">
            <input type="hidden" name="client_id" value="<?= $clientId ?>">
            <input type="hidden" name="project_id" id="edit_proj_id">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">اسم الطلبية / المشروع <span class="text-red-500">*</span></label>
                    <input type="text" name="title" id="edit_proj_title" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">اسم العميل / الشركة الفرعية</label>
                    <input type="text" name="sub_client" id="edit_proj_sub_client" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <div class="p-3 bg-slate-50 rounded-2xl border border-slate-200/80 space-y-2.5">
                <p class="text-[11px] font-black text-slate-700">تفصيل تكلفة الطلبية</p>
                <div class="grid grid-cols-2 sm:grid-cols-5 gap-2">
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">قيمة الطلبية</label>
                        <input type="number" step="0.01" min="0" name="order_cost" id="edit_order_cost" oninput="syncProjectTotal('edit')" class="w-full bg-white border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">العمولة</label>
                        <input type="number" step="0.01" min="0" name="commission_cost" id="edit_commission_cost" oninput="syncProjectTotal('edit')" class="w-full bg-white border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">الشحن</label>
                        <input type="number" step="0.01" min="0" name="shipping_cost" id="edit_shipping_cost" oninput="syncProjectTotal('edit')" class="w-full bg-white border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">المستندات</label>
                        <input type="number" step="0.01" min="0" name="docs_cost" id="edit_docs_cost" oninput="syncProjectTotal('edit')" class="w-full bg-white border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-slate-600 mb-1">سابر / CargoX</label>
                        <input type="number" step="0.01" min="0" name="saber_cost" id="edit_saber_cost" oninput="syncProjectTotal('edit')" class="w-full bg-white border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold">
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-3 pt-1">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">إجمالي الطلبية</label>
                        <input type="number" step="0.01" min="0" name="agreed_amount" id="edit_proj_amount" class="w-full bg-white border border-indigo-300 rounded-xl px-3 py-2 text-xs font-black text-indigo-700 focus:outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">العملة</label>
                        <select name="currency" id="edit_proj_currency" class="w-full bg-white border border-slate-300 rounded-xl px-2.5 py-2 text-xs font-bold focus:outline-none">
                            <?php foreach (getSupportedCurrencies() as $cCode => $cLabel): ?>
                                <option value="<?= $cCode ?>"><?= htmlspecialchars($cLabel) ?> (<?= htmlspecialchars($cCode) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">الحالة</label>
                    <select name="status" id="edit_proj_status" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <option value="active">قيد التنفيذ</option>
                        <option value="pending">بانتظار الدفع</option>
                        <option value="completed">مكتمل</option>
                        <option value="cancelled">ملغي</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">هل تم الشحن؟</label>
                    <select name="shipping_status" id="edit_proj_shipping_status" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <option value="Pending">Pending</option>
                        <option value="Done">Done</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">حالة المستندات</label>
                    <select name="docs_status" id="edit_proj_docs_status" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <option value="Pending">Pending</option>
                        <option value="Done">Done</option>
                    </select>
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">تاريخ البدء</label>
                    <input type="date" name="start_date" id="edit_proj_date" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">تاريخ الشحن</label>
                    <input type="date" name="shipping_date" id="edit_proj_shipping_date" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">رقم الحاوية / البوليصة</label>
                    <input type="text" name="container_bl" id="edit_proj_container_bl" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
                <div>
                    <label class="block text-[11px] font-bold text-slate-700 mb-1">تاريخ الوصول</label>
                    <input type="date" name="arrival_date" id="edit_proj_arrival_date" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">تفاصيل إضافية</label>
                <textarea name="description" id="edit_proj_desc" rows="2" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none"></textarea>
            </div>

            <div class="flex items-center space-x-2 space-x-reverse pt-2">
                <button type="submit" class="flex-1 bg-indigo-600 hover:bg-indigo-700 text-white font-bold py-2.5 px-4 rounded-xl shadow-md transition text-xs">حفظ التعديلات</button>
                <button type="button" onclick="closeModal('edit-project-modal')" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold py-2.5 px-4 rounded-xl transition text-xs">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 3: CLIENT DEPOSIT / TRANSFER -->
<div id="client-deposit-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
    <div class="modal-backdrop fixed inset-0"></div>
    <div class="relative bg-white rounded-3xl shadow-2xl max-w-lg w-full p-6 modal-animate-enter z-10 border border-slate-100 my-auto max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
            <div class="flex items-center gap-2">
                <div class="w-9 h-9 rounded-xl bg-emerald-100 text-emerald-600 flex items-center justify-center">
                    <i class="fa-solid fa-circle-plus"></i>
                </div>
                <div>
                    <h3 class="font-black text-slate-800 text-base">استلام تحويل / إيداع في خزنة العميل</h3>
                    <p class="text-[11px] text-slate-500"><?= htmlspecialchars($client['name']) ?></p>
                </div>
            </div>
            <button onclick="closeModal('client-deposit-modal')" class="text-slate-400 hover:text-slate-600 text-lg"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form action="client_view.php?id=<?= $clientId ?>" method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= getCSRFInput() ?>
            <input type="hidden" name="action" value="client_deposit">
            <input type="hidden" name="client_id" value="<?= $clientId ?>">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">المبلغ المستلم والعملة <span class="text-red-500">*</span></label>
                <div class="flex gap-2">
                    <input type="number" step="0.01" min="0.01" name="amount" required placeholder="1000.00" class="flex-1 text-xl font-black bg-slate-50 border border-slate-300 rounded-xl px-4 py-2 text-emerald-600 focus:bg-white focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                    <select name="currency" id="dep_currency" class="w-36 bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <?php foreach (getSupportedCurrencies() as $cCode => $cLabel): ?>
                            <option value="<?= $cCode ?>" <?= $cCode === '$' ? 'selected' : '' ?>><?= htmlspecialchars($cLabel) ?> (<?= htmlspecialchars($cCode) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">الشغل / المشروع المرتبط</label>
                    <select name="project_id" id="dep_project_id" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <option value="">-- حساب العميل العام --</option>
                        <?php foreach ($projects as $p): ?>
                            <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">طريقة التحويل / الاستلام</label>
                    <select name="payment_method" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <option value="تحويل بنكي">تحويل بنكي</option>
                        <option value="نقداً كاش">نقداً كاش</option>
                        <option value="إنستاباي / محفظة">إنستاباي / محفظة</option>
                        <option value="ويسترن يونيون / صرافة">ويسترن يونيون / صرافة</option>
                        <option value="شيك">شيك</option>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">بيان الدفعة <span class="text-red-500">*</span></label>
                    <input type="text" name="category" required value="دفعة تحويل من العميل" placeholder="مثال: دفعة مقدمة حاوية..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">تاريخ التحويل</label>
                    <input type="date" name="transaction_date" value="<?= date('Y-m-d') ?>" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">اسم العميل / الشركة الفرعية (اختياري)</label>
                    <input type="text" name="sub_client" placeholder="مثال: الوسام، مدخلات، العسيري..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">رقم المرجع / الحوالة (اختياري)</label>
                    <input type="text" name="reference_no" placeholder="رقم المرجع البنكي..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">إرفاق صورة / PDF إيصال التحويل البنكي من العميل</label>
                <input type="file" name="attachment" accept=".png,.jpg,.jpeg,.webp,.pdf" class="w-full text-xs text-slate-600 file:ml-3 file:py-2 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-amber-50 file:text-amber-800 hover:file:bg-amber-100 bg-slate-50 border border-slate-300 rounded-xl p-1">
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">ملاحظات إضافية</label>
                <input type="text" name="description" placeholder="رقم الحوالة، البنك المحول منه، ملاحظات..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
            </div>

            <div class="space-y-2 pt-1">
                <div class="flex items-center space-x-2 space-x-reverse p-2.5 rounded-xl bg-indigo-50 border border-indigo-200">
                    <input type="checkbox" id="dep_issue_receipt" name="issue_receipt" value="1" checked class="rounded text-indigo-600 w-4 h-4">
                    <label for="dep_issue_receipt" class="text-xs font-bold text-indigo-900 cursor-pointer">
                        إصدار فاتورة / إيصال استلام إلكتروني (مع QR) تلقائياً للعميل
                    </label>
                </div>
            </div>

            <div class="flex items-center space-x-2 space-x-reverse pt-2">
                <button type="submit" class="flex-1 bg-emerald-600 hover:bg-emerald-700 text-white font-bold py-2.5 px-4 rounded-xl shadow-md transition text-xs">
                    تأكيد الإيداع في خزنة العميل
                </button>
                <button type="button" onclick="closeModal('client-deposit-modal')" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold py-2.5 px-4 rounded-xl transition text-xs">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 4: CLIENT EXPENSE / FACTORY PAYMENT -->
<div id="client-expense-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
    <div class="modal-backdrop fixed inset-0"></div>
    <div class="relative bg-white rounded-3xl shadow-2xl max-w-lg w-full p-6 modal-animate-enter z-10 border border-slate-100 my-auto max-h-[92vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
            <div class="flex items-center gap-2">
                <div class="w-9 h-9 rounded-xl bg-rose-100 text-rose-600 flex items-center justify-center">
                    <i class="fa-solid fa-circle-minus"></i>
                </div>
                <div>
                    <h3 class="font-black text-slate-800 text-base">صرف مصروف / سداد لمصنع من خزنة العميل</h3>
                    <p class="text-[11px] text-slate-500"><?= htmlspecialchars($client['name']) ?></p>
                </div>
            </div>
            <button onclick="closeModal('client-expense-modal')" class="text-slate-400 hover:text-slate-600 text-lg"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form action="client_view.php?id=<?= $clientId ?>" method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= getCSRFInput() ?>
            <input type="hidden" name="action" value="client_expense">
            <input type="hidden" name="client_id" value="<?= $clientId ?>">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">المبلغ المصروف والعملة <span class="text-red-500">*</span></label>
                <div class="flex gap-2">
                    <input type="number" step="0.01" min="0.01" name="amount" required placeholder="0.00" class="flex-1 text-xl font-black bg-slate-50 border border-slate-300 rounded-xl px-4 py-2 text-rose-600 focus:bg-white focus:ring-2 focus:ring-rose-500 focus:outline-none">
                    <select name="currency" id="exp_currency" class="w-36 bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <?php foreach (getSupportedCurrencies() as $cCode => $cLabel): ?>
                            <option value="<?= $cCode ?>" <?= $cCode === '$' ? 'selected' : '' ?>><?= htmlspecialchars($cLabel) ?> (<?= htmlspecialchars($cCode) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">الشغل / المشروع المرتبط</label>
                    <select name="project_id" id="exp_project_id" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                        <option value="">-- حساب العميل العام --</option>
                        <?php foreach ($projects as $p): ?>
                            <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">تاريخ الصرف</label>
                    <input type="date" name="transaction_date" value="<?= date('Y-m-d') ?>" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none">
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">بند المصروف / الجهة المدفوع لها <span class="text-red-500">*</span></label>
                <input type="text" list="exp_categories_datalist" name="category" required placeholder="مثال: سداد لمصنع كوانزو / حجز حاوية / تخليص جمركي" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs font-bold focus:bg-white focus:outline-none">
                <datalist id="exp_categories_datalist">
                    <?php foreach ($suggestedExpenseCategories as $catName): ?>
                        <option value="<?= htmlspecialchars($catName) ?>">
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">إرفاق فاتورة المصنع / مستند الصرف (صورة أو PDF)</label>
                <input type="file" name="attachment" accept=".png,.jpg,.jpeg,.webp,.pdf" class="w-full text-xs text-slate-600 file:ml-3 file:py-2 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-amber-50 file:text-amber-800 hover:file:bg-amber-100 bg-slate-50 border border-slate-300 rounded-xl p-1">
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">تفاصيل إضافية</label>
                <textarea name="description" rows="2" placeholder="رقم الفاتورة، اسم المصنع، ملاحظات..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-xs focus:bg-white focus:outline-none"></textarea>
            </div>

            <div class="space-y-2 pt-1">
                <div class="p-2.5 rounded-xl bg-amber-50 border border-amber-200 text-xs font-bold text-amber-900 flex items-start gap-2">
                    <i class="fa-solid fa-circle-info text-amber-600 mt-0.5"></i>
                    <span>لن يتم رفض المصروف إذا لم يكفِ رصيد خزنة العميل — يُخصم المتاح في الخزنة ويُرحَّل الفرق تلقائياً إلى <strong>بند سلفيات العميل</strong>.</span>
                </div>
            </div>

            <div class="flex items-center space-x-2 space-x-reverse pt-2">
                <button type="submit" class="flex-1 bg-rose-600 hover:bg-rose-700 text-white font-bold py-2.5 px-4 rounded-xl shadow-md transition text-xs">
                    تأكيد خصم المصروف من خزنة العميل
                </button>
                <button type="button" onclick="closeModal('client-expense-modal')" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold py-2.5 px-4 rounded-xl transition text-xs">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 5: UPLOAD ATTACHMENT ON EXISTING TRANSACTION -->
<div id="upload-att-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4">
    <div class="modal-backdrop fixed inset-0"></div>
    <div class="relative bg-white rounded-3xl shadow-2xl max-w-sm w-full p-6 modal-animate-enter z-10 border border-slate-100">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
            <h3 class="font-black text-slate-800 text-base">إرفاق إيصال التحويل / المستند</h3>
            <button onclick="closeModal('upload-att-modal')" class="text-slate-400 hover:text-slate-600 text-lg"><i class="fa-solid fa-xmark"></i></button>
        </div>

        <form action="client_view.php?id=<?= $clientId ?>" method="POST" enctype="multipart/form-data" class="space-y-4">
            <?= getCSRFInput() ?>
            <input type="hidden" name="action" value="upload_tx_attachment">
            <input type="hidden" name="tx_id" id="att_tx_id">

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">اختر ملف الصورة أو PDF</label>
                <input type="file" name="attachment" required accept=".png,.jpg,.jpeg,.webp,.pdf" class="w-full text-xs text-slate-600 file:ml-3 file:py-2 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-bold file:bg-amber-50 file:text-amber-800 bg-slate-50 border border-slate-300 rounded-xl p-1">
            </div>

            <div class="flex gap-2">
                <button type="submit" class="flex-1 bg-indigo-600 hover:bg-indigo-700 text-white font-bold py-2.5 rounded-xl text-xs">رفع وحفظ المرفق</button>
                <button type="button" onclick="closeModal('upload-att-modal')" class="bg-slate-100 text-slate-700 font-semibold py-2.5 px-4 rounded-xl text-xs">إلغاء</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL 6: ATTACHMENT PREVIEW MODAL -->
<div id="preview-att-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/80 backdrop-blur-xs p-4">
    <div class="modal-backdrop fixed inset-0"></div>
    <div class="relative bg-white rounded-3xl shadow-2xl max-w-2xl w-full p-5 modal-animate-enter z-10">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-3">
            <h3 class="font-black text-slate-800 text-sm">معاينة الإيصال / المستند المرفق</h3>
            <div class="flex items-center gap-2">
                <a id="att_download_link" href="#" target="_blank" class="text-xs font-bold bg-indigo-50 text-indigo-700 px-3 py-1 rounded-lg border border-indigo-200">
                    <i class="fa-solid fa-up-right-from-square ml-1"></i> فتح بحجم كامل
                </a>
                <button onclick="closeModal('preview-att-modal')" class="text-slate-400 hover:text-slate-600 text-lg p-1"><i class="fa-solid fa-xmark"></i></button>
            </div>
        </div>
        <div id="att_preview_body" class="max-h-[75vh] overflow-auto flex items-center justify-center bg-slate-50 rounded-2xl p-3 border border-slate-200"></div>
    </div>
</div>

<script>
function openDepositModal(projId = '', curr = '$') {
    if (projId) {
        document.getElementById('dep_project_id').value = projId;
    }
    if (curr) {
        document.getElementById('dep_currency').value = curr;
    }
    openModal('client-deposit-modal');
}

function openExpenseModal(projId = '', curr = '$') {
    if (projId) {
        document.getElementById('exp_project_id').value = projId;
    }
    if (curr) {
        document.getElementById('exp_currency').value = curr;
    }
    openModal('client-expense-modal');
}

function syncProjectTotal(prefix) {
    const o = parseFloat(document.getElementById(prefix + '_order_cost')?.value || 0) || 0;
    const c = parseFloat(document.getElementById(prefix + '_commission_cost')?.value || 0) || 0;
    const s = parseFloat(document.getElementById(prefix + '_shipping_cost')?.value || 0) || 0;
    const d = parseFloat(document.getElementById(prefix + '_docs_cost')?.value || 0) || 0;
    const sb = parseFloat(document.getElementById(prefix + '_saber_cost')?.value || 0) || 0;
    const sum = o + c + s + d + sb;
    const targetId = prefix === 'add' ? 'add_agreed_amount' : 'edit_proj_amount';
    const el = document.getElementById(targetId);
    if (el && sum > 0) {
        el.value = sum.toFixed(2);
    }
}

function openEditProjectModal(p) {
    document.getElementById('edit_proj_id').value = p.id;
    document.getElementById('edit_proj_title').value = p.title || '';
    document.getElementById('edit_proj_sub_client').value = p.sub_client || '';
    document.getElementById('edit_order_cost').value = p.order_cost || '0';
    document.getElementById('edit_commission_cost').value = p.commission_cost || '0';
    document.getElementById('edit_shipping_cost').value = p.shipping_cost || '0';
    document.getElementById('edit_docs_cost').value = p.docs_cost || '0';
    document.getElementById('edit_saber_cost').value = p.saber_cost || '0';
    document.getElementById('edit_proj_amount').value = p.agreed_amount || '0';
    document.getElementById('edit_proj_currency').value = p.currency || '$';
    document.getElementById('edit_proj_status').value = p.status || 'active';
    document.getElementById('edit_proj_shipping_status').value = p.shipping_status || 'Pending';
    document.getElementById('edit_proj_docs_status').value = p.docs_status || 'Pending';
    document.getElementById('edit_proj_date').value = p.start_date || '';
    document.getElementById('edit_proj_shipping_date').value = p.shipping_date || '';
    document.getElementById('edit_proj_container_bl').value = p.container_bl || '';
    document.getElementById('edit_proj_arrival_date').value = p.arrival_date || '';
    document.getElementById('edit_proj_desc').value = p.description || '';
    openModal('edit-project-modal');
}

function openUploadAttachmentModal(txId) {
    document.getElementById('att_tx_id').value = txId;
    openModal('upload-att-modal');
}

function openAttachmentPreview(path) {
    const body = document.getElementById('att_preview_body');
    const dl = document.getElementById('att_download_link');
    dl.href = path;
    if (path.toLowerCase().endsWith('.pdf')) {
        body.innerHTML = `<iframe src="${path}" class="w-full h-[65vh] rounded-xl border-0"></iframe>`;
    } else {
        body.innerHTML = `<img src="${path}" alt="مرفق الإيصال" class="max-w-full max-h-[70vh] rounded-xl shadow-sm object-contain">`;
    }
    openModal('preview-att-modal');
}

function copyText(url) {
    if (navigator.clipboard) {
        navigator.clipboard.writeText(url).then(() => {
            alert('تم نسخ الرابط بنجاح! يمكنك إرساله مباشرة للعميل.');
        });
    } else {
        prompt('انسخ الرابط التالي:', url);
    }
}
</script>

<?php include_once __DIR__ . '/includes/footer.php'; ?>
