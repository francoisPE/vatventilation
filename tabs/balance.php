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

// 1. Exercices comptables (llx_accounting_fiscalyear)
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

        if ($defaultFiscalYearId === 0 && $dStart <= $nowTs && $nowTs <= $dEnd) {
            $defaultFiscalYearId = $fyId;
        }
    }
    if ($defaultFiscalYearId === 0 && !empty($fiscalYears)) {
        $firstFy = reset($fiscalYears);
        $defaultFiscalYearId = $firstFy['id'];
    }
}

$searchFiscalYear = GETPOSTISSET('search_fiscalyear') ? GETPOSTINT('search_fiscalyear') : $defaultFiscalYearId;
$selectedFy = ($searchFiscalYear > 0 && isset($fiscalYears[$searchFiscalYear])) ? $fiscalYears[$searchFiscalYear] : null;

$searchDateStart = 0;
if (GETPOSTINT('search_date_startyear') > 0 && GETPOSTINT('search_date_startmonth') > 0 && GETPOSTINT('search_date_startday') > 0) {
    $searchDateStart = dol_mktime(0, 0, 0, GETPOSTINT('search_date_startmonth'), GETPOSTINT('search_date_startday'), GETPOSTINT('search_date_startyear'));
}

$searchDateEnd = 0;
if (GETPOSTINT('search_date_endyear') > 0 && GETPOSTINT('search_date_endmonth') > 0 && GETPOSTINT('search_date_endday') > 0) {
    $searchDateEnd = dol_mktime(23, 59, 59, GETPOSTINT('search_date_endmonth'), GETPOSTINT('search_date_endday'), GETPOSTINT('search_date_endyear'));
}

// L'intervalle de dates personnalisé prend la priorité sur l'exercice comptable
$effectiveDateStart = ($searchDateStart > 0) ? $searchDateStart : ($selectedFy !== null ? $selectedFy['date_start'] : 0);
$effectiveDateEnd   = ($searchDateEnd > 0) ? $searchDateEnd : ($selectedFy !== null ? $selectedFy['date_end'] : 0);

// 2. Colonnes : taux de TVA actifs avec indice configuré (ex: 20%, 10%, 5.5%, 0%)
$vatColumns = array();
$indiceToColKey = array();

$sqlTva = "SELECT taux, vat_indice FROM " . MAIN_DB_PREFIX . "c_tva";
$sqlTva .= " WHERE fk_pays = " . ((int) $mysoc->country_id);
$sqlTva .= " AND active = 1 AND vat_indice IS NOT NULL AND vat_indice <> ''";
$sqlTva .= " ORDER BY taux DESC";

$resTva = $db->query($sqlTva);
if ($resTva) {
    while ($objTva = $db->fetch_object($resTva)) {
        $ind = trim((string) $objTva->vat_indice);
        $colKey = 'IND_' . $ind;
        $rateFormatted = price2num((float) $objTva->taux) . ' %';

        if (!isset($vatColumns[$colKey])) {
            $vatColumns[$colKey] = array(
                'indice' => $ind,
                'rates'  => array()
            );
        }
        if (!in_array($rateFormatted, $vatColumns[$colKey]['rates'])) {
            $vatColumns[$colKey]['rates'][] = $rateFormatted;
        }
        $indiceToColKey[$ind] = $colKey;
    }
}

foreach ($vatColumns as $colKey => $colInfo) {
    $vatColumns[$colKey]['header'] = 'TVA ' . implode(' / ', $colInfo['rates']) . '<' . 'br><' . 'span class="opacitymedium">(Indice ' . $colInfo['indice'] . ')</span>';
}

// 3. Lignes : tous les comptes de classe 7 actifs (701, 702, 703, 704, 705, 741, etc.) dans le plan comptable
$activeRoots3 = array();
$activeSubRoots = array();

if ($pcgVersion !== '') {
    $sqlChart = "SELECT account_number, label FROM " . MAIN_DB_PREFIX . "accounting_account";
    $sqlChart .= " WHERE fk_pcg_version = '" . $db->escape($pcgVersion) . "'";
    $sqlChart .= " AND entity = " . ((int) $conf->entity);
    $sqlChart .= " AND active = 1";
    $sqlChart .= " AND account_number LIKE '7%'";
    $sqlChart .= " ORDER BY account_number ASC";

    $resChart = $db->query($sqlChart);
    if ($resChart) {
        while ($objC = $db->fetch_object($resChart)) {
            $numC = trim($objC->account_number);
            $lenC = strlen($numC);

            if ($lenC === 3) {
                $activeRoots3[$numC] = $objC->label;
            } elseif ($lenC > 3 && $lenC < 8) {
                $r3 = substr($numC, 0, 3);
                if (!isset($activeSubRoots[$r3])) {
                    $activeSubRoots[$r3] = array();
                }
                $activeSubRoots[$r3][$numC] = $objC->label;
            }
        }
    }
}

foreach ($activeSubRoots as $r3 => $subs) {
    if (!isset($activeRoots3[$r3])) {
        $activeRoots3[$r3] = 'Compte ' . $r3;
    }
}
ksort($activeRoots3, SORT_STRING);

// 4. Charger les soldes HT du Grand Livre (classe 7) sur la période sélectionnée
$matrixRoot3 = array();
$matrixSub   = array();
$hasNonIndexed = false;

$sqlBk = "SELECT numero_compte, MAX(label_compte) as label_compte, SUM(credit - debit) as solde";
$sqlBk .= " FROM " . MAIN_DB_PREFIX . "accounting_bookkeeping";
$sqlBk .= " WHERE entity = " . ((int) $conf->entity);
$sqlBk .= " AND doc_type = 'customer_invoice'";
$sqlBk .= " AND numero_compte LIKE '7%'";
if ($effectiveDateStart > 0) {
    $sqlBk .= " AND doc_date >= '" . $db->idate($effectiveDateStart) . "'";
}
if ($effectiveDateEnd > 0) {
    $sqlBk .= " AND doc_date <" . "= '" . $db->idate($effectiveDateEnd) . "'";
}
$sqlBk .= " GROUP BY numero_compte";

$resBk = $db->query($sqlBk);
if ($resBk) {
    while ($objBk = $db->fetch_object($resBk)) {
        $accNum = trim($objBk->numero_compte);
        $solde  = (float) $objBk->solde;
        $r3     = substr($accNum, 0, 3);

        $colKey = 'NON_INDICE';
        $baseSub = $accNum;

        if (isset($accNum[7])) {
            foreach ($indiceToColKey as $ind => $targetColKey) {
                $indStr = (string) $ind;
                if (substr($accNum, -strlen($indStr)) === $indStr) {
                    $colKey = $targetColKey;
                    $baseSub = rtrim(substr($accNum, 0, 8 - strlen($indStr)), '0');
                    if (strlen($baseSub) < 3) {
                        $baseSub = str_pad($baseSub, 3, '0', STR_PAD_RIGHT);
                    }
                    break;
                }
            }
        }

        if ($colKey === 'NON_INDICE' && round($solde, 2) != 0) {
            $hasNonIndexed = true;
        }

        if (!isset($matrixRoot3[$r3])) {
            $matrixRoot3[$r3] = array();
        }
        if (!isset($matrixRoot3[$r3][$colKey])) {
            $matrixRoot3[$r3][$colKey] = 0.0;
        }
        $matrixRoot3[$r3][$colKey] += $solde;

        if (strlen($baseSub) > 3) {
            if (!isset($activeSubRoots[$r3][$baseSub])) {
                if (!isset($activeSubRoots[$r3])) {
                    $activeSubRoots[$r3] = array();
                }
                $activeSubRoots[$r3][$baseSub] = $objBk->label_compte;
            }
            if (!isset($matrixSub[$r3][$baseSub])) {
                $matrixSub[$r3][$baseSub] = array();
            }
            if (!isset($matrixSub[$r3][$baseSub][$colKey])) {
                $matrixSub[$r3][$baseSub][$colKey] = 0.0;
            }
            $matrixSub[$r3][$baseSub][$colKey] += $solde;
        }
    }
}

if ($hasNonIndexed) {
    $vatColumns['NON_INDICE'] = array(
        'indice' => '',
        'rates'  => array(),
        'header' => 'Non indicé<' . 'br><' . 'span class="opacitymedium">(Hors TVA)</span>'
    );
}

/*
 * Affichage
 */
llxHeader('', 'Balance Grand Livre / TVA');

$linkback = '<' . 'a href="' . DOL_URL_ROOT . '/custom/vatventilation/tabs/definition.php" class="button">Définition TVA / Sous-comptes<' . '/a> ';
$linkback .= '<' . 'a href="' . DOL_URL_ROOT . '/custom/vatventilation/tabs/anomalies.php" class="button">Contrôle des anomalies GL<' . '/a>';
print load_fiche_titre('Balance Grand Livre par comptes et taux de TVA (' . dol_escape_htmltag($pcgVersion) . ')', $linkback, 'title_accountancy');

$form = new Form($db);
$jsResetDates = "jQuery('#search_date_start, #search_date_startday, #search_date_startmonth, #search_date_startyear, #search_date_end, #search_date_endday, #search_date_endmonth, #search_date_endyear').val(''); this.form.submit();";

print '<' . 'form method="GET" action="' . $_SERVER['PHP_SELF'] . '" style="margin-bottom: 15px;">';
print '<' . 'table class="noborder centpercent">';

// Ligne 1 : Exercice comptable
print '<' . 'tr class="oddeven">';
print '<' . 'td class="titlefield"><' . 'strong>Exercice comptable :<' . '/strong><' . '/td>';
print '<' . 'td>';
print '<' . 'select name="search_fiscalyear" id="search_fiscalyear" class="flat" onchange="' . $jsResetDates . '">';
print '<' . 'option value="0"' . ($searchFiscalYear === 0 ? ' selected="selected"' : '') . '>Tous les exercices comptables<' . '/option>';
foreach ($fiscalYears as $fyId => $fy) {
    $selected = ($searchFiscalYear === $fyId && $searchDateStart == 0 && $searchDateEnd == 0) ? ' selected="selected"' : '';
    $periodText = dol_print_date($fy['date_start'], 'day') . ' - ' . dol_print_date($fy['date_end'], 'day');
    $statusText = !empty($fy['statut']) ? ' [Clôturé]' : ' [Ouvert]';
    print '<' . 'option value="' . $fyId . '"' . $selected . '>' . dol_escape_htmltag($fy['label']) . ' (' . $periodText . ')' . $statusText . '<' . '/option>';
}
print '<' . '/select>';
print '<' . '/td>';
print '<' . '/tr>';

// Ligne 2 : Intervalle de dates personnalisé
print '<' . 'tr class="oddeven">';
print '<' . 'td><' . 'strong>Intervalle de dates :<' . '/strong><' . '/td>';
print '<' . 'td>';
print 'Du ' . $form->selectDate($searchDateStart > 0 ? $searchDateStart : -1, 'search_date_start', 0, 0, 1, '', 1, 0);
print ' au ' . $form->selectDate($searchDateEnd > 0 ? $searchDateEnd : -1, 'search_date_end', 0, 0, 1, '', 1, 0);
print ' <' . 'input type="submit" class="button small" value="' . $langs->trans("Filter") . '">';
if ($searchDateStart > 0 || $searchDateEnd > 0) {
    print ' <' . 'a href="' . $_SERVER['PHP_SELF'] . '?search_fiscalyear=' . ((int) $defaultFiscalYearId) . '" class="button small">Réinitialiser<' . '/a>';
}
print '<' . '/td>';
print '<' . '/tr>';

print '<' . '/table>';
print '<' . '/form>';

print '<' . 'table class="noborder centpercent">';
print '<' . 'tr class="liste_titre">';
print '<' . 'td style="width: 140px;">Compte<' . '/td>';
print '<' . 'td>Libellé dans le plan comptable<' . '/td>';
foreach ($vatColumns as $colKey => $colInfo) {
    print '<' . 'td class="right">' . $colInfo['header'] . '<' . '/td>';
}
print '<' . 'td class="right"><' . 'strong>Total HT<' . '/strong><' . '/td>';
print '<' . '/tr>';

$colTotals = array();
foreach ($vatColumns as $colKey => $colInfo) {
    $colTotals[$colKey] = 0.0;
}
$grandTotal = 0.0;
$hasDisplayedRows = false;

if (!empty($activeRoots3)) {
    foreach ($activeRoots3 as $r3 => $r3Label) {
        $rowTotal3 = 0.0;
        $hasNonZeroCol3 = false;
        foreach ($vatColumns as $colKey => $colInfo) {
            $val = isset($matrixRoot3[$r3][$colKey]) ? (float) $matrixRoot3[$r3][$colKey] : 0.0;
            $rowTotal3 += $val;
            if (round($val, 2) != 0) {
                $hasNonZeroCol3 = true;
            }
        }

        if (round($rowTotal3, 2) == 0 && !$hasNonZeroCol3) {
            continue;
        }

        $hasDisplayedRows = true;

        print '<' . 'tr class="liste_titre_create" style="background-color: #eaeaea;">';
        print '<' . 'td><' . 'strong>' . dol_escape_htmltag($r3) . '<' . '/strong><' . '/td>';
        print '<' . 'td><' . 'strong>Total ' . dol_escape_htmltag($r3Label) . '<' . '/strong><' . '/td>';

        foreach ($vatColumns as $colKey => $colInfo) {
            $val = isset($matrixRoot3[$r3][$colKey]) ? (float) $matrixRoot3[$r3][$colKey] : 0.0;
            $colTotals[$colKey] += $val;
            print '<' . 'td class="right"><' . 'strong>' . (round($val, 2) != 0 ? price(round($val, 2), 0, '', 1, 2, 2) : '<' . 'span class="opacitymedium">-<' . '/span>') . '<' . '/strong><' . '/td>';
        }

        $grandTotal += $rowTotal3;
        print '<' . 'td class="right" style="background-color: #dfdfdf;"><' . 'strong>' . price(round($rowTotal3, 2), 0, '', 1, 2, 2) . '<' . '/strong><' . '/td>';
        print '<' . '/tr>';

        if (!empty($activeSubRoots[$r3])) {
            ksort($activeSubRoots[$r3], SORT_STRING);
            foreach ($activeSubRoots[$r3] as $subCode => $subLabel) {
                $rowTotalSub = 0.0;
                $hasNonZeroColSub = false;
                foreach ($vatColumns as $colKey => $colInfo) {
                    $valSub = isset($matrixSub[$r3][$subCode][$colKey]) ? (float) $matrixSub[$r3][$subCode][$colKey] : 0.0;
                    $rowTotalSub += $valSub;
                    if (round($valSub, 2) != 0) {
                        $hasNonZeroColSub = true;
                    }
                }

                if (round($rowTotalSub, 2) == 0 && !$hasNonZeroColSub) {
                    continue;
                }

                print '<' . 'tr class="oddeven">';
                print '<' . 'td style="padding-left: 25px;"><' . 'span class="opacitymedium">↳<' . '/span> ' . dol_escape_htmltag($subCode) . '<' . '/td>';
                print '<' . 'td>' . dol_escape_htmltag($subLabel) . '<' . '/td>';

                foreach ($vatColumns as $colKey => $colInfo) {
                    $valSub = isset($matrixSub[$r3][$subCode][$colKey]) ? (float) $matrixSub[$r3][$subCode][$colKey] : 0.0;
                    print '<' . 'td class="right">' . (round($valSub, 2) != 0 ? price(round($valSub, 2), 0, '', 1, 2, 2) : '<' . 'span class="opacitymedium">-<' . '/span>') . '<' . '/td>';
                }

                print '<' . 'td class="right"><' . 'strong>' . price(round($rowTotalSub, 2), 0, '', 1, 2, 2) . '<' . '/strong><' . '/td>';
                print '<' . '/tr>';
            }
        }
    }
}

if ($hasDisplayedRows) {
    print '<' . 'tr class="liste_total">';
    print '<' . 'td colspan="2"><' . 'strong>TOTAL GÉNÉRAL HT<' . '/strong><' . '/td>';
    foreach ($vatColumns as $colKey => $colInfo) {
        $totC = $colTotals[$colKey];
        print '<' . 'td class="right"><' . 'strong>' . (round($totC, 2) != 0 ? price(round($totC, 2), 0, '', 1, 2, 2) : '<' . 'span class="opacitymedium">-<' . '/span>') . '<' . '/strong><' . '/td>';
    }
    print '<' . 'td class="right"><' . 'strong>' . price(round($grandTotal, 2), 0, '', 1, 2, 2) . '<' . '/strong><' . '/td>';
    print '<' . '/tr>';
} else {
    $colSpan = count($vatColumns) + 3;
    print '<' . 'tr class="oddeven"><' . 'td colspan="' . $colSpan . '" class="opacitymedium">Aucun mouvement non nul trouvé dans le Grand Livre pour cette période.<' . '/td><' . '/tr>';
}

print '<' . '/table>';

llxFooter();
$db->close();
