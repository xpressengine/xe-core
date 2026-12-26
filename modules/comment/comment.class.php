<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

require_once(_XE_PATH_ . 'modules/comment/comment.item.php');

/**
 * comment
 * comment module's high class
 *
 * @author XEHub (developers@xpressengine.com)
 * @package /modules/comment
 * @version 0.1
 */
class comment extends ModuleObject
{
	protected static $comment_count_read;

	/**
	 * Top-level writers lock the parent before their first consistent read.
	 *
	 * @param DB $oDB
	 * @return bool TRUE if the caller already had a transaction and may have an older read snapshot.
	 */
	protected function beginCommentWrite($oDB)
	{
		$has_outer_transaction = $oDB->transaction_started;
		$oDB->begin();
		return $has_outer_transaction;
	}

	/**
	 * Lock the parent before changing any comment or approval row.
	 *
	 * @param int|string $document_srl
	 * @param bool $allow_missing Allow removal of orphaned comments while the document is in the trash.
	 * @return BaseObject The document row may be absent on success when $allow_missing is TRUE.
	 */
	protected function lockCommentDocument($document_srl, $allow_missing = FALSE)
	{
		if(!(int)$document_srl) return new BaseObject(-1, 'msg_invalid_document');
		$args = (object) array('document_srl' => (int)$document_srl);
		$result = DB::getInstance()->executeQuery('document.getDocument', $args, array('document_srl', 'module_srl'), 'master_for_update');
		if($result->toBool() && !$allow_missing && !$result->data)
		{
			return new BaseObject(-1, 'msg_invalid_document');
		}
		return $result;
	}

	/**
	 * @param object $document Parent row locked by the caller.
	 * @param bool $current_read Use a locking read to avoid an older snapshot.
	 * @return int|null Null if the count could not be read.
	 */
	public static function countForLockedDocument($document, $current_read = TRUE)
	{
		$model = getModel('comment');
		$previous = self::$comment_count_read;
		// Keep the locked row available when an override delegates with one argument.
		self::$comment_count_read = array('document' => $document, 'current_read' => $current_read);
		try
		{
			$count = $model->getCommentCount($document->document_srl);
		}
		catch(Exception $exception)
		{
			$error = $exception;
		}
		catch(Error $exception)
		{
			$error = $exception;
		}
		self::$comment_count_read = $previous;
		if(isset($error)) throw $error;
		return $count;
	}

	/**
	 * @param object $document Parent row locked by the caller.
	 * @param string|null $last_updater Nickname recorded on insertion.
	 * @param bool $inserted Update the document order and last updater.
	 * @param bool $current_read Use a locking read to avoid an older snapshot.
	 * @return BaseObject
	 */
	protected function refreshCommentCount($document, $last_updater = NULL, $inserted = FALSE, $current_read = TRUE)
	{
		$count = self::countForLockedDocument($document, $current_read);
		if(!isset($count)) return new BaseObject(-1, 'msg_invalid_request');
		return getController('document')->updateCommentCount($document->document_srl, $count, $last_updater, $inserted);
	}

	/**
	 * Implemented if additional tasks are required when installing
	 * @return BaseObject
	 */
	function moduleInstall()
	{
		$oDB = DB::getInstance();

		// register the action forward (for using on the admin mode)
		$oModuleController = getController('module');

		$oDB->addIndex(
				"comments", "idx_module_list_order", array("module_srl", "list_order"), TRUE
		);

		// 2007. 10. 17 add a trigger to delete comments together with posting deleted
		$oModuleController->insertTrigger('document.deleteDocument', 'comment', 'controller', 'triggerDeleteDocumentComments', 'after');
		// 2007. 10. 17 add a trigger to delete all of comments together with module deleted
		$oModuleController->insertTrigger('module.deleteModule', 'comment', 'controller', 'triggerDeleteModuleComments', 'after');
		// 2008. 02. 22 add comment setting when a new module added
		$oModuleController->insertTrigger('module.dispAdditionSetup', 'comment', 'view', 'triggerDispCommentAdditionSetup', 'before');

		if(!is_dir('./files/cache/tmp'))
		{
			FileHandler::makeDir('./files/cache/tmp');
		}

		return new BaseObject();
	}

	/**
	 * Method to check if installation is succeeded
	 * @return bool
	 */
	function checkUpdate()
	{
		$oDB = DB::getInstance();
		$oModuleModel = getModel('module');
		$oModuleController = getController('module');
		$version_update_id = implode('.', array(__CLASS__, __XE_VERSION__, 'updated'));
		if($oModuleModel->needUpdate($version_update_id))
		{
			// 2007. 10. 17 add a trigger to delete comments together with posting deleted
			if(!$oModuleModel->getTrigger('document.deleteDocument', 'comment', 'controller', 'triggerDeleteDocumentComments', 'after'))
			{
				return TRUE;
			}
			// 2007. 10. 17 add a trigger to delete all of comments together with module deleted
			if(!$oModuleModel->getTrigger('module.deleteModule', 'comment', 'controller', 'triggerDeleteModuleComments', 'after'))
			{
				return TRUE;
			}
			// 2007. 10. 23 add a column for recommendation votes or notification of the comments
			if(!$oDB->isColumnExists("comments", "voted_count"))
			{
				return TRUE;
			}
			if(!$oDB->isColumnExists("comments", "notify_message"))
			{
				return TRUE;
			}
			// 2008. 02. 22 add comment setting when a new module added
			if(!$oModuleModel->getTrigger('module.dispAdditionSetup', 'comment', 'view', 'triggerDispCommentAdditionSetup', 'before'))
			{
				return TRUE;
			}
			// 2008. 05. 14 add a column for blamed count
			if(!$oDB->isColumnExists("comments", "blamed_count"))
			{
				return TRUE;
			}
			if(!$oDB->isColumnExists("comment_voted_log", "point"))
			{
				return TRUE;
			}

			if(!$oDB->isIndexExists("comments", "idx_module_list_order"))
			{
				return TRUE;
			}
			//2012. 02. 24 add comment published status column and index
			if(!$oDB->isColumnExists("comments", "status"))
			{
				return TRUE;
			}
			if(!$oDB->isIndexExists("comments", "idx_status"))
			{
				return TRUE;
			}

			// 2012. 08. 29 Add a trigger to copy additional setting when the module is copied 
			if(!$oModuleModel->getTrigger('module.procModuleAdminCopyModule', 'comment', 'controller', 'triggerCopyModule', 'after'))
			{
				return TRUE;
			}

			if(!$oDB->isIndexExists("comments", "idx_parent_srl"))
			{
				return TRUE;
			}

			$oModuleController->insertUpdatedLog($version_update_id);
		}

		return FALSE;
	}

	/**
	 * Execute update
	 * @return BaseObject
	 */
	function moduleUpdate()
	{
		$oDB = DB::getInstance();
		$oModuleModel = getModel('module');
		$oModuleController = getController('module');
		$version_update_id = implode('.', array(__CLASS__, __XE_VERSION__, 'updated'));
		if($oModuleModel->needUpdate($version_update_id))
		{
			// 2007. 10. 17 add a trigger to delete comments together with posting deleted
			if(!$oModuleModel->getTrigger('document.deleteDocument', 'comment', 'controller', 'triggerDeleteDocumentComments', 'after'))
			{
				$oModuleController->insertTrigger('document.deleteDocument', 'comment', 'controller', 'triggerDeleteDocumentComments', 'after');
			}
			// 2007. 10. 17 add a trigger to delete all of comments together with module deleted
			if(!$oModuleModel->getTrigger('module.deleteModule', 'comment', 'controller', 'triggerDeleteModuleComments', 'after'))
			{
				$oModuleController->insertTrigger('module.deleteModule', 'comment', 'controller', 'triggerDeleteModuleComments', 'after');
			}
			// 2007. 10. 23 add a column for recommendation votes or notification of the comments
			if(!$oDB->isColumnExists("comments", "voted_count"))
			{
				$oDB->addColumn("comments", "voted_count", "number", "11");
				$oDB->addIndex("comments", "idx_voted_count", array("voted_count"));
			}

			if(!$oDB->isColumnExists("comments", "notify_message"))
			{
				$oDB->addColumn("comments", "notify_message", "char", "1");
			}
			// 2008. 02. 22 add comment setting when a new module added
			if(!$oModuleModel->getTrigger('module.dispAdditionSetup', 'comment', 'view', 'triggerDispCommentAdditionSetup', 'before'))
			{
				$oModuleController->insertTrigger('module.dispAdditionSetup', 'comment', 'view', 'triggerDispCommentAdditionSetup', 'before');
			}
			// 2008. 05. 14 add a column for blamed count
			if(!$oDB->isColumnExists("comments", "blamed_count"))
			{
				$oDB->addColumn('comments', 'blamed_count', 'number', 11, 0, TRUE);
				$oDB->addIndex('comments', 'idx_blamed_count', array('blamed_count'));
			}
			if(!$oDB->isColumnExists("comment_voted_log", "point"))
			{
				$oDB->addColumn('comment_voted_log', 'point', 'number', 11, 0, TRUE);
			}

			if(!$oDB->isIndexExists("comments", "idx_module_list_order"))
			{
				$oDB->addIndex(
						"comments", "idx_module_list_order", array("module_srl", "list_order"), TRUE
				);
			}

			//2012. 02. 24 add comment published status column and index
			if(!$oDB->isColumnExists("comments", "status"))
			{
				$oDB->addColumn("comments", "status", "number", 1, 1, TRUE);
			}
			if(!$oDB->isIndexExists("comments", "idx_status"))
			{
				$oDB->addIndex(
						"comments", "idx_status", array("status", "comment_srl", "module_srl", "document_srl"), TRUE
				);
			}

			// 2012. 08. 29 Add a trigger to copy additional setting when the module is copied 
			if(!$oModuleModel->getTrigger('module.procModuleAdminCopyModule', 'comment', 'controller', 'triggerCopyModule', 'after'))
			{
				$oModuleController->insertTrigger('module.procModuleAdminCopyModule', 'comment', 'controller', 'triggerCopyModule', 'after');
			}

			if(!$oDB->isIndexExists("comments", "idx_parent_srl"))
			{
				$oDB->addIndex('comments', 'idx_parent_srl', array('parent_srl'));
			}

			$oModuleController->insertUpdatedLog($version_update_id);
		}

		return new BaseObject(0, 'success_updated');
	}

	/**
	 * Regenerate cache file
	 * @return void
	 */
	function recompileCache()
	{
		if(!is_dir('./files/cache/tmp'))
		{
			FileHandler::makeDir('./files/cache/tmp');
		}
	}

}
/* End of file comment.class.php */
/* Location: ./modules/comment/comment.class.php */
