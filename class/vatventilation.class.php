<?php

require_once DOL_DOCUMENT_ROOT . '/accountancy/class/accountingaccount.class.php';

class VATventilationHelper
{
    public static function isAccountAllowed($accountNumber, $allowedRoots)
    {
        $accountNumber = trim((string) $accountNumber);
        if ($accountNumber === '' || empty($allowedRoots)) {
            return false;
        }

        foreach ($allowedRoots as $root) {
            $root = trim((string) $root);
            if ($root !== '' && strpos($accountNumber, $root) === 0) {
                return true;
            }
        }

        return false;
    }

    public static function buildTargetAccountNumber($realAccount, $vatIndice)
    {
        $realAccount = trim((string) $realAccount);
        $vatIndice = trim((string) $vatIndice);

        $padLength = max(strlen($realAccount), 8 - strlen($vatIndice));

        return str_pad($realAccount, $padLength, '0', STR_PAD_RIGHT) . $vatIndice;
    }

    /**
     * Source unique de vérité : résout le compte indicé sur 8 chiffres et son statut
     */
    public static function resolveTargetForLine($db, $baseAccount, $vatRate, $allowedRoots, $excludedAccounts, $vatMap)
    {
        $baseAccount = trim((string) $baseAccount);
        $rateKey = (string) ((float) $vatRate);

        if (!self::isAccountAllowed($baseAccount, $allowedRoots) || !isset($vatMap[$rateKey])) {
            return null;
        }

        $indice = $vatMap[$rateKey];

        // Cas 1 : L'utilisateur a déjà sélectionné un compte sur 8 chiffres (ou plus)
        if (isset($baseAccount[7])) {
            $cleanRoot = rtrim(substr($baseAccount, 0, 8 - strlen($indice)), '0');
            if (!isset($cleanRoot[2])) {
                $cleanRoot = str_pad($cleanRoot, 3, '0', STR_PAD_RIGHT);
            }
            $expectedAccount = self::buildTargetAccountNumber($cleanRoot, $indice);

            if (!empty($excludedAccounts) && in_array($expectedAccount, $excludedAccounts)) {
                return null;
            }

            if ($baseAccount === $expectedAccount) {
                return array(
                    'parent' => $cleanRoot,
                    'target' => $baseAccount,
                    'status' => 'match',
                    'rate'   => price2num($vatRate)
                );
            } else {
                return array(
                    'parent' => $cleanRoot,
                    'target' => $expectedAccount,
                    'status' => 'mismatch',
                    'rate'   => price2num($vatRate)
                );
            }
        }

        // Cas 2 : Compte père (moins de 8 chiffres) -> calcul normal du compte indicé
        $targetAccount = self::buildTargetAccountNumber($baseAccount, $indice);

        if (!empty($excludedAccounts) && in_array($targetAccount, $excludedAccounts)) {
            return null;
        }

        $accTarget = new AccountingAccount($db);
        if ($accTarget->fetch(0, $targetAccount, true) > 0 && $accTarget->id > 0) {
            $status = !empty($accTarget->active) ? 'active' : 'inactive';
        } else {
            $accParent = new AccountingAccount($db);
            if ($accParent->fetch(0, $baseAccount, true) <= 0 || $accParent->id <= 0) {
                return null;
            }
            $status = 'create';
        }

        return array(
            'parent' => $baseAccount,
            'target' => $targetAccount,
            'status' => $status,
            'rate'   => price2num($vatRate)
        );
    }

    /**
     * Récupère l'ID du compte indicé, l'ignore s'il est inactif, ou le crée par copie du compte père
     */
    public static function getOrCreateIndexedAccount($db, $user, $parentAccountNumber, $targetAccountNumber, $vatRate)
    {
        $accTarget = new AccountingAccount($db);
        if ($accTarget->fetch(0, $targetAccountNumber, true, 0) && $accTarget->id > 0) {
            if (empty($accTarget->active)) {
                setEventMessages('Ventilation indicée ignorée : le compte ' . $targetAccountNumber . ' est désactivé dans le plan comptable.', null, 'warnings');
                return 0;
            }
            return (int) $accTarget->id;
        }

        $accParent = new AccountingAccount($db);
        if (!$accParent->fetch(0, $parentAccountNumber, true, 0) || $accParent->id <= 0) {
            return 0;
        }

        $newAcc = new AccountingAccount($db);
        $newAcc->fk_pcg_version = $accParent->fk_pcg_version;
        $newAcc->pcg_type = $accParent->pcg_type;
        $newAcc->pcg_subtype = $accParent->pcg_subtype;
        $newAcc->account_number = $targetAccountNumber;
        $newAcc->account_parent = $accParent->id;
        $newAcc->label = trim($accParent->label) . ' ' . price2num($vatRate);
        $newAcc->labelshort = dol_trunc($accParent->labelshort, 32, 'right', 'UTF-8', 1);
        $newAcc->fk_accounting_category = $accParent->fk_accounting_category;
        $newAcc->reconcilable = $accParent->reconcilable;
        $newAcc->centralized = $accParent->centralized;
        $newAcc->active = 1;

        $newId = $newAcc->create($user);

        if ($newId > 0) {
            if (!empty($accParent->fk_accounting_category) && (int) $accParent->fk_accounting_category > 0) {
                $newAcc->fetch($newId);
                $newAcc->fk_accounting_category = (int) $accParent->fk_accounting_category;
                if ($newAcc->update($user) < 0) {
                    setEventMessages($newAcc->error, $newAcc->errors, 'errors');
                }
            }

            setEventMessages('Compte comptable indicé créé : ' . $targetAccountNumber . ' (' . $newAcc->label . ')', null, 'mesgs');
            return (int) $newId;
        } else {
            setEventMessages('Erreur création compte ' . $targetAccountNumber . ' : ' . $newAcc->error, $newAcc->errors, 'errors');
            return 0;
        }
    }
}
