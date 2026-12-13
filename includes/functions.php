<?php
/**
 * Global Utility Functions
 */

function sanitize(string $data): string {
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

function formatMoney(float|int|string $amount, string $currency = 'ج.م'): string {
    $num = (float)$amount;
    return number_format($num, 2, '.', ',') . ' ' . $currency;
}

function setFlash(string $type, string $message): void {
    if (!isset($_SESSION['flash'])) {
        $_SESSION['flash'] = [];
    }
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function getFlashes(): array {
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flashes;
}

function generateCSRFToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCSRFToken(?string $token): bool {
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

function getCSRFInput(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(generateCSRFToken()) . '">';
}

/**
 * Ensures the multi-currency safe balances table exists.
 */
function ensureSafeBalancesTable(): void {
    static $ensured = false;
    if ($ensured) return;
    $db = getDBConnection();
    $db->exec("
        CREATE TABLE IF NOT EXISTS safe_balances (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            company_id INTEGER NOT NULL,
            safe_id INTEGER NOT NULL,
            currency VARCHAR(20) NOT NULL,
            balance DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(safe_id, currency)
        )
    ");
    $ensured = true;
}

/**
 * Ensures payrolls table has currency column.
 */
function ensurePayrollCurrencyColumn(): void {
    static $ensured = false;
    if ($ensured) return;
    try {
        $db = getDBConnection();
        $cols = $db->query("PRAGMA table_info(payrolls)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!empty($cols) && !in_array('currency', $cols)) {
            $db->exec("ALTER TABLE payrolls ADD COLUMN currency VARCHAR(20) DEFAULT 'ج.م'");
        }
    } catch (Exception $e) {}
    $ensured = true;
}

/**
 * Returns associative array of currency => balance for a safe (e.g. ['ج.م' => 1000.00, '$' => 500.00])
 */
function getSafeBalances(int $safeId): array {
    ensureSafeBalancesTable();
    $db = getDBConnection();

    $stmt = $db->prepare("SELECT currency, balance FROM safe_balances WHERE safe_id = :sid ORDER BY id ASC");
    $stmt->execute([':sid' => $safeId]);
    $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    if (empty($rows)) {
        // Automatically sync from safe_transactions if table is empty
        $rows = syncSafeBalances($safeId);
    }

    return $rows;
}

/**
 * Returns the balance of a specific currency in a safe
 */
function getSafeBalance(int $safeId, string $currency): float {
    ensureSafeBalancesTable();
    $db = getDBConnection();
    $stmt = $db->prepare("SELECT balance FROM safe_balances WHERE safe_id = :sid AND currency = :curr LIMIT 1");
    $stmt->execute([':sid' => $safeId, ':curr' => $currency]);
    $val = $stmt->fetchColumn();
    if ($val !== false && $val !== null) {
        return (float)$val;
    }

    $all = syncSafeBalances($safeId);
    return (float)($all[$currency] ?? 0.00);
}

/**
 * Recalculates safe balances per currency from transaction history
 */
function syncSafeBalances(int $safeId): array {
    ensureSafeBalancesTable();
    $db = getDBConnection();

    // Get company_id and default balance of safe
    $safeStmt = $db->prepare("SELECT s.*, c.currency as company_currency FROM safes s LEFT JOIN companies c ON s.company_id = c.id WHERE s.id = :sid");
    $safeStmt->execute([':sid' => $safeId]);
    $safe = $safeStmt->fetch();
    if (!$safe) return [];

    $companyId = (int)$safe['company_id'];
    $defaultCurrency = !empty($safe['company_currency']) ? $safe['company_currency'] : 'ج.م';

    // Calculate net per currency from safe_transactions
    $txStmt = $db->prepare("
        SELECT currency,
               COALESCE(SUM(CASE WHEN type = 'deposit' THEN amount ELSE -amount END), 0) as net_bal
        FROM safe_transactions
        WHERE safe_id = :sid
        GROUP BY currency
    ");
    $txStmt->execute([':sid' => $safeId]);
    $results = $txStmt->fetchAll(PDO::FETCH_ASSOC);

    $balances = [];
    $now = date('Y-m-d H:i:s');

    if (empty($results)) {
        // No transactions: use the balance in safes table with default currency
        $balances[$defaultCurrency] = (float)$safe['balance'];
        $ins = $db->prepare("
            INSERT INTO safe_balances (company_id, safe_id, currency, balance, updated_at)
            VALUES (:cid, :sid, :curr, :bal, :now)
            ON CONFLICT(safe_id, currency) DO UPDATE SET balance = :bal, updated_at = :now
        ");
        $ins->execute([
            ':cid' => $companyId,
            ':sid' => $safeId,
            ':curr' => $defaultCurrency,
            ':bal' => (float)$safe['balance'],
            ':now' => $now
        ]);
    } else {
        foreach ($results as $r) {
            $curr = trim($r['currency']);
            if (empty($curr)) $curr = $defaultCurrency;
            $net = (float)$r['net_bal'];
            $balances[$curr] = $net;

            $ins = $db->prepare("
                INSERT INTO safe_balances (company_id, safe_id, currency, balance, updated_at)
                VALUES (:cid, :sid, :curr, :bal, :now)
                ON CONFLICT(safe_id, currency) DO UPDATE SET balance = :bal, updated_at = :now
            ");
            $ins->execute([
                ':cid' => $companyId,
                ':sid' => $safeId,
                ':curr' => $curr,
                ':bal' => $net,
                ':now' => $now
            ]);
        }
    }

    // Ensure default currency is represented
    if (!isset($balances[$defaultCurrency])) {
        $balances[$defaultCurrency] = 0.00;
        $ins = $db->prepare("
            INSERT INTO safe_balances (company_id, safe_id, currency, balance, updated_at)
            VALUES (:cid, :sid, :curr, 0.00, :now)
            ON CONFLICT(safe_id, currency) DO UPDATE SET balance = 0.00, updated_at = :now
        ");
        $ins->execute([
            ':cid' => $companyId,
            ':sid' => $safeId,
            ':curr' => $defaultCurrency,
            ':now' => $now
        ]);
    }

    // Keep safes.balance updated to the default/primary currency balance
    $updSafe = $db->prepare("UPDATE safes SET balance = :bal WHERE id = :sid");
    $updSafe->execute([':bal' => (float)($balances[$defaultCurrency] ?? 0.00), ':sid' => $safeId]);

    return $balances;
}

/**
 * Gets or creates the primary safe for a given company with multi-currency balances attached.
 */
function getCompanyMainSafe(int $companyId): array {
    $db = getDBConnection();
    ensureSafeBalancesTable();
    $stmt = $db->prepare("SELECT * FROM safes WHERE company_id = :cid ORDER BY id ASC LIMIT 1");
    $stmt->execute([':cid' => $companyId]);
    $safe = $stmt->fetch();

    if (!$safe) {
        $now = date('Y-m-d H:i:s');
        $create = $db->prepare("INSERT INTO safes (company_id, name, balance, created_at) VALUES (:cid, 'الخزنة الرئيسية', 0.00, :now)");
        $create->execute([':cid' => $companyId, ':now' => $now]);
        $newId = (int)$db->lastInsertId();
        $safe = [
            'id' => $newId,
            'company_id' => $companyId,
            'name' => 'الخزنة الرئيسية',
            'balance' => 0.00,
            'created_at' => $now
        ];
    }

    $safe['balances'] = getSafeBalances((int)$safe['id']);
    return $safe;
}

/**
 * Executes a safe transaction (deposit, expense, salary) atomically per currency with lock.
 */
function recordSafeTransaction(
    int $companyId,
    int $safeId,
    int $userId,
    string $type, // 'deposit' or 'expense' or 'salary'
    string $category,
    float $amount,
    string $description,
    string $transactionDate,
    string $currency = 'ج.م'
): array {
    if ($amount <= 0) {
        throw new InvalidArgumentException('يجب أن يكون المبلغ أكبر من صفر.');
    }

    $db = getDBConnection();
    ensureSafeBalancesTable();

    $startedTransaction = false;
    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $startedTransaction = true;
    }

    try {
        // Fetch current safe & company details
        $stmt = $db->prepare("SELECT s.*, c.currency as company_currency FROM safes s LEFT JOIN companies c ON s.company_id = c.id WHERE s.id = :sid AND s.company_id = :cid");
        $stmt->execute([':sid' => $safeId, ':cid' => $companyId]);
        $safe = $stmt->fetch();

        if (!$safe) {
            throw new Exception('الخزنة المحددة غير موجودة.');
        }

        $defaultCurrency = !empty($safe['company_currency']) ? $safe['company_currency'] : 'ج.م';
        $currency = trim($currency ?: $defaultCurrency);

        // Fetch current balance FOR THIS SPECIFIC CURRENCY
        $currStmt = $db->prepare("SELECT balance FROM safe_balances WHERE safe_id = :sid AND currency = :curr LIMIT 1");
        $currStmt->execute([':sid' => $safeId, ':curr' => $currency]);
        $currRow = $currStmt->fetchColumn();

        if ($currRow === false) {
            // Check if there are transactions for this currency or calculate
            $syncStmt = $db->prepare("
                SELECT COALESCE(SUM(CASE WHEN type = 'deposit' THEN amount ELSE -amount END), 0)
                FROM safe_transactions
                WHERE safe_id = :sid AND currency = :curr
            ");
            $syncStmt->execute([':sid' => $safeId, ':curr' => $currency]);
            $syncVal = $syncStmt->fetchColumn();
            $balanceBefore = ($syncVal !== false && $syncVal !== null) ? (float)$syncVal : 0.00;
        } else {
            $balanceBefore = (float)$currRow;
        }

        if ($type === 'deposit') {
            $balanceAfter = $balanceBefore + $amount;
        } else {
            // expense / salary / withdrawal
            if ($amount > $balanceBefore) {
                throw new Exception("رصيد الخزنة بالعملة ({$currency}) لا يكفي لإتمام هذه العملية! الرصيد المتاح: " . formatMoney($balanceBefore, $currency));
            }
            $balanceAfter = $balanceBefore - $amount;
        }

        $now = date('Y-m-d H:i:s');

        // Insert transaction
        $ins = $db->prepare("
            INSERT INTO safe_transactions (
                company_id, safe_id, user_id, type, category, amount, currency, balance_before, balance_after, description, transaction_date, created_at
            ) VALUES (
                :cid, :sid, :uid, :type, :cat, :amt, :curr, :bb, :ba, :desc, :tdate, :now
            )
        ");
        $ins->execute([
            ':cid' => $companyId,
            ':sid' => $safeId,
            ':uid' => $userId,
            ':type' => $type,
            ':cat' => $category,
            ':amt' => $amount,
            ':curr' => $currency,
            ':bb' => $balanceBefore,
            ':ba' => $balanceAfter,
            ':desc' => $description,
            ':tdate' => $transactionDate,
            ':now' => $now
        ]);
        $transactionId = (int)$db->lastInsertId();

        // Update safe_balances table for this currency
        $updBal = $db->prepare("
            INSERT INTO safe_balances (company_id, safe_id, currency, balance, updated_at)
            VALUES (:cid, :sid, :curr, :ba, :now)
            ON CONFLICT(safe_id, currency) DO UPDATE SET balance = :ba, updated_at = :now
        ");
        $updBal->execute([
            ':cid' => $companyId,
            ':sid' => $safeId,
            ':curr' => $currency,
            ':ba' => $balanceAfter,
            ':now' => $now
        ]);

        // If this currency is the company primary currency, also update safes.balance
        if ($currency === $defaultCurrency) {
            $updSafe = $db->prepare("UPDATE safes SET balance = :ba WHERE id = :sid");
            $updSafe->execute([':ba' => $balanceAfter, ':sid' => $safeId]);
        }

        if ($startedTransaction && $db->inTransaction()) {
            $db->commit();
        }

        return [
            'transaction_id' => $transactionId,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'currency' => $currency
        ];
    } catch (Exception $e) {
        if ($startedTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Returns supported currencies list
 */
function getSupportedCurrencies(): array {
    return [
        'ج.م' => 'جنيه مصري (EGP)',
        '$' => 'دولار أمريكي (USD)',
        'ر.س' => 'ريال سعودي (SAR)',
        '€' => 'يورو (EUR)',
        'د.إ' => 'درهم إماراتي (AED)',
        'د.ك' => 'دينار كويتي (KWD)',
    ];
}

/**
 * Converts a number to Arabic words (Tafqeet) for receipts
 */
function tafqeetNumber(float $num, string $currency = 'ج.م'): string {
    $num = round($num, 2);
    $parts = explode('.', sprintf('%.2f', $num));
    $intPart = (int)$parts[0];
    $fraction = (int)($parts[1] ?? 0);

    // Map currency code or symbol to Arabic singular/subunit
    $curr = trim($currency);
    $mainUnit = 'جنيه مصري';
    $subUnit = 'قرشاً';

    if (in_array($curr, ['$', 'USD', 'usd', 'دولار', 'دولار أمريكي'])) {
        $mainUnit = 'دولار أمريكي';
        $subUnit = 'سنتاً';
    } elseif (in_array($curr, ['ج.م', 'EGP', 'egp', 'جنيه', 'جنيه مصري'])) {
        $mainUnit = 'جنيه مصري';
        $subUnit = 'قرشاً';
    } elseif (in_array($curr, ['ر.س', 'SAR', 'sar', 'ريال', 'ريال سعودي'])) {
        $mainUnit = 'ريال سعودي';
        $subUnit = 'هللة';
    } elseif (in_array($curr, ['€', 'EUR', 'eur', 'يورو'])) {
        $mainUnit = 'يورو';
        $subUnit = 'سنتاً';
    } elseif (in_array($curr, ['د.إ', 'AED', 'aed', 'درهم', 'درهم إماراتي'])) {
        $mainUnit = 'درهم إماراتي';
        $subUnit = 'فلساً';
    } elseif (in_array($curr, ['د.ك', 'KWD', 'kwd', 'دينار', 'دينار كويتي'])) {
        $mainUnit = 'دينار كويتي';
        $subUnit = 'فلساً';
    } elseif (!empty($curr)) {
        $mainUnit = $curr;
        $subUnit = 'أجزاء';
    }

    $ones = [
        "", "واحد", "اثنان", "ثلاثة", "أربعة", "خمسة", "ستة", "سبعة", "ثمانية", "تسعة", "عشرة",
        "أحد عشر", "اثنا عشر", "ثلاثة عشر", "أربعة عشر", "خمسة عشر", "ستة عشر", "سبعة عشر", "ثمانية عشر", "تسعة عشر"
    ];
    $tens = ["", "", "عشرون", "ثلاثون", "أربعون", "خمسون", "ستون", "سبعون", "ثمانون", "تسعون"];
    $hundreds = ["", "مائة", "مائتان", "ثلاثمائة", "أربعمائة", "خمسمائة", "ستمائة", "سبعمائة", "ثمانمائة", "تسعمائة"];

    $convert3Digits = function($n) use ($ones, $tens, $hundreds) {
        $res = [];
        $h = (int)($n / 100);
        $rem = $n % 100;
        if ($h > 0) $res[] = $hundreds[$h];
        if ($rem > 0) {
            if ($rem < 20) {
                $res[] = $ones[$rem];
            } else {
                $unit = $rem % 10;
                $ten = (int)($rem / 10);
                if ($unit > 0) {
                    $res[] = $ones[$unit] . " و" . $tens[$ten];
                } else {
                    $res[] = $tens[$ten];
                }
            }
        }
        return implode(" و", $res);
    };

    if ($intPart === 0) {
        $text = "صفر";
    } else {
        $res = [];
        // Millions
        $mil = (int)($intPart / 1000000);
        $remMil = $intPart % 1000000;
        if ($mil > 0) {
            if ($mil === 1) $res[] = "مليون";
            elseif ($mil === 2) $res[] = "مليونان";
            elseif ($mil >= 3 && $mil <= 10) $res[] = $convert3Digits($mil) . " ملايين";
            else $res[] = $convert3Digits($mil) . " مليون";
        }
        // Thousands
        $th = (int)($remMil / 1000);
        $remTh = $remMil % 1000;
        if ($th > 0) {
            if ($th === 1) $res[] = "ألف";
            elseif ($th === 2) $res[] = "ألفان";
            elseif ($th >= 3 && $th <= 10) $res[] = $convert3Digits($th) . " آلاف";
            else $res[] = $convert3Digits($th) . " ألف";
        }
        // Hundreds & Units
        if ($remTh > 0) {
            $res[] = $convert3Digits($remTh);
        }
        $text = implode(" و", $res);
    }

    $out = "فقط " . $text . " " . $mainUnit;
    if ($fraction > 0) {
        $out .= " و" . $convert3Digits($fraction) . " " . $subUnit;
    }
    $out .= " لا غير";
    return $out;
}

/**
 * Generates next sequential receipt number for a company (Starting from 1001)
 */
function generateNextReceiptNumber(int $companyId): string {
    $db = getDBConnection();
    $stmt = $db->prepare("SELECT MAX(id) as max_id FROM receipts WHERE company_id = :cid");
    $stmt->execute([':cid' => $companyId]);
    $row = $stmt->fetch();
    $nextId = ((int)($row['max_id'] ?? 0)) + 1;
    $recNum = 1000 + $nextId;
    return 'REC-' . $recNum;
}

/**
 * Generates verification token for a receipt
 */
function getReceiptVerificationToken(array|int|string $receiptOrId): string {
    $val = is_array($receiptOrId) ? ($receiptOrId['receipt_number'] ?? $receiptOrId['id']) : $receiptOrId;
    return substr(hash('sha256', "rec_{$val}_finens_secure_token"), 0, 12);
}

/**
 * Returns public URL for viewing / verifying a receipt online
 */
function getReceiptPublicUrl(array|int|string $receipt): string {
    $baseUrl = getAppBaseUrl();
    if (is_array($receipt)) {
        $num = $receipt['receipt_number'] ?? ('REC-' . $receipt['id']);
    } else {
        $num = is_numeric($receipt) ? ('REC-' . $receipt) : $receipt;
    }
    return $baseUrl . '/view_receipt.php?r=' . urlencode($num);
}

/**
 * Returns base URL of current app instance
 */
function getAppBaseUrl(): string {
    if (!empty($_SERVER['HTTP_HOST'])) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') 
                   || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
                   || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
        $scheme = $isHttps ? 'https' : 'http';
        return $scheme . '://' . $_SERVER['HTTP_HOST'];
    }
    // Fallback production domain
    return 'https://darkorange-reindeer-228322.hostingersite.com';
}

/**
 * Returns human-friendly Arabic label for a currency code/symbol
 */
function getCurrencyLabel(string $code): string {
    $map = getSupportedCurrencies();
    return $map[$code] ?? $code;
}

/**
 * Ensures client & project vault tables exist (auto-migration safe).
 */
function ensureClientModuleTables(): void {
    static $ensured = false;
    if ($ensured) return;
    $db = getDBConnection();

    $db->exec("
        CREATE TABLE IF NOT EXISTS clients (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            company_id INTEGER NOT NULL,
            name VARCHAR(255) NOT NULL,
            phone VARCHAR(50) NULL,
            email VARCHAR(150) NULL,
            country_city VARCHAR(150) NULL,
            notes TEXT NULL,
            share_token VARCHAR(64) UNIQUE NOT NULL,
            is_active INTEGER DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS client_projects (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            company_id INTEGER NOT NULL,
            client_id INTEGER NOT NULL,
            title VARCHAR(255) NOT NULL,
            sub_client VARCHAR(150) NULL,
            contact_person VARCHAR(150) NULL,
            invoice_no VARCHAR(150) NULL,
            description TEXT NULL,
            order_cost DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            commission_cost DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            shipping_cost DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            docs_cost DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            saber_cost DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            agreed_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            currency VARCHAR(20) NOT NULL DEFAULT '$',
            status VARCHAR(30) DEFAULT 'active',
            shipping_status VARCHAR(50) DEFAULT 'Pending',
            docs_status VARCHAR(50) DEFAULT 'Pending',
            start_date DATE NULL,
            shipping_date DATE NULL,
            container_bl VARCHAR(150) NULL,
            arrival_date DATE NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS client_safe_balances (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            company_id INTEGER NOT NULL,
            client_id INTEGER NOT NULL,
            currency VARCHAR(20) NOT NULL,
            balance DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            advance_balance DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(client_id, currency),
            FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
        )
    ");

    $db->exec("
        CREATE TABLE IF NOT EXISTS client_transactions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            company_id INTEGER NOT NULL,
            client_id INTEGER NOT NULL,
            project_id INTEGER NULL,
            user_id INTEGER NOT NULL,
            type VARCHAR(20) NOT NULL,
            category VARCHAR(150) NOT NULL,
            sub_client VARCHAR(150) NULL,
            reference_no VARCHAR(150) NULL,
            amount DECIMAL(15, 2) NOT NULL,
            currency VARCHAR(20) NOT NULL DEFAULT '$',
            balance_before DECIMAL(15, 2) NOT NULL,
            balance_after DECIMAL(15, 2) NOT NULL,
            paid_from_safe DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            advance_amount DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
            is_advance INTEGER NOT NULL DEFAULT 0,
            description TEXT NULL,
            attachment_path VARCHAR(255) NULL,
            receipt_id INTEGER NULL,
            safe_transaction_id INTEGER NULL,
            transaction_date DATE NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
            FOREIGN KEY (project_id) REFERENCES client_projects(id) ON DELETE SET NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (receipt_id) REFERENCES receipts(id) ON DELETE SET NULL,
            FOREIGN KEY (safe_transaction_id) REFERENCES safe_transactions(id) ON DELETE SET NULL
        )
    ");

    try {
        $csbCols = $db->query("PRAGMA table_info(client_safe_balances)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!empty($csbCols) && !in_array('advance_balance', $csbCols)) {
            $db->exec("ALTER TABLE client_safe_balances ADD COLUMN advance_balance DECIMAL(15, 2) NOT NULL DEFAULT 0.00;");
        }
        $cpCols = $db->query("PRAGMA table_info(client_projects)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!empty($cpCols)) {
            $cpAddCols = [
                'sub_client'      => "VARCHAR(150) NULL",
                'contact_person'  => "VARCHAR(150) NULL",
                'invoice_no'      => "VARCHAR(150) NULL",
                'order_cost'      => "DECIMAL(15, 2) NOT NULL DEFAULT 0.00",
                'commission_cost' => "DECIMAL(15, 2) NOT NULL DEFAULT 0.00",
                'shipping_cost'   => "DECIMAL(15, 2) NOT NULL DEFAULT 0.00",
                'docs_cost'       => "DECIMAL(15, 2) NOT NULL DEFAULT 0.00",
                'saber_cost'      => "DECIMAL(15, 2) NOT NULL DEFAULT 0.00",
                'shipping_status' => "VARCHAR(50) DEFAULT 'Pending'",
                'docs_status'     => "VARCHAR(50) DEFAULT 'Pending'",
                'shipping_date'   => "DATE NULL",
                'container_bl'    => "VARCHAR(150) NULL",
                'arrival_date'    => "DATE NULL",
            ];
            foreach ($cpAddCols as $col => $def) {
                if (!in_array($col, $cpCols)) {
                    $db->exec("ALTER TABLE client_projects ADD COLUMN {$col} {$def};");
                }
            }
        }
        $ctCols = $db->query("PRAGMA table_info(client_transactions)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!empty($ctCols)) {
            $ctAddCols = [
                'paid_from_safe' => "DECIMAL(15, 2) NOT NULL DEFAULT 0.00",
                'advance_amount' => "DECIMAL(15, 2) NOT NULL DEFAULT 0.00",
                'is_advance'     => "INTEGER NOT NULL DEFAULT 0",
                'sub_client'     => "VARCHAR(150) NULL",
                'reference_no'   => "VARCHAR(150) NULL",
            ];
            foreach ($ctAddCols as $col => $def) {
                if (!in_array($col, $ctCols)) {
                    $db->exec("ALTER TABLE client_transactions ADD COLUMN {$col} {$def};");
                }
            }
        }
        $recCols = $db->query("PRAGMA table_info(receipts)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!empty($recCols)) {
            if (!in_array('client_id', $recCols)) {
                $db->exec("ALTER TABLE receipts ADD COLUMN client_id INTEGER NULL;");
            }
            if (!in_array('project_id', $recCols)) {
                $db->exec("ALTER TABLE receipts ADD COLUMN project_id INTEGER NULL;");
            }
        }
    } catch (Exception $e) {}

    $ensured = true;
}

/**
 * Generates a unique cryptographic share token for a client's public statement link.
 */
function generateClientShareToken(): string {
    return bin2hex(random_bytes(16));
}

/**
 * Returns public URL for viewing a client's live statement / expenses (no login required).
 */
function getClientPublicUrl(array $client, ?int $projectId = null): string {
    $url = getAppBaseUrl() . '/view_client.php?token=' . urlencode($client['share_token']);
    if ($projectId !== null && $projectId > 0) {
        $url .= '&project_id=' . $projectId;
    }
    return $url;
}

/**
 * Syncs and returns all currency safe & advance balances for a client by replaying ledger chronologically.
 */
function syncClientSafeBalances(int $clientId): array {
    ensureClientModuleTables();
    $db = getDBConnection();

    $cStmt = $db->prepare("SELECT company_id FROM clients WHERE id = :id LIMIT 1");
    $cStmt->execute([':id' => $clientId]);
    $companyId = $cStmt->fetchColumn();
    if (!$companyId) return [];

    $txStmt = $db->prepare("
        SELECT id, type, amount, currency
        FROM client_transactions
        WHERE client_id = :clid
        ORDER BY transaction_date ASC, id ASC
    ");
    $txStmt->execute([':clid' => $clientId]);
    $txs = $txStmt->fetchAll(PDO::FETCH_ASSOC);

    $safeByCurr = [];
    $advByCurr = [];
    $updTx = $db->prepare("
        UPDATE client_transactions
        SET balance_before = :bb, balance_after = :ba, paid_from_safe = :pfs, advance_amount = :adv, is_advance = :isa
        WHERE id = :tid
    ");

    foreach ($txs as $t) {
        $curr = trim($t['currency'] ?: '$');
        $amt = (float)$t['amount'];
        $safeBefore = $safeByCurr[$curr] ?? 0.00;
        $advBefore = $advByCurr[$curr] ?? 0.00;

        if ($t['type'] === 'deposit') {
            $settledAdv = min($advBefore, $amt);
            $addedToSafe = $amt - $settledAdv;
            $safeAfter = $safeBefore + $addedToSafe;
            $advAfter = $advBefore - $settledAdv;
            $paidFromSafe = $addedToSafe;
            $advAmt = $settledAdv;
            $isAdv = $settledAdv > 0.001 ? 1 : 0;
        } else {
            $paidFromSafe = min($safeBefore, $amt);
            $overflowToAdv = $amt - $paidFromSafe;
            $safeAfter = $safeBefore - $paidFromSafe;
            $advAfter = $advBefore + $overflowToAdv;
            $advAmt = $overflowToAdv;
            $isAdv = $overflowToAdv > 0.001 ? 1 : 0;
        }

        $safeByCurr[$curr] = $safeAfter;
        $advByCurr[$curr] = $advAfter;

        $updTx->execute([
            ':bb' => $safeBefore,
            ':ba' => $safeAfter,
            ':pfs' => $paidFromSafe,
            ':adv' => $advAmt,
            ':isa' => $isAdv,
            ':tid' => (int)$t['id']
        ]);
    }

    $db->prepare("DELETE FROM client_safe_balances WHERE client_id = :clid")->execute([':clid' => $clientId]);

    $now = date('Y-m-d H:i:s');
    $ins = $db->prepare("
        INSERT INTO client_safe_balances (company_id, client_id, currency, balance, advance_balance, updated_at)
        VALUES (:cid, :clid, :curr, :bal, :adv, :now)
    ");

    $allCurrs = array_unique(array_merge(array_keys($safeByCurr), array_keys($advByCurr)));
    foreach ($allCurrs as $curr) {
        $ins->execute([
            ':cid' => (int)$companyId,
            ':clid' => $clientId,
            ':curr' => $curr,
            ':bal' => $safeByCurr[$curr] ?? 0.00,
            ':adv' => $advByCurr[$curr] ?? 0.00,
            ':now' => $now
        ]);
    }

    return $safeByCurr;
}

/**
 * Returns associative array [currency => balance] for a client's safe.
 */
function getClientSafeBalances(int $clientId): array {
    ensureClientModuleTables();
    $db = getDBConnection();
    $stmt = $db->prepare("SELECT currency, balance FROM client_safe_balances WHERE client_id = :clid ORDER BY id ASC");
    $stmt->execute([':clid' => $clientId]);
    $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    if (empty($rows)) {
        $rows = syncClientSafeBalances($clientId);
    }
    return $rows;
}

/**
 * Returns associative array [currency => advance_balance] for a client's advances ("بند سلفيات العميل").
 */
function getClientAdvanceBalances(int $clientId): array {
    ensureClientModuleTables();
    $db = getDBConnection();
    $stmt = $db->prepare("SELECT currency, advance_balance FROM client_safe_balances WHERE client_id = :clid ORDER BY id ASC");
    $stmt->execute([':clid' => $clientId]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

/**
 * Returns balance of a specific currency in a client's safe.
 */
function getClientSafeBalance(int $clientId, string $currency): float {
    ensureClientModuleTables();
    $db = getDBConnection();
    $stmt = $db->prepare("SELECT balance FROM client_safe_balances WHERE client_id = :clid AND currency = :curr LIMIT 1");
    $stmt->execute([':clid' => $clientId, ':curr' => $currency]);
    $val = $stmt->fetchColumn();
    if ($val !== false && $val !== null) {
        return (float)$val;
    }
    $all = syncClientSafeBalances($clientId);
    return (float)($all[$currency] ?? 0.00);
}

/**
 * Handles secure file upload for client transfer receipts or factory invoices.
 */
function uploadClientAttachment(array $file, int $companyId, int $clientId): ?string {
    if (empty($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('حدث خطأ أثناء رفع المرفق، يرجى المحاولة مرة أخرى.');
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowedExts = ['png', 'jpg', 'jpeg', 'webp', 'pdf'];
    if (!in_array($ext, $allowedExts, true)) {
        throw new Exception('صيغة المرفق غير مدعومة. الصيغ المسموحة: PNG, JPG, WEBP, PDF.');
    }
    if ($file['size'] > 10 * 1024 * 1024) {
        throw new Exception('حجم الملف كبير جداً. الحد الأقصى 10 ميجابايت.');
    }

    $uploadDir = APP_PATH . '/assets/uploads/client_docs/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    $newFileName = 'doc_' . $companyId . '_' . $clientId . '_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
    $targetPath = $uploadDir . $newFileName;
    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        throw new Exception('فشل حفظ ملف المرفق على الخادم.');
    }

    return 'assets/uploads/client_docs/' . $newFileName;
}

/**
 * Records a deposit or expense transaction inside a client's multi-currency safe.
 */
function recordClientTransaction(
    int $companyId,
    int $clientId,
    ?int $projectId,
    int $userId,
    string $type, // 'deposit' or 'expense'
    string $category,
    float $amount,
    string $description,
    string $transactionDate,
    string $currency = '$',
    ?string $attachmentPath = null,
    bool $allowOverdraft = true,
    ?int $receiptId = null,
    ?int $safeTransactionId = null,
    ?string $subClient = null,
    ?string $referenceNo = null
): array {
    if ($amount <= 0) {
        throw new InvalidArgumentException('يجب أن يكون المبلغ أكبر من صفر.');
    }

    ensureClientModuleTables();
    $db = getDBConnection();

    $startedTx = false;
    if (!$db->inTransaction()) {
        $db->beginTransaction();
        $startedTx = true;
    }

    try {
        // Verify client belongs to company
        $cStmt = $db->prepare("SELECT * FROM clients WHERE id = :id AND company_id = :cid LIMIT 1");
        $cStmt->execute([':id' => $clientId, ':cid' => $companyId]);
        $client = $cStmt->fetch();
        if (!$client) {
            throw new Exception('العميل المحدد غير موجود.');
        }

        // Verify project if provided
        if ($projectId !== null && $projectId > 0) {
            $pStmt = $db->prepare("SELECT id FROM client_projects WHERE id = :pid AND client_id = :clid AND company_id = :cid LIMIT 1");
            $pStmt->execute([':pid' => $projectId, ':clid' => $clientId, ':cid' => $companyId]);
            if (!$pStmt->fetchColumn()) {
                throw new Exception('المشروع / الشغل المحدد لا يخص هذا العميل.');
            }
        } else {
            $projectId = null;
        }

        $currency = trim($currency ?: '$');

        $balStmt = $db->prepare("SELECT balance, advance_balance FROM client_safe_balances WHERE client_id = :clid AND currency = :curr LIMIT 1");
        $balStmt->execute([':clid' => $clientId, ':curr' => $currency]);
        $balRow = $balStmt->fetch(PDO::FETCH_ASSOC);

        if (!$balRow) {
            syncClientSafeBalances($clientId);
            $balStmt->execute([':clid' => $clientId, ':curr' => $currency]);
            $balRow = $balStmt->fetch(PDO::FETCH_ASSOC);
        }

        $balanceBefore = $balRow ? (float)$balRow['balance'] : 0.00;
        $advanceBefore = $balRow ? (float)$balRow['advance_balance'] : 0.00;

        if ($type === 'deposit') {
            // Settle any pending client advances ("بند سلفيات العميل") first, then remainder enters safe
            $settledAdvance = min($advanceBefore, $amount);
            $addedToSafe = $amount - $settledAdvance;
            $balanceAfter = $balanceBefore + $addedToSafe;
            $advanceAfter = $advanceBefore - $settledAdvance;
            $paidFromSafe = $addedToSafe;
            $advanceAmount = $settledAdvance;
            $isAdvance = $settledAdvance > 0.001 ? 1 : 0;
        } else {
            // Never reject client expense if safe is insufficient: overflow goes automatically into "بند سلفيات العميل"
            $paidFromSafe = min(max(0.00, $balanceBefore), $amount);
            $overflowToAdvance = $amount - $paidFromSafe;
            $balanceAfter = max(0.00, $balanceBefore - $paidFromSafe);
            $advanceAfter = $advanceBefore + $overflowToAdvance;
            $advanceAmount = $overflowToAdvance;
            $isAdvance = $overflowToAdvance > 0.001 ? 1 : 0;
        }

        $now = date('Y-m-d H:i:s');
        $ins = $db->prepare("
            INSERT INTO client_transactions (
                company_id, client_id, project_id, user_id, type, category, sub_client, reference_no, amount, currency,
                balance_before, balance_after, paid_from_safe, advance_amount, is_advance,
                description, attachment_path, receipt_id,
                safe_transaction_id, transaction_date, created_at
            ) VALUES (
                :cid, :clid, :pid, :uid, :type, :cat, :subc, :refno, :amt, :curr,
                :bb, :ba, :pfs, :adv, :isa,
                :desc, :att, :rid, :stxid, :tdate, :now
            )
        ");
        $ins->execute([
            ':cid' => $companyId,
            ':clid' => $clientId,
            ':pid' => $projectId,
            ':uid' => $userId,
            ':type' => $type,
            ':cat' => $category,
            ':subc' => $subClient !== null && trim($subClient) !== '' ? trim($subClient) : null,
            ':refno' => $referenceNo !== null && trim($referenceNo) !== '' ? trim($referenceNo) : null,
            ':amt' => $amount,
            ':curr' => $currency,
            ':bb' => $balanceBefore,
            ':ba' => $balanceAfter,
            ':pfs' => $paidFromSafe,
            ':adv' => $advanceAmount,
            ':isa' => $isAdvance,
            ':desc' => $description,
            ':att' => $attachmentPath,
            ':rid' => $receiptId,
            ':stxid' => $safeTransactionId,
            ':tdate' => $transactionDate,
            ':now' => $now
        ]);
        $txId = (int)$db->lastInsertId();

        $updBal = $db->prepare("
            INSERT INTO client_safe_balances (company_id, client_id, currency, balance, advance_balance, updated_at)
            VALUES (:cid, :clid, :curr, :ba, :adva, :now)
            ON CONFLICT(client_id, currency) DO UPDATE SET balance = :ba, advance_balance = :adva, updated_at = :now
        ");
        $updBal->execute([
            ':cid' => $companyId,
            ':clid' => $clientId,
            ':curr' => $currency,
            ':ba' => $balanceAfter,
            ':adva' => $advanceAfter,
            ':now' => $now
        ]);

        if ($startedTx && $db->inTransaction()) {
            $db->commit();
        }

        return [
            'transaction_id' => $txId,
            'balance_before' => $balanceBefore,
            'balance_after' => $balanceAfter,
            'advance_before' => $advanceBefore,
            'advance_after' => $advanceAfter,
            'paid_from_safe' => $paidFromSafe,
            'advance_amount' => $advanceAmount,
            'is_advance' => $isAdvance,
            'currency' => $currency
        ];
    } catch (Exception $e) {
        if ($startedTx && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/**
 * Generates an official QR-enabled receipt record for a client deposit/transfer.
 */
function createReceiptForClientDeposit(
    int $companyId,
    int $userId,
    array $client,
    ?array $project,
    float $amount,
    string $currency,
    string $paymentMethod,
    string $purpose,
    string $receiptDate,
    string $notes = '',
    ?int $safeTxId = null
): array {
    ensureClientModuleTables();
    $db = getDBConnection();

    $receiptNumber = generateNextReceiptNumber($companyId);
    $amountWords = tafqeetNumber($amount, $currency);

    $insRec = $db->prepare("
        INSERT INTO receipts (
            receipt_number, company_id, user_id, safe_transaction_id,
            client_id, project_id, customer_name, customer_phone,
            amount, currency, amount_words, payment_method, purpose, receipt_date, notes, created_at
        ) VALUES (
            :rnum, :cid, :uid, :stxid,
            :clid, :pid, :cname, :cphone,
            :amt, :curr, :awords, :pmethod, :purp, :rdate, :notes, :now
        )
    ");
    $insRec->execute([
        ':rnum' => $receiptNumber,
        ':cid' => $companyId,
        ':uid' => $userId,
        ':stxid' => $safeTxId,
        ':clid' => (int)$client['id'],
        ':pid' => $project ? (int)$project['id'] : null,
        ':cname' => $client['name'],
        ':cphone' => $client['phone'] ?? '',
        ':amt' => $amount,
        ':curr' => $currency,
        ':awords' => $amountWords,
        ':pmethod' => $paymentMethod ?: 'تحويل بنكي',
        ':purp' => $purpose,
        ':rdate' => $receiptDate,
        ':notes' => $notes,
        ':now' => date('Y-m-d H:i:s')
    ]);

    $receiptId = (int)$db->lastInsertId();
    return [
        'id' => $receiptId,
        'receipt_number' => $receiptNumber
    ];
}

/**
 * Safely deletes an uploaded attachment inside APP_PATH/assets/uploads/.
 */
function safeRemoveUploadFile(?string $relativePath): void {
    if (empty($relativePath)) return;
    $baseUploads = realpath(APP_PATH . '/assets/uploads');
    $target = realpath(APP_PATH . '/' . ltrim($relativePath, '/'));
    if ($baseUploads && $target && str_starts_with($target, $baseUploads . DIRECTORY_SEPARATOR) && is_file($target)) {
        @unlink($target);
    }
}

/**
 * Deletes a client and all associated projects, safe balances, receipts, and transactions.
 * Company main safes remain strictly untouched.
 */
function deleteClientAccount(int $companyId, int $clientId): array {
    ensureClientModuleTables();
    $db = getDBConnection();

    $cStmt = $db->prepare("SELECT * FROM clients WHERE id = :id AND company_id = :cid LIMIT 1");
    $cStmt->execute([':id' => $clientId, ':cid' => $companyId]);
    $client = $cStmt->fetch(PDO::FETCH_ASSOC);
    if (!$client) {
        throw new Exception('العميل المطلوب حذفه غير موجود أو لا يتبع هذه الشركة.');
    }

    $attStmt = $db->prepare("SELECT attachment_path FROM client_transactions WHERE client_id = :clid AND company_id = :cid AND attachment_path IS NOT NULL");
    $attStmt->execute([':clid' => $clientId, ':cid' => $companyId]);
    $attachments = $attStmt->fetchAll(PDO::FETCH_COLUMN);

    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM receipts WHERE client_id = :clid AND company_id = :cid")
            ->execute([':clid' => $clientId, ':cid' => $companyId]);
        $db->prepare("DELETE FROM client_transactions WHERE client_id = :clid AND company_id = :cid")
            ->execute([':clid' => $clientId, ':cid' => $companyId]);
        $db->prepare("DELETE FROM client_projects WHERE client_id = :clid AND company_id = :cid")
            ->execute([':clid' => $clientId, ':cid' => $companyId]);
        $db->prepare("DELETE FROM client_safe_balances WHERE client_id = :clid AND company_id = :cid")
            ->execute([':clid' => $clientId, ':cid' => $companyId]);
        $db->prepare("DELETE FROM clients WHERE id = :clid AND company_id = :cid")
            ->execute([':clid' => $clientId, ':cid' => $companyId]);
        $db->commit();
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    foreach ($attachments as $att) {
        safeRemoveUploadFile($att);
    }
    return $client;
}

/**
 * Deletes a single client transaction (expense or deposit), cleans up receipt/file, and resyncs client safe.
 */
function deleteClientTransaction(int $companyId, int $clientId, int $txId): array {
    ensureClientModuleTables();
    $db = getDBConnection();

    $txStmt = $db->prepare("SELECT * FROM client_transactions WHERE id = :tid AND client_id = :clid AND company_id = :cid LIMIT 1");
    $txStmt->execute([':tid' => $txId, ':clid' => $clientId, ':cid' => $companyId]);
    $tx = $txStmt->fetch(PDO::FETCH_ASSOC);
    if (!$tx) {
        throw new Exception('الحركة المطلوب حذفها غير موجودة.');
    }

    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM client_transactions WHERE id = :tid AND client_id = :clid AND company_id = :cid")
            ->execute([':tid' => $txId, ':clid' => $clientId, ':cid' => $companyId]);

        if (!empty($tx['receipt_id'])) {
            $db->prepare("DELETE FROM receipts WHERE id = :rid AND company_id = :cid AND client_id = :clid")
                ->execute([':rid' => (int)$tx['receipt_id'], ':cid' => $companyId, ':clid' => $clientId]);
        }
        syncClientSafeBalances($clientId);
        $db->commit();
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    safeRemoveUploadFile($tx['attachment_path'] ?? null);
    return $tx;
}

/**
 * Deletes a company expense and atomically refunds its deducted safe amount for that exact currency.
 */
function deleteCompanyExpense(int $companyId, int $expenseId): array {
    ensureSafeBalancesTable();
    $db = getDBConnection();

    $stmt = $db->prepare("SELECT * FROM expenses WHERE id = :id AND company_id = :cid LIMIT 1");
    $stmt->execute([':id' => $expenseId, ':cid' => $companyId]);
    $exp = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$exp) {
        throw new Exception('المصروف المطلوب حذفه غير موجود.');
    }

    $compStmt = $db->prepare("SELECT currency FROM companies WHERE id = :cid LIMIT 1");
    $compStmt->execute([':cid' => $companyId]);
    $companyCurrency = $compStmt->fetchColumn() ?: 'ج.م';

    $db->beginTransaction();
    try {
        $refunded = false;
        if (!empty($exp['safe_transaction_id']) && !empty($exp['safe_id'])) {
            $safeId = (int)$exp['safe_id'];
            $curr = trim($exp['currency'] ?: $companyCurrency);
            $amt = (float)$exp['amount'];
            $now = date('Y-m-d H:i:s');

            $balCheck = $db->prepare("SELECT id FROM safe_balances WHERE safe_id = :sid AND currency = :curr LIMIT 1");
            $balCheck->execute([':sid' => $safeId, ':curr' => $curr]);
            if ($balCheck->fetchColumn()) {
                $db->prepare("UPDATE safe_balances SET balance = balance + :amt, updated_at = :now WHERE safe_id = :sid AND currency = :curr")
                    ->execute([':amt' => $amt, ':now' => $now, ':sid' => $safeId, ':curr' => $curr]);
            } else {
                $db->prepare("INSERT INTO safe_balances (company_id, safe_id, currency, balance, updated_at) VALUES (:cid, :sid, :curr, :amt, :now)")
                    ->execute([':cid' => $companyId, ':sid' => $safeId, ':curr' => $curr, ':amt' => $amt, ':now' => $now]);
            }

            if ($curr === $companyCurrency) {
                $db->prepare("UPDATE safes SET balance = balance + :amt WHERE id = :sid AND company_id = :cid")
                    ->execute([':amt' => $amt, ':sid' => $safeId, ':cid' => $companyId]);
            }

            $db->prepare("DELETE FROM safe_transactions WHERE id = :txid AND company_id = :cid")
                ->execute([':txid' => (int)$exp['safe_transaction_id'], ':cid' => $companyId]);
            $refunded = true;
        }

        $db->prepare("DELETE FROM expenses WHERE id = :id AND company_id = :cid")
            ->execute([':id' => $expenseId, ':cid' => $companyId]);

        $db->commit();
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }

    safeRemoveUploadFile($exp['invoice_attachment'] ?? null);
    $exp['refunded'] = $refunded;
    return $exp;
}
