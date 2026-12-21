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
     * Ventilation en masse (action 'ventil') selon le taux de TVA uniquement
     */
    public function doActions($parameters, &$object, &$action, $hookmanager)
    {
        global $user;

        $contexts = explode(':', $parameters['context']);
        if (!in_array('accountancycustomerlist', $contexts) && !in_array('accountancycustomerlines', $contexts)) {
            return 0;
        }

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

                    // En Dolibarr v21, le select s'appelle codeventil35724 (sans underscore)
                    $lineSuggestedId = GETPOSTINT('codeventil' . $lineId);
                    if ($lineSuggestedId <= 0) {
                        $lineSuggestedId = GETPOSTINT('codeventil_' . $lineId);
                    }

                    $lineSuggestedAccount = '';
                    if ($lineSuggestedId > 0) {
                        $accLine = new AccountingAccount($this->db);
                        if ($accLine->fetch($lineSuggestedId) > 0) {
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

                        if ($resolved !== null) {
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
                            if ($newAccountId > 0) {
                                $this->db->query("UPDATE " . MAIN_DB_PREFIX . "facturedet SET fk_code_ventilation = " . $newAccountId . " WHERE rowid = " . $lineId);
                                // Remplacer aussi dans $_POST['codeventil' . $lineId] par sécurité
                                $_POST['codeventil' . $lineId] = $newAccountId;
                                $_REQUEST['codeventil' . $lineId] = $newAccountId;
                                continue;
                            }
                        }
                    }

                    $linesToKeepForStandard[] = $lineId;
                }

                // Retirer les lignes déjà ventilées par le module pour que Dolibarr ne les écrase pas
                $_POST['toselect'] = $linesToKeepForStandard;
                $_REQUEST['toselect'] = $linesToKeepForStandard;
            }
        }

        return 0;
    }

    /**
     * Transmet au JS les lignes pré-résolues + la configuration sur "Lignes de factures à lier"
     */
    public function llxFooter($parameters, &$object, &$action, $hookmanager)
    {
        global $conf;

        if (strpos($_SERVER['PHP_SELF'], '/accountancy/customer/list.php') === false) {
            return 0;
        }

        list($allowedRoots, $excludedAccounts, $vatMap) = $this->getConfigData();

        $pcgVersion = '';
        $chartId = getDolGlobalInt('CHARTOFACCOUNTS');
        if ($chartId > 0) {
            $resSys = $this->db->query("SELECT pcg_version FROM " . MAIN_DB_PREFIX . "accounting_system WHERE rowid = " . $chartId);
            if ($resSys && ($objSys = $this->db->fetch_object($resSys))) {
                $pcgVersion = $objSys->pcg_version;
            }
        }

        $activeAccounts = array();
        $inactiveAccounts = array();

        if (!empty($allowedRoots) && $pcgVersion !== '') {
            $likeClauses = array();
            foreach ($allowedRoots as $root) {
                $likeClauses[] = "account_number LIKE '" . $this->db->escape($root) . "%'";
            }

            $sqlAcc = "SELECT account_number, active FROM " . MAIN_DB_PREFIX . "accounting_account";
            $sqlAcc .= " WHERE fk_pcg_version = '" . $this->db->escape($pcgVersion) . "'";
            $sqlAcc .= " AND (" . implode(' OR ', $likeClauses) . ")";
            $sqlAcc .= " AND entity = " . ((int) $conf->entity);

            $resAcc = $this->db->query($sqlAcc);
            if ($resAcc) {
                while ($objAcc = $this->db->fetch_object($resAcc)) {
                    $num = trim($objAcc->account_number);
                    if (!empty($objAcc->active)) {
                        $activeAccounts[] = $num;
                    } else {
                        $inactiveAccounts[] = $num;
                    }
                }
            }
        }

        $linesData = array();
        if (!empty($allowedRoots) && !empty($vatMap)) {
            $sql = "SELECT fd.rowid, fd.tva_tx, p.accountancy_code_sell as prod_account";
            $sql .= " FROM " . MAIN_DB_PREFIX . "facturedet as fd";
            $sql .= " INNER JOIN " . MAIN_DB_PREFIX . "facture as f ON fd.fk_facture = f.rowid";
            $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON fd.fk_product = p.rowid";
            $sql .= " WHERE f.entity IN (" . getEntity('invoice') . ")";
            $sql .= " AND f.fk_statut > 0";
            $sql .= " AND (fd.fk_code_ventilation IS NULL OR fd.fk_code_ventilation = 0)";

            $resql = $this->db->query($sql);
            if ($resql) {
                while ($obj = $this->db->fetch_object($resql)) {
                    $lineId = (int) $obj->rowid;
                    $baseAccount = trim((string) $obj->prod_account);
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
            'ajaxUrl'  => DOL_URL_ROOT . '/custom/vatventilation/ajax/resolve.php',
            'roots'    => $allowedRoots,
            'excluded' => $excludedAccounts,
            'vatMap'   => $vatMap,
            'active'   => $activeAccounts,
            'inactive' => $inactiveAccounts,
            'lines'    => $linesData
        ));

        $this->resprints .= '<script>window.VATVentilationData = ' . $jsPayload . ';</script>';
        $this->resprints .= '<script src="' . DOL_URL_ROOT . '/custom/vatventilation/js/vatventilation.js"></script>';

        return 0;
    }
}
