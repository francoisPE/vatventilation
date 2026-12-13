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

$pcgVersion = '';
$chartId = getDolGlobalInt('CHARTOFACCOUNTS');
if ($chartId > 0) {
    $sqlSys = "SELECT pcg_version FROM " . MAIN_DB_PREFIX . "accounting_system WHERE rowid = " . $chartId;
    $resSys = $db->query($sqlSys);
    if ($resSys && ($objSys = $db->fetch_object($resSys))) {
        $pcgVersion = $objSys->pcg_version;
    }
}

if ($action == 'update') {
    $allowedRootsInput = GETPOST('VATVENTILATION_ALLOWED_ROOTS', 'alphanohtml');
    $cleanRoots = implode(',', array_filter(array_map('trim', explode(',', $allowedRootsInput))));
    dolibarr_set_const($db, 'VATVENTILATION_ALLOWED_ROOTS', $cleanRoots, 'chaine', 0, '', $conf->entity);

    $indices = GETPOST('vat_indice', 'array');
    if (is_array($indices)) {
        foreach ($indices as $tvaId => $val) {
            $tvaId = (int) $tvaId;
            $cleanVal = preg_replace('/[^0-9A-Za-z]/', '', trim($val));
            $sqlUpd = "UPDATE " . MAIN_DB_PREFIX . "c_tva";
            $sqlUpd .= " SET vat_indice = " . ($cleanVal !== '' ? "'" . $db->escape($cleanVal) . "'" : "NULL");
            $sqlUpd .= " WHERE rowid = " . $tvaId;
            $db->query($sqlUpd);
        }
    }

    $displayedSubAccounts = GETPOST('displayed_subaccounts', 'array');
    $checkedSubAccounts   = GETPOST('checked_subaccounts', 'array');
    $subaccountParents    = GETPOST('subaccount_parent', 'array');
    $subaccountRates      = GETPOST('subaccount_rate', 'array');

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

    if (is_array($checkedSet)) {
        foreach ($checkedSet as $subClean) {
            if ($subClean !== '' && isset($subaccountParents[$subClean])) {
                $parentCode = trim($subaccountParents[$subClean]);
                $rateVal    = isset($subaccountRates[$subClean]) ? $subaccountRates[$subClean] : 0;
                VATventilationHelper::getOrCreateIndexedAccount($db, $user, $parentCode, $subClean, $rateVal);
            }
        }
    }

    setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
}

$allowedRootsVal = getDolGlobalString('VATVENTILATION_ALLOWED_ROOTS', '704');
$rootsArray = array_filter(array_map('trim', explode(',', $allowedRootsVal)));

$excludedVal = getDolGlobalString('VATVENTILATION_EXCLUDED_ACCOUNTS', '');
$excludedArray = array_filter(array_map('trim', explode(',', $excludedVal)));

$activeVatRates = array();
$sqlTvaList = "SELECT rowid, code, taux, note, vat_indice FROM " . MAIN_DB_PREFIX . "c_tva";
$sqlTvaList .= " WHERE fk_pays = " . ((int) $mysoc->country_id);
$sqlTvaList .= " AND active = 1 ORDER BY taux DESC, code ASC";
$resTvaList = $db->query($sqlTvaList);
if ($resTvaList) {
    while ($objTva = $db->fetch_object($resTvaList)) {
        $activeVatRates[] = $objTva;
    }
}

$indexedVatRates = array();
foreach ($activeVatRates as $tvaObj) {
    $ind = trim((string) $tvaObj->vat_indice);
    if ($ind !== '') {
        $rateKey = (string) ((float) $tvaObj->taux);
        if (!isset($indexedVatRates[$rateKey])) {
            $indexedVatRates[$rateKey] = array(
                'indice' => $ind,
                'taux'   => $tvaObj->taux
            );
        }
    }
}

$existingChartAccounts = array();
$matchingAccounts = array();

if (!empty($rootsArray) && $pcgVersion !== '') {
    $likeClauses = array();
    foreach ($rootsArray as $r) {
        $likeClauses[] = "account_number LIKE '" . $db->escape($r) . "%'";
    }

    // 1. Charger les libellés et statuts du plan comptable (sans alimenter $matchingAccounts)
    $sqlChart = "SELECT rowid, account_number, label, active FROM " . MAIN_DB_PREFIX . "accounting_account";
    $sqlChart .= " WHERE fk_pcg_version = '" . $db->escape($pcgVersion) . "'";
    $sqlChart .= " AND entity = " . ((int) $conf->entity);
    $sqlChart .= " AND (" . implode(' OR ', $likeClauses) . ")";
    $resChart = $db->query($sqlChart);
    if ($resChart) {
        while ($objC = $db->fetch_object($resChart)) {
            $numC = trim($objC->account_number);
            $existingChartAccounts[$numC] = array(
                'label'  => $objC->label,
                'active' => (int) $objC->active
            );
        }
    }

    // 2. Récupérer UNIQUEMENT les comptes de vente attachés à des produits/services
    $prodLikeClauses = array();
    foreach ($rootsArray as $r) {
        $prodLikeClauses[] = "accountancy_code_sell LIKE '" . $db->escape($r) . "%'";
    }

    $sqlProd = "SELECT DISTINCT accountancy_code_sell FROM " . MAIN_DB_PREFIX . "product";
    $sqlProd .= " WHERE entity IN (" . getEntity('product') . ")";
    $sqlProd .= " AND (" . implode(' OR ', $prodLikeClauses) . ")";
    $resProd = $db->query($sqlProd);
    if ($resProd) {
        while ($objP = $db->fetch_object($resProd)) {
            $code = trim($objP->accountancy_code_sell);
            if ($code !== '' && !in_array($code, $matchingAccounts)) {
                $matchingAccounts[] = $code;
            }
        }
    }
    sort($matchingAccounts, SORT_STRING);
}

llxHeader('', 'Configuration VATventilation');

$linkback = '<a href="' . DOL_URL_ROOT . '/custom/vatventilation/admin/check.php" class="button">Vérifier les écritures</a> ';
$linkback .= '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">' . $langs->trans("BackToModuleList") . '</a>';
print load_fiche_titre('Configuration de la ventilation TVA indicée (8 chiffres)', $linkback, 'title_setup');

print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="update">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Paramètre</td>';
print '<td>Valeur</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td class="titlefield"><strong>Racines comptables autorisées</strong><br><span class="opacitymedium">Préfixes des comptes de vente concernés (séparés par une virgule, ex : 704 ou 704,706)</span></td>';
print '<td><input type="text" name="VATVENTILATION_ALLOWED_ROOTS" value="' . dol_escape_htmltag($allowedRootsVal) . '" class="minwidth300"></td>';
print '</tr>';
print '</table>';

print '<br>';

print load_fiche_titre('Indices par taux de TVA actif (' . dol_escape_htmltag($mysoc->country_code) . ')', '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>ID</td>';
print '<td>Code TVA</td>';
print '<td>Taux (%)</td>';
print '<td>Libellé dictionnaire</td>';
print '<td>Numéro d\'indice (8e chiffre)</td>';
print '</tr>';

foreach ($activeVatRates as $objTva) {
    print '<tr class="oddeven">';
    print '<td>' . $objTva->rowid . '</td>';
    print '<td>' . dol_escape_htmltag($objTva->code) . '</td>';
    print '<td>' . price2num($objTva->taux) . ' %</td>';
    print '<td>' . dol_escape_htmltag($objTva->note) . '</td>';
    print '<td><input type="text" maxlength="4" size="6" name="vat_indice[' . $objTva->rowid . ']" value="' . dol_escape_htmltag($objTva->vat_indice) . '" placeholder="Laisser vide si inutilisé"></td>';
    print '</tr>';
}
print '</table>';

print '<br>';

print load_fiche_titre('Aperçu et sélection des comptes et sous-comptes indicés (' . dol_escape_htmltag($pcgVersion) . ')', '', '');
print '<div class="info">Cochez les sous-comptes sur 8 chiffres à activer. Les sous-comptes cochés qui n\'existent pas encore seront <strong>créés automatiquement</strong> lors de l\'enregistrement ; les sous-comptes décochés seront <strong>ignorés</strong> lors de la ventilation.</div>';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td style="width: 75px;"><label><input type="checkbox" id="chk-all-accounts" checked> Inclure</label></td>';
print '<td>Compte / Sous-compte</td>';
print '<td>Libellé dans le plan comptable</td>';
print '<td>Statut</td>';
print '</tr>';

if (!empty($matchingAccounts)) {
    foreach ($matchingAccounts as $code) {
        $parentExists = isset($existingChartAccounts[$code]);
        $parentLabel  = $parentExists ? $existingChartAccounts[$code]['label'] : '<span class="error">Compte père absent du plan comptable !</span>';

        print '<tr class="liste_titre_create" style="background-color: #f4f4f4;">';
        print '<td><input type="checkbox" class="chk-parent" data-parent="' . dol_escape_htmltag($code) . '" checked></td>';
        print '<td><strong>' . dol_escape_htmltag($code) . '</strong></td>';
        print '<td><strong>' . ($parentExists ? dol_escape_htmltag($parentLabel) : $parentLabel) . '</strong></td>';
        print '<td>' . ($parentExists ? '<span class="badge badge-status4">Compte père</span>' : '<span class="badge badge-status8">Manquant</span>') . '</td>';
        print '</tr>';

        if (!empty($indexedVatRates)) {
            foreach ($indexedVatRates as $rateKey => $vatInfo) {
                $targetNumber = VATventilationHelper::buildTargetAccountNumber($code, $vatInfo['indice']);
                $isChildExcluded = in_array($targetNumber, $excludedArray);
                $childCheckedAttr = $isChildExcluded ? '' : ' checked';

                $subExists = isset($existingChartAccounts[$targetNumber]);
                if ($subExists) {
                    $subLabel = dol_escape_htmltag($existingChartAccounts[$targetNumber]['label']);
                    $subStatus = !empty($existingChartAccounts[$targetNumber]['active'])
                        ? '<span class="badge badge-status4">Existant (Actif)</span>'
                        : '<span class="badge badge-status8">Existant (Désactivé)</span>';
                } else {
                    $previewLabel = ($parentExists ? trim($existingChartAccounts[$code]['label']) : $code) . ' - ' . price2num($vatInfo['taux']) . '%';
                    $subLabel = '<span class="opacitymedium">' . dol_escape_htmltag($previewLabel) . '</span>';
                    $subStatus = $parentExists
                        ? '<span class="badge badge-status1">À créer lors de l\'enregistrement</span>'
                        : '<span class="badge badge-status8">Création impossible (père manquant)</span>';
                }

                print '<tr class="oddeven">';
                print '<td style="padding-left: 25px;">';
                print '<input type="hidden" name="displayed_subaccounts[]" value="' . dol_escape_htmltag($targetNumber) . '">';
                print '<input type="hidden" name="subaccount_parent[' . dol_escape_htmltag($targetNumber) . ']" value="' . dol_escape_htmltag($code) . '">';
                print '<input type="hidden" name="subaccount_rate[' . dol_escape_htmltag($targetNumber) . ']" value="' . dol_escape_htmltag($vatInfo['taux']) . '">';
                print '<input type="checkbox" class="chk-child" data-child-of="' . dol_escape_htmltag($code) . '" name="checked_subaccounts[]" value="' . dol_escape_htmltag($targetNumber) . '"' . $childCheckedAttr . '>';
                print '</td>';
                print '<td style="padding-left: 25px;"><span class="opacitymedium">↳</span> ' . dol_escape_htmltag($targetNumber) . '</td>';
                print '<td>' . $subLabel . '</td>';
                print '<td>' . $subStatus . '</td>';
                print '</tr>';
            }
        }
    }
} else {
    print '<tr class="oddeven"><td colspan="4" class="opacitymedium">Aucun compte ou produit correspondant trouvé pour les racines saisies.</td></tr>';
}

print '</table>';

print '<div class="center" style="margin-top: 15px;">';
print '<input type="submit" class="button button-save" value="' . $langs->trans("Save") . '">';
print '</div>';

print '</form>';

print '<script src="' . DOL_URL_ROOT . '/custom/vatventilation/js/setup.js"></script>';

llxFooter();
$db->close();
