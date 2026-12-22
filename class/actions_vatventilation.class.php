<?php

require_once __DIR__ . '/vatventilation.class.php';

class ActionsVATventilation
{
    public $db;
    public $error = '';
    public $errors = array();
    public $results = array();
    public $resprints;

    public function __construct($db)
    {
        $this->db = $db;
    }

    private function getConfigData()
    {
        global $mysoc;

        $rootsConf = trim(getDolGlobalString('VATVENTILATION_ALLOWED_ROOTS', '704'));
        $allowedRoots = ($rootsConf !== '') ? array_map('trim', explode(',', $rootsConf)) : array();

        $excludedConf = trim(getDolGlobalString('VATVENTILATION_EXCLUDED_ACCOUNTS', ''));
        $excludedAccounts = ($excludedConf !== '') ? array_map('trim', explode(',', $excludedConf)) : array();

        $vatMap = array();
        $sql = "SELECT taux, vat_indice FROM " . MAIN_DB_PREFIX . "c_tva";
        $sql .= " WHERE fk_pays = " . ((int) $mysoc->country_id);
        $sql .= " AND active = 1 AND vat_indice IS NOT NULL AND vat_indice <> ''";

        $resql = $this->db->query($sql);
        if ($resql) {
            while ($obj = $this->db->fetch_object($resql)) {
                $vatMap[(string) ((float) $obj->taux)] = trim($obj->vat_indice);
            }
        }

        return array($allowedRoots, $excludedAccounts, $vatMap);
    }

    /**
     * Ventilation manuelle ('ventil') et liaison automatique ('ventilauto' / 'confirm_ventilauto')
     */
    public function doActions($parameters, &$object, &$action, $hookmanager)
    {
        global $user;

        $contexts = explode(':', $parameters['context']);
        $validContexts = array('accountancycustomerlist', 'accountancycustomerlines', 'accountancycustomerindex');
        if (count(array_intersect($validContexts, $contexts)) == 0) {
            return 0;
        }

        // 1. Ventilation manuelle (bouton "Lier" sur Lignes à lier)
        if ($action == 'ventil') {
            $selectedLines = GETPOST('toselect', 'array');

            if (!empty($selectedLines) && is_array($selectedLines)) {
                list($allowedRoots, $excludedAccounts, $vatMap) = $this->getConfigData();

                $cacheTargetIds = array();
                $linesToKeepForStandard = array();

                foreach ($selectedLines as $lineId) {
                    $lineId = (int) $lineId;
                    if ($lineId == 0) {
                        continue;
                    }

                    $lineSuggestedId = GETPOSTINT('codeventil' . $lineId);
                    if ($lineSuggestedId == 0) {
                        $lineSuggestedId = GETPOSTINT('codeventil_' . $lineId);
                    }

                    $lineSuggestedAccount = '';
                    if ($lineSuggestedId != 0) {
                        $accLine = new AccountingAccount($this->db);
                        if ($accLine->fetch($lineSuggestedId) != 0 && $accLine->id != 0) {
                            $lineSuggestedAccount = trim($accLine->account_number);
                        }
                    }

                    $sql = "SELECT fd.tva_tx, fd.product_type, p.accountancy_code_sell as prod_account";
                    $sql .= " FROM " . MAIN_DB_PREFIX . "facturedet as fd";
                    $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON fd.fk_product = p.rowid";
                    $sql .= " WHERE fd.rowid = " . $lineId . " LIMIT 1";

                    $resql = $this->db->query($sql);
                    if ($resql && ($obj = $this->db->fetch_object($resql))) {
                        $baseAccount = ($lineSuggestedAccount !== '') ? $lineSuggestedAccount : trim((string) $obj->prod_account);
                        if ($baseAccount === '') {
                            $defaultConst = ((int) $obj->product_type === 1) ? 'ACCOUNTING_SERVICE_SOLD_ACCOUNT' : 'ACCOUNTING_PRODUCT_SOLD_ACCOUNT';
                            $baseAccount = trim(getDolGlobalString($defaultConst, ''));
                        }

                        $resolved = VATventilationHelper::resolveTargetForLine(
                            $this->db,
                            $baseAccount,
                            $obj->tva_tx,
                            $allowedRoots,
                            $excludedAccounts,
                            $vatMap
                        );

                        if ($resolved !== null && in_array($resolved['status'], array('active', 'create'))) {
                            $targetAccount = $resolved['target'];

                            if (!isset($cacheTargetIds[$targetAccount])) {
                                $cacheTargetIds[$targetAccount] = VATventilationHelper::getOrCreateIndexedAccount(
                                    $this->db,
                                    $user,
                                    $resolved['parent'],
                                    $targetAccount,
                                    $obj->tva_tx
                                );
                            }

                            $newAccountId = (int) $cacheTargetIds[$targetAccount];
                            if ($newAccountId != 0) {
                                $this->db->query("UPDATE " . MAIN_DB_PREFIX . "facturedet SET fk_code_ventilation = " . $newAccountId . " WHERE rowid = " . $lineId);
                                $_POST['codeventil' . $lineId] = $newAccountId;
                                $_REQUEST['codeventil' . $lineId] = $newAccountId;
                                continue;
                            }
                        }
                    }

                    $linesToKeepForStandard[] = $lineId;
                }

                $_POST['toselect'] = $linesToKeepForStandard;
                $_REQUEST['toselect'] = $linesToKeepForStandard;
            }
        }

        // 2. Liaison automatique (bouton "Lier automatiquement")
        if ($action == 'ventilauto' || $action == 'confirm_ventilauto') {
            list($allowedRoots, $excludedAccounts, $vatMap) = $this->getConfigData();

            if (!empty($allowedRoots) && !empty($vatMap)) {
                // Récupérer les éventuelles bornes de dates passées par le formulaire Dolibarr
                $dateStart = dol_mktime(0, 0, 0, GETPOSTINT('search_date_startmonth'), GETPOSTINT('search_date_startday'), GETPOSTINT('search_date_startyear'));
                if (empty($dateStart)) {
                    $dateStart = dol_mktime(0, 0, 0, GETPOSTINT('date_startmonth'), GETPOSTINT('date_startday'), GETPOSTINT('date_startyear'));
                }
                $dateEnd = dol_mktime(23, 59, 59, GETPOSTINT('search_date_endmonth'), GETPOSTINT('search_date_endday'), GETPOSTINT('search_date_endyear'));
                if (empty($dateEnd)) {
                    $dateEnd = dol_mktime(23, 59, 59, GETPOSTINT('date_endmonth'), GETPOSTINT('date_endday'), GETPOSTINT('date_endyear'));
                }

                $sqlAuto = "SELECT fd.rowid, fd.tva_tx, fd.product_type, p.accountancy_code_sell as prod_account";
                $sqlAuto .= " FROM " . MAIN_DB_PREFIX . "facturedet as fd";
                $sqlAuto .= " INNER JOIN " . MAIN_DB_PREFIX . "facture as f ON fd.fk_facture = f.rowid";
                $sqlAuto .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON fd.fk_product = p.rowid";
                $sqlAuto .= " WHERE f.entity IN (" . getEntity('invoice') . ")";
                $sqlAuto .= " AND f.fk_statut != 0";
                $sqlAuto .= " AND (fd.fk_code_ventilation IS NULL OR fd.fk_code_ventilation = 0)";
                $sqlAuto .= " AND fd.product_type IN (0, 1)";

                if (!empty($dateStart)) {
                    $sqlAuto .= " AND f.datef >= '" . $this->db->idate($dateStart) . "'";
                }
                if (!empty($dateEnd)) {
                    $sqlAuto .= " AND f.datef <" . "= '" . $this->db->idate($dateEnd) . "'";
                }

                $resAuto = $this->db->query($sqlAuto);
                if ($resAuto) {
                    $cacheTargetIds = array();
                    $nbAutoBound = 0;

                    while ($obj = $this->db->fetch_object($resAuto)) {
                        $lineId = (int) $obj->rowid;
                        $baseAccount = trim((string) $obj->prod_account);
                        if ($baseAccount === '') {
                            $defaultConst = ((int) $obj->product_type === 1) ? 'ACCOUNTING_SERVICE_SOLD_ACCOUNT' : 'ACCOUNTING_PRODUCT_SOLD_ACCOUNT';
                            $baseAccount = trim(getDolGlobalString($defaultConst, ''));
                        }

                        $resolved = VATventilationHelper::resolveTargetForLine(
                            $this->db,
                            $baseAccount,
                            $obj->tva_tx,
                            $allowedRoots,
                            $excludedAccounts,
                            $vatMap
                        );

                        if ($resolved !== null && in_array($resolved['status'], array('active', 'create'))) {
                            $targetAccount = $resolved['target'];

                            if (!isset($cacheTargetIds[$targetAccount])) {
                                $cacheTargetIds[$targetAccount] = VATventilationHelper::getOrCreateIndexedAccount(
                                    $this->db,
                                    $user,
                                    $resolved['parent'],
                                    $targetAccount,
                                    $obj->tva_tx
                                );
                            }

                            $newAccountId = (int) $cacheTargetIds[$targetAccount];
                            if ($newAccountId != 0) {
                                if ($this->db->query("UPDATE " . MAIN_DB_PREFIX . "facturedet SET fk_code_ventilation = " . $newAccountId . " WHERE rowid = " . $lineId)) {
                                    $nbAutoBound++;
                                }
                            }
                        }
                    }

                    if ($nbAutoBound != 0) {
                        setEventMessages($nbAutoBound . ' ligne(s) ventilée(s) automatiquement avec indice TVA.', null, 'mesgs');
                    }
                }
            }
        }

        return 0;
    }

    /**
     * Transmet au JS les lignes pré-résolues + l'URL AJAX sur "Lignes de factures à lier"
     */
    public function llxFooter($parameters, &$object, &$action, $hookmanager)
    {
        if (strpos($_SERVER['PHP_SELF'], '/accountancy/customer/list.php') === false) {
            return 0;
        }

        list($allowedRoots, $excludedAccounts, $vatMap) = $this->getConfigData();

        $linesData = array();
        if (!empty($allowedRoots) && !empty($vatMap)) {
            $sql = "SELECT fd.rowid, fd.tva_tx, fd.product_type, p.accountancy_code_sell as prod_account";
            $sql .= " FROM " . MAIN_DB_PREFIX . "facturedet as fd";
            $sql .= " INNER JOIN " . MAIN_DB_PREFIX . "facture as f ON fd.fk_facture = f.rowid";
            $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON fd.fk_product = p.rowid";
            $sql .= " WHERE f.entity IN (" . getEntity('invoice') . ")";
            $sql .= " AND f.fk_statut != 0";
            $sql .= " AND (fd.fk_code_ventilation IS NULL OR fd.fk_code_ventilation = 0)";

            $resql = $this->db->query($sql);
            if ($resql) {
                while ($obj = $this->db->fetch_object($resql)) {
                    $lineId = (int) $obj->rowid;
                    $baseAccount = trim((string) $obj->prod_account);
                    if ($baseAccount === '') {
                        $defaultConst = ((int) $obj->product_type === 1) ? 'ACCOUNTING_SERVICE_SOLD_ACCOUNT' : 'ACCOUNTING_PRODUCT_SOLD_ACCOUNT';
                        $baseAccount = trim(getDolGlobalString($defaultConst, ''));
                    }

                    $resolved = VATventilationHelper::resolveTargetForLine(
                        $this->db,
                        $baseAccount,
                        $obj->tva_tx,
                        $allowedRoots,
                        $excludedAccounts,
                        $vatMap
                    );

                    $linesData[$lineId] = array(
                        'rate'     => (string) ((float) $obj->tva_tx),
                        'rateText' => price2num($obj->tva_tx),
                        'resolved' => $resolved
                    );
                }
            }
        }

        $jsPayload = json_encode(array(
            'ajaxUrl' => DOL_URL_ROOT . '/custom/vatventilation/ajax/resolve.php',
            'lines'   => $linesData
        ));

        $this->resprints .= '<' . 'script>window.VATVentilationData = ' . $jsPayload . ';<' . '/script>';
        $this->resprints .= '<' . 'script src="' . DOL_URL_ROOT . '/custom/vatventilation/js/vatventilation.js?v=3"><' . '/script>';

        return 0;
    }
}
