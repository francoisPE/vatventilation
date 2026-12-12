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

require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
require_once __DIR__ . '/../class/vatventilation.class.php';

if (!$user->hasRight('accounting', 'read') && !$user->admin) {
    accessforbidden();
}

// 1. Charger les exercices comptables depuis llx_accounting_fiscalyear
$fiscalYears = array();
$defaultFiscalYearId = 0;
$nowTs = dol_now();

$sqlFy = "SELECT rowid, label, date_start, date_end, statut";
$sqlFy .= " FROM " . MAIN_DB_PREFIX . "accounting_fiscalyear";
$sqlFy .= " WHERE entity = " . ((int) $conf->entity);
$sqlFy .= " ORDER BY date_start DESC";

$resFy = $db->query($sqlFy);
if ($resFy) {
    while ($objFy = $db->fetch_object($resFy)) {
        $dStart = $db->jdate($objFy->date_start);
        $dEnd   = $db->jdate($objFy->date_end);
        $fyId   = (int) $objFy->rowid;

        $fiscalYears[$fyId] = array(
            'id'         => $fyId,
            'label'      => $objFy->label,
            'date_start' => $dStart,
            'date_end'   => $dEnd,
            'statut'     => (int) $objFy->statut
        );

        // Sélectionner par défaut l'exercice contenant la date du jour (ou le premier exercice ouvert)
        if ($defaultFiscalYearId === 0 && $dStart <= $nowTs && $nowTs <= $dEnd) {
            $defaultFiscalYearId = $fyId;
        }
    }
    if ($defaultFiscalYearId === 0 && !empty($fiscalYears)) {
        $firstFy = reset($fiscalYears);
        $defaultFiscalYearId = $firstFy['id'];
    }
}

// ID de l'exercice choisi (0 = tous les exercices)
$searchFiscalYear = GETPOSTISSET('search_fiscalyear') ? GETPOSTINT('search_fiscalyear') : $defaultFiscalYearId;
$selectedFy = ($searchFiscalYear > 0 && isset($fiscalYears[$searchFiscalYear])) ? $fiscalYears[$searchFiscalYear] : null;

$rootsConf = trim(getDolGlobalString('VATVENTILATION_ALLOWED_ROOTS', '704'));
$allowedRoots = ($rootsConf !== '') ? array_map('trim', explode(',', $rootsConf)) : array();

$excludedConf = trim(getDolGlobalString('VATVENTILATION_EXCLUDED_ACCOUNTS', ''));
$excludedAccounts = ($excludedConf !== '') ? array_map('trim', explode(',', $excludedConf)) : array();

// 2. Charger les indices actifs depuis llx_c_tva
$vatMap = array();
$sqlTva = "SELECT taux, vat_indice FROM " . MAIN_DB_PREFIX . "c_tva";
$sqlTva .= " WHERE fk_pays = " . ((int) $mysoc->country_id);
$sqlTva .= " AND active = 1 AND vat_indice IS NOT NULL AND vat_indice <> ''";

$resTva = $db->query($sqlTva);
if ($resTva) {
    while ($objTva = $db->fetch_object($resTva)) {
        $rateKey = (string) ((float) $objTva->taux);
        $vatMap[$rateKey] = trim($objTva->vat_indice);
    }
}

$anomalies = array();

if (!empty($allowedRoots) && !empty($vatMap)) {
    $likeClauses = array();
    foreach ($allowedRoots as $root) {
        if ($root !== '') {
            $likeClauses[] = "bk.numero_compte LIKE '" . $db->escape($root) . "%'";
        }
    }

    if (!empty($likeClauses)) {
        // 3. Récupérer les écritures non nulles du grand livre sur l'exercice comptable sélectionné
        $sqlBk = "SELECT bk.rowid as bk_id, bk.doc_date, bk.doc_ref, bk.fk_doc, bk.numero_compte, bk.label_compte, bk.montant, bk.sens";
        $sqlBk .= " FROM " . MAIN_DB_PREFIX . "accounting_bookkeeping as bk";
        $sqlBk .= " WHERE bk.entity = " . ((int) $conf->entity);
        $sqlBk .= " AND bk.doc_type = 'customer_invoice'";
        $sqlBk .= " AND ROUND(bk.montant, 2) <> 0";
        if ($selectedFy !== null) {
            $sqlBk .= " AND bk.doc_date >= '" . $db->idate($selectedFy['date_start']) . "'";
            $sqlBk .= " AND bk.doc_date <= '" . $db->idate($selectedFy['date_end']) . "'";
        }
        $sqlBk .= " AND (" . implode(' OR ', $likeClauses) . ")";
        $sqlBk .= " ORDER BY bk.doc_date DESC, bk.doc_ref DESC";

        $resBk = $db->query($sqlBk);
        $bkEntries = array();
        $invoiceIds = array();

        if ($resBk) {
            while ($obj = $db->fetch_object($resBk)) {
                $bkEntries[] = $obj;
                $invoiceIds[(int) $obj->fk_doc] = (int) $obj->fk_doc;
            }
        }

        // 4. Charger les lignes de factures (compatible factures de situation)
        $invoiceLinesByRoot = array();
        $invoiceValidAccounts = array();

        if (!empty($invoiceIds)) {
            $sqlLines = "SELECT fd.rowid as line_id, fd.fk_facture, fd.tva_tx, fd.qty, fd.subprice, fd.situation_percent,";
            $sqlLines .= " p.ref as prod_ref, p.accountancy_code_sell as prod_account,";
            $sqlLines .= " aa.account_number as ventil_account";
            $sqlLines .= " FROM " . MAIN_DB_PREFIX . "facturedet as fd";
            $sqlLines .= " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON fd.fk_product = p.rowid";
            $sqlLines .= " LEFT JOIN " . MAIN_DB_PREFIX . "accounting_account as aa ON fd.fk_code_ventilation = aa.rowid";
            $sqlLines .= " WHERE fd.fk_facture IN (" . implode(',', $invoiceIds) . ")";
            $sqlLines .= " AND fd.product_type IN (0, 1)";

            $resLines = $db->query($sqlLines);
            if ($resLines) {
                while ($line = $db->fetch_object($resLines)) {
                    if ((float) $line->qty == 0 || (float) $line->subprice == 0) {
                        continue;
                    }
                    if ($line->situation_percent !== null && (float) $line->situation_percent == 0) {
                        continue;
                    }

                    $facId = (int) $line->fk_facture;
                    $rateKey = (string) ((float) $line->tva_tx);

                    $baseAccount = !empty($line->prod_account) ? trim($line->prod_account) : trim((string) $line->ventil_account);
                    if (!VATventilationHelper::isAccountAllowed($baseAccount, $allowedRoots)) {
                        continue;
                    }

                    $cleanRoot = $baseAccount;
                    if (strlen($baseAccount) >= 8) {
                        $cleanRoot = rtrim(substr($baseAccount, 0, 7), '0');
                    }

                    $indexedAccount = $baseAccount;
                    $isExcluded = false;

                    if (isset($vatMap[$rateKey])) {
                        $indice = $vatMap[$rateKey];
                        $indexedAccount = VATventilationHelper::buildTargetAccountNumber($cleanRoot, $indice);
                        $isExcluded = in_array($indexedAccount, $excludedAccounts);
                    }

                    if (!isset($invoiceValidAccounts[$facId])) {
                        $invoiceValidAccounts[$facId] = array();
                    }
                    if (!$isExcluded) {
                        $invoiceValidAccounts[$facId][$indexedAccount] = true;
                    } else {
                        $invoiceValidAccounts[$facId][$cleanRoot] = true;
                    }

                    if (!isset($invoiceLinesByRoot[$facId])) {
                        $invoiceLinesByRoot[$facId] = array();
                    }
                    if (!isset($invoiceLinesByRoot[$facId][$cleanRoot])) {
                        $invoiceLinesByRoot[$facId][$cleanRoot] = array();
                    }

                    if (!isset($invoiceLinesByRoot[$facId][$cleanRoot][$indexedAccount])) {
                        $invoiceLinesByRoot[$facId][$cleanRoot][$indexedAccount] = array(
                            'expectedAccount' => $indexedAccount,
                            'isExcluded'      => $isExcluded,
                            'tva_rates'       => array(),
                            'products'        => array()
                        );
                    }

                    $invoiceLinesByRoot[$facId][$cleanRoot][$indexedAccount]['tva_rates'][$rateKey] = price2num($line->tva_tx) . '%';
                    if (!empty($line->prod_ref) && !in_array($line->prod_ref, $invoiceLinesByRoot[$facId][$cleanRoot][$indexedAccount]['products'])) {
                        $invoiceLinesByRoot[$facId][$cleanRoot][$indexedAccount]['products'][] = $line->prod_ref;
                    }
                }
            }
        }

        // 5. Comparer chaque écriture du grand livre avec les comptes attendus de sa facture
        foreach ($bkEntries as $bk) {
            $facId = (int) $bk->fk_doc;
            $bkAccount = trim($bk->numero_compte);

            if (isset($invoiceValidAccounts[$facId][$bkAccount])) {
                continue;
            }

            $bkRoot = (strlen($bkAccount) >= 8) ? rtrim(substr($bkAccount, 0, 7), '0') : $bkAccount;

            if (!empty($invoiceLinesByRoot[$facId][$bkRoot])) {
                foreach ($invoiceLinesByRoot[$facId][$bkRoot] as $expData) {
                    if ($expData['expectedAccount'] !== $bkAccount) {
                        $anomalies[] = array(
                            'doc_date'        => $db->jdate($bk->doc_date),
                            'doc_ref'         => $bk->doc_ref,
                            'fk_doc'          => $facId,
                            'bk_account'      => $bkAccount,
                            'bk_label'        => $bk->label_compte,
                            'montant'         => $bk->montant,
                            'sens'            => $bk->sens,
                            'tva_display'     => implode(', ', $expData['tva_rates']),
                            'prod_display'    => implode(', ', $expData['products']),
                            'expectedAccount' => $expData['expectedAccount'],
                            'isExcluded'      => $expData['isExcluded']
                        );
                    }
                }
            }
        }
    }
}

/*
 * Affichage
 */
llxHeader('', 'Vérification ventilation TVA');

print load_fiche_titre('Vérification des écritures comptables / Indices TVA', '', 'title_accountancy');

// Barre de sélection de l'exercice comptable (llx_accounting_fiscalyear)
print '<form method="GET" action="' . $_SERVER['PHP_SELF'] . '" style="margin-bottom: 15px;">';
print '<div class="fichecenter">';
print '<table class="noborder centpercent">';
print '<tr class="oddeven">';
print '<td style="width: 180px;"><strong>Exercice comptable :</strong></td>';
print '<td>';
print '<select name="search_fiscalyear" class="flat" onchange="this.form.submit();">';
print '<option value="0"' . ($searchFiscalYear === 0 ? ' selected="selected"' : '') . '>Tous les exercices comptables</option>';
foreach ($fiscalYears as $fyId => $fy) {
    $selected = ($searchFiscalYear === $fyId) ? ' selected="selected"' : '';
    $periodText = dol_print_date($fy['date_start'], 'day') . ' - ' . dol_print_date($fy['date_end'], 'day');
    $statusText = !empty($fy['statut']) ? ' [Clôturé]' : ' [Ouvert]';
    print '<option value="' . $fyId . '"' . $selected . '>' . dol_escape_htmltag($fy['label']) . ' (' . $periodText . ')' . $statusText . '</option>';
}
print '</select> ';
print '<input type="submit" class="button small" value="' . $langs->trans("Filter") . '">';
print '</td>';
print '</tr>';
print '</table>';
print '</div>';
print '</form>';

print '<div class="info">';
if ($selectedFy !== null) {
    print 'Contrôle sur l\'exercice comptable <strong>' . dol_escape_htmltag($selectedFy['label']) . '</strong> (du ' . dol_print_date($selectedFy['date_start'], 'day') . ' au ' . dol_print_date($selectedFy['date_end'], 'day') . '). ';
}
print 'Cette page liste les écritures du grand livre (factures clients) dont le <strong>sous-compte comptable</strong> ne correspond pas au compte indicé attendu pour la TVA de la ligne de facture.';
print '</div>';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Date</td>';
print '<td>Facture</td>';
print '<td>Produit(s)</td>';
print '<td class="center">TVA</td>';
print '<td>Compte enregistré (Grand Livre)</td>';
print '<td>Compte attendu</td>';
print '<td class="right">Montant écriture</td>';
print '</tr>';

if (!empty($anomalies)) {
    $facturestatic = new Facture($db);

    foreach ($anomalies as $item) {
        $facturestatic->id = $item['fk_doc'];
        $facturestatic->ref = $item['doc_ref'];

        print '<tr class="oddeven">';
        print '<td>' . dol_print_date($item['doc_date'], 'day') . '</td>';
        print '<td>' . $facturestatic->getNomUrl(1) . '</td>';
        print '<td>' . ($item['prod_display'] !== '' ? dol_escape_htmltag($item['prod_display']) : '<span class="opacitymedium">Ligne libre</span>') . '</td>';
        print '<td class="center"><strong>' . dol_escape_htmltag($item['tva_display']) . '</strong></td>';
        print '<td><span class="badge badge-status8">' . dol_escape_htmltag($item['bk_account']) . '</span> <span class="opacitymedium">' . dol_escape_htmltag($item['bk_label']) . '</span></td>';

        print '<td>';
        if (!empty($item['isExcluded'])) {
            print '<span class="badge badge-status0">→ ' . dol_escape_htmltag($item['expectedAccount']) . ' (exclu)</span>';
        } else {
            print '<span class="badge badge-status4">→ ' . dol_escape_htmltag($item['expectedAccount']) . '</span>';
        }
        print '</td>';

        print '<td class="right">' . price(round((float) $item['montant'], 2), 0, '', 1, 2, 2) . ' (' . dol_escape_htmltag($item['sens']) . ')</td>';
        print '</tr>';
    }
} else {
    $msgEmpty = 'Aucune anomalie détectée';
    if ($selectedFy !== null) {
        $msgEmpty .= ' sur l\'exercice ' . dol_escape_htmltag($selectedFy['label']);
    }
    $msgEmpty .= ' : toutes les écritures correspondent aux indices TVA configurés.';
    print '<tr class="oddeven"><td colspan="7" class="center opacitymedium">' . $msgEmpty . '</td></tr>';
}

print '</table>';

llxFooter();
$db->close();
