<?php
/* Copyright (C) XEHub <https://www.xehub.io> */

/**
 * commentAdminController class
 * admin controller class of the comment module
 *
 * @author XEHub (developers@xpressengine.com)
 * @package /modules/comment
 * @version 0.1
 */
class commentAdminController extends comment
{

	/**
	 * Initialization
	 * @return void
	 */
	function init()
	{

	}

	/**
	 * Modify comment(s) status to publish/unpublish if calling module is using Comment Approval System
	 * @return void
	 */
	function procCommentAdminChangePublishedStatusChecked()
	{
		$output = $this->procCommentAdminChangeStatus();
		if($output && !$output->toBool()) return $output;

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'module', 'admin', 'act', 'dispCommentAdminList', 'search_keyword', '');
		$this->setRedirectUrl($returnUrl);
	}

	/**
	 * Lock documents in order and recount before committing. The caller sends notifications afterwards.
	 *
	 * @param int[]|string[] $comment_srl_list Selected comment IDs.
	 * @param int|string $will_publish Publication status (1 or 0).
	 * @return BaseObject
	 */
	private function updatePublishedComments($comment_srl_list, $will_publish)
	{
		$oDB = DB::getInstance();
		$args = new stdClass();
		$args->comment_srls = implode(',', $comment_srl_list);
		$output = $oDB->executeQuery('comment.getComments', $args, array('comment_srl', 'document_srl'), 'master');
		if(!$output->toBool()) return $output;
		$comments = is_object($output->data) ? array($output->data) : $output->data;
		if(!$comments || count($comments) !== count(array_unique($comment_srl_list)))
		{
			return new BaseObject(-1, 'msg_invalid_request');
		}
		$documents = array();
		foreach($comments as $comment) $documents[$comment->document_srl] = NULL;
		ksort($documents, SORT_NUMERIC);

		$current_read = $this->beginCommentWrite($oDB);
		foreach($documents as $document_srl => $document)
		{
			// Comments remain available for moderation while their document is in trash.
			$lock = $this->lockCommentDocument($document_srl, TRUE);
			if(!$lock->toBool())
			{
				$oDB->rollback();
				return $lock;
			}
			$documents[$document_srl] = $lock->data;
		}

		$args = new stdClass();
		$args->status = $will_publish;
		$args->comment_srls_list = $comment_srl_list;
		$output = executeQuery('comment.updatePublishedStatus', $args);
		if(!$output->toBool())
		{
			$oDB->rollback();
			return $output;
		}
		foreach($documents as $document)
		{
			if(!$document) continue;
			$output = $this->refreshCommentCount($document, NULL, FALSE, $current_read);
			if(!$output->toBool())
			{
				$oDB->rollback();
				return $output;
			}
		}
		$oDB->commit();
		return $output;
	}

	/**
	 * Change comment status
	 * @return void|object
	 */
	function procCommentAdminChangeStatus()
	{
		$will_publish = Context::get('will_publish');

		// Error display if none is selected
		$cart = Context::get('cart');
		if(!$cart)
		{
			return $this->stop('msg_cart_is_null');
		}
		if(!is_array($cart))
		{
			$comment_srl_list = explode('|@|', $cart);
		}
		else
		{
			$comment_srl_list = $cart;
		}

		$output = $this->updatePublishedComments($comment_srl_list, $will_publish);
		if(!$output->toBool())
		{
			return $output;
		}
		else
		{
			$updated_documents_arr = array();
			// create the model object of the document
			$oDocumentModel = getModel('document');
			// create the comment model object
			$oCommentModel = getModel('comment');
			//get admin info
			$logged_info = Context::get('logged_info');
			//$oMemberModule = getModel("member");
			//$logged_info = $oMemberModule->getMemberInfoByMemberSrl($logged_member_srl);
			$new_status = ($will_publish) ? "published" : "unpublished";
			foreach($comment_srl_list as $comment_srl)
			{
				// check if comment already exists
				$comment = $oCommentModel->getComment($comment_srl);
				if($comment->comment_srl != $comment_srl)
				{
					return new BaseObject(-1, 'msg_invalid_request');
				}
				$document_srl = $comment->document_srl;
				if(!in_array($document_srl, $updated_documents_arr))
				{
					$updated_documents_arr[] = $document_srl;
					$oDocument = $oDocumentModel->getDocument($document_srl);
					if(!$oDocument->isExists()) continue;
					$author_email = $oDocument->variables['email_address'];

					$oModuleModel = getModel("module");
					$module_info = $oModuleModel->getModuleInfoByModuleSrl($comment->module_srl);
					$already_sent = array();

					// send email to comment's author, all admins and thread(document) subscribers - START
					// -------------------------------------------------------
					$oMail = new Mail();
					$mail_title = "[XE - " . $module_info->mid . "] comment(s) status changed to " . $new_status . " on document: \"" . $oDocument->getTitleText() . "\"";
					$oMail->setTitle($mail_title);
					$mail_content = "
						The comment #" . $comment_srl . " on document \"" . $oDocument->getTitleText() . "\" has been " . $new_status . " by admin of <strong><i>" . strtoupper($module_info->mid) . "</i></strong> module.
						<br />
						<br />Comment content:
						" . $comment->content . "
						<br />
						";
					$oMail->setContent($mail_content);
					$oMail->setSender($logged_info->user_name, $logged_info->email_address);

					$document_author_email = $oDocument->variables['email_address'];

					//mail to author of thread - START
					/**
				 	 * @todo Removed code send email to document author.
					*/
					/*
					if($document_author_email != $comment->email_address && $logged_info->email_address != $document_author_email)
					{
						$oMail->setReceiptor($document_author_email, $document_author_email);
						$oMail->send();
						$already_sent[] = $document_author_email;
					}
					*/
					//mail to author of thread - STOP
					//mail to all emails set for administrators - START
					if($module_info->admin_mail)
					{
						$target_mail = explode(',', $module_info->admin_mail);
						for($i = 0; $i < count($target_mail); $i++)
						{
							$email_address = trim($target_mail[$i]);
							if(!$email_address)
							{
								continue;
							}
							if($author_email != $email_address)
							{
								$oMail->setReceiptor($email_address, $email_address);
								$oMail->send();
							}
						}
					}
					//mail to all emails set for administrators - STOP
				}
				// ----------------------------------------------------------
				// send email to comment's author, all admins and thread(document) subscribers - STOP
			}
			// call a trigger for calling "send mail to subscribers" (for moment just for forum)
			ModuleHandler::triggerCall("comment.procCommentAdminChangeStatus", "after", $comment_srl_list);
		}

		// for message send - start
		$message_content = Context::get('message_content');
		if($message_content)
		{
			$message_content = nl2br($message_content);
		}

		if($message_content)
		{
			$this->_sendMessageForComment($message_content, $comment_srl_list);
		}
		// for message send - end
	}

	/**
	 * Delete the selected comment from the administrator page
	 * @return void
	 */
	function procCommentAdminDeleteChecked()
	{
		$isTrash = Context::get('is_trash') == 'true';

		// Error display if none is selected
		$cart = Context::get('cart');
		if(!$cart)
		{
			return $this->stop('msg_cart_is_null');
		}
		if(!is_array($cart))
		{
			$comment_srl_list = explode('|@|', $cart);
		}
		else
		{
			$comment_srl_list = $cart;
		}
		$comment_count = count($comment_srl_list);
		if(!$comment_count)
		{
			return $this->stop('msg_cart_is_null');
		}

		// check and process the same IDs
		$comment_srl_list = array_map('intval', $comment_srl_list);
		$oCommentModel = getModel('comment');
		foreach($comment_srl_list as $comment_srl)
		{
			if($comment_srl && !$oCommentModel->getComment($comment_srl)->isManager())
			{
				return $this->stop('msg_not_permitted');
			}
		}

		$oCommentController = getController('comment');
		// begin transaction
		$oDB = DB::getInstance();
		$oDB->begin();

		// for message send - start
		$message_content = Context::get('message_content');
		if($message_content)
		{
			$message_content = nl2br($message_content);
		}

		if($message_content)
		{
			$this->_sendMessageForComment($message_content, $comment_srl_list);
		}
		// for message send - end
		// comment into trash
		if($isTrash)
		{
			$output = $this->_moveCommentToTrash($comment_srl_list, $oCommentController, $oDB, $message_content);
			if(!$output->toBool())
			{
				return new BaseObject(-1, 'msg_error_occured');
			}
		}

		$deleted_count = 0;
		// Delete the comment posting
		for($i = 0; $i < $comment_count; $i++)
		{
			$comment_srl = trim($comment_srl_list[$i]);
			if(!$comment_srl)
			{
				continue;
			}

			$output = $oCommentController->deleteComment($comment_srl, TRUE, $isTrash);
			if(!$output->toBool())
			{
				$oDB->rollback();
				return $output;
			}

			$deleted_count++;
		}

		$oDB->commit();

		$msgCode = '';
		if($isTrash)
		{
			$msgCode = 'success_trashed';
		}
		else
		{
			$msgCode = 'success_deleted';
		}
		//$this->setMessage( sprintf(Context::getLang('msg_checked_comment_is_deleted'), $deleted_count) );
		$this->setMessage($msgCode, 'info');

		//set url params
		$search_keyword = Context::get('search_keyword');
		$search_target = Context::get('search_target');
		$page = Context::get('page');

		$returnUrl = Context::get('success_return_url') ? Context::get('success_return_url') : getNotEncodedUrl('', 'module', 'admin', 'act', 'dispCommentAdminList', 'search_keyword', $search_keyword, 'search_target', $search_target, 'page', $page);
		$this->setRedirectUrl($returnUrl);
	}

	private function _sendMessageForComment($message_content, $comment_srl_list)
	{
		$oCommunicationController = getController('communication');
		$oCommentModel = getModel('comment');

		$logged_info = Context::get('logged_info');

		$title = cut_str($message_content, 10, '...');
		$sender_member_srl = $logged_info->member_srl;

		$comment_count = count($comment_srl_list);
		for($i = 0; $i < $comment_count; $i++)
		{
			$comment_srl = $comment_srl_list[$i];
			$oComment = $oCommentModel->getComment($comment_srl);

			if(!$oComment->get('member_srl') || $oComment->get('member_srl') == $sender_member_srl)
			{
				continue;
			}

			$content = sprintf("<div>%s</div><hr /><div style=\"font-weight:bold\">%s</div>", $message_content, $oComment->getContentText(20));

			$oCommunicationController->sendMessage($sender_member_srl, $oComment->get('member_srl'), $title, $content, FALSE);
		}
	}

	/**
	 * Keep the comments in the trash. The caller deletes them only if it succeeds
	 * @return object
	 */
	function _moveCommentToTrash($commentSrlList, &$oCommentController, &$oDB, $message_content = NULL)
	{
		require_once(_XE_PATH_ . 'modules/trash/model/TrashVO.php');

		if(is_array($commentSrlList))
		{
			$logged_info = Context::get('logged_info');
			$oCommentModel = getModel('comment');
			$commentItemList = (array)$oCommentModel->getComments($commentSrlList);
			if(count($commentItemList) < count(array_unique(array_filter($commentSrlList))))
			{
				$oDB->rollback();
				return new BaseObject(-1, 'msg_invalid_request');
			}
			$oTrashAdminController = getAdminController('trash');

			foreach($commentItemList AS $key => $oComment)
			{
				$oTrashVO = new TrashVO();
				$oTrashVO->setTrashSrl(getNextSequence());
				// The column has 250 characters, and a database in strict mode refuses a longer one. The whole content is in the serialized object
				$title = trim(strip_tags($oComment->variables['content']));
				if(preg_match('/^.{250}(?=.)/us', $title, $matches)) $title = $matches[0];
				$oTrashVO->setTitle($title);
				$oTrashVO->setOriginModule('comment');
				$oTrashVO->setSerializedObject(serialize($oComment->variables));
				$oTrashVO->setDescription($message_content);

				$output = $oTrashAdminController->insertTrash($oTrashVO);
				if(!$output->toBool())
				{
					$oDB->rollback();
					return $output;
				}
			}
		}

		return new BaseObject();
	}

	/**
	  * @fn procCommentAdminMoveToTrash
	  * @brief move a comment to trash
	  * @see commentModel::getCommentMenu
	  */
	function procCommentAdminMoveToTrash()
	{
		$comment_srl = (int) Context::get('comment_srl');
		$oCommentModel = getModel('comment');
		$oCommentController = getController('comment');
		$oComment = $oCommentModel->getComment($comment_srl, false);

		if(!$oComment->isManager()) return $this->stop('msg_not_permitted');

		$output = $oCommentController->moveCommentToTrash($comment_srl);
		if(!$output->toBool()) return new BaseObject(-1, 'msg_error_occured');

		$returnUrl = Context::get('cur_url');
		$this->add('redirect_url', $returnUrl);
	}

	/**
	 * Cancel the blacklist of abused comments reported by other users
	 * @return void|object
	 */
	function procCommentAdminCancelDeclare()
	{
		$comment_srl = trim(Context::get('comment_srl'));

		if($comment_srl)
		{
			$args = new stdClass();
			$args->comment_srl = $comment_srl;
			$output = executeQuery('comment.deleteDeclaredComments', $args);
			if(!$output->toBool())
			{
				return $output;
			}
		}
	}

	/**
	 * Comment add to _SESSION
	 * @return void
	 */
	function procCommentAdminAddCart()
	{
		$comment_srl = (int) Context::get('comment_srl');

		$oCommentModel = getModel('comment');
		$columnList = array('comment_srl');
		$commentSrlList = array($comment_srl);

		$output = $oCommentModel->getComments($commentSrlList);

		if(is_array($output))
		{
			foreach($output AS $key => $value)
			{
				if($_SESSION['comment_management'][$key])
				{
					unset($_SESSION['comment_management'][$key]);
				}
				else
				{
					$_SESSION['comment_management'][$key] = TRUE;
				}
			}
		}
	}

	/**
	 * Delete all comments of the specific module
	 * @return object
	 */
	function deleteModuleComments($module_srl)
	{
		$args = new stdClass();
		$args->module_srl = $module_srl;
		$output = executeQuery('comment.deleteModuleComments', $args);
		if(!$output->toBool())
		{
			return $output;
		}

		$output = executeQuery('comment.deleteModuleCommentsList', $args);

		//remove from cache
		$oCacheHandler = CacheHandler::getInstance('object');
		if($oCacheHandler->isSupport())
		{
			// Invalidate newest comments. Per document cache is invalidated inside document admin controller.
			$oCacheHandler->invalidateGroupKey('newestCommentsList');
		}
		return $output;
	}

	/**
	 * Restore a comment at once, inside the transaction of the caller if there is one. The caller removes the copy in the trash
	 * If it fails, tables without transactions keep what the triggers have done. restoreTrashItem() can go on from there
	 * @param object $originObject
	 * @return object
	 */
	function restoreTrash($originObject)
	{
		if(is_array($originObject))
		{
			$originObject = (object) $originObject;
		}

		$output = $this->_getCommentOnMaster($originObject->comment_srl);
		if(!$output->toBool()) return $output;
		if($output->data) return new BaseObject(-1, 'msg_comment_exists');

		$obj = $this->_createRestoredComment($originObject);
		if(!$obj) return new BaseObject(-1, 'msg_invalid_document');

		$output = ModuleHandler::triggerCall('comment.insertComment', 'before', $obj);
		if(!$output->toBool()) return $output;

		$oDB = DB::getInstance();
		$oDB->begin();
		$output = getController('comment')->restoreComment($obj);
		if($output->toBool()) $output = ModuleHandler::triggerCall('comment.insertComment', 'after', $obj);
		if(!$output->toBool())
		{
			$oDB->rollback();
			return $output;
		}
		$oDB->commit();

		$output->add('comment_srl', $obj->comment_srl);
		return $output;
	}

	/**
	 * Restore a comment step by step and remove its copy in the trash, called by trash module outside of any transaction
	 * If a step fails, the next call for the same item goes on from there
	 * @param int $trash_srl
	 * @param string $token See TrashRestore::resume()
	 * @return object
	 */
	function restoreTrashItem($trash_srl, $token = '')
	{
		require_once(_XE_PATH_ . 'modules/trash/model/TrashRestore.php');

		$oRestore = new TrashRestore();
		$output = $oRestore->load($trash_srl);
		if(!$output->toBool()) return $output;
		$origin = $oRestore->getOrigin();
		if(!isset($origin->comment_srl)) return new BaseObject(-1, 'fail_restore');

		$written = $this->_getCommentOnMaster($origin->comment_srl);
		if(!$written->toBool()) return $oRestore->createError($written);
		if($written->data)
		{
			// Without a mark it is not known who has written it, for example after a move to the trash which stopped halfway
			$obj = $oRestore->getObject();
			if($oRestore->getPhase() === 'before' || $written->data->document_srl != $obj->document_srl || $written->data->regdate != $obj->regdate)
			{
				return new BaseObject(-1, 'msg_comment_exists');
			}
		}

		$output = $oRestore->resume($token);
		if(!$output->toBool()) return $output;
		// It was restored and has been deleted since then
		if(!$written->data && $oRestore->getPhase() === 'after') $oRestore->reset();

		$obj = $oRestore->getObject();
		if(!$obj) $obj = $this->_createRestoredComment($origin);
		if(!$obj) return new BaseObject(-1, 'msg_invalid_document');

		$is_resumed = $oRestore->getPhase() === 'write';
		if($oRestore->getPhase() === 'before')
		{
			$output = $oRestore->callTriggers('comment.insertComment', 'before', $obj);
			if(!$output->toBool()) return $output;
		}

		if($oRestore->getPhase() !== 'after')
		{
			// Only one request gets past this
			$output = $oRestore->setPhase('write', $obj);
			if(!$output->toBool()) return $output;
			$output = getController('comment')->restoreComment($obj, $is_resumed);
			// The database classes do not tell if a commit has failed
			if($output->toBool()) $output = $written = $this->_getCommentOnMaster($origin->comment_srl);
			if($output->toBool() && !$output->data) $output = new BaseObject(-1, 'fail_restore');
			if(!$output->toBool()) return $oRestore->stop($output);
			$output = $oRestore->setPhase('after', $obj);
			if(!$output->toBool()) return $output;
		}
		// The document may have moved since the last restore
		else $obj->module_srl = $written->data->module_srl;

		$output = $oRestore->callTriggers('comment.insertComment', 'after', $obj);
		if(!$output->toBool()) return $output;

		return $oRestore->finish();
	}

	/**
	 * @param object $originObject
	 * @return object|null null if the document does not exist
	 */
	private function _createRestoredComment($originObject)
	{
		$oDocument = getModel('document')->getDocument($originObject->document_srl);
		if(!$originObject->comment_srl || !$oDocument->isExists()) return NULL;

		$obj = new stdClass();
		$obj->status = 1;
		$obj->regdate = date('YmdHis');
		$columns = array('document_srl', 'comment_srl', 'parent_srl', 'content', 'password', 'nick_name', 'user_id', 'user_name', 'member_srl', 'email_address', 'homepage',
			'is_secret', 'notify_message', 'voted_count', 'blamed_count', 'regdate', 'last_update', 'ipaddress', 'list_order', 'status');
		foreach($columns as $name)
		{
			if(isset($originObject->{$name})) $obj->{$name} = $originObject->{$name};
		}
		if(!$obj->list_order) $obj->list_order = getNextSequence() * -1;
		$obj->module_srl = $oDocument->get('module_srl');
		$obj->__isupdate = FALSE;

		return $obj;
	}

	/**
	 * @param int $comment_srl
	 * @return object
	 */
	private function _getCommentOnMaster($comment_srl)
	{
		$args = new stdClass();
		$args->comment_srl = $comment_srl;
		return DB::getInstance()->executeQuery('comment.getComment', $args, NULL, 'master');
	}

	/**
	 * Empty comment in trash, called by trash module
	 * this method is passived
	 * @return object
	 */
	function emptyTrash($originObject)
	{
		$originObject = unserialize($originObject);
		if(is_array($originObject))
		{
			$originObject = (object) $originObject;
		}

		$oComment = new commentItem();
		$oComment->setAttribute($originObject);

		$args = new stdClass();
		$args->comment_srl = $oComment->get('comment_srl');

		// A failed move without transactions can leave a copy in the trash. Remove only the copy
		$output = DB::getInstance()->executeQuery('comment.getComment', $args, array('comment_srl'), 'master');
		if(!$output->toBool() || $output->data) return $output;

		//already comment deleted, therefore only comment log delete
		$oCommentController = getController('comment');
		$output = $oCommentController->deleteCommentLog($args);
		if(!$output->toBool()) return $output;

		// The poll was kept when the comment was moved to the trash
		return getController('poll')->triggerDeleteCommentPoll($args);
	}

}
/* End of file comment.admin.controller.php */
/* Location: ./modules/comment/comment.admin.controller.php */
