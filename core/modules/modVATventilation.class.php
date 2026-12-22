<?php

include_once DOL_DOCUMENT_ROOT . '/core/modules/DolibarrModules.class.php';

class modVATventilation extends DolibarrModules
{
    public function __construct($db)
    {
        $this->db = $db;

        $this->numero = 500420;
        $this->rights_class = 'vatventilation';
        $this->family = "financial";
        $this->module_position = '90';
        $this->name = preg_replace('/^mod/i', '', get_class($this));
        $this->description = "Ventilation comptable indicée sur 8 chiffres selon le taux de TVA";
        $this->version = '1.0.0';
        $this->const_name = 'MAIN_MODULE_' . strtoupper($this->name);
        $this->picto = 'accountancy';

        $this->module_parts = array(
            'hooks' => array(
                'main',
                'accountancycustomerindex',
                'accountancycustomerlist',
                'accountancycustomerlines',
            ),
        );

        $this->dirs = array("/vatventilation/temp");
        $this->config_page_url = array("setup.php@vatventilation");

        $this->hidden = false;
        $this->depends = array('modAccounting');
        $this->requiredby = array();
        $this->conflictwith = array();
        $this->langfiles = array();
        $this->phpmin = array(7, 4);
        $this->need_dolibarr_version = array(21, 0);

        $this->const = array(
            0 => array(
                'VATVENTILATION_ALLOWED_ROOTS',
                'chaine',
                '704',
                'Racines comptables éligibles à la ventilation indicée (séparées par des virgules)',
                0,
                'current',
                0
            ),
        );

        $this->tabs = array();
        $this->dictionaries = array();
        $this->boxes = array();
        $this->rights = array();
        $this->menu = array(
            0 => array(
                'fk_menu'  => 'fk_mainmenu=accountancy',
                'type'     => 'left',
                'titre'    => 'Définition TVA / Sous-comptes',
                'mainmenu' => 'accountancy',
                'leftmenu' => 'vatventilation_definition',
                'url'      => '/custom/vatventilation/tabs/definition.php',
                'langs'    => '',
                'position' => 100,
                'enabled'  => 'isModEnabled("vatventilation")',
                'perms'    => '$user->hasRight("accounting", "read") || $user->admin',
                'target'   => '',
                'user'     => 0,
            ),
            1 => array(
                'fk_menu'  => 'fk_mainmenu=accountancy,fk_leftmenu=vatventilation_definition',
                'type'     => 'left',
                'titre'    => 'Balance Grand Livre / TVA',
                'mainmenu' => 'accountancy',
                'leftmenu' => 'vatventilation_balance',
                'url'      => '/custom/vatventilation/tabs/balance.php',
                'langs'    => '',
                'position' => 101,
                'enabled'  => 'isModEnabled("vatventilation")',
                'perms'    => '$user->hasRight("accounting", "read") || $user->admin',
                'target'   => '',
                'user'     => 0,
            ),
            2 => array(
                'fk_menu'  => 'fk_mainmenu=accountancy,fk_leftmenu=vatventilation_definition',
                'type'     => 'left',
                'titre'    => 'Contrôle des anomalies GL',
                'mainmenu' => 'accountancy',
                'leftmenu' => 'vatventilation_anomalies',
                'url'      => '/custom/vatventilation/tabs/anomalies.php',
                'langs'    => '',
                'position' => 102,
                'enabled'  => 'isModEnabled("vatventilation")',
                'perms'    => '$user->hasRight("accounting", "read") || $user->admin',
                'target'   => '',
                'user'     => 0,
            ),
        );
    }

    public function init($options = '')
    {
        $result = $this->_load_tables('/vatventilation/sql/');
        if ($result < 0) {  return -1;  }

        return $this->_init(array(), $options);
    }

    public function remove($options = '')
    {
        return $this->_remove(array(), $options);
    }
}
