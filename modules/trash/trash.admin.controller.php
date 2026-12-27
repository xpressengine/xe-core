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

		// Each item goes together with its data
		$output = $this->_relationDataDelete($isAll, $trashSrls);
		if(!$output->toBool()) return new BaseObject(-1, $output->message);

		$this->setMessage('success_deleted', 'info');

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'module', 'admin', 'act', 'dispTrashAdminList', 'origin_module', $originModule);
		$this->setRedirectUrl($returnUrl, $output);
	}

	/**
	 * Empty trash - private method
	 * It removes the items one by one, so that nobody can restore an item whose data is gone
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
			$count = 0;
			$errors = array();
			$is_locked = TrashRestore::canLock();
			$oCopies = new TrashCopies();
			if(!$oCopies->load()->toBool()) return new BaseObject(-1, 'fail_empty');
			foreach($output->data as $oTrashVO)
			{
				$output2 = $this->emptyItem($oTrashVO, $oCopies, $is_locked);
				if($output2->toBool())
				{
					$count++;
					continue;
				}
				$errors[] = Context::getLang($output2->getMessage());
				// An item which another request has taken does not keep the others back
				if(!$output2->get('is_unsure')) break;
			}
			if($errors) return $this->createPartialError('msg_emptied_partly', count($output->data), $count, $errors);
		}
		return new BaseObject(0, $lang->success_deleted);
	}

	/**
	 * Remove an item with its data, but keep the data if the post or the comment still needs it. No other request can restore the item meanwhile
	 * @param TrashVO $oTrashVO
	 * @param TrashCopies $oCopies
	 * @param bool $is_locked See TrashRestore::canLock()
	 * @return BaseObject
	 */
	private function emptyItem($oTrashVO, $oCopies, $is_locked)
	{
		//class file check
		$classPath = ModuleHandler::getModulePath($oTrashVO->getOriginModule());
		if(!is_dir(FileHandler::getRealPath($classPath))) return new BaseObject(-1, 'not exist restore module directory');

		$classFile = sprintf('%s%s.admin.controller.php', $classPath, $oTrashVO->getOriginModule());
		$classFile = FileHandler::getRealPath($classFile);
		if(!file_exists($classFile)) return new BaseObject(-1, 'not exist restore module class file');

		$oAdminController = getAdminController($oTrashVO->getOriginModule());
		if(!method_exists($oAdminController, 'emptyTrash')) return new BaseObject(-1, 'not exist restore method in module class file');

		$trash_srl = $oTrashVO->getTrashSrl();
		$db = DB::getInstance();
		$level = $db->getTransactionLevel();
		// Without locks the record has to be stored before anything is removed
		if($is_locked) $this->beginNested($db);
		$oItem = new TrashRestore();
		$output = $is_locked ? $oCopies->lock($trash_srl) : new BaseObject();
		if($output->toBool()) $output = $this->takeItem($oItem, $trash_srl, 'empty', $is_locked);
		else $output = new BaseObject(-1, 'fail_empty');
		if($output->toBool())
		{
			$output = $oCopies->check($trash_srl, $oItem, $is_locked);
			// Nothing has been removed yet
			if(!$output->toBool() && !$is_locked) $oItem->release();
		}
		if(!$output->toBool())
		{
			$this->rollbackTo($db, $level);
			$output->add('is_unsure', TRUE);
			return $output;
		}
		$is_shared = $output->get('is_shared');
		if(!$is_locked) $this->beginNested($db);

		$output = $is_shared ? new BaseObject() : $oAdminController->emptyTrash($oItem->getSource());
		if($output->toBool() && $db->getTransactionLevel() !== $level + 2) $output = new BaseObject(-1, 'fail_empty');
		if($output->toBool() && $is_locked) $output = $oItem->delete();
		if(!$output->toBool())
		{
			$this->rollbackTo($db, $level);
			if(!$is_locked) $oItem->stop($output);
			return $output;
		}
		$db->commit();
		$db->commit();

		return $is_locked ? $output : $oItem->delete();
	}

	/**
	 * @param TrashRestore $oItem
	 * @param int $trash_srl
	 * @param string $phase
	 * @param bool $is_locked TRUE inside a transaction which holds the lock of the item
	 * @return BaseObject See TrashRestore::take()
	 */
	private function takeItem($oItem, $trash_srl, $phase, $is_locked)
	{
		$output = $oItem->load($trash_srl, $is_locked ? 'master_for_update' : 'master');
		if($output->toBool()) return $oItem->take($phase, $is_locked, Context::get('restore_token'));

		// Another request has restored or emptied it
		if($output->get('is_missing')) return new BaseObject(-1, 'msg_restore_taken');
		return $phase === 'empty' ? new BaseObject(-1, 'fail_empty') : $output;
	}

	/**
	 * @param string $code Message with the number of the items and of the finished ones
	 * @param int $total
	 * @param int $count
	 * @param string[] $errors
	 * @return BaseObject
	 */
	private function createPartialError($code, $total, $count, $errors)
	{
		$message = implode(' ', array_unique($errors));
		if($count) $message = sprintf(Context::getLang($code), $total, $count) . ' ' . $message;
		return new BaseObject(-1, $message);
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
		if($errors) return $this->createPartialError('msg_restored_partly', count($ids), $count, $errors);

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
		$items = array();
		$is_locked = TrashRestore::canLock();
		if(!$is_locked)
		{
			$output = $this->takeSelection($db, $ids, $items, $is_locked);
			if(!$output->toBool()) return $output;
		}
		try
		{
			$this->beginNested($db);
			if($db->getTransactionLevel() !== $level + 2) return new BaseObject(-1, 'fail_restore');
			$output = $is_locked ? $this->takeSelection($db, $ids, $items, $is_locked) : new BaseObject();
			if($output->toBool()) $output = $this->restoreSelection($db, $items);
			if($output->toBool() && $is_locked && !$this->_emptyTrash($ids)) $output = new BaseObject(-1, 'fail_empty');
			if($output->toBool() && $db->getTransactionLevel() === $level + 2)
			{
				$db->commit();
				$db->commit();
			}
		}
		catch(Exception $e)
		{
			$this->rollbackTo($db, $level);
			throw $e;
		}
		catch(Throwable $e)
		{
			$this->rollbackTo($db, $level);
			throw $e;
		}

		if($db->getTransactionLevel() !== $level)
		{
			$this->rollbackTo($db, $level);
			if($output->toBool()) $output = new BaseObject(-1, 'fail_restore');
		}
		if($is_locked) return $output;

		// The records go last, so that an interrupted restore can go on
		// The database classes do not tell if a commit has failed
		if($output->toBool() && !$this->hasDocuments($items)) $output = new BaseObject(-1, 'fail_restore');
		if(!$output->toBool())
		{
			$this->stopItems($items, $output);
			return $output;
		}
		foreach($items as $item)
		{
			if(!$item->object->delete()->toBool()) return new BaseObject(-1, 'fail_empty');
		}
		return $output;
	}

	/**
	 * @param object[] $items See takeSelection()
	 * @return bool TRUE if all of the restored documents are in their table
	 */
	private function hasDocuments($items)
	{
		foreach($items as $item)
		{
			if($item->module === 'document' && !$item->object->isWritten()) return FALSE;
		}
		return TRUE;
	}

	/**
	 * If PHP ends in the middle, DB::close() commits a single transaction as it is, but not a nested one
	 * @param DB $db
	 * @return void
	 */
	private function beginNested($db)
	{
		$db->begin();
		$db->begin();
	}

	/**
	 * @param DB $db
	 * @param int $level Transaction depth before the item was restored or emptied.
	 * @return void
	 */
	private function rollbackTo($db, $level)
	{
		// A throwing hook may leave nested savepoints open.
		while(($current = $db->getTransactionLevel()) > $level)
		{
			$db->rollback();
			if($db->getTransactionLevel() >= $current) break;
		}
	}

	/**
	 * Recheck the complete selection on the writer before calling the first hook.
	 * @param DB $db
	 * @param int[]|string[] $ids Selected trash IDs in restore order.
	 * @param object[] $items It gets the module, the object and is_resumed of each item
	 * @param bool $is_locked TRUE inside the restore transaction. FALSE if the items cannot be locked
	 * @return BaseObject An error if any item is missing or another request has it. Then none is kept
	 */
	private function takeSelection($db, $ids, &$items, $is_locked)
	{
		$output = $this->getRestorableRows($db, $ids, $is_locked ? 'master_for_update' : 'master');
		if(!$output->toBool()) return $output;
		$rows = $output->get('rows');

		$errors = array();
		foreach($ids as $id)
		{
			$oItem = new TrashRestore();
			$output = $this->takeItem($oItem, $id, 'write', $is_locked);
			if($output->toBool())
			{
				$items[] = (object)array('module' => $rows[$id]->origin_module ? $rows[$id]->origin_module : 'document', 'object' => $oItem, 'is_resumed' => $output->get('is_resumed'));
				continue;
			}
			$errors[] = Context::getLang($output->getMessage());
			// Tell about all of them at once
			if(!$output->get('is_unsure')) break;
		}
		if(!$errors) return new BaseObject();

		if(!$is_locked) $this->stopItems($items, $output);
		return $this->createPartialError('msg_restored_partly', count($ids), 0, $errors);
	}

	/**
	 * Record that this request does not restore the items any more
	 * @param object[] $items See takeSelection()
	 * @param BaseObject $output
	 * @return void
	 */
	private function stopItems($items, $output)
	{
		foreach($items as $item)
		{
			// No request has written it
			if(!$item->is_resumed && empty($item->is_tried)) $item->object->reset();
			$item->object->stop($output);
		}
	}

	/**
	 * @param DB $db Connection holding the restore transaction.
	 * @param object[] $items See takeSelection()
	 * @return BaseObject An error if any item cannot be restored.
	 */
	private function restoreSelection($db, $items)
	{
		$level = $db->getTransactionLevel();
		foreach($items as $item)
		{
			$item->is_tried = TRUE;
			$output = $this->restoreItem($item);
			if(!$output->toBool()) return $output;
			if($db->getTransactionLevel() !== $level) return new BaseObject(-1, 'fail_restore');
		}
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
	 * @param object $item See takeSelection()
	 * @return BaseObject Restore result from the original module or a dispatch error.
	 */
	private function restoreItem($item)
	{
		$module = $item->module;
		$classPath = ModuleHandler::getModulePath($module);
		if(!is_dir(FileHandler::getRealPath($classPath))) return new BaseObject(-1, 'not exist restore module directory');

		$classFile = sprintf('%s%s.admin.controller.php', $classPath, $module);
		if(!file_exists(FileHandler::getRealPath($classFile))) return new BaseObject(-1, 'not exist restore module class file');

		$controller = getAdminController($module);
		if(!$controller || !method_exists($controller, 'restoreTrash')) return new BaseObject(-1, 'not exist restore method in module class file');

		$object = unserialize($item->object->getSource());
		return $controller->restoreTrash($object, $item->is_resumed);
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
