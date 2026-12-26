<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

require_once(_XE_PATH_ . 'modules/addon/addon.controller.php');

/**
 * Admin controller class of addon modules
 * @author XEHub (developers@xpressengine.com)
 */
class addonAdminController extends addonController
{

	/**
	 * Initialization
	 *
	 * @return void
	 */
	function init()
	{

	}

	/**
	 * Set addon activate
	 *
	 * @return BaseObject
	 */
	function procAddonAdminSaveActivate()
	{
		$pcOnList = Context::get('pc_on');
		$mobileOnList = Context::get('mobile_on');
		$fixed = Context::get('fixed');

		$site_module_info = Context::get('site_module_info');

		if($site_module_info->site_srl)
		{
			$site_srl = $site_module_info->site_srl;
		}
		else
		{
			$site_srl = 0;
		}

		if(!$pcOnList)
		{
			$pcOnList = array();
		}
		if(!$mobileOnList)
		{
			$mobileOnList = array();
		}
		if(!$fixed)
		{
			$fixed = array();
		}

		if(!is_array($pcOnList))
		{
			$pcOnList = array($pcOnList);
		}
		if(!is_array($mobileOnList))
		{
			$pcOnList = array($mobileOnList);
		}
		if(!is_array($fixed))
		{
			$pcOnList = array($fixed);
		}

		// get current addon info
		$oModel = getAdminModel('addon');
		$currentAddonList = $oModel->getAddonList($site_srl, 'site');

		// get need update addon list
		$updateList = array();
		foreach($currentAddonList as $addon)
		{
			if($addon->activated !== in_array($addon->addon_name, $pcOnList))
			{
				$updateList[] = $addon->addon_name;
				continue;
			}

			if($addon->mactivated !== in_array($addon->addon_name, $mobileOnList))
			{
				$updateList[] = $addon->addon_name;
				continue;
			}

			if($addon->fixed !== in_array($addon->addon_name, $fixed))
			{
				$updateList[] = $addon->addon_name;
				continue;
			}
		}

		// update
		foreach($updateList as $targetAddon)
		{
			$args = new stdClass();

			if(in_array($targetAddon, $pcOnList))
			{
				$args->is_used = 'Y';
			}
			else
			{
				$args->is_used = 'N';
			}

			if(in_array($targetAddon, $mobileOnList))
			{
				$args->is_used_m = 'Y';
			}
			else
			{
				$args->is_used_m = 'N';
			}

			if(in_array($targetAddon, $fixed))
			{
				$args->fixed = 'Y';
			}
			else
			{
				$args->fixed = 'N';
			}

			$args->addon = $targetAddon;
			$args->site_srl = $site_srl;

			$output = executeQuery('addon.updateSiteAddon', $args);
			if(!$output->toBool())
			{
				return $output;
			}
		}

		// A previous save may have updated the database but left a stale cache.
		$failed = array();
		foreach(array('pc' => 'PC', 'mobile' => Context::getLang('mobile')) as $type => $label)
		{
			list($cacheFile, $contents) = $this->getActivationCacheData($site_srl, $type, 'site');
			if(FileHandler::readFile($cacheFile) === $contents)
			{
				continue;
			}

			if(!file_exists($cacheFile) || is_writable($cacheFile))
			{
				$this->makeCacheFile($site_srl, $type, 'site');
			}
			if(FileHandler::readFile($cacheFile) !== $contents)
			{
				$failed[] = $label;
			}
		}

		if(count($failed))
		{
			$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispAddonAdminIndex'));
			return new BaseObject(-1, sprintf(Context::getLang('msg_addon_cache_failed'), implode(', ', $failed)));
		}

		$this->setMessage('success_updated', 'info');
		if(Context::get('success_return_url'))
		{
			$this->setRedirectUrl(Context::get('success_return_url'));
		}
		else
		{
			$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispAddonAdminIndex'));
		}
	}

	/**
	 * Add active/inactive change
	 *
	 * @return BaseObject
	 */
	function procAddonAdminToggleActivate()
	{
		$oAddonModel = getAdminModel('addon');

		$site_module_info = Context::get('site_module_info');
		// batahom addon values
		$addon = Context::get('addon');
		$type = Context::get('type');
		if(!$type)
		{
			$type = "pc";
		}
		if($addon)
		{
			// If enabled Disables
			if($oAddonModel->isActivatedAddon($addon, $site_module_info->site_srl, $type))
			{
				$this->doDeactivate($addon, $site_module_info->site_srl, $type);
			}
			// If it is disabled Activate
			else
			{
				$this->doActivate($addon, $site_module_info->site_srl, $type);
			}
		}

		$this->makeCacheFile($site_module_info->site_srl, $type);
	}

	/**
	 * Add the configuration information input
	 *
	 * @return BaseObject
	 */
	function procAddonAdminSetupAddon()
	{
		$args = Context::getRequestVars();
		$module = $args->module;
		$addon_name = $args->addon_name;
		unset($args->module);
		unset($args->act);
		unset($args->addon_name);
		unset($args->body);
		unset($args->error_return_url);

		$site_module_info = Context::get('site_module_info');

		$output = $this->doSetup($addon_name, $args, $site_module_info->site_srl, 'site');
		if(!$output->toBool())
		{
			return $output;
		}

		$this->makeCacheFile($site_module_info->site_srl, "pc", 'site');
		$this->makeCacheFile($site_module_info->site_srl, "mobile", 'site');

		$this->setRedirectUrl(getNotEncodedUrl('', 'module', $module, 'act', 'dispAddonAdminSetup', 'selected_addon', $addon_name), $output);
	}

	/**
	 * Adds addon to DB
	 *
	 * @param string $addon Addon name
	 * @param int $site_srl Site srl
	 * @param string $gtype site or global
	 * @param string $isUsed Whether to use
	 * @return BaseObject
	 */
	function doInsert($addon, $site_srl = 0, $gtype = 'site', $isUsed = 'N')
	{
		$args = new stdClass;
		$args->addon = $addon;
		$args->is_used = $isUsed;
		if($gtype == 'global')
		{
			return executeQuery('addon.insertAddon', $args);
		}
		$args->site_srl = $site_srl;
		return executeQuery('addon.insertSiteAddon', $args);
	}

	/**
	 * Activate addon
	 *
	 * @param string $addon Addon name
	 * @param int $site_srl Site srl
	 * @param string $type pc or modile
	 * @param string $gtype site or global
	 * @return BaseObject
	 */
	function doActivate($addon, $site_srl = 0, $type = "pc", $gtype = 'site')
	{
		$args = new stdClass();
		$args->addon = $addon;
		if($type == "pc")
		{
			$args->is_used = 'Y';
		}
		else
		{
			$args->is_used_m = "Y";
		}
		if($gtype == 'global')
		{
			return executeQuery('addon.updateAddon', $args);
		}
		$args->site_srl = $site_srl;
		return executeQuery('addon.updateSiteAddon', $args);
	}

	/**
	 * Deactivate Addon
	 *
	 * @param string $addon Addon name
	 * @param int $site_srl Site srl
	 * @param string $type pc or mobile
	 * @param string $gtype site or global
	 */
	function doDeactivate($addon, $site_srl = 0, $type = "pc", $gtype = 'site')
	{
		$args = new stdClass();
		$args->addon = $addon;
		if($type == "pc")
		{
			$args->is_used = 'N';
		}
		else
		{
			$args->is_used_m = 'N';
		}
		if($gtype == 'global')
		{
			return executeQuery('addon.updateAddon', $args);
		}
		$args->site_srl = $site_srl;
		return executeQuery('addon.updateSiteAddon', $args);
	}

}
/* End of file addon.admin.controller.php */
/* Location: ./modules/addon/addon.admin.controller.php */
