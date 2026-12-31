<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
require_once(_XE_PATH_.'modules/trash/model/TrashVO.php');
require_once(_XE_PATH_.'modules/trash/model/TrashRestore.php');
require_once(_XE_PATH_.'modules/trash/model/TrashCopies.php');

/**
 * trash class
 * trash the module's high class
 *
 * @author XEHub (developers@xpressengine.com)
 * @package /modules/trash
 * @version 0.1
 */
class trash extends ModuleObject
{
	/**
	 * Implement if additional tasks are necessary when installing
	 * @return BaseObject
	 */
	function moduleInstall()
	{
		return new BaseObject();
	}

	/**
	 * A method to check if successfully installed
	 * @return bool
	 */
	function checkUpdate()
	{
		//$oDB = &DB::getInstance();
		//$oModuleModel = getModel('module');

		return false;
	}

	/**
	 * Execute update
	 * @return BaseObject
	 */
	function moduleUpdate()
	{
		//$oDB = &DB::getInstance();
		//$oModuleModel = getModel('module');

		return new BaseObject(0,'success_updated');
	}

	/**
	 * Compare each ID and remover presence without changing the module cleanup order.
	 *
	 * @param bool[] $targets Remover presence by trash ID in descending ID order.
	 * @return string
	 */
	protected static function getEmptyTrashSnapshot($targets)
	{
		return sha1(serialize($targets));
	}
}
/* End of file trash.class.php */
/* Location: ./modules/trash/trash.class.php */
