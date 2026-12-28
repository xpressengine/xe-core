<?php
/* Copyright (C) XEHub <https://www.xehub.io> */
/**
 * trashAdminController class
 * trash admin the module's controller class
 *
 * @author XEHub (developers@xpressengine.com)
 * @package /modules/trash
 * @version 0.1
 */
class trashAdminController extends trash
{
	/**
	 * object insert to trash
	 * @param TrashVO $obj
	 * @return BaseObject
	 */
	function insertTrash($obj)
	{
		if(!Context::get('is_logged'))
		{
			return new BaseObject(-1, 'msg_not_permitted');
		}

		$logged_info = Context::get('logged_info');

		$oTrashVO = new TrashVO();
		$oTrashVO = &$obj;

		if(!$oTrashVO->getTrashSrl()) $oTrashVO->setTrashSrl(getNextSequence());
		if(!is_string($oTrashVO->getSerializedObject())) $oTrashVO->setSerializedObject(serialize($oTrashVO->getSerializedObject()));
		$oTrashVO->setIpaddress($_SERVER['REMOTE_ADDR']);
		$oTrashVO->setRemoverSrl($logged_info->member_srl);
		$oTrashVO->setRegdate(date('YmdHis'));

		return executeQuery('trash.insertTrash', $oTrashVO);
	}

	/**
	 * Empty trash
	 * @param array trashSrls
	 * @return BaseObject
	 */
	function procTrashAdminEmptyTrash()
	{
		global $lang;
		$isAll = Context::get('is_all');
		$originModule = Context::get('origin_module');
		$tmpTrashSrls = Context::get('cart');

		$trashSrls = array();
		if($isAll != 'true')
		{
			if(is_array($tmpTrashSrls)) $trashSrls = $tmpTrashSrls;
			else $trashSrls = explode('|@|', $tmpTrashSrls);
		}

		//module relation data delete...
		$output = $this->_relationDataDelete($isAll, $trashSrls);
		if(!$output->toBool()) return new BaseObject(-1, $output->message);

		if(!$this->_emptyTrash($trashSrls)) return new BaseObject(-1, $lang->fail_empty);

		$this->setMessage('success_deleted', 'info');

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'module', 'admin', 'act', 'dispTrashAdminList', 'origin_module', $originModule);
		$this->setRedirectUrl($returnUrl, $output);
	}

	/**
	 * Empty trash - private method
	 * @param string $isAll
	 * @param array trashSrls
	 * @return BaseObject
	 */
	function _relationDataDelete($isAll, &$trashSrls)
	{
		$oTrashModel = getModel('trash');
		if($isAll == 'true')
		{
			$output = $oTrashModel->getTrashAllList(array());
			if(!$output->toBool())
			{
				return new BaseObject(-1, $output->message);
			}

			if(!$output->data) return new BaseObject(-1, 'msg_not_selected_document');
			$targets = array();
			foreach($output->data as $value)
			{
				$trashSrls[] = $value->getTrashSrl();
				$targets[$value->getTrashSrl()] = $value->removerFound;
			}
			krsort($targets, SORT_NUMERIC);
			// Legacy callers without a preview may only empty the previously visible set.
			$snapshot = Context::get('trash_snapshot');
			if(($snapshot !== NULL || in_array(FALSE, $targets, TRUE)) && $snapshot !== self::getEmptyTrashSnapshot($targets))
			{
				// Do not restore the rejected snapshot over the next preview.
				Context::set('trash_snapshot', NULL);
				return new BaseObject(-1, 'msg_trash_changed');
			}
		}
		else
		{
			$output = $this->getSelectedTrash($trashSrls);
			if(!$output->toBool())
			{
				return new BaseObject(-1, $output->message);
			}
		}

		if(is_array($output->data))
		{
			foreach($output->data as $oTrashVO)
			{
				//class file check
				$classPath = ModuleHandler::getModulePath($oTrashVO->getOriginModule());
				if(!is_dir(FileHandler::getRealPath($classPath))) return new BaseObject(-1, 'not exist restore module directory');

				$classFile = sprintf('%s%s.admin.controller.php', $classPath, $oTrashVO->getOriginModule());
				$classFile = FileHandler::getRealPath($classFile);
				if(!file_exists($classFile)) return new BaseObject(-1, 'not exist restore module class file');

				$oAdminController = getAdminController($oTrashVO->getOriginModule());
				if(!method_exists($oAdminController, 'emptyTrash')) return new BaseObject(-1, 'not exist restore method in module class file');

				$output2 = $oAdminController->emptyTrash($oTrashVO->getSerializedObject());
				if(!$output2->toBool()) return new BaseObject(-1, $output2->message);
			}
		}
		return new BaseObject(0, $lang->success_deleted);
	}

	/**
	 * Restore content object
	 * @return void|BaseObject
	 */
	function procTrashAdminRestore()
	{
		$ids = Context::get('cart');
		if(!$ids || !is_array($ids)) return new BaseObject(-1, 'msg_not_selected_document');
		$ids = array_unique($ids);

		$db = DB::getInstance();
		$at_once = $ids;
		$by_step = array();
		// Steps cannot be committed inside a transaction of the caller
		if(!$db->getTransactionLevel())
		{
			$output = $this->getRestorableRows($db, $ids, 'master');
			if(!$output->toBool()) return $output;
			foreach($output->get('rows') as $id => $row)
			{
				$controller = getAdminController($row->origin_module ? $row->origin_module : 'document');
				if($this->canRestoreByStep($controller)) $by_step[$id] = $controller;
			}
			$at_once = array_diff($ids, array_keys($by_step));
		}

		if($at_once)
		{
			$output = $this->restoreAtOnce($db, $at_once);
			if(!$output->toBool()) return $output;
		}

		$count = count($at_once);
		$errors = array();
		foreach($ids as $id)
		{
			if(!isset($by_step[$id])) continue;
			$output = $by_step[$id]->restoreTrashItem($id, Context::get('restore_token'));
			if($output->toBool())
			{
				$count++;
				continue;
			}
			$errors[] = Context::getLang($output->getMessage());
			// An item which the administrator has to check does not keep the others back
			if(!$output->get('is_unsure')) break;
		}
		if($errors)
		{
			$message = implode(' ', array_unique($errors));
			if($count) $message = sprintf(Context::getLang('msg_restored_partly'), count($ids), $count) . ' ' . $message;
			return new BaseObject(-1, $message);
		}

		$this->setMessage('success_restore', 'info');

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'module', 'admin', 'act', 'dispTrashAdminList');
		$this->setRedirectUrl($returnUrl);
	}

	/**
	 * @param object $controller
	 * @return bool FALSE if a module which extends the controller has only its own restoreTrash()
	 */
	private function canRestoreByStep($controller)
	{
		if(!$controller || !method_exists($controller, 'restoreTrashItem')) return FALSE;
		if(!method_exists($controller, 'restoreTrash')) return TRUE;

		$by_step = new ReflectionMethod($controller, 'restoreTrashItem');
		$at_once = new ReflectionMethod($controller, 'restoreTrash');
		return $by_step->class === $at_once->class || is_subclass_of($by_step->class, $at_once->class);
	}

	/**
	 * Restore the items in one transaction
	 * @param DB $db
	 * @param int[]|string[] $ids
	 * @return BaseObject
	 */
	private function restoreAtOnce($db, $ids)
	{
		$level = $db->getTransactionLevel();
		try
		{
			$db->begin();
			if($db->getTransactionLevel() !== $level + 1) return new BaseObject(-1, 'fail_restore');
			$output = $this->restoreSelection($db, $ids);
			if($output->toBool() && $db->getTransactionLevel() === $level + 1)
			{
				$db->commit();
			}
		}
		catch(Exception $e)
		{
			$this->rollbackRestore($db, $level);
			throw $e;
		}
		catch(Throwable $e)
		{
			$this->rollbackRestore($db, $level);
			throw $e;
		}

		if($db->getTransactionLevel() !== $level)
		{
			$this->rollbackRestore($db, $level);
			if($output->toBool()) return new BaseObject(-1, 'fail_restore');
		}
		return $output;
	}

	/**
	 * @param DB $db
	 * @param int $level Transaction depth before the restore began.
	 * @return void
	 */
	private function rollbackRestore($db, $level)
	{
		// A throwing restore hook may leave nested savepoints open.
		while(($current = $db->getTransactionLevel()) > $level)
		{
			$db->rollback();
			if($db->getTransactionLevel() >= $current) break;
		}
	}

	/**
	 * @param DB $db Connection holding the restore transaction.
	 * @param int[]|string[] $ids Selected trash IDs in restore order.
	 * @return BaseObject An error if any item is missing or cannot be restored or removed from the trash.
	 */
	private function restoreSelection($db, $ids)
	{
		// Recheck the complete selection on the writer before calling the first hook.
		$output = $this->getRestorableRows($db, $ids, 'master_for_update');
		if(!$output->toBool()) return $output;
		$rows = $output->get('rows');

		$level = $db->getTransactionLevel();
		foreach($ids as $id)
		{
			$output = $this->restoreItem($rows[$id]);
			if(!$output->toBool()) return $output;
			if($db->getTransactionLevel() !== $level) return new BaseObject(-1, 'fail_restore');
		}
		if(!$this->_emptyTrash($ids)) return new BaseObject(-1, 'fail_empty');
		return new BaseObject();
	}

	/**
	 * @param DB $db
	 * @param int[]|string[] $ids
	 * @param string $type master or master_for_update
	 * @return BaseObject It has the rows by trash_srl. An error if any item is missing or the member does not manage its module
	 */
	private function getRestorableRows($db, $ids, $type)
	{
		$args = new stdClass();
		$args->trashSrls = $ids;
		$output = $db->executeQuery('trash.getSelectedTrash', $args, NULL, $type);
		if(!$output->toBool()) return $output;
		$rows = array();
		foreach(is_array($output->data) ? $output->data : array($output->data) as $row)
		{
			if($row) $rows[$row->trash_srl] = $row;
		}
		if(array_diff($ids, array_keys($rows))) return new BaseObject(-1, 'msg_invalid_request');

		$oModuleModel = getModel('module');
		foreach($rows as $row)
		{
			$object = (object)unserialize($row->serialized_object);
			if(!$oModuleModel->isModuleManager((int)$object->module_srl)) return new BaseObject(-1, 'msg_not_permitted');
		}

		$output = new BaseObject();
		$output->add('rows', $rows);
		return $output;
	}

	/**
	 * @param object $row Trash row with its serialized content.
	 * @return BaseObject Restore result from the original module or a dispatch error.
	 */
	private function restoreItem($row)
	{
		$module = $row->origin_module ? $row->origin_module : 'document';
		$classPath = ModuleHandler::getModulePath($module);
		if(!is_dir(FileHandler::getRealPath($classPath))) return new BaseObject(-1, 'not exist restore module directory');

		$classFile = sprintf('%s%s.admin.controller.php', $classPath, $module);
		if(!file_exists(FileHandler::getRealPath($classFile))) return new BaseObject(-1, 'not exist restore module class file');

		$controller = getAdminController($module);
		if(!$controller || !method_exists($controller, 'restoreTrash')) return new BaseObject(-1, 'not exist restore method in module class file');

		$object = unserialize($row->serialized_object);
		return $controller->restoreTrash($object);
	}

	/**
	 * @param string[] $ids Trash IDs from the request.
	 * @return BaseObject Contains the selected TrashVO objects on success. Missing IDs fail the entire selection.
	 */
	private function getSelectedTrash($ids)
	{
		$ids = array_unique($ids);
		if(!$ids || in_array('', $ids, TRUE)) return new BaseObject(-1, 'msg_not_selected_document');
		$args = new stdClass();
		$args->trashSrl = $ids;
		$args->page = 1;
		$args->list_count = count($ids);
		$model = getModel('trash');
		$output = DB::getInstance()->executeQuery('trash.getTrashList', $args, NULL, 'master');
		if(!$output->toBool()) return $output;
		if(is_object($output->data)) $output->data = array($output->data);
		$found = array();
		foreach((array)$output->data as $key => $row)
		{
			$item = new TrashVO();
			$model->_setTrashObject($item, $row);
			$output->data[$key] = $item;
			$found[] = $item->getTrashSrl();
		}
		if(array_diff($ids, $found)) return new BaseObject(-1, 'msg_invalid_request');
		return $output;
	}

	/**
	 * Set trash list to Context
	 * @return void|BaseObject
	 */
	function procTrashAdminGetList()
	{
		if(!Context::get('is_logged')) return new BaseObject(-1,'msg_not_permitted');
		$trashSrls = Context::get('trash_srls');
		if($trashSrls)
		{
			$output = $this->getSelectedTrash(explode(',', $trashSrls));
			if(!$output->toBool()) return $output;
			$trashList = $output->data;
		}
		else
		{
			global $lang;
			$trashList = array();
			$this->setMessage($lang->no_documents);
		}

		$oSecurity = new Security($trashList);
		$oSecurity->encodeHTML('..');
		$this->add('trash_list', $trashList);
	}

	/**
	 * empty trash
	 * @param array trashSrls
	 * @return bool
	 */
	function _emptyTrash($trashSrls)
	{
		if(!is_array($trashSrls)) return false;
		$args = new stdClass();
		$args->trashSrls = $trashSrls;
		$output = executeQuery('trash.deleteTrash', $args);
		if(!$output->toBool()) return false;

		return true;
	}
}
/* End of file trash.admin.controller.php */
/* Location: ./modules/trash/trash.admin.controller.php */
