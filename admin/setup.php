<?php

$res = 0;
if (!$res && file_exists("../../main.inc.php")) {
    $res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
    $res = @include "../../../main.inc.php";
}
if (!$res) {
    die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
require_once __DIR__ . '/../class/vatventilation.class.php';

if (!$user->admin) {
    accessforbidden();
}

$action = GETPOST('action', 'aZ09');

if ($action == 'update') {
    $allowedRootsInput = trim(GETPOST('allowed_roots', 'alphanohtml'));
    $indices = GETPOST('vat_indice', 'array');
    $displayedSubAccounts = GETPOST('displayed_subaccounts', 'array');
    $checkedSubAccounts = GETPOST('checked_subaccounts', 'array');

    // 1. Enregistrer VATVENTILATION_ALLOWED_ROOTS
    $rootsArray = array();
    if ($allowedRootsInput !== '') {
        foreach (explode(',', $allowedRootsInput) as $r) {
            $rClean = trim($r);
            if ($rClean !== '' && !in_array($rClean, $rootsArray)) {
                $rootsArray[] = $rClean;
            }
        }
    }
    dolibarr_set_const($db, 'VATVENTILATION_ALLOWED_ROOTS', implode(',', $rootsArray), 'chaine', 0, '', $conf->entity);

    // 2. Enregistrer les sous-comptes décochés dans VATVENTILATION_EXCLUDED_ACCOUNTS
    $excludedAccounts = array();
    $checkedSet = is_array($checkedSubAccounts) ? array_map('trim', $checkedSubAccounts) : array();

    if (is_array($displayedSubAccounts)) {
        foreach ($displayedSubAccounts as $subAcc) {
            $subClean = trim($subAcc);
            if ($subClean !== '' && !in_array($subClean, $checkedSet)) {
                $excludedAccounts[] = $subClean;
            }
        }
    }
    dolibarr_set_const($db, 'VATVENTILATION_EXCLUDED_ACCOUNTS', implode(',', $excludedAccounts), 'chaine', 0, '', $conf->entity);

    // 3. Mettre à jour les indices dans llx_c_tva
    if (is_array($indices)) {
        foreach ($indices as $rowid => $val) {
            $rowid = (int) $rowid;
            $valClean = trim($val);

            $sql = "UPDATE " . MAIN_DB_PREFIX . "c_tva";
            $sql .= " SET vat_indice = " . ($valClean !== '' ? "'" . $db->escape($valClean) . "'" : "NULL");
            $sql .= " WHERE rowid = " . $rowid;
            $db->query($sql);
        }
    }

    // 4. Générer les comptes sur 8 chiffres UNIQUEMENT pour les sous-comptes restés cochés
    if (!empty($rootsArray) && !empty($checkedSet)) {
        $likeClauses = array();
        foreach ($rootsArray as $root) {
            $likeClauses[] = "accountancy_code_sell LIKE '" . $db->escape($root) . "%'";
        }

        $realProductAccounts = array();
        $sqlProd = "SELECT DISTINCT accountancy_code_sell FROM " . MAIN_DB_PREFIX . "product";
        $sqlProd .= " WHERE entity IN (" . getEntity('product') . ")";
        $sqlProd .= " AND (" . implode(' OR ', $likeClauses) . ")";

        $resProd = $db->query($sqlProd);
        if ($resProd) {
            while ($objProd = $db->fetch_object($resProd)) {
                $acc = trim($objProd->accountancy_code_sell);
                if ($acc !== '') {
                    $realProductAccounts[] = $acc;
                }
            }
        }

        if (!empty($realProductAccounts)) {
            $sqlTva = "SELECT taux, vat_indice FROM " . MAIN_DB_PREFIX . "c_tva";
            $sqlTva .= " WHERE fk_pays = " . ((int) $mysoc->country_id);
            $sqlTva .= " AND active = 1 AND vat_indice IS NOT NULL AND vat_indice <> ''";

            $resTva = $db->query($sqlTva);
            if ($resTva) {
                while ($objTva = $db->fetch_object($resTva)) {
                    $indice = trim($objTva->vat_indice);
                    foreach ($realProductAccounts as $realAcc) {
                        $targetNumber = VATventilationHelper::buildTargetAccountNumber($realAcc, $indice);
                        // On crée uniquement si le sous-compte sur 8 chiffres est coché
                        if (in_array($targetNumber, $checkedSet)) {
                            VATventilationHelper::getOrCreateIndexedAccount($db, $user, $realAcc, $targetNumber, $objTva->taux);
                        }
                    }
                }
            }
        }
    }

    setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
    header("Location: " . $_SERVER["PHP_SELF"]);
    exit;
}

// Lecture des paramètres actuels
$allowedRootsStr = getDolGlobalString('VATVENTILATION_ALLOWED_ROOTS', '704');
$rootsArray = ($allowedRootsStr !== '') ? array_map('trim', explode(',', $allowedRootsStr)) : array();

$excludedStr = getDolGlobalString('VATVENTILATION_EXCLUDED_ACCOUNTS', '');
$excludedArray = ($excludedStr !== '') ? array_map('trim', explode(',', $excludedStr)) : array();

// Résolution du code texte du plan comptable actif (ex: PCG99-BASE)
$pcgVersion = '';
$chartId = getDolGlobalInt('CHARTOFACCOUNTS');
if ($chartId > 0) {
    $sqlSys = "SELECT pcg_version FROM " . MAIN_DB_PREFIX . "accounting_system WHERE rowid = " . $chartId;
    $resSys = $db->query($sqlSys);
    if ($resSys && ($objSys = $db->fetch_object($resSys))) {
        $pcgVersion = $objSys->pcg_version;
    }
}

// Charger tous les comptes du plan comptable actif correspondant aux racines
$existingChartAccounts = array();
if (!empty($rootsArray) && $pcgVersion !== '') {
    $likeChart = array();
    foreach ($rootsArray as $root) {
        if ($root !== '') {
            $likeChart[] = "account_number LIKE '" . $db->escape($root) . "%'";
        }
    }
    if (!empty($likeChart)) {
        $sqlChart = "SELECT rowid, account_number, label, active FROM " . MAIN_DB_PREFIX . "accounting_account";
        $sqlChart .= " WHERE fk_pcg_version = '" . $db->escape($pcgVersion) . "'";
        $sqlChart .= " AND (" . implode(' OR ', $likeChart) . ")";
        $sqlChart .= " AND entity = " . ((int) $conf->entity);
        $resChart = $db->query($sqlChart);
        if ($resChart) {
            while ($objChart = $db->fetch_object($resChart)) {
                $num = trim($objChart->account_number);
                $existingChartAccounts[$num] = array(
                    'id'     => (int) $objChart->rowid,
                    'label'  => $objChart->label,
                    'active' => (int) $objChart->active
                );
            }
        }
    }
}

// Récupérer les taux de TVA actifs
$tvaRows = array();
$activeIndices = array();
$sqlTvaList = "SELECT rowid, code, taux, note, vat_indice";
$sqlTvaList .= " FROM " . MAIN_DB_PREFIX . "c_tva";
$sqlTvaList .= " WHERE fk_pays = " . ((int) $mysoc->country_id);
$sqlTvaList .= " AND active = 1";
$sqlTvaList .= " ORDER BY taux DESC, code ASC";

$resTvaList = $db->query($sqlTvaList);
if ($resTvaList) {
    while ($objTva = $db->fetch_object($resTvaList)) {
        $tvaRows[] = $objTva;
        $ind = trim((string) $objTva->vat_indice);
        if ($ind !== '') {
            $activeIndices[] = array(
                'taux'   => $objTva->taux,
                'indice' => $ind
            );
        }
    }
}

// Récupérer tous les sous-comptes produits correspondant aux racines autorisées
$matchingAccounts = array();
if (!empty($rootsArray)) {
    $likeProd = array();
    foreach ($rootsArray as $root) {
        if ($root !== '') {
            $likeProd[] = "accountancy_code_sell LIKE '" . $db->escape($root) . "%'";
        }
    }

    if (!empty($likeProd)) {
        $sqlProd = "SELECT DISTINCT accountancy_code_sell";
        $sqlProd .= " FROM " . MAIN_DB_PREFIX . "product";
        $sqlProd .= " WHERE entity IN (" . getEntity('product') . ")";
        $sqlProd .= " AND (" . implode(' OR ', $likeProd) . ")";
        $sqlProd .= " ORDER BY accountancy_code_sell ASC";

        $resProd = $db->query($sqlProd);
        if ($resProd) {
            while ($objProd = $db->fetch_object($resProd)) {
                $code = trim($objProd->accountancy_code_sell);
                if ($code !== '') {
                    $matchingAccounts[] = $code;
                }
            }
        }
    }
}

llxHeader('', 'Configuration VATventilation');

$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">' . $langs->trans("BackToModuleList") . '</a>';
print load_fiche_titre('Configuration de VATventilation', $linkback, 'title_setup');

print '<form method="POST" action="' . $_SERVER["PHP_SELF"] . '">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="update">';

// Bloc 1 : Racines autorisées
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Paramètre</td>';
print '<td>Valeur</td>';
print '</tr>';
print '<tr class="oddeven">';
print '<td><strong>Comptes comptables racines autorisés</strong><br>';
print '<span class="opacitymedium">Séparées par des virgules (ex: 704 ou 704,703).<br>Tous les sous-comptes produits commençant par ces racines (ex: 7046, 70411, 704001) seront ventilés sur 8 chiffres.</span></td>';
print '<td><input type="text" class="flat minwidth200" name="allowed_roots" value="' . dol_escape_htmltag($allowedRootsStr) . '" placeholder="704"></td>';
print '</tr>';
print '</table>';

print '<br>';

// Bloc 2 : Tableau des taux de TVA actifs
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>ID</td>';
print '<td>Code TVA</td>';
print '<td>Taux (%)</td>';
print '<td>Libellé dictionnaire</td>';
print '<td><strong>Numéro d\'indice (8e chiffre)</strong></td>';
print '</tr>';

foreach ($tvaRows as $obj) {
    print '<tr class="oddeven">';
    print '<td>' . ((int) $obj->rowid) . '</td>';
    print '<td>' . dol_escape_htmltag($obj->code) . '</td>';
    print '<td>' . price2num($obj->taux) . ' %</td>';
    print '<td>' . dol_escape_htmltag($obj->note) . '</td>';
    print '<td><input type="text" class="flat minwidth200" name="vat_indice[' . ((int) $obj->rowid) . ']" value="' . dol_escape_htmltag($obj->vat_indice) . '" placeholder="laisser vide si inutilisé"></td>';
    print '</tr>';
}

print '</table>';

print '<br>';

// Bloc 3 : Comptes produits détectés + Sous-comptes indicés cochables
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td style="width: 90px;"><input type="checkbox" id="chk-all-accounts" checked="checked"> Inclure</td>';
print '<td>Compte produit / Sous-compte indicé (8 chiffres)</td>';
print '<td>Libellé plan comptable</td>';
print '<td>Statut</td>';
print '</tr>';

if (!empty($matchingAccounts)) {
    foreach ($matchingAccounts as $code) {
        $parentInfo = isset($existingChartAccounts[$code]) ? $existingChartAccounts[$code] : null;

        // Vérifier si au moins un enfant est coché pour déterminer l'état initial de la case père
        $anyChildChecked = false;
        if (!empty($activeIndices)) {
            foreach ($activeIndices as $item) {
                $tNum = VATventilationHelper::buildTargetAccountNumber($code, $item['indice']);
                if (!in_array($tNum, $excludedArray)) {
                    $anyChildChecked = true;
                    break;
                }
            }
        } else {
            $anyChildChecked = !in_array($code, $excludedArray);
        }

        $parentCheckedAttr = $anyChildChecked ? ' checked="checked"' : '';

        // Ligne principale : Compte produit père
        print '<tr class="oddeven" style="background-color: rgba(0, 0, 0, 0.02);">';
        print '<td>';
        print '<input type="checkbox" class="chk-parent" data-parent="' . dol_escape_htmltag($code) . '"' . $parentCheckedAttr . '>';
        print '</td>';
        print '<td><strong>' . dol_escape_htmltag($code) . '</strong></td>';
        print '<td><strong>' . ($parentInfo ? dol_escape_htmltag($parentInfo['label']) : '<span class="opacitymedium">Non trouvé dans le plan comptable</span>') . '</strong></td>';
        print '<td>';
        if ($parentInfo === null) {
            print '<span class="badge badge-status8">Absent du plan comptable</span>';
        } elseif (empty($parentInfo['active'])) {
            print '<span class="badge badge-status8">Père inactif</span>';
        } else {
            print '<span class="badge badge-status4">Compte père actif</span>';
        }
        print '</td>';
        print '</tr>';

        // Lignes enfants : Sous-comptes indicés sur 8 chiffres avec case individuelle
        if (!empty($activeIndices)) {
            foreach ($activeIndices as $item) {
                $targetNumber = VATventilationHelper::buildTargetAccountNumber($code, $item['indice']);
                $childInfo = isset($existingChartAccounts[$targetNumber]) ? $existingChartAccounts[$targetNumber] : null;
                $expectedLabel = ($parentInfo ? trim($parentInfo['label']) : $code) . ' - ' . price2num($item['taux']) . '%';

                $isChildChecked = !in_array($targetNumber, $excludedArray);
                $childCheckedAttr = $isChildChecked ? ' checked="checked"' : '';

                print '<tr class="oddeven">';
                print '<td style="padding-left: 25px;">';
                print '<input type="hidden" name="displayed_subaccounts[]" value="' . dol_escape_htmltag($targetNumber) . '">';
                print '<input type="checkbox" class="chk-child" data-child-of="' . dol_escape_htmltag($code) . '" name="checked_subaccounts[]" value="' . dol_escape_htmltag($targetNumber) . '"' . $childCheckedAttr . '>';
                print '</td>';
                print '<td style="padding-left: 25px;"><span class="opacitymedium">↳</span> ' . dol_escape_htmltag($targetNumber) . '</td>';
                print '<td>' . ($childInfo ? dol_escape_htmltag($childInfo['label']) : '<span class="opacitymedium">' . dol_escape_htmltag($expectedLabel) . '</span>') . '</td>';
                print '<td>';
                if (!$isChildChecked) {
                    print '<span class="badge badge-status0">Exclu (décoché)</span>';
                } elseif ($childInfo !== null) {
                    if (!empty($childInfo['active'])) {
                        print '<span class="badge badge-status4">Existant (Actif)</span>';
                    } else {
                        print '<span class="badge badge-status8">Existant (Inactif)</span>';
                    }
                } else {
                    if ($parentInfo === null) {
                        print '<span class="badge badge-status8">Impossible (père absent)</span>';
                    } else {
                        print '<span class="badge badge-status1">À créer lors de l\'enregistrement</span>';
                    }
                }
                print '</td>';
                print '</tr>';
            }
        }
    }
} else {
    print '<tr class="oddeven"><td colspan="4" class="opacitymedium">Aucun sous-compte produit trouvé pour ces racines.</td></tr>';
}
print '</table>';

print '<div class="center" style="margin-top: 15px;">';
print '<input type="submit" class="button button-save" value="' . $langs->trans("Save") . '">';
print '</div>';

print '</form>';

print '<script src="' . DOL_URL_ROOT . '/custom/vatventilation/js/setup.js"></script>';

llxFooter();
$db->close();
