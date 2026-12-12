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
     * Ventilation en masse (action 'ventil') utilisant resolveTargetForLine()
     */
    public function doActions($parameters, &$object, &$action, $hookmanager)
    {
        global $mysoc, $user;

        $contexts = explode(':', $parameters['context']);
        if (!in_array('accountancycustomerlist', $contexts) && !in_array('accountancycustomerlines', $contexts)) {
            return 0;
        }

        if ($action == 'ventil') {
            $mesCodes = GETPOST('mesCodes', 'array');

            if (!empty($mesCodes)) {
                list($allowedRoots, $excludedAccounts, $vatMap) = $this->getConfigData();

                $cacheTargetIds = array();
                $linesToKeepForStandard = array();

                foreach ($mesCodes as $lineId) {
                    $lineId = (int) $lineId;

                    // Compte choisi dans le menu déroulant individuel de la ligne (pour lignes libres sans produit)
                    $lineSuggestedId = GETPOSTINT('codeventil_' . $lineId);
                    $lineSuggestedAccount = '';
                    if ($lineSuggestedId > 0) {
                        $accLine = new AccountingAccount($this->db);
                        if ($accLine->fetch($lineSuggestedId) > 0) {
                            $lineSuggestedAccount = trim($accLine->account_number);
                        }
                    }

                    $sql = "SELECT fd.tva_tx, p.accountancy_code_sell as prod_account";
                    $sql .= " FROM " . MAIN_DB_PREFIX . "facturedet as fd";
                    $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON fd.fk_product = p.rowid";
                    $sql .= " WHERE fd.rowid = " . $lineId . " LIMIT 1";

                    $resql = $this->db->query($sql);
                    if ($resql && ($obj = $this->db->fetch_object($resql))) {
                        // Priorité au compte sélectionné dans le menu déroulant de la ligne s'il existe, sinon compte du produit
                        $baseAccount = ($lineSuggestedAccount !== '') ? $lineSuggestedAccount : trim((string) $obj->prod_account);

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

                            if ($cacheTargetIds[$targetAccount] > 0) {
                                $this->db->query("UPDATE " . MAIN_DB_PREFIX . "facturedet SET fk_code_ventilation = " . $cacheTargetIds[$targetAccount] . " WHERE rowid = " . $lineId);
                                continue;
                            }
                        }
                    }
                    $linesToKeepForStandard[] = $lineId;
                }

                $_POST['mesCodes'] = $linesToKeepForStandard;
            }
        }

        return 0;
    }

    /**
     * Transmet au JS les lignes pré-résolues par PHP + la configuration pour les lignes libres modifiées à l'écran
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
            $sql = "SELECT fd.tva_tx, fd.total_ht, fd.situation_percent,";
            $sql .= " f.type as facture_type,";
            $sql .= " prev_fd.situation_percent as prev_situation_percent,";
            $sql .= " p.accountancy_code_sell as prod_account";
            $sql .= " FROM " . MAIN_DB_PREFIX . "facturedet as fd";
            $sql .= " INNER JOIN " . MAIN_DB_PREFIX . "facture as f ON f.rowid = fd.fk_facture";
            $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "facturedet as prev_fd ON prev_fd.rowid = fd.fk_prev_id";
            $sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON fd.fk_product = p.rowid";
            $sql .= " WHERE fd.rowid = " . $lineId . " LIMIT 1";

            $resql = $this->db->query($sql);
            if ($resql && ($obj = $this->db->fetch_object($resql))) {
                $facType = (int) $obj->facture_type;
                $totalHt = (float) $obj->total_ht;
                if (round($totalHt, 2) == 0.0) {
                    $linesToKeepForStandard[] = $lineId;
                    continue;
                }
                // ignorer la ligne uniquement si le pourcentage d'avancement n'a pas bougé depuis la situation précédente
                if ($facType === 5) {
                    $currPct = ($obj->situation_percent !== null) ? (float) $obj->situation_percent : 100.0;
                    $prevPct = ($obj->prev_situation_percent !== null) ? (float) $obj->prev_situation_percent : 0.0;

                    if (round($currPct - $prevPct, 4) == 0.0) {
                        $linesToKeepForStandard[] = $lineId;
                        continue;
                    }
                }

                // Priorité au compte sélectionné dans le menu déroulant de la ligne s'il existe, sinon compte du produit
                $baseAccount = ($lineSuggestedAccount !== '') ? $lineSuggestedAccount : trim((string) $obj->prod_account);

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

                    if ($cacheTargetIds[$targetAccount] > 0) {
                        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "facturedet SET fk_code_ventilation = " . $cacheTargetIds[$targetAccount] . " WHERE rowid = " . $lineId);
                        continue;
                    }
                }
            }
        }

        $jsPayload = json_encode(array(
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
