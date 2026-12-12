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

$rootsConf = trim(getDolGlobalString('VATVENTILATION_ALLOWED_ROOTS', '704'));
$allowedRoots = ($rootsConf !== '') ? array_map('trim', explode(',', $rootsConf)) : array();

$excludedConf = trim(getDolGlobalString('VATVENTILATION_EXCLUDED_ACCOUNTS', ''));
$excludedAccounts = ($excludedConf !== '') ? array_map('trim', explode(',', $excludedConf)) : array();

// 1. Charger les indices actifs depuis llx_c_tva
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
        // 2. Récupérer les écritures non nulles du grand livre sur les racines autorisées
        $sqlBk = "SELECT bk.rowid as bk_id, bk.doc_date, bk.doc_ref, bk.fk_doc, bk.numero_compte, bk.label_compte, bk.montant, bk.sens";
        $sqlBk .= " FROM " . MAIN_DB_PREFIX . "accounting_bookkeeping as bk";
        $sqlBk .= " WHERE bk.entity = " . ((int) $conf->entity);
        $sqlBk .= " AND bk.doc_type = 'customer_invoice'";
        $sqlBk .= " AND ROUND(bk.montant, 2) <> 0";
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

        // 3. Charger les lignes de factures (sans dépendre de total_ht pour compatibilité factures de situation)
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
                    // Ignorer les lignes de situation à 0% d'avancement ou quantité nulle
                    if ((float) $line->qty == 0 || (float) $line->subprice == 0) {
                        continue;
                    }
                    if ($line->situation_percent !== null && (float) $line->situation_percent == 0) {
                        continue;
                    }

                    $facId = (int) $line->fk_facture;
                    $rateKey = (string) ((float) $line->tva_tx);

                    // Compte père de la ligne (priorité au produit, sinon compte ventilé)
                    $baseAccount = !empty($line->prod_account) ? trim($line->prod_account) : trim((string) $line->ventil_account);
                    if (!VATventilationHelper::isAccountAllowed($baseAccount, $allowedRoots)) {
                        continue;
                    }

                    // Extraire la racine réelle avant l'indice si le compte fait déjà 8 chiffres
                    $cleanRoot = $baseAccount;
                    if (strlen($baseAccount) >= 8) {
                        $cleanRoot = rtrim(substr($baseAccount, 0, 7), '0');
                    }

                    // Calculer le sous-compte théorique sur 8 chiffres selon le taux de TVA
                    $indexedAccount = $baseAccount;
                    $isExcluded = false;

                    if (isset($vatMap[$rateKey])) {
                        $indice = $vatMap[$rateKey];
                        $indexedAccount = VATventilationHelper::buildTargetAccountNumber($cleanRoot, $indice);
                        $isExcluded = in_array($indexedAccount, $excludedAccounts);
                    }

                    // Mémoriser les comptes valides pour cette facture :
                    // - le compte indicé sur 8 chiffres (s'il n'est pas exclu)
                    // - ou le compte père lui-même si le sous-compte indicé est exclu
                    if (!isset($invoiceValidAccounts[$facId])) {
                        $invoiceValidAccounts[$facId] = array();
                    }
                    if (!$isExcluded) {
                        $invoiceValidAccounts[$facId][$indexedAccount] = true;
                    } else {
                        $invoiceValidAccounts[$facId][$cleanRoot] = true;
                    }

                    // Stocker les infos regroupées par racine exacte (ex: '70424', '70411', '7043')
                    if (!isset($invoiceLinesByRoot[$facId])) {
                        $invoiceLinesByRoot[$facId] = array();
                    }
                    if (!isset($invoiceLinesByRoot[$facId][$cleanRoot])) {
                        $invoiceLinesByRoot[$facId][$cleanRoot] = array();
                    }

                    $keyTarget = $indexedAccount;
                    if (!isset($invoiceLinesByRoot[$facId][$cleanRoot][$keyTarget])) {
                        $invoiceLinesByRoot[$facId][$cleanRoot][$keyTarget] = array(
                            'expectedAccount' => $indexedAccount,
                            'isExcluded'      => $isExcluded,
                            'tva_rates'       => array(),
                            'products'        => array()
                        );
                    }

                    $invoiceLinesByRoot[$facId][$cleanRoot][$keyTarget]['tva_rates'][$rateKey] = price2num($line->tva_tx) . '%';
                    if (!empty($line->prod_ref) && !in_array($line->prod_ref, $invoiceLinesByRoot[$facId][$cleanRoot][$keyTarget]['products'])) {
                        $invoiceLinesByRoot[$facId][$cleanRoot][$keyTarget]['products'][] = $line->prod_ref;
                    }
                }
            }
        }

        // 4. Comparer chaque écriture du grand livre avec les comptes attendus de sa facture
        foreach ($bkEntries as $bk) {
            $facId = (int) $bk->fk_doc;
            $bkAccount = trim($bk->numero_compte);

            // Si le compte enregistré en compta est valide pour cette facture => pas d'anomalie
            if (isset($invoiceValidAccounts[$facId][$bkAccount])) {
                continue;
            }

            // Retrouver la racine exacte du compte enregistré (ex: '70424002' => '70424', '70424' => '70424')
            $bkRoot = (strlen($bkAccount) >= 8) ? rtrim(substr($bkAccount, 0, 7), '0') : $bkAccount;

            // Rechercher uniquement parmi les lignes de cette facture ayant la MÊME racine exacte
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

print '<div class="info">';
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
    print '<tr class="oddeven"><td colspan="7" class="center opacitymedium">Aucune anomalie détectée : toutes les écritures correspondent aux indices TVA configurés.</td></tr>';
}

print '</table>';

llxFooter();
$db->close();
