<?php
/* Copyright (C) 2004-2018	Laurent Destailleur			<eldy@users.sourceforge.net>
 * Copyright (C) 2018-2019	Nicolas ZABOURI				<info@inovea-conseil.com>
 * Copyright (C) 2019-2024	Frédéric France				<frederic.france@free.fr>
 * Copyright (C) 2025		T. Negre <tnegre@opendsi.fr>
 * Copyright (C) 2026		Open-DSI <info@open-dsi.fr>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    dolimautic/core/modules/modDolimautic.class.php
 * \ingroup dolimautic
 * \brief   Descriptor of module Dolimautic (contacts synchronisation with Mautic)
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Descriptor of module Dolimautic
 */
class modDolimautic extends DolibarrModules
{
	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;

		$this->db = $db;
		$this->numero = 163160;
		$this->rights_class = 'dolimautic';
		$this->family = 'Opendsi';
		$this->module_position = '90';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'ModuleDolimauticDesc';
		$this->descriptionlong = 'ModuleDolimauticDesc';
		$this->editor_name = 'Opendsi';
		$this->editor_url = 'opendsi.fr';
		$this->version = '22.1.1';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-envelope';

		$this->module_parts = array(
			'triggers' => 0,
			'hooks' => array('data' => array('contactcard'), 'entity' => '0'),
			'moduleforexternal' => 0,
		);
		$this->dirs = array('/dolimautic/temp');
		$this->config_page_url = array('setup.php@dolimautic');
		$this->depends = array('modSociete', 'modCategorie');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('dolimautic@dolimautic');
		$this->phpmin = array(8, 2);
		$this->need_dolibarr_version = array(22, 0);
		$this->need_javascript_ajax = 1;	// the page "Synchronisation Mautic" and the confirmation of an address change run in the browser

		// [name, type, default, note, visible, entity, deleteonunactive] — defaults D5; secrets and URL have no default
		$this->const = array(
			1 => array('DOLIMAUTIC_INCLUDE_SUBCATEGORIES', 'chaine', '0', 'Sub-categories count as the mapped category', 0, 'current', 0),
			2 => array('DOLIMAUTIC_FIELDS', 'chaine', 'firstname,lastname', 'Fields sent to Mautic (email always sent)', 0, 'current', 0),
			3 => array('DOLIMAUTIC_BATCH_SIZE', 'chaine', '50', 'Batch size, 1 to 200', 0, 'current', 0),
			4 => array('DOLIMAUTIC_IMPORT_ENABLED', 'chaine', '1', 'Create in Dolibarr the contacts created in Mautic', 0, 'current', 0),
			5 => array('DOLIMAUTIC_IMPORT_FROM', 'chaine', gmdate('Y-m-d H:i:s'), 'Import Mautic contacts created after (UTC)', 0, 'current', 0),
		);

		if (!isModEnabled('dolimautic')) {
			$conf->dolimautic = new stdClass();
			$conf->dolimautic->enabled = 0;
		}

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();

		$this->cronjobs = array(
			0 => array(
				'label' => 'DolimauticCronSync',
				'jobtype' => 'method',
				'class' => '/dolimautic/class/dolimauticsync.class.php',
				'objectname' => 'DolimauticSync',
				'method' => 'doScheduledSync',
				'parameters' => '',
				'comment' => 'DolimauticCronSyncComment',
				'frequency' => 1,
				'unitfrequency' => 3600,
				'status' => 0,
				'test' => 'isModEnabled("dolimautic")',
				'priority' => 70,
			),
		);

		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = $this->numero.sprintf('%02d', 1);
		$this->rights[$r][1] = 'Launch the Mautic synchronisation';	// also manages the mappings category -> segment (#13); the setup page stays admin-only
		$this->rights[$r][4] = 'sync';
		$this->rights[$r][5] = 'launch';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf('%02d', 2);
		$this->rights[$r][1] = 'Read the Mautic control list';
		$this->rights[$r][4] = 'control';
		$this->rights[$r][5] = 'read';
		$r++;

		$this->menu = array();
		$r = 0;
		// #13: one area "Mautic synchronisation" in Tools, parent of "Mappings" and "Mautic control" (no entry in the Contacts menu)
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=tools',
			'type' => 'left',
			'titre' => 'DolimauticSyncPage',
			'prefix' => img_picto('', $this->picto, 'class="pictofixedwidth valignmiddle paddingright"'),
			'mainmenu' => 'tools',
			'leftmenu' => 'dolimautic_sync',
			'url' => '/dolimautic/sync.php?mainmenu=tools&leftmenu=dolimautic_sync',
			'langs' => 'dolimautic@dolimautic',
			'position' => 1100,
			'enabled' => 'isModEnabled("dolimautic")',
			'perms' => '$user->hasRight("dolimautic", "sync", "launch") || $user->hasRight("dolimautic", "control", "read")',	// sync.php sends control readers to control.php
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=tools,fk_leftmenu=dolimautic_sync',
			'type' => 'left',
			'titre' => 'DolimauticMappingsPage',
			'mainmenu' => 'tools',
			'leftmenu' => 'dolimautic_segments',
			'url' => '/dolimautic/segments.php?mainmenu=tools&leftmenu=dolimautic_sync',
			'langs' => 'dolimautic@dolimautic',
			'position' => 1101,
			'enabled' => 'isModEnabled("dolimautic")',
			'perms' => '$user->hasRight("dolimautic", "sync", "launch")',
			'target' => '',
			'user' => 0,
		);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=tools,fk_leftmenu=dolimautic_sync',
			'type' => 'left',
			'titre' => 'DolimauticControlList',
			'mainmenu' => 'tools',
			'leftmenu' => 'dolimautic_control',
			'url' => '/dolimautic/control.php?mainmenu=tools&leftmenu=dolimautic_sync',
			'langs' => 'dolimautic@dolimautic',
			'position' => 1102,
			'enabled' => 'isModEnabled("dolimautic")',
			'perms' => '$user->hasRight("dolimautic", "control", "read") && $user->hasRight("societe", "contact", "lire")',	// same rights as the page
			'target' => '',
			'user' => 0,
		);
	}

	/**
	 * Module activation: tables, constants, rights, menus, cron job
	 *
	 * @param string $options Options
	 * @return int 1 if OK, <=0 if KO
	 */
	public function init($options = '')
	{
		global $langs;
		$result = $this->_load_tables('/dolimautic/sql/');
		if ($result <= 0) {	// _load_tables() returns 1 or 0, never < 0
			dol_syslog('dolimautic: activation stopped, an SQL file of sql/ failed', LOG_ERR);	// the core logs the failing statement
			$langs->load('dolimautic@dolimautic');
			$this->error = $langs->trans('DolimauticErrorActivationSql');	// shown on the modules page
			return -1;
		}
		$this->remove($options);
		return $this->_init(array(), $options);
	}

	/**
	 * Module deactivation (tables and settings are kept)
	 *
	 * @param string $options Options
	 * @return int 1 if OK, <=0 if KO
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
