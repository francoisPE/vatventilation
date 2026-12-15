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

require_once __DIR__ . '/../class/vatventilation.class.php';

if (!$user->hasRight('accounting', 'read') && !$user->admin) {
    accessforbidden();
}

$pcgVersion = '';
$chartId = getDolGlobalInt('CHARTOFACCOUNTS');
if ($chartId > 0) {
    $sqlSys = "SELECT pcg_version FROM " . MAIN_DB_PREFIX . "accounting_system WHERE rowid = " . $chartId;
    $resSys = $db->query($sqlSys);
    if ($resSys && ($objSys = $db->fetch_object($resSys))) {
        $pcgVersion = $objSys->pcg_version;
    }
}

$allowedRootsVal = getDolGlobalString('VATVENTILATION_ALLOWED_ROOTS', '704');
$rootsArray = array_filter(array_map('trim', explode(',', $allowedRootsVal)));

$excludedVal = getDolGlobalString('VATVENTILATION_EXCLUDED_ACCOUNTS', '');
$excludedArray = array_filter(array_map('trim', explode(',', $excludedVal)));

// Taux de TVA actifs ayant un indice renseigné (sans lignes vides)
$indexedVatList = array();
$indexedVatRates = array();

$sqlTva = "SELECT rowid, code, taux, note, vat_indice FROM " . MAIN_DB_PREFIX . "c_tva";
$sqlTva .= " WHERE fk_pays = " . ((int) $mysoc->country_id);
$sqlTva .= " AND active = 1 AND vat_indice IS NOT NULL AND vat_indice <> ''";
$sqlTva .= " ORDER BY taux DESC, code ASC";

$resTva = $db->query($sqlTva);
if ($resTva) {
    while ($objTva = $db->fetch_object($resTva)) {
        $indexedVatList[] = $objTva;
        $rateKey = (string) ((float) $objTva->taux);
        if (!isset($indexedVatRates[$rateKey])) {
            $indexedVatRates[$rateKey] = array(
                'indice' => trim($objTva->vat_indice),
                'taux'   => $objTva->taux
            );
        }
    }
}

// Charger le plan comptable et les comptes attachés aux produits
$existingChartAccounts = array();
$matchingAccounts = array();

if (!empty($rootsArray) && $pcgVersion !== '') {
    $likeClauses = array();
    foreach ($rootsArray as $r) {
        $likeClauses[] = "account_number LIKE '" . $db->escape($r) . "%'";
    }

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

/*
 * Affichage
 */
llxHeader('', 'Définition TVA / Sous-comptes');

$linkback = '<a href="' . DOL_URL_ROOT . '/custom/vatventilation/tabs/balance.php" class="button">Balance Grand Livre / TVA</a> ';
$linkback .= '<a href="' . DOL_URL_ROOT . '/custom/vatventilation/tabs/anomalies.php" class="button">Contrôle des anomalies GL</a> ';
if ($user->admin) {
    $linkback .= '<a href="' . DOL_URL_ROOT . '/custom/vatventilation/admin/setup.php" class="button">Configurer le module</a>';
}
print load_fiche_titre('Définition TVA / Sous-comptes (' . dol_escape_htmltag($pcgVersion) . ')', $linkback, 'title_accountancy');

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Paramètre</td>';
print '<td>Valeur</td>';
print '</tr>';
print '<tr class="oddeven">';
print '<td class="titlefield"><strong>Racines comptables configurées</strong></td>';
print '<td><span class="badge badge-status4">' . dol_escape_htmltag($allowedRootsVal) . '</span></td>';
print '</tr>';
print '</table>';

print '<br>';

print load_fiche_titre('Indices par taux de TVA configurés (' . dol_escape_htmltag($mysoc->country_code) . ')', '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Code TVA</td>';
print '<td>Taux (%)</td>';
print '<td>Libellé dictionnaire</td>';
print '<td>Numéro d\'indice (8e chiffre)</td>';
print '</tr>';

if (!empty($indexedVatList)) {
    foreach ($indexedVatList as $objTva) {
        print '<tr class="oddeven">';
        print '<td>' . dol_escape_htmltag($objTva->code) . '</td>';
        print '<td>' . price2num($objTva->taux) . ' %</td>';
        print '<td>' . dol_escape_htmltag($objTva->note) . '</td>';
        print '<td><strong>' . dol_escape_htmltag($objTva->vat_indice) . '</strong></td>';
        print '</tr>';
    }
} else {
    print '<tr class="oddeven"><td colspan="4" class="opacitymedium">Aucun indice TVA configuré.</td></tr>';
}
print '</table>';

print '<br>';

print load_fiche_titre('Sous-comptes indicés existants dans le plan comptable (' . dol_escape_htmltag($pcgVersion) . ')', '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Compte / Sous-compte</td>';
print '<td>Libellé dans le plan comptable</td>';
print '<td>Statut</td>';
print '</tr>';

$hasDisplayedRows = false;

if (!empty($matchingAccounts) && !empty($indexedVatRates)) {
    foreach ($matchingAccounts as $code) {
        $existingChildren = array();
        foreach ($indexedVatRates as $rateKey => $vatInfo) {
            $targetNumber = VATventilationHelper::buildTargetAccountNumber($code, $vatInfo['indice']);
            if (isset($existingChartAccounts[$targetNumber])) {
                $existingChildren[] = array(
                    'number' => $targetNumber,
                    'info'   => $existingChartAccounts[$targetNumber]
                );
            }
        }

        if (empty($existingChildren)) {
            continue;
        }

        $hasDisplayedRows = true;
        $parentExists = isset($existingChartAccounts[$code]);
        $parentLabel  = $parentExists ? $existingChartAccounts[$code]['label'] : 'Compte père absent du plan comptable';

        print '<tr class="liste_titre_create" style="background-color: #f4f4f4;">';
        print '<td><strong>' . dol_escape_htmltag($code) . '</strong></td>';
        print '<td><strong>' . dol_escape_htmltag($parentLabel) . '</strong></td>';
        print '<td>' . ($parentExists ? '<span class="badge badge-status4">Compte père</span>' : '<span class="badge badge-status8">Manquant</span>') . '</td>';
        print '</tr>';

        foreach ($existingChildren as $child) {
            $targetNumber = $child['number'];
            $subInfo = $child['info'];
            $isExcluded = in_array($targetNumber, $excludedArray);

            if ($isExcluded) {
                $subStatus = '<span class="badge badge-status0">Existant (Exclu)</span>';
            } elseif (!empty($subInfo['active'])) {
                $subStatus = '<span class="badge badge-status4">Existant (Actif)</span>';
            } else {
                $subStatus = '<span class="badge badge-status8">Existant (Désactivé)</span>';
            }

            print '<tr class="oddeven">';
            print '<td style="padding-left: 25px;"><span class="opacitymedium">↳</span> ' . dol_escape_htmltag($targetNumber) . '</td>';
            print '<td>' . dol_escape_htmltag($subInfo['label']) . '</td>';
            print '<td>' . $subStatus . '</td>';
            print '</tr>';
        }
    }
}

if (!$hasDisplayedRows) {
    print '<tr class="oddeven"><td colspan="3" class="opacitymedium">Aucun sous-compte indicé existant trouvé dans le plan comptable pour les produits configurés.</td></tr>';
}

print '</table>';

llxFooter();
$db->close();
