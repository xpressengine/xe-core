<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
/**
 * trashModel class
 * trash the module's model class
 *
 * @author XEHub (developers@xpressengine.com)
 * @package /modules/trash
 * @version 0.1
 */
class trashModel extends trash
{
	/**
	 * Get one trash object
	 * @param int $trashSrl
	 * @pram array $columnList
	 * @return TrashVO
	 */
	function getTrash($trashSrl, $columnList = array())
	{
		$oTrashVO = new TrashVO();
		if(!$trashSrl) return $oTrashVO;

		$args = new stdClass();
		$args->trashSrl = $trashSrl;
		$output = DB::getInstance()->executeQuery('trash.getTrash', $args, $columnList, 'master');

		$this->_setTrashObject($oTrashVO, $output->data);
		$output->data = $oTrashVO;

		return $output;
	}

	/**
	 * Get TrashVO list
	 * @param object $args
	 * @param array $columnList
	 * @return object
	 */
	function getTrashList($args, $columnList = array())
	{
		$output = DB::getInstance()->executeQuery('trash.getTrashList', $args, $columnList, 'master');
		if(is_object($output->data)) $output->data = array($output->data);

		if(is_array($output->data))
		{
			foreach($output->data AS $key=>$value)
			{
				$oTrashVO = new TrashVO();
				$this->_setTrashObject($oTrashVO, $value);
				$output->data[$key] = $oTrashVO;
			}
		}
		return $output;
	}

	/**
	 * Compare the displayed page with the IDs used to confirm permanent deletion.
	 *
	 * @param BaseObject|null $list Displayed rows, if requested.
	 * @param int $pageSize Number of displayed items per page.
	 * @return BaseObject No confirmation data if the displayed page has changed.
	 */
	public function getEmptyPreview($list = NULL, $pageSize = 30)
	{
		$output = DB::getInstance()->executeQuery('trash.getTrashAllList', array(), array('T.trash_srl', 'M.member_srl'), 'master');
		if(!$output->toBool()) return $output;
		if(is_object($output->data)) $output->data = array($output->data);

		$targets = array();
		$missing = 0;
		foreach((array)$output->data as $row)
		{
			$targets[$row->trash_srl] = isset($row->member_srl);
			if(!isset($row->member_srl)) $missing++;
		}
		$output->data = NULL;
		// Match the descending order of getTrashList without fetching all item bodies.
		krsort($targets, SORT_NUMERIC);
		if($list)
		{
			$page = array();
			foreach((array)$list->data as $item)
			{
				$page[$item->getTrashSrl()] = $item->removerFound;
			}
			$offset = (max(1, $list->page) - 1) * $pageSize;
			if(count($targets) != $list->total_count || $page !== array_slice($targets, $offset, $pageSize, TRUE)) return $output;
		}
		$output->data = array('count' => count($targets), 'missing' => $missing, 'snapshot' => self::getEmptyTrashSnapshot($targets));
		return $output;
	}

	/**
	 * Get TrashVO all list
	 * @param object $args
	 * @param array $columnList
	 * @return object
	 */
	function getTrashAllList($args, $columnList = array())
	{
		$output = DB::getInstance()->executeQuery('trash.getTrashAllList', $args, $columnList, 'master');
		if(is_object($output->data)) $output->data = array($output->data);

		if(is_array($output->data))
		{
			foreach($output->data AS $key=>$value)
			{
				$oTrashVO = new TrashVO();
				$this->_setTrashObject($oTrashVO, $value);
				$output->data[$key] = $oTrashVO;
			}
		}
		return $output;
	}

	/**
	 * Set trash object from std object
	 * @param TrashVO $oTrashVO
	 * @param object $stdObject
	 * @return void
	 */
	function _setTrashObject(&$oTrashVO, $stdObject)
	{
		$oTrashVO->setTrashSrl($stdObject->trash_srl);
		$oTrashVO->setTitle($stdObject->title);
		$oTrashVO->setOriginModule($stdObject->origin_module);
		$oTrashVO->setSerializedObject($stdObject->serialized_object);
		$oTrashVO->setUnserializedObject($stdObject->serialized_object);
		$oTrashVO->setDescription($stdObject->description);
		$oTrashVO->setIpaddress($stdObject->ipaddress);
		$oTrashVO->setRemoverSrl($stdObject->remover_srl);
		$oTrashVO->removerFound = isset($stdObject->member_srl);
		$oTrashVO->setUserId($stdObject->user_id);
		$oTrashVO->setNickName($stdObject->nick_name);
		$oTrashVO->setRegdate($stdObject->regdate);
	}
}
/* End of file trash.model.php */
/* Location: ./modules/trash/trash.model.php */
