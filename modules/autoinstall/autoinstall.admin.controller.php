<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

require_once(_XE_PATH_ . 'modules/autoinstall/autoinstall.lib.php');

/**
 * autoinstall module admin controller class
 *
 * @author XEHub (developers@xpressengine.com)
 */
class autoinstallAdminController extends autoinstall
{

	/**
	 * Initialization
	 */
	function init()
	{

	}

	/**
	 * Check file checksum is equal
	 *
	 * @param string $file local file path
	 * @param string $checksum Recieved checksum from server
	 * @return bool Returns true on equal local checksum and recieved checksum, otherwise false.
	 */
	function checkFileCheckSum($file, $checksum)
	{
		$local_checksum = md5_file(FileHandler::getRealPath($file));
		return ($local_checksum === $checksum);
	}

	/**
	 * Clean download file
	 *
	 * @param object $obj
	 * @return void
	 */
	function _cleanDownloaded($obj)
	{
		FileHandler::removeDir($obj->download_path);
	}

	/**
	 * Update easy install information
	 *
	 * @return BaseObject
	 */
	function procAutoinstallAdminUpdateinfo()
	{
		$output = $this->_updateinfo();
		if(!$output->toBool()) return $output;
		$this->setMessage("success_updated", 'update');
		$this->setRedirectUrl(Context::get('error_return_url'));
	}

	/**
	 * Update easy install information
	 *
	 * @return BaseObject
	 */
	function _updateinfo()
	{
		$oModel = getModel('autoinstall');
		$item = $oModel->getLatestPackage();
		if($item)
		{
			$params["updatedate"] = $item->updatedate;
		}

		$params["act"] = "getResourceapiUpdate";
		$body = XmlGenerater::generate($params);
		$buff = FileHandler::getRemoteResource(_XE_DOWNLOAD_SERVER_, $body, 3, "POST", "application/xml");
		return $this->applyCatalog($buff);
	}

	/**
	 * Validate the full response before applying a catalog update.
	 *
	 * @param string|null $buff Catalog XML, or null if the request failed.
	 * @return BaseObject
	 */
	protected function applyCatalog($buff)
	{
		$failure = new BaseObject(-1, 'msg_catalog_refresh_failed');
		if(!is_string($buff) || trim($buff) === '') return $failure;

		// XmlParser can return a partial tree for an interrupted transfer.
		$parser = xml_parser_create('UTF-8');
		$complete = xml_parse($parser, $buff, TRUE);
		xml_parser_free($parser);
		if(!$complete) return $failure;

		$xml = new XmlParser();
		$xmlDoc = $xml->parse($buff);
		if(!isset($xmlDoc->response) || !is_object($xmlDoc->response)) return $failure;
		$response = $xmlDoc->response;
		if(isset($response->error) && trim($response->error->body) !== '0') return $failure;
		if(!isset($response->packages) && !isset($response->categorylist->item)) return $failure;

		$fields = array(
			'categorylist' => array('category_srl', 'parent_srl', 'title'),
			'packages' => array('package_srl', 'updatedate', 'latest_item_srl', 'path', 'version', 'have_instance')
		);
		foreach($fields as $name => $required)
		{
			if(!isset($response->{$name})) continue;
			$list = $response->{$name};
			if(!is_object($list)) return $failure;
			if(!isset($list->item)) continue;
			$items = is_array($list->item) ? $list->item : array($list->item);
			// The official feed reissues paths under different IDs. Keep feed order.
			$seen = array();
			foreach($items as $item)
			{
				foreach($required as $field)
				{
					if(!isset($item->{$field}->body) || trim($item->{$field}->body) === '') return $failure;
				}
				$id = $item->{$required[0]}->body;
				if(!ctype_digit($id) || isset($seen[$id])) return $failure;
				$seen[$id] = TRUE;
				if($name === 'categorylist')
				{
					if(!ctype_digit($item->parent_srl->body) || mb_strlen($item->title->body, 'UTF-8') > 250) return $failure;
					continue;
				}
				$path = $item->path->body;
				if(mb_strlen($path, 'UTF-8') > 250
					|| mb_strlen($item->version->body, 'UTF-8') > 255 || strlen($item->have_instance->body) !== 1
					|| !ctype_digit($item->latest_item_srl->body)
					|| (isset($item->category_srl) && !ctype_digit($item->category_srl->body))) return $failure;
			}
		}

		$db = DB::getInstance();
		$level = $db->getTransactionLevel();
		$db->begin();
		if($db->getTransactionLevel() !== $level + 1) return $failure;
		try
		{
			$output = $this->updatePackages($xmlDoc);
			if($output->toBool()) $output = $this->checkInstalled();
			if($output->toBool()) $output = $this->updateCategory($xmlDoc);
			if($output->toBool()) $db->commit();
		}
		catch(Exception $e)
		{
			if($db->getTransactionLevel() > $level) $db->rollback();
			return $failure;
		}
		catch(Throwable $e)
		{
			if($db->getTransactionLevel() > $level) $db->rollback();
			throw $e;
		}
		if($db->getTransactionLevel() > $level)
		{
			$db->rollback();
			return $failure;
		}
		if(!$output->toBool()) return $failure;
		$oAdminController = getAdminController('admin');
		return $oAdminController->cleanFavorite();
	}

	/**
	 * Update installed package information
	 *
	 * @return BaseObject
	 */
	function checkInstalled()
	{
		$db = DB::getInstance();
		$output = $db->executeQuery('autoinstall.getPackages', NULL, NULL, 'master');
		if(!$output->toBool()) return $output;
		$packages = $output->data ? (is_array($output->data) ? $output->data : array($output->data)) : array();
		$output = executeQuery("autoinstall.deleteInstalledPackage");
		if(!$output->toBool()) return $output;
		$oModel = getModel('autoinstall');
		foreach($packages as $package)
		{
			$real_path = FileHandler::getRealPath($package->path);
			if(!file_exists($real_path))
			{
				continue;
			}

			$type = $oModel->getTypeFromPath($package->path);
			if($type == "core")
			{
				$version = __XE_VERSION__;
			}
			else
			{
				$config_file = NULL;
				switch($type)
				{
					case "m.layout":
						$type = "layout";
					case "module":
					case "addon":
					case "layout":
					case "widget":
						$config_file = "/conf/info.xml";
						break;
					case "component":
						$config_file = "/info.xml";
						break;
					case "style":
					case "m.skin":
						$type = "skin";
					case "skin":
					case "widgetstyle":
						$config_file = "/skin.xml";
						break;
					case "drcomponent":
						$config_file = "/info.xml";
						$type = "component";
						break;
					case "theme":
						$config_file = "/conf/info.xml";
						$type = "theme";
						break;
				}

				if(!$config_file)
				{
					continue;
				}

				$xml = new XmlParser();
				$xmlDoc = $xml->loadXmlFile($real_path . $config_file);

				if(!$xmlDoc)
				{
					continue;
				}

				$version = $xmlDoc->{$type}->version->body;
			}

			$args = new stdClass();
			$args->package_srl = $package->package_srl;
			$args->version = $package->version;
			$args->current_version = $version;
			if(version_compare($args->version, $args->current_version, ">"))
			{
				$args->need_update = "Y";
			}
			else
			{
				$args->need_update = "N";
			}

			$output = executeQuery("autoinstall.insertInstalledPackage", $args);
			if(!$output->toBool()) return $output;
		}
		return new BaseObject();
	}

	/**
	 * Install package
	 *
	 * @return BaseObject
	 */
	function procAutoinstallAdminPackageinstall()
	{
		@set_time_limit(0);
		$package_srls = Context::get('package_srl');
		$oModel = getModel('autoinstall');
		$oAdminModel = getAdminModel('autoinstall');
		// Resolve every requested package before installing the first one.
		$packages = explode(',', $package_srls);
		$selected = array();
		foreach($packages as $package_srl)
		{
			$package = $oModel->getPackage($package_srl);
			if(!$package || (string)$package->package_srl !== (string)$package_srl || trim($package->path) === '')
			{
				return new BaseObject(-1, 'msg_install_info_unavailable');
			}
			$selected[$package_srl] = $package;
		}
		$ftp_info = Context::getFTPInfo();
		if(!$_SESSION['ftp_password'])
		{
			$ftp_password = Context::get('ftp_password');
		}
		else
		{
			$ftp_password = $_SESSION['ftp_password'];
		}

		$isSftpSupported = function_exists('ssh2_sftp');
		foreach($packages as $package_srl)
		{
			$package = $selected[$package_srl];
			if($oAdminModel->checkUseDirectModuleInstall($package)->toBool())
			{
				$oModuleInstaller = new DirectModuleInstaller($package);
			}
			else if($ftp_info->sftp && $ftp_info->sftp == 'Y' && $isSftpSupported)
			{
				$oModuleInstaller = new SFTPModuleInstaller($package);
			}
			else if(function_exists('ftp_connect'))
			{
				$oModuleInstaller = new PHPFTPModuleInstaller($package);
			}
			else
			{
				$oModuleInstaller = new FTPModuleInstaller($package);
			}

			$oModuleInstaller->setServerUrl(_XE_DOWNLOAD_SERVER_);
			$oModuleInstaller->setPassword($ftp_password);
			$output = $oModuleInstaller->install();
			if(!$output->toBool())
			{
				return $output;
			}
		}

		$refresh = $this->_updateinfo();
		$this->setMessage($refresh->toBool() ? 'success_installed' : 'msg_installed_refresh_failed', 'update');

		if(Context::get('return_url'))
		{
			$this->setRedirectUrl(Context::get('return_url'));
		}
		else
		{
			$this->setRedirectUrl(preg_replace('/act=[^&]*/', 'act=dispAutoinstallAdminIndex', Context::get('error_return_url')));
		}
	}

	/**
	 * Update package informations using recieved data from server
	 *
	 * @param object $xmlDoc Recieved data
	 * @return BaseObject
	 */
	function updatePackages(&$xmlDoc)
	{
		if(!isset($xmlDoc->response->packages->item)) return new BaseObject();
		$items = $xmlDoc->response->packages->item;
		$db = DB::getInstance();
		$targets = array('package_srl', 'updatedate', 'latest_item_srl', 'path', 'version', 'category_srl', 'have_instance');
		foreach(is_array($items) ? $items : array($items) as $item)
		{
			$args = new stdClass();
			foreach($targets as $target)
			{
				if(isset($item->{$target}->body)) $args->{$target} = $item->{$target}->body;
			}
			$output = $db->executeQuery('autoinstall.getPackage', $args, NULL, 'master');
			if(!$output->toBool()) return $output;
			$query = 'autoinstall.updatePackage';
			if(!$output->data)
			{
				// A package can be reissued with the same unique path and a new number.
				$output = $db->executeQuery('autoinstall.getPackageSrlByPath', $args, NULL, 'master');
				if(!$output->toBool()) return $output;
				$query = $output->data ? 'autoinstall.updatePackageByPath' : 'autoinstall.insertPackage';
			}
			$output = executeQuery($query, $args);
			if(!$output->toBool()) return $output;
		}
		return new BaseObject();
	}

	/**
	 * Keep cached categories on incremental updates. Prune stale rows last.
	 *
	 * @param object $xmlDoc Parsed catalog response.
	 * @return BaseObject
	 */
	function updateCategory(&$xmlDoc)
	{
		if(!isset($xmlDoc->response->categorylist->item)) return new BaseObject();
		$items = $xmlDoc->response->categorylist->item;
		$db = DB::getInstance();
		$output = $db->executeQuery('autoinstall.getCategories', NULL, NULL, 'master_for_update');
		if(!$output->toBool()) return $output;
		$old = array();
		foreach(is_array($output->data) ? $output->data : array($output->data) as $row)
		{
			if($row) $old[$row->category_srl] = $row;
		}
		$insert = $update = array();
		$list_order = 0;
		foreach(is_array($items) ? $items : array($items) as $item)
		{
			$args = new stdClass();
			$id = $args->category_srl = $item->category_srl->body;
			$args->parent_srl = $item->parent_srl->body;
			$args->title = $item->title->body;
			$args->list_order = $list_order++;
			if(!isset($old[$id])) $insert[$id] = $args;
			elseif($old[$id]->title !== $args->title || $old[$id]->parent_srl != $args->parent_srl
				|| $old[$id]->list_order != $args->list_order) $update[$id] = $args;
			else unset($old[$id]);
		}

		// MyISAM cannot roll back. Insert new rows first and retain the previous values.
		$added = $changed = array();
		foreach($insert + $update as $id => $args)
		{
			$output = executeQuery(isset($insert[$id]) ? 'autoinstall.insertCategory' : 'autoinstall.updateCategory', $args);
			if(!$output->toBool()) break;
			if(isset($insert[$id])) $added[] = $id;
			else $changed[$id] = $old[$id];
		}
		$obsolete = array_diff_key($old, $update);
		if($output->toBool() && $obsolete) $output = $this->deleteCategories(array_keys($obsolete));
		if(!$output->toBool())
		{
			foreach($changed as $row)
			{
				$undo = executeQuery('autoinstall.updateCategory', $row);
				if(!$undo->toBool()) return $undo;
			}
			if($added)
			{
				$undo = $this->deleteCategories($added);
				if(!$undo->toBool()) return $undo;
			}
		}
		return $output;
	}

	/**
	 * @param int[]|string[] $ids Category IDs to remove.
	 * @return BaseObject
	 */
	private function deleteCategories($ids)
	{
		$args = new stdClass();
		$args->category_srls = $ids;
		return executeQuery('autoinstall.deleteStaleCategories', $args);
	}

	/**
	 * Uninstall package
	 *
	 * @return BaseObject
	 */
	function procAutoinstallAdminUninstallPackage()
	{
		$package_srl = Context::get('package_srl');

		$output = $this->uninstallPackageByPackageSrl($package_srl);
		if($output->toBool()==FALSE)
		{
			return $output;
		}

		if(Context::get('return_url'))
		{
			$this->setRedirectUrl(Context::get('return_url'));
		}
		else
		{
			$this->setRedirectUrl(getNotEncodedUrl('', 'module', 'admin', 'act', 'dispAutoinstallAdminInstalledPackages'));
		}
	}

	/**
	 * Uninstall package by package serial number
	 *
	 * @return BaseObject
	 */
	function uninstallPackageByPackageSrl($package_srl)
	{
		$oModel = getModel('autoinstall');
		$package = $oModel->getPackage($package_srl);

		return $this->_uninstallPackage($package);
	}

	/**
	 * Uninstall package by package path
	 *
	 * @return BaseObject
	 */
	function uninstallPackageByPath($path)
	{
		$package->path = $path;
		return $this->_uninstallPackage($package);
	}

	private function _uninstallPackage($package)
	{
		$path = $package->path;

		$oAdminModel = getAdminModel('autoinstall');

		if(!$_SESSION['ftp_password'])
		{
			$ftp_password = Context::get('ftp_password');
		}
		else
		{
			$ftp_password = $_SESSION['ftp_password'];
		}
		$ftp_info = Context::getFTPInfo();

		$isSftpSupported = function_exists('ssh2_sftp');
		if($oAdminModel->checkUseDirectModuleInstall($package)->toBool())
		{
			$oModuleInstaller = new DirectModuleInstaller($package);
		}
		else if($ftp_info->sftp && $ftp_info->sftp == 'Y' && $isSftpSupported)
		{
			$oModuleInstaller = new SFTPModuleInstaller($package);
		}
		else if(function_exists('ftp_connect'))
		{
			$oModuleInstaller = new PHPFTPModuleInstaller($package);
		}
		else
		{
			$oModuleInstaller = new FTPModuleInstaller($package);
		}

		$oModuleInstaller->setServerUrl(_XE_DOWNLOAD_SERVER_);

		$oModuleInstaller->setPassword($ftp_password);
		$output = $oModuleInstaller->uninstall();
		if(!$output->toBool())
		{
			return $output;
		}

		$refresh = $this->_updateinfo();
		$this->setMessage($refresh->toBool() ? 'success_deleted' : 'msg_deleted_refresh_failed', 'update');

		return new BaseObject();
	}

}
/* End of file autoinstall.admin.controller.php */
/* Location: ./modules/autoinstall/autoinstall.admin.controller.php */
