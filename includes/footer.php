<?php
$quickCategories = [];
$quickClients = [];
$quickProjectsByClient = [];

if (!empty($activeCompanyId)) {
    $db = getDBConnection();
    ensureClientModuleTables();

    $catStmt = $db->prepare("SELECT * FROM expense_categories WHERE company_id = :cid AND is_active = 1 ORDER BY name ASC");
    $catStmt->execute([':cid' => $activeCompanyId]);
    $quickCategories = $catStmt->fetchAll();

    $clStmt = $db->prepare("SELECT id, name FROM clients WHERE company_id = :cid AND is_active = 1 ORDER BY name ASC");
    $clStmt->execute([':cid' => $activeCompanyId]);
    $quickClients = $clStmt->fetchAll();

    $prStmt = $db->prepare("SELECT id, client_id, title, currency FROM client_projects WHERE company_id = :cid ORDER BY id DESC");
    $prStmt->execute([':cid' => $activeCompanyId]);
    foreach ($prStmt->fetchAll() as $pr) {
        $quickProjectsByClient[(int)$pr['client_id']][] = $pr;
    }
}
?>
            </main>
        </div>
    </div>

    <!-- QUICK DEPOSIT MODAL -->
    <?php if (!empty($activeCompanyId) && hasModule('treasury')): ?>
    <div id="quick-deposit-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
        <div class="modal-backdrop fixed inset-0"></div>
        <div class="relative bg-white rounded-2xl shadow-2xl max-w-md w-full p-6 modal-animate-enter z-10 border border-slate-100 my-auto max-h-[92vh] overflow-y-auto">
            <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
                <div class="flex items-center space-x-2 space-x-reverse">
                    <div class="w-8 h-8 rounded-lg bg-emerald-100 text-emerald-600 flex items-center justify-center font-bold">
                        <i class="fa-solid fa-circle-plus"></i>
                    </div>
                    <h3 class="font-bold text-slate-800 text-lg">إيداع نقدية / تحويل</h3>
                </div>
                <button onclick="closeModal('quick-deposit-modal')" class="text-slate-400 hover:text-slate-600 text-lg">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <form id="quick-deposit-form" action="treasury.php" method="POST" enctype="multipart/form-data" class="space-y-4">
                <?= getCSRFInput() ?>
                <input type="hidden" name="action" id="qd_action_input" value="deposit">

                <!-- Target Safe Selection: Company Main Safe vs Specific Client Safe -->
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 space-y-2.5">
                    <label class="block text-xs font-bold text-slate-700">جهة الإيداع:</label>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="cursor-pointer">
                            <input type="radio" name="qd_target" value="main" checked onchange="toggleQuickDepositTarget('main')" class="peer hidden">
                            <div class="text-center py-2 px-2 rounded-xl border border-slate-300 bg-white text-xs font-bold text-slate-600 peer-checked:bg-emerald-600 peer-checked:text-white peer-checked:border-emerald-600 transition">
                                <i class="fa-solid fa-vault ml-1"></i> الخزنة الرئيسية
                            </div>
                        </label>
                        <label class="cursor-pointer">
                            <input type="radio" name="qd_target" value="client" onchange="toggleQuickDepositTarget('client')" class="peer hidden">
                            <div class="text-center py-2 px-2 rounded-xl border border-slate-300 bg-white text-xs font-bold text-slate-600 peer-checked:bg-indigo-600 peer-checked:text-white peer-checked:border-indigo-600 transition">
                                <i class="fa-solid fa-briefcase ml-1"></i> خزنة عميل محدد
                            </div>
                        </label>
                    </div>

                    <div id="qd_client_box" class="hidden space-y-2 pt-1">
                        <div>
                            <label class="block text-[11px] font-bold text-indigo-900 mb-1">اختر العميل <span class="text-red-500">*</span></label>
                            <select name="client_id" id="qd_client_select" onchange="onQuickDepositClientChange()" class="w-full bg-white border border-indigo-200 rounded-xl px-3 py-2 text-xs font-bold text-slate-800 focus:outline-none">
                                <option value="">-- اختر العميل --</option>
                                <?php foreach ($quickClients as $qCl): ?>
                                    <option value="<?= $qCl['id'] ?>"><?= htmlspecialchars($qCl['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-indigo-900 mb-1">الشغل / المشروع المرتبط (اختياري)</label>
                            <select name="project_id" id="qd_project_select" class="w-full bg-white border border-indigo-200 rounded-xl px-3 py-2 text-xs font-semibold text-slate-700 focus:outline-none">
                                <option value="">-- حساب العميل العام --</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">المبلغ المودع والعملة <span class="text-red-500">*</span></label>
                    <div class="flex gap-2">
                        <div class="relative flex-1">
                            <input type="number" step="0.01" min="0.01" name="amount" required placeholder="0.00" class="w-full text-xl font-bold bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 text-emerald-600 focus:bg-white focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                        </div>
                        <div class="w-36 shrink-0">
                            <select name="currency" id="qd_currency_select" class="w-full h-full text-xs font-bold bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-slate-800 focus:bg-white focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                                <option value="ج.م" <?= ($currentUser['currency'] ?? 'ج.م') === 'ج.م' ? 'selected' : '' ?>>ج.م (جنيه)</option>
                                <option value="$" <?= ($currentUser['currency'] ?? 'ج.م') === '$' ? 'selected' : '' ?>>$ (دولار)</option>
                                <option value="ر.س" <?= ($currentUser['currency'] ?? 'ج.م') === 'ر.س' ? 'selected' : '' ?>>ر.س (ريال)</option>
                                <option value="€" <?= ($currentUser['currency'] ?? 'ج.م') === '€' ? 'selected' : '' ?>>€ (يورو)</option>
                                <option value="د.إ" <?= ($currentUser['currency'] ?? 'ج.م') === 'د.إ' ? 'selected' : '' ?>>د.إ (درهم)</option>
                                <option value="د.ك" <?= ($currentUser['currency'] ?? 'ج.م') === 'د.ك' ? 'selected' : '' ?>>د.ك (دينار)</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">مصدر الإيداع / البند <span class="text-red-500">*</span></label>
                    <input type="text" name="category" id="qd_category_input" required placeholder="مثال: تحويل بنكي، توريد مبيعات، رصيد إضافي" class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">تاريخ الإيداع</label>
                    <input type="date" name="transaction_date" value="<?= date('Y-m-d') ?>" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-emerald-500 focus:outline-none">
                </div>

                <div id="qd_client_extras" class="hidden space-y-3">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">إرفاق إيصال التحويل من العميل (صورة أو PDF)</label>
                        <input type="file" name="attachment" accept=".png,.jpg,.jpeg,.webp,.pdf" class="w-full text-xs text-slate-600 file:ml-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-amber-50 file:text-amber-800 bg-slate-50 border border-slate-300 rounded-xl p-1">
                    </div>
                    <div class="flex items-center space-x-2 space-x-reverse p-2.5 rounded-xl bg-indigo-50 border border-indigo-200">
                        <input type="checkbox" id="qd_issue_receipt" name="issue_receipt" value="1" checked class="rounded text-indigo-600 w-4 h-4">
                        <label for="qd_issue_receipt" class="text-xs font-bold text-indigo-900 cursor-pointer">
                            إصدار فاتورة / إيصال استلام إلكتروني (مع QR) للعميل
                        </label>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">ملاحظات أو تفاصيل إضافية</label>
                    <textarea name="description" rows="2" placeholder="أي تفاصيل أو رقم إيصال..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-emerald-500 focus:outline-none"></textarea>
                </div>

                <div class="flex items-center space-x-2 space-x-reverse pt-2">
                    <button type="submit" class="flex-1 bg-emerald-600 hover:bg-emerald-700 text-white font-bold py-2.5 px-4 rounded-xl shadow-md transition text-sm">
                        تأكيد الإيداع الآن
                    </button>
                    <button type="button" onclick="closeModal('quick-deposit-modal')" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold py-2.5 px-4 rounded-xl transition text-sm">
                        إلغاء
                    </button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- QUICK EXPENSE MODAL -->
    <?php if (!empty($activeCompanyId) && hasModule('expenses')): ?>
    <div id="quick-expense-modal" class="modal-container fixed inset-0 z-50 hidden items-center justify-center bg-slate-900/60 backdrop-blur-xs p-4 overflow-y-auto">
        <div class="modal-backdrop fixed inset-0"></div>
        <div class="relative bg-white rounded-2xl shadow-2xl max-w-md w-full p-6 modal-animate-enter z-10 border border-slate-100 my-auto max-h-[92vh] overflow-y-auto">
            <div class="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
                <div class="flex items-center space-x-2 space-x-reverse">
                    <div class="w-8 h-8 rounded-lg bg-rose-100 text-rose-600 flex items-center justify-center font-bold">
                        <i class="fa-solid fa-receipt"></i>
                    </div>
                    <h3 class="font-bold text-slate-800 text-lg">تسجيل مصروف جديد</h3>
                </div>
                <button onclick="closeModal('quick-expense-modal')" class="text-slate-400 hover:text-slate-600 text-lg">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <form id="quick-expense-form" action="expenses.php" method="POST" enctype="multipart/form-data" class="space-y-4">
                <?= getCSRFInput() ?>
                <input type="hidden" name="action" id="qe_action_input" value="create_expense">

                <!-- Target Safe Selection: Company Main Safe vs Client Safe -->
                <div class="p-3 rounded-xl bg-slate-50 border border-slate-200 space-y-2.5">
                    <label class="block text-xs font-bold text-slate-700">الخصم من حساب:</label>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="cursor-pointer">
                            <input type="radio" name="qe_target" value="main" checked onchange="toggleQuickExpenseTarget('main')" class="peer hidden">
                            <div class="text-center py-2 px-2 rounded-xl border border-slate-300 bg-white text-xs font-bold text-slate-600 peer-checked:bg-rose-600 peer-checked:text-white peer-checked:border-rose-600 transition">
                                <i class="fa-solid fa-vault ml-1"></i> الخزنة الرئيسية
                            </div>
                        </label>
                        <label class="cursor-pointer">
                            <input type="radio" name="qe_target" value="client" onchange="toggleQuickExpenseTarget('client')" class="peer hidden">
                            <div class="text-center py-2 px-2 rounded-xl border border-slate-300 bg-white text-xs font-bold text-slate-600 peer-checked:bg-indigo-600 peer-checked:text-white peer-checked:border-indigo-600 transition">
                                <i class="fa-solid fa-briefcase ml-1"></i> خزنة عميل محدد
                            </div>
                        </label>
                    </div>

                    <div id="qe_client_box" class="hidden space-y-2 pt-1">
                        <div>
                            <label class="block text-[11px] font-bold text-indigo-900 mb-1">اختر العميل <span class="text-red-500">*</span></label>
                            <select name="client_id" id="qe_client_select" onchange="onQuickExpenseClientChange()" class="w-full bg-white border border-indigo-200 rounded-xl px-3 py-2 text-xs font-bold text-slate-800 focus:outline-none">
                                <option value="">-- اختر العميل --</option>
                                <?php foreach ($quickClients as $qCl): ?>
                                    <option value="<?= $qCl['id'] ?>"><?= htmlspecialchars($qCl['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-indigo-900 mb-1">الشغل / المشروع المرتبط</label>
                            <select name="project_id" id="qe_project_select" class="w-full bg-white border border-indigo-200 rounded-xl px-3 py-2 text-xs font-semibold text-slate-700 focus:outline-none">
                                <option value="">-- حساب العميل العام --</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">المبلغ المطلوب سحبه والعملة <span class="text-red-500">*</span></label>
                    <div class="flex gap-2">
                        <div class="relative flex-1">
                            <input type="number" step="0.01" min="0.01" name="amount" required placeholder="0.00" class="w-full text-xl font-bold bg-slate-50 border border-slate-300 rounded-xl px-4 py-2.5 text-rose-600 focus:bg-white focus:ring-2 focus:ring-rose-500 focus:outline-none">
                        </div>
                        <div class="w-36 shrink-0">
                            <select name="currency" id="qe_currency_select" class="w-full h-full text-xs font-bold bg-slate-50 border border-slate-300 rounded-xl px-2.5 py-2 text-slate-800 focus:bg-white focus:ring-2 focus:ring-rose-500 focus:outline-none">
                                <option value="ج.م" <?= ($currentUser['currency'] ?? 'ج.م') === 'ج.م' ? 'selected' : '' ?>>ج.م (جنيه)</option>
                                <option value="$" <?= ($currentUser['currency'] ?? 'ج.م') === '$' ? 'selected' : '' ?>>$ (دولار)</option>
                                <option value="ر.س" <?= ($currentUser['currency'] ?? 'ج.م') === 'ر.س' ? 'selected' : '' ?>>ر.س (ريال)</option>
                                <option value="€" <?= ($currentUser['currency'] ?? 'ج.م') === '€' ? 'selected' : '' ?>>€ (يورو)</option>
                                <option value="د.إ" <?= ($currentUser['currency'] ?? 'ج.م') === 'د.إ' ? 'selected' : '' ?>>د.إ (درهم)</option>
                                <option value="د.ك" <?= ($currentUser['currency'] ?? 'ج.م') === 'د.ك' ? 'selected' : '' ?>>د.ك (دينار)</option>
                            </select>
                        </div>
                    </div>
                    <?php if (!empty($mainSafe)): ?>
                        <div id="qe_main_safe_hint" class="text-[11px] text-slate-500 mt-1.5 flex flex-wrap items-center gap-1.5">
                            <span>الرصيد المتاح بالخزنة:</span>
                            <?php foreach (($mainSafe['balances'] ?? [$currentUser['currency'] ?? 'ج.م' => $mainSafe['balance']]) as $mCurr => $mBal): ?>
                                <span class="font-black text-slate-800 bg-slate-100 px-2 py-0.5 rounded-md border border-slate-200 dir-ltr"><?= formatMoney($mBal, $mCurr) ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div id="qe_main_cat_box">
                    <label class="block text-xs font-bold text-slate-700 mb-1">بند المصروف <span class="text-red-500">*</span></label>
                    <select name="category_id" id="qe_category_select" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-rose-500 focus:outline-none font-medium">
                        <option value="">-- اختر بند المصروف --</option>
                        <?php foreach ($quickCategories as $qCat): ?>
                            <option value="<?= $qCat['id'] ?>"><?= htmlspecialchars($qCat['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div id="qe_client_cat_box" class="hidden">
                    <label class="block text-xs font-bold text-slate-700 mb-1">بند الصرف / المصنع / الشحن <span class="text-red-500">*</span></label>
                    <input type="text" name="category" id="qe_client_cat_input" placeholder="مثال: سداد لمصنع / قيمة حاوية / شحن..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-rose-500 focus:outline-none">
                </div>

                <div id="qe_main_title_box">
                    <label class="block text-xs font-bold text-slate-700 mb-1">عنوان / سبب المصروف <span class="text-red-500">*</span></label>
                    <input type="text" name="title" id="qe_title_input" required placeholder="مثال: شراء شاي وسكر، فاتورة كهرباء شهر 10..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-rose-500 focus:outline-none">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">تاريخ الصرف</label>
                    <input type="date" name="expense_date" id="qe_date_input" value="<?= date('Y-m-d') ?>" required class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-rose-500 focus:outline-none">
                </div>

                <div id="qe_client_extras" class="hidden space-y-2.5">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">إرفاق فاتورة المصنع / مستند الصرف</label>
                        <input type="file" name="attachment" accept=".png,.jpg,.jpeg,.webp,.pdf" class="w-full text-xs text-slate-600 file:ml-2 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-bold file:bg-amber-50 file:text-amber-800 bg-slate-50 border border-slate-300 rounded-xl p-1">
                    </div>
                    <div class="flex items-center space-x-2 space-x-reverse p-2 rounded-xl bg-amber-50 border border-amber-200">
                        <input type="checkbox" id="qe_allow_overdraft" name="allow_overdraft" value="1" checked class="rounded text-amber-600 w-4 h-4">
                        <label for="qe_allow_overdraft" class="text-[11px] font-bold text-amber-900 cursor-pointer">السماح بالصرف المكشوف (عجز على حساب العميل)</label>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">تفاصيل إضافية / المورد / رقم الفاتورة</label>
                    <textarea name="description" rows="2" placeholder="اختياري..." class="w-full bg-slate-50 border border-slate-300 rounded-xl px-3 py-2 text-sm focus:bg-white focus:ring-2 focus:ring-rose-500 focus:outline-none"></textarea>
                </div>

                <div class="flex items-center space-x-2 space-x-reverse pt-2">
                    <button type="submit" class="flex-1 bg-rose-600 hover:bg-rose-700 text-white font-bold py-2.5 px-4 rounded-xl shadow-md transition text-sm">
                        صرف المبلغ وخصمه
                    </button>
                    <button type="button" onclick="closeModal('quick-expense-modal')" class="bg-slate-100 hover:bg-slate-200 text-slate-700 font-semibold py-2.5 px-4 rounded-xl transition text-sm">
                        إلغاء
                    </button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
    const QUICK_PROJECTS_BY_CLIENT = <?= json_encode($quickProjectsByClient, JSON_UNESCAPED_UNICODE) ?>;

    function populateProjectsSelect(clientSelectId, projectSelectId) {
        const clId = document.getElementById(clientSelectId)?.value;
        const projSelect = document.getElementById(projectSelectId);
        if (!projSelect) return;
        projSelect.innerHTML = '<option value="">-- حساب العميل العام --</option>';
        if (clId && QUICK_PROJECTS_BY_CLIENT[clId]) {
            QUICK_PROJECTS_BY_CLIENT[clId].forEach(p => {
                const opt = document.createElement('option');
                opt.value = p.id;
                opt.textContent = p.title + ' (' + p.currency + ')';
                projSelect.appendChild(opt);
            });
        }
    }

    function toggleQuickDepositTarget(target) {
        const form = document.getElementById('quick-deposit-form');
        const actionIn = document.getElementById('qd_action_input');
        const clBox = document.getElementById('qd_client_box');
        const clSel = document.getElementById('qd_client_select');
        const extras = document.getElementById('qd_client_extras');
        const currSel = document.getElementById('qd_currency_select');
        const catIn = document.getElementById('qd_category_input');

        if (target === 'client') {
            clBox.classList.remove('hidden');
            extras.classList.remove('hidden');
            clSel.setAttribute('required', 'required');
            actionIn.value = 'client_deposit';
            currSel.value = '$';
            if (!catIn.value) catIn.value = 'تحويل / دفعة من العميل';
            onQuickDepositClientChange();
        } else {
            clBox.classList.add('hidden');
            extras.classList.add('hidden');
            clSel.removeAttribute('required');
            form.action = 'treasury.php';
            actionIn.value = 'deposit';
        }
    }

    function onQuickDepositClientChange() {
        const clId = document.getElementById('qd_client_select')?.value;
        const form = document.getElementById('quick-deposit-form');
        if (clId) {
            form.action = 'client_view.php?id=' + encodeURIComponent(clId);
        } else {
            form.action = 'treasury.php';
        }
        populateProjectsSelect('qd_client_select', 'qd_project_select');
    }

    function toggleQuickExpenseTarget(target) {
        const form = document.getElementById('quick-expense-form');
        const actionIn = document.getElementById('qe_action_input');
        const clBox = document.getElementById('qe_client_box');
        const clSel = document.getElementById('qe_client_select');
        const mainCatBox = document.getElementById('qe_main_cat_box');
        const mainCatSel = document.getElementById('qe_category_select');
        const clientCatBox = document.getElementById('qe_client_cat_box');
        const clientCatIn = document.getElementById('qe_client_cat_input');
        const mainTitleBox = document.getElementById('qe_main_title_box');
        const mainTitleIn = document.getElementById('qe_title_input');
        const clientExtras = document.getElementById('qe_client_extras');
        const mainSafeHint = document.getElementById('qe_main_safe_hint');
        const dateIn = document.getElementById('qe_date_input');
        const currSel = document.getElementById('qe_currency_select');

        if (target === 'client') {
            clBox.classList.remove('hidden');
            clientCatBox.classList.remove('hidden');
            clientExtras.classList.remove('hidden');
            mainCatBox.classList.add('hidden');
            mainTitleBox.classList.add('hidden');
            if (mainSafeHint) mainSafeHint.classList.add('hidden');

            clSel.setAttribute('required', 'required');
            clientCatIn.setAttribute('required', 'required');
            mainCatSel.removeAttribute('required');
            mainTitleIn.removeAttribute('required');

            dateIn.name = 'transaction_date';
            actionIn.value = 'client_expense';
            currSel.value = '$';
            onQuickExpenseClientChange();
        } else {
            clBox.classList.add('hidden');
            clientCatBox.classList.add('hidden');
            clientExtras.classList.add('hidden');
            mainCatBox.classList.remove('hidden');
            mainTitleBox.classList.remove('hidden');
            if (mainSafeHint) mainSafeHint.classList.remove('hidden');

            clSel.removeAttribute('required');
            clientCatIn.removeAttribute('required');
            mainCatSel.setAttribute('required', 'required');
            mainTitleIn.setAttribute('required', 'required');

            dateIn.name = 'expense_date';
            form.action = 'expenses.php';
            actionIn.value = 'create_expense';
        }
    }

    function onQuickExpenseClientChange() {
        const clId = document.getElementById('qe_client_select')?.value;
        const form = document.getElementById('quick-expense-form');
        if (clId) {
            form.action = 'client_view.php?id=' + encodeURIComponent(clId);
        } else {
            form.action = 'expenses.php';
        }
        populateProjectsSelect('qe_client_select', 'qe_project_select');
    }
    </script>

    <!-- Scripts -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="assets/js/app.js"></script>
</body>
</html>
