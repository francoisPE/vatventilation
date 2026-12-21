<?php

define('NOTOKENRENEWAL', 1);
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOREQUIREAJAX', 1);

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

require_once DOL_DOCUMENT_ROOT . '/accountancy/class/accountingaccount.class.php';
require_once __DIR__ . '/../class/vatventilation.class.php';

header('Content-Type: application/json; charset=UTF-8');

if (!$user->hasRight('accounting', 'read') && !$user->admin) {
    echo json_encode(array('resolved' => null));
    exit;
}

$accountId = GETPOSTINT('account_id');
$vatRate   = GETPOST('vat_rate', 'alphanohtml');

if ($accountId <= 0 || $vatRate === '') {
    echo json_encode(array('resolved' => null));
    exit;
}

$accObj = new AccountingAccount($db);
if ($accObj->fetch($accountId) <= 0) {
    echo json_encode(array('resolved' => null));
    exit;
}

$rootsConf = trim(getDolGlobalString('VATVENTILATION_ALLOWED_ROOTS', '704'));
$allowedRoots = ($rootsConf !== '') ? array_map('trim', explode(',', $rootsConf)) : array();

$excludedConf = trim(getDolGlobalString('VATVENTILATION_EXCLUDED_ACCOUNTS', ''));
$excludedAccounts = ($excludedConf !== '') ? array_map('trim', explode(',', $excludedConf)) : array();

$vatMap = array();
$sql = "SELECT taux, vat_indice FROM " . MAIN_DB_PREFIX . "c_tva";
$sql .= " WHERE fk_pays = " . ((int) $mysoc->country_id);
$sql .= " AND active = 1 AND vat_indice IS NOT NULL AND vat_indice <> ''";

$resql = $db->query($sql);
if ($resql) {
    while ($obj = $db->fetch_object($resql)) {
        $vatMap[(string) ((float) $obj->taux)] = trim($obj->vat_indice);
    }
}

$resolved = VATventilationHelper::resolveTargetForLine(
    $db,
    $accObj->account_number,
    $vatRate,
    $allowedRoots,
    $excludedAccounts,
    $vatMap
);

echo json_encode(array('resolved' => $resolved));
$db->close();
